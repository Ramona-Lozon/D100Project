<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['character_id', 'item_id', 'name', 'category', 'quantity', 'equipped', 'condition', 'notes'])]
class CharacterItem extends Model
{
    protected function casts(): array
    {
        return ['equipped' => 'boolean', 'quantity' => 'integer', 'condition' => 'array'];
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
