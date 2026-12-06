<?php

namespace App\Models;

use App\Game\Vdsg;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'kind', 'party_id', 'active', 'hit_locations', 'cr', 'xp_value', 'npc_data',
    'name', 'concept', 'backstory', 'phenotype_key', 'subtype_key', 'origin_id', 'origin_tag_skill',
    'base_abilities', 'ability_bonus_choice', 'tag_skills', 'traits', 'perks', 'mutations',
    'level', 'xp', 'skill_points', 'perk_points', 'starting_perks', 'favourite_perks', 'caps', 'rads', 'fatigue', 'special_dice', 'hp_current', 'skill_ranks', 'skill_bonus', 'notes',
])]
class Character extends Model
{
    protected function casts(): array
    {
        return [
            'base_abilities' => 'array',
            'abilities' => 'array',
            'ability_max' => 'array',
            'tag_skills' => 'array',
            'traits' => 'array',
            'perks' => 'array',
            'starting_perks' => 'array',
            'favourite_perks' => 'array',
            'skill_points' => 'integer',
            'perk_points' => 'integer',
            'mutations' => 'array',
            'hp_current' => 'array',
            'skill_ranks' => 'array',
            'skill_bonus' => 'array',
            'hit_locations' => 'array',
            'active' => 'boolean',
            'npc_data' => 'array',
            'xp_value' => 'integer',
            'behemoth' => 'boolean',
            'growth' => 'integer',
            'growth_rads_checked' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function origin(): BelongsTo
    {
        return $this->belongsTo(Origin::class);
    }

    /** A player character: made with "+ New character" (by a player or the Overseer), levels up. */
    public const PC = 'pc';

    /** A non-player character: from the compendium / encounter builder, or a quick NPC. */
    public const NPC = 'npc';

    /** Everything a character row can be. Mounts, pets and beasts of burden are characters too. */
    public const KINDS = [
        self::PC => 'Player character',
        self::NPC => 'NPC',
        'mount' => 'Mount',
        'pet' => 'Pet',
        'beast' => 'Beast of burden',
        'vehicle' => 'Vehicle',
    ];

    /** Kinds that can be ridden or driven. */
    public const RIDEABLE = ['mount', 'beast', 'vehicle'];

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function statusEffects(): HasMany
    {
        return $this->hasMany(StatusEffect::class)->orderBy('positive')->orderBy('name');
    }

    /** Rads absorbed per Continued Growth check. */
    public const GROWTH_RADS = 1000;

    public function hasContinuedGrowth(): bool
    {
        return ! empty($this->subtypeData()['growth']) && ! $this->behemoth;
    }

    /** Continued Growth checks owed for absorbed radiation (one per 1000 rads not yet checked). */
    public function growthChecksDue(): int
    {
        return $this->hasContinuedGrowth() ? max(0, intdiv((int) $this->rads, self::GROWTH_RADS) - $this->growth_rads_checked) : 0;
    }

    /** Characters made with "+ New character" (not NPCs, pets, mounts, beasts or vehicles). */
    #[Scope]
    protected function playerCharacters(Builder $query): void
    {
        $query->where('kind', self::PC);
    }

    public function isPlayerCharacter(): bool
    {
        return $this->kind === self::PC;
    }

    public function isNpc(): bool
    {
        return $this->kind === self::NPC;
    }

    public function isVehicle(): bool
    {
        return $this->kind === 'vehicle';
    }

    public function items(): HasMany
    {
        return $this->hasMany(CharacterItem::class)->orderBy('category')->orderBy('name');
    }

    public function incomingTransfers(): HasMany
    {
        return $this->hasMany(ItemTransfer::class, 'to_character_id');
    }

    public function outgoingTransfers(): HasMany
    {
        return $this->hasMany(ItemTransfer::class, 'from_character_id');
    }

    private ?Phenotype $phenotypeCache = null;

    public function phenotype(): ?Phenotype
    {
        if (! $this->phenotypeCache || $this->phenotypeCache->key !== $this->phenotype_key) {
            $this->phenotypeCache = Phenotype::where('key', $this->phenotype_key)->first();
        }

        return $this->phenotypeCache;
    }

    public function phenotypeData(): array
    {
        return $this->phenotype()?->toArray() ?? [];
    }

    public function subtypeData(): array
    {
        return $this->phenotype()?->subtype($this->subtype_key) ?? [];
    }

    /** Tag skills including the origin's bonus tag skill. */
    public function allTagSkills(): array
    {
        return array_values(array_unique(array_filter([...($this->tag_skills ?? []), $this->origin_tag_skill])));
    }

    public function hpMax(): int
    {
        return Vdsg::hpMaxPerLocation($this);
    }

    /**
     * Hit locations with their maximum HP: the standard six for built characters, or the custom
     * anatomy stored on quick NPCs, creatures and vehicles.
     *
     * @return array<string, array{key:string,label:string,max:int}>
     */
    public function locations(): array
    {
        if ($this->hit_locations) {
            $out = [];
            foreach ($this->hit_locations as $loc) {
                // soak: natural armour (hide, chitin, plating) from a stat block
                $out[$loc['key']] = ['key' => $loc['key'], 'label' => $loc['label'], 'max' => max(1, (int) $loc['max']), 'soak' => (int) ($loc['soak'] ?? 0)];
            }

            return $out;
        }
        $max = $this->hpMax();

        $out = [];
        foreach (Vdsg::HIT_LOCATIONS as $key => $label) {
            $out[$key] = ['key' => $key, 'label' => $label, 'max' => $max, 'soak' => 0];
        }

        return $out;
    }

    /** True when this character uses the standard humanoid hit locations (and the d10 hit location chart). */
    public function hasStandardAnatomy(): bool
    {
        return empty($this->hit_locations);
    }

    /** Fill any missing hit locations with full HP, and clamp to the current maximum. */
    public function normaliseHp(bool $heal = false): void
    {
        $hp = $this->hp_current ?? [];
        $fresh = [];
        foreach ($this->locations() as $key => $loc) {
            $fresh[$key] = $heal || ! isset($hp[$key]) ? $loc['max'] : max(0, min((int) $hp[$key], $loc['max']));
        }
        $this->hp_current = $fresh;
    }
}
