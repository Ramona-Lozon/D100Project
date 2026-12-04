<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'category', 'section', 'value', 'space', 'data'])]
class Item extends Model
{
    protected function casts(): array
    {
        return ['data' => 'array', 'value' => 'float', 'space' => 'float'];
    }
}
