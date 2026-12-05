<?php

namespace App\Http\Controllers;

use App\Game\CharacterSheet;
use App\Game\Conditions;
use App\Game\Vdsg;
use App\Models\Character;
use App\Models\Encounter;
use App\Models\GameTrait;
use App\Models\ItemTransfer;
use App\Models\Mutation;
use App\Models\Origin;
use App\Models\Perk;
use App\Models\Phenotype;
use App\Models\Skill;
use App\Services\CharacterBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class CharacterController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        // only player-style characters made with "+ New character"; NPCs, pets, mounts and vehicles live
        // on the party page and in the encounter builder
        $query = Character::with('user', 'origin')->playerCharacters()->orderBy('name');
        if (! $user->isGm()) {
            $query->where('user_id', $user->id);
        }

        return Inertia::render('characters/Index', [
            'characters' => $query->get()->map(fn ($c) => CharacterSheet::summary($c)),
        ]);
    }

    public function create()
    {
        return Inertia::render('characters/Create', [
            'rules' => [
                'abilities' => Vdsg::ABILITIES,
                'pointCost' => Vdsg::POINT_COST,
                'budget' => Vdsg::POINT_BUDGET,
                'defaultMax' => Vdsg::DEFAULT_MAX,
                'baseTagSkills' => Vdsg::BASE_TAG_SKILLS,
                'tagBonus' => Vdsg::TAG_BONUS,
                'maxTraits' => Vdsg::MAX_TRAITS,
            ],
            'phenotypes' => Phenotype::orderBy('id')->get(),
            'origins' => Origin::orderBy('name')->get()->map(fn ($o) => [
                ...$o->toArray(),
                'tag_options' => CharacterBuilder::originTagOptions($o),
            ]),
            'traits' => GameTrait::orderBy('name')->get(),
            'skills' => Skill::orderBy('category')->orderBy('name')->get(['name', 'category', 'abilities']),
            'mutations' => Mutation::orderBy('id')->get(),
            'perks' => Perk::where('level', '<=', 1)->orderBy('tree')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, CharacterBuilder $builder)
    {
        $character = $builder->create($request->user(), $request->all());

        return redirect()->route('characters.show', $character)->with('success', "{$character->name} is ready for the wasteland.");
    }

    public function show(Request $request, Character $character)
    {
        Gate::authorize('view', $character);
        $character->load('user', 'origin');
        $user = $request->user();

        return Inertia::render('characters/Show', [
            'character' => CharacterSheet::full($character),
            'canEdit' => $user->can('update', $character),
            'isGm' => $user->isGm(),
            'recipients' => Character::with('user')->where('id', '!=', $character->id)->orderBy('name')->get()
                ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'owner' => $c->user->name, 'kind' => $c->kind, 'direct' => $user->can('update', $c)]),
            'conditions' => Conditions::list(),
            'incoming' => ItemTransfer::with('from')->where('to_character_id', $character->id)
                ->where('status', ItemTransfer::PENDING)->latest()->get(),
            'outgoing' => ItemTransfer::with('to')->where('from_character_id', $character->id)
                ->where('status', ItemTransfer::PENDING)->latest()->get(),
            'perkOptions' => Inertia::optional(fn () => Perk::orderBy('tree')->orderBy('name')->get(['id', 'name', 'tree', 'level', 'description'])),
            'traitOptions' => Inertia::optional(fn () => GameTrait::orderBy('name')->get(['id', 'name', 'description'])),
            'mutationOptions' => Inertia::optional(fn () => Mutation::orderBy('name')->get(['id', 'name', 'effects'])),
        ]);
    }

    public function update(Request $request, Character $character)
    {
        Gate::authorize('update', $character);
        // Owners can adjust anything on their own sheet at any time (the Overseer can adjust everyone's).
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'concept' => ['sometimes', 'nullable', 'string', 'max:255'],
            'backstory' => ['sometimes', 'nullable', 'string'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'level' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'xp' => ['sometimes', 'integer', 'min:0'],
            'caps' => ['sometimes', 'integer'],
            'rads' => ['sometimes', 'integer', 'min:0'],
            'fatigue' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'special_dice' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'hp_current' => ['sometimes', 'array'],
            'hp_current.*' => ['integer', 'min:0'],
            'skill_ranks' => ['sometimes', 'array'],
            'skill_ranks.*' => ['integer', 'min:0', 'max:5'],
            'perks' => ['sometimes', 'array'],
            'perks.*' => ['integer', 'exists:perks,id'],
            'traits' => ['sometimes', 'array'],
            'traits.*' => ['integer', 'exists:traits,id'],
            'mutations' => ['sometimes', 'array'],
            'mutations.*' => ['integer', 'exists:mutations,id'],
            'skill_bonus' => ['sometimes', 'array'],
            'skill_bonus.*' => ['integer', 'min:-100', 'max:100'],
            'base_abilities' => ['sometimes', 'array'],
            'base_abilities.*' => ['integer', 'min:0', 'max:14'],
            'active' => ['sometimes', 'boolean'],
            'cr' => ['sometimes', 'nullable', 'string', 'max:20'],
            'xp_value' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'hit_locations' => ['sometimes', 'nullable', 'array', 'max:12'],
            'hit_locations.*.key' => ['required', 'string', 'max:40'],
            'hit_locations.*.label' => ['required', 'string', 'max:40'],
            'hit_locations.*.max' => ['required', 'integer', 'min:1', 'max:9999'],
        ]);
        if (isset($data['skill_ranks'])) {
            $data['skill_ranks'] = array_filter($data['skill_ranks']);
        }
        if (isset($data['base_abilities'])) {
            // allow changing one ability without resending the rest
            $data['base_abilities'] = array_intersect_key(
                array_replace($character->base_abilities ?? [], $data['base_abilities']),
                Vdsg::ABILITIES,
            );
        }
        if (isset($data['skill_bonus'])) {
            $data['skill_bonus'] = array_filter($data['skill_bonus']);
        }
        $character->fill($data);
        if (array_intersect(array_keys($data), ['traits', 'mutations', 'base_abilities'])) {
            Vdsg::recalculate($character);
        }
        $character->normaliseHp();
        $character->save();

        return back();
    }

    public function rest(Request $request, Character $character)
    {
        Gate::authorize('update', $character);
        $character->normaliseHp(heal: true);
        $character->save();

        return back()->with('success', "{$character->name} is back to full health.");
    }

    public function destroy(Character $character)
    {
        Gate::authorize('delete', $character);
        $name = $character->name;
        $back = $this->afterDelete($character);
        $character->delete();

        return redirect($back)->with('success', "{$name} was deleted.");
    }

    /**
     * Where to go once a character is gone: the encounter an NPC was made for (or a draft it's part of),
     * the party page for a pet, mount or vehicle, otherwise the characters list.
     */
    private function afterDelete(Character $character): string
    {
        $encounters = Encounter::whereHas('combatants', fn ($q) => $q->where('character_id', $character->id))->get();
        $madeFor = $character->npc_data['made_for_encounter'] ?? null;
        $encounter = $encounters->firstWhere('id', $madeFor)
            ?? $encounters->firstWhere('status', Encounter::DRAFT)
            ?? $encounters->first();
        if ($encounter) {
            return $encounter->isDraft() ? route('builder.show', $encounter) : route('encounters.show', $encounter);
        }
        if ($character->kind !== 'character' && $character->party_id) {
            return route('parties.show', $character->party_id);
        }

        return route('characters.index');
    }
}
