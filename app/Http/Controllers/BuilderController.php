<?php

namespace App\Http\Controllers;

use App\Game\Dice;
use App\Models\Mutation;

class BuilderController extends Controller
{
    /** Roll a d100 on the mutations table (used by the Mildly Mutated and Mutant subtypes). */
    public function randomMutation(Dice $dice)
    {
        $roll = $dice->die(100);
        $match = Mutation::all()->first(function ($m) use ($roll) {
            if (! preg_match('/(\d+)\D+(\d+)/', (string) $m->roll, $r)) {
                return false;
            }

            return $roll >= (int) $r[1] && $roll <= (int) $r[2];
        });

        return response()->json(['roll' => $roll, 'mutation' => $match]);
    }
}
