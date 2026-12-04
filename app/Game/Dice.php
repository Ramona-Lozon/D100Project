<?php

namespace App\Game;

use InvalidArgumentException;

/**
 * Server-side dice. Rolls happen here (not in the browser) so every result in the
 * shared log is trustworthy.
 */
class Dice
{
    public const SIZES = [4, 6, 8, 10, 12, 20, 100];

    /** @var callable(int,int):int */
    protected $rng;

    public function __construct(?callable $rng = null)
    {
        $this->rng = $rng ?? fn (int $min, int $max) => random_int($min, $max);
    }

    public function die(int $sides): int
    {
        return ($this->rng)(1, $sides);
    }

    /**
     * Roll an expression like "2d6+1d4+3" or "d100-5".
     *
     * @return array{expression:string, groups:array, modifier:int, total:int}
     */
    public function expression(string $expression): array
    {
        $expr = strtolower(preg_replace('/\s+/', '', $expression));
        if ($expr === '' || ! preg_match('/^([+-]?(\d*d\d+|\d+))+$/', $expr)) {
            throw new InvalidArgumentException('Use dice like 2d6+3 or 1d100.');
        }
        preg_match_all('/([+-]?)(\d*)d(\d+)|([+-]?)(\d+)/', $expr, $m, PREG_SET_ORDER);
        $groups = [];
        $modifier = 0;
        $total = 0;
        $diceCount = 0;
        foreach ($m as $part) {
            if (($part[3] ?? '') !== '') {
                $sign = $part[1] === '-' ? -1 : 1;
                $count = $part[2] === '' ? 1 : (int) $part[2];
                $sides = (int) $part[3];
                if ($count < 1 || $sides < 2 || $sides > 1000) {
                    throw new InvalidArgumentException('Dice need at least 1 die with 2 or more sides.');
                }
                $diceCount += $count;
                if ($diceCount > 100) {
                    throw new InvalidArgumentException('That is a lot of dice. Keep it to 100 or fewer.');
                }
                $rolls = [];
                for ($i = 0; $i < $count; $i++) {
                    $rolls[] = $this->die($sides);
                }
                $sum = array_sum($rolls) * $sign;
                $groups[] = ['dice' => "{$count}d{$sides}", 'sign' => $sign, 'rolls' => $rolls, 'sum' => $sum];
                $total += $sum;
            } else {
                $value = (int) $part[5] * ($part[4] === '-' ? -1 : 1);
                $modifier += $value;
                $total += $value;
            }
        }

        return ['expression' => $expr, 'groups' => $groups, 'modifier' => $modifier, 'total' => $total];
    }

    /**
     * Cancel bonus and penalty dice of the same size against each other (Rules tab: Bonus & Penalty Dice).
     *
     * @param  int[]  $bonus  sides of each bonus die, e.g. [10, 6]
     * @param  int[]  $penalty  sides of each penalty die
     * @return array{0:int[],1:int[]}
     */
    public static function cancel(array $bonus, array $penalty): array
    {
        sort($bonus);
        sort($penalty);
        foreach ($bonus as $i => $b) {
            $j = array_search($b, $penalty, true);
            if ($j !== false) {
                unset($bonus[$i], $penalty[$j]);
            }
        }

        return [array_values($bonus), array_values($penalty)];
    }

    /**
     * A d100 roll-under check.
     * - Bonus dice are subtracted from the d100, penalty dice added.
     * - Each full 10% under the target is a Level of Success; each full 10% over is a Level of Failure.
     * - A natural d100 at or under Luck is a critical success; above 100 - Luck is a critical failure.
     *
     * @return array<string,mixed>
     */
    public function check(int $target, int $luck = 5, array $bonus = [], array $penalty = []): array
    {
        [$bonus, $penalty] = self::cancel($bonus, $penalty);
        $d100 = $this->die(100);
        $bonusRolls = array_map(fn ($s) => ['die' => "d$s", 'roll' => $this->die($s)], $bonus);
        $penaltyRolls = array_map(fn ($s) => ['die' => "d$s", 'roll' => $this->die($s)], $penalty);
        $bonusTotal = array_sum(array_column($bonusRolls, 'roll'));
        $penaltyTotal = array_sum(array_column($penaltyRolls, 'roll'));
        $result = $d100 - $bonusTotal + $penaltyTotal;

        $crit = $d100 <= $luck;
        $fumble = ! $crit && $d100 > 100 - $luck;
        $success = $crit || (! $fumble && $result <= $target);
        $levels = intdiv(abs($target - $result), 10);

        return [
            'target' => $target,
            'luck' => $luck,
            'd100' => $d100,
            'bonus' => $bonusRolls,
            'penalty' => $penaltyRolls,
            'result' => $result,
            'success' => $success,
            'critical' => $crit,
            'fumble' => $fumble,
            'levels' => $levels,
            'outcome' => match (true) {
                $crit => 'Critical success',
                $fumble => 'Critical failure',
                $success => $levels > 0 ? "Success ({$levels} LoS)" : 'Success',
                default => $levels > 0 ? "Failure ({$levels} LoF)" : 'Failure',
            },
        ];
    }
}
