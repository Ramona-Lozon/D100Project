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
        ]);
        $encounter = $party->encounters()->create(['name' => $data['name']]);
        foreach (array_values($data['combatants']) as $i => $c) {
            $encounter->combatants()->firstOrCreate(['character_id' => $c['character_id']], ['team' => $c['team'], 'sort' => $i]);
        }
        $this->service->log($encounter, $request->user(), null, null, 'start', "Turn based mode started: {$encounter->name}.");

        return redirect()->route('encounters.show', $encounter);
    }

    public function show(Request $request, Encounter $encounter)
    {
        $user = $request->user();
        $party = $encounter->party;
        abort_unless($party->hasMember($user), 403);
        $overseer = $party->isOverseer($user);
        $combatants = $encounter->combatants()->with('character.user', 'character.origin')->get();
        $pending = $encounter->actions()->with('target.character', 'actor.character')->where('status', EncounterAction::PENDING)->oldest()->get()
            ->filter(fn ($a) => $overseer || ($a->target && $a->target->character->user_id === $user->id));

        return Inertia::render('encounters/Show', [
            'encounter' => [
                'id' => $encounter->id, 'name' => $encounter->name, 'round' => $encounter->round, 'status' => $encounter->status,
                'current_combatant_id' => $encounter->current_combatant_id,
                'party' => ['id' => $party->id, 'name' => $party->name],
            ],
            'isOverseer' => $overseer,
            'combatants' => $combatants->map(fn (Combatant $c) => [
                'id' => $c->id, 'team' => $c->team, 'acted' => $c->acted, 'riding_id' => $c->riding_id, 'sort' => $c->sort,
                'controlled' => $c->character->user_id === $user->id,
                'character' => CharacterSheet::card($c->character),
                'skills' => collect(\App\Game\Vdsg::skillTable($c->character))->filter(fn ($s) => $s['category'] === 'combat')
                    ->map(fn ($s) => ['name' => $s['name'], 'total' => $s['total']])->values(),
            ])->values(),
            'pending' => $pending->map(fn ($a) => [
                'id' => $a->id, 'summary' => $a->summary, 'data' => $a->data,
                'target' => $a->target?->character?->name, 'target_id' => $a->target_id,
                'defense' => $a->target ? Equipment::defenseOptions($a->target->character) : [],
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
            'do' => ['required', Rule::in(['next', 'set_turn', 'end', 'resume', 'rename'])],
            'combatant_id' => ['nullable', 'integer'],
            'name' => ['nullable', 'string', 'max:100'],
        ]);
        switch ($data['do']) {
            case 'next':
                $this->service->nextTurn($encounter, $user);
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
