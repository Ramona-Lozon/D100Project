<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['roll', 'name', 'effects', 'description', 'modifiers'])]
class Mutation extends Model
{
    protected function casts(): array
    {
        return ['modifiers' => 'array'];
    }
}
