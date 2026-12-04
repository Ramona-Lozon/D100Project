<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'description', 'tag_skills', 'knowledge', 'feature', 'starting_items'])]
class Origin extends Model
{
    protected function casts(): array
    {
        return ['tag_skills' => 'array', 'knowledge' => 'array'];
    }
}
