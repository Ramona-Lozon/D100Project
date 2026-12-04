<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['character_id', 'key', 'name', 'positive', 'die_size', 'die_value', 'ticks', 'location', 'notes', 'applied_by'])]
class StatusEffect extends Model
{
    protected function casts(): array
    {
        return ['positive' => 'boolean', 'die_size' => 'integer', 'die_value' => 'integer'];
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }
}
