<?php

namespace Tests\Feature;

use App\Game\Dice;
use App\Game\Hands;
use App\Models\Attack;
use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\GameTrait;
use App\Models\Item;

/** Drawn/held weapons, the AP of a turn, holding AP, cover, stance and the surprise round. */
class TurnTest extends GameTestCase
{
    private function fixedDice(int $value): void
    {
        $this->app->instance(Dice::class, new Dice(fn ($min, $max) => max($min, min($max, $value))));
    }

    /** Sola (player) vs a Raider (Overseer), Overseer gives turns. */
    private function fight(string $initiative = 'overseer'): array
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $this->actingAs($gm)->post("/parties/{$party->id}/entities", [
            'name' => 'Raider', 'kind' => 'npc', 'abilities' => ['A' => 4, 'S' => 6, 'L' => 3], 'hp' => 10,
        ])->assertSessionHasNoErrors();
        $raider = Character::where('name', 'Raider')->firstOrFail();
        $this->actingAs($gm)->post("/parties/{$party->id}/encounters", [
            'name' => 'Ambush', 'initiative' => $initiative,
            'combatants' => [['character_id' => $hero->id, 'team' => 'green'], ['character_id' => $raider->id, 'team' => 'red']],
        ])->assertRedirect();
        $encounter = Encounter::firstOrFail();
        $encounter->update(['initiative' => $initiative, 'next_side' => $initiative === 'alternating' ? 'players' : null]);

        return [$gm, $player, $encounter, Combatant::where('character_id', $hero->id)->first(), Combatant::where('character_id', $raider->id)->first(), $hero, $raider];
    }

    private function give(Character $c, string $name, array $extra = []): CharacterItem
    {
        $item = Item::whereRaw('lower(name) = ?', [strtolower($name)])->firstOrFail();

        return $c->items()->create(['item_id' => $item->id, 'name' => $item->name, 'category' => $item->category, 'quantity' => 1, 'equipped' => true, ...$extra])->load('item');
    }

    private function act($user, Combatant $c, array $data)
    {
        return $this->actingAs($user)->post("/combatants/{$c->id}/act", $data);
    }

    public function test_how_many_hands_each_weapon_needs_and_what_it_costs(): void
    {
        $c = $this->makeCharacter($this->player());
        $hands = fn (string $name) => Hands::hands($this->give($c, $name));
        $this->assertSame([1, 1], $hands('10mm Pistol'));
        $this->assertSame([2, 2], $hands('Hunting Rifle'));
        $this->assertSame([1, 1], $hands('Machete'));
        $this->assertSame([1, 2], $hands('Baseball Bat'));    // versatile (1d8)
        $this->assertSame([2, 2], $hands('Rebar club'));      // two-handed, no one-hand AP
        $this->assertSame([1, 1], $hands('Frag Grenade'));
        $this->assertSame(['one' => 2, 'two' => 3, 'thrown' => null, 'single' => 2, 'burst' => 3], Hands::ap($this->give($c, '10mm Pistol')));
        $this->assertSame(2, Hands::attackAp($this->give($c, 'Machete')));
        $this->assertSame(3, Hands::attackAp($this->give($c, 'Rebar club')));
        $this->assertSame('1d8', Hands::versatileDice($this->give($c, 'Baseball Bat')));
        $this->assertSame(['walk' => 1.0, 'run' => 2.0], Hands::movement($c));
    }

    public function test_draw_holster_drop_and_pick_up_cost_ap_and_use_hands(): void
    {
        [$gm, $player, $e, $h, , $hero] = $this->fight();
        $pistol = $this->give($hero, '10mm Pistol');
        $rifle = $this->give($hero, 'Hunting Rifle');
        $knife = $this->give($hero, 'Knife');

        // only on their turn
        $this->act($player, $h, ['action' => 'draw', 'item_id' => $pistol->id, 'hand' => 'main'])->assertSessionHasErrors('action');
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);
        $this->assertSame(6, $h->fresh()->apLeft());

        $this->act($player, $h, ['action' => 'draw', 'item_id' => $pistol->id, 'hand' => 'main'])->assertSessionHasNoErrors();
        $this->assertSame('main', $pistol->fresh()->held);
        $this->assertSame(3, $h->fresh()->apLeft());
        // the rifle needs both hands, one of which is full
        $this->act($player, $h, ['action' => 'draw', 'item_id' => $rifle->id, 'hand' => 'both'])->assertSessionHasErrors('draw');
        $this->act($player, $h, ['action' => 'draw', 'item_id' => $rifle->id, 'hand' => 'off'])->assertSessionHasErrors('draw');
        // knife in the off hand
        $this->act($player, $h, ['action' => 'draw', 'item_id' => $knife->id, 'hand' => 'off'])->assertSessionHasNoErrors();
        $this->assertSame(0, $h->fresh()->apLeft());
        $this->act($player, $h, ['action' => 'holster', 'item_id' => $knife->id])->assertSessionHasErrors('ap');

        // dropping is free and leaves it on the ground
        $this->act($player, $h, ['action' => 'drop', 'item_id' => $pistol->id])->assertSessionHasNoErrors();
        $this->assertNull(CharacterItem::find($pistol->id));
        $ground = $e->groundItems()->firstOrFail();
        $this->assertSame(['10mm Pistol', 'Sola'], [$ground->name, $ground->dropped_by]);

        // next turn: pick it up (3 AP) and holster the knife (a knife attack is 2 AP)
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => null]);
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);
        $this->act($player, $h, ['action' => 'holster', 'item_id' => $knife->id])->assertSessionHasNoErrors();
        $this->assertSame([null, 4], [$knife->fresh()->held, $h->fresh()->apLeft()]);
        $this->act($player, $h, ['action' => 'pick_up', 'ground_item_id' => $ground->id, 'hand' => 'main'])->assertSessionHasNoErrors();
        $this->assertSame(0, $e->groundItems()->count());
        $picked = $hero->items()->where('name', '10mm Pistol')->firstOrFail();
        $this->assertSame(['main', 1], [$picked->held, $h->fresh()->apLeft()]);
        // an improvised object: needs a free hand and 3 AP (only 1 left)
        $this->act($player, $h, ['action' => 'pick_up', 'object' => 'a rock', 'hand' => 'off'])->assertSessionHasErrors('ap');
        $this->act($gm, $h, ['action' => 'adjust_ap', 'delta' => 2])->assertSessionHasNoErrors();
        $this->act($player, $h, ['action' => 'pick_up', 'object' => 'a rock', 'hand' => 'off'])->assertSessionHasNoErrors();
        $this->assertSame('off', $hero->items()->where('name', 'a rock')->value('held'));
    }

    public function test_a_crippled_arm_cant_hold_anything(): void
    {
        [$gm, $player, $e, $h, , $hero] = $this->fight();
        $pistol = $this->give($hero, '10mm Pistol');
        $hero->update(['hp_current' => [...$hero->hp_current, 'right_arm' => 0]]);
        $this->assertSame(['main'], Hands::crippledHands($hero->fresh()));
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);
        $this->act($player, $h, ['action' => 'draw', 'item_id' => $pistol->id, 'hand' => 'main'])->assertSessionHasErrors('draw');
        $this->act($player, $h, ['action' => 'draw', 'item_id' => $pistol->id, 'hand' => 'off'])->assertSessionHasNoErrors();
    }

    public function test_attacks_draw_for_free_spend_ap_and_take_the_off_hand_penalty(): void
    {
        $this->fixedDice(1);
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $machete = $this->give($hero, 'Machete');
        $knife = $this->give($hero, 'Knife');
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);

        $this->actingAs($player)->post("/encounters/{$e->id}/attacks", ['actor_id' => $h->id, 'target_id' => $r->id])->assertSessionHasNoErrors();
        $attack = Attack::firstOrFail();
        $this->actingAs($player)->patch("/attacks/{$attack->id}", ['op' => 'weapon', 'key' => "item:{$machete->id}"])->assertSessionHasNoErrors();
        $attack->refresh();
        $this->assertSame([2, true, 'main'], [$attack->setup['ap'], $attack->setup['weapon']['draw'], $attack->setup['weapon']['hand']]);
        $this->actingAs($player)->post("/attacks/{$attack->id}/roll", ['version' => $attack->version]);
        $this->actingAs($gm)->post("/attacks/{$attack->id}/roll", ['version' => $attack->version])->assertSessionHasNoErrors();
        $this->assertSame('main', $machete->fresh()->held);   // drawn as part of the attack, for free
        $this->assertSame(4, $h->fresh()->apLeft());           // only the swing's 2 AP
        $this->assertStringContainsString('Drew Machete', $attack->fresh()->result['notes'][0]);

        // second weapon goes in the off hand, with the 1d10 penalty
        $this->actingAs($player)->post("/encounters/{$e->id}/attacks", ['actor_id' => $h->id, 'target_id' => $r->id]);
        $second = Attack::where('status', Attack::SETUP)->firstOrFail();
        $this->actingAs($player)->patch("/attacks/{$second->id}", ['op' => 'weapon', 'key' => "item:{$knife->id}"]);
        $second->refresh();
        $this->assertSame('off', $second->setup['weapon']['hand']);
        $this->assertTrue(collect($second->tags)->contains('key', 'off_hand'));
        // …unless they're Ambidextrous
        $hero->update(['traits' => [GameTrait::where('name', 'Ambidextrous')->value('id')]]);
        $this->actingAs($player)->patch("/attacks/{$second->id}", ['op' => 'weapon', 'key' => "item:{$knife->id}"]);
        $this->assertFalse(collect($second->fresh()->tags)->contains('key', 'off_hand'));

        // not enough AP: nobody can press Roll
        $h->update(['ap_spent' => 5]);
        $second->refresh();
        $this->actingAs($player)->post("/attacks/{$second->id}/roll", ['version' => $second->version])->assertSessionHasErrors('attack');
    }

    public function test_movement_cover_and_stance(): void
    {
        [$gm, $player, $e, $h, , $hero] = $this->fight();
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);

        $this->act($player, $h, ['action' => 'cover', 'level' => 'half'])->assertSessionHasNoErrors();
        $this->assertTrue($hero->statusEffects()->where('key', 'half_cover')->exists());
        $this->act($player, $h, ['action' => 'move', 'mode' => 'walk', 'ap' => 2])->assertSessionHasNoErrors();
        $h->refresh();
        $this->assertSame([2, 4, 2], [$h->move_walk, $h->apLeft(), $h->sharedMovement()]);
        $this->assertFalse($hero->statusEffects()->where('key', 'half_cover')->exists()); // moved out of cover
        $this->assertStringContainsString('moves 2" (10ft)', $e->actions()->latest('id')->value('summary'));

        // kneel on the move (from the movement already bought), then prone with a bonus action
        $this->act($player, $h, ['action' => 'stance', 'to' => 'kneeling', 'pay' => 'movement'])->assertSessionHasNoErrors();
        $h->refresh();
        $this->assertSame([4, 1], [$h->apLeft(), $h->sharedMovement()]);
        $this->act($player, $h, ['action' => 'stance', 'to' => 'prone', 'pay' => 'bonus'])->assertSessionHasNoErrors();
        $this->assertSame(1, $h->fresh()->bonus_used);
        $this->assertSame(['prone'], $hero->statusEffects()->pluck('key')->all());
        // prone: can't run, and standing up costs 3 AP (no bonus action)
        $this->act($player, $h, ['action' => 'move', 'mode' => 'run', 'ap' => 1])->assertSessionHasErrors('move');
        $this->act($player, $h, ['action' => 'stance', 'to' => 'standing', 'pay' => 'bonus'])->assertSessionHasErrors('stance');
        $this->act($player, $h, ['action' => 'stance', 'to' => 'standing'])->assertSessionHasNoErrors();
        $this->assertSame(1, $h->fresh()->apLeft());
        $this->assertSame([], $hero->statusEffects()->pluck('key')->all());
    }

    public function test_holding_ap_and_activating_it_later_in_the_round(): void
    {
        [$gm, $player, $e, $h, $r] = $this->fight('alternating');
        $this->actingAs($player)->post("/encounters/{$e->id}/pick", ['combatant_id' => $h->id])->assertSessionHasNoErrors();
        $this->act($player, $h, ['action' => 'move', 'mode' => 'walk', 'ap' => 2]);
        $this->act($player, $h, ['action' => 'hold', 'trigger' => 'shoot whoever comes round the corner'])->assertSessionHasNoErrors();
        $h->refresh();
        $this->assertSame([4, true], [$h->held_ap, $h->acted]);
        $this->assertNull($e->fresh()->current_combatant_id);
        $this->assertSame('overseer', $e->fresh()->next_side);

        // the raider's turn: Sola's player asks to act, the Overseer allows it
        $this->actingAs($gm)->post("/encounters/{$e->id}/pick", ['combatant_id' => $r->id]);
        $this->act($player, $h, ['action' => 'activate_held'])->assertForbidden();
        $this->act($player, $h, ['action' => 'request_held'])->assertSessionHasNoErrors();
        $this->assertTrue($h->fresh()->held_request);
        $this->act($gm, $h, ['action' => 'activate_held'])->assertSessionHasNoErrors();
        $e->refresh();
        $this->assertSame([$h->id, $r->id], [$e->current_combatant_id, $e->interrupted_id]);
        $this->assertSame([4, null], [$h->fresh()->apLeft(), $h->fresh()->held_ap]);
        // when Sola's done it's the raider's turn again
        $this->actingAs($player)->post("/encounters/{$e->id}/end-turn")->assertSessionHasNoErrors();
        $e->refresh();
        $this->assertSame([$r->id, null], [$e->current_combatant_id, $e->interrupted_id]);
    }

    public function test_held_ap_is_lost_when_the_round_ends(): void
    {
        [$gm, $player, $e, $h, $r] = $this->fight('alternating');
        $this->actingAs($player)->post("/encounters/{$e->id}/pick", ['combatant_id' => $h->id]);
        $this->act($player, $h, ['action' => 'hold'])->assertSessionHasNoErrors();
        $this->actingAs($gm)->post("/encounters/{$e->id}/pick", ['combatant_id' => $r->id]);
        $this->actingAs($gm)->post("/encounters/{$e->id}/end-turn");
        $this->assertSame(2, $e->fresh()->round);
        $this->assertNull($h->fresh()->held_ap);
        $this->assertTrue($e->actions()->where('summary', 'like', '%held AP (6) is lost%')->exists());
    }

    public function test_a_surprise_round_lets_one_team_act_first(): void
    {
        [$gm, $player, $e, $h, $r] = $this->fight('alternating');
        $this->actingAs($player)->patch("/encounters/{$e->id}", ['do' => 'surprise', 'team' => 'red'])->assertForbidden();
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'surprise', 'team' => 'red'])->assertSessionHasNoErrors();
        $e->refresh();
        $this->assertSame([0, 'red', 'overseer'], [$e->round, $e->surprise_team, $e->next_side]);

        // Sola is surprised: she can't be picked
        $this->actingAs($player)->post("/encounters/{$e->id}/pick", ['combatant_id' => $h->id])->assertSessionHasErrors('pick');
        $this->actingAs($gm)->post("/encounters/{$e->id}/pick", ['combatant_id' => $h->id])->assertSessionHasErrors('pick');
        $this->actingAs($gm)->post("/encounters/{$e->id}/pick", ['combatant_id' => $r->id])->assertSessionHasNoErrors();
        $this->actingAs($gm)->post("/encounters/{$e->id}/end-turn")->assertSessionHasNoErrors();

        // everyone on the red team has acted: round 1 starts normally, players first
        $e->refresh();
        $this->assertSame([1, null, 'players'], [$e->round, $e->surprise_team, $e->next_side]);
        $this->assertFalse($r->fresh()->acted);
        // too late for another surprise round
        $this->actingAs($player)->post("/encounters/{$e->id}/pick", ['combatant_id' => $h->id]);
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'surprise', 'team' => 'green'])->assertSessionHasErrors('surprise');
    }

    public function test_the_page_shows_hands_ap_and_the_ground(): void
    {
        [$gm, $player, $e, $h, , $hero] = $this->fight();
        $this->give($hero, '10mm Pistol', ['held' => 'main']);
        $this->give($hero, 'Hunting Rifle');
        $this->actingAs($player)->get("/encounters/{$e->id}")->assertInertia(fn ($p) => $p
            ->where('combatants.0.turn.hands.main.name', '10mm Pistol')
            ->where('combatants.0.turn.ap_left', 6)
            ->where('combatants.0.turn.stance', 'standing')
            ->where('combatants.0.turn.drawable.0.name', 'Hunting Rifle')
            ->has('ground')
            ->has('stanceCosts'));
    }

    /** An NPC from the compendium, added to a fresh draft encounter. */
    private function npc(string $block): Character
    {
        $gm = $this->gm();
        $draft = Encounter::create(['gm_id' => $gm->id, 'name' => 'Draft', 'status' => Encounter::DRAFT, 'initiative' => 'alternating']);
        app(\App\Services\EncounterBuilder::class)->addFromStatBlock($draft, \App\Models\StatBlock::where('name', $block)->firstOrFail(), $gm, 1, 'red');

        return Character::where('kind', 'npc')->latest('id')->firstOrFail();
    }

    public function test_npcs_start_with_their_first_weapon_drawn(): void
    {
        // Ambidextrous with a pair of swords: one in each hand
        $slicer = $this->npc('Raider Slicer');
        $this->assertTrue(Hands::ambidextrous($slicer));
        $held = Hands::held($slicer);
        $this->assertSame(['Scrap Sword', 'Scrap Sword'], [$held['main']?->name, $held['off']?->name]);
        $this->assertNotSame($held['main']->id, $held['off']->id);
        $this->assertSame(2, (int) $slicer->items()->where('name', 'Scrap Sword')->sum('quantity'));

        // and a pair of pistols
        $bomb = $this->npc('Raider Bombshell');
        $held = Hands::held($bomb);
        $this->assertStringContainsString('Pipe Machine Pistol', $held['main']->name);
        $this->assertStringContainsString('Pipe Machine Pistol', $held['off']->name);

        // natural weapons need no drawing: nothing in hand, but they're ready
        $roach = $this->npc('Radroach, Giant');
        $this->assertSame([null, null], array_values(array_map(fn ($i) => $i?->id, Hands::held($roach))));
        $e = Encounter::latest('id')->first();
        $c = $e->combatants()->with('character', 'encounter')->firstOrFail();
        $turn = \App\Services\TurnService::present($c);
        $this->assertSame(['Bite'], $turn['hands']['natural']->all());
        $this->assertSame('Bite', $turn['ready'][0]['name']);
    }

    public function test_npcs_made_before_drawn_weapons_get_their_stat_block_weapon(): void
    {
        $slicer = $this->npc('Raider Slicer');
        $slicer->items()->update(['held' => null]);
        // its loot gave it a knife first; the stat block lists the swords first
        $slicer->items()->create(['name' => 'Knife', 'category' => 'Weapons', 'equipped' => true, 'quantity' => 1]);
        app(\App\Services\StatBlockAttacks::class)->drawExisting($slicer);
        $held = Hands::held($slicer);
        $this->assertSame(['Scrap Sword', 'Scrap Sword'], [$held['main']?->name, $held['off']?->name]);
    }

    public function test_without_ambidextrous_only_one_is_drawn(): void
    {
        $c = $this->makeCharacter($this->player());
        $sword = $this->give($c, 'Machete', ['quantity' => 2]);
        $gun = $this->give($c, 'Hunting Rifle');
        Hands::drawFirst($c, [$gun, $sword]);
        $this->assertSame(['both', null], [$gun->fresh()->held, $sword->fresh()->held]); // a long gun: both hands
    }
}
