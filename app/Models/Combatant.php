<?php

namespace App\Models;

use App\Game\CharacterState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['encounter_id', 'character_id', 'team', 'sort', 'acted', 'bonus_actions', 'bonus_used', 'reactions', 'reactions_used', 'riding_id', 'start_state', 'planned'])]
class Combatant extends Model
{
    protected function casts(): array
    {
        return [
            'acted' => 'boolean', 'sort' => 'integer',
            'bonus_actions' => 'integer', 'bonus_used' => 'integer', 'reactions' => 'integer', 'reactions_used' => 'integer',
            'start_state' => 'array',
            'planned' => 'boolean',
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

    public function riding(): BelongsTo
    {
        return $this->belongsTo(Combatant::class, 'riding_id');
    }
}
