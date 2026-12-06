<?php

namespace Tests\Feature;

use App\Models\Perk;
use Inertia\Testing\AssertableInertia as Assert;

class CharacterSheetTest extends GameTestCase
{
    public function test_owner_and_gm_can_see_the_sheet_but_other_players_cannot(): void
    {
        $owner = $this->player();
        $c = $this->makeCharacter($owner);
        $this->actingAs($owner)->get("/characters/{$c->id}")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('characters/Show')
                ->where('character.name', 'Dutch')->has('character.skills', 26)->has('character.hit_locations', 6));
        $this->actingAs($this->gm())->get("/characters/{$c->id}")->assertOk();
        $this->actingAs($this->player())->get("/characters/{$c->id}")->assertForbidden();
    }

    public function test_players_can_update_play_state_but_not_gm_fields(): void
    {
        $owner = $this->player();
        $c = $this->makeCharacter($owner);
        $c->update(['skill_points' => 13]); // ranks are bought with skill points: 5 + 8
        $this->actingAs($owner)->patch("/characters/{$c->id}", [
            'hp_current' => ['head' => 3], 'caps' => 99, 'xp' => 150, 'skill_ranks' => ['Long Guns' => 2],
        ])->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame(3, $c->hp_current['head']);
        $this->assertSame(12, $c->hp_current['torso']);
        $this->assertSame(99, $c->caps);
        $this->assertSame(['Long Guns' => 2], $c->skill_ranks);
        $this->assertSame(0, $c->skill_points);

        // players can adjust their own stats at any time; other abilities are kept
        $this->actingAs($owner)->patch("/characters/{$c->id}", ['base_abilities' => ['S' => 7]])->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame(7, $c->base_abilities['S']);
        $this->assertSame(6, $c->base_abilities['D']);
    }

    public function test_hp_cannot_go_above_the_maximum_and_rest_heals(): void
    {
        $owner = $this->player();
        $c = $this->makeCharacter($owner);
        $this->actingAs($owner)->patch("/characters/{$c->id}", ['hp_current' => ['head' => 999, 'torso' => 0]]);
        $this->assertSame(12, $c->fresh()->hp_current['head']);
        $this->actingAs($owner)->post("/characters/{$c->id}/rest");
        $this->assertSame(12, $c->fresh()->hp_current['torso']);
    }

    public function test_gm_can_correct_abilities_and_it_recalculates(): void
    {
        $c = $this->makeCharacter($this->player());
        $base = $c->base_abilities;
        $base['E'] = 8;
        $this->actingAs($this->gm())->patch("/characters/{$c->id}", ['base_abilities' => $base]);
        $c->refresh();
        $this->assertSame(9, $c->abilities['E']);   // 8 + Poisoned Blood
        $this->assertSame(18, $c->hpMax());
    }

    public function test_perks_can_be_added_on_level_up(): void
    {
        $owner = $this->player();
        $c = $this->makeCharacter($owner);
        $c->update(['xp' => 200]);
        $this->actingAs($owner)->post("/characters/{$c->id}/level-up")->assertSessionHasNoErrors(); // level 2: a perk point
        $perk = Perk::where('level', '<=', 2)->whereNotIn('id', $c->perks)->firstOrFail();
        $this->actingAs($owner)->patch("/characters/{$c->id}", ['perks' => [...$c->perks, $perk->id]])->assertSessionHasNoErrors();
        $this->assertContains($perk->id, $c->fresh()->perks);
    }

    public function test_list_pages_load(): void
    {
        $gm = $this->gm();
        $this->makeCharacter($gm);
        foreach (['/', '/characters', '/dice', '/transfers', '/compendium', '/compendium?tab=perks&q=dodge', '/players'] as $url) {
            $this->actingAs($gm)->get($url)->assertOk();
        }
    }
}
