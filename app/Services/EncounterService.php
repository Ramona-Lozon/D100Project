<?php

namespace App\Services;

use App\Game\CharacterState;
use App\Game\Combat;
use App\Game\Dice;
use App\Game\Equipment;
use App\Http\Controllers\AdjustController;
use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\EncounterAction;
use App\Models\Item;
use App\Models\ItemTransfer;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turn based mode rules:
 * - The Overseer can act at any time, with any combatant she controls or with none highlighted.
 * - A player can act only on their turn, with the combatant whose turn it is.
 * - Attacks wait for the target's reaction (defend or take it) before damage lands.
 */
class EncounterService
{
    public const PLAYER_ACTIONS = ['attack', 'give', 'assist', 'ride', 'dismount', 'use_item'];

    public const OVERSEER_ACTIONS = ['effect', 'remove_effect', 'damage', 'heal', 'rads', 'new_item', 'note'];

    public function __construct(private Combat $combat, private Dice $dice, private ItemTransferService $items) {}

    public function isOverseer(User $user, Encounter $encounter): bool
    {
        return $encounter->isOverseer($user);
    }

    public function controls(User $user, Combatant $combatant): bool
    {
        return $combatant->character->user_id === $user->id;
    }

    /** Throws unless this user may act with this actor right now. */
    public function authoriseAction(User $user, Encounter $encounter, ?Combatant $actor, string $action): void
    {
        if (! $encounter->isActive()) {
            throw ValidationException::withMessages(['action' => 'Turn based mode has ended.']);
        }
        if ($this->isOverseer($user, $encounter)) {
            return;
        }
        if (in_array($action, self::OVERSEER_ACTIONS, true)) {
            throw ValidationException::withMessages(['action' => 'Only the Overseer can do that.']);
        }
        if (! $actor || ! $this->controls($user, $actor)) {
            throw ValidationException::withMessages(['actor_id' => 'Highlight one of your characters first.']);
        }
        if ($encounter->current_combatant_id !== $actor->id) {
            throw ValidationException::withMessages(['actor_id' => "It's not {$actor->character->name}'s turn. You can only react until the Overseer gives you the turn."]);
        }
    }

    /** Set whose turn it is. Status dice tick at the end of the old turn and the start of the new one. */
    public function setTurn(Encounter $encounter, ?Combatant $next, User $user): void
    {
        if ($next && $encounter->current_combatant_id === $next->id) {
            return; // already their turn: don't tick status dice twice
        }
        DB::transaction(function () use ($encounter, $next, $user) {
            $lines = [];
            if ($encounter->current && $encounter->current->id !== $next?->id) {
                $encounter->current->update(['acted' => true]);
                $lines = [...$lines, ...Combat::tick($encounter->current->character, 'end')];
            }
            $encounter->update(['current_combatant_id' => $next?->id]);
            if ($next) {
                $lines = [...$lines, ...Combat::tick($next->character, 'start')];
                array_unshift($lines, "It's {$next->character->name}'s turn.");
            }
            $this->log($encounter, $user, null, $next, 'turn', implode(' ', $lines) ?: 'Turn cleared.');
        });
    }

    /**
     * Alternating initiative: whoever's side it is picks one of their combatants who hasn't acted.
     * The players pick theirs, the Overseer picks an NPC. She can also pick for anyone.
     */
    public function pick(User $user, Encounter $encounter, Combatant $combatant): void
    {
        $overseer = $this->isOverseer($user, $encounter);
        if (! $encounter->isActive()) {
            throw ValidationException::withMessages(['pick' => 'Turn based mode has ended.']);
        }
        if ($combatant->acted) {
            throw ValidationException::withMessages(['pick' => "{$combatant->character->name} has already acted this round."]);
        }
        if ($encounter->current_combatant_id && ! $overseer) {
            throw ValidationException::withMessages(['pick' => "Wait for {$encounter->current->character->name} to finish their turn."]);
        }
        if (! $overseer) {
            if (! $this->controls($user, $combatant)) {
                throw ValidationException::withMessages(['pick' => "{$combatant->character->name} isn't yours."]);
            }
            if ($encounter->initiative !== 'alternating' || $encounter->next_side !== 'players') {
                throw ValidationException::withMessages(['pick' => "It's the Overseer's pick."]);
            }
        }
        $this->setTurn($encounter->load('current.character'), $combatant, $user);
    }

    /** End the current turn. In alternating initiative the other side picks next, if it has anyone left. */
    public function endTurn(User $user, Encounter $encounter): void
    {
        $current = $encounter->current;
        if (! $current) {
            throw ValidationException::withMessages(['turn' => 'Nobody is taking a turn.']);
        }
        if (! $this->isOverseer($user, $encounter) && ! $this->controls($user, $current)) {
            abort(403);
        }
        DB::transaction(function () use ($user, $encounter, $current) {
            $current->update(['acted' => true]);
            $lines = Combat::tick($current->character, 'end');
            $encounter->update(['current_combatant_id' => null]);
            $this->log($encounter, $user, $current, null, 'turn', trim("{$current->character->name} ends their turn. ".implode(' ', $lines)));
            $this->advanceSide($encounter->fresh(), $user, $current->side());
        });
    }

    /** Who picks next: the other side if it still has someone to act, else the same side, else a new round. */
    private function advanceSide(Encounter $encounter, User $user, string $justActed): void
    {
        $waiting = $encounter->combatants()->with('character', 'encounter')->where('acted', false)->get()->groupBy(fn ($c) => $c->side());
        $other = $justActed === 'players' ? 'overseer' : 'players';
        if ($waiting->isEmpty()) {
            $this->newRound($encounter, $user);

            return;
        }
        $next = $waiting->has($other) ? $other : $justActed;
        if ($encounter->initiative === 'alternating') {
            $encounter->update(['next_side' => $next]);
        }
    }

    /** Everyone has acted: next round. Acted flags, bonus actions and reactions reset. */
    private function newRound(Encounter $encounter, User $user): void
    {
        $encounter->combatants()->update(['acted' => false, 'bonus_used' => 0, 'reactions_used' => 0]);
        $encounter->increment('round');
        $sides = $encounter->combatants()->with('character', 'encounter')->get()->map(fn ($c) => $c->side())->unique();
        $encounter->update([
            'current_combatant_id' => null,
            'next_side' => $encounter->initiative === 'alternating' ? ($sides->contains('players') ? 'players' : 'overseer') : null,
        ]);
        $this->log($encounter, $user, null, null, 'round', "Round {$encounter->round} begins.".($encounter->initiative === 'alternating' ? ' Players pick first.' : ''));
    }

    /**
     * Start the encounter over: everyone goes back to how they were when it started (or when they joined),
     * the log is cleared and it's round 1 again. Returns the names of anyone who couldn't be put back
     * (they joined before snapshots were kept); NPCs made for the encounter are healed and cleared instead.
     *
     * @return string[]
     */
    public function restart(Encounter $encounter, User $user): array
    {
        return DB::transaction(function () use ($encounter, $user) {
            $missing = [];
            $combatants = $encounter->combatants()->with('character')->get();
            foreach ($combatants as $c) {
                if ($c->start_state) {
                    // item mail sent during the fight: the restore already gives the items back
                    ItemTransfer::where('status', ItemTransfer::PENDING)->where('created_at', '>=', Carbon::parse($c->start_state['taken_at'] ?? 'now'))
                        ->where(fn ($q) => $q->where('from_character_id', $c->character_id)->orWhere('to_character_id', $c->character_id))
                        ->update(['status' => ItemTransfer::CANCELLED]);
                    CharacterState::restore($c->character, $c->start_state);
                } elseif (($c->character->npc_data['made_for_encounter'] ?? null) === $encounter->id) {
                    $c->character->statusEffects()->delete();
                    $c->character->normaliseHp(heal: true);
                    $c->character->save();
                } else {
                    $missing[] = $c->character->name;
                }
            }
            $sides = $combatants->map(fn ($c) => $c->setRelation('encounter', $encounter)->side())->unique();
            $encounter->combatants()->update(['acted' => false, 'bonus_used' => 0, 'reactions_used' => 0, 'riding_id' => null]);
            $encounter->actions()->delete();
            $encounter->update([
                'status' => 'active',
                'round' => 1,
                'current_combatant_id' => null,
                'next_side' => $encounter->initiative === 'alternating' ? ($sides->contains('players') ? 'players' : 'overseer') : null,
            ]);
            $this->log($encounter, $user, null, null, 'round', 'Encounter restarted. Round 1 begins.'.($encounter->initiative === 'alternating' ? ' Players pick first.' : ''));

            return $missing;
        });
    }

    /** Spend a bonus action (one per round unless the Overseer gives more). */
    public function useBonus(User $user, Combatant $combatant): void
    {
        if (! $this->isOverseer($user, $combatant->encounter) && ! $this->controls($user, $combatant)) {
            abort(403);
        }
        if ($combatant->bonus_used >= $combatant->bonus_actions) {
            throw ValidationException::withMessages(['bonus' => "{$combatant->character->name} has no bonus actions left this round."]);
        }
        $combatant->increment('bonus_used');
        $this->log($combatant->encounter, $user, $combatant, null, 'bonus', "{$combatant->character->name} uses a bonus action.");
    }

    /** Next combatant who hasn't acted this round; starts a new round when everyone has. */
    public function nextTurn(Encounter $encounter, User $user): void
    {
        $encounter->load('combatants.character', 'current.character');
        $currentId = $encounter->current_combatant_id;
        $remaining = $encounter->combatants->filter(fn ($c) => ! $c->acted && $c->id !== $currentId);
        if ($remaining->isEmpty()) {
            if ($encounter->current) {
                $encounter->current->update(['acted' => true]);
                Combat::tick($encounter->current->character, 'end');
            }
            $encounter->combatants()->update(['acted' => false, 'bonus_used' => 0, 'reactions_used' => 0]);
            $encounter->increment('round');
            $encounter->update(['current_combatant_id' => null]);
            $encounter->refresh()->load('combatants.character');
            $this->log($encounter, $user, null, null, 'round', "Round {$encounter->round} begins.");
            $remaining = $encounter->combatants;
        }
        $this->setTurn($encounter->fresh(['current.character']), $remaining->first(), $user);
    }

    /**
     * Perform an interaction from the lightbox menu.
     *
     * @return EncounterAction the log entry (pending for attacks that hit)
     */
    public function interact(User $user, Encounter $encounter, ?Combatant $actor, ?Combatant $target, string $action, array $input): EncounterAction
    {
        $this->authoriseAction($user, $encounter, $actor, $action);
        $actorChar = $actor?->character;
        $targetChar = $target?->character;
        $needsTarget = ! in_array($action, ['dismount', 'note'], true);
        if ($needsTarget && ! $targetChar) {
            throw ValidationException::withMessages(['target_id' => 'Pick who to interact with.']);
        }
        $actorName = $actorChar?->name ?? 'The Overseer';

        return DB::transaction(function () use ($user, $encounter, $actor, $target, $action, $input, $actorChar, $targetChar, $actorName) {
            switch ($action) {
                case 'attack':
                    if (! $actorChar) {
                        throw ValidationException::withMessages(['actor_id' => 'Highlight who is attacking.']);
                    }
                    $weapon = ! empty($input['weapon_id']) ? $actorChar->items()->with('item')->whereKey($input['weapon_id'])->where('equipped', true)->first() : null;
                    if (! empty($input['weapon_id']) && ! $weapon) {
                        throw ValidationException::withMessages(['weapon_id' => 'That weapon is not equipped.']);
                    }
                    $called = $input['called'] ?? null;
                    if ($called && ! isset($targetChar->locations()[$called])) {
                        throw ValidationException::withMessages(['called' => 'Pick a hit location on the target.']);
                    }
                    $attack = $this->combat->attack(
                        $actorChar, $targetChar, $input['skill'] ?? 'Unarmed', $input['damage'] ?? '1d4', $called,
                        Equipment::diceList($input['bonus'] ?? ''), Equipment::diceList($input['penalty'] ?? ''), $weapon?->name,
                    );
                    $with = $weapon ? " with {$weapon->name}" : '';
                    $r = $attack['roll'];
                    if (! $r['success']) {
                        return $this->log($encounter, $user, $actor, $target, 'attack',
                            "{$actorName} attacked {$targetChar->name}{$with} and missed ({$r['result']} vs {$r['target']}%, {$r['outcome']}).", $attack);
                    }

                    return $this->log($encounter, $user, $actor, $target, 'attack',
                        "{$actorName} attacks {$targetChar->name}{$with}: {$r['result']} vs {$r['target']}% ({$r['outcome']}).",
                        $attack, EncounterAction::PENDING);

                case 'give':
                    if (! $actorChar) {
                        throw ValidationException::withMessages(['actor_id' => 'Highlight who is giving the item.']);
                    }
                    $item = CharacterItem::where('character_id', $actorChar->id)->findOrFail($input['item_id'] ?? 0);
                    $qty = (int) ($input['quantity'] ?? 1);
                    $name = $item->name;
                    $this->items->move($item, $targetChar, $qty);

                    return $this->log($encounter, $user, $actor, $target, 'give', "{$actorName} gave {$qty} × {$name} to {$targetChar->name}.");

                case 'new_item':
                    $catalogue = ! empty($input['item_id']) ? Item::find($input['item_id']) : null;
                    $name = $catalogue?->name ?? trim((string) ($input['name'] ?? ''));
                    if ($name === '') {
                        throw ValidationException::withMessages(['name' => 'Pick or name an item.']);
                    }
                    $qty = max(1, (int) ($input['quantity'] ?? 1));
                    $this->items->give($targetChar->id, $catalogue?->id, $name, $catalogue?->category ?? 'Gear', $qty);

                    return $this->log($encounter, $user, $actor, $target, 'give', "{$targetChar->name} received {$qty} × {$name}.");

                case 'assist':
                    if (! $actorChar) {
                        throw ValidationException::withMessages(['actor_id' => 'Highlight who is assisting.']);
                    }
                    Combat::addEffect($targetChar, 'assisted', $user->id, null, "by {$actorChar->name}", ['notes' => $input['notes'] ?? null]);

                    return $this->log($encounter, $user, $actor, $target, 'assist',
                        "{$actorName} assists {$targetChar->name}".(! empty($input['notes']) ? ": {$input['notes']}" : '.'));

                case 'ride':
                    if (! $actor) {
                        throw ValidationException::withMessages(['actor_id' => 'Highlight who is riding.']);
                    }
                    if (! in_array($targetChar->kind, Character::RIDEABLE, true)) {
                        throw ValidationException::withMessages(['target_id' => "{$targetChar->name} can't be ridden."]);
                    }
                    $actor->update(['riding_id' => $target->id]);
                    $verb = $targetChar->isVehicle() ? 'gets into' : 'mounts';

                    return $this->log($encounter, $user, $actor, $target, 'ride', "{$actorName} {$verb} {$targetChar->name}.");

                case 'dismount':
                    if (! $actor?->riding_id) {
                        throw ValidationException::withMessages(['actor_id' => 'Not riding anything.']);
                    }
                    $from = $actor->riding?->character?->name;
                    $actor->update(['riding_id' => null]);

                    return $this->log($encounter, $user, $actor, null, 'ride', "{$actorName} gets off {$from}.");

                case 'use_item':
                    if (! $actorChar) {
                        throw ValidationException::withMessages(['actor_id' => 'Highlight who is using the item.']);
                    }
                    $item = CharacterItem::where('character_id', $actorChar->id)->findOrFail($input['item_id'] ?? 0);
                    $name = $item->name;
                    $item->quantity > 1 ? $item->decrement('quantity') : $item->delete();
                    $line = "{$actorName} used {$name} on {$targetChar->name}";
                    if (! empty($input['heal'])) {
                        $line .= '. '.AdjustController::apply($targetChar, ['type' => 'heal', 'amount' => $input['heal'], 'location' => $input['location'] ?? 'all'], $this->dice, $user->id);
                    }
                    if (! empty($input['remove_bleeding'])) {
                        $targetChar->statusEffects()->where('key', 'bleeding')->delete();
                        $line .= ' Bleeding stopped.';
                    }

                    return $this->log($encounter, $user, $actor, $target, 'use_item', rtrim($line, '.').'.');

                case 'effect':
                    $effect = Combat::addEffect($targetChar, $input['key'] ?? null, $user->id, $input['location'] ?? null, null, array_filter([
                        'name' => $input['name'] ?? null, 'die_size' => $input['die_size'] ?? null,
                        'positive' => $input['positive'] ?? null, 'notes' => $input['notes'] ?? null,
                    ], fn ($v) => $v !== null && $v !== ''));

                    return $this->log($encounter, $user, $actor, $target, 'effect',
                        ($actorChar ? "{$actorName} inflicts" : 'Applied')." {$effect->name}".($effect->die_size ? " (d{$effect->die_size})" : '')." on {$targetChar->name}.");

                case 'remove_effect':
                    $effect = $targetChar->statusEffects()->findOrFail($input['effect_id'] ?? 0);
                    $effect->delete();

                    return $this->log($encounter, $user, $actor, $target, 'effect', "{$effect->name} removed from {$targetChar->name}.");

                case 'damage':
                case 'heal':
                case 'rads':
                    $line = AdjustController::apply($targetChar, [
                        'type' => $action, 'amount' => (string) ($input['amount'] ?? '0'),
                        'location' => $input['location'] ?? 'torso', 'soak' => $input['soak'] ?? true,
                    ], $this->dice, $user->id);

                    return $this->log($encounter, $user, $actor, $target, $action, ($actorChar ? "{$actorName}: " : '').$line);

                case 'note':
                    return $this->log($encounter, $user, $actor, $target, 'note', trim((string) ($input['notes'] ?? '')) ?: '…');
            }
            throw ValidationException::withMessages(['action' => 'Unknown action.']);
        });
    }

    /** The target's reaction to a pending attack: defend with a die, or take the hit. */
    public function react(User $user, EncounterAction $action, ?string $die): EncounterAction
    {
        $encounter = $action->encounter;
        $target = $action->target;
        if (! $this->isOverseer($user, $encounter) && ! ($target && $this->controls($user, $target))) {
            abort(403);
        }

        return DB::transaction(function () use ($user, $action, $die, $target) {
            $locked = EncounterAction::whereKey($action->id)->lockForUpdate()->first();
            if ($locked->status !== EncounterAction::PENDING) {
                throw ValidationException::withMessages(['action' => 'Already resolved.']);
            }
            $attack = $locked->data;
            $targetChar = $target->character;
            if ($die && ! collect(Equipment::defenseOptions($targetChar))->pluck('die')->contains($die)) {
                throw ValidationException::withMessages(['die' => 'Pick one of your defense dice.']);
            }
            // defending is a reaction: one per round unless the Overseer gives more
            if ($die) {
                if (! $target->hasReaction()) {
                    throw ValidationException::withMessages(['die' => "{$targetChar->name} has no reactions left this round, so they have to take the hit."]);
                }
                $target->increment('reactions_used');
            }
            $defense = $this->combat->defend($attack, $die);
            $attack['defense'] = $defense;
            $name = $targetChar->name;
            $defText = $defense['die'] ? "{$name} defends with {$defense['die']} (+{$defense['rolled']} → {$defense['result']})" : "{$name} takes it";
            if (! $defense['hit']) {
                $locked->update(['status' => EncounterAction::DONE, 'data' => $attack, 'summary' => $locked->summary." {$defText}: the attack misses!"]);

                return $locked;
            }
            $location = $attack['called'] ?: Combat::locationFromRoll($attack['roll']['d100'], $targetChar);
            $damage = $this->combat->rollDamage($attack['damage'], (bool) $attack['roll']['critical']);
            $report = Combat::applyDamage($targetChar, $location, max(0, $damage['total']), true, $user->id);
            $attack['damage_roll'] = $damage;
            $attack['location'] = $location;
            $attack['report'] = $report;
            $hit = $report[0] ?? null;
            $crit = $attack['roll']['critical'] ? 'Critical hit! ' : '';
            $text = "{$defText}: {$crit}hit to the {$hit['location']} for {$damage['total']}"
                .($hit['soaked'] ? " ({$hit['soaked']} soaked by {$hit['armour']}, {$hit['taken']} to HP)" : '')
                .($hit['crippled'] ? " — {$hit['location']} crippled!" : '').'.';
            $locked->update(['status' => EncounterAction::DONE, 'data' => $attack, 'summary' => $locked->summary.' '.$text]);

            return $locked;
        });
    }

    public function log(Encounter $encounter, User $user, ?Combatant $actor, ?Combatant $target, string $type, string $summary, ?array $data = null, string $status = EncounterAction::DONE): EncounterAction
    {
        return $encounter->actions()->create([
            'user_id' => $user->id, 'actor_id' => $actor?->id, 'target_id' => $target?->id,
            'type' => $type, 'status' => $status, 'summary' => $summary, 'data' => $data,
        ]);
    }
}
