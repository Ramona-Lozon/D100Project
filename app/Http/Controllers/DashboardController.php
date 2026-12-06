<?php

namespace App\Http\Controllers;

use App\Game\CharacterSheet;
use App\Models\Character;
use App\Models\ItemTransfer;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        $mine = Character::with('user', 'origin')->playerCharacters()->where('user_id', $user->id)->orderBy('name')->get();
        $party = $user->isGm()
            ? Character::with('user', 'origin')->playerCharacters()->orderBy('name')->get()
            : collect();

        return Inertia::render('Dashboard', [
            'myCharacters' => $mine->map(fn ($c) => CharacterSheet::summary($c)),
            'party' => $party->map(fn ($c) => CharacterSheet::summary($c)),
            'incoming' => ItemTransfer::with('from', 'to')->where('status', ItemTransfer::PENDING)
                ->whereIn('to_character_id', $mine->pluck('id'))->latest()->get(),
            'rolls' => fn () => DiceController::feed($user, 10),
        ]);
    }
}
