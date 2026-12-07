<?php

namespace App\Services;

use App\Game\Combat;
use App\Game\Dice;
use App\Game\Hands;
use App\Game\Vdsg;
use App\Models\Character;
use App\Models\Combatant;
use App\Models\Contest;
use App\Models\EncounterAction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Grapple, push, throw and drag (VDSG: Grapple; the Overseer's Push rules).
 *
 * Grapple (6 AP, adjacent): the attacker's Unarmed check against the target's choice of Unarmed,
 * Coordination or Dodge. The attacker needs to succeed with more levels of success than the target.
 * - Attacker wins: the target is Grappled and Restrained, and the attacker has supremacy.
 * - Target wins with Unarmed: the target gets supremacy over the attacker instead.
 * - Target wins with Coordination: they slip out. With Dodge: they're never touched.
 * - Both fail: nothing happens.
 * The bigger of the two gets 1d6 per size class of difference.
 *
 * With supremacy they can drag the grappled character (movement costs double), throw them (Strength in
 * feet), or let go. The grappled character can try to break free (a contested grapple, 6 AP).
 *
 * Push (3 AP): the attacker's Strength check against the target's choice of Strength or Agility. If the
 * attacker wins, the 3 AP come back and they can spend AP moving the target at double the AP cost of
 * walking. If the target wins, the AP is lost.
 */
class ContestService
{
    public const GRAPPLE_AP = 6;

    public const PUSH_AP = 3;

    public const THROW_AP = 3;   // throwing someone: like throwing an item

    public const ESCAPE_AP = 6;  // breaking free is a contested grapple

    private const SIZES = ['miniscule', 'tiny', 'small', 'medium', 'large', 'huge', 'gargantuan', 'colossal'];

    public function __construct(private Dice $dice, private TurnService $turns, private EncounterService $encounters) {}

    // ------------------------------------------------------------------ starting

    public function start(User $user, Combatant $attacker, Combatant $target, string $kind): Contest
    {
        $this->turns->mustAct($user, $attacker);
        $char = $attacker->character;
        if ($attacker->id === $target->id) {
            throw ValidationException::withMessages(['contest' => "{$char->name} can't do that to themselves."]);
        }
        if ($this->held($char)) {
            throw ValidationException::withMessages(['contest' => "{$char->name} is held and can't do that until they're free."]);
        }
        if ($attacker->encounter->contests()->where('status', Contest::WAITING)->where('attacker_id', $attacker->id)->exists()) {
            throw ValidationException::withMessages(['contest' => "{$char->name} is already waiting on {$target->character->name}'s answer."]);
        }
        $ap = $kind === 'grapple' ? self::GRAPPLE_AP : self::PUSH_AP;

        return DB::transaction(function () use ($user, $attacker, $target, $kind, $ap, $char) {
            $this->turns->spend($attacker, $ap);
            $contest = Contest::create([
                'encounter_id' => $attacker->encounter_id, 'kind' => $kind, 'attacker_id' => $attacker->id, 'target_id' => $target->id,
                'user_id' => $user->id, 'status' => Contest::WAITING, 'ap' => $ap,
            ]);
            $verb = $kind === 'grapple' ? 'tries to grab' : 'tries to push';
            $this->encounters->log($attacker->encounter, $user, $attacker, $target, 'contest',
                "{$char->name} {$verb} {$target->character->name} ({$ap} AP). Waiting for {$target->character->name}'s side to resist.", null, EncounterAction::PENDING);

            return $contest;
        });
    }

    /** What the target can resist with, and their chance. */
    public static function options(Contest $contest): array
    {
        $t = $contest->target->character;
        if ($contest->kind === 'push') {
            return [
                ['key' => 'S', 'label' => 'Strength', 'total' => Vdsg::checkPercent((int) ($t->abilities['S'] ?? 5))],
                ['key' => 'A', 'label' => 'Agility', 'total' => Vdsg::checkPercent((int) ($t->abilities['A'] ?? 5))],
            ];
        }

        return array_map(fn ($s) => ['key' => $s, 'label' => $s === 'Dodge' ? 'Dodge (Agility)' : $s, 'total' => self::resistTotal($t, $s), 'means' => match ($s) {
            'Unarmed' => 'Win and you grab them instead',
            'Coordination' => 'Win and you slip out of their grip',
            default => 'Win and they never touch you',
        }], ['Unarmed', 'Coordination', 'Dodge']);
    }

    /** Unarmed and Coordination are skills; there's no Dodge skill, so a dodge is an Agility check. */
    public static function resistTotal(Character $c, string $with): int
    {
        return $with === 'Dodge' ? Vdsg::checkPercent((int) ($c->abilities['A'] ?? 5)) : Combat::skillTotal($c, $with);
    }

    /** The Overseer, or whoever plays the target. */
    public function canRespond(User $user, Contest $contest): bool
    {
        return $this->encounters->isOverseer($user, $contest->encounter) || $contest->target->character->user_id === $user->id;
    }

    // ------------------------------------------------------------------ resolving

    public function respond(User $user, Contest $contest, string $with): Contest
    {
        if (! $this->canRespond($user, $contest)) {
            abort(403);
        }

        return DB::transaction(function () use ($user, $contest, $with) {
            $contest = Contest::whereKey($contest->id)->lockForUpdate()->with('attacker.character', 'target.character', 'encounter')->first();
            if ($contest->status !== Contest::WAITING) {
                throw ValidationException::withMessages(['contest' => 'That has already been rolled.']);
            }
            $option = collect(self::options($contest))->firstWhere('key', $with)
                ?? throw ValidationException::withMessages(['contest' => 'Pick one of the listed ways to resist.']);
            $a = $contest->attacker;
            $t = $contest->target;
            [$aBonus, $tBonus] = $contest->kind === 'grapple' ? $this->sizeDice($a->character, $t->character) : [[], []];
            $attackerTarget = $contest->kind === 'push'
                ? Vdsg::checkPercent((int) ($a->character->abilities['S'] ?? 5))
                : Combat::skillTotal($a->character, 'Unarmed');
            $mine = $this->dice->check($attackerTarget, (int) ($a->character->abilities['L'] ?? 5), $aBonus);
            $theirs = $this->dice->check($option['total'], (int) ($t->character->abilities['L'] ?? 5), $tBonus);
            $winner = self::winner($mine, $theirs);

            $an = $a->character->name;
            $tn = $t->character->name;
            $rolls = "{$an} {$mine['result']} vs {$mine['target']}% ({$mine['outcome']}), {$tn} {$option['label']} {$theirs['result']} vs {$theirs['target']}% ({$theirs['outcome']})";
            if ($contest->kind === 'grapple') {
                $text = match (true) {
                    $winner === 'attacker' => $this->grab($a, $t, $user) ?: "{$an} grabs {$tn}: they're grappled and restrained.",
                    $winner === 'target' && $with === 'Unarmed' => $this->grab($t, $a, $user) ?: "{$tn} turns it around and grabs {$an}!",
                    $winner === 'target' && $with === 'Coordination' => "{$tn} slips out of {$an}'s grip.",
                    $winner === 'target' => "{$tn} dodges: {$an} never touches them.",
                    default => "{$an} and {$tn} both fumble it: no grapple.",
                };
            } else {
                if ($winner === 'attacker') {
                    $a->update(['ap_spent' => max(0, $a->ap_spent - $contest->ap)]);
                    $this->setPrep($a, ['pushing' => $t->id]);
                }
                $text = $winner === 'attacker'
                    ? "{$an} shoves {$tn} back. The ".self::PUSH_AP.' AP come back, and moving them costs double AP.'
                    : "{$tn} holds their ground: the push fails.";
            }
            $contest->update(['status' => Contest::RESOLVED, 'result' => ['attacker' => $mine, 'target' => $theirs, 'with' => $option['label'], 'winner' => $winner, 'text' => $text]]);
            $contest->encounter->actions()->where('type', 'contest')->where('actor_id', $a->id)->where('status', EncounterAction::PENDING)->update(['status' => EncounterAction::DONE]);
            $this->encounters->log($contest->encounter, $user, $a, $t, 'contest', "{$text} ({$rolls})", $contest->result);

            return $contest;
        });
    }

    /** The attacker has to succeed and get more levels of success than the target; a tie goes to the target. */
    public static function winner(array $attacker, array $target): ?string
    {
        return match (true) {
            $attacker['success'] && ! $target['success'] => 'attacker',
            $target['success'] && ! $attacker['success'] => 'target',
            ! $attacker['success'] => null,
            $attacker['critical'] && ! $target['critical'] => 'attacker',
            $target['critical'] && ! $attacker['critical'] => 'target',
            $attacker['levels'] > $target['levels'] => 'attacker',
            default => 'target',
        };
    }

    /** 1d6 for every size class the bigger one has over the other: [attacker's dice, target's dice]. */
    private function sizeDice(Character $a, Character $t): array
    {
        $size = fn (Character $c) => array_search(strtolower(strtok(trim((string) ($c->npc_data['size'] ?? $c->phenotype()?->size ?? 'medium')), ' (')), self::SIZES, true);
        $diff = ((int) ($size($a) === false ? 3 : $size($a))) - ((int) ($size($t) === false ? 3 : $size($t)));

        return [$diff > 0 ? array_fill(0, $diff, 6) : [], $diff < 0 ? array_fill(0, -$diff, 6) : []];
    }

    /** $holder grabs $held: Grappled + Restrained on them, supremacy noted on the holder. */
    private function grab(Combatant $holder, Combatant $held, User $user): ?string
    {
        $this->release($holder); // one grapple at a time
        foreach (['grappled', 'restrained'] as $key) {
            if (! $held->character->statusEffects()->where('key', $key)->exists()) {
                Combat::addEffect($held->character, $key, $user->id, null, "by {$holder->character->name}");
            }
        }
        $this->setPrep($holder, ['grappling' => $held->id]);

        return null;
    }

    private function setPrep(Combatant $c, array $changes): void
    {
        $c->update(['prep' => array_filter([...($c->prep ?? []), ...$changes], fn ($v) => $v !== null) ?: null]);
    }

    /** Whoever this combatant is holding, if anyone. */
    public static function grappling(Combatant $c): ?Combatant
    {
        $id = $c->prep['grappling'] ?? null;

        return $id ? Combatant::with('character')->find($id) : null;
    }

    private function held(Character $char): bool
    {
        return $char->statusEffects()->whereIn('key', ['grappled', 'restrained'])->exists();
    }

    /** Let go of whoever they're holding. */
    public function release(Combatant $holder): ?Combatant
    {
        $held = self::grappling($holder);
        if ($held) {
            $held->character->statusEffects()->whereIn('key', ['grappled', 'restrained'])->delete();
        }
        $prep = $holder->prep ?? [];
        unset($prep['grappling']);
        $holder->update(['prep' => $prep ?: null]);

        return $held;
    }

    // ------------------------------------------------------------------ with supremacy

    /** Let go (free). */
    public function letGo(User $user, Combatant $c): void
    {
        $this->turns->mustAct($user, $c, onTurn: false);
        $held = $this->release($c) ?? throw ValidationException::withMessages(['contest' => "{$c->character->name} isn't holding anyone."]);
        $this->encounters->log($c->encounter, $user, $c, $held, 'contest', "{$c->character->name} lets go of {$held->character->name}.");
    }

    /**
     * Throw the grappled character Strength feet (3 AP). The grapple ends. Thrown against their will, they
     * take 1d6 damage for every 1" (5ft) they're thrown and land prone, unless they pass an Agility check.
     * The damage lands on a hit location rolled on the chart, and armour soaks it as usual.
     */
    public function throwHeld(User $user, Combatant $c): void
    {
        $this->turns->mustAct($user, $c);
        $held = self::grappling($c) ?? throw ValidationException::withMessages(['contest' => "{$c->character->name} isn't holding anyone."]);
        $feet = (int) ($c->character->abilities['S'] ?? 5);
        $inches = max(1, intdiv($feet, 5));
        $victim = $held->character;
        $text = DB::transaction(function () use ($user, $c, $held, $victim, $feet, $inches) {
            $this->turns->spend($c, self::THROW_AP);
            $this->release($c);
            $check = $this->dice->check(Vdsg::checkPercent((int) ($victim->abilities['A'] ?? 5)), (int) ($victim->abilities['L'] ?? 5));
            $line = "{$c->character->name} throws {$victim->name} ".self::inches($feet).' ('.self::THROW_AP.' AP).';
            if ($check['success']) {
                return "{$line} {$victim->name} lands on their feet (Agility {$check['result']} vs {$check['target']}%).";
            }
            $damage = $this->dice->expression("{$inches}d6")['total'];
            $location = Combat::locationFromRoll($this->dice->die(100), $victim);
            $report = Combat::applyDamage($victim->refresh(), $location, $damage, true, $user->id);
            if (! $victim->statusEffects()->where('key', 'prone')->exists()) {
                Combat::addEffect($victim, 'prone', $user->id);
            }
            $taken = array_sum(array_column($report, 'taken'));
            $soaked = array_sum(array_column($report, 'soaked'));
            $crippled = array_column(array_filter($report, fn ($r) => $r['crippled']), 'location');
            $dropped = TurnService::dropFromCrippledHands($c->encounter, $victim);

            return "{$line} {$victim->name} fails the Agility check ({$check['result']} vs {$check['target']}%), lands prone and takes {$damage} ({$inches}d6) to the "
                .($report[0]['location'] ?? $location).($soaked ? " ({$soaked} soaked, {$taken} to HP)" : '')
                .($crippled ? ' — '.implode(', ', $crippled).' crippled!' : '').'.'
                .($dropped ? ' They drop '.implode(' and ', $dropped).'.' : '');
        });
        $this->encounters->log($c->encounter, $user, $c, $held, 'contest', $text);
    }

    /** Feet as inches on the map (1" = 5ft): 5 → 1" (5ft), 12 → 2.4" (12ft). */
    public static function inches(int $feet): string
    {
        return rtrim(rtrim(number_format($feet / 5, 1, '.', ''), '0'), '.')."\" ({$feet}ft)";
    }

    /** Drag the grappled character along: walking at double the AP cost. */
    public function drag(User $user, Combatant $c, int $ap): void
    {
        $this->turns->mustAct($user, $c);
        $held = self::grappling($c) ?? throw ValidationException::withMessages(['contest' => "{$c->character->name} isn't holding anyone."]);
        $this->turns->spend($c, $ap);
        $c->update(['move_walk' => $c->move_walk + $ap]);
        $inches = round(Hands::movement($c->character)['walk'] * $ap / 2, 1);
        $this->encounters->log($c->encounter, $user, $c, $held, 'contest', "{$c->character->name} drags {$held->character->name} {$inches}\" (".($inches * 5)."ft) for {$ap} AP.");
    }

    /** After winning a push: move the target at double the AP cost of walking. */
    public function pushMove(User $user, Combatant $c, int $ap): void
    {
        $this->turns->mustAct($user, $c);
        $id = $c->prep['pushing'] ?? throw ValidationException::withMessages(['contest' => 'Win a push first.']);
        $target = Combatant::with('character')->findOrFail($id);
        $this->turns->spend($c, $ap);
        $inches = round(Hands::movement($c->character)['walk'] * $ap / 2, 1);
        $this->encounters->log($c->encounter, $user, $c, $target, 'contest', "{$c->character->name} pushes {$target->character->name} {$inches}\" (".($inches * 5)."ft) for {$ap} AP.");
    }

    /** Push an object out of the way: no contest, double the AP cost of walking. */
    public function pushObject(User $user, Combatant $c, string $object, int $ap): void
    {
        $this->turns->mustAct($user, $c);
        $this->turns->spend($c, $ap);
        $inches = round(Hands::movement($c->character)['walk'] * $ap / 2, 1);
        $this->encounters->log($c->encounter, $user, $c, null, 'contest', "{$c->character->name} pushes {$object} {$inches}\" (".($inches * 5)."ft) for {$ap} AP.");
    }

    /**
     * The grappled character tries to break free: their Unarmed, Coordination or Dodge against the
     * holder's Unarmed (6 AP). Rolled straight away.
     */
    public function breakFree(User $user, Combatant $c, string $with): void
    {
        $this->turns->mustAct($user, $c);
        if (! in_array($with, ['Unarmed', 'Coordination', 'Dodge'], true)) {
            throw ValidationException::withMessages(['contest' => 'Break free with Unarmed, Coordination or Dodge.']);
        }
        $holder = $c->encounter->combatants()->with('character')->get()->first(fn ($x) => ($x->prep['grappling'] ?? null) === $c->id)
            ?? throw ValidationException::withMessages(['contest' => "Nobody is holding {$c->character->name}."]);
        DB::transaction(function () use ($user, $c, $with, $holder) {
            $this->turns->spend($c, self::ESCAPE_AP);
            [$mineDice, $theirDice] = $this->sizeDice($c->character, $holder->character);
            $mine = $this->dice->check(self::resistTotal($c->character, $with), (int) ($c->character->abilities['L'] ?? 5), $mineDice);
            $theirs = $this->dice->check(Combat::skillTotal($holder->character, 'Unarmed'), (int) ($holder->character->abilities['L'] ?? 5), $theirDice);
            $free = self::winner($mine, $theirs) === 'attacker';
            if ($free) {
                $this->release($holder);
            }
            $this->encounters->log($c->encounter, $user, $c, $holder, 'contest',
                ($free ? "{$c->character->name} breaks free of {$holder->character->name}!" : "{$c->character->name} can't break {$holder->character->name}'s grip.")
                ." ({$with} {$mine['result']} vs {$mine['target']}%, {$holder->character->name} Unarmed {$theirs['result']} vs {$theirs['target']}%)");
        });
    }

    /** For the page. */
    public function present(Contest $contest, User $user): array
    {
        return [
            'id' => $contest->id, 'kind' => $contest->kind, 'status' => $contest->status,
            'attacker' => ['id' => $contest->attacker_id, 'name' => $contest->attacker->character->name, 'team' => $contest->attacker->team],
            'target' => ['id' => $contest->target_id, 'name' => $contest->target->character->name, 'team' => $contest->target->team],
            'options' => self::options($contest),
            'can_respond' => $this->canRespond($user, $contest),
        ];
    }
}
