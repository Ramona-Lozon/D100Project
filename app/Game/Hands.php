<?php

namespace App\Game;

use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\GameTrait;

/**
 * What a character holds, and what holding and using things costs (VDSG: Drawing & Holstering, Weapons tab).
 *
 * - Everyone has a dominant ("main") hand and an off hand. A two-handed item fills both and counts as
 *   being in the dominant hand (held = "both").
 * - How many hands a weapon needs: ranged weapons go by their type (handguns and explosives one, long guns,
 *   big guns and bows two); melee weapons need two if they're Two-Handed or have no one-handed AP cost,
 *   and Versatile melee weapons (with damage dice in the brackets) can be held in one hand or two.
 *   Unarmed weapons (gauntlets, knuckles), integrated weapons and natural attacks don't take a hand.
 * - An attack with the off hand has a 1d10 penalty unless the character is Ambidextrous.
 */
class Hands
{
    public const MAIN = 'main';

    public const OFF = 'off';

    public const BOTH = 'both';

    public const DRAW_AP = 3;          // VDSG: drawing a weapon (free if it's used to attack straight away)

    public const PICK_UP_AP = 3;       // VDSG: grab item off the ground / out of the inventory

    public const OFF_HAND_PENALTY = '1d10';

    private const RANGED = ['Handguns', 'Long Guns', 'Big Guns', 'Archery'];

    /** The skill an item is used with: a stat block attack says so, otherwise its catalogue section. */
    public static function skill(CharacterItem $i): ?string
    {
        if ($i->category !== 'Weapons') {
            return null;
        }

        return $i->stats()['skill'] ?? match ($i->item?->section) {
            'Integrated', null => 'Unarmed',
            default => $i->item->section,
        };
    }

    /** melee | ranged | unarmed | thrown (explosives and throw-skill weapons) | object (not a weapon) */
    public static function kind(CharacterItem $i): string
    {
        $skill = self::skill($i);

        return match (true) {
            $skill === null => 'object',
            in_array($skill, self::RANGED, true) => 'ranged',
            $skill === 'Melee' => 'melee',
            $skill === 'Unarmed' => 'unarmed',
            default => 'thrown',
        };
    }

    public static function properties(CharacterItem $i): string
    {
        return strtolower((string) ($i->stats()['properties'] ?? ''));
    }

    /**
     * Hands an item needs and can use: [min, max]. 0 for things that are worn or part of the body.
     *
     * @return array{0:int, 1:int}
     */
    public static function hands(CharacterItem $i): array
    {
        if ($i->isNatural() || $i->item?->section === 'Integrated') {
            return [0, 0];
        }
        $props = self::properties($i);
        $twoHanded = (bool) preg_match('/two[\s-]?handed/', $props);

        return match (self::kind($i)) {
            'unarmed' => [0, 0],
            'ranged' => in_array(self::skill($i), ['Handguns'], true) && ! $twoHanded ? [1, 1] : [2, 2],
            'melee' => match (true) {
                $twoHanded => [2, 2],
                ($ap = self::ap($i)) && $ap['one'] === null && $ap['two'] !== null => [2, 2],
                self::versatileDice($i) !== null => [1, 2],
                default => [1, 1],
            },
            default => [1, 1], // thrown weapons, explosives and any other object
        };
    }

    /** "versatile (1d8)" → "1d8": the damage when a Versatile melee weapon is used in two hands. */
    public static function versatileDice(CharacterItem $i): ?string
    {
        return preg_match('/versatile\s*\(\s*(\d*d\d+)\s*\)/', self::properties($i), $m) ? $m[1] : null;
    }

    /**
     * The weapon's AP costs. Melee is "one hand / two hands / thrown" ("3/2/--"), ranged is "single / burst"
     * ("2/3"). A single number is the cost of every use.
     *
     * @return array{one:?int, two:?int, thrown:?int, single:?int, burst:?int}|null
     */
    public static function ap(CharacterItem $i): ?array
    {
        $text = (string) ($i->stats()['action point cost'] ?? '');
        if (! preg_match('/\d/', $text)) {
            return null;
        }
        // "2/3" and "2-3" both list two costs; "--" is a use the weapon doesn't have
        $parts = array_map(fn ($p) => preg_match('/(\d+)/', $p, $m) ? (int) $m[1] : null, preg_split('/\s*\/\s*|(?<=\d)\s*-\s*(?=\d)/', $text));
        if (count($parts) === 1) {
            $parts = [$parts[0], $parts[0], null];
        }

        return [
            'one' => $parts[0] ?? null, 'two' => $parts[1] ?? null, 'thrown' => $parts[2] ?? null,
            'single' => $parts[0] ?? null, 'burst' => $parts[1] ?? null,
        ];
    }

    /** AP for one attack with the item, the way it's held (or would be held when drawn). */
    public static function attackAp(CharacterItem $i, ?string $held = null): int
    {
        $ap = self::ap($i);
        if (! $ap) {
            return 3;
        }
        if (self::kind($i) === 'melee') {
            $two = $held === self::BOTH || self::hands($i)[0] === 2;

            return $two ? ($ap['two'] ?? $ap['one'] ?? 3) : ($ap['one'] ?? $ap['two'] ?? 3);
        }

        return $ap['single'] ?? $ap['burst'] ?? 3;
    }

    /** VDSG: holstering or sheathing takes the same AP as an attack with the weapon. Other things: 3 AP. */
    public static function holsterAp(CharacterItem $i): int
    {
        return $i->category === 'Weapons' ? self::attackAp($i, $i->held) : self::PICK_UP_AP;
    }

    /** @return array{main:?CharacterItem, off:?CharacterItem} */
    public static function held(Character $c, ?iterable $items = null): array
    {
        $items = collect($items ?? $c->items()->with('item')->whereNotNull('held')->get());

        return [
            'main' => $items->first(fn ($i) => in_array($i->held, [self::MAIN, self::BOTH], true)),
            'off' => $items->first(fn ($i) => in_array($i->held, [self::OFF, self::BOTH], true)),
        ];
    }

    /** Hands a character can't use: a crippled arm can't hold anything. */
    public static function crippledHands(Character $c): array
    {
        $hp = $c->hp_current ?? [];
        $out = [];
        // the dominant hand is the right arm, the off hand the left ("Right Arm", "R.Arm"…)
        foreach ($c->locations() as $key => $loc) {
            $label = strtolower($loc['label'].' '.$key);
            $hand = match (true) {
                (bool) preg_match('/\b(right|r)[\s._]*arm/', $label) => 'main',
                (bool) preg_match('/\b(left|l)[\s._]*arm/', $label) => 'off',
                default => null,
            };
            if ($hand && array_key_exists($key, $hp) && (int) $hp[$key] <= 0) {
                $out[] = $hand;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Why the item can't go into that hand (null if it can). $hand is main, off or both.
     */
    public static function cantHold(Character $c, CharacterItem $i, string $hand): ?string
    {
        [$min, $max] = self::hands($i);
        if ($max === 0) {
            return "{$i->name} doesn't need a hand: it's always ready.";
        }
        if ($hand === self::BOTH && $max < 2) {
            return "{$i->name} can't be used with two hands.";
        }
        if ($hand !== self::BOTH && $min === 2) {
            return "{$i->name} needs both hands.";
        }
        $crippled = self::crippledHands($c);
        $needs = $hand === self::BOTH ? ['main', 'off'] : [$hand];
        foreach ($needs as $h) {
            if (in_array($h, $crippled, true)) {
                return "{$c->name}'s ".($h === 'main' ? 'dominant' : 'off')." arm is crippled.";
            }
        }
        $held = self::held($c);
        foreach ($needs as $h) {
            if ($held[$h] && $held[$h]->id !== $i->id) {
                return "{$c->name}'s ".($h === 'main' ? 'dominant' : 'off')." hand is holding {$held[$h]->name}. Holster or drop it first.";
            }
        }

        return null;
    }

    /** The hand an item would go into when drawn as part of an attack: dominant first, two hands if needed. */
    public static function freeHandFor(Character $c, CharacterItem $i): ?string
    {
        [$min] = self::hands($i);
        $order = $min === 2 ? [self::BOTH] : [self::MAIN, self::OFF];
        foreach ($order as $hand) {
            if (! self::cantHold($c, $i, $hand)) {
                return $hand;
            }
        }

        return null;
    }

    /**
     * The Ambidextrous trait (characters), or "Ambidextrous" among an NPC's traits: a stat block's traits
     * are copied into the NPC's notes, and the Overseer can write it there for any NPC.
     */
    public static function ambidextrous(Character $c): bool
    {
        if ($c->traits && GameTrait::whereIn('id', $c->traits)->where('name', 'Ambidextrous')->exists()) {
            return true;
        }

        return ! $c->isPlayerCharacter() && (bool) preg_match('/\bambidextrous\b/i', ($c->notes ?? '').' '.json_encode($c->npc_data ?? []));
    }

    /**
     * Movement per AP in inches (1" = one 5ft hex): phenotype speed ("1\" per AP walking, 2\" running"),
     * or an NPC's "6/Run 12" spread over their AP.
     *
     * @return array{walk:float, run:float}
     */
    public static function movement(Character $c): array
    {
        $speed = (string) ($c->phenotypeData()['speed'] ?? '');
        if (preg_match('/([\d.]+)\s*"\s*per AP walking(?:,\s*([\d.]+)\s*"\s*running)?/i', $speed, $m)) {
            return ['walk' => (float) $m[1], 'run' => (float) ($m[2] ?? $m[1] * 2)];
        }
        // NPCs list movement for the whole turn: "6/Run 12", "5\" (walk)\n10\" (run)", "4\" (crawl)…Cannot run"
        $npc = (string) ($c->npc_data['movement'] ?? '');
        $ap = max(1, (int) $c->ap_max);
        if (preg_match('/([\d.]+)/', $npc, $m)) {
            $walk = round((float) $m[1] / $ap, 2);
            $run = match (true) {
                (bool) preg_match('/cannot run/i', $npc) => $walk,
                (bool) preg_match('/run\s*([\d.]+)|([\d.]+)\s*"?\s*\(run\)/i', $npc, $r) => round((float) ($r[1] ?: $r[2]) / $ap, 2),
                default => $walk * 2,
            };

            return ['walk' => $walk, 'run' => $run];
        }

        return ['walk' => 1.0, 'run' => 2.0];
    }

    /**
     * An NPC starts a fight with the first weapon of their stat block drawn (two-handed ones in both hands).
     * An Ambidextrous NPC with two of that weapon has one in each hand. Natural weapons don't need drawing.
     *
     * @param  CharacterItem[]  $weapons  their weapons, in the order the stat block lists them
     */
    public static function drawFirst(Character $npc, iterable $weapons): void
    {
        $weapons = collect($weapons)->map->load('item');
        $first = $weapons->first(fn ($w) => ! $w->isNatural() && self::hands($w)[1] > 0);
        if (! $first || $weapons->contains(fn ($w) => $w->held)) {
            return;
        }
        [$min] = self::hands($first);
        if ($min === 2) {
            $first->update(['held' => self::BOTH]);

            return;
        }
        $first->update(['held' => self::MAIN]);
        if (! self::ambidextrous($npc)) {
            return;
        }
        // the second one of the pair: from the same stack ("Scrap Sword ×2"), or another of the same name
        if ($first->quantity > 1) {
            $first->update(['quantity' => $first->quantity - 1]);
            $first->replicate()->fill(['quantity' => 1, 'held' => self::OFF])->save();
        } elseif ($twin = $weapons->first(fn ($w) => $w->id !== $first->id && strcasecmp($w->name, $first->name) === 0 && self::hands($w)[0] === 1)) {
            $twin->update(['held' => self::OFF]);
        }
    }
}
