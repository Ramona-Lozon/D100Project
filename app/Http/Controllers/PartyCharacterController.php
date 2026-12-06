<?php

namespace App\Http\Controllers;

use App\Models\Character;
use App\Models\Party;
use App\Services\QuickEntity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Putting characters into a party, and making quick NPCs, mounts, pets, beasts of burden and vehicles. */
class PartyCharacterController extends Controller
{
    public function attach(Request $request, Party $party)
    {
        abort_unless($party->hasMember($request->user()), 403);
        $character = Character::findOrFail($request->validate(['character_id' => ['required', 'integer']])['character_id']);
        Gate::authorize('update', $character);
        $character->update(['party_id' => $party->id, 'active' => true]);

        return back()->with('success', "{$character->name} joined {$party->name}.");
    }

    public function detach(Request $request, Party $party, Character $character)
    {
        abort_unless($character->party_id === $party->id, 404);
        abort_unless($party->isOverseer($request->user()) || $character->user_id === $request->user()->id, 403);
        $character->update(['party_id' => null]);

        return back()->with('success', "{$character->name} left the party.");
    }

    /**
     * Quick entities. Locations can be typed as "Body:40, Engine:20" for vehicles and odd anatomies;
     * leave them blank for the standard six hit locations at the given HP each.
     */
    public function store(Request $request, Party $party)
    {
        $user = $request->user();
        abort_unless($party->hasMember($user), 403);
        $overseer = $party->isOverseer($user);
        $data = $request->validate([
            ...QuickEntity::rules($overseer ? ['npc', 'mount', 'pet', 'beast', 'vehicle'] : ['mount', 'pet', 'beast', 'vehicle']),
            'owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
        ]);
        // the Overseer can make a mount or pet for a player in the party
        $ownerId = $overseer && ! empty($data['owner_id']) && $party->users()->whereKey($data['owner_id'])->exists() ? $data['owner_id'] : $user->id;
        $character = QuickEntity::make($data, $ownerId, $party->id);

        return back()->with('success', "{$character->name} added to the party.");
    }
}
