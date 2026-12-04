<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\Mutation;
use App\Models\Origin;
use App\Models\Perk;
use Inertia\Testing\AssertableInertia as Assert;

class CharacterBuilderTest extends GameTestCase
{
    public function test_builder_page_loads_with_rules_data(): void
    {
        $this->actingAs($this->player())->get('/characters/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('characters/Create')
                ->has('phenotypes', 6)->has('origins', 27)->has('skills', 26));
    }

    public function test_a_player_can_build_a_character(): void
    {
        $player = $this->player();
        $response = $this->actingAs($player)->post('/characters', $this->payload());
        $character = Character::firstOrFail();
        $response->assertRedirect("/characters/{$character->id}");

        $this->assertSame($player->id, $character->user_id);
        $this->assertSame(6, $character->abilities['E']);          // 5 + 1 from Poisoned Blood
        $this->assertSame(12, $character->hpMax());                 // 2 × Endurance per location
        $this->assertSame(12, $character->hp_current['head']);
        $this->assertContains('Long Guns', $character->allTagSkills());

        $skills = collect(\App\Game\Vdsg::skillTable($character))->keyBy('name');
        $this->assertSame(6 + 6 + 20, $skills['Long Guns']['total']); // P + D + tag
        $this->assertSame(5 + 6, $skills['Melee']['total']);          // S + A, untagged

        // origin starting gear went into the inventory and caps were rolled (1d4 x 10)
        $this->assertGreaterThan(3, $character->items()->count());
        $this->assertTrue($character->items()->where('name', 'like', '%Knife%')->exists());
        $this->assertContains($character->caps, [10, 20, 30, 40]);
    }

    public function test_overspending_points_is_rejected(): void
    {
        $abilities = array_fill_keys(['W', 'I', 'L', 'D', 'C', 'A', 'P', 'E', 'S'], 7); // 9 × 6 = 54
        $this->actingAs($this->player())->post('/characters', $this->payload(['base_abilities' => $abilities]))
            ->assertSessionHasErrors('base_abilities');
        $this->assertSame(0, Character::count());
    }

    public function test_tag_skill_count_follows_the_subtype(): void
    {
        $this->actingAs($this->player())
            ->post('/characters', $this->payload(['tag_skills' => ['Stealth', 'Survival', 'Medicine']]))
            ->assertSessionHasErrors('tag_skills'); // Poisoned Blood needs 4
    }

    public function test_origin_tag_must_be_one_of_the_origins_options(): void
    {
        $this->actingAs($this->player())
            ->post('/characters', $this->payload(['origin_tag_skill' => 'Science']))
            ->assertSessionHasErrors('origin_tag_skill');
    }

    public function test_origin_skill_aliases_map_to_real_skills(): void
    {
        $thief = Origin::where('name', 'Thief')->first();
        $this->assertSame(['Stealth', 'Lockpick'], \App\Services\CharacterBuilder::originTagOptions($thief));
    }

    public function test_ghoul_gets_fragility_modifiers(): void
    {
        $c = $this->makeCharacter($this->player(), ['phenotype_key' => 'ghoul', 'subtype_key' => null, 'tag_skills' => ['Stealth', 'Survival', 'Medicine']]);
        $this->assertSame(3, $c->abilities['E']);
        $this->assertSame(8, $c->abilities['A']);
    }

    public function test_genetically_pure_gets_a_stat_bonus_and_a_perk(): void
    {
        $perk = Perk::where('level', 1)->first();
        $c = $this->makeCharacter($this->player(), [
            'subtype_key' => 'genetically_pure', 'ability_bonus_choice' => 'L', 'perks' => [$perk->id],
            'tag_skills' => ['Stealth', 'Survival', 'Medicine'],
        ]);
        $this->assertSame(6, $c->abilities['L']);
        $this->assertSame([$perk->id], $c->perks);
    }

    public function test_mutations_apply_their_modifiers(): void
    {
        $third = Mutation::where('name', 'Third Eye')->first();
        $c = $this->makeCharacter($this->player(), [
            'subtype_key' => 'mildly_mutated', 'mutations' => [$third->id], 'tag_skills' => ['Stealth', 'Survival', 'Medicine'],
        ]);
        $this->assertSame(7, $c->abilities['P']);
    }

    public function test_random_mutation_endpoint_rolls_d100(): void
    {
        $r = $this->actingAs($this->player())->getJson('/builder/random-mutation')->assertOk()->json();
        $this->assertGreaterThanOrEqual(1, $r['roll']);
        $this->assertLessThanOrEqual(100, $r['roll']);
    }
}
