<?php

namespace App\Http\Controllers;

use App\Models\Character;
use App\Models\Perk;
use App\Services\Levelling;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Perks on a character sheet, one at a time: add (a perk point for player characters), remove (refunds
 * a perk taken while levelling) and favourite (any perk, available or not).
 */
class CharacterPerkController extends Controller
{
    public function store(Request $request, Character $character, Levelling $levelling)
    {
        Gate::authorize('update', $character);
        $perk = Perk::findOrFail($request->validate(['perk_id' => ['required', 'integer']])['perk_id']);
        $perks = [...($character->perks ?? []), $perk->id];
        $levelling->levels($character) ? $levelling->setPerks($character, $perks) : $character->perks = array_values(array_unique($perks));
        $character->save();

        return back()->with('success', "{$character->name} took {$perk->name}.");
    }

    public function destroy(Character $character, Perk $perk, Levelling $levelling)
    {
        Gate::authorize('update', $character);
        $perks = array_values(array_diff($character->perks ?? [], [$perk->id]));
        $levelling->levels($character) ? $levelling->setPerks($character, $perks) : $character->perks = $perks;
        $character->save();

        return back();
    }

    public function favourite(Character $character, Perk $perk)
    {
        Gate::authorize('update', $character);
        $favourites = $character->favourite_perks ?? [];
        $character->favourite_perks = in_array($perk->id, $favourites, true)
            ? array_values(array_diff($favourites, [$perk->id]))
            : [...$favourites, $perk->id];
        $character->save();

        return back();
    }
}
