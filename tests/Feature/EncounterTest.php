<?php

namespace Tests\Feature;

use App\Game\Dice;
use App\Models\Character;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\EncounterAction;
use App\Models\Item;

class EncounterTest extends GameTestCase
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
        $this->assertSame($gm->id, $raider->user_id);
        $this->actingAs($gm)->post("/parties/{$party->id}/encounters", [
            'name' => 'Ambush',
            'combatants' => [['character_id' => $hero->id, 'team' => 'green'], ['character_id' => $raider->id, 'team' => 'red']],
        ])->assertRedirect();
        $encounter = Encounter::firstOrFail();
        $h = Combatant::where('character_id', $hero->id)->first();
        $r = Combatant::where('character_id', $raider->id)->first();

        return [$gm, $player, $encounter, $h, $r, $hero, $raider];
    }

    public function test_players_only_act_on_their_turn(): void
    {
        [$gm, $player, $encounter, $h, $r] = $this->fight();
        $this->actingAs($player)->get("/encounters/{$encounter->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->component('encounters/Show')->has('combatants', 2));
        // the raider is hidden on the player's party dashboard, but the Overseer sees it
        $this->actingAs($player)->get("/parties/{$encounter->party_id}")->assertInertia(fn ($p) => $p->has('others', 0));
        $this->actingAs($gm)->get("/parties/{$encounter->party_id}")->assertInertia(fn ($p) => $p->has('mine', 1)->has('others', 1));
        $this->actingAs($player)->post("/encounters/{$encounter->id}/interact", ['action' => 'assist', 'actor_id' => $h->id, 'target_id' => $r->id])
            ->assertSessionHasErrors('actor_id');
        $this->actingAs($gm)->patch("/encounters/{$encounter->id}", ['do' => 'set_turn', 'combatant_id' => $h->id])->assertSessionHasNoErrors();
        $this->actingAs($player)->post("/encounters/{$encounter->id}/interact", ['action' => 'assist', 'actor_id' => $h->id, 'target_id' => $r->id])
            ->assertSessionHasNoErrors();
        // players can't use the Overseer's tools, or act with someone else's character
        $this->actingAs($player)->post("/encounters/{$encounter->id}/interact", ['action' => 'damage', 'actor_id' => $h->id, 'target_id' => $r->id, 'amount' => '5'])
            ->assertSessionHasErrors('action');
        $this->actingAs($player)->post("/encounters/{$encounter->id}/interact", ['action' => 'assist', 'actor_id' => $r->id, 'target_id' => $h->id])
            ->assertSessionHasErrors('actor_id');
        // the Overseer can act any time, with nobody highlighted
        $this->actingAs($gm)->post("/encounters/{$encounter->id}/interact", ['action' => 'effect', 'target_id' => $h->id, 'key' => 'burning'])->assertSessionHasNoErrors();
        $this->actingAs($gm)->post("/encounters/{$encounter->id}/interact", ['action' => 'rads', 'target_id' => $h->id, 'amount' => '7'])->assertSessionHasNoErrors();
        $this->assertSame(7, $h->character->fresh()->rads);
    }

    public function test_attack_waits_for_a_reaction_then_deals_damage(): void
    {
        [$gm, $player, $encounter, $h, $r, $hero, $raider] = $this->fight();
        $this->fixedDice(11); // d100 = 11 (ones digit 1 → head), every other die rolls its max or 11
        $this->actingAs($gm)->post("/encounters/{$encounter->id}/interact", [
            'action' => 'attack', 'actor_id' => $r->id, 'target_id' => $h->id, 'skill' => 'Melee', 'damage' => '1d4',
        ])->assertSessionHasNoErrors();
        $attack = EncounterAction::where('type', 'attack')->firstOrFail();
        $this->assertSame(EncounterAction::PENDING, $attack->status);
        // the defending player sees it and takes the hit
        $this->actingAs($player)->get("/encounters/{$encounter->id}")->assertInertia(fn ($p) => $p->has('pending', 1));
        $before = $hero->fresh()->hp_current['head'];
        $this->actingAs($player)->post("/encounter-actions/{$attack->id}/react", [])->assertSessionHasNoErrors();
        $attack->refresh();
        $this->assertSame(EncounterAction::DONE, $attack->status);
        $this->assertSame('head', $attack->data['location']);
        // 1d4 rolls 4, plus the raider's Strength die (S 6 = 1d8 → 8) for melee damage
        $this->assertSame(max(0, $before - 12), $hero->fresh()->hp_current['head']);
        $this->actingAs($player)->post("/encounter-actions/{$attack->id}/react", [])->assertSessionHasErrors('action');
    }

    public function test_defending_can_turn_a_hit_into_a_miss(): void
    {
        [$gm, $player, $encounter, $h, $r] = $this->fight();
        $this->fixedDice(40);
        $this->actingAs($gm)->post("/encounters/{$encounter->id}/interact", [
            'action' => 'attack', 'actor_id' => $r->id, 'target_id' => $h->id, 'skill' => 'Melee', 'damage' => '1d4',
        ]);
        $attack = EncounterAction::firstWhere('type', 'attack');
        // Raider melee = S6 + A4 + 30 bonus = 40, so a roll of 40 just hits; Sola's Agility 6 (1d8) pushes it over
        $this->actingAs($player)->post("/encounter-actions/{$attack->id}/react", ['die' => '1d8'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('misses', $attack->fresh()->summary);
    }

    public function test_turns_advance_rounds_and_tick_status_dice(): void
    {
        [$gm, $player, $encounter, $h, $r, $hero] = $this->fight();
        $this->actingAs($gm)->post("/characters/{$hero->id}/effects", ['key' => 'burning']); // d4, ticks at start of turn
        $this->actingAs($gm)->patch("/encounters/{$encounter->id}", ['do' => 'next']);
        $this->assertSame($h->id, $encounter->fresh()->current_combatant_id);
        $this->assertSame(3, $hero->statusEffects()->first()->die_value);
        // giving the turn to whoever already has it doesn't tick their dice again
        $this->actingAs($gm)->patch("/encounters/{$encounter->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);
        $this->assertSame(3, $hero->statusEffects()->first()->die_value);
        $this->actingAs($gm)->patch("/encounters/{$encounter->id}", ['do' => 'next']);
        $this->assertSame($r->id, $encounter->fresh()->current_combatant_id);
        $this->actingAs($gm)->patch("/encounters/{$encounter->id}", ['do' => 'next']);
        $this->assertSame(2, $encounter->fresh()->round);
        $this->assertSame($h->id, $encounter->fresh()->current_combatant_id);
    }

    public function test_give_ride_and_use_items(): void
    {
        [$gm, $player, $encounter, $h, $r, $hero, $raider] = $this->fight();
        $this->actingAs($player)->post("/parties/{$encounter->party_id}/entities", ['name' => 'Brahmin', 'kind' => 'beast', 'hp' => 20]);
        $brahmin = Character::where('name', 'Brahmin')->first();
        $this->actingAs($gm)->post("/encounters/{$encounter->id}/combatants", ['character_ids' => [$brahmin->id], 'team' => 'green']);
        $b = Combatant::where('character_id', $brahmin->id)->first();
        $this->actingAs($gm)->patch("/encounters/{$encounter->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);

        $this->actingAs($player)->post("/encounters/{$encounter->id}/interact", ['action' => 'ride', 'actor_id' => $h->id, 'target_id' => $b->id])->assertSessionHasNoErrors();
        $this->assertSame($b->id, $h->fresh()->riding_id);
        $this->actingAs($player)->post("/encounters/{$encounter->id}/interact", ['action' => 'ride', 'actor_id' => $h->id, 'target_id' => $r->id])->assertSessionHasErrors('target_id');

        $stim = Item::where('name', 'Stimpak')->first();
        $this->actingAs($player)->post("/characters/{$hero->id}/items", ['item_id' => $stim->id, 'quantity' => 2]);
        $row = $hero->items()->where('item_id', $stim->id)->first();
        $qty = $row->quantity;
        $this->actingAs($gm)->post("/characters/{$brahmin->id}/adjust", ['type' => 'damage', 'amount' => '5', 'location' => 'torso']);
        $this->actingAs($player)->post("/encounters/{$encounter->id}/interact", [
            'action' => 'use_item', 'actor_id' => $h->id, 'target_id' => $b->id, 'item_id' => $row->id, 'heal' => '3', 'location' => 'all',
        ])->assertSessionHasNoErrors();
        $this->assertSame($qty - 1, $row->fresh()->quantity);
        $this->assertSame(18, $brahmin->fresh()->hp_current['torso']);

        $this->actingAs($player)->post("/encounters/{$encounter->id}/interact", [
            'action' => 'give', 'actor_id' => $h->id, 'target_id' => $r->id, 'item_id' => $row->id, 'quantity' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame('Stimpak', $raider->items()->first()->name);
    }
}
