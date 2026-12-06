<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An attack on the attack screen (see App\Services\AttackService). */
#[Fillable(['encounter_id', 'attacker_id', 'target_id', 'user_id', 'status', 'setup', 'tags', 'version', 'attacker_ready', 'overseer_ready', 'overseer_only', 'result'])]
class Attack extends Model
{
    public const SETUP = 'setup';

    public const CONFIRM = 'confirm';     // hit: waiting for the defender to confirm the damage

    public const DISPUTED = 'disputed';   // the defender denied it: the Overseer decides

    public const APPLIED = 'applied';

    public const MISSED = 'missed';

    public const CANCELLED = 'cancelled';

    public const OPEN = [self::SETUP, self::CONFIRM, self::DISPUTED];

    protected function casts(): array
    {
        return [
            'setup' => 'array', 'tags' => 'array', 'result' => 'array', 'version' => 'integer',
            'attacker_ready' => 'boolean', 'overseer_ready' => 'boolean', 'overseer_only' => 'boolean',
        ];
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
