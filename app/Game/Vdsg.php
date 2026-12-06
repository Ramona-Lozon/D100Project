<?php

namespace App\Game;

use App\Models\Character;
use App\Models\Mutation;
use App\Models\Skill;
use App\Models\GameTrait;

/**
 * Rules from the Vault Dwellers Survival Guide (VDSG) spreadsheet.
 * Everything that turns choices into numbers lives here, so the character
 * builder, the sheet and the tests all use the same formulas.
 */
class Vdsg
{
    /** Core abilities in sheet order. */
    public const ABILITIES = [
        'W' => 'Willpower',
        'I' => 'Intelligence',
        'L' => 'Luck',
        'D' => 'Dexterity',
        'C' => 'Charisma',
        'A' => 'Agility',
        'P' => 'Perception',
        'E' => 'Endurance',
        'S' => 'Strength',
    ];

    /** Rules tab, step 2: total cost of buying an ability at a score (1-3 share the lowest bracket). */
    public const POINT_COST = [1 => 1, 2 => 1, 3 => 1, 4 => 2, 5 => 3, 6 => 4, 7 => 6, 8 => 7, 9 => 10, 10 => 15];

    public const POINT_BUDGET = 35;

    public const DEFAULT_MAX = 10;

    public const BASE_TAG_SKILLS = 3;

    public const TAG_BONUS = 20;

    public const MAX_TRAITS = 2;

    public const BASE_AP = 6;

    /** Skill rank => % bonus (ranks don't stack; the highest rank applies). */
    public const RANK_BONUS = [0 => 0, 1 => 15, 2 => 20, 3 => 30, 4 => 40, 5 => 50];

    /**
     * Level => XP it costs to reach it (Rules tab: Levelling up). XP resets to 0 on each level up, keeping
     * whatever is left over, so these are spent one level at a time.
     */
    public const LEVEL_XP = [
        1 => 0, 2 => 200, 3 => 500, 4 => 1000, 5 => 1500, 6 => 2150, 7 => 2950, 8 => 3900, 9 => 4000, 10 => 5250,
        11 => 6600, 12 => 8150, 13 => 9900, 14 => 11850, 15 => 14000, 16 => 16450, 17 => 19200, 18 => 22250,
        19 => 25650, 20 => 29250, 21 => 33400,
    ];

    /** Skill points gained every level up. */
    public const SKILL_POINTS_PER_LEVEL = 8;

    /** Skill points each rank costs; ranks are bought in order (rank 3 needs ranks 1 and 2 first). */
    public const RANK_COST = [1 => 5, 2 => 8, 3 => 10, 4 => 14, 5 => 20];

    public const HIT_LOCATIONS = [
        'head' => 'Head',
        'torso' => 'Torso',
        'right_arm' => 'Right Arm',
        'left_arm' => 'Left Arm',
        'right_leg' => 'Right Leg',
        'left_leg' => 'Left Leg',
    ];

    public static function abilityDie(int $score): ?string
    {
        return match (true) {
            $score <= 3 => null,
            $score === 4 => '1d4',
            $score === 5 => '1d6',
            $score === 6 => '1d8',
            $score === 7 => '1d10',
            $score === 8 => '1d12',
            $score === 9 => '2d6',
            $score === 10 => '2d8',
            default => '2d10',
        };
    }

    public static function abilityBonus(int $score): int
    {
        return min($score, 11) - 5;
    }

    public static function checkPercent(int $score): int
    {
        return $score * 8;
    }

    public static function pointCost(array $base): int
    {
        $total = 0;
        foreach (array_keys(self::ABILITIES) as $a) {
            $score = (int) ($base[$a] ?? 1);
            $total += self::POINT_COST[max(1, min(10, $score))];
        }

        return $total;
    }

    /**
     * Turn bought scores into final scores and maximums.
     * Modifier format: ['mods' => ['S' => 2], 'max' => ['S' => 2], 'cap' => ['I' => 6], 'hp' => -2, 'ap' => -1]
     *
     * @return array{abilities: array<string,int>, max: array<string,int>, hp: int, ap: int}
     */
    public static function applyModifiers(array $base, array $modifierSets, ?string $bonusChoice = null, int $bonusAmount = 0): array
    {
        $abilities = [];
        $max = [];
        foreach (array_keys(self::ABILITIES) as $a) {
            $abilities[$a] = (int) ($base[$a] ?? 1);
            $max[$a] = self::DEFAULT_MAX;
        }
        $hp = 0;
        $ap = 0;
        $caps = [];

        foreach ($modifierSets as $set) {
            if (! $set) {
                continue;
            }
            foreach ($set['mods'] ?? [] as $a => $v) {
                $abilities[$a] += $v;
            }
            foreach ($set['max'] ?? [] as $a => $v) {
                $max[$a] += $v;
            }
            foreach ($set['cap'] ?? [] as $a => $v) {
                $caps[$a] = $v; // later sets win (e.g. Retained Mind raises the super mutant cap)
            }
            $hp += $set['hp'] ?? 0;
            $ap += $set['ap'] ?? 0;
        }
        foreach ($caps as $a => $v) {
            $max[$a] = $v;
        }
        if ($bonusChoice && isset($abilities[$bonusChoice])) {
            $abilities[$bonusChoice] += $bonusAmount;
        }
        foreach ($abilities as $a => $v) {
            $abilities[$a] = max(1, min($v, $max[$a]));
        }

        return ['abilities' => $abilities, 'max' => $max, 'hp' => $hp, 'ap' => $ap];
    }

    /** Every modifier set that applies to a character, in order. */
    public static function modifierSets(Character $character): array
    {
        $sets = [];
        $phenotype = $character->phenotypeData();
        $sets[] = $phenotype['modifiers'] ?? null;
        $sets[] = $character->subtypeData()['modifiers'] ?? null;
        foreach (GameTrait::whereIn('id', $character->traits ?? [])->get() as $t) {
            $sets[] = $t->modifiers;
        }
        foreach (Mutation::whereIn('id', $character->mutations ?? [])->get() as $m) {
            $sets[] = $m->modifiers;
        }
        // Continued Growth: each failed Willpower check gave +1 S, +1 E (maximums too) and -1 I
        if ($g = (int) ($character->growth ?? 0)) {
            $sets[] = ['mods' => ['S' => $g, 'E' => $g, 'I' => -$g], 'max' => ['S' => $g, 'E' => $g]];
        }

        return $sets;
    }

    /** Recompute final abilities, maximums, max HP and AP from the character's choices. */
    public static function recalculate(Character $character): void
    {
        if (($character->kind ?? Character::PC) !== Character::PC) {
            // Quick NPCs, creatures and vehicles: abilities are typed in directly (creatures can go past 10).
            $abilities = [];
            foreach (array_keys(self::ABILITIES) as $a) {
                $abilities[$a] = max(0, min(20, (int) ($character->base_abilities[$a] ?? 5)));
            }
            $character->abilities = $abilities;
            $character->ability_max = array_fill_keys(array_keys(self::ABILITIES), 20);

            return;
        }
        $sub = $character->subtypeData();
        $result = self::applyModifiers(
            $character->base_abilities ?? [],
            self::modifierSets($character),
            $character->ability_bonus_choice,
            (int) ($sub['choose_ability_bonus'] ?? 0),
        );
        $character->abilities = $result['abilities'];
        $character->ability_max = $result['max'];
        $character->hp_modifier = $result['hp'];
        $character->ap_max = self::BASE_AP + $result['ap'];
    }

    public static function hpMaxPerLocation(Character $character): int
    {
        $phenotype = $character->phenotypeData();
        $mult = (int) ($phenotype['hp_multiplier'] ?? 2);
        // e.g. super mutants: double Endurance plus the Endurance ability bonus
        $abilityBonus = 0;
        foreach ($phenotype['modifiers']['hp_ability_bonus'] ?? [] as $a) {
            $abilityBonus += self::abilityBonus((int) ($character->abilities[$a] ?? 1));
        }

        return max(1, ($character->abilities['E'] ?? 1) * $mult + $abilityBonus + (int) $character->hp_modifier);
    }

    /**
     * Bonus or penalty dice that always apply to a skill, from the phenotype, its feature/subtype,
     * traits and mutations. Positive = bonus die size, negative = penalty die size.
     * Later sets replace earlier ones for the same skill (Nightkin replaces the Oversized Stealth penalty).
     *
     * @return array<string, int>
     */
    public static function skillDice(Character $character): array
    {
        $dice = [];
        foreach (self::modifierSets($character) as $set) {
            foreach ($set['skill_dice'] ?? [] as $skill => $die) {
                $dice[$skill] = (int) $die;
            }
        }

        return array_filter($dice);
    }

    /** @return array<int, array{name:string, category:string, abilities:array, base:int, tag:bool, rank:int, bonus:int, total:int}> */
    public static function skillTable(Character $character): array
    {
        $ab = $character->abilities ?? [];
        $tags = $character->allTagSkills();
        $ranks = $character->skill_ranks ?? [];
        $bonuses = array_merge($character->subtypeData()['skill_bonus'] ?? [], $character->skill_bonus ?? []);
        $skillDice = self::skillDice($character);
        $rows = [];
        foreach (Skill::orderBy('category')->orderBy('name')->get() as $skill) {
            $base = array_sum(array_map(fn ($a) => (int) ($ab[$a] ?? 0), $skill->abilities));
            $tag = in_array($skill->name, $tags, true);
            $rank = (int) ($ranks[$skill->name] ?? 0);
            $bonus = (int) ($bonuses[$skill->name] ?? 0);
            $rows[] = [
                'name' => $skill->name,
                'category' => $skill->category,
                'abilities' => $skill->abilities,
                'base' => $base,
                'tag' => $tag,
                'rank' => $rank,
                'bonus' => $bonus,
                'dice' => $skillDice[$skill->name] ?? 0, // +10 = 1d10 bonus die, -10 = 1d10 penalty die
                'total' => $base + ($tag ? self::TAG_BONUS : 0) + (self::RANK_BONUS[$rank] ?? 0) + $bonus,
            ];
        }

        return $rows;
    }

    /** XP needed to reach the next level (XP resets to 0 on each level up). */
    public static function xpForNextLevel(int $level): ?int
    {
        return self::LEVEL_XP[$level + 1] ?? null;
    }

    /** The level this much XP would take a character to, spending it one level at a time ("XP level"). */
    public static function xpLevel(int $level, int $xp): int
    {
        while (($cost = self::xpForNextLevel($level)) !== null && $xp >= $cost) {
            $xp -= $cost;
            $level++;
        }

        return $level;
    }

    /** All the XP spent getting from level 1 to $level. */
    public static function xpSpent(int $level): int
    {
        return array_sum(array_filter(self::LEVEL_XP, fn ($l) => $l <= $level, ARRAY_FILTER_USE_KEY));
    }

    /** Skill points for buying a skill from $from ranks up to $to (negative when selling ranks back). */
    public static function rankCost(int $from, int $to): int
    {
        $total = fn (int $r) => array_sum(array_slice(self::RANK_COST, 0, max(0, $r)));

        return $total($to) - $total($from);
    }

    /** Levels that grant a perk: every even level. */
    public static function grantsPerk(int $level): bool
    {
        return $level % 2 === 0;
    }
}
