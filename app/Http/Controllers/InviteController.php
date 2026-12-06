<?php

namespace App\Http\Controllers;

use App\Models\Invite;
use Illuminate\Http\Request;

/** Overseer: invite codes for new players. A code is shown once, when it's made; only its hash is kept. */
class InviteController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);
        [, $code] = Invite::generate($request->user(), $data['note'] ?? null, $data['email'] ?? null);

        return back()->with('success', 'Invite made. Copy the link now: it won\'t be shown again.')
            ->with('invite', ['code' => $code, 'link' => url('/register?code='.urlencode($code))]);
    }

    public function destroy(Invite $invite)
    {
        if ($invite->status() === 'open') {
            $invite->update(['revoked_at' => now()]);
        }

        return back()->with('success', 'Invite revoked.');
    }
}
