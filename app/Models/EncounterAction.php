<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One entry in a turn based mode log. Attacks wait as "pending" until the target reacts. */
#[Fillable(['encounter_id', 'user_id', 'actor_id', 'target_id', 'type', 'status', 'summary', 'data'])]
class EncounterAction extends Model
{
    public const PENDING = 'pending';

    public const DONE = 'done';

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(Combatant::class, 'actor_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(Combatant::class, 'target_id');
    }
}
