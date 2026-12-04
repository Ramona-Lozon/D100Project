<?php

namespace Tests\Unit;

use App\Game\Vdsg;
use PHPUnit\Framework\TestCase;

class VdsgTest extends TestCase
{
    private function all(int $v): array
    {
        return array_fill_keys(array_keys(Vdsg::ABILITIES), $v);
    }

    public function test_point_cost_uses_the_rules_table(): void
    {
        $this->assertSame(27, Vdsg::pointCost($this->all(5)));   // 9 × 3
        $base = $this->all(3);                                     // 9 × 1 = 9
        $base['S'] = 10;                                           // +15 - 1
        $this->assertSame(23, Vdsg::pointCost($base));
    }

    public function test_ability_dice_bonus_and_check_percent(): void
    {
        $this->assertNull(Vdsg::abilityDie(3));
        $this->assertSame('1d10', Vdsg::abilityDie(7));
        $this->assertSame('2d10', Vdsg::abilityDie(12));
        $this->assertSame(2, Vdsg::abilityBonus(7));
        $this->assertSame(-4, Vdsg::abilityBonus(1));
        $this->assertSame(40, Vdsg::checkPercent(5));
    }

    public function test_ghoul_fragility_shifts_endurance_to_agility(): void
    {
        $r = Vdsg::applyModifiers($this->all(5), [['mods' => ['E' => -2, 'A' => 2]]]);
        $this->assertSame(3, $r['abilities']['E']);
        $this->assertSame(7, $r['abilities']['A']);
    }

    public function test_super_mutant_intelligence_is_capped_and_strength_max_rises(): void
    {
        $base = $this->all(5);
        $base['I'] = 10;
        $base['S'] = 10;
        $r = Vdsg::applyModifiers($base, [['mods' => ['S' => 2, 'E' => 2, 'I' => -3], 'max' => ['S' => 2, 'E' => 2], 'cap' => ['I' => 6]]]);
        $this->assertSame(6, $r['abilities']['I']);   // 10 - 3 = 7, capped at 6
        $this->assertSame(12, $r['abilities']['S']);  // max raised to 12
        $this->assertSame(12, $r['max']['S']);
    }

    public function test_retained_mind_raises_the_super_mutant_cap(): void
    {
        $base = $this->all(5);
        $base['I'] = 9;
        $r = Vdsg::applyModifiers($base, [
            ['mods' => ['I' => -3], 'cap' => ['I' => 6]],
            ['mods' => ['I' => 2], 'cap' => ['I' => 8]],
        ]);
        $this->assertSame(8, $r['abilities']['I']);
    }

    public function test_scores_never_drop_below_one_and_bonus_choice_applies(): void
    {
        $r = Vdsg::applyModifiers($this->all(1), [['mods' => ['P' => -2]]], 'L', 1);
        $this->assertSame(1, $r['abilities']['P']);
        $this->assertSame(2, $r['abilities']['L']);
    }
}
