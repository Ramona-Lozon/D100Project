<?php

namespace Tests\Feature;

use App\Game\Ammo;
use App\Game\Dice;
use App\Models\Attack;
use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\Item;

/** Ammunition: magazines, reloading from the inventory, belt-fed and bows, NPC stat block guns. */
class AmmoTest extends GameTestCase
{
    private function fixedDice(int $value): void
    {
        $this->app->instance(Dice::class, new Dice(fn ($min, $max) => max($min, min($max, $value))));
    }

    private function fight(): array
    {
        [$gm, $player, $party, $hero] = $this->partyWithPlayer();
        $this->actingAs($gm)->post("/parties/{$party->id}/entities", ['name' => 'Raider', 'kind' => 'npc', 'hp' => 40])->assertSessionHasNoErrors();
        $raider = Character::where('name', 'Raider')->firstOrFail();
        $this->actingAs($gm)->post("/parties/{$party->id}/encounters", [
            'name' => 'Ambush', 'combatants' => [['character_id' => $hero->id, 'team' => 'green'], ['character_id' => $raider->id, 'team' => 'red']],
        ])->assertRedirect();
        $e = Encounter::firstOrFail();
        $h = Combatant::where('character_id', $hero->id)->first();
        $r = Combatant::where('character_id', $raider->id)->first();
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);

        return [$gm, $player, $e, $h->fresh(), $r, $hero];
    }

    private function give(Character $c, string $name, array $extra = []): CharacterItem
    {
        $item = Item::whereRaw('lower(name) = ?', [strtolower($name)])->firstOrFail();

        return $c->items()->create(['item_id' => $item->id, 'name' => $item->name, 'category' => $item->category, 'quantity' => 1, 'equipped' => true, ...$extra])->load('item');
    }

    private function shoot($player, $gm, Encounter $e, Combatant $h, Combatant $r, CharacterItem $w, string $mode)
    {
        $this->actingAs($player)->post("/encounters/{$e->id}/attacks", ['actor_id' => $h->id, 'target_id' => $r->id, 'weapon_key' => "item:{$w->id}", 'mode' => $mode]);
        $a = Attack::where('status', Attack::SETUP)->latest('id')->firstOrFail();
        $this->actingAs($player)->post("/attacks/{$a->id}/roll", ['version' => $a->version]);
        $res = $this->actingAs($gm)->post("/attacks/{$a->id}/roll", ['version' => $a->version]);
        if (in_array($a->fresh()->status, [Attack::CONFIRM], true)) {
            $this->actingAs($gm)->post("/attacks/{$a->id}/confirm");
        }

        return [$res, $a->fresh()];
    }

    public function test_ammo_types_match_the_inventory(): void
    {
        $this->assertSame(0, Ammo::score('MFC', 'Microfusion Cell (MFC)'));
        $this->assertSame(0, Ammo::score('12ga', '12 Guage Shotshell') === null ? 1 : 0);
        $this->assertNotNull(Ammo::score('.38', '.38 Smith & Wesson'));
        $this->assertNotNull(Ammo::score('.45 ACP', '.45 Automatic Colt Pistol'));
        $this->assertNotNull(Ammo::score('R. Bolts', 'Rebar Bolts'));
        $this->assertNull(Ammo::score('.45 ACP', '.45-70 Government'));
        $this->assertNull(Ammo::score('Bolts', 'Rebar Bolts'));
        $this->assertNull(Ammo::score('RS', 'Rebar Arrows'));
    }

    public function test_shots_use_the_magazine_and_reloading_takes_from_the_inventory(): void
    {
        $this->fixedDice(90); // misses: we're counting rounds
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $pistol = $this->give($hero, '10mm Pistol', ['held' => 'main']); // 12/10mm, 1-3 burst
        $info = Ammo::info($pistol);
        $this->assertSame(['type' => '10mm', 'capacity' => 12, 'fed' => false], $info);
        $this->assertSame(12, Ammo::loaded($hero, $pistol, $info)); // untouched: full
        $box = $this->give($hero, '10mm Auto', ['quantity' => 20, 'equipped' => false]);

        $this->shoot($player, $gm, $e, $h, $r, $pistol, 'single');
        $this->assertSame(11, $pistol->fresh()->loaded);
        [, $a] = $this->shoot($player, $gm, $e, $h, $r, $pistol, 'burst');
        $this->assertSame(8, $pistol->fresh()->loaded);
        $this->assertStringContainsString('3 10mm fired, 8 in the magazine', implode(' ', $a->result['notes']));

        // a burst from a nearly empty magazine is shorter; an empty one can't fire
        $pistol->update(['loaded' => 2]);
        $h->refresh()->update(['ap_spent' => 0]);
        [, $a] = $this->shoot($player, $gm, $e, $h, $r, $pistol, 'burst');
        $this->assertSame([0, 2], [$pistol->fresh()->loaded, $a->setup['bullets']]);
        $h->refresh()->update(['ap_spent' => 0]);
        [$res] = $this->shoot($player, $gm, $e, $h, $r, $pistol, 'single');
        $res->assertSessionHasErrors('attack');
        Attack::where('status', Attack::SETUP)->update(['status' => Attack::CANCELLED]);

        // reload: 3 AP, fills the magazine from the box
        $this->actingAs($player)->post("/combatants/{$h->id}/act", ['action' => 'reload', 'item_id' => $pistol->id])->assertSessionHasNoErrors();
        $this->assertSame([12, 8], [$pistol->fresh()->loaded, $box->fresh()->quantity]);
        $this->assertStringContainsString('reloads 10mm Pistol with 12 10mm (12/12, 8 spare)', $e->actions()->latest('id')->value('summary'));
        // full, or nothing left to load
        $this->actingAs($player)->post("/combatants/{$h->id}/act", ['action' => 'reload', 'item_id' => $pistol->id])->assertSessionHasErrors('reload');
        $pistol->update(['loaded' => 0]);
        $box->delete();
        $h->refresh()->update(['ap_spent' => 0]);
        $this->actingAs($player)->post("/combatants/{$h->id}/act", ['action' => 'reload', 'item_id' => $pistol->id])->assertSessionHasErrors('reload');
    }

    public function test_bows_take_each_arrow_from_the_inventory(): void
    {
        $this->fixedDice(90);
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $bow = $this->give($hero, 'Scrap Bow', ['held' => 'both']); // Loading: reload is part of the shot
        $this->assertTrue(Ammo::info($bow)['fed']);
        [$res] = $this->shoot($player, $gm, $e, $h, $r, $bow, 'single');
        $res->assertSessionHasErrors('attack'); // no arrows
        Attack::where('status', Attack::SETUP)->update(['status' => Attack::CANCELLED]);
        $arrows = $this->give($hero, 'Arrows', ['quantity' => 3, 'equipped' => false]);
        $this->shoot($player, $gm, $e, $h, $r, $bow, 'single');
        $this->assertSame(2, $arrows->fresh()->quantity);
    }

    public function test_npc_stat_block_guns_know_their_ammo(): void
    {
        $gm = $this->gm();
        $draft = Encounter::create(['gm_id' => $gm->id, 'name' => 'Draft', 'status' => Encounter::DRAFT, 'initiative' => 'alternating']);
        app(\App\Services\EncounterBuilder::class)->addFromStatBlock($draft, \App\Models\StatBlock::where('name', 'Raider Bombshell')->firstOrFail(), $gm, 1, 'red');
        $gun = Character::where('kind', 'npc')->latest('id')->firstOrFail()->items()->with('item')->where('name', 'like', '%Machine Pistol%')->firstOrFail();
        $this->assertSame(['type' => '.38', 'capacity' => 20, 'fed' => false], Ammo::info($gun)); // "(.38/20)"
    }
}
