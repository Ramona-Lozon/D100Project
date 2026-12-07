<?php

namespace App\Http\Controllers;

use App\Game\Hands;
use App\Models\Combatant;
use App\Models\Contest;
use App\Services\ContestService;
use App\Services\TurnService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The Act Now screen's actions (everything but attacks, which have their own screen). */
class TurnController extends Controller
{
    public function __construct(private TurnService $turns) {}

    /** Resolved per request: it holds the dice, which tests swap out. */
    private function contests(): ContestService
    {
        return app(ContestService::class);
    }

    /** The target's side picks how to resist a grapple or push, and it's rolled. */
    public function respond(Request $request, Contest $contest)
    {
        $data = $request->validate(['with' => ['required', 'string', 'max:30']]);
        $this->contests()->respond($request->user(), $contest->load('attacker.character', 'target.character', 'encounter.party'), $data['with']);

        return back();
    }

    public function act(Request $request, Combatant $combatant)
    {
        $combatant->load('character', 'encounter.party', 'encounter.current.character');
        $user = $request->user();
        $hands = [Hands::MAIN, Hands::OFF, Hands::BOTH];
        $data = $request->validate([
            'action' => ['required', Rule::in(['move', 'hold', 'request_held', 'activate_held', 'cover', 'stance', 'draw', 'holster', 'drop', 'pick_up', 'adjust_ap', 'aim', 'charge_weapon', 'rest', 'mount', 'reload',
                'grapple', 'push', 'let_go', 'throw_held', 'drag', 'push_move', 'push_object', 'break_free'])],
            'target_id' => ['nullable', 'integer'],
            'with' => ['nullable', Rule::in(['Unarmed', 'Coordination', 'Dodge'])],
            'levels' => ['nullable', 'integer', 'min:1', 'max:20'],
            'on_the_move' => ['nullable', 'boolean'],
            'mode' => ['nullable', Rule::in(['walk', 'run'])],
            'ap' => ['nullable', 'integer', 'min:1', 'max:30'],
            'trigger' => ['nullable', 'string', 'max:200'],
            'level' => ['nullable', Rule::in(['half', 'three_quarter'])],
            'to' => ['nullable', Rule::in(['standing', 'kneeling', 'prone'])],
            'pay' => ['nullable', Rule::in(['ap', 'bonus', 'movement'])],
            'item_id' => ['nullable', 'integer'],
            'hand' => ['nullable', Rule::in($hands)],
            'ground_item_id' => ['nullable', 'integer'],
            'object' => ['nullable', 'string', 'max:100'],
            'delta' => ['nullable', 'integer', 'min:-30', 'max:30', 'not_in:0'],
        ]);
        $need = fn (string $key) => $data[$key] ?? abort(422, "Missing {$key}.");
        $target = fn () => $combatant->encounter->combatants()->with('character', 'encounter')->findOrFail($need('target_id'));

        match ($data['action']) {
            'move' => $this->turns->move($user, $combatant, $data['mode'] ?? 'walk', (int) $need('ap')),
            'hold' => $this->turns->hold($user, $combatant, $data['trigger'] ?? null),
            'request_held' => $this->turns->requestHeld($user, $combatant),
            'activate_held' => $this->turns->activateHeld($user, $combatant),
            'cover' => $this->turns->cover($user, $combatant, $data['level'] ?? null),
            'stance' => $this->turns->changeStance($user, $combatant, $need('to'), $data['pay'] ?? 'ap'),
            'draw' => $this->turns->draw($user, $combatant, (int) $need('item_id'), $data['hand'] ?? Hands::MAIN),
            'holster' => $this->turns->holster($user, $combatant, (int) $need('item_id')),
            'drop' => $this->turns->drop($user, $combatant, (int) $need('item_id')),
            'pick_up' => $this->turns->pickUp($user, $combatant, $data['ground_item_id'] ?? null, $data['object'] ?? null, $data['hand'] ?? Hands::MAIN),
            'adjust_ap' => $this->turns->adjustAp($user, $combatant, (int) $need('delta')),
            'aim' => $this->turns->aim($user, $combatant, (int) $need('item_id'), (int) ($data['ap'] ?? 1)),
            'charge_weapon' => $this->turns->chargeWeapon($user, $combatant, (int) $need('item_id'), (int) ($data['levels'] ?? 1)),
            'rest' => $this->turns->rest($user, $combatant, (int) $need('item_id')),
            'mount' => $this->turns->mount($user, $combatant, (int) $need('item_id')),
            'grapple', 'push' => $this->contests()->start($user, $combatant, $target(), $data['action']),
            'let_go' => $this->contests()->letGo($user, $combatant),
            'throw_held' => $this->contests()->throwHeld($user, $combatant),
            'drag' => $this->contests()->drag($user, $combatant, (int) $need('ap')),
            'push_move' => $this->contests()->pushMove($user, $combatant, (int) $need('ap')),
            'push_object' => $this->contests()->pushObject($user, $combatant, (string) $need('object'), (int) $need('ap')),
            'break_free' => $this->contests()->breakFree($user, $combatant, $data['with'] ?? 'Unarmed'),
            'reload' => $this->turns->reload($user, $combatant, (int) $need('item_id'), $data['ap'] ?? null, (bool) ($data['on_the_move'] ?? false)),
        };

        return back();
    }
}
