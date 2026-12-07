<?php

namespace App\Models;

use App\Game\CharacterState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['encounter_id', 'character_id', 'team', 'sort', 'acted', 'bonus_actions', 'bonus_used', 'reactions', 'reactions_used', 'riding_id', 'start_state', 'planned',
    'ap_spent', 'ap_adjust', 'move_walk', 'move_run', 'move_shared', 'held_ap', 'held_request', 'prep'])]
class Combatant extends Model
{
    protected function casts(): array
    {
        return [
            'acted' => 'boolean', 'sort' => 'integer',
            'bonus_actions' => 'integer', 'bonus_used' => 'integer', 'reactions' => 'integer', 'reactions_used' => 'integer',
            'start_state' => 'array',
            'planned' => 'boolean',
            'ap_spent' => 'integer', 'ap_adjust' => 'integer',
            'move_walk' => 'integer', 'move_run' => 'integer', 'move_shared' => 'integer',
            'held_ap' => 'integer', 'held_request' => 'boolean',
            'prep' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // joining a fight that's already running: remember how they were, for a restart
        static::created(function (Combatant $combatant) {
            // joined a running fight: remember how they were, and leave them out of a reset
            if ($combatant->encounter && ! $combatant->encounter->isDraft()) {
                $combatant->update(['planned' => false]);
                $combatant->snapshot();
            }
        });
    }

    /** Remember the character's HP, gear and effects as they are now (see CharacterState). */
    public function snapshot(): void
    {
        $this->update(['start_state' => CharacterState::capture($this->character)]);
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    /**
     * Which side picks this combatant in alternating initiative: characters the Overseer controls
     * (NPCs, her creatures) are hers, everyone else's are the players'.
     */
    public function side(): string
    {
        return $this->character->user_id === $this->encounter->gm_id ? 'overseer' : 'players';
    }

    public function hasReaction(): bool
    {
        return $this->reactions_used < $this->reactions;
    }

    /** Action Points this turn: their maximum, plus or minus what the Overseer gave or took. */
    public function apMax(): int
    {
        return max(0, (int) $this->character->ap_max + $this->ap_adjust);
    }

    public function apLeft(): int
    {
        return max(0, $this->apMax() - $this->ap_spent);
    }

    /** AP spent on movement this turn that a charge, run & gun or reload can still reuse. */
    public function sharedMovement(bool $running = false): int
    {
        return max(0, $this->move_walk + ($running ? $this->move_run : 0) - $this->move_shared);
    }

    public function isHolding(): bool
    {
        return $this->held_ap !== null;
    }

    public function riding(): BelongsTo
    {
        return $this->belongsTo(Combatant::class, 'riding_id');
    }
}
