<?php

namespace Tests\Feature;

use App\Models\Invite;
use App\Models\User;

class AuthTest extends GameTestCase
{
    private const PASSWORD = 'correct horse battery';

    private function register(array $data)
    {
        return $this->post('/register', [...['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD], ...$data]);
    }

    public function test_the_first_account_needs_the_setup_code_and_becomes_the_overseer(): void
    {
        // no setup code configured: first-time setup from the website is closed
        config(['d100.setup_code' => null]);
        $this->get('/register')->assertInertia(fn ($p) => $p->where('firstUser', true)->where('setupOpen', false));
        $this->register(['name' => 'Ramona', 'email' => 'gm@example.com', 'code' => 'anything'])->assertSessionHasErrors('code');

        config(['d100.setup_code' => 'vault-101-setup']);
        $this->register(['name' => 'Ramona', 'email' => 'gm@example.com', 'code' => 'wrong'])->assertSessionHasErrors('code');
        $this->register(['name' => 'Ramona', 'email' => 'gm@example.com', 'code' => 'vault-101-setup'])->assertRedirect('/');
        $this->assertSame('gm', User::where('email', 'gm@example.com')->value('role'));

        // the setup code doesn't work again once there's an Overseer
        $this->post('/logout');
        $this->register(['name' => 'Mallory', 'email' => 'm@example.com', 'code' => 'vault-101-setup'])->assertSessionHasErrors('code');
        $this->assertSame(1, User::count());
    }

    public function test_players_register_with_a_single_use_invite(): void
    {
        $gm = $this->gm();
        $this->actingAs($gm)->post('/invites', ['note' => 'Keenan'])->assertSessionHas('invite');
        $code = session('invite')['code'];
        $this->assertStringContainsString('/register?code=', session('invite')['link']);
        $this->assertNull(Invite::where('code_hash', $code)->first()); // only the hash is stored
        $this->post('/logout');

        $this->register(['name' => 'Keenan', 'email' => 'p@example.com'])->assertSessionHasErrors('code');
        $this->register(['name' => 'Keenan', 'email' => 'p@example.com', 'code' => strtolower($code)])->assertRedirect('/');
        $this->assertSame('player', User::where('email', 'p@example.com')->value('role'));
        $this->assertSame('used', Invite::first()->status());

        // used up
        $this->post('/logout');
        $this->register(['name' => 'Other', 'email' => 'o@example.com', 'code' => $code])->assertSessionHasErrors('code');
    }

    public function test_invites_can_be_locked_to_an_email_revoked_and_expire(): void
    {
        $gm = $this->gm();
        [$locked, $lockedCode] = Invite::generate($gm, 'Sam', 'Sam@Example.com');
        [$revoked, $revokedCode] = Invite::generate($gm);
        [$old, $oldCode] = Invite::generate($gm);
        $old->update(['expires_at' => now()->subDay()]);
        $this->actingAs($gm)->delete("/invites/{$revoked->id}");
        $this->post('/logout');

        $this->register(['name' => 'X', 'email' => 'x@example.com', 'code' => $lockedCode])->assertSessionHasErrors('code');
        $this->register(['name' => 'X', 'email' => 'x@example.com', 'code' => $revokedCode])->assertSessionHasErrors('code');
        $this->register(['name' => 'X', 'email' => 'x@example.com', 'code' => $oldCode])->assertSessionHasErrors('code');
        $this->register(['name' => 'Sam', 'email' => 'sam@example.com', 'code' => $lockedCode])->assertRedirect('/');
        $this->actingAs($gm)->get('/players')->assertInertia(fn ($p) => $p->where('invites', fn ($list) => collect($list)->pluck('status')->sort()->values()->all() === ['expired', 'revoked', 'used']));
        // players can't make invites
        $this->actingAs($this->player())->post('/invites')->assertForbidden();
    }

    public function test_passwords_need_12_characters_and_must_not_be_breached(): void
    {
        $gm = $this->gm();
        [, $code] = Invite::generate($gm);
        $this->register(['name' => 'K', 'email' => 'k@example.com', 'code' => $code, 'password' => 'short pass1', 'password_confirmation' => 'short pass1'])
            ->assertSessionHasErrors('password');

        // haveibeenpwned says this password has been seen in breaches (it's checked by a 5-character hash prefix)
        $hash = strtoupper(sha1(self::PASSWORD));
        $this->breachedHashes = substr($hash, 5).":42\r\n";
        $this->register(['name' => 'K', 'email' => 'k@example.com', 'code' => $code])->assertSessionHasErrors('password');
        $this->assertSame(1, User::count());
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/characters')->assertRedirect('/login');
    }

    public function test_login_with_wrong_password_fails(): void
    {
        $user = $this->player();
        $this->post('/login', ['email' => $user->email, 'password' => 'nope'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => strtoupper($user->email), 'password' => 'password'])->assertRedirect('/');
    }

    public function test_only_game_masters_can_manage_players(): void
    {
        $player = $this->player();
        $this->actingAs($player)->get('/players')->assertForbidden();
        $gm = $this->gm();
        $this->actingAs($gm)->get('/players')->assertOk();
        $this->actingAs($gm)->patch("/players/{$player->id}", ['role' => 'gm'])->assertRedirect();
        $this->assertTrue($player->fresh()->isGm());
    }

    public function test_the_last_game_master_cannot_be_demoted(): void
    {
        $gm = $this->gm();
        $this->actingAs($gm)->patch("/players/{$gm->id}", ['role' => 'player'])->assertSessionHas('error');
        $this->assertTrue($gm->fresh()->isGm());
    }
}
