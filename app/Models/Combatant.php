<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['encounter_id', 'character_id', 'team', 'sort', 'acted', 'riding_id'])]
class Combatant extends Model
{
    protected function casts(): array
    {
        return ['acted' => 'boolean', 'sort' => 'integer'];
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    public function riding(): BelongsTo
    {
        return $this->belongsTo(Combatant::class, 'riding_id');
    }
}
