<?php

namespace Tests\Feature;

use App\Models\DiceRoll;

class DiceRollTest extends GameTestCase
{
    public function test_expression_rolls_are_logged(): void
    {
        $user = $this->player();
        $this->actingAs($user)->post('/dice', ['type' => 'expression', 'expression' => '3d6+2'])->assertSessionHas('roll');
        $roll = DiceRoll::firstOrFail();
        $this->assertGreaterThanOrEqual(5, $roll->total);
        $this->assertLessThanOrEqual(20, $roll->total);
    }

    public function test_bad_expression_gives_a_friendly_error(): void
    {
        $this->actingAs($this->player())->post('/dice', ['type' => 'expression', 'expression' => 'lots'])->assertSessionHasErrors('expression');
    }

    public function test_skill_check_uses_the_sheet_value(): void
    {
        $user = $this->player();
        $c = $this->makeCharacter($user);
        $this->actingAs($user)->post('/dice', ['type' => 'check', 'character_id' => $c->id, 'skill' => 'Long Guns', 'bonus' => [10]]);
        $roll = DiceRoll::firstOrFail();
        $this->assertSame(32, $roll->detail['target']);
        $this->assertSame('Long Guns check', $roll->label);
        $this->assertSame(5, $roll->detail['luck']);
        $this->assertCount(1, $roll->detail['bonus']);
    }

    public function test_players_cannot_roll_for_someone_elses_character(): void
    {
        $c = $this->makeCharacter($this->player());
        $this->actingAs($this->player())->post('/dice', ['type' => 'check', 'character_id' => $c->id, 'skill' => 'Melee'])->assertForbidden();
    }

    public function test_private_rolls_are_hidden_from_other_players_but_not_the_gm(): void
    {
        $gm = $this->gm();
        $player = $this->player();
        $this->actingAs($gm)->post('/dice', ['type' => 'expression', 'expression' => '1d20', 'private' => true]);
        $this->actingAs($player)->post('/dice', ['type' => 'expression', 'expression' => '1d6']);

        $this->actingAs($player)->get('/dice')->assertInertia(fn ($p) => $p->has('rolls', 1));
        $this->actingAs($gm)->get('/dice')->assertInertia(fn ($p) => $p->has('rolls', 2));
    }
}
