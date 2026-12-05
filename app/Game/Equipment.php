<?php

namespace App\Game;

use App\Models\Character;
use App\Models\CharacterItem;

/**
 * What a character is wielding and wearing.
 * - Weapons: category "Weapons". Equipped weapons need a free weapon slot.
 * - Worn gear: equipped Apparel and Gear. "Equip Slots(+2)" on armour adds general weapon slots;
 *   "Equip Slot +1 (Handguns)" on a holster adds a slot only for that kind of weapon.
 *   A maximum of 4 holsters count.
 * - Armour soak and armour dice come from equipped Apparel.
 */
class Equipment
{
    /** Weapon slots everyone has before gear (two hands). */
    public const BASE_WEAPON_SLOTS = 2;

    public const MAX_HOLSTERS = 4;

    /** Which armour column covers each hit location. */
    public const SOAK_COLUMN = [
        'head' => 'head soak/hp',
        'torso' => 'torso soak/hp',
        'right_arm' => 'arm soak/hp',
        'left_arm' => 'arm soak/hp',
        'right_leg' => 'leg soak/hp',
        'left_leg' => 'leg soak/hp',
    ];

    public static function isWeapon(CharacterItem $ci): bool
    {
        return $ci->category === 'Weapons';
    }

    public static function isWearable(CharacterItem $ci): bool
    {
        return in_array($ci->category, ['Apparel', 'Gear'], true);
    }

    public static function isHolster(CharacterItem $ci): bool
    {
        return stripos($ci->name, 'holster') !== false;
    }

    /** "Handguns", "Long Guns", "Melee"… from the catalogue section. */
    public static function weaponType(CharacterItem $ci): ?string
    {
        return $ci->item?->section;
    }

    public static function properties(CharacterItem $ci): string
    {
        return (string) ($ci->stats()['properties'] ?? '');
    }

    /**
     * Slots a piece of worn gear gives.
     *
     * @return array{general:int, typed:array<string,int>}
     */
    public static function slotsFrom(CharacterItem $ci): array
    {
        $props = self::properties($ci);
        $general = 0;
        $typed = [];
        // "Equip Slot +1 (Handguns)"
        if (preg_match_all('/Equip\s*Slots?\s*\+\s*(\d+)\s*\(([^)]+)\)/i', $props, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $typed[trim($hit[2])] = ($typed[trim($hit[2])] ?? 0) + (int) $hit[1];
            }
        }
        // "Equip Slots(+2)" / "Equip Slots (+3)"
        if (preg_match_all('/Equip\s*Slots?\s*\(\s*\+\s*(\d+)\s*\)/i', $props, $m)) {
            $general += array_sum(array_map('intval', $m[1]));
        }

        return ['general' => $general, 'typed' => $typed];
    }

    /**
     * Weapon slot summary for a character.
     *
     * @param  iterable<CharacterItem>|null  $items  override (used to test a change before saving)
     */
    public static function weaponSlots(Character $character, ?iterable $items = null): array
    {
        $items = collect($items ?? $character->items()->with('item')->get());
        $worn = $items->filter(fn ($i) => $i->equipped && self::isWearable($i));
        $general = self::BASE_WEAPON_SLOTS;
        $typed = [];
        $holsters = 0;
        foreach ($worn as $gear) {
            $count = self::isHolster($gear) ? $gear->quantity : 1;
            if (self::isHolster($gear)) {
                $count = max(0, min($count, self::MAX_HOLSTERS - $holsters));
                $holsters += $count;
            }
            $s = self::slotsFrom($gear);
            $general += $s['general'] * $count;
            foreach ($s['typed'] as $type => $n) {
                $typed[$type] = ($typed[$type] ?? 0) + $n * $count;
            }
        }

        $byType = [];
        // natural weapons (claws, bites, built-in guns) don't take a slot
        foreach ($items->filter(fn ($i) => $i->equipped && self::isWeapon($i) && ! $i->isNatural()) as $w) {
            $t = self::weaponType($w) ?? 'Other';
            $byType[$t] = ($byType[$t] ?? 0) + $w->quantity;
        }
        // weapons use matching holster slots first, the rest need general slots
        $overflow = 0;
        foreach ($byType as $type => $n) {
            $overflow += max(0, $n - ($typed[$type] ?? 0));
        }
        $used = array_sum($byType);

        return [
            'general' => $general,
            'typed' => $typed,
            'total' => $general + array_sum($typed),
            'used' => $used,
            'holsters' => $holsters,
            'fits' => $overflow <= $general,
        ];
    }

    /** Parse "2/40", "2-12" or "-/-" into [soak, hp]. */
    public static function parseSoak(?string $value): ?array
    {
        if ($value && preg_match('/(\d+)\s*[\/-]\s*(\d+)/', $value, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }

        return null;
    }

    /**
     * Worn armour pieces covering a location: [{item, soak, hp, hp_max}], best soak first.
     * Armour HP is tracked per location in the item's "condition".
     */
    public static function armourAt(Character $character, string $location, ?iterable $items = null): array
    {
        $column = self::SOAK_COLUMN[$location] ?? null;
        if (! $column) {
            return [];
        }
        $out = [];
        foreach (collect($items ?? $character->items()->with('item')->get()) as $ci) {
            if (! $ci->equipped || $ci->category !== 'Apparel' || $ci->item?->section === 'Shield') {
                continue;
            }
            $parsed = self::parseSoak($ci->stats()[$column] ?? null);
            if (! $parsed) {
                continue;
            }
            [$soak, $hpMax] = $parsed;
            $hp = (int) ($ci->condition[$location] ?? $hpMax);
            $out[] = ['item' => $ci, 'soak' => $hp > 0 ? $soak : 0, 'hp' => $hp, 'hp_max' => $hpMax];
        }
        usort($out, fn ($a, $b) => $b['soak'] <=> $a['soak']);

        return $out;
    }

    /**
     * Dice a character may defend with: their Agility die plus any worn armour or shield die.
     *
     * @return array<int, array{label:string, die:string}>
     */
    public static function defenseOptions(Character $character): array
    {
        $options = [];
        $agi = Vdsg::abilityDie((int) ($character->abilities['A'] ?? 1));
        if ($agi) {
            $options[] = ['label' => "Agility ($agi)", 'die' => $agi];
        }
        // NPC stat blocks give their combined defense dice on the first line, e.g. "1d6+2d4" or "1d12 bonus"
        $statBlock = strtok((string) ($character->npc_data['defense'] ?? ''), "\n");
        if ($statBlock && preg_match('/^\s*(\d*d\d+(?:\s*\+\s*\d*d\d+)*)/i', $statBlock, $m)) {
            $die = strtolower(preg_replace('/\s+/', '', $m[1]));
            $options[] = ['label' => "Defense dice ({$die})", 'die' => $die];
        }
        foreach ($character->items()->with('item')->where('equipped', true)->where('category', 'Apparel')->get() as $ci) {
            $die = $ci->stats()['armour dice'] ?? null;
            if ($die && preg_match('/^\d*d\d+$/i', trim($die))) {
                $options[] = ['label' => "{$ci->name} ({$die})", 'die' => strtolower(trim($die))];
            }
        }
        usort($options, fn ($a, $b) => self::average($b['die']) <=> self::average($a['die']));

        return $options;
    }

    public static function average(string $dice): float
    {
        $total = 0;
        foreach (explode('+', $dice) as $part) {
            if (preg_match('/^(\d*)d(\d+)$/i', trim($part), $m)) {
                $total += ($m[1] === '' ? 1 : (int) $m[1]) * ((int) $m[2] + 1) / 2;
            }
        }

        return $total;
    }

    /** "2d10" → [10, 10] for Dice::check bonus/penalty lists. */
    public static function diceList(?string $dice): array
    {
        $out = [];
        foreach (preg_split('/\s*\+\s*/', (string) $dice) as $part) {
            if (preg_match('/^(\d*)d(\d+)$/i', trim($part), $m)) {
                $out = [...$out, ...array_fill(0, min(20, $m[1] === '' ? 1 : (int) $m[1]), (int) $m[2])];
            }
        }

        return $out;
    }
}
