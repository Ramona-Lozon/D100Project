<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'tree', 'level', 'ability_requirement', 'skill_requirement', 'misc_requirement', 'description'])]
class Perk extends Model {}
