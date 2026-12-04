<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['from_character_id', 'to_character_id', 'sent_by_user_id', 'item_id', 'name', 'category', 'notes', 'quantity', 'message', 'status', 'resolved_at'])]
class ItemTransfer extends Model
{
    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime', 'quantity' => 'integer'];
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'from_character_id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'to_character_id');
    }
}
