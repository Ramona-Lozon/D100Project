<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleGameActions;
use App\Models\User;
use App\Security\Totp;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

class SecurityTest extends GameTestCase
{
    public function test_totp_matches_the_rfc_6238_test_vectors(): void
    {
        $key = '12345678901234567890';
        foreach ([59 => '94287082', 1111111109 => '07081804', 1234567890 => '89005924', 2000000000 => '69279037'] as $time => $code) {
            $this->assertSame($code, Totp::hotp($key, intdiv($time, 30), 8));
        }
        $secret = Totp::secret();
        $this->assertSame(32, strlen($secret));
        $this->assertNotNull(Totp::verify($secret, Totp::code($secret, 1000), 1000));
        $this->assertNotNull(Totp::verify($secret, Totp::code($secret, 970), 1000));  // one step of clock drift
        $this->assertNull(Totp::verify($secret, Totp::code($secret, 900), 1000));     // too old
        $this->assertStringStartsWith('otpauth://totp/', Totp::uri($secret, 'gm@example.com', 'D100'));
    }

    public function test_the_honeypot_and_time_trap_stop_bots(): void
    {
        config(['d100.bot_guard' => true]);
        $user = $this->player();
        $login = fn (array $extra) => $this->post('/login', ['email' => $user->email, 'password' => 'password', ...$extra]);

        $login(['form_started' => Crypt::encryptString((string) (time() - 10)), 'website' => 'http://spam.example'])->assertSessionHasErrors('form');
        $login(['form_started' => Crypt::encryptString((string) time())])->assertSessionHasErrors('form');   // too fast
        $login(['form_started' => 'forged'])->assertSessionHasErrors('form');
        $login([])->assertSessionHasErrors('form');
        $this->assertGuest();
        $login(['form_started' => Crypt::encryptString((string) (time() - 5)), 'website' => ''])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_turnstile_is_checked_with_cloudflare_when_keys_are_set(): void
    {
        config(['services.turnstile.site_key' => '1x00000000000000000000AA', 'services.turnstile.secret_key' => 'secret']);
        Http::fake(['challenges.cloudflare.com/*' => fn ($request) => Http::response(['success' => $request['response'] === 'good-token'])]);
        $user = $this->player();
        $this->get('/login')->assertInertia(fn ($p) => $p->where('guard.turnstile', '1x00000000000000000000AA'));

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('form');
        $this->post('/login', ['email' => $user->email, 'password' => 'password', 'cf-turnstile-response' => 'bad'])->assertSessionHasErrors('form');
        $this->post('/login', ['email' => $user->email, 'password' => 'password', 'cf-turnstile-response' => 'good-token'])->assertRedirect('/');
        Http::assertSent(fn ($r) => $r->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify' && $r['secret'] === 'secret');
    }

    public function test_password_reset_by_email(): void
    {
        Notification::fake();
        $user = $this->player();
        $this->post('/forgot-password', ['email' => strtoupper($user->email)])->assertSessionHas('success');
        // the same answer for an email with no account (so it can't be used to find accounts)
        $this->post('/forgot-password', ['email' => 'nobody@example.com'])->assertSessionHas('success');

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function ($n) use (&$token) {
            $token = $n->token;

            return true;
        });
        $this->get("/reset-password/{$token}?email={$user->email}")->assertOk();
        $this->post('/reset-password', ['token' => 'wrong', 'email' => $user->email, 'password' => 'a brand new password', 'password_confirmation' => 'a brand new password'])
            ->assertSessionHasErrors('email');
        $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'too short', 'password_confirmation' => 'too short'])
            ->assertSessionHasErrors('password');
        $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'a brand new password', 'password_confirmation' => 'a brand new password'])
            ->assertRedirect('/login');
        $this->post('/login', ['email' => $user->email, 'password' => 'a brand new password'])->assertRedirect('/');
    }

    public function test_registration_and_reset_requests_are_rate_limited(): void
    {
        foreach (range(1, 3) as $i) {
            $this->post('/forgot-password', ['email' => 'a@example.com'])->assertSessionHasNoErrors();
        }
        $this->post('/forgot-password', ['email' => 'a@example.com'])->assertSessionHasErrors('email');

        foreach (range(1, 5) as $i) {
            $this->post('/register', ['name' => 'x', 'email' => "x{$i}@example.com", 'code' => 'nope']);
        }
        $this->post('/register', ['name' => 'x', 'email' => 'x6@example.com', 'code' => 'nope'])
            ->assertSessionHasErrors(['email' => 'Too many attempts. Try again in 3600 seconds.']);
    }

    public function test_overseers_must_set_up_two_factor_and_then_need_a_code_to_log_in(): void
    {
        config(['d100.require_overseer_2fa' => true]);
        $gm = User::factory()->create(['role' => User::ROLE_GM, 'email' => 'gm@example.com']);

        // without two-factor, every page sends the Overseer to set it up
        $this->post('/login', ['email' => 'gm@example.com', 'password' => 'password'])->assertRedirect('/');
        $this->get('/characters')->assertRedirect('/account/security');
        $this->get('/account/security')->assertOk()->assertInertia(fn ($p) => $p->where('enabled', false)->where('required', true));

        // set up: a secret to scan, confirmed with a code, and 8 recovery codes shown once
        $this->post('/account/security/two-factor');
        $secret = session('2fa.setup');
        $this->post('/account/security/two-factor/confirm', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/account/security/two-factor/confirm', ['code' => Totp::code($secret)])->assertSessionHas('2fa.recovery');
        $recovery = session('2fa.recovery');
        $this->assertCount(8, $recovery);
        $gm->refresh();
        $this->assertTrue($gm->hasTwoFactor());
        $this->assertNotSame($secret, $gm->getRawOriginal('two_factor_secret')); // stored encrypted
        $this->get('/characters')->assertOk();
        // can't be turned off while required
        $this->delete('/account/security/two-factor', ['password' => 'password'])->assertSessionHasErrors('password');

        // logging in now needs a code after the password
        $this->post('/logout');
        $this->post('/login', ['email' => 'gm@example.com', 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->get('/characters')->assertRedirect('/login');
        $this->post('/two-factor-challenge', ['code' => '123456'])->assertSessionHasErrors('code');
        $code = Totp::code($secret);
        $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/characters'); // back to where they were heading
        $this->assertAuthenticatedAs($gm);

        // the same code can't be used twice
        $this->post('/logout');
        $this->post('/login', ['email' => 'gm@example.com', 'password' => 'password']);
        $this->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
        // a recovery code works once
        $this->post('/two-factor-challenge', ['recovery_code' => $recovery[0]])->assertRedirect('/');
        $this->assertCount(7, $gm->fresh()->two_factor_recovery_codes);
        $this->post('/logout');
        $this->post('/login', ['email' => 'gm@example.com', 'password' => 'password']);
        $this->post('/two-factor-challenge', ['recovery_code' => $recovery[0]])->assertSessionHasErrors('recovery_code');
    }

    public function test_players_can_turn_two_factor_on_and_off(): void
    {
        $player = $this->player();
        $this->actingAs($player)->post('/account/security/two-factor');
        $secret = session('2fa.setup');
        $this->post('/account/security/two-factor/confirm', ['code' => Totp::code($secret)]);
        $this->assertTrue($player->fresh()->hasTwoFactor());
        $this->delete('/account/security/two-factor', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->delete('/account/security/two-factor', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertFalse($player->fresh()->hasTwoFactor());
    }

    public function test_game_actions_are_rate_limited_per_account(): void
    {
        $player = $this->player();
        $c = $this->makeCharacter($player);
        for ($i = 0; $i < ThrottleGameActions::WRITES_PER_MINUTE; $i++) {
            $this->actingAs($player)->patch("/characters/{$c->id}", ['caps' => $i]);
        }
        $this->actingAs($player)->withHeader('X-Inertia', 'true')->patch("/characters/{$c->id}", ['caps' => 999])->assertSessionHas('error');
        $this->assertNotSame(999, $c->fresh()->caps);
        // someone else isn't affected
        $other = $this->player();
        $mine = $this->makeCharacter($other);
        $this->actingAs($other)->patch("/characters/{$mine->id}", ['caps' => 5])->assertSessionHasNoErrors();
        $this->assertSame(5, $mine->fresh()->caps);
    }

    public function test_basic_security_headers_are_always_sent_but_strict_ones_wait_for_production(): void
    {
        $response = $this->get('/login');
        $response->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeaderMissing('Content-Security-Policy');   // dev / LAN: nothing that could block Vite
        $response->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_production_gets_a_content_security_policy_and_hsts_over_https(): void
    {
        $this->app['env'] = 'production';

        $http = $this->get('/login');
        $csp = $http->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self' https://challenges.cloudflare.com", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString('upgrade-insecure-requests', $csp);
        $http->assertHeaderMissing('Strict-Transport-Security');      // never pin HSTS over plain http

        $https = $this->get('https://localhost/login');
        $https->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $this->assertStringContainsString('upgrade-insecure-requests', $https->headers->get('Content-Security-Policy'));

        config(['d100.csp_report_only' => true]);
        $this->get('/login')->assertHeaderMissing('Content-Security-Policy')->assertHeader('Content-Security-Policy-Report-Only');
    }
}
