<?php

namespace App\Http\Controllers;

use App\Game\CharacterSheet;
use App\Game\Conditions;
use App\Game\Equipment;
use App\Models\Character;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\EncounterAction;
use App\Models\Party;
use App\Services\EncounterService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Turn based mode. */
class EncounterController extends Controller
{
    public function __construct(private EncounterService $service) {}

    public function store(Request $request, Party $party)
    {
        abort_unless($party->isOverseer($request->user()), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'combatants' => ['required', 'array', 'min:1'],
            'combatants.*.character_id' => ['required', 'integer', Rule::exists('characters', 'id')->where('party_id', $party->id)],
            'combatants.*.team' => ['required', Rule::in(Encounter::TEAMS)],
            'initiative' => ['nullable', Rule::in(Encounter::INITIATIVE)],
        ]);
        $initiative = $data['initiative'] ?? 'overseer';
        $encounter = $party->encounters()->create([
            'name' => $data['name'], 'gm_id' => $request->user()->id, 'status' => 'active',
            'initiative' => $initiative, 'next_side' => $initiative === 'alternating' ? 'players' : null,
        ]);
        foreach (array_values($data['combatants']) as $i => $c) {
            $encounter->combatants()->firstOrCreate(['character_id' => $c['character_id']], ['team' => $c['team'], 'sort' => $i]);
        }
        $this->service->log($encounter, $request->user(), null, null, 'start', "Turn based mode started: {$encounter->name}.");

        return redirect()->route('encounters.show', $encounter);
    }

    public function show(Request $request, Encounter $encounter)
    {
        $user = $request->user();
        if ($encounter->isDraft()) {
            abort_unless($encounter->isOverseer($user), 403);

            return redirect()->route('builder.show', $encounter);
        }
        $party = $encounter->party;
        abort_unless($party->hasMember($user), 403);
        $overseer = $encounter->isOverseer($user);
        $combatants = $encounter->combatants()->with('character.user', 'character.origin', 'encounter')->get();
        $busy = (bool) $encounter->current_combatant_id;
        $canPick = fn (Combatant $c) => ! $c->acted && $encounter->isActive() && $c->id !== $encounter->current_combatant_id && ($overseer
            || (! $busy && $encounter->initiative === 'alternating' && $encounter->next_side === 'players' && $c->side() === 'players' && $c->character->user_id === $user->id));
        $pending = $encounter->actions()->with('target.character', 'actor.character')->where('status', EncounterAction::PENDING)->oldest()->get()
            ->filter(fn ($a) => $overseer || ($a->target && $a->target->character->user_id === $user->id));

        return Inertia::render('encounters/Show', [
            'encounter' => [
                'id' => $encounter->id, 'name' => $encounter->name, 'round' => $encounter->round, 'status' => $encounter->status,
                'current_combatant_id' => $encounter->current_combatant_id,
                'initiative' => $encounter->initiative,
                'next_side' => $encounter->next_side,
                'party' => ['id' => $party->id, 'name' => $party->name],
            ],
            'isOverseer' => $overseer,
            'combatants' => $combatants->map(fn (Combatant $c) => [
                'id' => $c->id, 'team' => $c->team, 'acted' => $c->acted, 'riding_id' => $c->riding_id, 'sort' => $c->sort,
                'controlled' => $c->character->user_id === $user->id,
                'side' => $c->side(),
                'can_pick' => $canPick($c),
                'bonus_actions' => $c->bonus_actions, 'bonus_used' => $c->bonus_used,
                'reactions' => $c->reactions, 'reactions_used' => $c->reactions_used,
                'character' => CharacterSheet::card($c->character),
                'skills' => collect(\App\Game\Vdsg::skillTable($c->character))->filter(fn ($s) => $s['category'] === 'combat')
                    ->map(fn ($s) => ['name' => $s['name'], 'total' => $s['total']])->values(),
            ])->values(),
            'pending' => $pending->map(fn ($a) => [
                'id' => $a->id, 'summary' => $a->summary, 'data' => $a->data,
                'target' => $a->target?->character?->name, 'target_id' => $a->target_id,
                'defense' => $a->target ? Equipment::defenseOptions($a->target->character) : [],
                'has_reaction' => $a->target?->hasReaction() ?? false,
            ])->values(),
            'log' => $encounter->actions()->latest('id')->limit(60)->get(['id', 'type', 'status', 'summary', 'data', 'created_at']),
            'available' => $overseer ? $party->characters()->whereNotIn('id', $combatants->pluck('character_id'))->orderBy('name')->get(['id', 'name', 'kind']) : [],
            'conditions' => Conditions::list(),
            'teams' => Encounter::TEAMS,
        ]);
    }

    public function update(Request $request, Encounter $encounter)
    {
        $user = $request->user();
        abort_unless($this->service->isOverseer($user, $encounter), 403);
        $data = $request->validate([
            'do' => ['required', Rule::in(['next', 'set_turn', 'end', 'resume', 'rename', 'initiative'])],
            'combatant_id' => ['nullable', 'integer'],
            'name' => ['nullable', 'string', 'max:100'],
            'initiative' => ['nullable', Rule::in(Encounter::INITIATIVE)],
        ]);
        switch ($data['do']) {
            case 'next':
                // alternating initiative: "next" just ends the current turn and hands the pick to the other side
                $encounter->initiative === 'alternating'
                    ? ($encounter->current_combatant_id ? $this->service->endTurn($user, $encounter) : null)
                    : $this->service->nextTurn($encounter, $user);
                break;
            case 'set_turn':
                $next = isset($data['combatant_id']) ? $encounter->combatants()->findOrFail($data['combatant_id']) : null;
                $this->service->setTurn($encounter->load('current.character'), $next, $user);
                break;
            case 'end':
                $encounter->update(['status' => 'ended', 'current_combatant_id' => null]);
                $this->service->log($encounter, $user, null, null, 'end', 'Turn based mode ended.');

                return redirect()->route('parties.show', $encounter->party_id)->with('success', "{$encounter->name} ended.");
            case 'resume':
                $encounter->update(['status' => 'active']);
                break;
            case 'initiative':
                $encounter->update([
                    'initiative' => $data['initiative'] ?? 'overseer',
                    'next_side' => ($data['initiative'] ?? null) === 'alternating' ? ($encounter->next_side ?? 'players') : null,
                ]);
                break;
            case 'rename':
                $encounter->update(['name' => $data['name'] ?: $encounter->name]);
                break;
        }

        return back();
    }

    public function addCombatants(Request $request, Encounter $encounter)
    {
        abort_unless($this->service->isOverseer($request->user(), $encounter), 403);
        $data = $request->validate([
            'character_ids' => ['required', 'array', 'min:1'],
            'character_ids.*' => ['integer', Rule::exists('characters', 'id')->where('party_id', $encounter->party_id)],
            'team' => ['required', Rule::in(Encounter::TEAMS)],
        ]);
        $sort = (int) $encounter->combatants()->max('sort');
        foreach ($data['character_ids'] as $id) {
            $encounter->combatants()->firstOrCreate(['character_id' => $id], ['team' => $data['team'], 'sort' => ++$sort]);
        }
        $names = Character::whereIn('id', $data['character_ids'])->pluck('name')->implode(', ');
        $this->service->log($encounter, $request->user(), null, null, 'join', "{$names} joined the fight.");

        return back();
    }

    public function updateCombatant(Request $request, Combatant $combatant)
    {
        abort_unless($this->service->isOverseer($request->user(), $combatant->encounter), 403);
        $combatant->update($request->validate([
            'team' => ['sometimes', Rule::in(Encounter::TEAMS)],
            'sort' => ['sometimes', 'integer', 'min:0'],
            'acted' => ['sometimes', 'boolean'],
            'bonus_actions' => ['sometimes', 'integer', 'min:0', 'max:9'],
            'bonus_used' => ['sometimes', 'integer', 'min:0', 'max:9'],
            'reactions' => ['sometimes', 'integer', 'min:0', 'max:9'],
            'reactions_used' => ['sometimes', 'integer', 'min:0', 'max:9'],
        ]));

        return back();
    }

    public function removeCombatant(Request $request, Combatant $combatant)
    {
        $encounter = $combatant->encounter;
        abort_unless($this->service->isOverseer($request->user(), $encounter), 403);
        if ($encounter->current_combatant_id === $combatant->id) {
            $encounter->update(['current_combatant_id' => null]);
        }
        Combatant::where('riding_id', $combatant->id)->update(['riding_id' => null]);
        $this->service->log($encounter, $request->user(), null, null, 'leave', "{$combatant->character->name} left the fight.");
        $combatant->delete();

        return back();
    }

    /** Alternating initiative: pick who acts next (a player picks theirs, the Overseer picks an NPC). */
    public function pick(Request $request, Encounter $encounter)
    {
        abort_unless($encounter->party?->hasMember($request->user()), 403);
        $combatant = $encounter->combatants()->with('character', 'encounter')->findOrFail($request->validate(['combatant_id' => ['required', 'integer']])['combatant_id']);
        $this->service->pick($request->user(), $encounter, $combatant);

        return back();
    }

    public function endTurn(Request $request, Encounter $encounter)
    {
        $this->service->endTurn($request->user(), $encounter->load('current.character', 'current.encounter'));

        return back();
    }

    public function bonus(Request $request, Combatant $combatant)
    {
        $this->service->useBonus($request->user(), $combatant->load('character', 'encounter'));

        return back();
    }

    public function interact(Request $request, Encounter $encounter)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in([...EncounterService::PLAYER_ACTIONS, ...EncounterService::OVERSEER_ACTIONS])],
            'actor_id' => ['nullable', 'integer'],
            'target_id' => ['nullable', 'integer'],
        ]);
        $actor = isset($data['actor_id']) ? $encounter->combatants()->with('character')->find($data['actor_id']) : null;
        $target = isset($data['target_id']) ? $encounter->combatants()->with('character')->find($data['target_id']) : null;
        $input = $request->except(['action', 'actor_id', 'target_id']);
        $entry = $this->service->interact($request->user(), $encounter, $actor, $target, $data['action'], $input);

        return back()->with('success', $entry->status === EncounterAction::PENDING ? 'Hit! Waiting for the target to react.' : $entry->summary);
    }

    public function react(Request $request, EncounterAction $encounterAction)
    {
        $data = $request->validate(['die' => ['nullable', 'string', 'max:20']]);
        $entry = $this->service->react($request->user(), $encounterAction, $data['die'] ?? null);

        return back()->with('success', $entry->summary);
    }
}
