<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A grapple or push: started by the attacker, answered by the target's side, then rolled. */
#[Fillable(['encounter_id', 'kind', 'attacker_id', 'target_id', 'user_id', 'status', 'ap', 'result'])]
class Contest extends Model
{
    public const WAITING = 'waiting';

    public const RESOLVED = 'resolved';

    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return ['ap' => 'integer', 'result' => 'array'];
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function attacker(): BelongsTo
    {
        return $this->belongsTo(Combatant::class, 'attacker_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(Combatant::class, 'target_id');
    }
}
