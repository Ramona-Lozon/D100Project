<?php

namespace App\Services;

use App\Game\Combat;
use App\Game\Dice;
use App\Http\Controllers\AdjustController;
use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Combatant;
use App\Models\Encounter;
use App\Models\EncounterAction;
use App\Models\Item;
use App\Models\User;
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
    public const PLAYER_ACTIONS = ['give', 'assist', 'ride', 'dismount', 'use_item'];

    public const OVERSEER_ACTIONS = ['effect', 'remove_effect', 'damage', 'heal', 'rads', 'new_item', 'note'];

    public function __construct(private Dice $dice, private ItemTransferService $items) {}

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
        if ($actor && in_array($action, self::PLAYER_ACTIONS, true)) {
            TurnService::mustBeUp($actor); // the Overseer's own actions (heal, effects…) still work on them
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
            $encounter->update(['current_combatant_id' => $next?->id, 'interrupted_id' => null]);
            if ($next) {
                self::freshTurn($next);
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
        if (! self::canActThisRound($encounter, $combatant)) {
            throw ValidationException::withMessages(['pick' => "It's the surprise round: only the {$encounter->surprise_team} team acts."]);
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
        if ($encounter->interrupted_id) {
            // a held turn is over: back to the turn it interrupted (their status dice already ticked)
            DB::transaction(function () use ($user, $encounter, $current) {
                $current->update(['acted' => true]);
                $back = Combatant::with('character')->find($encounter->interrupted_id);
                $encounter->update(['current_combatant_id' => $back?->id, 'interrupted_id' => null]);
                $this->log($encounter, $user, $current, $back, 'turn', "{$current->character->name} is done.".($back ? " Back to {$back->character->name}'s turn." : ''));
                if (! $back) {
                    $this->advanceSide($encounter->fresh(), $user, $current->side());
                }
            });

            return;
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
        $waiting = $encounter->combatants()->with('character', 'encounter')->where('acted', false)->get()
            ->filter(fn ($c) => self::canActThisRound($encounter, $c))->groupBy(fn ($c) => $c->side());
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

    /** Everyone has acted: next round. */
    private function newRound(Encounter $encounter, User $user): void
    {
        $this->beginRound($encounter, $user);
        $sides = $encounter->combatants()->with('character', 'encounter')->get()->map(fn ($c) => $c->side())->unique();
        $encounter->update([
            'current_combatant_id' => null,
            'next_side' => $encounter->initiative === 'alternating' ? ($sides->contains('players') ? 'players' : 'overseer') : null,
        ]);
        $this->log($encounter, $user, null, null, 'round', "Round {$encounter->round} begins.".($encounter->initiative === 'alternating' ? ' Players pick first.' : ''));
    }

    /**
     * Start the next round: acted flags, bonus actions and reactions reset, and held AP that was never
     * used is lost. The surprise round (round 0) ends here too.
     */
    private function beginRound(Encounter $encounter, User $user): void
    {
        $lost = $encounter->combatants()->with('character')->whereNotNull('held_ap')->get();
        foreach ($lost as $c) {
            $this->log($encounter, $user, $c, null, 'turn', "{$c->character->name}'s held AP ({$c->held_ap}) is lost: the round is over.");
        }
        $encounter->combatants()->update(['acted' => false, 'bonus_used' => 0, 'reactions_used' => 0, 'held_ap' => null, 'held_request' => false]);
        $encounter->increment('round');
        $encounter->update(['surprise_team' => null, 'interrupted_id' => null]);
    }

    /**
     * The encounter ends: the green team (the party) gets the XP of every downed enemy, split evenly between
     * the green team's characters and NPCs, rounded up. Enemies already paid for (an encounter ended,
     * resumed and ended again) aren't counted twice.
     *
     * @return string|null what was given, for the Overseer
     */
    public function awardXp(Encounter $encounter, User $user): ?string
    {
        $all = $encounter->combatants()->with('character')->get();
        $paid = $encounter->xp_awarded ?? [];
        $fallen = $all->filter(fn ($c) => $c->team !== 'green' && ! in_array($c->id, $paid, true) && Combat::isDowned($c->character));
        $party = $all->filter(fn ($c) => $c->team === 'green' && in_array($c->character->kind, [Character::PC, Character::NPC], true));
        $total = (int) $fallen->sum(fn ($c) => (int) $c->character->xp_value);
        if ($fallen->isEmpty() || $party->isEmpty()) {
            return null;
        }
        $each = (int) ceil($total / $party->count());
        DB::transaction(function () use ($encounter, $user, $fallen, $party, $total, $each, $paid) {
            foreach ($party as $c) {
                $c->character->increment('xp', $each);
            }
            $encounter->update(['xp_awarded' => [...$paid, ...$fallen->pluck('id')->all()]]);
            $this->log($encounter, $user, null, null, 'xp',
                'XP for '.$fallen->map(fn ($c) => "{$c->character->name} (".(int) $c->character->xp_value.')')->implode(', ')
                ." = {$total} XP: {$each} each for ".$party->map(fn ($c) => $c->character->name)->implode(', ').'.');
        });

        return $total > 0 ? "{$each} XP each for the green team ({$total} XP from ".$fallen->count().' downed).' : null;
    }

    /** A new turn: all their AP back, no movement bought yet. */
    public static function freshTurn(Combatant $c): void
    {
        // aim, a charged weapon and a rested/mounted gun carry over; "attacked this turn" doesn't
        $prep = array_diff_key($c->prep ?? [], ['attacked' => true, 'offhand_used' => true, 'pushing' => true]);
        $c->update(['ap_spent' => 0, 'move_walk' => 0, 'move_run' => 0, 'move_shared' => 0, 'held_ap' => null, 'held_request' => false, 'prep' => $prep ?: null]);
        // Recharging (#) weapons refill themselves, up to a full magazine
        foreach ($c->character->items()->with('item')->where('category', 'Weapons')->whereNotNull('loaded')->get() as $w) {
            $info = \App\Game\Ammo::info($w);
            if ($info && $info['capacity'] && preg_match('/recharging\s*\(?\s*(\d+)/', \App\Game\Hands::properties($w), $m)) {
                $w->update(['loaded' => min($info['capacity'], $w->loaded + (int) $m[1])]);
            }
        }
    }

    /** In the surprise round only the surprise team takes turns. */
    public static function canActThisRound(Encounter $encounter, Combatant $c): bool
    {
        return ! $encounter->inSurpriseRound() || $c->team === $encounter->surprise_team;
    }

    /**
     * Give one team a surprise round (VDSG: Surprise Rounds): before round 1, only that team acts, in any
     * order. Then round 1 starts as normal for everyone.
     */
    public function surprise(User $user, Encounter $encounter, ?string $team): void
    {
        if (! $this->isOverseer($user, $encounter)) {
            abort(403);
        }
        $started = $encounter->round > 1 || $encounter->current_combatant_id || $encounter->combatants()->where('acted', true)->exists();
        if ($team === null) {
            if ($encounter->inSurpriseRound() && ! $started) {
                $encounter->update(['surprise_team' => null, 'round' => 1]);
                $this->log($encounter, $user, null, null, 'round', 'No surprise round after all. Round 1 begins.');
            }

            return;
        }
        if ($started || $encounter->round > 1) {
            throw ValidationException::withMessages(['surprise' => 'A surprise round can only be given before anyone has acted.']);
        }
        $theirs = $encounter->combatants()->with('character', 'encounter')->where('team', $team)->get();
        if ($theirs->isEmpty()) {
            throw ValidationException::withMessages(['surprise' => "Nobody is on the {$team} team."]);
        }
        $encounter->update([
            'surprise_team' => $team, 'round' => 0,
            'next_side' => $encounter->initiative === 'alternating' ? ($theirs->contains(fn ($c) => $c->side() === 'players') ? 'players' : 'overseer') : null,
        ]);
        $this->log($encounter, $user, null, null, 'round', 'Surprise round! The '.ucfirst($team).' team acts first: '.$theirs->map(fn ($c) => $c->character->name)->implode(', ').'. Everyone else waits for round 1.');
    }

    /** Spend a bonus action (one per round unless the Overseer gives more). */
    public function useBonus(User $user, Combatant $combatant): void
    {
        if (! $this->isOverseer($user, $combatant->encounter) && ! $this->controls($user, $combatant)) {
            abort(403);
        }
        TurnService::mustBeUp($combatant);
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
        $remaining = $encounter->combatants->filter(fn ($c) => ! $c->acted && $c->id !== $currentId && self::canActThisRound($encounter, $c));
        if ($remaining->isEmpty()) {
            if ($encounter->current) {
                $encounter->current->update(['acted' => true]);
                Combat::tick($encounter->current->character, 'end');
            }
            $this->beginRound($encounter, $user);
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
     * @return EncounterAction the log entry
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
    public function log(Encounter $encounter, User $user, ?Combatant $actor, ?Combatant $target, string $type, string $summary, ?array $data = null, string $status = EncounterAction::DONE): EncounterAction
    {
        return $encounter->actions()->create([
            'user_id' => $user->id, 'actor_id' => $actor?->id, 'target_id' => $target?->id,
            'type' => $type, 'status' => $status, 'summary' => $summary, 'data' => $data,
        ]);
    }
}
