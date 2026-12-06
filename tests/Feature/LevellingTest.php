<?php

namespace Tests\Feature;

use App\Game\Vdsg;
use App\Models\Character;
use App\Models\Perk;

class LevellingTest extends GameTestCase
{
    public function test_xp_level_and_levelling_up(): void
    {
        $player = $this->player();
        $sola = $this->makeCharacter($player)->fresh();
        $this->assertSame([1, 0, 0], [$sola->level, $sola->skill_points, $sola->perk_points]);
        $this->assertSame($sola->perks, $sola->starting_perks);

        // XP is spent a level at a time: 200 for level 2, then 500 for level 3
        $this->assertSame(1, Vdsg::xpLevel(1, 199));
        $this->assertSame(2, Vdsg::xpLevel(1, 699));
        $this->assertSame(3, Vdsg::xpLevel(1, 700));
        $this->assertSame(4, Vdsg::xpLevel(2, 1500));

        // the level field can't be typed into any more
        $this->actingAs($player)->patch("/characters/{$sola->id}", ['level' => 5])->assertSessionHasErrors('level');
        // not enough XP yet
        $this->actingAs($player)->post("/characters/{$sola->id}/level-up")->assertSessionHasErrors('level');

        $this->actingAs($player)->patch("/characters/{$sola->id}", ['xp' => 750])->assertSessionHasNoErrors();
        $this->actingAs($player)->get("/characters/{$sola->id}")->assertInertia(fn ($p) => $p->where('character.xp_level', 3));
        $this->actingAs($player)->post("/characters/{$sola->id}/level-up")->assertSessionHasNoErrors();
        $sola->refresh();
        $this->assertSame([2, 550, 8, 1], [$sola->level, $sola->xp, $sola->skill_points, $sola->perk_points]); // level 2: perk
        $this->actingAs($player)->post("/characters/{$sola->id}/level-up")->assertSessionHasNoErrors();
        $sola->refresh();
        $this->assertSame([3, 50, 16, 1], [$sola->level, $sola->xp, $sola->skill_points, $sola->perk_points]); // level 3: no perk
        // XP level is reached: no further
        $this->actingAs($player)->post("/characters/{$sola->id}/level-up")->assertSessionHasErrors('level');

        // someone else's character
        $this->actingAs($this->player())->post("/characters/{$sola->id}/level-up")->assertForbidden();
    }

    public function test_skill_points_buy_ranks_in_order(): void
    {
        $player = $this->player();
        $sola = $this->makeCharacter($player);
        $sola->update(['skill_points' => 20]);
        $rank = fn (array $ranks) => $this->actingAs($player)->patch("/characters/{$sola->id}", ['skill_ranks' => $ranks]);

        $rank(['Melee' => 1])->assertSessionHasNoErrors();                   // 5
        $this->assertSame(15, $sola->fresh()->skill_points);
        $rank(['Melee' => 2])->assertSessionHasNoErrors();                   // +8
        $this->assertSame(7, $sola->fresh()->skill_points);
        $rank(['Melee' => 3])->assertSessionHasErrors('skill_ranks');        // needs 10
        $rank(['Melee' => 2, 'Handguns' => 2])->assertSessionHasErrors('skill_ranks'); // a jump pays every rank: 13
        $rank(['Melee' => 1, 'Handguns' => 1])->assertSessionHasNoErrors();  // selling rank 2 back (+8) pays for Handguns 1 (5)
        $sola->refresh();
        $this->assertSame(['Melee' => 1, 'Handguns' => 1], $sola->skill_ranks);
        $this->assertSame(10, $sola->skill_points);
        $this->assertSame(Vdsg::RANK_BONUS[1], collect(Vdsg::skillTable($sola))->firstWhere('name', 'Melee')['total'] - collect(Vdsg::skillTable($sola->replicate()->fill(['skill_ranks' => []])))->firstWhere('name', 'Melee')['total']);

        // points come from levelling, or the Overseer
        $this->actingAs($player)->patch("/characters/{$sola->id}", ['skill_points' => 99])->assertForbidden();
        $this->actingAs($this->gm())->patch("/characters/{$sola->id}", ['skill_points' => 30, 'perk_points' => 2])->assertSessionHasNoErrors();
        $this->assertSame([30, 2], [$sola->fresh()->skill_points, $sola->fresh()->perk_points]);
    }

    public function test_perk_points_buy_perks_up_to_your_level(): void
    {
        $player = $this->player();
        $sola = $this->makeCharacter($player);
        $start = $sola->perks;
        $lvl2 = Perk::where('level', 2)->firstOrFail();
        $lvl1 = Perk::where('level', '<=', 1)->whereNotIn('id', $start)->firstOrFail();
        $perks = fn (array $ids) => $this->actingAs($player)->patch("/characters/{$sola->id}", ['perks' => $ids]);

        $perks([...$start, $lvl1->id])->assertSessionHasErrors('perks'); // no perk point
        $sola->update(['perk_points' => 1]);
        $perks([...$start, $lvl2->id])->assertSessionHasErrors('perks'); // level 2 perk at level 1
        $perks([...$start, $lvl1->id])->assertSessionHasNoErrors();
        $this->assertSame(0, $sola->fresh()->perk_points);
        // taking it off again gives the point back; the starting perk gives nothing back
        $perks($start)->assertSessionHasNoErrors();
        $this->assertSame(1, $sola->fresh()->perk_points);
        $perks([])->assertSessionHasNoErrors();
        $this->assertSame(1, $sola->fresh()->perk_points);
    }

    public function test_reset_to_level_one_gives_the_xp_back(): void
    {
        $player = $this->player();
        $sola = $this->makeCharacter($player, ['name' => 'Sola']);
        $start = $sola->perks;
        $sola->update(['xp' => 1800]);
        foreach (range(1, 3) as $i) {
            $this->actingAs($player)->post("/characters/{$sola->id}/level-up")->assertSessionHasNoErrors(); // 200 + 500 + 1000
        }
        $sola->refresh();
        $this->assertSame([4, 100, 24, 2], [$sola->level, $sola->xp, $sola->skill_points, $sola->perk_points]);
        $this->actingAs($player)->patch("/characters/{$sola->id}", ['skill_ranks' => ['Melee' => 2]]);
        $perk = Perk::where('level', '<=', 4)->whereNotIn('id', $start)->firstOrFail();
        $this->actingAs($player)->patch("/characters/{$sola->id}", ['perks' => [...$start, $perk->id]])->assertSessionHasNoErrors();

        $this->actingAs($player)->post("/characters/{$sola->id}/reset-level", ['name' => 'sola'])->assertSessionHasErrors('name');
        $this->actingAs($player)->post("/characters/{$sola->id}/reset-level", ['name' => 'Sola'])->assertSessionHasNoErrors();
        $sola->refresh();
        $this->assertSame([1, 1800, 0, 0, []], [$sola->level, $sola->xp, $sola->skill_points, $sola->perk_points, $sola->skill_ranks]);
        $this->assertSame($start, $sola->perks);
        // and it can be levelled straight back up
        $this->actingAs($player)->get("/characters/{$sola->id}")->assertInertia(fn ($p) => $p->where('character.xp_level', 4));
    }

    public function test_npcs_keep_free_editing(): void
    {
        [$gm, , $party] = $this->partyWithPlayer();
        $this->actingAs($gm)->post("/parties/{$party->id}/entities", ['name' => 'Raider', 'kind' => 'npc', 'hp' => 10])->assertSessionHasNoErrors();
        $npc = Character::where('name', 'Raider')->firstOrFail();
        $this->actingAs($gm)->patch("/characters/{$npc->id}", ['level' => 6, 'skill_ranks' => ['Melee' => 4]])->assertSessionHasNoErrors();
        $this->assertSame([6, ['Melee' => 4]], [$npc->fresh()->level, $npc->fresh()->skill_ranks]);
        $this->actingAs($gm)->post("/characters/{$npc->id}/level-up")->assertSessionHasErrors('level');
    }

    public function test_perks_are_added_removed_and_favourited_one_at_a_time(): void
    {
        $player = $this->player();
        $sola = $this->makeCharacter($player);
        $start = $sola->perks;
        $lvl1 = Perk::where('level', '<=', 1)->whereNotIn('id', $start)->firstOrFail();
        $lvl6 = Perk::where('level', 6)->firstOrFail();

        // no point yet
        $this->actingAs($player)->post("/characters/{$sola->id}/perks", ['perk_id' => $lvl1->id])->assertSessionHasErrors('perks');
        $sola->update(['perk_points' => 1]);
        $this->actingAs($player)->post("/characters/{$sola->id}/perks", ['perk_id' => $lvl6->id])->assertSessionHasErrors('perks'); // too high
        $this->actingAs($player)->post("/characters/{$sola->id}/perks", ['perk_id' => $lvl1->id])->assertSessionHasNoErrors();
        $this->assertSame([...$start, $lvl1->id], $sola->fresh()->perks);
        $this->assertSame(0, $sola->fresh()->perk_points);
        // removing it refunds the point
        $this->actingAs($player)->delete("/characters/{$sola->id}/perks/{$lvl1->id}")->assertSessionHasNoErrors();
        $this->assertSame([$start, 1], [$sola->fresh()->perks, $sola->fresh()->perk_points]);

        // favourites: any perk, on and off
        $this->actingAs($player)->post("/characters/{$sola->id}/perks/{$lvl6->id}/favourite")->assertSessionHasNoErrors();
        $this->assertSame([$lvl6->id], $sola->fresh()->favourite_perks);
        $this->actingAs($player)->get("/characters/{$sola->id}")->assertInertia(fn ($p) => $p->where('character.favourite_perks', [$lvl6->id]));
        $this->actingAs($player)->post("/characters/{$sola->id}/perks/{$lvl6->id}/favourite");
        $this->assertSame([], $sola->fresh()->favourite_perks);
        $this->actingAs($this->player())->post("/characters/{$sola->id}/perks/{$lvl6->id}/favourite")->assertForbidden();
    }
}
