<?php

namespace App\Game;

use App\Models\Character;
use App\Models\StatusEffect;

/**
 * Attack rolls, defense, hit locations and damage (Rules tab: Determining an Attack,
 * Hit Locations & Called Shots, Taking Damage).
 */
class Combat
{
    /**
     * Ability die added to attacks. "hit": rolled as a bonus die on the attack roll (ranged).
     * "damage": added to the damage instead (melee and unarmed, usually Strength).
     */
    public const ATTACK_ABILITY = [
        'Long Guns' => ['P', 'hit'],
        'Handguns' => ['D', 'hit'],
        'Big Guns' => ['P', 'hit'],
        'Archery' => ['D', 'hit'],
        'Explosives' => ['P', 'hit'],
        'Throw' => ['D', 'hit'],
        'Melee' => ['S', 'damage'],
        'Unarmed' => ['S', 'damage'],
    ];

    /** Called shot: declared before rolling, adds 2d10 penalty dice. */
    public const CALLED_SHOT_PENALTY = [10, 10];

    public function __construct(private Dice $dice) {}

    /** Hit location from the d10 (ones digit) of the attack roll. */
    /**
     * Where each bullet of a burst lands (Rules tab: Determining Hit Location for Multiple Hits). The first
     * hit's location decides the column; torso hits stay on the body. Creatures without the standard
     * anatomy take every bullet where the first one hit.
     *
     * @return string[] location keys, one per hit
     */
    public static function burstLocations(Character $target, string $first, int $hits): array
    {
        if (! $target->hasStandardAnatomy() || $hits <= 1) {
            return array_fill(0, max(1, $hits), $first);
        }
        $column = match (true) {
            $first === 'head' => 'head',
            str_contains($first, 'arm') => 'arm',
            str_contains($first, 'leg') => 'leg',
            default => 'body',
        };
        $side = str_starts_with($first, 'left') ? 'left' : 'right';
        $chart = [
            'head' => ['head', 'head', 'arm', 'body', 'arm'],
            'arm' => ['arm', 'arm', 'body', 'head', 'body'],
            'leg' => ['leg', 'leg', 'body', 'arm', 'head'],
            'body' => ['body', 'body', 'body', 'body', 'body'],
        ];
        $extra = ['head' => 'body', 'arm' => 'arm', 'leg' => 'body', 'body' => 'body']; // "additional hits"
        $out = [$first];
        for ($i = 1; $i < $hits; $i++) {
            $part = $chart[$column][$i] ?? $extra[$column];
            $out[] = match ($part) {
                'head' => 'head',
                'arm' => "{$side}_arm",
                'leg' => "{$side}_leg",
                default => 'torso',
            };
        }

        return $out;
    }

    /**
     * Downed: the head or torso (a creature's head, body or thorax) is at 0 HP. A downed character or
     * NPC can't spend AP or act; they can only end their turn. Healing brings them back.
     */
    public static function isDowned(Character $c): bool
    {
        if ($c->isVehicle()) {
            return false;
        }
        $hp = $c->hp_current ?? [];
        foreach ($c->locations() as $key => $loc) {
            $vital = in_array($key, ['head', 'torso'], true) || preg_match('/\b(head|torso|body|thorax|chest|core)\b/i', $loc['label']);
            if ($vital && array_key_exists($key, $hp) && (int) $hp[$key] <= 0) {
                return true;
            }
        }

        return false;
    }

    public static function locationFromRoll(int $d100, Character $target): string
    {
        if (! $target->hasStandardAnatomy()) {
            $keys = array_keys($target->locations());

            return $keys[($d100 - 1) % count($keys)];
        }
        $d10 = $d100 % 10;

        return match (true) {
            $d10 === 1 => 'head',
            $d10 === 2 => 'torso',
            $d10 <= 4 && $d10 >= 3 => 'right_arm',
            $d10 <= 6 && $d10 >= 5 => 'left_arm',
            $d10 <= 8 && $d10 >= 7 => 'right_leg',
            default => 'left_leg', // 9 and 0
        };
    }

    /** Skill total for a character, falling back to 0 for unknown skills. */
    public static function skillTotal(Character $character, string $skill): int
    {
        foreach (Vdsg::skillTable($character) as $row) {
            if ($row['name'] === $skill) {
                return $row['total'];
            }
        }

        return 0;
    }

    /**
     * Roll an attack. Returns everything the reaction step needs.
     *
     * @param  int[]  $bonus  extra bonus dice sizes
     * @param  int[]  $penalty  extra penalty dice sizes
     */
    public function attack(Character $attacker, Character $target, string $skill, string $damage, ?string $called, array $bonus, array $penalty, ?string $weapon): array
    {
        $targetValue = self::skillTotal($attacker, $skill);
        $notes = [];
        [$ability, $mode] = self::ATTACK_ABILITY[$skill] ?? [null, null];
        $abilityDie = $ability ? Vdsg::abilityDie((int) ($attacker->abilities[$ability] ?? 1)) : null;
        if ($abilityDie && $mode === 'hit') {
            $bonus = [...$bonus, ...Equipment::diceList($abilityDie)];
            $notes[] = "+{$abilityDie} ({$ability}) to hit";
        }
        if ($abilityDie && $mode === 'damage') {
            $damage .= "+{$abilityDie}";
            $notes[] = "+{$abilityDie} ({$ability}) damage";
        }
        if ($called) {
            $penalty = [...$penalty, ...self::CALLED_SHOT_PENALTY];
            $notes[] = 'called shot: 2d10 penalty';
        }
        $roll = $this->dice->check($targetValue, (int) ($attacker->abilities['L'] ?? 5), $bonus, $penalty);
        $autoHit = $this->hasEffect($target, 'paralyzed');

        return [
            'skill' => $skill,
            'weapon' => $weapon,
            'damage' => $damage,
            'called' => $called,
            'roll' => $roll,
            'notes' => $notes,
            'auto_hit' => $autoHit && $roll['success'],
        ];
    }

    /**
     * Defender's reaction: add their Defense die to the attack result. The attack still hits if the
     * new result is at or under the attacker's skill.
     */
    public function defend(array $attack, ?string $die): array
    {
        $roll = $attack['roll'];
        if (! $die || ! empty($attack['auto_hit'])) {
            return ['die' => null, 'rolled' => 0, 'result' => $roll['result'], 'hit' => $roll['success']];
        }
        $rolled = $this->dice->expression($die)['total'];
        $result = $roll['result'] + $rolled;
        $hit = $roll['critical'] || $result <= $roll['target'];

        return ['die' => $die, 'rolled' => $rolled, 'result' => $result, 'hit' => $hit];
    }

    /** Roll damage; critical hits multiply the number of damage dice by 2. */
    public function rollDamage(string $expression, bool $critical): array
    {
        $expr = preg_replace('/[^0-9d+\-]/i', '', strtolower($expression)) ?: '0';
        if ($critical) {
            $expr = preg_replace_callback('/(\d*)d(\d+)/', fn ($m) => (($m[1] === '' ? 1 : (int) $m[1]) * 2).'d'.$m[2], $expr);
        }

        return $this->dice->expression($expr);
    }

    /**
     * Apply damage to one location (or every location for area damage).
     * Worn armour soaks up to its Soak; the soaked amount comes off the armour's own HP, the rest
     * goes to the hit location. Dropping a location to 0 adds the Crippled condition.
     * With $preview nothing is saved: it shows what the damage would do (the attack screen's confirm step).
     */
    public static function applyDamage(Character $target, string $location, int $amount, bool $soak = true, ?int $userId = null, bool $preview = false): array
    {
        $locations = $target->locations();
        $keys = $location === 'all' ? array_keys($locations) : [$location];
        $hp = $target->hp_current ?? [];
        $report = [];
        $items = $soak ? $target->items()->with('item')->get() : collect();
        foreach ($keys as $key) {
            if (! isset($locations[$key])) {
                continue;
            }
            $absorbed = 0;
            $armourName = null;
            if ($soak) {
                $piece = Equipment::armourAt($target, $key, $items)[0] ?? null;
                $natural = (int) ($locations[$key]['soak'] ?? 0);
                if ($piece && $piece['soak'] >= $natural && $piece['soak'] > 0) {
                    $absorbed = min($piece['soak'], $amount);
                    $condition = $piece['item']->condition ?? [];
                    $condition[$key] = max(0, $piece['hp'] - $absorbed);
                    if (! $preview) {
                        $piece['item']->condition = $condition;
                        $piece['item']->save();
                    }
                    $armourName = $piece['item']->name;
                } elseif ($natural > 0) {
                    // natural armour (hide, chitin, plating) soaks without wearing down
                    $absorbed = min($natural, $amount);
                    $armourName = 'natural armour';
                }
            }
            $taken = $amount - $absorbed;
            $before = (int) ($hp[$key] ?? $locations[$key]['max']);
            $after = max(0, $before - $taken);
            $hp[$key] = $after;
            $report[] = [
                'location' => $locations[$key]['label'], 'key' => $key, 'damage' => $amount,
                'soaked' => $absorbed, 'armour' => $armourName, 'taken' => $taken, 'hp' => $after,
                'crippled' => $before > 0 && $after === 0,
            ];
            if ($before > 0 && $after === 0 && ! $preview) {
                self::addEffect($target, 'crippled', $userId, $key, $locations[$key]['label']);
            }
        }
        if (! $preview) {
            $target->hp_current = $hp;
            $target->save();
        }

        return $report;
    }

    public static function heal(Character $target, string $location, int $amount): void
    {
        $locations = $target->locations();
        $hp = $target->hp_current ?? [];
        foreach ($location === 'all' ? array_keys($locations) : [$location] as $key) {
            if (isset($locations[$key])) {
                $hp[$key] = min($locations[$key]['max'], (int) ($hp[$key] ?? 0) + $amount);
                if ($hp[$key] > 0) {
                    $target->statusEffects()->where('key', 'crippled')->where('location', $key)->delete();
                }
            }
        }
        $target->hp_current = $hp;
        $target->save();
    }

    /** Add a status effect from the catalogue (or a custom one). */
    public static function addEffect(Character $target, ?string $key, ?int $userId, ?string $location = null, ?string $suffix = null, array $overrides = []): StatusEffect
    {
        $c = Conditions::CATALOGUE[$key] ?? null;
        $size = $overrides['die_size'] ?? $c['die'] ?? null;

        return $target->statusEffects()->create([
            'key' => $c ? $key : null,
            'name' => ($overrides['name'] ?? $c['name'] ?? 'Effect').($suffix ? " ({$suffix})" : ''),
            'positive' => $overrides['positive'] ?? $c['positive'] ?? false,
            'die_size' => $size,
            'die_value' => $size,
            'ticks' => $size ? ($overrides['ticks'] ?? $c['ticks'] ?? 'start') : 'none',
            'location' => $location,
            'notes' => $overrides['notes'] ?? null,
            'applied_by' => $userId,
        ]);
    }

    public function hasEffect(Character $character, string $key): bool
    {
        return $character->statusEffects()->where('key', $key)->exists();
    }

    /**
     * Drop status dice that tick at this point of the character's turn. Effects whose die reaches 0 end.
     *
     * @return string[] log lines
     */
    public static function tick(Character $character, string $phase): array
    {
        $lines = [];
        foreach ($character->statusEffects()->where('ticks', $phase)->whereNotNull('die_value')->get() as $effect) {
            $effect->die_value = max(0, $effect->die_value - 1);
            if ($effect->die_value === 0) {
                $effect->delete();
                $lines[] = "{$character->name}: {$effect->name} ended.";
            } else {
                $effect->save();
                $lines[] = "{$character->name}: {$effect->name} die is now {$effect->die_value}.";
            }
        }

        return $lines;
    }
}
