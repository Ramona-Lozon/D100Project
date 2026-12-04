<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** An NPC or creature stat block from the Overseer's Handbook. Only the Overseer can see these. */
#[Fillable(['name', 'category', 'type', 'cr', 'data'])]
class StatBlock extends Model
{
    public const CATEGORIES = ['Named NPC', 'Humanoid', 'Creature'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
