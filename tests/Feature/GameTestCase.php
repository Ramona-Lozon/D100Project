<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\Origin;
use App\Models\Skill;
use App\Models\User;
use App\Services\CharacterBuilder;
use Database\Seeders\RulesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class GameTestCase extends TestCase
{
    use RefreshDatabase;

    /** What the fake haveibeenpwned answers ("SUFFIX:count" lines); empty = no password is breached. */
    protected string $breachedHashes = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RulesSeeder::class);
        $this->withoutVite();
        // security extras are tested on their own (SecurityTest); everywhere else they stay out of the way
        config(['d100.bot_guard' => false, 'd100.require_overseer_2fa' => false, 'services.turnstile.site_key' => null, 'services.turnstile.secret_key' => null]);
        // never call the internet from tests: haveibeenpwned answers "not found" unless a test says otherwise
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => fn () => Http::response($this->breachedHashes, 200)]);
    }

    protected function gm(): User
    {
        return User::factory()->create(['role' => User::ROLE_GM]);
    }

    protected function player(): User
    {
        return User::factory()->create(['role' => User::ROLE_PLAYER]);
    }

    /** A valid builder payload: a Poisoned Blood human Soldier. */
    protected function payload(array $overrides = []): array
    {
        $origin = Origin::where('name', 'Soldier')->firstOrFail();

        return array_replace([
            'name' => 'Dutch',
            'concept' => 'Ex-militia sharpshooter',
            'phenotype_key' => 'human',
            'subtype_key' => 'poisoned_blood',
            'base_abilities' => ['W' => 5, 'I' => 5, 'L' => 5, 'D' => 6, 'C' => 4, 'A' => 6, 'P' => 6, 'E' => 5, 'S' => 5],
            'traits' => [],
            'origin_id' => $origin->id,
            'origin_tag_skill' => 'Long Guns',
            'tag_skills' => ['Stealth', 'Survival', 'Medicine', 'Repair'], // 3 + 1 for Poisoned Blood
            'mutations' => [],
            'perks' => [],
        ], $overrides);
    }

    protected function makeCharacter(User $owner, array $overrides = []): Character
    {
        return app(CharacterBuilder::class)->create($owner, $this->payload($overrides));
    }

    /** @return array{0:\App\Models\User,1:\App\Models\User,2:\App\Models\Party,3:Character} */
    protected function partyWithPlayer(): array
    {
        $gm = $this->gm();
        $player = $this->player();
        $this->actingAs($gm)->post('/parties', ['name' => 'Big River'])->assertRedirect();
        $party = \App\Models\Party::firstOrFail();
        $this->actingAs($gm)->post("/parties/{$party->id}/invite", ['user_ids' => [$player->id]])->assertSessionHasNoErrors();
        $this->actingAs($player)->post("/parties/{$party->id}/respond", ['accept' => true])->assertRedirect("/parties/{$party->id}");
        $hero = $this->makeCharacter($player, ['name' => 'Sola']);
        $this->actingAs($player)->post("/parties/{$party->id}/characters", ['character_id' => $hero->id])->assertSessionHasNoErrors();

        return [$gm, $player, $party, $hero->fresh()];
    }
}
