<?php

namespace App\Http\Controllers;

use App\Game\CharacterSheet;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** GM only: see every account and promote/demote game masters. */
class PlayerController extends Controller
{
    public function index()
    {
        return Inertia::render('gm/Players', [
            'users' => User::with('characters.origin')->orderBy('name')->get()->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role,
                'characters' => $u->characters->map(fn ($c) => CharacterSheet::summary($c)),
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
