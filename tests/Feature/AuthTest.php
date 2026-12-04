<?php

namespace Tests\Feature;

use App\Models\User;

class AuthTest extends GameTestCase
{
    public function test_first_account_becomes_game_master_and_the_next_a_player(): void
    {
        $this->post('/register', ['name' => 'Ramona', 'email' => 'gm@example.com', 'password' => 'password123', 'password_confirmation' => 'password123'])
            ->assertRedirect('/');
        $this->post('/logout');
        $this->post('/register', ['name' => 'Keenan', 'email' => 'p@example.com', 'password' => 'password123', 'password_confirmation' => 'password123']);

        $this->assertSame('gm', User::where('email', 'gm@example.com')->value('role'));
        $this->assertSame('player', User::where('email', 'p@example.com')->value('role'));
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
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/');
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
