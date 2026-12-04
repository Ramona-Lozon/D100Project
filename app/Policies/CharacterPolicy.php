<?php

namespace App\Policies;

use App\Models\Character;
use App\Models\Party;
use App\Models\User;

/**
 * Players manage their own characters; the GM can manage everyone's.
 * Party members can look at each other's sheets, and anyone in a party can load and unload
 * the party's vehicles.
 */
class CharacterPolicy
{
    public function view(User $user, Character $character): bool
    {
        return $this->update($user, $character) || $this->inSameParty($user, $character);
    }

    public function update(User $user, Character $character): bool
    {
        if ($user->isGm() || $character->user_id === $user->id) {
            return true;
        }

        return $character->isVehicle() && $this->inSameParty($user, $character);
    }

    public function delete(User $user, Character $character): bool
    {
        return $user->isGm() || $character->user_id === $user->id;
    }

    private function inSameParty(User $user, Character $character): bool
    {
        $party = $character->party_id ? Party::find($character->party_id) : null;

        return $party !== null && $party->hasMember($user);
    }
}
