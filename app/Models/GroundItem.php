<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something dropped during an encounter, lying there until someone picks it up. */
#[Fillable(['encounter_id', 'item_id', 'name', 'category', 'quantity', 'condition', 'notes', 'data', 'dropped_by'])]
class GroundItem extends Model
{
    protected function casts(): array
    {
        return ['quantity' => 'integer', 'condition' => 'array', 'data' => 'array'];
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
