<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Item;
use App\Models\Party;

class PartyTest extends GameTestCase
{
    public function test_overseer_invites_and_player_joins_with_a_character(): void
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $this->assertSame($party->id, $hero->party_id);
        $this->actingAs($player)->get("/parties/{$party->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->component('parties/Show')->has('mine', 1)->where('mine.0.name', 'Sola')->where('isOverseer', false));
        $this->actingAs($gm)->get("/parties/{$party->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->has('others', 1)->where('isOverseer', true));
    }

    public function test_players_cannot_create_parties_or_see_parties_they_are_not_in(): void
    {
        [$gm, $player, $party] = $this->partyWithPlayer();
        $this->actingAs($player)->post('/parties', ['name' => 'Mine'])->assertForbidden();
        $this->actingAs($this->player())->get("/parties/{$party->id}")->assertForbidden();
    }

    public function test_vehicles_and_mounts_are_characters_and_share_inventory(): void
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $this->actingAs($player)->post("/parties/{$party->id}/entities", ['name' => 'Brahmin cart', 'kind' => 'vehicle', 'locations' => 'Frame:40, Wheels:20'])->assertSessionHasNoErrors();
        $this->actingAs($player)->post("/parties/{$party->id}/entities", ['name' => 'Dogmeat', 'kind' => 'pet', 'hp' => 12])->assertSessionHasNoErrors();
        $this->actingAs($player)->post("/parties/{$party->id}/entities", ['name' => 'Raider', 'kind' => 'npc'])->assertSessionHasErrors('kind');

        $cart = Character::where('name', 'Brahmin cart')->firstOrFail();
        $this->assertSame(['frame' => 40, 'wheels' => 20], $cart->hp_current);
        $this->assertSame(12, Character::where('name', 'Dogmeat')->first()->hp_current['head']);

        // a second player in the party can load the cart and take things back out
        $other = $this->player();
        $party->users()->attach($other->id, ['status' => 'joined']);
        $theirs = $this->makeCharacter($other, ['name' => 'Elliot']);
        $theirs->update(['party_id' => $party->id]);
        $this->actingAs($other)->post("/characters/{$theirs->id}/items", ['name' => 'Scrap Metal', 'quantity' => 4])->assertSessionHasNoErrors();
        $row = CharacterItem::where('character_id', $theirs->id)->where('name', 'Scrap Metal')->first();
        $this->actingAs($other)->post("/character-items/{$row->id}/send", ['to_character_id' => $cart->id, 'quantity' => 4])->assertSessionHasNoErrors();
        $this->assertSame(4, $cart->items()->where('name', 'Scrap Metal')->first()->quantity);
        $inCart = $cart->items()->first();
        $this->actingAs($player)->post("/character-items/{$inCart->id}/send", ['to_character_id' => $hero->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->assertSame(3, $inCart->fresh()->quantity);

        $this->actingAs($player)->get("/parties/{$party->id}")->assertInertia(fn ($p) => $p->has('vehicles', 1)->has('mine', 2));
    }

    public function test_status_effects_damage_and_radiation(): void
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $this->actingAs($gm)->post("/characters/{$hero->id}/effects", ['key' => 'bleeding'])->assertSessionHasNoErrors();
        $this->actingAs($player)->post("/characters/{$hero->id}/effects", ['name' => 'Well rested', 'positive' => true, 'die_size' => 6])->assertSessionHasNoErrors();
        $this->assertSame(2, $hero->statusEffects()->count());

        $max = $hero->hpMax();
        $this->actingAs($gm)->post("/characters/{$hero->id}/adjust", ['type' => 'damage', 'amount' => (string) $max, 'location' => 'left_arm'])->assertSessionHasNoErrors();
        $hero->refresh();
        $this->assertSame(0, $hero->hp_current['left_arm']);
        $this->assertTrue($hero->statusEffects()->where('key', 'crippled')->where('location', 'left_arm')->exists());

        $this->actingAs($gm)->post("/characters/{$hero->id}/adjust", ['type' => 'rads', 'amount' => '15'])->assertSessionHasNoErrors();
        $this->assertSame(15, $hero->fresh()->rads);

        // healing the limb clears the crippled condition
        $this->actingAs($player)->post("/characters/{$hero->id}/adjust", ['type' => 'heal', 'amount' => '3', 'location' => 'left_arm'])->assertSessionHasNoErrors();
        $this->assertFalse($hero->statusEffects()->where('key', 'crippled')->exists());

        // other players can't touch someone else's sheet
        $this->actingAs($this->player())->post("/characters/{$hero->id}/adjust", ['type' => 'damage', 'amount' => '1', 'location' => 'head'])->assertForbidden();
    }

    public function test_armour_soaks_damage_and_loses_its_own_hp(): void
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $leather = Item::where('name', 'Leather Armour')->firstOrFail(); // torso soak 2, hp 50
        $this->actingAs($player)->post("/characters/{$hero->id}/items", ['item_id' => $leather->id, 'quantity' => 1]);
        $row = $hero->items()->where('item_id', $leather->id)->first();
        $this->actingAs($player)->patch("/character-items/{$row->id}", ['equipped' => true])->assertSessionHasNoErrors();
        $before = $hero->fresh()->hp_current['torso'];
        $this->actingAs($gm)->post("/characters/{$hero->id}/adjust", ['type' => 'damage', 'amount' => '5', 'location' => 'torso']);
        $this->assertSame($before - 3, $hero->fresh()->hp_current['torso']);
        $this->assertSame(48, $row->fresh()->condition['torso']);
    }

    public function test_weapon_slots_grow_with_armour_and_holsters(): void
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $pistols = Item::where('category', 'Weapons')->where('section', 'Handguns')->limit(3)->get();
        $holster = Item::where('name', 'Pistol Holster')->firstOrFail();
        foreach ([...$pistols, $holster] as $item) {
            $this->actingAs($player)->post("/characters/{$hero->id}/items", ['item_id' => $item->id, 'quantity' => 1]);
        }
        $row = fn ($item) => $hero->items()->where('item_id', $item->id)->first();
        $this->actingAs($player)->patch('/character-items/'.$row($pistols[0])->id, ['equipped' => true])->assertSessionHasNoErrors();
        $this->actingAs($player)->patch('/character-items/'.$row($pistols[1])->id, ['equipped' => true])->assertSessionHasNoErrors();
        $this->actingAs($player)->patch('/character-items/'.$row($pistols[2])->id, ['equipped' => true])->assertSessionHasErrors('equipped');
        // a pistol holster adds a handgun slot
        $this->actingAs($player)->patch('/character-items/'.$row($holster)->id, ['equipped' => true])->assertSessionHasNoErrors();
        $this->actingAs($player)->patch('/character-items/'.$row($pistols[2])->id, ['equipped' => true])->assertSessionHasNoErrors();
        // and can't be taken off while all three are equipped
        $this->actingAs($player)->patch('/character-items/'.$row($holster)->id, ['equipped' => false])->assertSessionHasErrors('equipped');
        // five holsters is one too many
        $this->actingAs($player)->patch('/character-items/'.$row($holster)->id, ['quantity' => 5])->assertSessionHasErrors('equipped');
    }

    public function test_overseer_can_add_a_members_character_but_players_cannot_add_others(): void
    {
        [$gm, $player, $party] = $this->partyWithPlayer();
        $second = $this->makeCharacter($player, ['name' => 'Second']);
        $this->actingAs($gm)->get("/parties/{$party->id}")
            ->assertInertia(fn ($p) => $p->where('looseCharacters', fn ($c) => collect($c)->pluck('name')->contains('Second')));
        $this->actingAs($gm)->post("/parties/{$party->id}/characters", ['character_id' => $second->id])->assertSessionHasNoErrors();
        $this->assertSame($party->id, $second->fresh()->party_id);

        // another player can't pull someone else's character in
        $other = $this->player();
        $party->users()->attach($other->id, ['status' => 'joined']);
        $third = $this->makeCharacter($player, ['name' => 'Third']);
        $this->actingAs($other)->post("/parties/{$party->id}/characters", ['character_id' => $third->id])->assertForbidden();
    }
}
