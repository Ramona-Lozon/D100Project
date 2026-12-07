<?php

namespace App\Services;

use App\Game\CharacterState;
use App\Game\Vdsg;
use App\Models\Character;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\ItemTransfer;
use App\Models\Party;
use App\Models\StatBlock;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The Overseer's encounter builder: draft an encounter, fill it with NPCs, then start it with a party. */
class EncounterBuilder
{
    public function __construct(private Loot $loot, private StatBlockAttacks $attacks) {}

    /**
     * Make an NPC from a Handbook stat block: abilities, hit locations with natural soak, skills
     * (as bonuses on top of the abilities), AP, CR/XP, defense dice and the rest of the text as notes.
     * Their loot is rolled and becomes their inventory (worn gear is equipped).
     */
    public function npcFromStatBlock(StatBlock $block, User $gm, ?string $name = null): Character
    {
        $data = $block->data;
        $abilities = [];
        foreach (array_keys(Vdsg::ABILITIES) as $a) {
            $abilities[$a] = (int) ($data['abilities'][$a] ?? 5);
        }
        $locations = [];
        foreach ($data['hit_locations'] ?? [] as $loc) {
            $locations[] = ['key' => Str::slug($loc['label'], '_') ?: 'loc'.count($locations), 'label' => $loc['label'], 'max' => max(1, (int) $loc['hp']), 'soak' => (int) ($loc['soak'] ?? 0)];
        }
        if (! $locations && preg_match('/\d+/', (string) ($data['hit_points'] ?? ''), $m)) {
            $locations[] = ['key' => 'body', 'label' => 'Body', 'max' => (int) $m[0], 'soak' => 0];
        }
        [$cr, $xp] = self::parseCr($block->cr);

        $npc = new Character([
            'name' => $name ?: $block->name,
            'kind' => Character::NPC,
            'active' => true,
            'concept' => trim(($block->type ?? '').(! empty($data['size']) ? " · {$data['size']}" : '')) ?: null,
            'phenotype_key' => 'npc',
            'base_abilities' => $abilities,
            'tag_skills' => [],
            'hit_locations' => $locations ?: null,
            'cr' => $cr,
            'xp_value' => $xp,
            'npc_data' => [
                'stat_block_id' => $block->id,
                'source' => $block->name,
                'size' => $data['size'] ?? null,
                'movement' => $data['movement'] ?? null,
                'defense' => $data['defense'] ?? null,
            ],
            'notes' => self::notes($data),
        ]);
        $npc->user_id = $gm->id;
        Vdsg::recalculate($npc);
        // listed skill percentages become bonuses on top of what the abilities give
        $bonus = [];
        $table = collect(Vdsg::skillTable($npc))->keyBy('name');
        foreach ($data['skills'] ?? [] as $skill => $pct) {
            $name = CharacterBuilder::normaliseSkill($skill);
            if ($name && isset($table[$name]) && $pct - $table[$name]['total'] !== 0) {
                $bonus[$name] = $pct - $table[$name]['total'];
            }
        }
        $npc->skill_bonus = $bonus;
        $npc->ap_max = preg_match('/\d+/', (string) ($data['ap'] ?? ''), $m) ? (int) $m[0] : Vdsg::BASE_AP;
        $npc->normaliseHp(heal: true);
        $npc->save();
        // loot first, so weapons they carry are equipped from it rather than added twice
        $this->loot->give($npc, $data['loot'] ?? null);
        $this->attacks->equip($npc, $data['attacks'] ?? null);

        return $npc;
    }

    /** Roll a stat block NPC's loot (again) into their inventory. */
    public function rollLoot(Character $npc): string
    {
        $block = StatBlock::find($npc->npc_data['stat_block_id'] ?? null);
        if (! $block || empty($block->data['loot'])) {
            throw ValidationException::withMessages(['loot' => "{$npc->name} has no loot listed in its stat block."]);
        }

        return $this->loot->give($npc, $block->data['loot']);
    }

    /** "3 CR (150xp)", "1/2CR (25xp)" → ["3", 150], ["1/2", 25]. */
    public static function parseCr(?string $text): array
    {
        $cr = preg_match('/([\d\/.]+)\s*CR/i', (string) $text, $m) ? $m[1] : null;
        $xp = preg_match('/([\d,]+)\s*xp/i', (string) $text, $m) ? (int) str_replace(',', '', $m[1]) : null;

        return [$cr, $xp];
    }

    private static function notes(array $data): ?string
    {
        $parts = array_filter([
            ! empty($data['movement']) ? "Movement: {$data['movement']}" : null,
            ! empty($data['defense']) ? "Defense dice: {$data['defense']}" : null,
            ! empty($data['traits']) ? "Traits, perks & abilities:\n{$data['traits']}" : null,
            ! empty($data['attacks']) ? "Attacks:\n{$data['attacks']}" : null,
            ! empty($data['loot']) ? "Loot: {$data['loot']}" : null,
        ]);

        return $parts ? implode("\n\n", $parts) : null;
    }

    /** Add NPCs from a stat block, numbering them when there's more than one ("Raider 1", "Raider 2"). */
    public function addFromStatBlock(Encounter $encounter, StatBlock $block, User $gm, int $quantity, string $team): array
    {
        return DB::transaction(function () use ($encounter, $block, $gm, $quantity, $team) {
            $added = [];
            $existing = $encounter->combatants()->whereHas('character', fn ($q) => $q->where('npc_data->stat_block_id', $block->id))->count();
            for ($i = 1; $i <= $quantity; $i++) {
                $n = $existing + $i;
                $name = $quantity > 1 || $existing ? "{$block->name} {$n}" : $block->name;
                $added[] = $this->addCharacter($encounter, $this->npcFromStatBlock($block, $gm, $name), $team);
            }

            return $added;
        });
    }

    public function addCharacter(Encounter $encounter, Character $character, string $team): Combatant
    {
        return $encounter->combatants()->firstOrCreate(
            ['character_id' => $character->id],
            ['team' => $team, 'sort' => (int) $encounter->combatants()->max('sort') + 1],
        );
    }

    /** Copy an NPC (stats, gear, effects) for another of the same. */
    public function duplicate(Combatant $combatant): Combatant
    {
        return DB::transaction(function () use ($combatant) {
            $original = $combatant->character;
            $copy = $original->replicate(['party_id']);
            $copy->name = self::nextName($combatant->encounter, $original->name);
            $copy->save();
            foreach ($original->items as $item) {
                $copy->items()->create($item->only(['item_id', 'name', 'category', 'quantity', 'equipped', 'held', 'condition', 'notes', 'data']));
            }
            foreach ($original->statusEffects as $effect) {
                $copy->statusEffects()->create($effect->only(['key', 'name', 'positive', 'die_size', 'die_value', 'ticks', 'location', 'notes', 'applied_by']));
            }

            return $this->addCharacter($combatant->encounter, $copy, $combatant->team);
        });
    }

    private static function nextName(Encounter $encounter, string $name): string
    {
        $base = preg_replace('/\s+\d+$/', '', $name);
        $names = $encounter->combatants()->with('character:id,name')->get()->pluck('character.name');
        $n = 2;
        while ($names->contains("{$base} {$n}")) {
            $n++;
        }

        return "{$base} {$n}";
    }

    /**
     * XP for defeating each team: the XP value of everyone on it.
     *
     * @return array<string, array{count:int, xp:int}>
     */
    public static function teamXp(Encounter $encounter): array
    {
        $teams = [];
        foreach ($encounter->combatants()->with('character:id,xp_value')->get() as $c) {
            $teams[$c->team] ??= ['count' => 0, 'xp' => 0];
            $teams[$c->team]['count']++;
            $teams[$c->team]['xp'] += (int) $c->character->xp_value;
        }

        return $teams;
    }

    /**
     * Start a drafted encounter: pick the party and who from it takes part. Turn based mode starts
     * with alternating initiative, players picking first.
     *
     * @param  array<int, array{character_id:int, team:string}>  $members
     */
    public function start(Encounter $encounter, Party $party, array $members, string $initiative, User $gm): Encounter
    {
        if (! $encounter->isDraft()) {
            throw ValidationException::withMessages(['encounter' => 'This encounter has already started.']);
        }
        if (! $members && ! $encounter->combatants()->exists()) {
            throw ValidationException::withMessages(['members' => 'Pick who takes part.']);
        }

        return DB::transaction(function () use ($encounter, $party, $members, $initiative) {
            $ids = $party->characters()->pluck('id');
            foreach ($members as $m) {
                if (! $ids->contains($m['character_id'])) {
                    throw ValidationException::withMessages(['members' => 'Only characters in the party can join.']);
                }
                $joined = $this->addCharacter($encounter, Character::findOrFail($m['character_id']), $m['team']);
                if ($joined->wasRecentlyCreated) {
                    $joined->update(['planned' => false]); // picked when starting, not part of the plan
                }
            }
            $encounter->update([
                'party_id' => $party->id,
                'status' => 'active',
                'initiative' => $initiative,
                'round' => 1,
                'next_side' => $initiative === 'alternating' ? 'players' : null,
                'current_combatant_id' => null,
            ]);
            $encounter->combatants()->update(['acted' => false, 'bonus_used' => 0, 'reactions_used' => 0]);
            // how everyone is at the start, so the encounter can be restarted
            $encounter->combatants()->with('character')->get()->each->snapshot();

            return $encounter;
        });
    }

    /**
     * Put a started encounter back into "Ready to run": the Overseer's NPCs go back to how they were when
     * it started, players' characters are left exactly as they are, and everyone who joined at the start
     * or mid-fight is taken out again. The log and attacks are cleared and the party is unset.
     *
     * @return string[] names of NPCs that couldn't be put back (they joined before snapshots existed)
     */
    public function reset(Encounter $encounter): array
    {
        if ($encounter->isDraft()) {
            throw ValidationException::withMessages(['encounter' => 'This encounter hasn\'t started yet.']);
        }

        return DB::transaction(function () use ($encounter) {
            $missing = [];
            $combatants = $encounter->combatants()->with('character')->get();
            foreach ($combatants as $c) {
                $npc = $c->character;
                if ($npc->user_id !== $encounter->gm_id) {
                    continue; // a player's character: never touched
                }
                if ($c->start_state) {
                    // item mail the NPC sent or got during the fight: the restore already puts the items back
                    ItemTransfer::where('status', ItemTransfer::PENDING)->where('created_at', '>=', Carbon::parse($c->start_state['taken_at'] ?? 'now'))
                        ->where(fn ($q) => $q->where('from_character_id', $npc->id)->orWhere('to_character_id', $npc->id))
                        ->update(['status' => ItemTransfer::CANCELLED]);
                    CharacterState::restore($npc, $c->start_state);
                } elseif (($npc->npc_data['made_for_encounter'] ?? null) === $encounter->id) {
                    $npc->statusEffects()->delete();
                    $npc->normaliseHp(heal: true);
                    $npc->save();
                } else {
                    $missing[] = $npc->name;
                }
            }

            $encounter->update(['current_combatant_id' => null]);
            $encounter->combatants()->update(['riding_id' => null]);
            $encounter->attacks()->delete();
            $encounter->actions()->delete();
            $encounter->groundItems()->delete(); // the restores above put dropped things back
            $encounter->contests()->delete();
            $encounter->combatants()->where('planned', false)->delete();
            $encounter->combatants()->update(['acted' => false, 'bonus_used' => 0, 'reactions_used' => 0, 'start_state' => null,
                'ap_spent' => 0, 'ap_adjust' => 0, 'move_walk' => 0, 'move_run' => 0, 'move_shared' => 0, 'held_ap' => null, 'held_request' => false, 'prep' => null]);
            $encounter->update(['status' => Encounter::DRAFT, 'party_id' => null, 'round' => 1, 'next_side' => null, 'surprise_team' => null, 'interrupted_id' => null, 'xp_awarded' => null]);

            return $missing;
        });
    }
}
