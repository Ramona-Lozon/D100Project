<?php

namespace App\Game;

use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Encounter;
use App\Models\GameTrait;
use App\Models\Mutation;
use App\Models\Perk;

/** Builds the data a character sheet page needs. */
class CharacterSheet
{
    public static function summary(Character $c): array
    {
        $locations = $c->locations();
        $hp = $c->hp_current ?? [];

        return [
            'id' => $c->id,
            'name' => $c->name,
            'kind' => $c->kind,
            'kind_label' => Character::KINDS[$c->kind] ?? $c->kind,
            'party_id' => $c->party_id,
            'active' => (bool) $c->active,
            'concept' => $c->concept,
            'owner' => $c->user?->name,
            'user_id' => $c->user_id,
            'phenotype' => $c->phenotype()?->name,
            'subtype' => $c->subtypeData()['name'] ?? null,
            'origin' => $c->origin?->name,
            'level' => $c->level,
            'hp_max' => $c->hasStandardAnatomy() ? $c->hpMax() : max(array_column($locations, 'max') ?: [0]),
            'hp_total' => array_sum(array_map(fn ($k) => (int) ($hp[$k] ?? $locations[$k]['max']), array_keys($locations))),
            'hp_total_max' => array_sum(array_column($locations, 'max')),
            'crippled' => array_keys(array_filter($hp, fn ($v) => (int) $v <= 0)),
            'caps' => $c->caps,
            'rads' => $c->rads,
        ];
    }

    /** Summary plus what a party dashboard or turn based mode card shows. */
    public static function card(Character $c): array
    {
        $items = $c->items()->with('item')->get();
        $locations = $c->locations();

        return [
            ...self::summary($c),
            'ap_max' => $c->ap_max,
            'abilities' => $c->abilities,
            'luck' => (int) ($c->abilities['L'] ?? 5),
            'hit_locations' => array_values(array_map(fn ($l) => [...$l, 'current' => (int) ($c->hp_current[$l['key']] ?? $l['max'])], $locations)),
            'effects' => self::effects($c),
            'weapons' => $items->filter(fn ($i) => $i->equipped && Equipment::isWeapon($i))->map(fn ($i) => self::weapon($i))->values(),
            'slots' => Equipment::weaponSlots($c, $items),
            // natural weapons (claws, bites) are listed with the weapons, not as things you can hand over
            'items' => $items->reject(fn ($i) => $i->isNatural())->map(fn ($i) => self::item($i))->values(),
        ];
    }

    public static function effects(Character $c): array
    {
        return $c->statusEffects()->get()->map(fn ($e) => [
            'id' => $e->id, 'key' => $e->key, 'name' => $e->name, 'positive' => $e->positive,
            'die_size' => $e->die_size, 'die_value' => $e->die_value, 'ticks' => $e->ticks,
            'location' => $e->location, 'notes' => $e->notes, 'description' => Conditions::describe($e->key),
        ])->all();
    }

    /** An inventory row with what the UI needs for tooltips, equipping and attacks. */
    public static function item(CharacterItem $i): array
    {
        $data = $i->stats();
        unset($data['natural'], $data['skill']);

        return [
            'id' => $i->id,
            'item_id' => $i->item_id,
            'character_id' => $i->character_id,
            'name' => $i->name,
            'category' => $i->category,
            'section' => $i->item?->section,
            'quantity' => $i->quantity,
            'equipped' => $i->equipped,
            'notes' => $i->notes,
            'condition' => $i->condition,
            'equippable' => Equipment::isWeapon($i) || Equipment::isWearable($i),
            'is_weapon' => Equipment::isWeapon($i),
            'natural' => $i->isNatural(),
            'details' => array_filter($data, fn ($v, $k) => $v !== null && $v !== '' && $v !== '-' && ! str_starts_with($k, 'craft'), ARRAY_FILTER_USE_BOTH),
        ];
    }

    public static function weapon(CharacterItem $i): array
    {
        $data = $i->stats();
        $section = $i->item?->section;
        // a stat block attack says which skill it uses; otherwise go by the catalogue section
        $skill = $data['skill'] ?? match ($section) {
            'Integrated', null => 'Unarmed',
            default => $section,
        };

        return [
            ...self::item($i),
            'skill' => $skill,
            'damage' => self::damageExpression($data['damage'] ?? ''),
            'damage_text' => $data['damage'] ?? null,
            'ap' => $data['action point cost'] ?? null,
        ];
    }

    /** "1d6e/1d6b" → "1d6" (first mode), "2d10b" → "2d10". */
    public static function damageExpression(string $text): string
    {
        // first damage mode only: "1d6e/1d6b" and "2d10b (10ga) 1d6e (flare)" both list two modes
        if (preg_match('/(\d*d\d+)[a-z]*(\s*\+\s*\d+(?!\s*d))?/i', $text, $m)) {
            return strtolower($m[1]).(isset($m[2]) ? '+'.trim(ltrim(trim($m[2]), '+')) : '');
        }

        return '1d4';
    }

    public static function full(Character $c): array
    {
        $abilities = [];
        foreach (Vdsg::ABILITIES as $key => $name) {
            $score = (int) ($c->abilities[$key] ?? 1);
            $abilities[] = [
                'key' => $key,
                'name' => $name,
                'score' => $score,
                'base' => (int) ($c->base_abilities[$key] ?? 1),
                'max' => (int) ($c->ability_max[$key] ?? Vdsg::DEFAULT_MAX),
                'die' => Vdsg::abilityDie($score),
                'bonus' => Vdsg::abilityBonus($score),
                'check' => Vdsg::checkPercent($score),
            ];
        }
        $items = $c->items()->with('item')->get();
        $locations = [];
        foreach ($c->locations() as $key => $loc) {
            $armour = Equipment::armourAt($c, $key, $items)[0] ?? null;
            $locations[] = [
                ...$loc,
                'current' => (int) ($c->hp_current[$key] ?? $loc['max']),
                'armour' => $armour ? ['name' => $armour['item']->name, 'soak' => $armour['soak'], 'hp' => $armour['hp'], 'hp_max' => $armour['hp_max'], 'item_id' => $armour['item']->id] : null,
            ];
        }
        $int = (int) ($c->abilities['I'] ?? 1);
        $phenotype = $c->phenotype();

        return [
            ...self::summary($c),
            'backstory' => $c->backstory,
            'notes' => $c->notes,
            'xp' => $c->xp,
            'xp_next' => Vdsg::xpForNextLevel($c->level),
            'xp_level' => Vdsg::xpLevel($c->level, $c->xp),
            'levels_up' => $c->kind === 'character',
            'skill_points' => $c->skill_points,
            'perk_points' => $c->perk_points,
            'starting_perks' => $c->starting_perks ?? [],
            'favourite_perks' => $c->favourite_perks ?? [],
            'rank_cost' => Vdsg::RANK_COST,
            'rank_bonus' => Vdsg::RANK_BONUS,
            'level_perk' => Vdsg::grantsPerk($c->level + 1),
            'rads' => $c->rads,
            'fatigue' => $c->fatigue,
            'special_dice' => $c->special_dice,
            'ap_max' => $c->ap_max,
            'abilities' => $abilities,
            'hit_locations' => $locations,
            'skills' => Vdsg::skillTable($c),
            'skill_ranks' => (object) ($c->skill_ranks ?? []),
            'skill_bonus' => (object) ($c->skill_bonus ?? []),
            'tag_skills' => $c->allTagSkills(),
            'knowledge' => array_map(fn ($k) => [...$k, 'total' => Vdsg::checkPercent($int)], $c->origin?->knowledge ?? []),
            'phenotype_detail' => $phenotype ? [
                'key' => $phenotype->key,
                'name' => $phenotype->name,
                'size' => $phenotype->size,
                'speed' => $phenotype->speed,
                'unarmed' => $phenotype->unarmed,
                'features' => $phenotype->features ?? [],
            ] : null,
            'subtype_detail' => $c->subtypeData() ?: null,
            'cr' => $c->cr,
            'xp_value' => $c->xp_value,
            'npc_data' => $c->npc_data,
            // drafts in the encounter builder this character is part of (for the "back to builder" link)
            'builder' => Encounter::where('status', Encounter::DRAFT)
                ->whereHas('combatants', fn ($q) => $q->where('character_id', $c->id))->get(['id', 'name'])->toArray(),
            'growth' => ['amount' => $c->growth, 'due' => $c->growthChecksDue(), 'active' => $c->hasContinuedGrowth(), 'behemoth' => $c->behemoth, 'per' => Character::GROWTH_RADS],
            'origin_detail' => $c->origin ? [
                'id' => $c->origin->id,
                'name' => $c->origin->name,
                'description' => $c->origin->description,
                'feature' => $c->origin->feature,
                'tag' => $c->origin_tag_skill,
            ] : null,
            'traits' => GameTrait::whereIn('id', $c->traits ?? [])->get(['id', 'name', 'description']),
            'perks' => Perk::whereIn('id', $c->perks ?? [])->orderBy('level')->orderBy('name')
                ->get(['id', 'name', 'tree', 'level', 'ability_requirement', 'skill_requirement', 'misc_requirement', 'description']),
            'mutations' => Mutation::whereIn('id', $c->mutations ?? [])->get(['id', 'name', 'effects']),
            // natural weapons (claws, bites) are listed with the weapons, not as things you can hand over
            'items' => $items->reject(fn ($i) => $i->isNatural())->map(fn ($i) => self::item($i))->values(),
            'weapons' => $items->filter(fn ($i) => $i->equipped && Equipment::isWeapon($i))->map(fn ($i) => self::weapon($i))->values(),
            'slots' => Equipment::weaponSlots($c, $items),
            'defense' => Equipment::defenseOptions($c),
            'effects' => self::effects($c),
            'party' => $c->party ? ['id' => $c->party->id, 'name' => $c->party->name] : null,
        ];
    }
}
