<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['key', 'name', 'description', 'size', 'hp_multiplier', 'speed', 'unarmed', 'modifiers', 'features', 'subtypes'])]
class Phenotype extends Model
{
    protected function casts(): array
    {
        return ['modifiers' => 'array', 'features' => 'array', 'subtypes' => 'array'];
    }

    public function subtype(?string $key): ?array
    {
        return collect($this->subtypes ?? [])->firstWhere('key', $key);
    }
}
