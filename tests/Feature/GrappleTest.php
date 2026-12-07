<?php

namespace Tests\Feature;

use App\Game\Dice;
use App\Models\Attack;
use App\Models\Character;
use App\Models\Combatant;
use App\Models\Contest;
use App\Models\Encounter;
use App\Services\ContestService;

/** Grapple, push, throw, drag, let go and break free. */
class GrappleTest extends GameTestCase
{
    /** d100s and dice in order (then 50s). */
    private function rolls(array $values): void
    {
        $this->app->instance(Dice::class, new Dice(function ($min, $max) use (&$values) {
            return max($min, min($max, array_shift($values) ?? 50));
        }));
    }

    private function fight(): array
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $this->actingAs($gm)->post("/parties/{$party->id}/entities", [
            'name' => 'Raider', 'kind' => 'npc', 'abilities' => ['A' => 4, 'S' => 6, 'L' => 3], 'hp' => 20, 'skill_bonus' => ['Unarmed' => 20],
        ])->assertSessionHasNoErrors();
        $raider = Character::where('name', 'Raider')->firstOrFail();
        $this->actingAs($gm)->post("/parties/{$party->id}/encounters", [
            'name' => 'Ambush', 'combatants' => [['character_id' => $hero->id, 'team' => 'green'], ['character_id' => $raider->id, 'team' => 'red']],
        ])->assertRedirect();
        $e = Encounter::firstOrFail();
        $h = Combatant::where('character_id', $hero->id)->first();
        $r = Combatant::where('character_id', $raider->id)->first();
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);

        return [$gm, $player, $e, $h->fresh(), $r, $hero, $raider];
    }

    private function act($user, Combatant $c, array $data)
    {
        return $this->actingAs($user)->post("/combatants/{$c->id}/act", $data);
    }

    public function test_who_wins_an_opposed_check(): void
    {
        $s = fn ($ok, $lv, $crit = false) => ['success' => $ok, 'levels' => $lv, 'critical' => $crit];
        $this->assertSame('attacker', ContestService::winner($s(true, 2), $s(false, 1)));
        $this->assertSame('target', ContestService::winner($s(false, 0), $s(true, 0)));
        $this->assertNull(ContestService::winner($s(false, 3), $s(false, 1)));
        $this->assertSame('attacker', ContestService::winner($s(true, 3), $s(true, 1)));
        $this->assertSame('target', ContestService::winner($s(true, 2), $s(true, 2))); // the attacker needs more
    }

    public function test_a_grapple_the_target_answers_and_supremacy(): void
    {
        [$gm, $player, $e, $h, $r, $hero, $raider] = $this->fight();
        // Sola grabs the raider: 6 AP, then the Overseer picks how the raider resists
        $this->act($player, $h, ['action' => 'grapple', 'target_id' => $r->id])->assertSessionHasNoErrors();
        $this->assertSame(0, $h->fresh()->apLeft());
        $contest = Contest::firstOrFail();
        $this->actingAs($gm)->get("/encounters/{$e->id}")->assertInertia(fn ($p) => $p
            ->where('contests.0.can_respond', true)->where('contests.0.options.2.label', 'Dodge (Agility)'));
        $this->actingAs($player)->get("/encounters/{$e->id}")->assertInertia(fn ($p) => $p->where('contests.0.can_respond', false));
        $this->actingAs($player)->post("/contests/{$contest->id}/respond", ['with' => 'Dodge'])->assertForbidden();

        $this->rolls([5, 95]); // Sola succeeds well, the raider fails
        $this->actingAs($gm)->post("/contests/{$contest->id}/respond", ['with' => 'Coordination'])->assertSessionHasNoErrors();
        $this->assertSame('attacker', $contest->fresh()->result['winner']);
        $this->assertEqualsCanonicalizing(['grappled', 'restrained'], $raider->statusEffects()->pluck('key')->all());
        $this->assertSame($r->id, $h->fresh()->prep['grappling']);

        // the raider can't attack or move while held
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $r->id]);
        $this->act($gm, $r, ['action' => 'move', 'mode' => 'walk', 'ap' => 1])->assertSessionHasErrors('move');
        $this->actingAs($gm)->post("/encounters/{$e->id}/attacks", ['actor_id' => $r->id, 'target_id' => $h->id]);
        $attack = Attack::firstOrFail();
        $this->actingAs($gm)->post("/attacks/{$attack->id}/roll", ['version' => $attack->version])->assertSessionHasErrors('attack');
        $this->actingAs($gm)->post("/attacks/{$attack->id}/cancel");

        // trying to break free: fails, costs 6 AP
        $this->rolls([90, 10]);
        $this->act($gm, $r, ['action' => 'break_free', 'with' => 'Unarmed'])->assertSessionHasNoErrors();
        $this->assertSame(0, $r->fresh()->apLeft());
        $this->assertTrue($raider->statusEffects()->where('key', 'grappled')->exists());

        // Sola's next turn: drag them (double cost), then throw them Strength feet
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);
        $this->act($player, $h, ['action' => 'drag', 'ap' => 2])->assertSessionHasNoErrors();
        $this->assertStringContainsString('drags Raider 1" (5ft) for 2 AP', $e->actions()->latest('id')->value('summary'));
        // thrown 5ft (Strength 5 = 1"): fails Agility (95), takes 1d6 (4) to the torso (d100 02) and lands prone
        $torso = $raider->fresh()->hp_current['torso'];
        $this->rolls([95, 4, 2]);
        $this->act($player, $h, ['action' => 'throw_held'])->assertSessionHasNoErrors();
        $this->assertSame(1, $h->fresh()->apLeft());
        $this->assertSame(['prone'], $raider->statusEffects()->pluck('key')->all());
        $this->assertSame($torso - 4, $raider->fresh()->hp_current['torso']);
        $this->assertArrayNotHasKey('grappling', $h->fresh()->prep ?? []);
        $this->assertStringContainsString('throws Raider 1" (5ft) (3 AP). Raider fails the Agility check', $e->actions()->latest('id')->value('summary'));
        $this->assertStringContainsString('takes 4 (1d6) to the Torso', $e->actions()->latest('id')->value('summary'));
    }

    public function test_a_thrown_character_can_land_on_their_feet(): void
    {
        [$gm, $player, $e, $h, $r, $hero, $raider] = $this->fight();
        $h->update(['prep' => ['grappling' => $r->id]]);
        $hp = $raider->fresh()->hp_current;
        $this->rolls([5]); // passes Agility
        $this->act($player, $h, ['action' => 'throw_held'])->assertSessionHasNoErrors();
        $this->assertSame($hp, $raider->fresh()->hp_current);
        $this->assertSame([], $raider->statusEffects()->pluck('key')->all());
        $this->assertStringContainsString('throws Raider 1" (5ft) (3 AP). Raider lands on their feet', $e->actions()->latest('id')->value('summary'));
    }

    public function test_resisting_with_unarmed_turns_the_grapple_around(): void
    {
        [$gm, $player, $e, $h, $r, $hero, $raider] = $this->fight();
        $this->act($player, $h, ['action' => 'grapple', 'target_id' => $r->id]);
        $this->rolls([95, 5]);
        $this->actingAs($gm)->post('/contests/'.Contest::value('id').'/respond', ['with' => 'Unarmed'])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['grappled', 'restrained'], $hero->statusEffects()->pluck('key')->all());
        $this->assertSame($h->id, $r->fresh()->prep['grappling']);
        // letting go is free
        $this->act($gm, $r, ['action' => 'let_go'])->assertSessionHasNoErrors();
        $this->assertSame([], $hero->statusEffects()->pluck('key')->all());
    }

    public function test_a_push_refunds_its_ap_and_moves_the_target_at_double_cost(): void
    {
        [$gm, $player, $e, $h, $r] = $this->fight();
        $this->act($player, $h, ['action' => 'push', 'target_id' => $r->id])->assertSessionHasNoErrors();
        $this->assertSame(3, $h->fresh()->apLeft());
        $contest = Contest::firstOrFail();
        $this->actingAs($gm)->get("/encounters/{$e->id}")->assertInertia(fn ($p) => $p->where('contests.0.options.0.label', 'Strength'));
        $this->rolls([5, 95]);
        $this->actingAs($gm)->post("/contests/{$contest->id}/respond", ['with' => 'A'])->assertSessionHasNoErrors();
        $this->assertSame(6, $h->fresh()->apLeft()); // won: AP back
        $this->act($player, $h, ['action' => 'push_move', 'ap' => 4])->assertSessionHasNoErrors();
        $this->assertStringContainsString('pushes Raider 2" (10ft) for 4 AP', $e->actions()->latest('id')->value('summary'));

        // a failed push loses the AP
        $h->refresh()->update(['ap_spent' => 0]);
        $this->act($player, $h, ['action' => 'push', 'target_id' => $r->id]);
        $this->rolls([95, 5]);
        $this->actingAs($gm)->post('/contests/'.Contest::latest('id')->value('id').'/respond', ['with' => 'S'])->assertSessionHasNoErrors();
        $this->assertSame(3, $h->fresh()->apLeft());

        // pushing an object: no contest, double cost
        $this->act($player, $h, ['action' => 'push_object', 'object' => 'a crate', 'ap' => 2])->assertSessionHasNoErrors();
        $this->assertSame(1, $h->fresh()->apLeft());
    }
}
