<?php

namespace App\Http\Controllers;

use App\Game\CharacterSheet;
use App\Models\Invite;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** GM only: see every account and promote/demote game masters. */
class PlayerController extends Controller
{
    public function index()
    {
        return Inertia::render('gm/Players', [
            'users' => User::with(['characters' => fn ($q) => $q->playerCharacters()->with('origin')->orderBy('name')])->orderBy('name')->get()->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role,
                'characters' => $u->characters->map(fn ($c) => CharacterSheet::summary($c)),
                'two_factor' => $u->hasTwoFactor(),
            ]),
            'invites' => Invite::with('user:id,name', 'creator:id,name')->latest()->limit(50)->get()->map(fn (Invite $i) => [
                'id' => $i->id,
                'note' => $i->note,
                'email' => $i->email,
                'status' => $i->status(),
                'created' => $i->created_at->toDateString(),
                'expires' => $i->expires_at->toDateString(),
                'used_by' => $i->user?->name,
                'by' => $i->creator?->name,
            ]),
        ]);
    }

    public function update(Request $request, User $user)
    {
        $data = $request->validate(['role' => ['required', 'in:gm,player']]);
        if ($data['role'] === User::ROLE_PLAYER && $user->isGm() && User::where('role', User::ROLE_GM)->count() === 1) {
            return back()->with('error', 'There has to be at least one game master.');
        }
        $user->update($data);

        return back()->with('success', "{$user->name} is now ".($user->isGm() ? 'a game master' : 'a player').'.');
    }
}
