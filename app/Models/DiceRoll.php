<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'character_id', 'type', 'label', 'expression', 'total', 'detail', 'is_private'])]
class DiceRoll extends Model
{
    protected function casts(): array
    {
        return ['detail' => 'array', 'is_private' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    /** Rolls this user is allowed to see: all public rolls, their own private rolls, everything for GMs. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isGm()) {
            return $query;
        }

        return $query->where(fn ($q) => $q->where('is_private', false)->orWhere('user_id', $user->id));
    }
}
