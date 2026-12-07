<?php

namespace Tests\Feature;

use App\Game\Dice;
use App\Game\Equipment;
use App\Models\Character;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\StatBlock;
use App\Services\EncounterBuilder;

class EncounterBuilderTest extends GameTestCase
{
    private function draft($gm): Encounter
    {
        $this->actingAs($gm)->post('/encounter-builder', ['name' => 'Gutsy ambush'])->assertRedirect();

        return Encounter::latest('id')->firstOrFail();
    }

    public function test_only_the_overseer_uses_the_builder(): void
    {
        $this->actingAs($this->player())->get('/encounter-builder')->assertForbidden();
        $gm = $this->gm();
        $draft = $this->draft($gm);
        $this->assertSame(Encounter::DRAFT, $draft->status);
        $this->actingAs($gm)->get("/encounter-builder/{$draft->id}")->assertOk()->assertInertia(fn ($p) => $p->component('builder/Show'));
        $this->actingAs($this->gm())->get("/encounter-builder/{$draft->id}")->assertForbidden(); // another Overseer's draft
    }

    public function test_stat_blocks_become_npcs_with_cr_xp_soak_skills_and_defense(): void
    {
        $gm = $this->gm();
        $draft = $this->draft($gm);
        $gutsy = StatBlock::where('name', 'Mr Gutsy')->firstOrFail();
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/stat-blocks", ['stat_block_id' => $gutsy->id, 'quantity' => 2, 'team' => 'red'])->assertSessionHasNoErrors();

        $npcs = Character::where('name', 'like', 'Mr Gutsy%')->orderBy('name')->get();
        $this->assertSame(['Mr Gutsy 1', 'Mr Gutsy 2'], $npcs->pluck('name')->all());
        $npc = $npcs->first();
        [$cr, $xp] = EncounterBuilder::parseCr($gutsy->cr);
        $this->assertSame([$cr, $xp], [$npc->cr, $npc->xp_value]);
        $this->assertSame('npc', $npc->kind);
        $this->assertSame($gm->id, $npc->user_id);
        $this->assertSame($gutsy->data['abilities']['P'], $npc->abilities['P']);
        $first = $gutsy->data['hit_locations'][0];
        $loc = array_values($npc->locations())[0];
        $this->assertSame([$first['hp'], $first['soak']], [$loc['max'], $loc['soak']]);
        // listed skill percentages are reproduced on the sheet
        $skill = array_key_first(array_filter($gutsy->data['skills'], fn ($v, $k) => \App\Services\CharacterBuilder::normaliseSkill($k), ARRAY_FILTER_USE_BOTH));
        $row = collect(\App\Game\Vdsg::skillTable($npc))->firstWhere('name', \App\Services\CharacterBuilder::normaliseSkill($skill));
        $this->assertSame($gutsy->data['skills'][$skill], $row['total']);
        $this->assertNotEmpty(collect(Equipment::defenseOptions($npc))->filter(fn ($o) => str_starts_with($o['label'], 'Defense dice')));

        $this->assertSame(['red' => ['count' => 2, 'xp' => 2 * $xp]], EncounterBuilder::teamXp($draft));
    }

    public function test_quick_npcs_existing_characters_edits_duplicates_and_removal(): void
    {
        $gm = $this->gm();
        $draft = $this->draft($gm);
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/quick", ['name' => 'Raider', 'kind' => 'npc', 'hp' => 10, 'locations' => 'Body:20/2', 'team' => 'red', 'xp_value' => 50, 'cr' => '1'])->assertSessionHasNoErrors();
        $raider = Combatant::whereHas('character', fn ($q) => $q->where('name', 'Raider'))->firstOrFail();
        $this->assertSame(2, $raider->character->locations()['body']['soak']);

        // a player's character joins the green team as they are
        $hero = $this->makeCharacter($this->player(), ['name' => 'Sola']);
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/characters", ['character_id' => $hero->id, 'team' => 'green'])->assertSessionHasNoErrors();

        // change CR / XP / team / reactions
        $this->actingAs($gm)->patch("/encounter-builder/combatants/{$raider->id}", ['xp_value' => 75, 'cr' => '2', 'reactions' => 2])->assertSessionHasNoErrors();
        $this->assertSame([75, '2', 2], [$raider->character->fresh()->xp_value, $raider->character->fresh()->cr, $raider->fresh()->reactions]);

        // duplicate copies stats and gear
        $raider->character->items()->create(['name' => 'Pipe Pistol', 'category' => 'Weapons', 'quantity' => 1, 'equipped' => true]);
        $this->actingAs($gm)->post("/encounter-builder/combatants/{$raider->id}/duplicate")->assertSessionHasNoErrors();
        $copy = Character::where('name', 'Raider 2')->firstOrFail();
        $this->assertSame(1, $copy->items()->where('name', 'Pipe Pistol')->count());
        $this->assertSame(['red' => ['count' => 2, 'xp' => 150], 'green' => ['count' => 1, 'xp' => 0]], EncounterBuilder::teamXp($draft));

        // removing an NPC made here deletes it; removing a player's character only takes them out
        $this->actingAs($gm)->delete('/encounter-builder/combatants/'.Combatant::where('character_id', $copy->id)->value('id'));
        $this->assertNull(Character::find($copy->id));
        $this->actingAs($gm)->delete('/encounter-builder/combatants/'.Combatant::where('character_id', $hero->id)->value('id'));
        $this->assertNotNull($hero->fresh());

        // the NPC sheet links back to the builder and lets the Overseer edit CR and XP there too
        $this->actingAs($gm)->get("/characters/{$raider->character_id}")->assertInertia(fn ($p) => $p->where('character.builder.0.id', $draft->id));
        $this->actingAs($gm)->patch("/characters/{$raider->character_id}", ['xp_value' => 90])->assertSessionHasNoErrors();
        $this->assertSame(90, $raider->character->fresh()->xp_value);
    }

    public function test_start_picks_the_party_and_who_takes_part(): void
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $second = $this->makeCharacter($player, ['name' => 'Benched']);
        $second->update(['party_id' => $party->id]);
        $draft = $this->draft($gm);
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/quick", ['name' => 'Raider', 'kind' => 'npc', 'hp' => 10, 'team' => 'red']);

        // only party characters can join
        $outsider = $this->makeCharacter($this->player());
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/start", [
            'party_id' => $party->id, 'initiative' => 'alternating', 'members' => [['character_id' => $outsider->id, 'team' => 'green']],
        ])->assertSessionHasErrors('members');

        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/start", [
            'party_id' => $party->id, 'initiative' => 'alternating', 'members' => [['character_id' => $hero->id, 'team' => 'green']],
        ])->assertRedirect("/encounters/{$draft->id}");
        $draft->refresh();
        $this->assertSame(['active', $party->id, 'alternating', 'players'], [$draft->status, $draft->party_id, $draft->initiative, $draft->next_side]);
        $this->assertSame(2, $draft->combatants()->count()); // Raider and Sola, not Benched
        $this->actingAs($player)->get("/encounters/{$draft->id}")->assertOk()->assertInertia(fn ($p) => $p->where('encounter.next_side', 'players'));
    }

    private function hostile(): array
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $friend = $this->makeCharacter($player, ['name' => 'Elliot']);
        $friend->update(['party_id' => $party->id]);
        $draft = $this->draft($gm);
        foreach (['Raider A', 'Raider B', 'Raider C'] as $name) {
            $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/quick", ['name' => $name, 'kind' => 'npc', 'hp' => 10, 'team' => 'red']);
        }
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/start", [
            'party_id' => $party->id, 'initiative' => 'alternating',
            'members' => [['character_id' => $hero->id, 'team' => 'green'], ['character_id' => $friend->id, 'team' => 'green']],
        ]);
        $c = fn ($name) => Combatant::whereHas('character', fn ($q) => $q->where('name', $name))->firstOrFail();

        return [$gm, $player, $draft->fresh(), $c];
    }

    public function test_alternating_initiative(): void
    {
        [$gm, $player, $e, $c] = $this->hostile();
        $pick = fn ($user, $who) => $this->actingAs($user)->post("/encounters/{$e->id}/pick", ['combatant_id' => $c($who)->id]);
        $end = fn ($user) => $this->actingAs($user)->post("/encounters/{$e->id}/end-turn");

        // players pick first; a player can't pick an NPC and can't pick on the Overseer's turn
        $pick($player, 'Raider A')->assertSessionHasErrors('pick');
        $pick($player, 'Sola')->assertSessionHasNoErrors();
        $this->assertSame($c('Sola')->id, $e->fresh()->current_combatant_id);
        $pick($player, 'Elliot')->assertSessionHasErrors('pick'); // Sola's still going
        $end($player)->assertSessionHasNoErrors();
        $this->assertSame('overseer', $e->fresh()->next_side);
        $pick($player, 'Elliot')->assertSessionHasErrors('pick');

        $pick($gm, 'Raider A'); $end($gm);
        $this->assertSame('players', $e->fresh()->next_side);
        $pick($player, 'Elliot'); $end($player);
        // the players are out of characters, so the Overseer finishes with her remaining NPCs
        $this->assertSame('overseer', $e->fresh()->next_side);
        $pick($gm, 'Raider B'); $end($gm);
        $this->assertSame('overseer', $e->fresh()->next_side);
        $pick($gm, 'Raider B')->assertSessionHasErrors('pick'); // already acted
        $pick($gm, 'Raider C'); $end($gm);

        // everyone has acted: new round, players first again, actions reset
        $e->refresh();
        $this->assertSame([2, 'players', null], [$e->round, $e->next_side, $e->current_combatant_id]);
        $this->assertSame(0, Combatant::where('encounter_id', $e->id)->where('acted', true)->count());
    }

    public function test_bonus_actions_and_reactions(): void
    {
        [$gm, $player, $e, $c] = $this->hostile();
        $sola = $c('Sola');
        $this->actingAs($player)->post("/combatants/{$sola->id}/bonus")->assertSessionHasNoErrors();
        $this->actingAs($player)->post("/combatants/{$sola->id}/bonus")->assertSessionHasErrors('bonus');
        $this->actingAs($player)->post('/combatants/'.$c('Raider A')->id.'/bonus')->assertForbidden();

        // defending uses the one reaction; after that the hit has to be taken
        $this->app->instance(Dice::class, new Dice(fn ($min, $max) => $min)); // every roll is a 1: attacks always hit
        $raider = $c('Raider A');
        $attack = function () use ($gm, $e, $raider, $sola) {
            $this->actingAs($gm)->post("/encounters/{$e->id}/attacks", ['actor_id' => $raider->id, 'target_id' => $sola->id])->assertSessionHasNoErrors();
            $a = \App\Models\Attack::where('status', 'setup')->latest('id')->firstOrFail();
            $this->actingAs($gm)->post("/attacks/{$a->id}/roll", ['version' => $a->version])->assertSessionHasNoErrors();

            return $a->fresh();
        };
        // a natural 1 is a critical: it can't be defended, so no reaction is used
        $this->assertNull($attack()->result['defense']);
        $this->assertSame(0, $sola->fresh()->reactions_used);

        // the Overseer can give extra reactions; defending never needs one
        $this->actingAs($gm)->patch("/combatants/{$sola->id}", ['reactions' => 2])->assertSessionHasNoErrors();
        $this->assertSame(2, $sola->fresh()->reactions);
        $sola->update(['reactions_used' => 2]);
        $this->actingAs($gm)->post("/encounters/{$e->id}/attacks", ['actor_id' => $raider->id, 'target_id' => $sola->id]);
        $this->assertTrue(collect(\App\Models\Attack::latest('id')->first()->tags)->firstWhere('id', 'defense')['on']);
        $sola->update(['reactions_used' => 1]);
        $this->actingAs($gm)->post('/encounters/'.$e->id.'/attacks', ['actor_id' => $c('Raider B')->id, 'target_id' => $sola->id]);
        $this->assertTrue(collect(\App\Models\Attack::latest('id')->first()->tags)->firstWhere('id', 'defense')['on']);
    }

    public function test_stat_block_loot_becomes_inventory(): void
    {
        $this->app->instance(Dice::class, new Dice(fn ($min, $max) => $max)); // every die rolls its maximum
        $gm = $this->gm();
        $draft = $this->draft($gm);
        $boss = StatBlock::where('name', 'Raider Boss')->firstOrFail();
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/stat-blocks", ['stat_block_id' => $boss->id, 'quantity' => 1, 'team' => 'red'])->assertSessionHasNoErrors();
        $npc = Character::where('name', 'Raider Boss')->firstOrFail();
        $items = $npc->items()->get()->keyBy('name');

        // worn gear is matched to the catalogue and equipped
        $this->assertTrue($items['Heavy Scrap Armour']->equipped);
        $this->assertNotNull($items['Heavy Scrap Armour']->item_id);
        // rolled quantities: "Stimpak (1d4)" → 4, "Caps (6d10+50)" → 110
        $this->assertSame(4, $items['Stimpak']->quantity);
        $this->assertSame(110, $npc->fresh()->caps);
        // ammunition by calibre, magazines counted in rounds: ".38 Rounds (2d6 20 round magazines)" → 12 × 20
        $this->assertSame(240, $items['.38 Smith & Wesson']->quantity);
        $this->assertSame('Ammunition', $items['.38 Smith & Wesson']->category);
        $this->assertSame(10, $items['9mm Parabellum']->quantity);
        $this->assertFalse($items->has('Caps'));

        // things not in the catalogue still come through, with their notes
        $albino = StatBlock::where('name', 'Radscorpion, Albino')->firstOrFail();
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/stat-blocks", ['stat_block_id' => $albino->id, 'quantity' => 1, 'team' => 'red']);
        $carapace = Character::where('name', 'Radscorpion, Albino')->firstOrFail()->items()->where('name', 'Albino Carapace')->firstOrFail();
        $this->assertSame('crafting, valuable', $carapace->notes);

        // loot can be rolled again from the builder
        $combatant = Combatant::where('character_id', $npc->id)->firstOrFail();
        $this->actingAs($gm)->post("/encounter-builder/combatants/{$combatant->id}/loot")->assertSessionHasNoErrors();
        $this->assertSame(8, $npc->items()->where('name', 'Stimpak')->value('quantity'));
        $this->assertSame(220, $npc->fresh()->caps);
    }

    public function test_stat_block_attacks_become_equipped_weapons(): void
    {
        $this->app->instance(Dice::class, new Dice(fn ($min, $max) => $max));
        $gm = $this->gm();
        $draft = $this->draft($gm);
        $add = fn (string $name) => $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/stat-blocks", ['stat_block_id' => StatBlock::where('name', $name)->value('id'), 'quantity' => 1, 'team' => 'red'])->assertSessionHasNoErrors();

        // a creature's claws and stinger are natural: equipped, with the stat block's numbers, not in the inventory
        $add('Radscorpion');
        $scorpion = Character::where('name', 'Radscorpion')->firstOrFail();
        $sheet = \App\Game\CharacterSheet::full($scorpion->fresh());
        $weapons = collect($sheet['weapons'])->keyBy('name');
        $this->assertSame(['Pincer', 'Stinger'], $weapons->keys()->sort()->values()->all());
        $this->assertTrue($weapons['Pincer']['natural']);
        $this->assertSame('Unarmed', $weapons['Pincer']['skill']);
        $this->assertSame('1d8+4', $weapons['Pincer']['damage']);
        $this->assertSame('1d8+4n', $weapons['Pincer']['damage_text']);
        $this->assertSame('2', $weapons['Pincer']['details']['action point cost']);
        $this->assertSame('1d8', $weapons['Pincer']['details']['parry die']);
        $this->assertFalse(collect($sheet['items'])->contains('name', 'Pincer'));
        $this->assertSame(0, $sheet['slots']['used']); // natural weapons take no weapon slot

        // natural weapons stay put
        $pincer = $scorpion->items()->where('name', 'Pincer')->firstOrFail();
        $this->actingAs($gm)->patch("/character-items/{$pincer->id}", ['equipped' => false])->assertSessionHasErrors('equipped');
        $this->assertThrows(fn () => app(\App\Services\ItemTransferService::class)->move($pincer, $this->makeCharacter($gm), 1), \Illuminate\Validation\ValidationException::class);

        // carried weapons are linked to the catalogue (lootable) but use the stat block's damage
        $add('Raider Badlander');
        $knife = Character::where('name', 'Raider Badlander')->firstOrFail()->items()->where('name', 'Knife')->firstOrFail();
        $this->assertTrue($knife->equipped);
        $this->assertNotNull($knife->item_id);
        $this->assertFalse($knife->isNatural());
        $this->assertSame('1d4n', $knife->stats()['damage']);
        $this->assertSame('Melee', \App\Game\CharacterSheet::weapon($knife)['skill']);

        // a weapon that's also in the loot is equipped from the loot: Tin Can Grenade (1d4) → 1 equipped, 3 in the pack
        $add('Raider Bone Breaker');
        $breaker = Character::where('name', 'Raider Bone Breaker')->firstOrFail();
        $grenades = $breaker->items()->whereRaw('lower(name) = ?', ['tin can grenade'])->get()->sortBy('quantity');
        $this->assertSame([[true, 1], [false, 3]], $grenades->map(fn ($g) => [$g->equipped, $g->quantity])->values()->all());
        // non-attacks (Defensive Stance, Bull Rush) aren't weapons
        $this->assertFalse($breaker->items()->where('name', 'Defensive Stance')->exists());

        // duplicates keep their attacks
        $copy = app(EncounterBuilder::class)->duplicate(Combatant::where('character_id', $scorpion->id)->firstOrFail());
        $this->assertSame('1d8+4n', $copy->character->items()->where('name', 'Pincer')->firstOrFail()->stats()['damage']);
    }

    public function test_npcs_stay_off_the_characters_page_and_deleting_one_returns_to_the_builder(): void
    {
        $gm = $this->gm();
        $mine = $this->makeCharacter($gm, ['name' => 'Ramona Vault']);
        $draft = $this->draft($gm);
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/stat-blocks", ['stat_block_id' => StatBlock::where('name', 'Radroach')->value('id'), 'quantity' => 1, 'team' => 'red']);
        $roach = Character::where('name', 'Radroach')->firstOrFail();

        $this->actingAs($gm)->get('/characters')->assertInertia(fn ($p) => $p
            ->where('characters', fn ($list) => collect($list)->pluck('name')->contains('Ramona Vault') && ! collect($list)->pluck('name')->contains('Radroach')));

        $this->actingAs($gm)->delete("/characters/{$roach->id}")->assertRedirect("/encounter-builder/{$draft->id}");
        $this->assertModelMissing($roach);
        $this->actingAs($gm)->delete("/characters/{$mine->id}")->assertRedirect('/characters');
    }

    public function test_save_encounter_goes_back_to_the_list(): void
    {
        $gm = $this->gm();
        $draft = $this->draft($gm);
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/save", ['name' => 'Gate ambush', 'notes' => 'Night, rain'])
            ->assertRedirect('/encounter-builder')->assertSessionHas('success', 'Gate ambush saved.');
        $this->assertSame(['Gate ambush', 'Night, rain', Encounter::DRAFT], [$draft->fresh()->name, $draft->fresh()->notes, $draft->fresh()->status]);
        $this->actingAs($this->gm())->post("/encounter-builder/{$draft->id}/save", ['name' => 'Mine now'])->assertForbidden();
    }

    public function test_continue_and_reset_a_started_encounter(): void
    {
        [$gm, $player, $encounter, $c] = $this->hostile();
        $sola = $c('Sola')->character;
        $raider = $c('Raider A')->character;
        $raiderItems = fn () => $raider->items()->get()->map(fn ($i) => [$i->name, $i->quantity, $i->equipped])->sort()->values()->all();
        $raider->items()->create(['name' => 'Pipe pistol ammo', 'category' => 'Ammo', 'quantity' => 12]);
        $c('Raider A')->snapshot();
        $startItems = $raiderItems();
        $raiderHp = $raider->fresh()->hp_current;

        // a messy fight: the raider is hurt, bleeding, has spent ammo and picked something up
        $raider->update(['hp_current' => array_map(fn () => 1, $raider->hp_current), 'rads' => 40]);
        $raider->statusEffects()->create(['key' => 'bleeding', 'name' => 'Bleeding', 'die_size' => 6, 'die_value' => 4]);
        $raider->items()->where('name', 'Pipe pistol ammo')->update(['quantity' => 3]);
        $raider->items()->create(['name' => 'Sola\'s hat', 'category' => 'Loot', 'quantity' => 1]);
        // Sola is hurt and loots the raider: none of this may be undone
        $sola->update(['hp_current' => array_map(fn ($v) => max(0, $v - 5), $sola->hp_current), 'rads' => 300, 'caps' => $sola->caps + 99]);
        $sola->items()->create(['name' => 'Raider ear', 'category' => 'Loot', 'quantity' => 1]);
        $sola->refresh();
        $solaAfter = [$sola->hp_current, $sola->rads, $sola->caps, $sola->items()->count()];
        $encounter->update(['round' => 3, 'next_side' => 'overseer']);
        $c('Raider A')->update(['acted' => true, 'reactions_used' => 1]);
        // a player's character joins mid-fight
        $late = $this->makeCharacter($player, ['name' => 'Latecomer']);
        $late->update(['party_id' => $encounter->party_id]);
        $this->actingAs($gm)->post("/encounters/{$encounter->id}/combatants", ['character_ids' => [$late->id], 'team' => 'green']);
        $this->assertFalse($c('Latecomer')->planned);
        $late->update(['rads' => 50]);
        // the Overseer ends it, then picks it back up
        $this->actingAs($gm)->patch("/encounters/{$encounter->id}", ['do' => 'end']);
        $this->actingAs($gm)->post("/encounter-builder/{$encounter->id}/resume")->assertRedirect("/encounters/{$encounter->id}");
        $this->assertSame(['active', 3], [$encounter->fresh()->status, $encounter->fresh()->round]);

        // reset: back to Ready to run with only the planned NPCs, fresh
        $this->actingAs($player)->post("/encounter-builder/{$encounter->id}/reset")->assertForbidden();
        $this->actingAs($gm)->post("/encounter-builder/{$encounter->id}/reset")
            ->assertRedirect('/encounter-builder')->assertSessionHas('success', "{$encounter->name} is back in Ready to run.");
        $encounter->refresh();
        $this->assertSame([Encounter::DRAFT, null, 1, null, null], [$encounter->status, $encounter->party_id, $encounter->round, $encounter->next_side, $encounter->current_combatant_id]);
        $this->assertSame(0, $encounter->actions()->count());
        $this->assertEqualsCanonicalizing(['Raider A', 'Raider B', 'Raider C'], $encounter->combatants()->with('character')->get()->pluck('character.name')->all());
        $this->assertSame([false, 0, null], [$c('Raider A')->acted, $c('Raider A')->reactions_used, $c('Raider A')->start_state]);

        $raider->refresh();
        $this->assertEquals($raiderHp, $raider->hp_current);
        $this->assertSame(0, $raider->rads);
        $this->assertSame(0, $raider->statusEffects()->count());
        $this->assertSame($startItems, $raiderItems()); // ammo back to 12, the hat gone

        // players' characters are exactly as the fight left them
        $sola->refresh();
        $this->assertSame($solaAfter, [$sola->hp_current, $sola->rads, $sola->caps, $sola->items()->count()]);
        $this->assertSame(50, $late->fresh()->rads);

        // it can be started again like any draft
        $this->actingAs($gm)->get('/encounter-builder')->assertInertia(fn ($p) => $p->where('drafts.0.id', $encounter->id)->where('running', []));
        $this->actingAs($gm)->post("/encounter-builder/{$encounter->id}/start", [
            'party_id' => $sola->party_id, 'initiative' => 'overseer', 'members' => [['character_id' => $sola->id, 'team' => 'green']],
        ])->assertRedirect("/encounters/{$encounter->id}");
        $this->assertSame(4, $encounter->combatants()->count());

        // drafts can't be continued or reset
        $draft = $this->draft($gm);
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/reset")->assertStatus(422);
    }

    public function test_a_player_character_planned_in_the_builder_stays_after_a_reset(): void
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $draft = $this->draft($gm);
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/characters", ['character_id' => $hero->id, 'team' => 'green']);
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/quick", ['name' => 'Gecko', 'kind' => 'npc', 'hp' => 8, 'team' => 'red']);
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/start", ['party_id' => $party->id, 'initiative' => 'overseer', 'members' => []]);
        $hero->update(['rads' => 20]);

        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/reset");
        $this->assertEqualsCanonicalizing([$hero->name, 'Gecko'], $draft->combatants()->with('character')->get()->pluck('character.name')->all());
        $this->assertSame(20, $hero->fresh()->rads);
    }

    public function test_started_list_offers_continue_and_reset(): void
    {
        [$gm, , $encounter] = $this->hostile();
        $this->actingAs($gm)->get('/encounter-builder')->assertInertia(fn ($p) => $p->where('running.0.id', $encounter->id));
    }

    public function test_player_characters_and_npcs_are_told_apart_and_the_players_page_lists_only_player_characters(): void
    {
        $gm = $this->gm();
        $mine = $this->makeCharacter($gm, ['name' => 'Overseer PC']);
        $this->assertSame([Character::PC, true, false], [$mine->kind, $mine->isPlayerCharacter(), $mine->isNpc()]);
        $draft = $this->draft($gm);
        $block = StatBlock::orderBy('id')->first();
        $this->actingAs($gm)->post("/encounter-builder/{$draft->id}/stat-blocks", ['stat_block_id' => $block->id, 'quantity' => 2, 'team' => 'red']);
        $npcs = Character::where('user_id', $gm->id)->where('id', '!=', $mine->id)->get();
        $this->assertCount(2, $npcs);
        $this->assertTrue($npcs->every->isNpc());

        $this->actingAs($gm)->get('/players')->assertInertia(fn ($p) => $p
            ->where('users.0.characters', fn ($cs) => collect($cs)->pluck('name')->all() === ['Overseer PC']));
        $this->assertSame(['Overseer PC'], Character::playerCharacters()->pluck('name')->all());
    }
}
