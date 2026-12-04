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
}
