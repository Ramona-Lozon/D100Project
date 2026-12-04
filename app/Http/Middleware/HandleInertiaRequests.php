<?php

namespace App\Http\Middleware;

use App\Models\EncounterAction;
use App\Models\ItemTransfer;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /** Data every page gets: the signed-in user, flash messages and the incoming-items count for the nav badge. */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'is_gm' => $user->isGm(),
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'roll' => fn () => $request->session()->get('roll'),
            ],
            // party invites waiting + attacks waiting for this user's reaction (nav badge)
            'partyAlerts' => fn () => $user ? DB::table('party_user')->where('user_id', $user->id)->where('status', 'invited')->count()
                + EncounterAction::where('status', EncounterAction::PENDING)
                    ->whereHas('target.character', fn ($q) => $q->where('user_id', $user->id))->count() : 0,
            'incomingCount' => fn () => $user ? ItemTransfer::where('status', ItemTransfer::PENDING)
                ->whereHas('to', fn ($q) => $q->where('user_id', $user->id))->count() : 0,
        ];
    }
}
