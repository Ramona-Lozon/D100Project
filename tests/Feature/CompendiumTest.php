<?php

namespace Tests\Feature;

use App\Models\StatBlock;

class CompendiumTest extends GameTestCase
{
    public function test_npc_stat_blocks_are_seeded_from_the_handbook(): void
    {
        $this->assertGreaterThan(0, StatBlock::count());
        $gutsy = StatBlock::where('name', 'Mr Gutsy')->firstOrFail();
        $this->assertSame('Creature', $gutsy->category);
        $this->assertSame(8, $gutsy->data['abilities']['P']);
    }

    public function test_only_the_overseer_can_see_npcs(): void
    {
        $this->actingAs($this->gm())->get('/compendium?tab=npcs&q=gutsy')->assertOk()
            ->assertInertia(fn ($p) => $p->where('tab', 'npcs')->where('tabs', fn ($t) => collect($t)->contains('npcs'))
                ->where('results.data.0.name', 'Mr Gutsy'));

        $player = $this->player();
        $this->actingAs($player)->get('/compendium?tab=npcs')->assertForbidden();
        $this->actingAs($player)->get('/compendium')->assertOk()
            ->assertInertia(fn ($p) => $p->where('tabs', fn ($t) => ! collect($t)->contains('npcs')));
    }

    public function test_items_can_be_sorted_by_name_value_and_space(): void
    {
        $user = $this->player();
        foreach (['value', 'space'] as $field) {
            $asc = \App\Models\Item::whereNotNull($field)->min($field);
            $desc = \App\Models\Item::max($field);
            $this->actingAs($user)->get("/compendium?tab=items&sort={$field}")->assertOk()
                ->assertInertia(fn ($p) => $p->where('sort', $field)->where('results.data.0.'.$field, fn ($v) => (float) $v === (float) $asc));
            $this->actingAs($user)->get("/compendium?tab=items&sort={$field}&dir=desc")
                ->assertInertia(fn ($p) => $p->where('dir', 'desc')->where('results.data.0.'.$field, fn ($v) => (float) $v === (float) $desc));
        }
        $first = \App\Models\Item::orderBy('name')->value('name');
        $this->actingAs($user)->get('/compendium?tab=items&sort=name')->assertInertia(fn ($p) => $p->where('results.data.0.name', $first));
        // anything else falls back to the category order
        $this->actingAs($user)->get('/compendium?tab=items&sort=nonsense')->assertInertia(fn ($p) => $p->where('sort', 'category'));
    }
}
