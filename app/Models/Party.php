<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A game session: the Overseer, the players she invited, and everything they travel with. */
#[Fillable(['name', 'gm_id', 'notes'])]
class Party extends Model
{
    public function gm(): BelongsTo
    {
        return $this->belongsTo(User::class, 'gm_id');
    }

    /** Everyone invited, with pivot status "invited" or "joined". */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('status')->withTimestamps();
    }

    public function members(): BelongsToMany
    {
        return $this->users()->wherePivot('status', 'joined');
    }

    public function characters(): HasMany
    {
        return $this->hasMany(Character::class);
    }

    public function encounters(): HasMany
    {
        return $this->hasMany(Encounter::class);
    }

    public function isOverseer(User $user): bool
    {
        return $this->gm_id === $user->id;
    }

    public function hasMember(User $user): bool
    {
        return $this->isOverseer($user) || $this->members()->whereKey($user->id)->exists();
    }

    /** Parties a user runs or has joined. */
    public static function forUser(User $user)
    {
        return static::query()
            ->where('gm_id', $user->id)
            ->orWhereHas('members', fn ($q) => $q->whereKey($user->id));
    }
}
