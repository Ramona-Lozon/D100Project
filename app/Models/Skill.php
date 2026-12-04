<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'category', 'abilities'])]
class Skill extends Model
{
    protected function casts(): array
    {
        return ['abilities' => 'array'];
    }
}
