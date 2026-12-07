<?php

namespace App\Services;

use App\Game\Vdsg;
use App\Models\Character;
use App\Models\GameTrait;
use App\Models\Mutation;
use App\Models\Origin;
use App\Models\Perk;
use App\Models\Phenotype;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Validates the character builder's choices against the VDSG rules and creates the character.
 */
class CharacterBuilder
{
    /** Skill names used in the Origins tab that differ from the Rules tab skill list. */
    public const SKILL_ALIASES = [
        'sneak' => 'Stealth',
        'observance' => 'Search',
        'hand guns' => 'Handguns',
        'handgun' => 'Handguns',
        'long gun' => 'Long Guns',
        'long rifle' => 'Long Guns',
        'big gun' => 'Big Guns',
        'lockpicking' => 'Lockpick',
        'pursuasion' => 'Persuasion',
        'slight of hand' => 'Sleight of Hand',
    ];

    public function __construct(private StartingItems $startingItems, private ItemTransferService $items) {}

    /** Map an origin's tag skill text to a real skill name, or null if there is no such skill (e.g. "Barter"). */
    public static function normaliseSkill(string $name): ?string
    {
        $key = strtolower(trim($name));
        $key = self::SKILL_ALIASES[$key] ?? $key;
        static $skills = null;
        $skills ??= Skill::pluck('name')->all();
        foreach ($skills as $s) {
            if (strtolower($s) === strtolower($key)) {
                return $s;
            }
        }

        return null;
    }

    /** @return string[] the valid skills an origin offers as its bonus tag */
    public static function originTagOptions(Origin $origin): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($s) => self::normaliseSkill($s), $origin->tag_skills ?? []
        ))));
    }

    public function create(User $user, array $input): Character
    {
        $phenotype = Phenotype::where('key', $input['phenotype_key'] ?? null)->first();
        $errors = [];
        if (! $phenotype) {
            throw ValidationException::withMessages(['phenotype_key' => 'Choose a phenotype.']);
        }

        // subtype
        $subtype = null;
        if (! empty($phenotype->subtypes)) {
            $subtype = $phenotype->subtype($input['subtype_key'] ?? null);
            if (! $subtype) {
                $errors['subtype_key'] = "Choose a {$phenotype->name} subtype.";
            }
        }

        // abilities
        $base = [];
        foreach (array_keys(Vdsg::ABILITIES) as $a) {
            $v = (int) ($input['base_abilities'][$a] ?? 0);
            if ($v < 1 || $v > 10) {
                $errors["base_abilities.$a"] = Vdsg::ABILITIES[$a].' must be between 1 and 10.';
            }
            $base[$a] = $v;
        }
        $spent = Vdsg::pointCost($base);
        if ($spent > Vdsg::POINT_BUDGET) {
            $errors['base_abilities'] = "You spent {$spent} points; the limit is ".Vdsg::POINT_BUDGET.'.';
        }
        $bonusChoice = null;
        if (! empty($subtype['choose_ability_bonus'])) {
            $bonusChoice = $input['ability_bonus_choice'] ?? null;
            if (! isset(Vdsg::ABILITIES[$bonusChoice])) {
                $errors['ability_bonus_choice'] = 'Choose which ability gets your +1.';
            }
        }

        // traits
        $traitIds = array_values(array_unique(array_map('intval', $input['traits'] ?? [])));
        if (count($traitIds) > Vdsg::MAX_TRAITS) {
            $errors['traits'] = 'You can take up to '.Vdsg::MAX_TRAITS.' traits.';
        } elseif (GameTrait::whereIn('id', $traitIds)->count() !== count($traitIds)) {
            $errors['traits'] = 'One of those traits does not exist.';
        }

        // origin & tag skills
        $origin = Origin::find($input['origin_id'] ?? null);
        $originTag = null;
        if (! $origin) {
            $errors['origin_id'] = 'Choose an origin.';
        } else {
            $options = self::originTagOptions($origin);
            $originTag = $input['origin_tag_skill'] ?? null;
            if ($options && ! in_array($originTag, $options, true)) {
                $errors['origin_tag_skill'] = 'Choose your origin\'s bonus tag skill.';
            }
        }
        $tagCount = Vdsg::BASE_TAG_SKILLS + (int) ($subtype['extra_tag_skills'] ?? 0);
        $tags = array_values(array_unique(array_filter($input['tag_skills'] ?? [])));
        $validSkills = Skill::pluck('name')->all();
        if (count($tags) !== $tagCount) {
            $errors['tag_skills'] = "Choose exactly {$tagCount} tag skills.";
        } elseif (array_diff($tags, $validSkills)) {
            $errors['tag_skills'] = 'One of those tag skills does not exist.';
        } elseif ($originTag && in_array($originTag, $tags, true)) {
            $errors['tag_skills'] = "{$originTag} is already tagged by your origin. Pick a different skill.";
        }

        // Courser combat skill bonus
        $skillBonus = [];
        if (($subtype['key'] ?? null) === 'courser') {
            $combat = Skill::where('category', 'combat')->pluck('name')->all();
            $pick = $input['courser_skill'] ?? null;
            if (! in_array($pick, $combat, true)) {
                $errors['courser_skill'] = 'Choose the combat skill for Combat Training.';
            } else {
                $skillBonus[$pick] = 15;
            }
        }

        // mutations
        $mutationIds = array_values(array_unique(array_map('intval', $input['mutations'] ?? [])));
        $maxMutations = match ($subtype['key'] ?? null) {
            'mildly_mutated' => 2,
            'mutant' => 5,
            default => 0,
        };
        if (count($mutationIds) > $maxMutations) {
            $errors['mutations'] = $maxMutations ? "You can have up to {$maxMutations} mutations." : 'Your phenotype does not start with mutations.';
        } elseif (Mutation::whereIn('id', $mutationIds)->count() !== count($mutationIds)) {
            $errors['mutations'] = 'One of those mutations does not exist.';
        }

        // perks (Genetically Pure bonus perk; Coursers get Targeting Computer)
        $perkIds = array_values(array_unique(array_map('intval', $input['perks'] ?? [])));
        if (empty($subtype['bonus_perk']) && $perkIds) {
            $errors['perks'] = 'Your character does not start with a perk.';
        } elseif (count($perkIds) > 1 || Perk::whereIn('id', $perkIds)->where('level', '<=', 1)->count() !== count($perkIds)) {
            $errors['perks'] = 'Choose one level 1 perk.';
        }
        if (($subtype['key'] ?? null) === 'courser') {
            $tc = Perk::where('name', 'like', 'Targeting Computer%')->value('id');
            if ($tc) {
                $perkIds[] = $tc;
            }
        }

        if (empty(trim($input['name'] ?? ''))) {
            $errors['name'] = 'Give your character a name.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($user, $input, $phenotype, $subtype, $base, $bonusChoice, $traitIds, $origin, $originTag, $tags, $mutationIds, $perkIds, $skillBonus) {
            $character = new Character([
                'kind' => Character::PC,
                'name' => trim($input['name']),
                'concept' => $input['concept'] ?? null,
                'backstory' => $input['backstory'] ?? null,
                'phenotype_key' => $phenotype->key,
                'subtype_key' => $subtype['key'] ?? null,
                'origin_id' => $origin->id,
                'origin_tag_skill' => $originTag,
                'base_abilities' => $base,
                'ability_bonus_choice' => $bonusChoice,
                'tag_skills' => $tags,
                'traits' => $traitIds,
                'perks' => array_values(array_unique($perkIds)),
                'starting_perks' => array_values(array_unique($perkIds)), // kept when reset to level 1
                'mutations' => $mutationIds,
                'skill_ranks' => [],
                'skill_bonus' => $skillBonus,
            ]);
            $character->user()->associate($user);
            Vdsg::recalculate($character);
            $character->normaliseHp(heal: true);

            $start = $this->startingItems->parse($origin->starting_items);
            $character->caps = $start['caps'];
            $character->save();
            foreach ($start['items'] as $row) {
                $this->items->give($character->id, $row['item_id'], $row['name'], $row['category'], $row['quantity'], $row['notes']);
            }

            return $character;
        });
    }
}
