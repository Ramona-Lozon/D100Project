<?php

namespace Tests\Feature;

use App\Game\Combat;
use App\Game\Dice;
use App\Models\Attack;
use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\GameTrait;
use App\Models\Item;

/** Melee, ranged and improvised weapon actions: charge, throw, off-hand, burst, aim, rest, mount, dual, run & gun. */
class WeaponActionsTest extends GameTestCase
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
            'name' => 'Raider', 'kind' => 'npc', 'abilities' => ['A' => 4, 'S' => 6, 'L' => 3], 'hp' => 40,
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

    private function give(Character $c, string $name, array $extra = []): CharacterItem
    {
        $item = Item::whereRaw('lower(name) = ?', [strtolower($name)])->firstOrFail();

        return $c->items()->create(['item_id' => $item->id, 'name' => $item->name, 'category' => $item->category, 'quantity' => 1, 'equipped' => true, ...$extra])->load('item');
    }

    private function act($user, Combatant $c, array $data)
    {
        return $this->actingAs($user)->post("/combatants/{$c->id}/act", $data);
    }

    /** Start an attack with a weapon and mode, and both sides press Roll. */
    private function attack($player, $gm, Encounter $e, Combatant $h, Combatant $r, CharacterItem $w, string $mode): Attack
    {
        $this->actingAs($player)->post("/encounters/{$e->id}/attacks", ['actor_id' => $h->id, 'target_id' => $r->id, 'weapon_key' => "item:{$w->id}", 'mode' => $mode])->assertSessionHasNoErrors();
        $attack = Attack::where('status', Attack::SETUP)->latest('id')->firstOrFail();
        $this->assertSame($mode, $attack->setup['mode']['key']);

        return $attack;
    }

    private function roll($player, $gm, Attack $attack)
    {
        $attack->refresh();
        $this->actingAs($player)->post("/attacks/{$attack->id}/roll", ['version' => $attack->version]);

        return $this->actingAs($gm)->post("/attacks/{$attack->id}/roll", ['version' => $attack->version]);
    }

    private function tag(Attack $a, string $key): ?array
    {
        return collect($a->fresh()->tags)->firstWhere('key', $key);
    }

    public function test_a_versatile_weapon_in_two_hands_and_a_charging_attack(): void
    {
        $this->fixedDice(1);
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $bat = $this->give($hero, 'Baseball Bat');
        $a = $this->attack($player, $gm, $e, $h, $r, $bat, 'swing2');
        $this->assertStringStartsWith('1d8', $a->setup['damage']); // versatile (1d8) in two hands
        $this->assertSame('both', collect($a->setup['mode'])->get('hands'));

        // charging needs movement first; then the walk pays for the swing
        $this->actingAs($player)->patch("/attacks/{$a->id}", ['op' => 'mode', 'key' => 'charge']);
        $this->roll($player, $gm, $a)->assertSessionHasErrors('attack');
        $this->act($player, $h, ['action' => 'move', 'mode' => 'run', 'ap' => 2])->assertSessionHasNoErrors();
        $this->roll($player, $gm, $a)->assertSessionHasNoErrors();
        $this->assertNotNull($this->tag($a, 'charge'));
        $h->refresh();
        $this->assertSame([3, 2, 'main'], [$h->apLeft(), $h->move_shared, $bat->fresh()->held]); // 3 AP swing: 2 from the run, 1 fresh
    }

    public function test_throwing_a_weapon_uses_throw_and_leaves_it_on_the_ground(): void
    {
        $this->fixedDice(90); // miss
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $knife = $this->give($hero, 'Throwing knife', ['held' => 'main']);
        $a = $this->attack($player, $gm, $e, $h, $r, $knife, 'thrown');
        $this->assertSame(['Throw', 3], [$a->setup['skill'], $a->setup['ap']]);
        $this->roll($player, $gm, $a)->assertSessionHasNoErrors();
        $this->assertNull(CharacterItem::find($knife->id));
        $this->assertSame('Throwing knife', $e->groundItems()->value('name'));
    }

    public function test_the_off_hand_bonus_swing(): void
    {
        $this->fixedDice(1);
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $machete = $this->give($hero, 'Machete', ['held' => 'main']);
        $knife = $this->give($hero, 'Knife', ['held' => 'off']);

        // only after attacking with the main weapon
        $bonus = $this->attack($player, $gm, $e, $h, $r, $knife, 'off_hand');
        $this->roll($player, $gm, $bonus)->assertSessionHasErrors('attack');
        $this->actingAs($player)->post("/attacks/{$bonus->id}/cancel");
        $main = $this->attack($player, $gm, $e, $h, $r, $machete, 'swing');
        $this->roll($player, $gm, $main)->assertSessionHasNoErrors();
        $this->actingAs($gm)->post("/attacks/{$main->id}/confirm");

        $bonus = $this->attack($player, $gm, $e, $h, $r, $knife, 'off_hand');
        $this->assertSame(0, $bonus->setup['ap']);
        $this->assertNotNull($this->tag($bonus, 'off_hand'));
        $this->roll($player, $gm, $bonus)->assertSessionHasNoErrors();
        $h->refresh();
        $this->assertSame([4, 1], [$h->apLeft(), $h->bonus_used]); // only the machete's 2 AP; bonus action used
        $this->actingAs($gm)->post("/attacks/{$bonus->id}/confirm");
        // no bonus action left for another one
        $again = $this->attack($player, $gm, $e, $h, $r, $knife, 'off_hand');
        $this->roll($player, $gm, $again)->assertSessionHasErrors('attack');

        // Ambidextrous: free once a turn, no penalty, bonus action untouched
        $this->actingAs($player)->post("/attacks/{$again->id}/cancel");
        $hero->update(['traits' => [GameTrait::where('name', 'Ambidextrous')->value('id')]]);
        $h->refresh()->update(['bonus_used' => 0]);
        $free = $this->attack($player, $gm, $e, $h, $r, $knife, 'off_hand');
        $this->assertNull($this->tag($free, 'off_hand'));
        $this->roll($player, $gm, $free)->assertSessionHasNoErrors();
        $this->assertSame(0, $h->fresh()->bonus_used);
        $this->assertTrue($h->fresh()->prep['offhand_used']);
    }

    public function test_burst_fire_rolls_bullet_dice_and_cascades_hit_locations(): void
    {
        $this->fixedDice(6); // d100 06 → right arm? (d10 6 = left arm); bullet dice all 6
        [$gm, $player, $e, $h, $r, $hero, $raider] = $this->fight();
        $pistol = $this->give($hero, '10mm Pistol', ['held' => 'main']);
        $a = $this->attack($player, $gm, $e, $h, $r, $pistol, 'burst');
        $this->assertSame([3, 3], [$a->setup['ap'], $a->setup['bullets']]);
        $this->assertNotNull($this->tag($a, 'burst'));
        $this->roll($player, $gm, $a)->assertSessionHasNoErrors();
        $result = $a->fresh()->result;
        $this->assertSame(['fired' => 3, 'rolls' => [6, 6], 'need' => 6, 'landed' => 3], $result['bullets']);
        $this->assertCount(3, $result['hits']);
        $first = $result['hits'][0]['location'];
        $this->assertSame(Combat::burstLocations($raider, $first, 3), array_column($result['hits'], 'location'));

        $hp = array_sum($raider->fresh()->hp_current);
        $this->actingAs($gm)->post("/attacks/{$a->id}/confirm")->assertSessionHasNoErrors();
        $this->assertSame($hp - $result['damage']['total'], array_sum($raider->fresh()->hp_current));
    }

    public function test_the_hit_location_cascade(): void
    {
        $c = $this->makeCharacter($this->player());
        $this->assertSame(['head', 'head', 'right_arm', 'torso', 'right_arm', 'torso'], Combat::burstLocations($c, 'head', 6));
        $this->assertSame(['left_arm', 'left_arm', 'torso', 'head', 'torso', 'left_arm'], Combat::burstLocations($c, 'left_arm', 6));
        $this->assertSame(['right_leg', 'right_leg', 'torso', 'right_arm', 'head'], Combat::burstLocations($c, 'right_leg', 5));
        $this->assertSame(['torso', 'torso'], Combat::burstLocations($c, 'torso', 2));
    }

    public function test_aim_rest_and_charge_feed_the_next_shot(): void
    {
        $this->fixedDice(1);
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $musket = $this->give($hero, 'Laser Musket', ['held' => 'both']);
        $this->act($player, $h, ['action' => 'rest', 'item_id' => $musket->id])->assertSessionHasNoErrors();
        $this->act($player, $h, ['action' => 'charge_weapon', 'item_id' => $musket->id, 'levels' => 2])->assertSessionHasNoErrors();
        $this->act($player, $h, ['action' => 'aim', 'item_id' => $musket->id, 'ap' => 1])->assertSessionHasNoErrors();
        $h->refresh();
        $this->assertSame(1, $h->apLeft()); // 2 rest + 2 charge + 1 aim
        $this->assertSame(['item_id' => $musket->id, 'ap' => 3], $h->prep['aim']); // charging aims too
        $this->assertSame('2d6', $h->prep['charge']['dice']);
        $this->act($player, $h, ['action' => 'charge_weapon', 'item_id' => $musket->id, 'levels' => 3])->assertSessionHasErrors('charge'); // max 4 dice

        $h->refresh()->update(['ap_adjust' => 3]); // room for the 3 AP shot
        $a = $this->attack($player, $gm, $e, $h, $r, $musket, 'single');
        $this->assertSame('3d4', $this->tag($a, 'aim')['dice']);
        $this->assertNotNull($this->tag($a, 'rested'));
        $this->assertStringEndsWith('+2d6', $a->setup['damage']);
        $this->roll($player, $gm, $a)->assertSessionHasNoErrors();
        // used up by the shot; the rest stays until they move
        $prep = $h->fresh()->prep;
        $this->assertArrayNotHasKey('aim', $prep);
        $this->assertArrayNotHasKey('charge', $prep);
        $this->assertSame($musket->id, $prep['rested']);
    }

    public function test_too_heavy_weapons_take_a_3d10_penalty_unless_mounted(): void
    {
        $this->fixedDice(1);
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $club = $this->give($hero, 'Rebar club', ['held' => 'both']);         // heavy (8), no mount; Sola has Strength 5
        $rifle = $this->give($hero, 'Heavy Recycler Rifle', ['equipped' => true]); // heavy (7/m)

        // usable, but with the penalty
        $a = $this->attack($player, $gm, $e, $h, $r, $club, 'swing2');
        $this->assertNull($a->setup['weapon']['blocked']);
        $this->assertSame(['3d10', 'penalty'], [$this->tag($a, 'unfit')['dice'], $this->tag($a, 'unfit')['side']]);
        $this->assertStringContainsString('needs Strength 8', $this->tag($a, 'unfit')['label']);
        $this->roll($player, $gm, $a)->assertSessionHasNoErrors();
        $this->actingAs($gm)->post("/attacks/{$a->id}/confirm");

        // a weapon with a mount: penalty until it's mounted (prone or in cover), then none
        $this->act($player, $h, ['action' => 'drop', 'item_id' => $club->id]);
        $h->refresh()->update(['ap_adjust' => 10]);
        $this->act($player, $h, ['action' => 'draw', 'item_id' => $rifle->id, 'hand' => 'both'])->assertSessionHasNoErrors();
        $b = $this->attack($player, $gm, $e, $h, $r, $rifle, 'single');
        $this->assertStringContainsString('(or mount it)', $this->tag($b, 'unfit')['label']);
        $this->act($player, $h, ['action' => 'mount', 'item_id' => $rifle->id])->assertSessionHasErrors('mount'); // standing in the open
        $this->act($player, $h, ['action' => 'stance', 'to' => 'prone'])->assertSessionHasNoErrors();
        $this->act($player, $h, ['action' => 'mount', 'item_id' => $rifle->id])->assertSessionHasNoErrors();
        $this->actingAs($player)->patch("/attacks/{$b->id}", ['op' => 'mode', 'key' => 'single']);
        $b->refresh();
        $this->assertNull($this->tag($b, 'unfit'));
        $this->assertNotNull($this->tag($b, 'rested'));
        $this->assertSame(4, $b->setup['bullet_threshold']); // 1, prone +2, mounted +1
    }

    public function test_two_guns_and_run_and_gun(): void
    {
        $this->fixedDice(90); // misses; we're checking AP and the second attack
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $one = $this->give($hero, '10mm Pistol', ['held' => 'main']);
        $two = $this->give($hero, 'Pipe Pistol', ['held' => 'off']);
        $a = $this->attack($player, $gm, $e, $h, $r, $one, 'dual_single');
        $this->roll($player, $gm, $a)->assertSessionHasNoErrors();
        $second = Attack::where('status', Attack::SETUP)->firstOrFail();
        $this->assertSame([$two->id, 'single', 2], [$second->setup['weapon']['item_id'], $second->setup['mode']['key'], $second->setup['ap']]);
        $this->assertNotNull($this->tag($second, 'off_hand'));
        $this->roll($player, $gm, $second)->assertSessionHasNoErrors();
        $this->assertSame(2, $h->fresh()->apLeft()); // both guns' AP

        // run & gun: needs movement; the walk pays and gives the 1d10 penalty
        $h->refresh()->update(['ap_spent' => 0]);
        $c = $this->attack($player, $gm, $e, $h, $r, $one, 'run_gun');
        $this->assertNotNull($c->setup['mode']['blocked']);
        $this->act($player, $h, ['action' => 'move', 'mode' => 'walk', 'ap' => 2]);
        $this->actingAs($player)->patch("/attacks/{$c->id}", ['op' => 'mode', 'key' => 'run_gun']);
        $this->assertNotNull($this->tag($c, 'run_gun_walk'));
        $this->roll($player, $gm, $c)->assertSessionHasNoErrors();
        $this->assertSame(4, $h->fresh()->apLeft()); // the 2 AP shot came out of the walk
    }

    public function test_ambidextrous_fires_both_guns_for_one(): void
    {
        $this->fixedDice(90);
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $hero->update(['traits' => [GameTrait::where('name', 'Ambidextrous')->value('id')]]);
        $one = $this->give($hero, '10mm Pistol', ['held' => 'main']);
        $this->give($hero, 'Pipe Pistol', ['held' => 'off']);
        $a = $this->attack($player, $gm, $e, $h, $r, $one, 'dual_burst');
        $this->roll($player, $gm, $a)->assertSessionHasNoErrors();
        $second = Attack::where('status', Attack::SETUP)->firstOrFail();
        $this->assertSame(['burst', 0], [$second->setup['mode']['key'], $second->setup['ap']]);
        $this->assertNull($this->tag($second, 'off_hand'));
        $this->roll($player, $gm, $second)->assertSessionHasNoErrors();
        $this->assertSame(3, $h->fresh()->apLeft());
    }

    public function test_improvised_weapons_and_reloading(): void
    {
        $this->fixedDice(1);
        [$gm, $player, $e, $h, $r, $hero] = $this->fight();
        $this->act($player, $h, ['action' => 'pick_up', 'object' => 'a lead pipe', 'hand' => 'main'])->assertSessionHasNoErrors();
        $pipe = $hero->items()->where('name', 'a lead pipe')->firstOrFail();
        $a = $this->attack($player, $gm, $e, $h, $r, $pipe, 'improvised');
        $this->assertSame(['Melee', 3], [$a->setup['skill'], $a->setup['ap']]);
        $this->assertStringStartsWith('1d4', $a->setup['damage']);
        $this->actingAs($player)->patch("/attacks/{$a->id}", ['op' => 'damage_type', 'key' => 'e'])->assertSessionHasNoErrors();
        $this->roll($player, $gm, $a)->assertSessionHasNoErrors();
        $this->assertTrue($e->actions()->where('summary', 'like', '%a lead pipe (improvised) (energy damage)%')->exists());
        $this->assertSame(0, $h->fresh()->apLeft());

        // reloading: the Zap-Lock takes 6 AP; walking AP can pay for some of it
        $zap = $this->give($hero, 'Zap-Lock Pipe Pistol', ['held' => 'off', 'loaded' => 0]); // 1/.45 Shot, empty
        $this->give($hero, '.45 Shot', ['quantity' => 5, 'equipped' => false]);
        $h->refresh()->update(['ap_spent' => 0, 'move_walk' => 0]);
        $this->act($player, $h, ['action' => 'move', 'mode' => 'walk', 'ap' => 2]);
        $this->act($player, $h, ['action' => 'reload', 'item_id' => $zap->id, 'on_the_move' => true])->assertSessionHasNoErrors();
        $h->refresh();
        $this->assertSame([0, 2], [$h->apLeft(), $h->move_shared]); // 6 AP: 2 from the walk, 4 fresh
        $this->assertSame([1, 4], [$zap->fresh()->loaded, (int) $hero->items()->where('name', '.45 Shot')->value('quantity')]);
        $this->act($player, $h, ['action' => 'reload', 'item_id' => $zap->id])->assertSessionHasErrors('reload'); // already full
        // a bow's reload is part of the shot
        $bow = $this->give($hero, 'Scrap Bow', ['held' => 'both']);
        $zap->update(['held' => null]);
        $this->act($player, $h, ['action' => 'reload', 'item_id' => $bow->id])->assertSessionHasErrors('reload');
    }

    public function test_a_crippled_arm_drops_what_it_holds(): void
    {
        [$gm, $player, $e, $h, $r, $hero, $raider] = $this->fight();
        $raider->items()->create(['name' => 'Pipe', 'category' => 'Gear', 'quantity' => 1, 'held' => 'main']);
        $raider->update(['hp_current' => [...$raider->hp_current, 'right_arm' => 1]]);
        $this->fixedDice(3); // d100 03: right arm
        $this->actingAs($gm)->patch("/encounters/{$e->id}", ['do' => 'set_turn', 'combatant_id' => $h->id]);
        $this->actingAs($player)->post("/encounters/{$e->id}/attacks", ['actor_id' => $h->id, 'target_id' => $r->id]);
        $a = Attack::firstOrFail();
        $this->actingAs($player)->patch("/attacks/{$a->id}", ['op' => 'toggle', 'id' => 'defense']);
        $this->roll($player, $gm, $a)->assertSessionHasNoErrors();
        $this->assertSame('right_arm', $a->fresh()->result['location']);
        $this->actingAs($gm)->post("/attacks/{$a->id}/confirm")->assertSessionHasNoErrors();
        $this->assertSame('Pipe', $e->groundItems()->value('name'));
        $this->assertStringContainsString('They drop Pipe', $e->actions()->where('type', 'attack')->latest('id')->value('summary'));
    }
}
