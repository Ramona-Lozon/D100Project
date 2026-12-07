<?php

namespace App\Game;

use App\Models\Character;

/**
 * A snapshot of everything a fight changes on a character, so an encounter can be restarted:
 * HP per location, rads, fatigue, special dice, caps, inventory (quantities, equipped, armour condition)
 * and status effects.
 */
class CharacterState
{
    private const FIELDS = ['hp_current', 'rads', 'fatigue', 'special_dice', 'caps'];

    private const ITEM_FIELDS = ['id', 'item_id', 'name', 'category', 'quantity', 'equipped', 'held', 'loaded', 'condition', 'notes', 'data'];

    private const EFFECT_FIELDS = ['key', 'name', 'positive', 'die_size', 'die_value', 'ticks', 'location', 'notes', 'applied_by'];

    public static function capture(Character $character): array
    {
        return [
            'taken_at' => now()->toIso8601String(),
            ...$character->only(self::FIELDS),
            'items' => $character->items()->orderBy('id')->get()->map(fn ($i) => $i->only(self::ITEM_FIELDS))->all(),
            'effects' => $character->statusEffects()->orderBy('id')->get()->map(fn ($e) => $e->only(self::EFFECT_FIELDS))->all(),
        ];
    }

    /** Put a character back to a snapshot. Inventory rows keep their ids where they still exist. */
    public static function restore(Character $character, array $state): void
    {
        $character->forceFill(array_intersect_key($state, array_flip(self::FIELDS)))->save();

        $keep = [];
        $existing = $character->items()->get()->keyBy('id');
        foreach ($state['items'] ?? [] as $row) {
            $fields = array_diff_key($row, ['id' => true]);
            if ($item = $existing[$row['id']] ?? null) {
                $item->update($fields);
                $keep[] = $item->id;
            } else {
                $keep[] = $character->items()->create($fields)->id; // used up or handed over during the fight
            }
        }
        $character->items()->whereNotIn('id', $keep)->delete(); // picked up during the fight

        $character->statusEffects()->delete();
        foreach ($state['effects'] ?? [] as $effect) {
            $character->statusEffects()->create($effect);
        }
    }
}
