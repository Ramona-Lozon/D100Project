<?php

namespace App\Services;

use App\Game\Ammo;
use App\Game\Combat;
use App\Game\Hands;
use App\Game\WeaponModes;
use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\EncounterAction;
use App\Models\GroundItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Everything on the Act Now screen that isn't an attack: Action Points, movement, holding AP for later,
 * cover, stance, and drawing / holstering / dropping / picking things up (VDSG: Actions in Combat).
 *
 * AP is spent from the combatant's turn. Players act on their own turn; the Overseer can act for anyone at
 * any time, and can give or take AP.
 */
class TurnService
{
    /** Stance changes (VDSG: Kneel/Crouch, Go Prone, Stand up): AP cost, and whether a bonus action can pay. */
    public const STANCES = [
        'standing>kneeling' => [1, true],
        'kneeling>standing' => [1, true],
        'standing>prone' => [2, true],
        'kneeling>prone' => [1, true],   // kneeling ↔ prone is one AP cheaper
        'prone>kneeling' => [2, false],
        'prone>standing' => [3, false],
    ];

    public function __construct(private EncounterService $encounters) {}

    // ------------------------------------------------------------------ rules

    /** The Overseer, or the player whose character it is, during that character's turn. */
    public function mustAct(User $user, Combatant $c, bool $onTurn = true): bool
    {
        $encounter = $c->encounter;
        $overseer = $this->encounters->isOverseer($user, $encounter);
        if (! $overseer && ! $this->encounters->controls($user, $c)) {
            abort(403);
        }
        if (! $encounter->isActive()) {
            throw ValidationException::withMessages(['action' => 'Turn based mode has ended.']);
        }
        if ($onTurn && ! $overseer && $encounter->current_combatant_id !== $c->id) {
            throw ValidationException::withMessages(['action' => "It's not {$c->character->name}'s turn."]);
        }
        self::mustBeUp($c);

        return $overseer;
    }

    /** A downed combatant can only end their turn. */
    public static function mustBeUp(Combatant $c): void
    {
        if (Combat::isDowned($c->character)) {
            throw ValidationException::withMessages(['action' => "{$c->character->name} is downed: they can't act, only end their turn."]);
        }
    }

    /**
     * Spend AP. $shared AP comes out of movement already bought this turn (a charge, run & gun or reload
     * done on the move), the rest from what's left.
     */
    public function spend(Combatant $c, int $ap, int $shared = 0, bool $running = false): void
    {
        $shared = min($shared, $ap, $c->sharedMovement($running));
        $fresh = $ap - $shared;
        if ($fresh > $c->apLeft()) {
            throw ValidationException::withMessages(['ap' => "{$c->character->name} needs {$fresh} AP but has {$c->apLeft()} left."]);
        }
        $c->update(['ap_spent' => $c->ap_spent + $fresh, 'move_shared' => $c->move_shared + $shared]);
    }

    private function log(User $user, Combatant $c, string $text, ?Combatant $target = null): void
    {
        $this->encounters->log($c->encounter, $user, $c, $target, 'action', $text);
    }

    private static function apText(int $ap): string
    {
        return $ap === 0 ? 'no AP' : "{$ap} AP";
    }

    // ------------------------------------------------------------------ movement, holding, cover, stance

    /** Buy movement: walking (shareable with a charge, run & gun or reload) or running (only a charge). */
    public function move(User $user, Combatant $c, string $mode, int $ap): void
    {
        $this->mustAct($user, $c);
        $char = $c->character;
        $effects = $char->statusEffects()->pluck('key')->all();
        if (in_array('restrained', $effects, true) || in_array('grappled', $effects, true)) {
            throw ValidationException::withMessages(['move' => "{$char->name} is held and can't move."]);
        }
        $prone = in_array('prone', $effects, true);
        if ($mode === 'run' && ($prone || $this->legCrippled($char))) {
            throw ValidationException::withMessages(['move' => $prone ? "{$char->name} is prone: they can only crawl." : "{$char->name} has a crippled leg and can't run."]);
        }
        $this->spend($c, $ap);
        $c->update([$mode === 'run' ? 'move_run' : 'move_walk' => ($mode === 'run' ? $c->move_run : $c->move_walk) + $ap]);
        // walking off lets go of anyone they're holding (Drag takes them along instead)
        if ($held = app(ContestService::class)->release($c)) {
            $this->log($user, $c, "{$char->name} lets go of {$held->character->name}.");
        }
        $per = Hands::movement($char)[$mode === 'run' ? 'run' : 'walk'];
        $slow = ($prone ? 3 : 1) * ($this->legCrippled($char) ? 2 : 1);
        $inches = round($per * $ap / $slow, 1);
        // moving takes you out of cover and off a rested or mounted gun
        $left = $char->statusEffects()->whereIn('key', ['half_cover', 'three_quarter_cover'])->delete();
        $prep = $c->prep ?? [];
        unset($prep['rested'], $prep['mounted']);
        $c->update(['prep' => $prep ?: null]);
        $how = $prone ? 'crawls' : ($mode === 'run' ? 'runs' : 'moves');
        $this->log($user, $c, "{$char->name} {$how} {$inches}\" (".($inches * 5).'ft) for '.self::apText($ap).($left ? ', leaving cover' : '').'.');
    }

    private function legCrippled(Character $char): bool
    {
        foreach ($char->locations() as $key => $loc) {
            if (preg_match('/leg/i', $loc['label'].' '.$key) && (int) ($char->hp_current[$key] ?? 1) <= 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hold the rest of their AP for later (VDSG: Ready Actions & Overwatch). Their turn ends now; they can
     * act with the held AP later in the round when the Overseer allows it. Unused held AP is lost when the
     * round ends.
     */
    public function hold(User $user, Combatant $c, ?string $trigger = null): void
    {
        $this->mustAct($user, $c);
        $encounter = $c->encounter;
        if ($encounter->current_combatant_id !== $c->id) {
            throw ValidationException::withMessages(['hold' => "Only the character whose turn it is can hold their AP."]);
        }
        $ap = $c->apLeft();
        if ($ap < 1) {
            throw ValidationException::withMessages(['hold' => "{$c->character->name} has no AP left to hold."]);
        }
        DB::transaction(function () use ($user, $c, $encounter, $ap, $trigger) {
            $c->update(['ap_spent' => $c->apMax(), 'held_ap' => $ap]);
            $this->log($user, $c, "{$c->character->name} holds {$ap} AP".($trigger ? " ({$trigger})" : '').'.');
            // if they were the last to act the round ends here, and the held AP with it
            $this->encounters->endTurn($user, $encounter->fresh(['current.character', 'current.encounter']));
        });
    }

    /** A player asks to use their held AP now; the Overseer gets an Allow button. */
    public function requestHeld(User $user, Combatant $c): void
    {
        $this->mustAct($user, $c, onTurn: false);
        if (! $c->isHolding()) {
            throw ValidationException::withMessages(['held' => "{$c->character->name} isn't holding any AP."]);
        }
        $c->update(['held_request' => true]);
        $this->encounters->log($c->encounter, $user, $c, null, 'held', "{$c->character->name} wants to act now with their held AP ({$c->held_ap}).", null, EncounterAction::PENDING);
    }

    /**
     * The Overseer lets a held turn happen now. If someone else's turn is running it's paused, and picks up
     * again when the held turn ends.
     */
    public function activateHeld(User $user, Combatant $c): void
    {
        $encounter = $c->encounter;
        if (! $this->encounters->isOverseer($user, $encounter)) {
            abort(403);
        }
        if (! $c->isHolding()) {
            throw ValidationException::withMessages(['held' => "{$c->character->name} isn't holding any AP."]);
        }
        self::mustBeUp($c);
        DB::transaction(function () use ($user, $c, $encounter) {
            $interrupted = $encounter->current_combatant_id && $encounter->current_combatant_id !== $c->id ? $encounter->current : null;
            $encounter->update(['current_combatant_id' => $c->id, 'interrupted_id' => $interrupted?->id ?? $encounter->interrupted_id]);
            $ap = $c->held_ap;
            $c->update(['ap_spent' => max(0, $c->apMax() - $ap), 'move_walk' => 0, 'move_run' => 0, 'move_shared' => 0, 'held_ap' => null, 'held_request' => false]);
            $encounter->actions()->where('actor_id', $c->id)->where('type', 'held')->where('status', EncounterAction::PENDING)
                ->update(['status' => EncounterAction::DONE]);
            $this->log($user, $c, "{$c->character->name} acts now with {$ap} held AP".($interrupted ? ", interrupting {$interrupted->character->name}" : '').'.');
        });
    }

    /** Take cover (0 AP: getting there is paid with movement), or leave it. */
    public function cover(User $user, Combatant $c, ?string $level): void
    {
        $this->mustAct($user, $c);
        $char = $c->character;
        $char->statusEffects()->whereIn('key', ['half_cover', 'three_quarter_cover'])->delete();
        if ($level) {
            Combat::addEffect($char, $level === 'three_quarter' ? 'three_quarter_cover' : 'half_cover', $user->id);
        }
        $this->log($user, $c, $level ? "{$char->name} takes ".($level === 'three_quarter' ? '¾' : '½').' cover.' : "{$char->name} leaves cover.");
    }

    public static function stance(Character $char): string
    {
        $keys = $char->statusEffects()->pluck('key')->all();

        return in_array('prone', $keys, true) ? 'prone' : (in_array('kneeling', $keys, true) ? 'kneeling' : 'standing');
    }

    /**
     * Kneel, go prone or stand up. Pay with AP, a bonus action (kneeling, going prone, standing from a
     * kneel), or the movement already bought this turn (kneeling while moving).
     */
    public function changeStance(User $user, Combatant $c, string $to, string $pay = 'ap'): void
    {
        $this->mustAct($user, $c);
        $char = $c->character;
        $from = self::stance($char);
        if ($from === $to) {
            return;
        }
        [$ap, $bonusOk] = self::STANCES["{$from}>{$to}"];
        $how = match ($pay) {
            'bonus' => $bonusOk ? 'a bonus action' : throw ValidationException::withMessages(['stance' => 'That change of stance can\'t be done with a bonus action.']),
            'movement' => $from !== 'prone' && $to !== 'prone' ? self::apText($ap).' of movement' : throw ValidationException::withMessages(['stance' => 'Only kneeling and standing up from a kneel can be done on the move.']),
            default => self::apText($ap),
        };
        DB::transaction(function () use ($c, $char, $pay, $ap, $to) {
            if ($pay === 'bonus') {
                if ($c->bonus_used >= $c->bonus_actions) {
                    throw ValidationException::withMessages(['stance' => "{$char->name} has no bonus action left."]);
                }
                $c->increment('bonus_used');
            } elseif ($pay === 'movement') {
                if ($c->sharedMovement() < $ap) {
                    throw ValidationException::withMessages(['stance' => "{$char->name} hasn't moved enough this turn to fold it into their movement."]);
                }
                $this->spend($c, $ap, $ap);
            } else {
                $this->spend($c, $ap);
            }
            $char->statusEffects()->whereIn('key', ['prone', 'kneeling'])->delete();
            if ($to !== 'standing') {
                Combat::addEffect($char, $to, null);
            }
        });
        $text = match ($to) {
            'kneeling' => "{$char->name} kneels",
            'prone' => "{$char->name} goes prone",
            default => "{$char->name} stands up",
        };
        $warn = $from === 'prone' ? ' Standing or kneeling up from prone provokes an attack of opportunity from anyone threatening them.' : '';
        $this->log($user, $c, "{$text} ({$how}).{$warn}");
    }

    // ------------------------------------------------------------------ hands

    /** An item of this character's. */
    private function item(Character $char, int $id): CharacterItem
    {
        return $char->items()->with('item')->findOrFail($id);
    }

    /**
     * Put an item in hand. Drawing an equipped weapon costs 3 AP (free as part of an attack); getting
     * something out of the inventory also costs 3 AP and needs a free hand.
     */
    public function draw(User $user, Combatant $c, int $itemId, string $hand): void
    {
        $this->mustAct($user, $c);
        $char = $c->character;
        $item = $this->item($char, $itemId);
        if ($item->held) {
            throw ValidationException::withMessages(['draw' => "{$item->name} is already in hand."]);
        }
        if ($why = Hands::cantHold($char, $item, $hand)) {
            throw ValidationException::withMessages(['draw' => $why]);
        }
        DB::transaction(function () use ($c, $item, $hand) {
            $this->spend($c, Hands::DRAW_AP);
            $this->putInHand($item, $hand);
        });
        $verb = $item->equipped ? ($item->category === 'Weapons' ? 'draws' : 'takes out') : 'gets out';
        $this->log($user, $c, "{$char->name} {$verb} {$item->name}".self::handText($hand).' ('.Hands::DRAW_AP.' AP).');
    }

    /** Holster or sheathe (the weapon's attack AP), or put an item away (3 AP). */
    public function holster(User $user, Combatant $c, int $itemId): void
    {
        $this->mustAct($user, $c);
        $char = $c->character;
        $item = $this->item($char, $itemId);
        if (! $item->held) {
            throw ValidationException::withMessages(['holster' => "{$item->name} isn't in hand."]);
        }
        $ap = Hands::holsterAp($item);
        DB::transaction(function () use ($c, $item, $ap) {
            $this->spend($c, $ap);
            $item->update(['held' => null]);
        });
        $verb = $item->category !== 'Weapons' ? 'puts away' : (Hands::kind($item) === 'melee' ? 'sheathes' : 'holsters');
        $this->log($user, $c, "{$char->name} {$verb} {$item->name} (".self::apText($ap).').');
    }

    /** Drop something on the ground (0 AP). It stays there for anyone to pick up. */
    public function drop(User $user, Combatant $c, int $itemId): void
    {
        $this->mustAct($user, $c);
        $char = $c->character;
        $item = $this->item($char, $itemId);
        if ($item->isNatural()) {
            throw ValidationException::withMessages(['drop' => "{$item->name} is part of {$char->name}."]);
        }
        self::dropToGround($c->encounter, $char, $item);
        $this->log($user, $c, "{$char->name} drops {$item->name}.");
    }

    /** A crippled arm drops whatever it holds (Rules tab: Crippled Arms). Returns what was dropped. */
    public static function dropFromCrippledHands(Encounter $encounter, Character $char): array
    {
        $dropped = [];
        $crippled = Hands::crippledHands($char->refresh());
        foreach ($char->items()->whereNotNull('held')->get() as $item) {
            $hands = $item->held === Hands::BOTH ? ['main', 'off'] : [$item->held];
            if (array_intersect($hands, $crippled)) {
                self::dropToGround($encounter, $char, $item);
                $dropped[] = $item->name;
            }
        }

        return $dropped;
    }

    /** One of the item onto the encounter's ground. Used by Drop, and when an arm is crippled. */
    public static function dropToGround(Encounter $encounter, Character $char, CharacterItem $item): GroundItem
    {
        return DB::transaction(function () use ($encounter, $char, $item) {
            $ground = $encounter->groundItems()->create([
                'item_id' => $item->item_id, 'name' => $item->name, 'category' => $item->category, 'quantity' => 1,
                'condition' => $item->condition, 'notes' => $item->notes, 'data' => $item->data, 'dropped_by' => $char->name,
            ]);
            if ($item->quantity > 1) {
                $item->update(['quantity' => $item->quantity - 1, 'held' => null]);
            } else {
                $item->delete();
            }

            return $ground;
        });
    }

    /**
     * Pick something up into a free hand (3 AP): an item lying on the ground, or any object named ("a rock",
     * "a chair leg") to use as an improvised weapon. Provokes an attack of opportunity if threatened.
     */
    public function pickUp(User $user, Combatant $c, ?int $groundId, ?string $object, string $hand): void
    {
        $this->mustAct($user, $c);
        $char = $c->character;
        $ground = $groundId ? $c->encounter->groundItems()->findOrFail($groundId) : null;
        $name = $ground?->name ?? trim((string) $object);
        if ($name === '') {
            throw ValidationException::withMessages(['pick_up' => 'Say what they pick up.']);
        }
        $item = DB::transaction(function () use ($c, $char, $ground, $name, $hand) {
            $item = $char->items()->make($ground
                ? $ground->only(['item_id', 'name', 'category', 'condition', 'notes', 'data']) + ['quantity' => 1]
                : ['name' => $name, 'category' => 'Gear', 'quantity' => 1, 'notes' => 'Picked up in a fight', 'data' => ['improvised' => true]]);
            $item->setRelation('item', $ground?->item);
            $hand = $hand === Hands::BOTH || Hands::hands($item)[0] === 2 ? Hands::BOTH : $hand;
            if ($why = Hands::cantHold($char, $item, $hand)) {
                throw ValidationException::withMessages(['pick_up' => $why]);
            }
            $this->spend($c, Hands::PICK_UP_AP);
            $item->held = $hand;
            $item->save();
            if ($ground && $ground->quantity > 1) {
                $ground->decrement('quantity');
            } elseif ($ground) {
                $ground->delete();
            }

            return $item;
        });
        $this->log($user, $c, "{$char->name} picks up {$name}".self::handText($item->held).' ('.Hands::PICK_UP_AP.' AP). If an enemy threatens them, this provokes an attack of opportunity.');
    }

    // ------------------------------------------------------------------ getting a weapon ready

    /** A weapon in their hands. */
    private function heldWeapon(Character $char, int $itemId): CharacterItem
    {
        $item = $this->item($char, $itemId);
        if (! $item->held && ! $item->isNatural()) {
            throw ValidationException::withMessages(['weapon' => "{$item->name} has to be in hand first."]);
        }

        return $item;
    }

    private function setPrep(Combatant $c, array $changes): void
    {
        $c->update(['prep' => array_filter([...($c->prep ?? []), ...$changes], fn ($v) => $v !== null) ?: null]);
    }

    /** Aim (VDSG): each AP gives a 1d4 bonus to the next ranged attack with this weapon. Not with a burst. */
    public function aim(User $user, Combatant $c, int $itemId, int $ap): void
    {
        $this->mustAct($user, $c);
        $item = $this->heldWeapon($c->character, $itemId);
        if (Hands::kind($item) !== 'ranged') {
            throw ValidationException::withMessages(['aim' => 'Only ranged weapons are aimed.']);
        }
        $this->spend($c, $ap);
        $total = (($c->prep['aim']['item_id'] ?? null) === $item->id ? (int) $c->prep['aim']['ap'] : 0) + $ap;
        $this->setPrep($c, ['aim' => ['item_id' => $item->id, 'ap' => $total]]);
        $this->log($user, $c, "{$c->character->name} aims {$item->name} (".self::apText($ap)."): +{$total}d4 on the next shot.");
    }

    /**
     * Charge (#/#d#/#): spend AP to add damage dice to the next attack. The AP also counts as aiming.
     */
    public function chargeWeapon(User $user, Combatant $c, int $itemId, int $levels): void
    {
        $this->mustAct($user, $c);
        $item = $this->heldWeapon($c->character, $itemId);
        $charge = WeaponModes::charge($item) ?? throw ValidationException::withMessages(['charge' => "{$item->name} can't be charged."]);
        $have = ($c->prep['charge']['item_id'] ?? null) === $item->id ? (int) $c->prep['charge']['levels'] : 0;
        $maxLevels = max(1, intdiv($charge['max'], $charge['count']));
        if ($have + $levels > $maxLevels) {
            throw ValidationException::withMessages(['charge' => "{$item->name} holds at most {$charge['max']} charge dice ({$maxLevels} levels)."]);
        }
        $ap = $levels * $charge['ap'];
        $this->spend($c, $ap);
        $total = $have + $levels;
        $dice = ($total * $charge['count']).'d'.$charge['size'];
        $changes = ['charge' => ['item_id' => $item->id, 'levels' => $total, 'dice' => $dice]];
        if (Hands::kind($item) === 'ranged') {
            // charging and aiming happen together: the same AP aims too
            $aim = (($c->prep['aim']['item_id'] ?? null) === $item->id ? (int) $c->prep['aim']['ap'] : 0) + $ap;
            $changes['aim'] = ['item_id' => $item->id, 'ap' => $aim];
        }
        $this->setPrep($c, $changes);
        $this->log($user, $c, "{$c->character->name} charges {$item->name} (".self::apText($ap)."): +{$dice} damage on the next hit".(isset($changes['aim']) ? ", aimed +{$changes['aim']['ap']}d4" : '').'.');
    }

    /** Rest a long gun on a surface (2 AP): 1d6 bonus and bullet dice +1 until they move. */
    public function rest(User $user, Combatant $c, int $itemId): void
    {
        $this->mustAct($user, $c);
        $item = $this->heldWeapon($c->character, $itemId);
        if (! WeaponModes::canRest($item)) {
            throw ValidationException::withMessages(['rest' => 'Only long guns can be rested.']);
        }
        $this->spend($c, 2);
        $this->setPrep($c, ['rested' => $item->id]);
        $this->log($user, $c, "{$c->character->name} rests {$item->name} on something solid (2 AP).");
    }

    /**
     * Deploy a heavy weapon's mount (Heavy #/m, bipods), 3 AP: needs them prone or in cover. Mounted, a
     * character without the Strength can use it, and it counts as rested; no run & gun.
     */
    public function mount(User $user, Combatant $c, int $itemId): void
    {
        $this->mustAct($user, $c);
        $char = $c->character;
        $item = $this->heldWeapon($char, $itemId);
        if (! WeaponModes::hasMount($item)) {
            throw ValidationException::withMessages(['mount' => "{$item->name} has no mount."]);
        }
        $keys = $char->statusEffects()->pluck('key')->all();
        if (! array_intersect(['prone', 'half_cover', 'three_quarter_cover'], $keys)) {
            throw ValidationException::withMessages(['mount' => "{$char->name} has to be prone or in cover to set up the mount."]);
        }
        $this->spend($c, 3);
        $this->setPrep($c, ['mounted' => $item->id]);
        $this->log($user, $c, "{$char->name} sets up {$item->name} on its mount (3 AP).");
    }

    /**
     * Reload (3 AP, or the weapon's Loading cost). Walking AP already spent this turn can pay for it.
     * Weapons with plain "Loading" reload as part of the attack.
     */
    public function reload(User $user, Combatant $c, int $itemId, ?int $ap = null, bool $onTheMove = false): void
    {
        $this->mustAct($user, $c);
        $item = $this->heldWeapon($c->character, $itemId);
        $cost = WeaponModes::reloadAp($item);
        if ($cost === null) {
            throw ValidationException::withMessages(['reload' => "{$item->name} reloads as part of the attack."]);
        }
        $ap = max($cost, $ap ?? $cost); // Loading (#/#): AP per few rounds, as many as they put in
        $char = $c->character;
        $info = Ammo::info($item);
        if ($info && $info['fed']) {
            throw ValidationException::withMessages(['reload' => "{$item->name} is fed straight from the inventory: no reload needed."]);
        }
        $loaded = null;
        if ($info && ! $info['fed']) {
            // fill the magazine from matching ammo in the inventory
            $have = $item->loaded ?? $info['capacity'];
            $room = $info['capacity'] - $have;
            if ($room < 1) {
                throw ValidationException::withMessages(['reload' => "{$item->name} is already full ({$have}/{$info['capacity']})."]);
            }
            $spare = Ammo::spare($char, $info);
            if ($spare < 1) {
                throw ValidationException::withMessages(['reload' => "{$char->name} has no {$info['type']} in their inventory."]);
            }
            // Loading (#/#): # AP loads # rounds; otherwise a full reload
            $rounds = preg_match('/loading\s*\(\s*(\d+)\s*\/\s*(\d+)/', Hands::properties($item), $m) ? intdiv($ap, max(1, (int) $m[1])) * (int) $m[2] : $room;
            $loaded = min($room, $spare, $rounds);
        }
        DB::transaction(function () use ($c, $ap, $onTheMove, $char, $info, $item, $loaded, &$shared) {
            $shared = $onTheMove ? min($ap, $c->sharedMovement()) : 0;
            $this->spend($c, $ap, $shared);
            if ($loaded) {
                Ammo::take($char, $info, $loaded);
                $item->update(['loaded' => ($item->loaded ?? $info['capacity']) + $loaded]);
            }
        });
        $count = $loaded ? " with {$loaded} {$info['type']} (".$item->fresh()->loaded."/{$info['capacity']}, ".Ammo::spare($char, $info).' spare)' : '';
        $this->log($user, $c, "{$char->name} reloads {$item->name}{$count} (".self::apText($ap).($shared ? ", {$shared} of it on the move" : '').').');
    }

    /** The Overseer gives or takes AP for this turn. */
    public function adjustAp(User $user, Combatant $c, int $delta): void
    {
        if (! $this->encounters->isOverseer($user, $c->encounter)) {
            abort(403);
        }
        $c->update(['ap_adjust' => $c->ap_adjust + $delta]);
        $this->log($user, $c, "The Overseer ".($delta > 0 ? 'gives' : 'takes')." {$c->character->name} ".abs($delta)." AP ({$c->apLeft()} left).");
    }

    /**
     * Into a hand, out of combat or as part of an attack (no AP). An unequipped item stays unequipped:
     * it's in hand now, and goes back into the inventory when put away.
     */
    public function putInHand(CharacterItem $item, string $hand): void
    {
        if ($item->quantity > 1 && $item->category !== 'Weapons') {
            // take one out of a stack (a rock from a pile of rocks)
            $item->update(['quantity' => $item->quantity - 1]);
            $item = $item->replicate()->fill(['quantity' => 1]);
        }
        $item->held = $hand;
        $item->save();
    }

    public static function handText(?string $hand): string
    {
        return match ($hand) {
            Hands::BOTH => ' in both hands',
            Hands::OFF => ' in their off hand',
            Hands::MAIN => ' in their dominant hand',
            default => '',
        };
    }

    // ------------------------------------------------------------------ for the page

    /** What the Act Now screen needs about one combatant. */
    public static function present(Combatant $c): array
    {
        $char = $c->character;
        $items = $char->items()->with('item')->get();
        $held = Hands::held($char, $items);
        $move = Hands::movement($char);
        $row = fn (CharacterItem $i) => [
            'id' => $i->id, 'name' => $i->name, 'category' => $i->category, 'held' => $i->held, 'equipped' => $i->equipped,
            'kind' => Hands::kind($i), 'hands' => Hands::hands($i), 'ap' => $i->category === 'Weapons' ? Hands::attackAp($i, $i->held) : null,
            'holster_ap' => Hands::holsterAp($i), 'natural' => $i->isNatural(), 'improvised' => (bool) ($i->data['improvised'] ?? false),
        ];

        return [
            'ap_max' => $c->apMax(), 'ap_left' => $c->apLeft(), 'ap_spent' => $c->ap_spent, 'ap_adjust' => $c->ap_adjust,
            'move' => [
                'walk_per_ap' => $move['walk'], 'run_per_ap' => $move['run'],
                'walked' => $c->move_walk, 'ran' => $c->move_run, 'shared' => $c->move_shared,
                'shareable' => $c->sharedMovement(), 'shareable_running' => $c->sharedMovement(true),
            ],
            'held_ap' => $c->held_ap, 'held_request' => $c->held_request,
            'downed' => Combat::isDowned($char),
            'stance' => self::stance($char),
            'cover' => $char->statusEffects()->where('key', 'three_quarter_cover')->exists() ? 'three_quarter'
                : ($char->statusEffects()->where('key', 'half_cover')->exists() ? 'half' : null),
            'hands' => [
                'main' => $held['main'] ? $row($held['main']) : null,
                'off' => $held['off'] && $held['off']->held !== Hands::BOTH ? $row($held['off']) : null,
                'crippled' => Hands::crippledHands($char),
                // claws, bites, built-in guns: part of them, so always ready
                'natural' => $items->filter(fn ($i) => $i->isNatural() && $i->category === 'Weapons')->pluck('name')->values(),
            ],
            'ambidextrous' => Hands::ambidextrous($char),
            // things they could get into a hand: holstered weapons first, then the rest of the inventory
            'drawable' => $items->filter(fn ($i) => ! $i->held && ! $i->isNatural() && Hands::hands($i)[1] > 0)
                ->sortBy(fn ($i) => [$i->equipped && $i->category === 'Weapons' ? 0 : 1, $i->name])
                ->map($row)->values(),
            'prep' => $c->prep ?? [],
            'grappling' => ($g = ContestService::grappling($c)) ? ['id' => $g->id, 'name' => $g->character->name] : null,
            'grappled_by' => ($h = $c->encounter->combatants()->get()->first(fn ($x) => ($x->prep['grappling'] ?? null) === $c->id))
                ? ['id' => $h->id, 'name' => $h->character->name] : null,
            'pushing' => ($p = ($c->prep['pushing'] ?? null) ? Combatant::with('character')->find($c->prep['pushing']) : null) ? ['id' => $p->id, 'name' => $p->character->name] : null,
            // getting held weapons ready: aim, charge, rest, mount, reload
            'ready' => collect([$held['main'], $held['off']])->filter()->unique('id')
                ->concat($items->filter(fn ($i) => $i->isNatural() && $i->category === 'Weapons'))
                ->map(fn ($i) => [
                    'id' => $i->id, 'name' => $i->name, 'kind' => Hands::kind($i), 'held' => $i->held,
                    'modes' => WeaponModes::for($c, $i, Hands::skill($i) ?? 'Melee'),
                    'unfit' => $i->category === 'Weapons' ? WeaponModes::unfit($c, $i) : null,
                    'aim' => Hands::kind($i) === 'ranged',
                    'charge' => WeaponModes::charge($i),
                    'rest' => WeaponModes::canRest($i),
                    'mount' => WeaponModes::hasMount($i),
                    'reload' => $i->category === 'Weapons' ? WeaponModes::reloadAp($i) : null,
                    'ammo' => $i->category === 'Weapons' ? Ammo::present($char, $i) : null,
                    'reload_text' => (bool) preg_match('/loading\s*\(\s*\d+\s*\/\s*\d+/', Hands::properties($i)),
                ])->values(),
        ];
    }
}
