<?php

namespace App\Http\Controllers;

use App\Game\CharacterSheet;
use App\Models\Character;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\Party;
use App\Models\StatBlock;
use App\Services\EncounterBuilder;
use App\Services\EncounterService;
use App\Services\QuickEntity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** The Overseer's encounter builder (GM only, see routes). */
class EncounterBuilderController extends Controller
{
    public function __construct(private EncounterBuilder $builder) {}

    public function index(Request $request)
    {
        $mine = Encounter::where('gm_id', $request->user()->id)->withCount('combatants')->with('party:id,name')->latest('updated_at')->get();

        return Inertia::render('builder/Index', [
            'drafts' => $mine->where('status', Encounter::DRAFT)->values()->map(fn ($e) => [
                'id' => $e->id, 'name' => $e->name, 'count' => $e->combatants_count, 'xp' => EncounterBuilder::teamXp($e),
            ]),
            'running' => $mine->where('status', '!=', Encounter::DRAFT)->take(15)->values()->map(fn ($e) => [
                'id' => $e->id, 'name' => $e->name, 'status' => $e->status, 'party' => $e->party?->name, 'round' => $e->round,
            ]),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $encounter = Encounter::create([...$data, 'gm_id' => $request->user()->id, 'status' => Encounter::DRAFT, 'initiative' => 'alternating']);

        return redirect()->route('builder.show', $encounter);
    }

    public function show(Request $request, Encounter $encounter)
    {
        $this->authorise($request, $encounter);
        if (! $encounter->isDraft()) {
            return redirect()->route('encounters.show', $encounter);
        }
        $user = $request->user();
        $combatants = $encounter->combatants()->with('character.user', 'character.origin')->get();

        return Inertia::render('builder/Show', [
            'encounter' => ['id' => $encounter->id, 'name' => $encounter->name, 'notes' => $encounter->notes],
            'combatants' => $combatants->map(fn (Combatant $c) => [
                'id' => $c->id, 'team' => $c->team,
                'bonus_actions' => $c->bonus_actions, 'reactions' => $c->reactions,
                'character' => [...CharacterSheet::card($c->character), 'cr' => $c->character->cr, 'xp_value' => $c->character->xp_value, 'notes' => $c->character->notes, 'source' => $c->character->npc_data['source'] ?? null, 'from_stat_block' => ! empty($c->character->npc_data['stat_block_id'])],
            ])->values(),
            'teamXp' => EncounterBuilder::teamXp($encounter),
            'teams' => Encounter::TEAMS,
            'statBlocks' => StatBlock::orderBy('name')->get(['id', 'name', 'category', 'type', 'cr']),
            // characters that can be added as they are: the Overseer's NPCs and creatures, and players' characters
            'characters' => Character::with('user:id,name', 'party:id,name')->whereNotIn('id', $combatants->pluck('character_id'))
                ->where(fn ($q) => $q->whereNull('npc_data->made_for_encounter')->orWhere('user_id', '!=', $user->id))
                ->orderBy('name')->get(['id', 'name', 'kind', 'user_id', 'party_id', 'cr', 'xp_value'])
                ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'kind' => $c->kind, 'owner' => $c->user->name, 'party' => $c->party?->name, 'mine' => $c->user_id === $user->id]),
            'parties' => Party::where('gm_id', $user->id)->with(['characters' => fn ($q) => $q->with('user:id,name')->orderBy('name')])->orderBy('name')->get()
                ->map(fn ($p) => [
                    'id' => $p->id, 'name' => $p->name,
                    'characters' => $p->characters->map(fn ($c) => [
                        'id' => $c->id, 'name' => $c->name, 'kind' => $c->kind, 'owner' => $c->user->name, 'active' => $c->active,
                        'npc' => $c->user_id === $user->id, 'in_encounter' => $combatants->contains('character_id', $c->id),
                    ])->values(),
                ]),
            'kinds' => Character::KINDS,
        ]);
    }

    public function update(Request $request, Encounter $encounter)
    {
        $this->authorise($request, $encounter);
        $encounter->update($request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]));

        return back();
    }

    /** "Save encounter": store the name and notes and go back to the list. (Everything else saves as you go.) */
    public function save(Request $request, Encounter $encounter)
    {
        $this->authorise($request, $encounter);
        $encounter->update($request->validate([
            'name' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]));

        return redirect()->route('builder.index')->with('success', "{$encounter->name} saved.");
    }

    /** Back into a started encounter, picking it up again if it had ended. */
    public function resume(Request $request, Encounter $encounter, EncounterService $service)
    {
        $this->authorise($request, $encounter);
        abort_if($encounter->isDraft(), 422, 'This encounter hasn\'t started yet.');
        if ($encounter->status === 'ended') {
            $encounter->update(['status' => 'active']);
            $service->log($encounter, $request->user(), null, null, 'round', "Turn based mode picked up again (round {$encounter->round}).");
        }

        return redirect()->route('encounters.show', $encounter);
    }

    /** Back to "Ready to run": NPCs as they were at the start, players' characters untouched. */
    public function reset(Request $request, Encounter $encounter)
    {
        $this->authorise($request, $encounter);
        abort_if($encounter->isDraft(), 422, 'This encounter hasn\'t started yet.');
        $missing = $this->builder->reset($encounter);
        $message = "{$encounter->name} is back in Ready to run.";
        if ($missing) {
            $message .= ' '.implode(', ', $missing).' joined before resets were possible, so their HP and gear are as they are now.';
        }

        return redirect()->route('builder.index')->with('success', $message);
    }

    public function destroy(Request $request, Encounter $encounter)
    {
        $this->authorise($request, $encounter);
        abort_unless($encounter->isDraft(), 422, 'Only drafts can be deleted here.');
        DB::transaction(function () use ($encounter) {
            $made = $this->madeHere($encounter)->pluck('id');
            $encounter->delete();
            Character::whereIn('id', $made)->delete();
        });

        return redirect()->route('builder.index')->with('success', 'Encounter deleted.');
    }

    public function addStatBlock(Request $request, Encounter $encounter)
    {
        $this->authorise($request, $encounter);
        $data = $request->validate([
            'stat_block_id' => ['required', 'integer', Rule::exists('stat_blocks', 'id')],
            'quantity' => ['required', 'integer', 'min:1', 'max:30'],
            'team' => ['required', Rule::in(Encounter::TEAMS)],
        ]);
        $block = StatBlock::findOrFail($data['stat_block_id']);
        $added = $this->builder->addFromStatBlock($encounter, $block, $request->user(), $data['quantity'], $data['team']);
        foreach ($added as $c) {
            $c->character->update(['npc_data' => [...$c->character->npc_data, 'made_for_encounter' => $encounter->id]]);
        }

        return back()->with('success', count($added).' × '.$block->name.' added.');
    }

    public function addQuick(Request $request, Encounter $encounter)
    {
        $this->authorise($request, $encounter);
        $data = $request->validate([...QuickEntity::rules(['npc', 'mount', 'pet', 'beast', 'vehicle']), 'team' => ['required', Rule::in(Encounter::TEAMS)]]);
        $npc = QuickEntity::make($data, $request->user()->id, null, ['made_for_encounter' => $encounter->id]);
        $this->builder->addCharacter($encounter, $npc, $data['team']);

        return back()->with('success', "{$npc->name} added.");
    }

    public function addCharacter(Request $request, Encounter $encounter)
    {
        $this->authorise($request, $encounter);
        $data = $request->validate([
            'character_id' => ['required', 'integer', Rule::exists('characters', 'id')],
            'team' => ['required', Rule::in(Encounter::TEAMS)],
        ]);
        $character = Character::findOrFail($data['character_id']);
        $this->builder->addCharacter($encounter, $character, $data['team']);

        return back()->with('success', "{$character->name} added.");
    }

    /** Team, CR, XP value and action economy for one combatant. Everything else is on their sheet. */
    public function updateCombatant(Request $request, Combatant $combatant)
    {
        $this->authorise($request, $combatant->encounter);
        $data = $request->validate([
            'team' => ['sometimes', Rule::in(Encounter::TEAMS)],
            'bonus_actions' => ['sometimes', 'integer', 'min:0', 'max:9'],
            'reactions' => ['sometimes', 'integer', 'min:0', 'max:9'],
            'cr' => ['sometimes', 'nullable', 'string', 'max:20'],
            'xp_value' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
        ]);
        $combatant->update(array_intersect_key($data, array_flip(['team', 'bonus_actions', 'reactions'])));
        $character = array_intersect_key($data, array_flip(['cr', 'xp_value']));
        if ($character) {
            $combatant->character->update($character);
        }

        return back();
    }

    public function duplicate(Request $request, Combatant $combatant)
    {
        $this->authorise($request, $combatant->encounter);
        $copy = $this->builder->duplicate($combatant);
        $copy->character->update(['npc_data' => [...($copy->character->npc_data ?? []), 'made_for_encounter' => $combatant->encounter_id]]);

        return back()->with('success', "{$copy->character->name} added.");
    }

    /** Roll the stat block's loot into this NPC's inventory (for NPCs added before loot was automatic). */
    public function loot(Request $request, Combatant $combatant)
    {
        $this->authorise($request, $combatant->encounter);
        $summary = $this->builder->rollLoot($combatant->character);

        return back()->with('success', "{$combatant->character->name} gets {$summary}.");
    }

    /** Remove from the encounter. NPCs made for this encounter are deleted with it; anyone else is kept. */
    public function removeCombatant(Request $request, Combatant $combatant)
    {
        $encounter = $combatant->encounter;
        $this->authorise($request, $encounter);
        $character = $combatant->character;
        $combatant->delete();
        if (($character->npc_data['made_for_encounter'] ?? null) === $encounter->id) {
            $character->delete();
        }

        return back()->with('success', "{$character->name} removed.");
    }

    /** Start: pick the party and who from it takes part, then go to turn based mode. */
    public function start(Request $request, Encounter $encounter)
    {
        $this->authorise($request, $encounter);
        $data = $request->validate([
            'party_id' => ['required', 'integer', Rule::exists('parties', 'id')->where('gm_id', $request->user()->id)],
            'members' => ['array'],
            'members.*.character_id' => ['required', 'integer'],
            'members.*.team' => ['required', Rule::in(Encounter::TEAMS)],
            'initiative' => ['required', Rule::in(Encounter::INITIATIVE)],
            'surprise_team' => ['nullable', Rule::in(Encounter::TEAMS)],
        ]);
        $party = Party::findOrFail($data['party_id']);
        $this->builder->start($encounter, $party, $data['members'] ?? [], $data['initiative'], $request->user());
        $encounters = app(\App\Services\EncounterService::class);
        $encounters->log($encounter, $request->user(), null, null, 'start',
            "{$encounter->name} begins.".($data['initiative'] === 'alternating' && empty($data['surprise_team']) ? ' Players pick who acts first.' : ''));
        if (! empty($data['surprise_team'])) {
            $encounters->surprise($request->user(), $encounter->fresh(), $data['surprise_team']);
        }

        return redirect()->route('encounters.show', $encounter);
    }

    private function authorise(Request $request, Encounter $encounter): void
    {
        abort_unless($encounter->gm_id === $request->user()->id, 403);
    }

    private function madeHere(Encounter $encounter)
    {
        return Character::whereIn('id', $encounter->combatants()->pluck('character_id'))->get()
            ->filter(fn ($c) => ($c->npc_data['made_for_encounter'] ?? null) === $encounter->id);
    }
}
