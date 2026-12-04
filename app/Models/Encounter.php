<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A turn based mode session. */
#[Fillable(['party_id', 'name', 'status', 'round', 'current_combatant_id'])]
class Encounter extends Model
{
    public const TEAMS = ['green', 'red', 'blue', 'yellow', 'purple', 'orange', 'grey'];

    protected function casts(): array
    {
        return ['round' => 'integer'];
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function combatants(): HasMany
    {
        return $this->hasMany(Combatant::class)->orderBy('sort')->orderBy('id');
    }

    public function current(): BelongsTo
    {
        return $this->belongsTo(Combatant::class, 'current_combatant_id');
    }

    public function actions(): HasMany
    {
        return $this->hasMany(EncounterAction::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
