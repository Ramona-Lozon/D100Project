<?php

namespace App\Http\Middleware;

use App\Models\Attack;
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
                    'two_factor' => $user->hasTwoFactor(),
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'roll' => fn () => $request->session()->get('roll'),
                'invite' => fn () => $request->session()->get('invite'), // a new invite link, shown once
            ],
            // party invites waiting + hits on this user's characters waiting for them to confirm (nav badge)
            'partyAlerts' => fn () => $user ? DB::table('party_user')->where('user_id', $user->id)->where('status', 'invited')->count()
                + Attack::where('status', Attack::CONFIRM)
                    ->whereHas('target.character', fn ($q) => $q->where('user_id', $user->id))->count() : 0,
            'incomingCount' => fn () => $user ? ItemTransfer::where('status', ItemTransfer::PENDING)
                ->whereHas('to', fn ($q) => $q->where('user_id', $user->id))->count() : 0,
        ];
    }
}
