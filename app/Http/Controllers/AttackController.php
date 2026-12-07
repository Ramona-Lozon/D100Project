<?php

namespace App\Http\Controllers;

use App\Models\Attack;
use App\Models\Encounter;
use App\Services\AttackService;
use Illuminate\Http\Request;

/** The attack screen: start, set up, roll, then confirm or deny (see AttackService). */
class AttackController extends Controller
{
    /** Resolved per request (not in the constructor) so it always uses the current dice. */
    private function attacks(): AttackService
    {
        return app(AttackService::class);
    }

    public function store(Request $request, Encounter $encounter)
    {
        abort_unless($encounter->party?->hasMember($request->user()) || $encounter->isOverseer($request->user()), 403);
        $data = $request->validate(['actor_id' => ['required', 'integer'], 'target_id' => ['required', 'integer'], 'weapon_key' => ['nullable', 'string', 'max:60'], 'mode' => ['nullable', 'string', 'max:30']], [
            'actor_id.required' => 'Highlight who is attacking first.',
        ]);
        $attacker = $encounter->combatants()->with('character', 'encounter')->findOrFail($data['actor_id']);
        $target = $encounter->combatants()->with('character', 'encounter')->findOrFail($data['target_id']);
        $this->attacks()->start($request->user(), $encounter, $attacker, $target, $data['weapon_key'] ?? null, $data['mode'] ?? null);

        return back();
    }

    public function update(Request $request, Attack $attack)
    {
        $this->attacks()->change($request->user(), $this->load($attack), $request->validate([
            'op' => ['required', 'string'],
            'key' => ['nullable', 'string', 'max:60'],
            'id' => ['nullable', 'string', 'max:60'],
            'side' => ['nullable', 'string'],
            'dice' => ['nullable', 'string', 'max:40'],
            'die' => ['nullable', 'string', 'max:40'],
            'location' => ['nullable', 'string', 'max:40'],
            'damage' => ['nullable', 'string', 'max:60'],
            'effects' => ['nullable', 'array'],
            'effects.*' => ['string'],
        ]));

        return back();
    }

    public function roll(Request $request, Attack $attack)
    {
        $attack = $this->attacks()->ready($request->user(), $this->load($attack), (int) $request->validate(['version' => ['required', 'integer']])['version']);

        return back()->with('success', match ($attack->status) {
            Attack::MISSED => 'Missed!',
            Attack::CONFIRM => 'Hit! Waiting for the target\'s side to confirm.',
            default => 'Ready. Waiting for the other side to press Roll.',
        });
    }

    public function cancel(Request $request, Attack $attack)
    {
        $this->attacks()->cancel($request->user(), $this->load($attack));

        return back();
    }

    public function confirm(Request $request, Attack $attack)
    {
        $this->attacks()->confirm($request->user(), $this->load($attack));

        return back()->with('success', 'Damage applied.');
    }

    public function deny(Request $request, Attack $attack)
    {
        $attack = $this->attacks()->deny($request->user(), $this->load($attack));

        return back()->with('success', $attack->status === Attack::DISPUTED ? 'Sent to the Overseer to decide.' : 'Attack cancelled.');
    }

    private function load(Attack $attack): Attack
    {
        return $attack->load('attacker.character', 'attacker.encounter', 'target.character', 'target.encounter', 'encounter.party');
    }
}
