<?php

namespace Tests\Feature;

use App\Game\Combat;
use App\Models\Attack;
use App\Models\Character;
use App\Models\Combatant;
use App\Models\Encounter;

/** Downed at 0 HP head/torso, and XP for downed enemies when the encounter ends. */
class DownedTest extends GameTestCase
{
    private function fight(array $raiders = ['Raider A']): array
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $combatants = [['character_id' => $hero->id, 'team' => 'green']];
        foreach ($raiders as $name) {
            $this->actingAs($gm)->post("/parties/{$party->id}/entities", ['name' => $name, 'kind' => 'npc', 'hp' => 10, 'xp_value' => 100])->assertSessionHasNoErrors();
            $combatants[] = ['character_id' => Character::where('name', $name)->value('id'), 'team' => 'red'];
        }
        $this->actingAs($gm)->post("/parties/{$party->id}/encounters", ['name' => 'Ambush', 'combatants' => $combatants])->assertRedirect();
        $e = Encounter::firstOrFail();

        return [$gm, $player, $party, $e, $hero, Combatant::where('character_id', $hero->id)->first()];
    }

    private function down(Character $c, string $where = 'torso'): void
    {
        $c->update(['hp_current' => [...$c->fresh()->hp_current, $where => 0]]);
    }

    public function test_a_character_with_head_or_torso_at_zero_is_downed(): void
    {
        $c = $this->makeCharacter($this->player());
        $this->assertFalse(Combat::isDowned($c));
        $c->update(['hp_current' => [...$c->hp_current, 'right_arm' => 0]]);
        $this->assertFalse(Combat::isDowned($c->fresh())); // a crippled arm isn't downed
        $this->down($c, 'head');
        $this->assertTrue(Combat::isDowned($c->fresh()));
    }

    public function test_downed_combatants_can_only_end_their_turn(): void
    {
        [$gm, $player, , $e, $hero, $h] = $this->fight();
        $r = Combatant::where('id', '!=', $h->id)->first();
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);
        $this->down($hero);
        $this->actingAs($player)->get("/encounters/{$e->id}")->assertInertia(fn ($p) => $p->where('combatants.0.turn.downed', true));

        $this->actingAs($player)->post("/combatants/{$h->id}/act", ['action' => 'move', 'mode' => 'walk', 'ap' => 1])->assertSessionHasErrors('action');
        $this->actingAs($player)->post("/combatants/{$h->id}/act", ['action' => 'hold'])->assertSessionHasErrors('action');
        $this->actingAs($player)->post("/combatants/{$h->id}/bonus")->assertSessionHasErrors('action');
        $this->actingAs($player)->post("/encounters/{$e->id}/attacks", ['actor_id' => $h->id, 'target_id' => $r->id])->assertSessionHasErrors('action');
        $this->assertSame(0, Attack::count());
        $this->actingAs($player)->post("/encounters/{$e->id}/interact", ['actor_id' => $h->id, 'target_id' => $r->id, 'action' => 'assist'])->assertSessionHasErrors('action');
        // the Overseer can still heal them, and then they're back up
        $this->actingAs($gm)->post("/encounters/{$e->id}/interact", ['actor_id' => null, 'target_id' => $h->id, 'action' => 'heal', 'location' => 'torso', 'amount' => 5])->assertSessionHasNoErrors();
        $this->assertFalse(Combat::isDowned($hero->fresh()));
        // ending the turn always works
        $this->down($hero);
        $this->actingAs($player)->post("/encounters/{$e->id}/end-turn")->assertSessionHasNoErrors();
        $this->assertTrue($h->fresh()->acted);
    }

    public function test_the_green_team_shares_the_xp_of_downed_enemies(): void
    {
        [$gm, $player, $party, $e, $hero] = $this->fight(['Raider A', 'Raider B', 'Raider C']);
        // a second party member on green: the XP is split two ways
        $ally = $this->makeCharacter($player, ['name' => 'Ally']);
        $ally->update(['party_id' => $party->id]);
        $e->combatants()->create(['character_id' => $ally->id, 'team' => 'green']);
        $xp = [$hero->fresh()->xp, $ally->fresh()->xp];
        $this->down(Character::where('name', 'Raider A')->first());
        $this->down(Character::where('name', 'Raider B')->first(), 'head'); // Raider C is still standing

        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'end'])->assertSessionHas('success', 'Ambush ended. 100 XP each for the green team (200 XP from 2 downed).');
        $this->assertSame([$xp[0] + 100, $xp[1] + 100], [$hero->fresh()->xp, $ally->fresh()->xp]);

        // resumed and ended again: only the newly downed raider pays, rounded up (100 / 2... and an odd one)
        Character::where('name', 'Raider C')->update(['xp_value' => 75]);
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'resume']);
        $this->down(Character::where('name', 'Raider C')->first());
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'end']);
        $this->assertSame([$xp[0] + 138, $xp[1] + 138], [$hero->fresh()->xp, $ally->fresh()->xp]); // 75 / 2 = 37.5 → 38
    }

    public function test_no_xp_when_nobody_was_downed(): void
    {
        [$gm, , , $e, $hero] = $this->fight();
        $before = $hero->fresh()->xp;
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'end'])->assertSessionHas('success', 'Ambush ended.');
        $this->assertSame($before, $hero->fresh()->xp);
    }
}
