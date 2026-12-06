<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Two-factor authentication with an authenticator app (6-digit codes), plus 8 single-use recovery codes.
 * Required for the Overseer (config d100.require_overseer_2fa), optional for players.
 */
class TwoFactorController extends Controller
{
    // ---------------------------------------------------------------- logging in

    public function challenge(Request $request)
    {
        if (! $this->pendingUser($request)) {
            return redirect('/login');
        }

        return Inertia::render('auth/TwoFactorChallenge');
    }

    public function verify(Request $request)
    {
        $user = $this->pendingUser($request) ?? throw ValidationException::withMessages(['code' => 'Log in again.']);
        $data = $request->validate(['code' => ['nullable', 'string', 'max:20'], 'recovery_code' => ['nullable', 'string', 'max:30']]);
        if (! $this->passes($user, $data['code'] ?? null, $data['recovery_code'] ?? null)) {
            throw ValidationException::withMessages([filled($data['recovery_code'] ?? null) ? 'recovery_code' : 'code' => 'That code isn\'t right.']);
        }
        $remember = $request->session()->pull('login.2fa')['remember'] ?? false;
        Auth::login($user, $remember);
        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    // ---------------------------------------------------------------- account page

    public function show(Request $request)
    {
        $user = $request->user();
        $pending = $request->session()->get('2fa.setup');

        return Inertia::render('account/Security', [
            'enabled' => $user->hasTwoFactor(),
            'required' => $user->isGm() && config('d100.require_overseer_2fa'),
            'recoveryLeft' => $user->hasTwoFactor() ? count($user->two_factor_recovery_codes ?? []) : 0,
            // while setting up: the secret to scan (only kept in the session until it's confirmed)
            'setup' => $pending ? ['secret' => $pending, 'uri' => Totp::uri($pending, $user->email, config('app.name').' D100')] : null,
            'recoveryCodes' => $request->session()->get('2fa.recovery'), // shown once, right after they're made
        ]);
    }

    public function start(Request $request)
    {
        abort_if($request->user()->hasTwoFactor(), 422, 'Two-factor is already on.');
        $request->session()->put('2fa.setup', Totp::secret());

        return back();
    }

    public function confirm(Request $request)
    {
        $user = $request->user();
        $secret = $request->session()->get('2fa.setup') ?? throw ValidationException::withMessages(['code' => 'Start the setup again.']);
        $code = $request->validate(['code' => ['required', 'string', 'max:20']])['code'];
        if (Totp::verify($secret, $code) === null) {
            throw ValidationException::withMessages(['code' => 'That code isn\'t right. Check the time on your phone is set automatically, and try the newest code.']);
        }
        [$plain, $hashed] = $this->recoveryCodes();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_recovery_codes' => $hashed, 'two_factor_confirmed_at' => now()])->save();
        $request->session()->forget('2fa.setup');

        return back()->with('success', 'Two-factor authentication is on.')->with('2fa.recovery', $plain);
    }

    public function regenerate(Request $request)
    {
        $user = $request->user();
        $this->confirmPassword($request, $user);
        abort_unless($user->hasTwoFactor(), 422);
        [$plain, $hashed] = $this->recoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $hashed])->save();

        return back()->with('success', 'New recovery codes made; the old ones no longer work.')->with('2fa.recovery', $plain);
    }

    public function disable(Request $request)
    {
        $user = $request->user();
        if ($user->isGm() && config('d100.require_overseer_2fa')) {
            throw ValidationException::withMessages(['password' => 'Overseer accounts have to keep two-factor on.']);
        }
        $this->confirmPassword($request, $user);
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();

        return back()->with('success', 'Two-factor authentication is off.');
    }

    // ---------------------------------------------------------------- helpers

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get('login.2fa');
        if (! $pending || time() - $pending['at'] > 600) { // 10 minutes to enter the code
            $request->session()->forget('login.2fa');

            return null;
        }

        return User::find($pending['id']);
    }

    /** A current code (not one already used), or an unused recovery code (which is then used up). */
    private function passes(User $user, ?string $code, ?string $recovery): bool
    {
        if (filled($code)) {
            $step = Totp::verify($user->two_factor_secret, $code);

            // each code works once: someone watching over a shoulder can't reuse it
            return $step !== null && Cache::add("2fa-used:{$user->id}:{$step}", true, 120);
        }
        if (filled($recovery)) {
            $hash = hash('sha256', strtolower(preg_replace('/\s/', '', $recovery)));
            $codes = $user->two_factor_recovery_codes ?? [];
            if (in_array($hash, $codes, true)) {
                $user->forceFill(['two_factor_recovery_codes' => array_values(array_diff($codes, [$hash]))])->save();

                return true;
            }
        }

        return false;
    }

    /** @return array{0: string[], 1: string[]} the codes to show once, and their hashes to store */
    private function recoveryCodes(): array
    {
        $plain = array_map(fn () => strtolower(Str::random(5).'-'.Str::random(5)), range(1, 8));

        return [$plain, array_map(fn ($c) => hash('sha256', $c), $plain)];
    }

    private function confirmPassword(Request $request, User $user): void
    {
        $password = $request->validate(['password' => ['required', 'string']])['password'];
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => 'That password isn\'t right.']);
        }
    }
}
