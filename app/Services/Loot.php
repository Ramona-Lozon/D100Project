<?php

namespace App\Services;

use App\Game\Dice;
use App\Models\Character;
use App\Models\Item;

/**
 * Turns a stat block's "Loot" text into inventory, rolling any dice:
 *   "Caps (3d6)"            → caps on the sheet
 *   "Boiled Water (1d6)"    → rolled quantity
 *   "Nuts & Bolts x4"       → 4
 *   "1d4 Nuclear Material"  → rolled quantity
 *   "Plasma Cartridge (2d6)", "Queen's Shell (crafting, very valuable)" → notes keep the extra text
 * Names are matched to the item catalogue, allowing for small typos ("Srap Armour", "Stimpack").
 * Worn gear (Apparel) is equipped.
 */
class Loot
{
    /** @var array<string, Item>|null lower-case name => item */
    private ?array $catalogue = null;

    public function __construct(private Dice $dice) {}

    /** @return array{items: array<int, array>, caps: int} */
    public function parse(?string $text): array
    {
        $items = [];
        $caps = 0;
        foreach ($this->entries((string) $text) as $entry) {
            [$name, $qty, $note] = $this->quantity($entry);
            if ($name === '' || $name === '-') {
                continue;
            }
            if (preg_match('/^caps?$/i', $name)) {
                $caps += $qty;

                continue;
            }
            $match = $this->find($name);
            $items[] = [
                'item_id' => $match?->id,
                'name' => $match?->name ?? ucfirst($name),
                'category' => $match?->category ?? 'Loot',
                'quantity' => max(1, $qty),
                'equipped' => $match?->category === 'Apparel',
                'notes' => $note,
            ];
        }

        return ['items' => $items, 'caps' => $caps];
    }

    /** Roll the loot and put it on the character. Returns a short summary. */
    public function give(Character $character, ?string $text): string
    {
        $loot = $this->parse($text);
        foreach ($loot['items'] as $row) {
            // stack onto what's in the backpack, never onto an equipped weapon or armour
            $existing = $row['item_id'] ? $character->items()->where('item_id', $row['item_id'])->where('equipped', false)->first() : null;
            $existing ? $existing->increment('quantity', $row['quantity']) : $character->items()->create($row);
        }
        if ($loot['caps']) {
            $character->increment('caps', $loot['caps']);
        }

        return count($loot['items']).' items'.($loot['caps'] ? " and {$loot['caps']} caps" : '');
    }

    /** Split on commas and new lines, and where an entry carries on after its brackets: "(3d6) .38 bandolier". */
    private function entries(string $text): array
    {
        $out = [];
        // commas inside brackets belong to the entry: "Queen's Shell (crafting, very valuable)"
        foreach (preg_split('/(?:,(?![^()]*\))|\n)+/', $text) as $part) {
            // keep a leading "." (".308 Rounds"), drop trailing ones
            $part = rtrim(trim($part), " .\t\r");
            if (preg_match('/^(.+?\))\s+([^()]+)$/', $part, $m)) {
                $out[] = trim($m[1]);
                $out[] = rtrim(trim($m[2]), ' .');
            } elseif ($part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }

    /** @return array{0:string, 1:int, 2:?string} name, rolled quantity, note */
    private function quantity(string $entry): array
    {
        $note = null;
        $qty = 1;
        $fromBrackets = false;
        // "Name (…)": dice or a number at the start of the brackets is the quantity, anything else is a note
        if (preg_match('/^(.*?)\s*\((.+)\)$/', $entry, $m)) {
            $entry = trim($m[1]);
            $inner = trim($m[2]);
            if (preg_match('/^(\d*d\d+(?:\s*[+-]\s*\d+)?|\d+)\s*x?\s*(.*)$/i', $inner, $q)) {
                $qty = $this->roll($q[1]);
                $fromBrackets = true;
                $note = trim($q[2]) !== '' ? "{$inner} (rolled {$qty})" : null;
                // magazines: "1d4 8 round magazines", "1d6x 20-Round 5.56 Magazines" → count the rounds
                if (preg_match('/(\d+)\s*-?\s*rounds?\b/i', $q[2], $r)) {
                    $note = "{$qty} magazines of {$r[1]} ({$inner})";
                    $qty *= (int) $r[1];
                }
            } else {
                $note = $inner;
            }
        }
        // "Name x4"
        if (preg_match('/^(.*?)\s*[x×]\s*(\d+)$/i', $entry, $m)) {
            [$entry, $qty] = [trim($m[1]), $qty * (int) $m[2]];
        }
        // "1d4 Nuclear Material", "2 Stimpaks" (but not calibres: "12 guage shells", "10mm rounds")
        if (! $fromBrackets && preg_match('/^(\d*d\d+|\d+)\s+(.+)$/i', $entry, $m) && ! preg_match('/^(ga|gauge|guage|mm|cal)/i', $m[2])) {
            [$qty, $entry] = [$this->roll($m[1]), trim($m[2])];
        }

        return [trim($entry), $qty, $note];
    }

    private function roll(string $dice): int
    {
        $dice = preg_replace('/\s+/', '', $dice);

        return ctype_digit($dice) ? (int) $dice : max(0, $this->dice->expression($dice)['total']);
    }

    /** Exact name, singular/plural, then the closest catalogue name within a couple of typos. */
    private function find(string $name): ?Item
    {
        if ($this->catalogue === null) {
            $this->catalogue = [];
            $items = Item::orderBy('id')->get();
            foreach ($items as $item) {
                $this->catalogue[strtolower($item->name)] ??= $item;
            }
            // then "Microfusion Cell (MFC)" can also be found as "Microfusion Cell" (exact names win)
            foreach ($items as $item) {
                $this->catalogue[strtolower(trim(preg_replace('/\s*\(.*\)$/', '', $item->name)))] ??= $item;
            }
        }
        $key = strtolower(trim($name));
        foreach ([$key, preg_replace('/s$/', '', $key), $key.'s'] as $try) {
            if (isset($this->catalogue[$try])) {
                return $this->catalogue[$try];
            }
        }
        // ammunition by calibre: ".308 Rounds" → .308 Winchester, "12ga Shells" → 12 Guage Shotshell
        if (preg_match('/^(\.?\d+(?:\.\d+)?)\s*(?:mm|ga|gauge|guage)?\s*(rounds?|shells?|ammo)$/i', $key, $m)) {
            $ammo = Item::where('category', 'Ammunition')->get()->first(fn ($i) => preg_match('/^'.preg_quote($m[1], '/').'(?![\d.])/i', $i->name));
            if ($ammo) {
                return $ammo;
            }
        }
        $best = null;
        $bestDistance = PHP_INT_MAX;
        $allowed = max(1, intdiv(strlen($key), 7));
        foreach ($this->catalogue as $candidate => $item) {
            if (abs(strlen($candidate) - strlen($key)) > $allowed) {
                continue;
            }
            $d = levenshtein($key, $candidate);
            if ($d < $bestDistance) {
                [$best, $bestDistance] = [$item, $d];
            }
        }

        return $bestDistance <= $allowed ? $best : null;
    }
}
