<?php

namespace App\Game;

use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Combatant;

/**
 * The ways a weapon can be used in an attack (VDSG: Actions in Combat, Weapons tab), with what each costs.
 *
 * Melee: swing (one or two hands), charge (movement AP pays for the attack, 1d10 bonus), throw,
 * off-hand bonus swing. Ranged: single, burst (1d10 bonus, bullet dice), run & gun (movement AP pays,
 * 1d10 penalty walking / 2d10 running), and firing two guns at once. Anything else held: improvised melee
 * (1d4 one hand, 1d6 two hands, 3 AP) or an improvised throw.
 *
 * Each mode: key, label, ap, share (null | walk | any: movement AP that can pay for it), skill, damage
 * (null = the weapon's), tags (checklist keys added automatically), bullets, thrown, bonus (uses the
 * bonus attack), dual (fires the off-hand gun too), blocked (why it can't be used now), note.
 */
class WeaponModes
{
    public const IMPROVISED_AP = 3;

    /** @return array<int, array> */
    public static function for(Combatant $c, ?CharacterItem $item, string $skill): array
    {
        $closeIn = in_array($skill, ['Melee', 'Unarmed'], true);
        if (! $item) {
            return self::withCharge($c, [self::mode('single', 'Attack', null)], $closeIn); // hand-to-hand, vehicles
        }
        $kind = Hands::kind($item);
        if ($kind === 'object' || ($item->data['improvised'] ?? false)) {
            return self::improvised($c, $item);
        }
        if ($item->isNatural() || $kind === 'unarmed') {
            return self::withCharge($c, [self::mode('single', 'Attack', Hands::attackAp($item))], $closeIn);
        }

        return match ($kind) {
            'melee' => self::melee($c, $item),
            'ranged' => self::ranged($c, $item),
            default => [self::mode('single', 'Attack', Hands::attackAp($item))], // explosives, throwing weapons
        };
    }

    private static function mode(string $key, string $label, ?int $ap, array $extra = []): array
    {
        return ['key' => $key, 'label' => $label, 'ap' => $ap, 'share' => null, 'skill' => null, 'damage' => null,
            'tags' => [], 'bullets' => 1, 'thrown' => false, 'bonus' => false, 'dual' => false, 'blocked' => null, 'note' => null, ...$extra];
    }

    /** A charge attack: the AP spent moving towards the target pays for the attack, +1d10 to hit. Melee and unarmed only. */
    private static function withCharge(Combatant $c, array $modes, bool $allowed): array
    {
        if (! $allowed) {
            return $modes;
        }
        $modes[] = self::mode('charge', 'Charging attack', $modes[0]['ap'], [
            'share' => 'any', 'tags' => ['charge'],
            'blocked' => $c->sharedMovement(true) > 0 ? null : 'Buy movement towards the target first: its AP pays for the attack.',
            'note' => 'Movement AP this turn pays for the attack, +1d10 to hit.',
        ]);

        return $modes;
    }

    private static function melee(Combatant $c, CharacterItem $item): array
    {
        $char = $c->character;
        $ap = Hands::ap($item) ?? ['one' => 3, 'two' => 3, 'thrown' => null];
        [$min, $max] = Hands::hands($item);
        $two = Hands::versatileDice($item);
        $held = $item->held;
        // can they use it in two hands right now? (held in both, or the other hand is free)
        $otherHand = $held === Hands::OFF ? Hands::MAIN : Hands::OFF;
        $twoFree = $held === Hands::BOTH || ($held ? ! Hands::cantHold($char, $item, Hands::BOTH) : Hands::freeHandFor($char, $item) && ! Hands::cantHold($char, $item, Hands::BOTH));
        $modes = [];
        $moved = $c->sharedMovement(true);

        if ($min === 1) {
            $modes[] = self::mode('swing', 'Swing (one hand)', $ap['one'] ?? $ap['two']);
        }
        if ($max === 2) {
            $modes[] = self::mode('swing2', $min === 2 ? 'Swing' : 'Swing (two hands)', $ap['two'] ?? $ap['one'], [
                'damage' => $min === 1 ? $two : null,
                'hands' => Hands::BOTH,
                'blocked' => $twoFree ? null : 'Needs both hands free.',
                'note' => $min === 1 && $two ? "Two-handed damage: {$two}." : null,
            ]);
        }
        $base = $modes[0];
        $modes[] = self::mode('charge', 'Charging attack', $base['ap'], [
            'share' => 'any', 'tags' => ['charge'], 'damage' => $base['damage'], 'hands' => $base['hands'] ?? null,
            'blocked' => $moved > 0 ? $base['blocked'] : 'Buy movement towards the target first: its AP pays for the attack.',
            'note' => 'Movement AP this turn pays for the attack, +1d10 to hit.',
        ]);
        if ($ap['thrown'] ?? null) {
            $modes[] = self::mode('thrown', 'Throw it', $ap['thrown'], ['skill' => 'Throw', 'thrown' => true, 'note' => 'It lands near the target.']);
        }
        if ($held === Hands::OFF) {
            $modes[] = self::offHand($c, $item, $ap['one'] ?? 3);
        }

        return $modes;
    }

    /**
     * A swing with the off-hand weapon as a bonus attack: no AP, after attacking this turn. It uses the bonus
     * action, and has the 1d10 off-hand penalty, unless they're Ambidextrous (one free bonus attack a turn).
     */
    private static function offHand(Combatant $c, CharacterItem $item, int $ap): array
    {
        $ambi = Hands::ambidextrous($c->character);
        $prep = $c->prep ?? [];
        $blocked = match (true) {
            ! ($prep['attacked'] ?? false) => 'Attack with your main weapon first this turn.',
            $ambi && ! ($prep['offhand_used'] ?? false) => null,
            $c->bonus_used >= $c->bonus_actions => 'No bonus action left.',
            default => null,
        };

        return self::mode('off_hand', 'Off-hand bonus swing', 0, [
            'bonus' => true, 'blocked' => $blocked,
            'note' => $ambi && ! ($prep['offhand_used'] ?? false) ? 'Ambidextrous: free, no bonus action used.' : 'Uses the bonus action.',
        ]);
    }

    private static function ranged(Combatant $c, CharacterItem $item): array
    {
        $char = $c->character;
        $ap = Hands::ap($item) ?? ['single' => 3, 'burst' => null];
        $bullets = self::burstSize($item);
        $moved = $c->sharedMovement(true);
        $running = $c->move_run > 0;
        $other = self::otherGun($c, $item);
        $modes = [];
        if ($ap['single'] !== null) {
            $modes[] = self::mode('single', 'Single shot', $ap['single']);
        }
        if ($bullets > 1 && $ap['burst'] !== null) {
            $modes[] = self::mode('burst', "Burst ({$bullets} shots)", $ap['burst'], [
                'tags' => ['burst'], 'bullets' => $bullets, 'note' => 'One bullet lands on a hit; bullet dice decide the rest. You can\'t aim a burst.',
            ]);
        }
        $first = $modes[0] ?? self::mode('single', 'Single shot', 3);
        $modes[] = self::mode('run_gun', 'Run & gun', $first['ap'], [
            'share' => 'any', 'tags' => [$running ? 'run_gun' : 'run_gun_walk'], 'bullets' => $first['bullets'],
            'blocked' => $moved < 1 ? 'Buy movement first: its AP pays for the shot.' : null,
            'note' => 'Movement AP this turn pays for the shot: 1d10 penalty walking, 2d10 if they ran.',
        ]);
        if ($other) {
            $ambi = Hands::ambidextrous($char);
            $note = $ambi ? 'Ambidextrous: both guns fire for one gun\'s AP.' : "Costs both guns' AP; the off-hand gun has a 1d10 penalty.";
            foreach ($modes as $m) {
                if (in_array($m['key'], ['single', 'burst', 'run_gun'], true)) {
                    $modes[] = [...$m, 'key' => "dual_{$m['key']}", 'label' => "{$m['label']}: both guns", 'dual' => true, 'note' => trim(($m['note'] ?? '').' '.$note)];
                }
            }
        }

        return $modes;
    }

    /** Anything held that isn't a weapon: improvised melee (1d4 / 1d6 in two hands) or thrown, 3 AP. */
    private static function improvised(Combatant $c, CharacterItem $item): array
    {
        $dice = $item->held === Hands::BOTH ? '1d6' : '1d4';

        return [
            self::mode('improvised', 'Improvised melee', self::IMPROVISED_AP, ['skill' => 'Melee', 'damage' => $dice]),
            self::mode('improvised_throw', 'Improvised throw', self::IMPROVISED_AP, ['skill' => 'Throw', 'damage' => $dice, 'thrown' => true, 'note' => 'It lands near the target.']),
        ];
    }

    /** "1/3", "1-3", "-/12" → 3, 12; 1 when the weapon has no burst. */
    public static function burstSize(CharacterItem $item): int
    {
        $stats = $item->stats();
        $rof = (string) ($stats['rate of fire'] ?? $stats['rof'] ?? '');
        $parts = preg_split('/\s*\/\s*|(?<=\d)\s*-\s*(?=\d)/', $rof);

        return isset($parts[1]) && preg_match('/(\d+)/', $parts[1], $m) ? max(1, (int) $m[1]) : 1;
    }

    /** Heavy (#): the Strength needed; 0 when there's none. */
    public static function heavy(CharacterItem $item): int
    {
        return preg_match('/heavy\s*\(?\s*(\d+)/', Hands::properties($item), $m) ? (int) $m[1] : 0;
    }

    /** Heavy (#/m): it has a deployable mount. */
    public static function hasMount(CharacterItem $item): bool
    {
        return (bool) preg_match('/heavy\s*\(?\s*\d+\s*\/\s*m/', Hands::properties($item)) || str_contains(Hands::properties($item), 'bipod');
    }

    /** Not strong enough for a Heavy (#) weapon. */
    public static function tooHeavy(Character $char, CharacterItem $item): bool
    {
        $need = self::heavy($item);

        return $need > 0 && (int) ($char->abilities['S'] ?? 5) < $need;
    }

    /**
     * Using a weapon without meeting its requirements (Strength for Heavy weapons): allowed, with a 3d10
     * penalty on every attack roll. A deployed mount takes the weight, so mounted there's no penalty.
     */
    public static function unfit(Combatant $c, CharacterItem $item): ?string
    {
        if (! self::tooHeavy($c->character, $item) || self::mounted($c, $item)) {
            return null;
        }

        return 'needs Strength '.self::heavy($item).(self::hasMount($item) ? ' (or mount it)' : '');
    }

    public static function mounted(Combatant $c, CharacterItem $item): bool
    {
        return ($c->prep['mounted'] ?? null) === $item->id;
    }

    /** The gun in the other hand, for dual wielding (this one in the dominant hand). */
    public static function otherGun(Combatant $c, CharacterItem $item): ?CharacterItem
    {
        if ($item->held !== Hands::MAIN) {
            return null;
        }
        $off = Hands::held($c->character)['off'];

        return $off && $off->held === Hands::OFF && Hands::kind($off) === 'ranged' ? $off : null;
    }

    /**
     * Charge (#/#d#/#): AP per level, dice per level, and the most dice it can hold.
     *
     * @return array{ap:int, dice:string, count:int, size:int, max:int}|null
     */
    public static function charge(CharacterItem $item): ?array
    {
        if (! preg_match('/charg(?:e|ing)\s*\(\s*(\d+)\s*\/\s*(\d*)d(\d+)(?:\s*\/\s*(\d+))?\s*\)/', Hands::properties($item), $m)) {
            return null;
        }
        $count = (int) ($m[2] ?: 1);

        return ['ap' => (int) $m[1], 'dice' => "{$count}d{$m[3]}", 'count' => $count, 'size' => (int) $m[3], 'max' => (int) ($m[4] ?? $count * 4)];
    }

    /** Loading (#) or Loading (#/#): AP to reload. Plain "Loading": the reload is part of the attack (null). */
    public static function reloadAp(CharacterItem $item): ?int
    {
        $props = Hands::properties($item);
        if (preg_match('/loading\s*\(\s*(\d+)(?:\s*\/\s*(\d+))?\s*\)/', $props, $m)) {
            return (int) $m[1];
        }

        return str_contains($props, 'loading') ? null : 3;
    }

    /** Long guns (and big guns) can be rested on a surface. */
    public static function canRest(CharacterItem $item): bool
    {
        return in_array(Hands::skill($item), ['Long Guns', 'Big Guns'], true);
    }
}
