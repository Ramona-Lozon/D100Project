<?php

namespace App\Services;

use App\Game\Dice;
use App\Models\Item;

/**
 * Turns an origin's "Starting Items" text into inventory rows, e.g.
 * "a Zip Gun, twenty .38 rounds, a Knife, 1d4x10 caps"
 */
class StartingItems
{
    private const NUMBERS = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6,
        'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'twelve' => 12, 'fifteen' => 15, 'twenty' => 20];

    public function __construct(private Dice $dice) {}

    /** @return array{items: array<int,array>, caps: int} */
    public function parse(?string $text): array
    {
        $items = [];
        $caps = 0;
        if (! $text) {
            return ['items' => [], 'caps' => 0];
        }
        foreach (preg_split('/,|\band\b(?=\s+an?\s)/i', $text) as $raw) {
            $part = trim($raw, " .\t\n");
            if ($part === '') {
                continue;
            }
            // caps like "2d4x10 caps" are rolled now
            if (preg_match('/^(\d+d\d+)\s*x\s*(\d+)\s*caps$/i', $part, $m)) {
                $caps += $this->dice->expression($m[1])['total'] * (int) $m[2];

                continue;
            }
            $qty = 1;
            $name = preg_replace('/^(a|an|the)\s+/i', '', $part);
            if (preg_match('/^(\d+)\s+(.+)$/', $name, $m)) {
                [$qty, $name] = [(int) $m[1], $m[2]];
            } elseif (preg_match('/^(\w+)\s+(.+)$/', $name, $m) && isset(self::NUMBERS[strtolower($m[1])])) {
                [$qty, $name] = [self::NUMBERS[strtolower($m[1])], $m[2]];
            }
            $name = trim($name);
            $choice = (bool) preg_match('/\bor\b/i', $name);
            $match = $choice ? null : $this->find($name);
            $items[] = [
                'item_id' => $match?->id,
                'name' => $match ? $match->name : ucfirst($name),
                'category' => $match?->category ?? ($choice ? 'Choose one' : 'Gear'),
                'quantity' => $qty,
                'notes' => $choice ? 'Origin choice: keep one and rename this item' : null,
            ];
        }

        return ['items' => $items, 'caps' => $caps];
    }

    private function find(string $name): ?Item
    {
        $exact = Item::whereRaw('LOWER(name) = ?', [strtolower($name)])->first();
        if ($exact) {
            return $exact;
        }
        // "Makeshift clothes" vs "Makeshift Clothes", "knife" vs "Knife", plural rounds/bolts
        $singular = preg_replace('/s$/i', '', $name);

        return Item::whereRaw('LOWER(name) = ?', [strtolower($singular)])->first();
    }
}
