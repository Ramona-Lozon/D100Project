<?php

namespace Tests\Feature;

use App\Game\Dice;
use App\Game\Vdsg;
use App\Models\Character;
use App\Models\DiceRoll;

class SuperMutantTest extends GameTestCase
{
    private function dice(int $value): void
    {
        $this->app->instance(Dice::class, new Dice(fn ($min, $max) => max($min, min($max, $value))));
    }

    private function mutant(string $feature, array $abilities = []): Character
    {
        return $this->makeCharacter($this->player(), [
            'name' => 'Strong',
            'phenotype_key' => 'super_mutant',
            'subtype_key' => $feature,
            'base_abilities' => array_replace(['W' => 5, 'I' => 5, 'L' => 5, 'D' => 6, 'C' => 4, 'A' => 6, 'P' => 6, 'E' => 5, 'S' => 5], $abilities),
            'tag_skills' => ['Stealth', 'Survival', 'Medicine'],
        ]);
    }

    public function test_a_feature_must_be_chosen(): void
    {
        $this->actingAs($this->player())->post('/characters', $this->payload([
            'phenotype_key' => 'super_mutant', 'subtype_key' => null, 'tag_skills' => ['Stealth', 'Survival', 'Medicine'],
        ]))->assertSessionHasErrors('subtype_key');
    }

    public function test_fortitude_intelligence_and_hit_points(): void
    {
        $c = $this->mutant('continued_growth');
        $this->assertSame(7, $c->abilities['S']);
        $this->assertSame(7, $c->abilities['E']);
        $this->assertSame(2, $c->abilities['I']); // 5 - 3
        $this->assertSame(6, $c->ability_max['I']);
        $this->assertSame(12, $c->ability_max['S']);
        // double Endurance (14) plus the Endurance ability bonus (7 - 5 = 2)
        $this->assertSame(16, $c->hpMax());
        $this->assertSame(16, $c->hp_current['head']);

        $smart = $this->mutant('retained_mind', ['I' => 8, 'C' => 1, 'D' => 5]);
        $this->assertSame(7, $smart->abilities['I']); // only -1
        $this->assertSame(8, $smart->ability_max['I']);
    }

    public function test_oversized_and_nightkin_skill_dice(): void
    {
        $grower = $this->mutant('continued_growth');
        $this->assertSame(['Lockpick' => -10, 'Sleight of Hand' => -10, 'Stealth' => -10], Vdsg::skillDice($grower));
        $nightkin = $this->mutant('nightkin');
        $this->assertSame(10, Vdsg::skillDice($nightkin)['Stealth']);
        $this->assertSame(-10, Vdsg::skillDice($nightkin)['Lockpick']);

        // rolling Stealth adds the die for you
        $this->actingAs($nightkin->user)->post('/dice', ['type' => 'check', 'character_id' => $nightkin->id, 'skill' => 'Stealth'])->assertSessionHasNoErrors();
        $this->assertSame(['d10'], array_column(DiceRoll::latest('id')->first()->detail['bonus'], 'die'));
        $this->actingAs($grower->user)->post('/dice', ['type' => 'check', 'character_id' => $grower->id, 'skill' => 'Stealth'])->assertSessionHasNoErrors();
        $this->assertSame(['d10'], array_column(DiceRoll::latest('id')->first()->detail['penalty'], 'die'));
    }

    public function test_continued_growth_checks(): void
    {
        $c = $this->mutant('continued_growth', ['I' => 8, 'C' => 1, 'D' => 5]); // Intelligence 5
        $owner = $c->user;
        // no rads absorbed yet: no check due
        $this->actingAs($owner)->post("/characters/{$c->id}/growth-check", ['cause' => 'rads'])->assertSessionHasErrors('cause');

        $c->update(['rads' => 2500]);
        $this->assertSame(2, $c->fresh()->growthChecksDue());
        $this->dice(1); // passes
        $this->actingAs($owner)->post("/characters/{$c->id}/growth-check", ['cause' => 'rads'])->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame(0, $c->growth);
        $this->assertSame(1, $c->growthChecksDue());

        $this->dice(100); // fails
        $this->actingAs($owner)->post("/characters/{$c->id}/growth-check", ['cause' => 'rads'])->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame(1, $c->growth);
        $this->assertSame([8, 8, 4], [$c->abilities['S'], $c->abilities['E'], $c->abilities['I']]);
        $this->assertSame(13, $c->ability_max['S']);
        $this->assertSame(0, $c->growthChecksDue());

        // FEV exposure can always be checked
        $this->actingAs($owner)->post("/characters/{$c->id}/growth-check", ['cause' => 'fev'])->assertSessionHasNoErrors();
        $this->assertSame(2, $c->fresh()->growth);
        $this->assertSame(2, DiceRoll::where('label', 'like', 'Continued Growth%')->where('total', 100)->count());
    }

    public function test_reaching_intelligence_one_makes_a_behemoth_controlled_by_the_overseer(): void
    {
        $gm = $this->gm();
        $c = $this->mutant('continued_growth'); // Intelligence 2
        $this->dice(100);
        $this->actingAs($c->user)->post("/characters/{$c->id}/growth-check", ['cause' => 'fev'])->assertRedirect('/characters');
        $c->refresh();
        $this->assertTrue($c->behemoth);
        $this->assertSame(1, $c->abilities['I']);
        $this->assertSame($gm->id, $c->user_id);
        $this->assertFalse($c->hasContinuedGrowth());
    }

    public function test_only_nightkin_make_stress_checks(): void
    {
        $nightkin = $this->mutant('nightkin');
        $this->dice(100);
        $this->actingAs($nightkin->user)->post("/characters/{$nightkin->id}/stress-check")->assertSessionHas('error');
        $this->assertSame('Nightkin stress: Willpower', DiceRoll::latest('id')->first()->label);

        $other = $this->mutant('retained_mind');
        $this->actingAs($other->user)->post("/characters/{$other->id}/stress-check")->assertSessionHasErrors('stress');
        $this->actingAs($other->user)->post("/characters/{$other->id}/growth-check", ['cause' => 'fev'])->assertSessionHasErrors('cause');
    }
}
