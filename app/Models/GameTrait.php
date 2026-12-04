<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A character trait from the Traits tab ("Trait" is a reserved word in PHP). */
#[Fillable(['name', 'requirements', 'description', 'modifiers'])]
class GameTrait extends Model
{
    protected $table = 'traits';

    protected function casts(): array
    {
        return ['modifiers' => 'array'];
    }
}
