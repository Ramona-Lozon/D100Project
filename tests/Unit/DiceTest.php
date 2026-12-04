<?php

namespace Tests\Unit;

use App\Game\Dice;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DiceTest extends TestCase
{
    /** A Dice whose "random" numbers come from a fixed list. */
    private function rigged(array $values): Dice
    {
        return new Dice(function (int $min, int $max) use (&$values) {
            return array_shift($values);
        });
    }

    public function test_expression_adds_dice_and_modifiers(): void
    {
        $r = $this->rigged([3, 5, 2])->expression('2d6 + 1d4 - 1');
        $this->assertSame(9, $r['total']);
        $this->assertSame([3, 5], $r['groups'][0]['rolls']);
        $this->assertSame(-1, $r['modifier']);
    }

    public function test_bad_expressions_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Dice)->expression('2d6+banana');
    }

    public function test_matching_bonus_and_penalty_dice_cancel(): void
    {
        [$bonus, $penalty] = Dice::cancel([10, 6, 6], [6, 4]);
        $this->assertSame([6, 10], $bonus);
        $this->assertSame([4], $penalty);
    }

    public function test_bonus_dice_subtract_and_levels_of_success_count_tens(): void
    {
        // d100 = 50, bonus d10 = 7 → 43 against 75 → 3 levels of success
        $r = $this->rigged([50, 7])->check(75, 5, [10]);
        $this->assertSame(43, $r['result']);
        $this->assertTrue($r['success']);
        $this->assertSame(3, $r['levels']);
    }

    public function test_penalty_dice_add_and_can_cause_failure(): void
    {
        $r = $this->rigged([60, 9])->check(65, 5, [], [10]);
        $this->assertSame(69, $r['result']);
        $this->assertFalse($r['success']);
        $this->assertSame(0, $r['levels']);
    }

    public function test_rolling_under_luck_is_a_critical_success_even_against_a_low_target(): void
    {
        $r = $this->rigged([4])->check(2, 6);
        $this->assertTrue($r['critical']);
        $this->assertTrue($r['success']);
    }

    public function test_rolling_above_100_minus_luck_is_a_critical_failure(): void
    {
        $r = $this->rigged([97])->check(200, 5);
        $this->assertTrue($r['fumble']);
        $this->assertFalse($r['success']);
    }
}
