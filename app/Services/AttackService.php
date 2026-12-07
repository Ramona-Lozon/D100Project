<?php

namespace App\Services;

use App\Game\Ammo;
use App\Game\AttackModifiers;
use App\Game\CharacterSheet;
use App\Game\Combat;
use App\Game\Conditions;
use App\Game\Dice;
use App\Game\Equipment;
use App\Game\Hands;
use App\Game\Vdsg;
use App\Game\WeaponModes;
use App\Models\Attack;
use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The attack screen (VDSG Rules tab: Determining an Attack).
 *
 * 1. The attacker's player (or the Overseer) starts an attack from Interact → Attack. It's set up with
 *    their first equipped weapon and tags for everything the app can see: ability die, the target's
 *    defense die, size, status effects on either side.
 * 2. The player and the Overseer both see it and can change the weapon, damage, called shot and tags
 *    (checklist from the Rules tab, or misc dice). Any change clears both "ready" presses.
 * 3. Both press Roll (only the Overseer when she runs the attacker). The d100 and the bonus/penalty dice
 *    are rolled; if it would hit, the target's defense die is rolled (always, unless they can't defend:
 *    paralyzed, incapacitated or downed; criticals can't be defended).
 * 4. On a hit, whoever runs the target sees the incoming damage and effects and confirms it, which applies
 *    it. If they deny it, the Overseer decides: apply it anyway or cancel it.
 */
class AttackService
{
    /** Status words in weapon text → the status effect they inflict on a hit. */
    private const ON_HIT = [
        '/bleed/i' => 'bleeding',
        '/incendiar|burn|flam/i' => 'burning',
        '/knock\s*down/i' => 'prone',
        '/grappl/i' => 'grappled',
        '/\bstun/i' => 'stunned',
        '/poison|venom|toxi/i' => 'poisoned',
        '/blind/i' => 'blinded',
        '/deafen/i' => 'deafened',
        '/paraly/i' => 'paralyzed',
    ];

    /** Damage types, for improvised weapons. */
    public const DAMAGE_TYPES = ['n' => 'Normal', 'b' => 'Ballistic', 'e' => 'Energy', 't' => 'Toxic'];

    public function __construct(private Dice $dice, private Combat $combat, private EncounterService $encounters, private TurnService $turns) {}

    // ------------------------------------------------------------------ who can do what

    public function isOverseer(User $user, Encounter $encounter): bool
    {
        return $encounter->isOverseer($user);
    }

    /** Players set up and roll attacks for characters they run; the Overseer for everyone else. */
    public function runsAttacker(User $user, Attack $attack): bool
    {
        return ! $attack->overseer_only && $attack->attacker->character->user_id === $user->id;
    }

    public function runsTarget(User $user, Attack $attack): bool
    {
        return $attack->target->character->user_id === $user->id && ! $this->isOverseer($user, $attack->encounter);
    }

    public function canSee(User $user, Attack $attack): bool
    {
        if ($this->isOverseer($user, $attack->encounter) || $this->runsAttacker($user, $attack)) {
            return true;
        }

        // the defender only hears about it once it's rolled
        return $attack->status !== Attack::SETUP && $attack->target->character->user_id === $user->id;
    }

    // ------------------------------------------------------------------ 1. start

    public function start(User $user, Encounter $encounter, Combatant $attacker, Combatant $target, ?string $weaponKey = null, ?string $mode = null): Attack
    {
        if (! $encounter->isActive()) {
            throw ValidationException::withMessages(['action' => 'Turn based mode has ended.']);
        }
        if ($attacker->id === $target->id) {
            throw ValidationException::withMessages(['target_id' => "{$attacker->character->name} can't attack themselves."]);
        }
        TurnService::mustBeUp($attacker);
        $overseer = $this->isOverseer($user, $encounter);
        if (! $overseer && $attacker->character->user_id !== $user->id) {
            throw ValidationException::withMessages(['actor_id' => 'Highlight one of your characters first.']);
        }
        // only on your turn, unless it's a reaction (attack of opportunity)
        $outOfTurn = $encounter->current_combatant_id !== $attacker->id;
        if ($outOfTurn && ! $overseer && ! $attacker->hasReaction()) {
            throw ValidationException::withMessages(['actor_id' => "It's not {$attacker->character->name}'s turn, and they have no reaction left for an attack of opportunity."]);
        }

        $open = $encounter->attacks()->where('status', Attack::SETUP)->where('attacker_id', $attacker->id)->where('target_id', $target->id)->first();
        if ($open) {
            if ($weaponKey && (($open->setup['weapon']['key'] ?? null) !== $weaponKey || ($mode && ($open->setup['mode']['key'] ?? null) !== $mode))) {
                $this->change($user, $open, ['op' => 'weapon', 'key' => $weaponKey, 'mode' => $mode]);
            }

            return $open->fresh();
        }

        $attack = new Attack([
            'encounter_id' => $encounter->id,
            'attacker_id' => $attacker->id,
            'target_id' => $target->id,
            'user_id' => $user->id,
            'status' => Attack::SETUP,
            // the Overseer's own characters and NPCs: only she sees the attack screen and rolls
            'overseer_only' => $attacker->side() === 'overseer' || ($overseer && $attacker->character->user_id === $user->id),
            'tags' => [],
            'setup' => ['reaction' => $outOfTurn, 'called' => null, 'effects' => []],
        ]);
        $attack->setRelation('attacker', $attacker)->setRelation('target', $target)->setRelation('encounter', $encounter);
        $options = $this->weapons($attacker);
        $this->useWeapon($attack, collect($options)->firstWhere('key', $weaponKey) ?? collect($options)->first(fn ($o) => empty($o['blocked'])) ?? $options[0], $mode);
        $attack->save();
        $this->encounters->log($encounter, $user, $attacker, $target, 'attack',
            "{$attacker->character->name} lines up an attack on {$target->character->name}".($outOfTurn ? ' (reaction)' : '').'.');

        return $attack;
    }

    // ------------------------------------------------------------------ 2. set up

    /**
     * One change from the attack screen.
     *
     * @param  array{op:string}  $input
     */
    public function change(User $user, Attack $attack, array $input): Attack
    {
        $this->mustEdit($user, $attack);

        return DB::transaction(function () use ($attack, $input) {
            $attack = Attack::whereKey($attack->id)->lockForUpdate()->with('attacker.character', 'target.character', 'encounter')->first();
            if ($attack->status !== Attack::SETUP) {
                throw ValidationException::withMessages(['attack' => 'This attack has already been rolled.']);
            }
            $tags = collect($attack->tags);
            $setup = $attack->setup;
            switch ($input['op'] ?? null) {
                case 'weapon':
                    $option = collect($this->weapons($attack->attacker))->firstWhere('key', $input['key'] ?? null)
                        ?? throw ValidationException::withMessages(['weapon' => 'Pick one of the listed weapons.']);
                    $this->useWeapon($attack, $option, $input['mode'] ?? null);
                    break;
                case 'mode': // swing, charge, throw, burst, run & gun…
                    $option = collect($this->weapons($attack->attacker))->firstWhere('key', $setup['weapon']['key'] ?? null)
                        ?? throw ValidationException::withMessages(['weapon' => 'Pick a weapon first.']);
                    if (! collect($option['modes'])->contains('key', $input['key'] ?? null)) {
                        throw ValidationException::withMessages(['mode' => 'Pick one of the listed ways to use it.']);
                    }
                    $this->useWeapon($attack, $option, $input['key']);
                    break;
                case 'toggle': // tag field: switch a tag on or off; it stays in the field either way
                    $tags = $tags->map(fn ($t) => $t['id'] === ($input['id'] ?? null) ? [...$t, 'on' => ! $t['on']] : $t);
                    $attack->tags = $tags->values()->all();
                    break;
                case 'check': // checklist: tick adds the tag, untick removes it
                    $key = $input['key'] ?? null;
                    if (! isset(AttackModifiers::LIST[$key])) {
                        throw ValidationException::withMessages(['tag' => 'Unknown modifier.']);
                    }
                    $attack->tags = $tags->contains('id', $key)
                        ? $tags->reject(fn ($t) => $t['id'] === $key)->values()->all()
                        : [...$tags, AttackModifiers::tag($key)];
                    break;
                case 'misc': // dice added by hand, with no reason: a "misc" tag
                    $side = in_array($input['side'] ?? null, ['bonus', 'penalty'], true) ? $input['side'] : throw ValidationException::withMessages(['dice' => 'Bonus or penalty?']);
                    $dice = $this->diceList((string) ($input['dice'] ?? ''), 'dice');
                    $attack->tags = [...$tags, ['id' => 'misc_'.uniqid(), 'key' => 'misc', 'label' => 'Misc', 'dice' => $dice, 'side' => $side, 'source' => 'misc', 'on' => true]];
                    break;
                case 'remove': // only hand-added tags can be removed; others are toggled
                    $attack->tags = $tags->reject(fn ($t) => $t['id'] === ($input['id'] ?? null) && $t['source'] === 'misc')->values()->all();
                    break;
                case 'defense': // which of the target's defense dice
                    $option = collect(Equipment::defenseOptions($attack->target->character))->firstWhere('die', $input['die'] ?? null)
                        ?? throw ValidationException::withMessages(['defense' => 'Pick one of the target\'s defense dice.']);
                    $attack->tags = $tags->map(fn ($t) => $t['id'] === 'defense' ? [...$t, 'dice' => $option['die'], 'label' => "Defense: {$option['label']}"] : $t)->values()->all();
                    break;
                case 'called':
                    $loc = $input['location'] ?? null;
                    if ($loc && ! isset($attack->target->character->locations()[$loc])) {
                        throw ValidationException::withMessages(['called' => 'Pick a hit location on the target.']);
                    }
                    $setup['called'] = $loc ?: null;
                    $attack->setup = $setup;
                    $tags = $tags->reject(fn ($t) => $t['id'] === 'called');
                    $attack->tags = $loc ? [...$tags->values(), AttackModifiers::tag('called', 'auto')] : $tags->values()->all();
                    break;
                case 'damage':
                    $setup['damage'] = $this->checkDice((string) ($input['damage'] ?? ''), 'damage');
                    $attack->setup = $setup;
                    break;
                case 'damage_type': // improvised weapons: the attacker says what kind of damage it does
                    $setup['damage_type'] = in_array($input['key'] ?? null, array_keys(self::DAMAGE_TYPES), true) ? $input['key'] : throw ValidationException::withMessages(['damage_type' => 'Pick a damage type.']);
                    $attack->setup = $setup;
                    break;
                case 'effects':
                    $setup['effects'] = array_values(array_intersect(array_keys(Conditions::CATALOGUE), (array) ($input['effects'] ?? [])));
                    $attack->setup = $setup;
                    break;
                default:
                    throw ValidationException::withMessages(['op' => 'Unknown change.']);
            }
            // agreeing means agreeing to this version: any change needs both to press Roll again
            $attack->version++;
            $attack->attacker_ready = false;
            $attack->overseer_ready = false;
            $attack->save();

            return $attack;
        });
    }

    public function cancel(User $user, Attack $attack): void
    {
        $this->mustEdit($user, $attack);
        if ($attack->status !== Attack::SETUP) {
            throw ValidationException::withMessages(['attack' => 'This attack has already been rolled.']);
        }
        $attack->update(['status' => Attack::CANCELLED]);
        $this->encounters->log($attack->encounter, $user, $attack->attacker, $attack->target, 'attack',
            "{$attack->attacker->character->name} called off the attack on {$attack->target->character->name}.");
    }

    // ------------------------------------------------------------------ 3. roll

    /** Press Roll for your side. When everyone needed has pressed it, the attack is rolled. */
    public function ready(User $user, Attack $attack, int $version): Attack
    {
        $overseer = $this->isOverseer($user, $attack->encounter);
        if (! $overseer && ! $this->runsAttacker($user, $attack)) {
            abort(403);
        }

        return DB::transaction(function () use ($user, $attack, $version, $overseer) {
            $attack = Attack::whereKey($attack->id)->lockForUpdate()->with('attacker.character', 'target.character', 'encounter')->first();
            if ($attack->status !== Attack::SETUP) {
                throw ValidationException::withMessages(['attack' => 'This attack has already been rolled.']);
            }
            if ($attack->version !== $version) {
                throw ValidationException::withMessages(['attack' => 'The attack just changed. Check the tags and press Roll again.']);
            }
            $this->mustAfford($attack);
            $overseer ? $attack->overseer_ready = true : $attack->attacker_ready = true;
            if ($attack->overseer_ready && ($attack->overseer_only || $attack->attacker_ready)) {
                $this->roll($user, $attack);
            }
            $attack->save();

            return $attack;
        });
    }

    private function roll(User $user, Attack $attack): void
    {
        $fired = $this->useAmmo($attack);
        $this->rollDice($user, $attack);
        if ($fired) {
            $result = $attack->result;
            $result['notes'] = [...($result['notes'] ?? []), ucfirst($fired).'.'];
            $attack->result = $result;
        }
        $this->afterRoll($user, $attack);
    }

    /**
     * After the roll, hit or miss: a thrown weapon lands on the ground, and firing two guns sets up the
     * second gun's attack.
     */
    private function afterRoll(User $user, Attack $attack): void
    {
        $setup = $attack->setup;
        $mode = $setup['mode'] ?? [];
        if (($setup['reaction'] ?? false)) {
            return;
        }
        $item = $this->weaponItem($attack);
        if (($mode['thrown'] ?? false) && $item) {
            TurnService::dropToGround($attack->encounter, $attack->attacker->character, $item);
            $this->encounters->log($attack->encounter, $user, $attack->attacker, $attack->target, 'action', "{$item->name} lands near {$attack->target->character->name}.");
        }
        if (($mode['dual'] ?? false) && ! ($setup['dual_second'] ?? false) && $item) {
            $off = WeaponModes::otherGun($attack->attacker, $item->fresh());
            if (! $off) {
                return;
            }
            $second = new Attack([
                'encounter_id' => $attack->encounter_id, 'attacker_id' => $attack->attacker_id, 'target_id' => $attack->target_id,
                'user_id' => $user->id, 'status' => Attack::SETUP, 'overseer_only' => $attack->overseer_only, 'tags' => [],
                'setup' => ['reaction' => false, 'called' => null, 'effects' => [], 'dual_second' => true,
                    'dual_free' => Hands::ambidextrous($attack->attacker->character)],
            ]);
            $second->setRelation('attacker', $attack->attacker)->setRelation('target', $attack->target)->setRelation('encounter', $attack->encounter);
            $option = collect($this->weapons($attack->attacker))->firstWhere('key', 'item:'.$off->id);
            $this->useWeapon($second, $option, substr($mode['key'], 5)); // "dual_burst" → "burst"
            $second->save();
            $this->encounters->log($attack->encounter, $user, $attack->attacker, $attack->target, 'attack',
                "{$attack->attacker->character->name} also fires {$off->name} at {$attack->target->character->name}: it's waiting on the attack screen.");
        }
    }

    private function rollDice(User $user, Attack $attack): void
    {
        $setup = $attack->setup;
        $attackerChar = $attack->attacker->character;
        $targetChar = $attack->target->character;
        $on = collect($attack->tags)->where('on', true);
        $sizes = fn (string $side) => $on->where('side', $side)->flatMap(fn ($t) => Equipment::diceList($t['dice']))->values()->all();

        $paid = $this->pay($attack);
        $roll = $this->dice->check((int) $setup['target'], (int) ($attackerChar->abilities['L'] ?? 5), $sizes('bonus'), $sizes('penalty'));
        $cantDefend = self::cantDefend($targetChar);
        $hit = $roll['success'];
        $defense = null;
        $notes = [];
        // the defense die only matters if the attack would hit; it's always rolled (no reaction needed)
        // unless the target can't defend, and a critical hit can't be defended
        $defTag = $on->firstWhere('side', 'defense');
        if ($hit && $defTag && ! $roll['critical'] && ! $cantDefend) {
            $rolled = $this->dice->expression($defTag['dice'])['total'];
            $defense = ['die' => $defTag['dice'], 'label' => $defTag['label'], 'rolled' => $rolled, 'result' => $roll['result'] + $rolled];
            $hit = $defense['result'] <= $roll['target'];
        }
        if ($cantDefend) {
            $notes[] = "{$targetChar->name} is {$cantDefend}: the attack can't be defended.";
        }
        if ($setup['reaction'] ?? false) {
            $attack->attacker->increment('reactions_used');
        }

        if ($paid) {
            array_unshift($notes, $paid);
        }
        $result = ['roll' => $roll, 'defense' => $defense, 'hit' => $hit, 'notes' => $notes, 'rolled_by' => $user->name];
        $type = isset($setup['damage_type']) && str_starts_with((string) ($setup['mode']['key'] ?? ''), 'improvised') ? ' ('.strtolower(self::DAMAGE_TYPES[$setup['damage_type']]).' damage)' : '';
        $who = "{$attackerChar->name} attacks {$targetChar->name} with {$setup['weapon']['label']}{$type}";
        $rollText = "{$roll['result']} vs {$roll['target']}%".($defense ? ", +{$defense['rolled']} defense → {$defense['result']}" : '');
        if (! $hit) {
            $attack->status = Attack::MISSED;
            $attack->result = $result;
            $this->encounters->log($attack->encounter, $user, $attack->attacker, $attack->target, 'attack', "{$who} and misses ({$rollText}).", $result);

            return;
        }

        $location = $setup['called'] ?: Combat::locationFromRoll($roll['d100'], $targetChar);
        // burst fire: one bullet always lands, bullet dice decide the rest (a 6 hits, better with stance/rest)
        $landed = 1;
        $bullets = null;
        if (($setup['bullets'] ?? 1) > 1) {
            $need = 7 - (int) ($setup['bullet_threshold'] ?? 1);
            $rolls = [];
            for ($i = 1; $i < $setup['bullets']; $i++) {
                $rolls[] = $this->dice->die(6);
            }
            $landed += count(array_filter($rolls, fn ($r) => $r >= $need));
            $bullets = ['fired' => $setup['bullets'], 'rolls' => $rolls, 'need' => $need, 'landed' => $landed];
        }
        $labels = $targetChar->locations();
        $hits = [];
        $hp = $targetChar->hp_current;
        foreach (Combat::burstLocations($targetChar, $location, $landed) as $i => $loc) {
            $damage = $this->combat->rollDamage(($i === 0 ? $setup['damage'] : preg_replace('/\+'.preg_quote((string) ($setup['charged'] ?? '#'), '/').'$/', '', $setup['damage'])) ?: '0', (bool) $roll['critical']);
            // each hit is soaked on its own; the preview counts the hits before it
            $preview = Combat::applyDamage($targetChar, $loc, max(0, $damage['total']), true, null, preview: true);
            $targetChar->hp_current = [...($targetChar->hp_current ?? []), $loc => $preview[0]['hp'] ?? 0];
            $hits[] = ['location' => $loc, 'location_label' => $labels[$loc]['label'] ?? $loc, 'damage' => $damage, 'preview' => $preview];
        }
        $targetChar->hp_current = $hp;
        $rads = ! empty($setup['rads']) ? $this->dice->expression($setup['rads'])['total'] : 0;
        $total = array_sum(array_map(fn ($h) => $h['damage']['total'], $hits));
        $result += [
            'location' => $hits[0]['location'],
            'location_label' => $hits[0]['location_label'],
            'damage' => [...$hits[0]['damage'], 'total' => $total],
            'rads' => $rads,
            'preview' => array_merge(...array_column($hits, 'preview')),
            'hits' => $hits,
            'bullets' => $bullets,
            'effects' => $setup['effects'] ?? [],
        ];
        $attack->status = Attack::CONFIRM;
        $attack->result = $result;
        $crit = $roll['critical'] ? 'Critical hit! ' : '';
        $where = count($hits) > 1
            ? "{$landed} of {$bullets['fired']} bullets hit (".implode(', ', array_map(fn ($h) => "{$h['location_label']} {$h['damage']['total']}", $hits)).") for {$total}"
            : "hit to the {$result['location_label']} for {$total}";
        $this->encounters->log($attack->encounter, $user, $attack->attacker, $attack->target, 'attack',
            "{$who}: {$crit}{$where} ({$rollText}). Waiting for {$targetChar->name}'s side to confirm.", $result);
    }

    // ------------------------------------------------------------------ 4. confirm

    /** Whoever runs the target accepts the hit (or the Overseer applies it, including a disputed one). */
    public function confirm(User $user, Attack $attack): Attack
    {
        $overseer = $this->isOverseer($user, $attack->encounter);
        if (! $overseer && ! $this->runsTarget($user, $attack)) {
            abort(403);
        }
        if (! in_array($attack->status, [Attack::CONFIRM, Attack::DISPUTED], true) || ($attack->status === Attack::DISPUTED && ! $overseer)) {
            throw ValidationException::withMessages(['attack' => 'This attack has already been dealt with.']);
        }

        return DB::transaction(function () use ($user, $attack) {
            $attack = Attack::whereKey($attack->id)->lockForUpdate()->with('attacker.character', 'target.character', 'encounter')->first();
            $r = $attack->result;
            $target = $attack->target->character;
            $report = [];
            foreach ($r['hits'] ?? [['location' => $r['location'], 'damage' => $r['damage']]] as $h) {
                $report = [...$report, ...Combat::applyDamage($target->refresh(), $h['location'], max(0, (int) $h['damage']['total']), true, $user->id)];
            }
            $dropped = TurnService::dropFromCrippledHands($attack->encounter, $target);
            if ($r['rads'] ?? 0) {
                $target->increment('rads', $r['rads']);
            }
            $effects = [];
            foreach ($r['effects'] ?? [] as $key) {
                $effects[] = Combat::addEffect($target, $key, $user->id)->name;
            }
            $attack->status = Attack::APPLIED;
            $attack->result = [...$r, 'report' => $report, 'applied_by' => $user->name];
            $attack->save();
            $hit = $report[0] ?? null;
            $crippled = array_column(array_filter($report, fn ($x) => $x['crippled']), 'location');
            $text = count($report) > 1
                ? "{$target->name} takes the hits: ".implode(', ', array_map(fn ($x) => "{$x['location']} {$x['taken']}".($x['soaked'] ? " ({$x['soaked']} soaked)" : ''), $report))
                    .($crippled ? ' — '.implode(', ', $crippled).' crippled!' : '')
                : "{$target->name} takes the hit: {$r['damage']['total']} to the {$r['location_label']}"
                .($hit && $hit['soaked'] ? " ({$hit['soaked']} soaked by {$hit['armour']}, {$hit['taken']} to HP)" : '')
                .($hit && $hit['crippled'] ? " — {$hit['location']} crippled!" : '')
                .(($r['rads'] ?? 0) ? ", +{$r['rads']} rads" : '')
                .($effects ? ', '.implode(', ', $effects) : '').'.'
                .($dropped ? ' They drop '.implode(' and ', $dropped).'.' : '');
            $this->encounters->log($attack->encounter, $user, $attack->attacker, $attack->target, 'attack', $text, $attack->result);

            return $attack;
        });
    }

    /** The defender's side denies the hit: the Overseer decides. The Overseer denying it cancels it. */
    public function deny(User $user, Attack $attack): Attack
    {
        $overseer = $this->isOverseer($user, $attack->encounter);
        if (! $overseer && ! $this->runsTarget($user, $attack)) {
            abort(403);
        }
        if (! in_array($attack->status, $overseer ? [Attack::CONFIRM, Attack::DISPUTED] : [Attack::CONFIRM], true)) {
            throw ValidationException::withMessages(['attack' => 'This attack has already been dealt with.']);
        }
        $target = $attack->target->character->name;
        if ($overseer) {
            $attack->update(['status' => Attack::CANCELLED]);
            $this->encounters->log($attack->encounter, $user, $attack->attacker, $attack->target, 'attack', "The Overseer cancelled {$attack->attacker->character->name}'s hit on {$target}.");
        } else {
            $attack->update(['status' => Attack::DISPUTED]);
            $this->encounters->log($attack->encounter, $user, $attack->attacker, $attack->target, 'attack', "{$user->name} disputes the hit on {$target}. The Overseer decides.");
        }

        return $attack;
    }

    // ------------------------------------------------------------------ weapons

    /**
     * What the attacker can attack with: equipped weapons (natural ones included), the weapons and ram
     * of a vehicle they're driving, and a hand-to-hand attack.
     *
     * @return array<int, array{key:string, label:string, group:string, skill:string, damage:string, item_id:?int, stat_block:?string}>
     */
    public function weapons(Combatant $attacker): array
    {
        $char = $attacker->character;
        $options = [];
        // in hand first, then what's holstered or sheathed (drawn for free as part of the attack)
        $items = $char->items()->with('item')->where('category', 'Weapons')
            ->where(fn ($q) => $q->where('equipped', true)->orWhereNotNull('held'))->get()
            ->sortBy(fn ($i) => [$i->held ? 0 : ($i->isNatural() ? 1 : 2), $i->name]);
        foreach ($items as $item) {
            $group = $item->held ? 'In hand' : ($item->isNatural() ? 'Natural' : 'Equipped');
            $options[] = $this->weaponOption($item, 'item:'.$item->id, $item->name, $group) + $this->handInfo($char, $item);
        }
        // anything else in hand can be swung or thrown as an improvised weapon
        foreach ($char->items()->with('item')->where('category', '!=', 'Weapons')->whereNotNull('held')->get() as $item) {
            $options[] = [
                'key' => 'item:'.$item->id, 'label' => "{$item->name} (improvised)", 'group' => 'In hand', 'skill' => 'Melee',
                'damage' => '1d4', 'rads' => null, 'item_id' => $item->id, 'stat_block' => null,
                'damage_text' => 'Improvised: 1d4 in one hand, 1d6 in two', 'properties' => '',
                'hand' => $item->held, 'draw' => false, 'blocked' => null, 'ap' => WeaponModes::IMPROVISED_AP, 'off_hand' => $item->held === Hands::OFF,
            ];
        }
        $ridden = $attacker->riding_id ? Combatant::with('character')->find($attacker->riding_id) : null;
        if ($ridden && $ridden->character->kind === 'vehicle') {
            $vehicle = $ridden->character;
            foreach ($vehicle->items()->with('item')->where('equipped', true)->where('category', 'Weapons')->get() as $item) {
                $options[] = $this->weaponOption($item, 'vehicle:'.$item->id, "{$vehicle->name}: {$item->name}", 'Vehicle') + ['ap' => Hands::attackAp($item)];
            }
            $pilot = preg_match('/vertibird|aircraft|heli|plane|boat|ship/i', $vehicle->name.' '.($vehicle->concept ?? '')) ? 'Pilot' : 'Drive';
            $options[] = [
                'key' => 'ram:'.$vehicle->id, 'label' => "Ram with {$vehicle->name}", 'group' => 'Vehicle', 'skill' => $pilot,
                'damage' => (string) ($vehicle->npc_data['ram'] ?? ''), 'item_id' => null, 'stat_block' => null, 'damage_text' => 'Ram damage (Rules tab: Ramming)',
            ];
        }
        $unarmed = $char->phenotypeData()['unarmed'] ?? null;
        $options[] = [
            'key' => 'unarmed', 'label' => 'Hand-to-hand', 'group' => 'Unarmed', 'skill' => 'Unarmed',
            'damage' => $unarmed && preg_match('/(\d*d\d+(?:\s*\+\s*\d+)?)/i', $unarmed, $m) ? strtolower(str_replace(' ', '', $m[1])) : '1d4',
            'item_id' => null, 'stat_block' => null, 'damage_text' => $unarmed,
            'ap' => $unarmed && preg_match('/(\d+)\s*AP/i', $unarmed, $u) ? (int) $u[1] : 3,
        ];

        // the ways each can be used (swing, charge, throw, burst, run & gun…)
        $items = $char->items()->with('item')->get()->keyBy('id');
        foreach ($options as &$o) {
            $item = str_starts_with($o['key'], 'item:') ? $items[$o['item_id']] ?? null : null;
            $o['modes'] = WeaponModes::for($attacker, $item, $o['skill']);
        }

        return $options;
    }

    /** Which hand the weapon is (or would be drawn) in, what one attack costs, and whether it can be drawn. */
    private function handInfo(Character $char, CharacterItem $item): array
    {
        [, $max] = Hands::hands($item);
        $draw = ! $item->held && $max > 0;
        $hand = $item->held ?? ($draw ? Hands::freeHandFor($char, $item) : null);

        return [
            'hand' => $hand,
            'draw' => $draw,
            'blocked' => ($draw && ! $hand ? (Hands::cantHold($char, $item, Hands::hands($item)[0] === 2 ? Hands::BOTH : Hands::MAIN) ?? 'No free hand.') : null),
            'ap' => Hands::attackAp($item, $hand),
            'off_hand' => $hand === Hands::OFF,
        ];
    }

    private function weaponOption($item, string $key, string $label, string $group): array
    {
        $w = CharacterSheet::weapon($item);
        $stats = $item->stats();
        [$damage, $rads] = self::splitDamage((string) ($stats['damage'] ?? ''));

        return [
            'key' => $key, 'label' => $label.($item->isNatural() ? ' (natural)' : ''), 'group' => $group, 'skill' => $w['skill'],
            'damage' => $damage ?: $w['damage'], 'rads' => $rads, 'item_id' => $item->id,
            'stat_block' => $stats['hit'] ?? null, // "70%+2d10 Bonus+1d4 Penalty": the stat block's own to-hit
            'damage_text' => $stats['damage'] ?? null,
            'properties' => trim(($stats['properties'] ?? '').' '.($stats['damage'] ?? '').' '.($item->name)),
        ];
    }

    /**
     * Put a weapon on the attack: skill and target %, damage, ability die, the stat block's own dice,
     * on-hit effects, and the automatic tags (which keep their on/off state).
     */
    private function useWeapon(Attack $attack, array $option, ?string $modeKey = null): void
    {
        $attacker = $attack->attacker->character;
        $target = $attack->target->character;
        $setup = $attack->setup ?? [];
        // how it's used: the asked-for mode, else the first one that can be used now
        $modes = collect($option['modes'] ?? []);
        $use = $modes->firstWhere('key', $modeKey) ?? $modes->first(fn ($m) => ! $m['blocked']) ?? $modes->first();
        if ($use && $use['skill'] && $use['skill'] !== $option['skill']) {
            $option['skill'] = $use['skill']; // thrown: Throw skill, not the stat block's melee %
            $option['stat_block'] = null;
        }
        if ($use && $use['damage']) {
            $option['damage'] = $use['damage'];
        }
        $skill = $option['skill'];
        $kind = AttackModifiers::kind($skill);
        $tags = [];

        // to hit: the stat block's percentage, or the skill total
        $percent = $option['stat_block'] && preg_match('/^(\d+)\s*%/', $option['stat_block'], $m) ? (int) $m[1] : null;
        $setup['skill'] = $skill;
        $setup['target'] = $percent ?? Combat::skillTotal($attacker, $skill);
        $setup['target_from'] = $percent !== null ? 'stat block' : "{$skill} skill";

        $damage = $option['damage'];
        if ($option['stat_block']) {
            // the stat block already counts the attacker's ability; its listed bonus/penalty dice become tags
            preg_match_all('/(\d*d\d+(?:\s*\+\s*\d*d\d+)*)\s*(bonus|penalty)/i', $option['stat_block'], $mm, PREG_SET_ORDER);
            foreach ($mm as $i => $x) {
                $side = strtolower($x[2]);
                $tags[] = ['id' => "weapon_{$i}", 'key' => 'weapon', 'label' => "Stat block {$side}", 'dice' => strtolower(str_replace(' ', '', $x[1])), 'side' => $side, 'source' => 'auto', 'on' => true];
            }
        } else {
            [$ability, $mode] = Combat::ATTACK_ABILITY[$skill] ?? [null, null];
            $die = $ability ? Vdsg::abilityDie((int) ($attacker->abilities[$ability] ?? 1)) : null;
            $name = Vdsg::ABILITIES[$ability] ?? $ability;
            if ($die && $mode === 'hit') {
                $tags[] = ['id' => 'ability', 'key' => 'ability', 'label' => "{$name} die", 'dice' => $die, 'side' => 'bonus', 'source' => 'auto', 'on' => true];
            }
            if ($die && $mode === 'damage' && $damage !== '') {
                $damage .= "+{$die}"; // melee & unarmed: the ability die adds damage instead
                $setup['damage_note'] = "includes {$name} die ({$die})";
            } else {
                unset($setup['damage_note']);
            }
        }
        $setup['weapon'] = array_intersect_key($option, array_flip(['key', 'label', 'group', 'skill', 'item_id', 'damage_text', 'hand', 'draw', 'blocked']));
        $setup['mode'] = $use;
        $setup['ap'] = ($setup['dual_free'] ?? false) ? 0 : (int) ($use['ap'] ?? $option['ap'] ?? 3);
        $prep = $attack->attacker->prep ?? [];
        $itemId = $option['item_id'] ?? null;
        $burst = $use && $use['bullets'] > 1;
        // a charged weapon adds its charge dice to this attack's damage
        $charged = $itemId && ($prep['charge']['item_id'] ?? null) === $itemId ? $prep['charge']['dice'] : null;
        $setup['charged'] = $charged;
        // bullet dice hit on a 6, better when kneeling (+1), prone (+2) or with the gun rested or mounted (+1)
        $rested = $itemId && in_array($itemId, [$prep['rested'] ?? null, $prep['mounted'] ?? null], true);
        $setup['bullets'] = $use['bullets'] ?? 1;
        // ammunition: a short magazine fires a shorter burst
        $ammoWeapon = $itemId && str_starts_with((string) $option['key'], 'item:') ? $attacker->items()->with('item')->find($itemId) : null;
        $setup['ammo'] = $ammoWeapon ? Ammo::present($attacker, $ammoWeapon) : null;
        if ($setup['ammo']) {
            $setup['bullets'] = max(1, min($setup['bullets'], $setup['ammo']['loaded']));
        }
        if ($charged && $damage !== '') {
            $damage .= "+{$charged}";
            $setup['damage_note'] = trim(($setup['damage_note'] ?? '').' charged: +'.$charged, ' ');
        }
        $setup['damage'] = $damage;
        $setup['rads'] = $option['rads'] ?? null;
        $setup['kind'] = $kind;
        $setup['effects'] = $this->onHitEffects($option['properties'] ?? '');

        // what the app can see about the two of them
        $effects = fn (Character $c) => $c->statusEffects()->pluck('key')->filter()->all();
        $theirs = $effects($target);
        $mine = $effects($attacker);
        $auto = [];
        if (in_array('restrained', $theirs, true)) {
            $auto[] = 'restrained';
        }
        if (in_array('defensive_stance', $theirs, true)) {
            $auto[] = 'defensive_stance';
        }
        if (in_array('prone', $theirs, true)) {
            $auto[] = $kind === 'melee' ? 'prone_target_melee' : 'half_cover'; // prone counts as ½ cover against ranged
        }
        if (in_array('blinded', $theirs, true) && $kind === 'melee') {
            $auto[] = 'blind_target';
        }
        if (in_array('blinded', $mine, true)) {
            $auto[] = 'blind_attacker';
        }
        if (in_array('prone', $mine, true)) {
            $auto[] = $kind === 'melee' ? 'prone_attacker_melee' : ($skill !== 'Throw' ? 'prone_shooter' : null);
        }
        if (in_array('kneeling', $mine, true)) {
            $auto[] = $kind === 'melee' ? 'kneeling_melee' : 'kneeling_shooter';
        }
        if (in_array('half_cover', $theirs, true)) {
            $auto[] = 'half_cover';
        }
        if (in_array('three_quarter_cover', $theirs, true)) {
            $auto[] = $kind === 'melee' ? 'half_cover' : 'three_quarter';
        }
        if (($option['off_hand'] ?? false) && ! Hands::ambidextrous($attacker)) {
            $auto[] = 'off_hand';
        }
        foreach ($use['tags'] ?? [] as $key) {
            $auto[] = $key; // charge, burst, run & gun
        }
        // not meeting the weapon's requirements (Strength for Heavy weapons): 3d10 penalty
        $weaponItem = $itemId && str_starts_with((string) $option['key'], 'item:') ? $attacker->items()->with('item')->find($itemId) : null;
        $unfit = $weaponItem ? WeaponModes::unfit($attack->attacker, $weaponItem) : null;
        $setup['unfit'] = $unfit;
        if ($unfit) {
            $tags[] = ['id' => 'unfit', 'key' => 'unfit', 'label' => "Can't handle it: {$unfit}", 'dice' => '3d10', 'side' => 'penalty', 'source' => 'auto', 'on' => true];
        }
        if ($rested && $kind === 'ranged') {
            $auto[] = 'rested';
        }
        $stance = in_array('prone', $mine, true) ? 2 : (in_array('kneeling', $mine, true) ? 1 : 0);
        $setup['bullet_threshold'] = min(6, 1 + $stance + ($rested ? 1 : 0));
        if ($size = AttackModifiers::sizeKey($target->npc_data['size'] ?? $target->phenotype()?->size)) {
            $auto[] = $size;
        }
        if ($setup['called'] ?? null) {
            $auto[] = 'called';
        }
        foreach (array_unique(array_filter($auto)) as $key) {
            $tags[] = AttackModifiers::tag($key, 'auto');
        }
        // aiming (1d4 per AP) helps the next ranged attack with that weapon; a burst can't be aimed
        $aim = (int) ($prep['aim']['ap'] ?? 0);
        if ($aim > 0 && $kind === 'ranged' && ! $burst && ($prep['aim']['item_id'] ?? null) === $itemId) {
            $tags[] = ['id' => 'aim', 'key' => 'aim', 'label' => "Aimed ({$aim} AP)", 'dice' => "{$aim}d4", 'side' => 'bonus', 'source' => 'auto', 'on' => true];
        }

        // the target's defense die (their best one); rolled after the d100, unless they can't defend
        $defense = Equipment::defenseOptions($target)[0] ?? null;
        if ($defense) {
            $tags[] = ['id' => 'defense', 'key' => 'defense', 'label' => "Defense: {$defense['label']}", 'dice' => $defense['die'], 'side' => 'defense', 'source' => 'auto',
                'on' => self::cantDefend($target) === null];
        }

        // keep what the players already decided: rule & misc tags, and on/off of tags that are still there
        $old = collect($attack->tags ?? []);
        $tags = collect($tags)->map(function ($t) use ($old) {
            $was = $old->firstWhere('id', $t['id']);

            return $was ? [...$t, 'on' => $was['on']] : $t;
        });
        $kept = $old->filter(fn ($t) => in_array($t['source'], ['rule', 'misc'], true) && ! $tags->contains('id', $t['id']));
        $attack->tags = $tags->concat($kept)->values()->all();
        $attack->setup = $setup;
    }

    /** "1d6n+1d4p+5d10r" → ["1d6+1d4", "5d10"]: radiation (r) goes to rads, the rest is damage. First mode only ("1d8/1d10"). */
    public static function splitDamage(string $text): array
    {
        // first damage mode, before any parry, "each", blast or properties
        $first = preg_split('/,|\beach\b|parry|blast/i', preg_replace('/\(.*?\)/', '', $text))[0];
        $first = trim(explode('/', $first)[0]);
        $damage = [];
        $rads = [];
        preg_match_all('/([+-]?)\s*(\d*d\d+|\d+)\s*([a-z]*)/i', $first, $m, PREG_SET_ORDER);
        foreach ($m as $part) {
            $term = strtolower($part[2]);
            if (strtolower($part[3]) === 'r') {
                $rads[] = $term;
            } else {
                $damage[] = ($part[1] === '-' ? '-' : '+').$term;
            }
        }

        return [ltrim(implode('', $damage), '+'), $rads ? implode('+', $rads) : null];
    }

    private function onHitEffects(string $text): array
    {
        $keys = [];
        foreach (self::ON_HIT as $pattern => $key) {
            if (preg_match($pattern, $text)) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    // ------------------------------------------------------------------ AP and hands

    /** The weapon this attack uses, if it's one of the attacker's items. */
    private function weaponItem(Attack $attack): ?CharacterItem
    {
        $id = $attack->setup['weapon']['item_id'] ?? null;
        $key = (string) ($attack->setup['weapon']['key'] ?? '');

        return $id && str_starts_with($key, 'item:') ? $attack->attacker->character->items()->with('item')->find($id) : null;
    }

    /** On their turn an attack costs AP and may need a free hand to draw the weapon; reactions cost neither AP nor a draw check. */
    private function mustAfford(Attack $attack, bool $ammo = true): void
    {
        $setup = $attack->setup;
        $name = $attack->attacker->character->name;
        if ($ammo) {
            $this->mustHaveAmmo($attack);
        }
        if ($setup['reaction'] ?? false) {
            return;
        }
        TurnService::mustBeUp($attack->attacker);
        if ($attack->attacker->character->statusEffects()->where('key', 'restrained')->exists()) {
            throw ValidationException::withMessages(['attack' => "{$name} is restrained: no attacks until they're free."]);
        }
        $item = $this->weaponItem($attack);
        if ($item && ! $item->held && Hands::hands($item)[1] > 0 && ! Hands::freeHandFor($attack->attacker->character, $item)) {
            throw ValidationException::withMessages(['attack' => Hands::cantHold($attack->attacker->character, $item, Hands::hands($item)[0] === 2 ? Hands::BOTH : Hands::MAIN) ?? "{$name} has no free hand to draw {$item->name}."]);
        }
        // check against how things are now (hands, movement, bonus action), not when the attack was set up
        $mode = $setup['mode'] ?? null;
        $option = collect($this->weapons($attack->attacker))->firstWhere('key', $setup['weapon']['key'] ?? null);
        $now = $option ? collect($option['modes'])->firstWhere('key', $mode['key'] ?? null) : null;
        if ($why = ($option ? $option['blocked'] ?? null : null) ?: ($now ? $now['blocked'] : ($mode['blocked'] ?? null))) {
            throw ValidationException::withMessages(['attack' => $why]);
        }
        [$fresh] = $this->apSplit($attack);
        if ($fresh > $attack->attacker->apLeft()) {
            throw ValidationException::withMessages(['attack' => "{$name} needs {$fresh} AP for this attack but has {$attack->attacker->apLeft()} left."]);
        }
    }

    /** Why the target can't use their defense dice (null if they can): paralyzed, incapacitated or downed. */
    public static function cantDefend(Character $target): ?string
    {
        $keys = $target->statusEffects()->pluck('key')->all();

        return match (true) {
            in_array('paralyzed', $keys, true) => 'paralyzed',
            in_array('incapacitated', $keys, true) => 'incapacitated',
            Combat::isDowned($target) => 'downed',
            default => null,
        };
    }

    /** Out of ammo: no shot, reaction or not. */
    private function mustHaveAmmo(Attack $attack): void
    {
        $item = $this->weaponItem($attack);
        $info = $item ? Ammo::info($item) : null;
        if ($info && Ammo::loaded($attack->attacker->character, $item, $info) < 1) {
            throw ValidationException::withMessages(['attack' => $info['fed']
                ? "{$attack->attacker->character->name} has no {$info['type']} left for {$item->name}."
                : "{$item->name} is empty: reload it first."]);
        }
    }

    /** Spend the rounds the attack fires (one, or one per bullet of a burst). Returns a note. */
    private function useAmmo(Attack $attack): ?string
    {
        $item = $this->weaponItem($attack);
        $info = $item ? Ammo::info($item) : null;
        if (! $info) {
            return null;
        }
        $char = $attack->attacker->character;
        $n = max(1, min((int) ($attack->setup['bullets'] ?? 1), Ammo::loaded($char, $item, $info)));
        if (! Ammo::spend($char, $item, $info, $n)) {
            throw ValidationException::withMessages(['attack' => "{$item->name} is empty: reload it first."]);
        }
        $setup = $attack->setup;
        $setup['bullets'] = $n;
        $attack->setup = $setup;
        $left = Ammo::loaded($char, $item->fresh(), $info);

        return "{$n} {$info['type']} fired, {$left} ".($info['fed'] ? 'left' : 'in the magazine');
    }

    /** [fresh AP, AP paid from movement already bought this turn]. */
    private function apSplit(Attack $attack): array
    {
        $ap = (int) ($attack->setup['ap'] ?? 0);
        $share = $attack->setup['mode']['share'] ?? null;
        $shared = $share ? min($ap, $attack->attacker->sharedMovement($share === 'any')) : 0;

        return [$ap - $shared, $shared];
    }

    /**
     * Draw the weapon if it's holstered (free: the attack pays for it) and spend the attack's AP. Returns a
     * note for the result, or null.
     */
    private function pay(Attack $attack): ?string
    {
        $setup = $attack->setup;
        if ($setup['reaction'] ?? false) {
            return null;
        }
        $this->mustAfford($attack, ammo: false); // the rounds were spent just before
        $notes = [];
        $c = $attack->attacker;
        $mode = $setup['mode'] ?? [];
        $item = $this->weaponItem($attack);
        $twoHands = ($mode['hands'] ?? null) === Hands::BOTH;
        if ($item && ! $item->held && Hands::hands($item)[1] > 0) {
            $hand = $twoHands ? Hands::BOTH : Hands::freeHandFor($c->character, $item);
            $this->turns->putInHand($item, $hand);
            $notes[] = "drew {$item->name}".TurnService::handText($hand);
        } elseif ($item && $twoHands && $item->held !== Hands::BOTH) {
            $item->update(['held' => Hands::BOTH]); // takes a two-handed grip
        }
        [$fresh, $shared] = $this->apSplit($attack);
        if ($fresh + $shared > 0) {
            $this->turns->spend($c, $fresh + $shared, $shared, ($mode['share'] ?? null) === 'any');
            $notes[] = ($shared ? "{$shared} AP from movement, " : '')."{$fresh} AP spent, {$c->apLeft()} left";
        }
        // the off-hand bonus swing: Ambidextrous gets one free a turn, everyone else uses the bonus action
        $prep = $c->prep ?? [];
        if ($mode['bonus'] ?? false) {
            if (Hands::ambidextrous($c->character) && ! ($prep['offhand_used'] ?? false)) {
                $prep['offhand_used'] = true;
                $notes[] = 'free bonus attack (Ambidextrous)';
            } elseif ($c->bonus_used < $c->bonus_actions) {
                $c->increment('bonus_used');
                $notes[] = 'bonus action used';
            } else {
                throw ValidationException::withMessages(['attack' => "{$c->character->name} has no bonus action left."]);
            }
        }
        // aim and charge are used up by this attack
        $prep['attacked'] = true;
        if (collect($attack->tags)->contains(fn ($t) => $t['id'] === 'aim' && $t['on'])) {
            unset($prep['aim']);
        }
        if ($setup['charged'] ?? null) {
            unset($prep['charge']);
        }
        $c->update(['prep' => $prep]);

        return $notes ? ucfirst(implode('; ', $notes)).'.' : null;
    }

    // ------------------------------------------------------------------ helpers

    private function mustEdit(User $user, Attack $attack): void
    {
        if (! $this->isOverseer($user, $attack->encounter) && ! $this->runsAttacker($user, $attack)) {
            abort(403);
        }
    }

    /** "2d10", "1d6+1d4" → normalised; throws on anything else. */
    private function diceList(string $dice, string $field): string
    {
        $dice = strtolower(preg_replace('/\s+/', '', $dice));
        if (! preg_match('/^\d*d\d+(\+\d*d\d+)*$/', $dice) || ! Equipment::diceList($dice)) {
            throw ValidationException::withMessages([$field => 'Use dice like 1d10 or 2d6+1d4.']);
        }

        return $dice;
    }

    private function checkDice(string $dice, string $field): string
    {
        $dice = strtolower(preg_replace('/\s+/', '', $dice));
        try {
            $this->dice->expression($dice ?: 'x');
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => 'Use dice like 1d8+3.']);
        }

        return $dice;
    }

    // ------------------------------------------------------------------ for the page

    /** One attack as the attack screen / notifications need it, for this user. */
    public function present(Attack $attack, User $user): array
    {
        $overseer = $this->isOverseer($user, $attack->encounter);
        $runsAttacker = $this->runsAttacker($user, $attack);
        $editable = $attack->status === Attack::SETUP && ($overseer || $runsAttacker);
        $target = $attack->target->character;
        $sides = $attack->overseer_only ? ['overseer'] : ['attacker', 'overseer'];

        return [
            'id' => $attack->id,
            'status' => $attack->status,
            'version' => $attack->version,
            'attacker' => ['id' => $attack->attacker_id, 'name' => $attack->attacker->character->name, 'team' => $attack->attacker->team],
            'target' => ['id' => $attack->target_id, 'name' => $target->name, 'team' => $attack->target->team, 'cant_defend' => self::cantDefend($target)],
            'setup' => $attack->setup,
            'tags' => $attack->tags,
            'overseer_only' => $attack->overseer_only,
            'ready' => ['attacker' => $attack->attacker_ready, 'overseer' => $attack->overseer_ready],
            'sides' => $sides,
            'my_side' => $overseer ? 'overseer' : ($runsAttacker ? 'attacker' : null),
            'editable' => $editable,
            'weapons' => $editable ? $this->weapons($attack->attacker) : [],
            'defense_options' => $editable ? Equipment::defenseOptions($target) : [],
            'locations' => $editable ? collect($target->locations())->map(fn ($l, $k) => ['key' => $k, 'label' => $l['label']])->values() : [],
            'result' => $attack->result,
            'can_confirm' => ($attack->status === Attack::CONFIRM && ($overseer || $this->runsTarget($user, $attack))) || ($attack->status === Attack::DISPUTED && $overseer),
            'can_deny' => ($attack->status === Attack::CONFIRM && ($overseer || $this->runsTarget($user, $attack))) || ($attack->status === Attack::DISPUTED && $overseer),
            'defending' => $attack->target->character->user_id === $user->id && ! $overseer,
        ];
    }
}
