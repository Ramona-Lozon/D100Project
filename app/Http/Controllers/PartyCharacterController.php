<?php

namespace App\Http\Controllers;

use App\Game\Vdsg;
use App\Models\Character;
use App\Models\Party;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Putting characters into a party, and making quick NPCs, mounts, pets, beasts of burden and vehicles. */
class PartyCharacterController extends Controller
{
    public function attach(Request $request, Party $party)
    {
        abort_unless($party->hasMember($request->user()), 403);
        $character = Character::findOrFail($request->validate(['character_id' => ['required', 'integer']])['character_id']);
        Gate::authorize('update', $character);
        $character->update(['party_id' => $party->id, 'active' => true]);

        return back()->with('success', "{$character->name} joined {$party->name}.");
    }

    public function detach(Request $request, Party $party, Character $character)
    {
        abort_unless($character->party_id === $party->id, 404);
        abort_unless($party->isOverseer($request->user()) || $character->user_id === $request->user()->id, 403);
        $character->update(['party_id' => null]);

        return back()->with('success', "{$character->name} left the party.");
    }

    /**
     * Quick entities. Locations can be typed as "Body:40, Engine:20" for vehicles and odd anatomies;
     * leave them blank for the standard six hit locations at the given HP each.
     */
    public function store(Request $request, Party $party)
    {
        $user = $request->user();
        abort_unless($party->hasMember($user), 403);
        $overseer = $party->isOverseer($user);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', Rule::in($overseer ? ['npc', 'mount', 'pet', 'beast', 'vehicle'] : ['mount', 'pet', 'beast', 'vehicle'])],
            'concept' => ['nullable', 'string', 'max:255'],
            'abilities' => ['nullable', 'array'],
            'abilities.*' => ['integer', 'min:0', 'max:20'],
            'hp' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'locations' => ['nullable', 'string', 'max:500'],
            'ap' => ['nullable', 'integer', 'min:0', 'max:30'],
            'skill_bonus' => ['nullable', 'array'],
            'skill_bonus.*' => ['integer', 'min:-100', 'max:200'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
        ]);
        $abilities = [];
        foreach (array_keys(Vdsg::ABILITIES) as $a) {
            $abilities[$a] = (int) ($data['abilities'][$a] ?? 5);
        }
        $locations = $this->parseLocations($data['locations'] ?? '', $data['kind']);
        if (! $locations && isset($data['hp'])) {
            $locations = array_map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'max' => $data['hp']], Vdsg::HIT_LOCATIONS, array_keys(Vdsg::HIT_LOCATIONS));
        }
        // the Overseer can make a mount or pet for a player in the party
        $ownerId = $overseer && ! empty($data['owner_id']) && $party->users()->whereKey($data['owner_id'])->exists() ? $data['owner_id'] : $user->id;

        $character = new Character([
            'name' => $data['name'],
            'kind' => $data['kind'],
            'party_id' => $party->id,
            'active' => true,
            'concept' => $data['concept'] ?? null,
            'phenotype_key' => $data['kind'],
            'base_abilities' => $abilities,
            'tag_skills' => [],
            'skill_bonus' => array_filter($data['skill_bonus'] ?? []),
            'hit_locations' => $locations ?: null,
            'notes' => $data['notes'] ?? null,
        ]);
        $character->user_id = $ownerId;
        Vdsg::recalculate($character);
        $character->ap_max = $data['ap'] ?? ($data['kind'] === 'vehicle' ? 0 : Vdsg::BASE_AP);
        $character->normaliseHp(heal: true);
        $character->save();

        return back()->with('success', "{$character->name} added to the party.");
    }

    private function parseLocations(string $text, string $kind): array
    {
        $out = [];
        foreach (preg_split('/[,\n]+/', $text) as $part) {
            if (preg_match('/^\s*([^:]+?)\s*:\s*(\d+)\s*$/', $part, $m)) {
                $key = Str::slug($m[1], '_') ?: 'loc'.count($out);
                $out[] = ['key' => $key, 'label' => trim($m[1]), 'max' => max(1, (int) $m[2])];
            }
        }
        if (! $out && $kind === 'vehicle') {
            $out[] = ['key' => 'body', 'label' => 'Body', 'max' => 50];
        }

        return $out;
    }
}
