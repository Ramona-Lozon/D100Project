<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\BotGuard;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Forgotten password: an emailed link (valid 60 minutes) to set a new one. */
class PasswordResetController extends Controller
{
    public function __construct(private BotGuard $guard) {}

    public function request()
    {
        return Inertia::render('auth/ForgotPassword', ['guard' => $this->guard->props()]);
    }

    public function email(Request $request)
    {
        $this->guard->check($request);
        $email = Str::lower($request->validate(['email' => ['required', 'email']])['email']);
        Password::sendResetLink(['email' => $email]);

        // the same answer whether or not the account exists, so the form can't be used to find accounts
        return back()->with('success', 'If that email has an account, a reset link is on its way. It works for 60 minutes.');
    }

    public function edit(Request $request, string $token)
    {
        return Inertia::render('auth/ResetPassword', ['token' => $token, 'email' => (string) $request->query('email', '')]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);
        $status = Password::reset([...$data, 'email' => Str::lower($data['email'])], function (User $user, string $password) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            event(new PasswordReset($user));
        });
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'That reset link is invalid or has expired. Ask for a new one.']);
        }

        return redirect('/login')->with('success', 'Password changed. Log in with your new password.');
    }
}
