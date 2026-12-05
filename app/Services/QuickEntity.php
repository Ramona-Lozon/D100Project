<?php

namespace App\Services;

use App\Game\Vdsg;
use App\Models\Character;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Quick NPCs, mounts, pets, beasts of burden and vehicles, made without the character builder.
 * Used from the party dashboard and the encounter builder.
 */
class QuickEntity
{
    public static function rules(array $kinds): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', Rule::in($kinds)],
            'concept' => ['nullable', 'string', 'max:255'],
            'abilities' => ['nullable', 'array'],
            'abilities.*' => ['integer', 'min:0', 'max:20'],
            'hp' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'locations' => ['nullable', 'string', 'max:500'],
            'ap' => ['nullable', 'integer', 'min:0', 'max:30'],
            'skill_bonus' => ['nullable', 'array'],
            'skill_bonus.*' => ['integer', 'min:-100', 'max:200'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'cr' => ['nullable', 'string', 'max:20'],
            'xp_value' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ];
    }

    /**
     * Locations can be typed as "Body:40, Engine:20" (or "Shell:30/2" with natural soak) for vehicles
     * and odd anatomies; leave them blank for the standard six hit locations at the given HP each.
     */
    public static function make(array $data, int $ownerId, ?int $partyId = null, array $npcData = []): Character
    {
        $abilities = [];
        foreach (array_keys(Vdsg::ABILITIES) as $a) {
            $abilities[$a] = (int) ($data['abilities'][$a] ?? 5);
        }
        $locations = self::parseLocations($data['locations'] ?? '', $data['kind']);
        if (! $locations && isset($data['hp'])) {
            $locations = array_map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'max' => $data['hp']], Vdsg::HIT_LOCATIONS, array_keys(Vdsg::HIT_LOCATIONS));
        }
        $character = new Character([
            'name' => $data['name'],
            'kind' => $data['kind'],
            'party_id' => $partyId,
            'active' => true,
            'concept' => $data['concept'] ?? null,
            'phenotype_key' => $data['kind'],
            'base_abilities' => $abilities,
            'tag_skills' => [],
            'skill_bonus' => array_filter($data['skill_bonus'] ?? []),
            'hit_locations' => $locations ?: null,
            'notes' => $data['notes'] ?? null,
            'cr' => $data['cr'] ?? null,
            'xp_value' => $data['xp_value'] ?? null,
            'npc_data' => $npcData ?: null,
        ]);
        $character->user_id = $ownerId;
        Vdsg::recalculate($character);
        $character->ap_max = $data['ap'] ?? ($data['kind'] === 'vehicle' ? 0 : Vdsg::BASE_AP);
        $character->normaliseHp(heal: true);
        $character->save();

        return $character;
    }

    public static function parseLocations(string $text, string $kind): array
    {
        $out = [];
        foreach (preg_split('/[,\n]+/', $text) as $part) {
            if (preg_match('/^\s*([^:]+?)\s*:\s*(\d+)\s*(?:\/\s*(\d+))?\s*$/', $part, $m)) {
                $key = Str::slug($m[1], '_') ?: 'loc'.count($out);
                $out[] = ['key' => $key, 'label' => trim($m[1]), 'max' => max(1, (int) $m[2]), 'soak' => (int) ($m[3] ?? 0)];
            }
        }
        if (! $out && $kind === 'vehicle') {
            $out[] = ['key' => 'body', 'label' => 'Body', 'max' => 50, 'soak' => 0];
        }

        return $out;
    }
}
