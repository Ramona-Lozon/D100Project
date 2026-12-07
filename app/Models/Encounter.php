<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A turn based mode session. Encounters made in the encounter builder start as drafts (no party yet);
 * starting one picks the party and switches it to active.
 */
#[Fillable(['gm_id', 'party_id', 'name', 'notes', 'status', 'initiative', 'next_side', 'round', 'current_combatant_id', 'surprise_team', 'interrupted_id', 'xp_awarded'])]
class Encounter extends Model
{
    public const TEAMS = ['green', 'red', 'blue', 'yellow', 'purple', 'orange', 'grey'];

    public const DRAFT = 'draft';

    /** Initiative: the Overseer hands out turns, or players and the Overseer alternate picking who acts. */
    public const INITIATIVE = ['overseer', 'alternating'];

    protected function casts(): array
    {
        return ['round' => 'integer', 'xp_awarded' => 'array'];
    }

    public function gm(): BelongsTo
    {
        return $this->belongsTo(User::class, 'gm_id');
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

    public function attacks(): HasMany
    {
        return $this->hasMany(Attack::class);
    }

    public function actions(): HasMany
    {
        return $this->hasMany(EncounterAction::class);
    }

    public function contests(): HasMany
    {
        return $this->hasMany(Contest::class);
    }

    public function groundItems(): HasMany
    {
        return $this->hasMany(GroundItem::class)->orderBy('name');
    }

    /** Round 0 is the surprise round: only the surprise team acts. */
    public function inSurpriseRound(): bool
    {
        return $this->surprise_team !== null && $this->round === 0;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function isOverseer(User $user): bool
    {
        return $this->gm_id === $user->id || ($this->party && $this->party->isOverseer($user));
    }
}
