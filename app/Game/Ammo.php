<?php

namespace App\Game;

use App\Models\Character;
use App\Models\CharacterItem;

/**
 * Ammunition for ranged weapons.
 *
 * A weapon's ammo comes from its "ammo" stat ("8/.38" = 8 rounds of .38, "belt/5.56mm" = belt fed) or, for a
 * stat block weapon, from its text ("(.38/6, Holdout)"). The type is matched to ammunition in the inventory:
 * ".38" and ".38 S&W" → ".38 Smith & Wesson", "MFC" → "Microfusion Cell (MFC)", "12ga" → "12 Guage
 * Shotshell", "R. Bolts" → "Rebar Bolts"… Anything else matches an inventory item with that name.
 *
 * Magazine weapons keep a loaded count (character_items.loaded; null = full). Belt-fed weapons, and ones whose
 * reload is part of the attack (plain "Loading": bows, single-shot guns), take each round straight from the
 * inventory instead.
 */
class Ammo
{
    /**
     * @return array{type:string, capacity:?int, fed:bool}|null  null when the weapon doesn't use ammo
     */
    public static function info(CharacterItem $w): ?array
    {
        if ($w->isNatural() || Hands::kind($w) !== 'ranged') {
            return null;
        }
        $stats = $w->stats();
        $ammo = trim((string) ($stats['ammo'] ?? ''));
        // a stat block's own text wins over the catalogue: its raider pistol may take .38, not 9mm
        if (preg_match('/\(\s*([^(),\/"]+?)\s*\/\s*(\d+|chain\s*fed|belt)\b/i', (string) ($w->data['damage'] ?? ''), $m) && self::known($m[1])) {
            [$type, $size] = [$m[1], $m[2]]; // "(.38/6)", "(9mm/Chain Fed)"
        } elseif (preg_match('/^\s*(\d+|belt|chain\s*fed)\s*\/\s*([^\/]+?)(?:\s+or\b.*)?$/i', $ammo, $m)) {
            [$size, $type] = [$m[1], $m[2]];
        } else {
            return null;
        }
        $type = trim(rtrim($type, '*'));
        $capacity = ctype_digit($size) ? (int) $size : null;
        $loadedWithAttack = WeaponModes::reloadAp($w) === null; // plain Loading: each shot is loaded as it's fired

        return ['type' => $type, 'capacity' => $loadedWithAttack ? null : $capacity, 'fed' => $capacity === null || $loadedWithAttack];
    }

    /** Rounds in the weapon (magazine weapons), or spare rounds in the inventory (fed weapons). */
    public static function loaded(Character $c, CharacterItem $w, array $info): int
    {
        return $info['fed'] ? self::spare($c, $info) : ($w->loaded ?? $info['capacity']);
    }

    /** Matching ammunition in the inventory. */
    public static function stacks(Character $c, array $info)
    {
        $rows = $c->items()->where('category', '!=', 'Weapons')->get()
            ->map(fn ($i) => [$i, self::score($info['type'], $i->name)])->filter(fn ($p) => $p[1] !== null);
        $best = $rows->min(fn ($p) => $p[1]);

        return $rows->filter(fn ($p) => $p[1] === $best)->map(fn ($p) => $p[0])->values();
    }

    public static function spare(Character $c, array $info): int
    {
        return (int) self::stacks($c, $info)->sum('quantity');
    }

    /** Take up to $n rounds out of the inventory. Returns how many were taken. */
    public static function take(Character $c, array $info, int $n): int
    {
        $taken = 0;
        foreach (self::stacks($c, $info) as $row) {
            if ($taken >= $n) {
                break;
            }
            $use = min($row->quantity, $n - $taken);
            $taken += $use;
            $row->quantity > $use ? $row->decrement('quantity', $use) : $row->delete();
        }

        return $taken;
    }

    /** Spend rounds on an attack. Returns false if there weren't enough. */
    public static function spend(Character $c, CharacterItem $w, array $info, int $n): bool
    {
        if ($info['fed']) {
            return self::take($c, $info, $n) === $n || $n === 0;
        }
        $loaded = $w->loaded ?? $info['capacity'];
        if ($loaded < $n) {
            return false;
        }
        $w->update(['loaded' => $loaded - $n]);

        return true;
    }

    /** For the page: "5/8 .38 · 24 spare". */
    public static function present(Character $c, CharacterItem $w): ?array
    {
        $info = self::info($w);
        if (! $info) {
            return null;
        }

        return [...$info, 'loaded' => self::loaded($c, $w, $info), 'spare' => self::spare($c, $info)];
    }

    // ------------------------------------------------------------------ matching ammo names

    /** Ammo words that aren't in the catalogue but are still ammo (so stat block text like "(Sweep/3)" isn't). */
    private static function known(string $type): bool
    {
        $type = trim($type);
        if (preg_match('/^(\.?\d|mfc|sec|ec|ecp|gr|rs|bolts?|arrows?|darts?|flamer|f\.\s*fuel|harpoons?|nails?|bbs|missiles?|mortars?|mini nuke|railway)/i', $type)) {
            return ! preg_match('/^\d+\s*"/', $type);
        }

        return false;
    }

    /**
     * How well an ammo type matches an item name: null = not at all, 0 = exactly, higher = looser (extra
     * words in the name).
     */
    public static function score(string $type, string $name): ?int
    {
        $t = strtolower(trim(rtrim($type, '*')));
        $n = strtolower(trim($name));
        if ($t === '' || $n === '') {
            return null;
        }
        if ($t === $n) {
            return 0;
        }
        // "Microfusion Cell (MFC)": the bracketed short form
        if (preg_match('/\(([a-z]+)\)/', $n, $m) && preg_replace('/[^a-z]/', '', $t) === $m[1]) {
            return 0;
        }
        [$tc, $tRest] = self::caliber($t);
        [$nc, $nRest] = self::caliber($n);
        if ($tc !== null || $nc !== null) {
            if ($tc !== $nc) {
                return null;
            }

            return $tRest === '' ? count(self::words($nRest)) : self::wordsMatch($tRest, $nRest);
        }

        // "Bolts" matches "Bolts" and "Bolts, Explosive", not "Rebar Bolts"
        [$main, $variant] = array_pad(explode(',', $n, 2), 2, null);
        $score = self::wordsMatch($t, $main);

        return $score === 0 ? ($variant ? 1 : 0) : null;
    }

    /** ".38 s&w" → [".38", "s&w"], "12ga" → ["12", ""], "5.56mm nato" → ["5.56", "nato"], "2mmec" → ["2", "ec"]. */
    private static function caliber(string $s): array
    {
        if (preg_match('/^(\.?\d+(?:\.\d+)?(?:-\d+)?)\s*(?:mm|ga|gauge|guage)?\s*(.*)$/', $s, $m)) {
            return [$m[1], trim($m[2])];
        }

        return [null, $s];
    }

    /** "mortars" → "mortar"; short words ("rs", "bbs") stay as they are. */
    private static function singular(string $w): string
    {
        return strlen($w) > 3 && str_ends_with($w, 's') ? substr($w, 0, -1) : $w;
    }

    private static function words(string $s): array
    {
        return array_values(array_filter(preg_split('/[^a-z0-9&]+/', $s)));
    }

    /**
     * Every word of the type matches the name: as a prefix ("win" → "winchester", "r" → "rebar"), as
     * initials ("acp" → "automatic colt pistol", "s&w" → "smith & wesson"), ignoring plurals ("mortars"),
     * or squashed together ("dowelpin" → "dowel pins"). Returns the number of unmatched name words.
     */
    private static function wordsMatch(string $type, string $name): ?int
    {
        $tw = self::words($type);
        $nw = self::words($name);
        if (! $tw) {
            return count($nw);
        }
        $initials = implode('', array_map(fn ($w) => $w[0], array_filter($nw, fn ($w) => $w !== '&')));
        $squashed = fn ($s) => self::singular(preg_replace('/[^a-z0-9]/', '', $s));
        if (str_replace('&', '', implode('', $tw)) === $initials || (count($tw) === 1 && $squashed($type) === $squashed($name))) {
            return 0;
        }
        $used = [];
        foreach ($tw as $w) {
            $w = self::singular($w);
            $hit = null;
            foreach ($nw as $i => $x) {
                if (! isset($used[$i]) && str_starts_with(self::singular($x), $w)) {
                    $hit = $i;
                    break;
                }
            }
            if ($hit === null) {
                return null;
            }
            $used[$hit] = true;
        }

        return count($nw) - count($used);
    }
}
