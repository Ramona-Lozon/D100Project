<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['character_id', 'item_id', 'name', 'category', 'quantity', 'equipped', 'held', 'loaded', 'condition', 'notes', 'data'])]
class CharacterItem extends Model
{
    protected function casts(): array
    {
        return ['equipped' => 'boolean', 'quantity' => 'integer', 'loaded' => 'integer', 'condition' => 'array', 'data' => 'array'];
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** The catalogue item's stats, with this row's own stats (a stat block attack's damage, AP…) on top. */
    public function stats(): array
    {
        return [...($this->item?->data ?? []), ...($this->data ?? [])];
    }

    /** A claw, bite or built-in weapon: always equipped, takes no weapon slot, can't be sent or looted. */
    public function isNatural(): bool
    {
        return (bool) ($this->data['natural'] ?? false);
    }
}
