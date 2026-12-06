<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Invite;
use App\Models\User;
use App\Security\BotGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AuthController extends Controller
{
    public function __construct(private BotGuard $guard) {}

    public function showLogin()
    {
        return Inertia::render('auth/Login', ['guard' => $this->guard->props()]);
    }

    public function login(Request $request)
    {
        $this->guard->check($request);
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        $key = Str::lower($credentials['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.',
            ]);
        }
        $user = User::whereRaw('lower(email) = ?', [Str::lower($credentials['email'])])->first();
        if (! $user || ! Auth::getProvider()->validateCredentials($user, $credentials)) {
            RateLimiter::hit($key, 300);
            throw ValidationException::withMessages(['email' => 'Those details don\'t match an account.']);
        }
        RateLimiter::clear($key);

        // two-factor: the password was right, but the code comes before the session is signed in
        if ($user->hasTwoFactor()) {
            $request->session()->put('login.2fa', ['id' => $user->id, 'remember' => $request->boolean('remember'), 'at' => time()]);

            return redirect()->route('two-factor.challenge');
        }
        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    public function showRegister(Request $request)
    {
        $first = User::count() === 0;

        return Inertia::render('auth/Register', [
            'firstUser' => $first,
            'setupOpen' => ! $first || filled(config('d100.setup_code')),
            'code' => (string) $request->query('code', ''),
            'guard' => $this->guard->props(),
        ]);
    }

    public function register(Request $request)
    {
        $this->guard->check($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'code' => ['required', 'string', 'max:100'],
        ], ['code.required' => 'You need an invite code from the Overseer.']);
        $data['email'] = Str::lower($data['email']);

        $user = DB::transaction(function () use ($data) {
            // the first account is the Overseer, and needs the setup code from the server's .env
            if (User::lockForUpdate()->count() === 0) {
                $setup = (string) config('d100.setup_code');
                if ($setup === '' || ! hash_equals($setup, trim($data['code']))) {
                    throw ValidationException::withMessages(['code' => $setup === ''
                        ? 'First-time setup is switched off. Set D100_SETUP_CODE in the server\'s .env (or run php artisan d100:overseer).'
                        : 'That setup code isn\'t right.']);
                }

                return User::create([...$data, 'role' => User::ROLE_GM]);
            }

            // everyone else needs an unused invite (locked so two people can't use it at once)
            $invite = Invite::where('code_hash', Invite::hash($data['code']))->lockForUpdate()->first();
            if (! $invite || $invite->status() !== 'open') {
                throw ValidationException::withMessages(['code' => 'That invite code isn\'t valid, or has been used or has expired. Ask the Overseer for a new one.']);
            }
            if ($invite->email && $invite->email !== $data['email']) {
                throw ValidationException::withMessages(['code' => 'This invite is for a different email address.']);
            }
            $user = User::create([...$data, 'role' => User::ROLE_PLAYER]);
            $invite->update(['used_by' => $user->id, 'used_at' => now()]);

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/')->with('success', $user->isGm()
            ? 'Welcome, Overseer. Next, turn on two-factor authentication to protect your account.'
            : 'Welcome to the wasteland. Build your first character!');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
