<?php

namespace Tests\Feature;

use App\Game\Dice;
use App\Models\Attack;
use App\Models\Character;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\Item;
use App\Services\AttackService;

class AttackTest extends GameTestCase
{
    /** Dice that always roll the given value (clamped to the die). */
    private function fixedDice(int $value): void
    {
        $this->app->instance(Dice::class, new Dice(fn ($min, $max) => max($min, min($max, $value))));
    }

    private function fight(): array
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $this->actingAs($gm)->post("/parties/{$party->id}/entities", [
            'name' => 'Raider', 'kind' => 'npc', 'abilities' => ['A' => 4, 'S' => 6, 'L' => 3], 'hp' => 10, 'skill_bonus' => ['Melee' => 30],
        ])->assertSessionHasNoErrors();
        $raider = Character::where('name', 'Raider')->firstOrFail();
        $this->actingAs($gm)->post("/parties/{$party->id}/encounters", [
            'name' => 'Ambush',
            'combatants' => [['character_id' => $hero->id, 'team' => 'green'], ['character_id' => $raider->id, 'team' => 'red']],
        ])->assertRedirect();
        $encounter = Encounter::firstOrFail();
        $h = Combatant::where('character_id', $hero->id)->first();
        $r = Combatant::where('character_id', $raider->id)->first();

        return [$gm, $player, $encounter, $h, $r, $hero, $raider];
    }

    private function attacks($user, Encounter $e): array
    {
        $attacks = [];
        $this->actingAs($user)->get("/encounters/{$e->id}")->assertInertia(function ($p) use (&$attacks) {
            $attacks = $p->toArray()['props']['attacks'];
        });

        return $attacks;
    }

    public function test_a_player_and_the_overseer_set_up_and_roll_an_attack_together(): void
    {
        [$gm, $player, $e, $h, $r, $hero, $raider] = $this->fight();
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);
        $this->actingAs($player)->post("/encounters/{$e->id}/attacks", ['actor_id' => $h->id, 'target_id' => $r->id])->assertSessionHasNoErrors();
        $attack = Attack::firstOrFail();
        $this->assertFalse($attack->overseer_only);
        $this->assertFalse($attack->setup['reaction']); // it's Sola's turn

        // both see the attack screen; the raider's side doesn't exist (the Overseer runs it)
        [$mine] = $this->attacks($player, $e);
        $this->assertSame('attacker', $mine['my_side']);
        $this->assertTrue($mine['editable']);
        $this->assertContains('Hand-to-hand', array_column($mine['weapons'], 'label'));
        $this->assertSame('overseer', $this->attacks($gm, $e)[0]['my_side']);
        $this->assertTrue(collect($mine['tags'])->contains('side', 'defense')); // the raider's defense die

        // tags: tick from the checklist, add misc dice, toggle one off (it stays in the field)
        $this->actingAs($player)->patch("/attacks/{$attack->id}", ['op' => 'check', 'key' => 'elevated'])->assertSessionHasNoErrors();
        $this->actingAs($gm)->patch("/attacks/{$attack->id}", ['op' => 'misc', 'side' => 'penalty', 'dice' => '1d4'])->assertSessionHasNoErrors();
        $this->actingAs($gm)->patch("/attacks/{$attack->id}", ['op' => 'misc', 'side' => 'penalty', 'dice' => 'lots'])->assertSessionHasErrors('dice');
        $this->actingAs($player)->patch("/attacks/{$attack->id}", ['op' => 'toggle', 'id' => 'defense'])->assertSessionHasNoErrors();
        $attack->refresh();
        $this->assertSame(['Misc', '1d4', 'penalty', 'misc'], array_values(array_intersect_key(collect($attack->tags)->firstWhere('key', 'misc'), array_flip(['label', 'dice', 'side', 'source']))));
        $this->assertFalse(collect($attack->tags)->firstWhere('id', 'defense')['on']);
        $this->assertTrue(collect($attack->tags)->contains('id', 'elevated'));
        // unticking removes it again
        $this->actingAs($player)->patch("/attacks/{$attack->id}", ['op' => 'check', 'key' => 'elevated']);
        $this->assertFalse(collect($attack->fresh()->tags)->contains('id', 'elevated'));

        // other players can't touch it
        $other = $this->player();
        $this->actingAs($other)->patch("/attacks/{$attack->id}", ['op' => 'check', 'key' => 'dim'])->assertForbidden();

        // both press Roll; a change in between means pressing again
        $this->fixedDice(1); // a natural 1 is a critical hit; the called shot picks the head
        $v = $attack->fresh()->version;
        $this->actingAs($player)->post("/attacks/{$attack->id}/roll", ['version' => $v])->assertSessionHasNoErrors();
        $this->assertTrue($attack->fresh()->attacker_ready);
        $this->actingAs($gm)->patch("/attacks/{$attack->id}", ['op' => 'called', 'location' => 'head']);
        $this->assertFalse($attack->fresh()->attacker_ready);
        $this->assertTrue(collect($attack->fresh()->tags)->contains('id', 'called'));
        $this->actingAs($gm)->post("/attacks/{$attack->id}/roll", ['version' => $v])->assertSessionHasErrors('attack');
        $v = $attack->fresh()->version;
        $this->actingAs($gm)->post("/attacks/{$attack->id}/roll", ['version' => $v])->assertSessionHasNoErrors();
        $this->assertSame(Attack::SETUP, $attack->fresh()->status);
        $this->actingAs($player)->post("/attacks/{$attack->id}/roll", ['version' => $v])->assertSessionHasNoErrors();

        $attack->refresh();
        $this->assertSame(Attack::CONFIRM, $attack->status, json_encode($attack->result['roll']));
        $this->assertSame('head', $attack->result['location']);
        $this->assertSame(10, $raider->fresh()->hp_current['head']); // nothing applied yet

        // the raider is the Overseer's, so she confirms the damage
        $this->actingAs($player)->post("/attacks/{$attack->id}/confirm")->assertForbidden();
        $this->actingAs($gm)->post("/attacks/{$attack->id}/confirm")->assertSessionHasNoErrors();
        $this->assertSame(Attack::APPLIED, $attack->fresh()->status);
        $this->assertLessThan(10, $raider->fresh()->hp_current['head']);
        $this->assertSame([], $this->attacks($player, $e)); // done
    }

    public function test_the_overseer_attacks_alone_and_a_denied_hit_goes_back_to_her(): void
    {
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $r->id]);
        $this->actingAs($gm)->post("/encounters/{$e->id}/attacks", ['actor_id' => $r->id, 'target_id' => $h->id])->assertSessionHasNoErrors();
        $attack = Attack::firstOrFail();
        $this->assertTrue($attack->overseer_only);
        $this->assertSame([], $this->attacks($player, $e)); // the player doesn't see the setup
        $this->actingAs($player)->post("/attacks/{$attack->id}/roll", ['version' => $attack->version])->assertForbidden();

        $this->actingAs($gm)->patch("/attacks/{$attack->id}", ['op' => 'effects', 'effects' => ['bleeding', 'not-a-thing']]);
        $this->actingAs($gm)->patch("/attacks/{$attack->id}", ['op' => 'damage', 'damage' => '3']);
        $this->actingAs($gm)->patch("/attacks/{$attack->id}", ['op' => 'toggle', 'id' => 'defense']); // Sola doesn't defend
        $this->fixedDice(1);
        $this->actingAs($gm)->post("/attacks/{$attack->id}/roll", ['version' => $attack->fresh()->version])->assertSessionHasNoErrors();
        $this->assertSame(Attack::CONFIRM, $attack->fresh()->status, json_encode($attack->fresh()->result));
        $this->assertSame(['bleeding'], $attack->fresh()->result['effects']);

        // Sola's player sees the incoming hit and denies it; now only the Overseer can settle it
        [$incoming] = $this->attacks($player, $e);
        $this->assertTrue($incoming['can_confirm']);
        $this->assertTrue($incoming['defending']);
        $this->assertSame(3, $incoming['result']['damage']['total']);
        $this->actingAs($player)->post("/attacks/{$attack->id}/deny")->assertSessionHasNoErrors();
        $this->assertSame(Attack::DISPUTED, $attack->fresh()->status);
        $this->actingAs($player)->post("/attacks/{$attack->id}/confirm")->assertSessionHasErrors('attack');
        $before = $hero->fresh()->hp_current;
        $this->actingAs($gm)->post("/attacks/{$attack->id}/confirm")->assertSessionHasNoErrors();
        $this->assertSame(Attack::APPLIED, $attack->fresh()->status);
        $this->assertNotEquals($before, $hero->fresh()->hp_current);
        $this->assertTrue($hero->statusEffects()->where('key', 'bleeding')->exists());
    }

    public function test_the_defense_die_is_always_rolled_after_a_hit_without_a_reaction(): void
    {
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $r->id]);
        $this->actingAs($gm)->post("/encounters/{$e->id}/attacks", ['actor_id' => $r->id, 'target_id' => $h->id]);
        $attack = Attack::firstOrFail();
        $this->assertSame('Unarmed', $attack->setup['skill']);
        $this->assertTrue(collect($attack->tags)->firstWhere('id', 'defense')['on']);
        // a roll of 8 is under the raider's hand-to-hand skill (10), but Sola's defense die adds 8: a miss
        $this->fixedDice(8);
        $this->assertSame(10, $attack->setup['target']);
        $this->actingAs($gm)->post("/attacks/{$attack->id}/roll", ['version' => $attack->version])->assertSessionHasNoErrors();
        $attack->refresh();
        $this->assertSame(Attack::MISSED, $attack->status);
        $this->assertSame(16, $attack->result['defense']['result']);
        $this->assertSame(0, $h->fresh()->reactions_used); // defending doesn't use the reaction

        // with no reactions left she still defends
        $h->update(['reactions_used' => 1]);
        $this->actingAs($gm)->post("/encounters/{$e->id}/attacks", ['actor_id' => $r->id, 'target_id' => $h->id]);
        $second = Attack::latest('id')->firstOrFail();
        $this->assertTrue(collect($second->tags)->firstWhere('id', 'defense')['on']);
        $this->actingAs($gm)->post("/attacks/{$second->id}/roll", ['version' => $second->version]);
        $this->assertSame(Attack::MISSED, $second->fresh()->status);

        // paralyzed: no defense, the hit lands
        \App\Game\Combat::addEffect($hero, 'paralyzed', null);
        $r->refresh()->update(['ap_spent' => 0]); // two attacks used the raider's AP
        $this->actingAs($gm)->post("/encounters/{$e->id}/attacks", ['actor_id' => $r->id, 'target_id' => $h->id]);
        $third = Attack::latest('id')->firstOrFail();
        $this->assertFalse(collect($third->tags)->firstWhere('id', 'defense')['on']);
        $this->actingAs($gm)->post("/attacks/{$third->id}/roll", ['version' => $third->version]);
        $this->assertSame(Attack::CONFIRM, $third->fresh()->status);
        $this->assertContains('Sola is paralyzed: the attack can\'t be defended.', $third->fresh()->result['notes']);
    }

    public function test_attacks_are_on_your_turn_unless_its_a_reaction(): void
    {
        [$gm, $player, $e, $h, $r] = $this->fight();
        // not Sola's turn: allowed as a reaction (attack of opportunity), which uses it up
        $this->actingAs($player)->post("/encounters/{$e->id}/attacks", ['actor_id' => $h->id, 'target_id' => $r->id])->assertSessionHasNoErrors();
        $attack = Attack::firstOrFail();
        $this->assertTrue($attack->setup['reaction']);
        $this->actingAs($player)->post("/attacks/{$attack->id}/cancel")->assertSessionHasNoErrors();
        $this->assertSame(Attack::CANCELLED, $attack->fresh()->status);
        $h->update(['reactions_used' => 1]);
        $this->actingAs($player)->post("/encounters/{$e->id}/attacks", ['actor_id' => $h->id, 'target_id' => $r->id])->assertSessionHasErrors('actor_id');
        // and only with your own characters
        $this->actingAs($player)->post("/encounters/{$e->id}/attacks", ['actor_id' => $r->id, 'target_id' => $h->id])->assertSessionHasErrors('actor_id');
        // the old interact → attack is gone
        $this->actingAs($gm)->post("/encounters/{$e->id}/interact", ['action' => 'attack', 'actor_id' => $r->id, 'target_id' => $h->id])->assertSessionHasErrors('action');
    }

    public function test_a_driver_can_use_their_vehicles_weapons_or_ram(): void
    {
        [$gm, $player, $e, $h, $r] = $this->fight();
        $this->actingAs($player)->post("/parties/{$e->party_id}/entities", ['name' => 'Highwayman', 'kind' => 'vehicle', 'hp' => 40]);
        $car = Character::where('name', 'Highwayman')->firstOrFail();
        $gun = Item::where('category', 'Weapons')->where('section', 'Big Guns')->firstOrFail();
        $car->items()->create(['item_id' => $gun->id, 'name' => $gun->name, 'category' => 'Weapons', 'quantity' => 1, 'equipped' => true]);
        $this->actingAs($gm)->post("/encounters/{$e->id}/combatants", ['character_ids' => [$car->id], 'team' => 'green']);
        $h->update(['riding_id' => Combatant::where('character_id', $car->id)->value('id')]);

        $labels = array_column(app(AttackService::class)->weapons($h->fresh()->load('character')), 'label');
        $this->assertContains("Highwayman: {$gun->name}", $labels);
        $this->assertContains('Ram with Highwayman', $labels);
        $this->assertContains('Hand-to-hand', $labels);
    }

    public function test_stat_block_damage_and_dice(): void
    {
        $this->assertSame(['1n', null], [AttackService::splitDamage('1n')[0] === '1' ? '1n' : 'x', null]);
        $this->assertSame(['1+1d4', '5d10'], AttackService::splitDamage('1n+1d4p+5d10r'));
        $this->assertSame(['1d8+2d4+4', null], AttackService::splitDamage('1d8n+2d4+4n/1d10+2d4+4n (Versatile, Sweep/3)'));
        $this->assertSame(['1d8+4', null], AttackService::splitDamage('1d8+4n each, Parry: 1d8 (Bleeding)'));
        $this->assertSame(['2d6', null], AttackService::splitDamage('2d6e/1d8b, blast (2"/15")'));
    }
}
