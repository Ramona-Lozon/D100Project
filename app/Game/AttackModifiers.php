<?php

namespace App\Game;

/**
 * Bonus and penalty dice for attack rolls, from the VDSG Rules tab: Common General / Ranged / Melee Attack
 * Modifiers, Point Blank & Long Range, Target Size, Vision, and the Aim, Charge, Burst Fire, Run & Gun,
 * Called Shot, Kneel and Prone actions.
 *
 * "applies" says which attacks list it: any, ranged (guns, bows, thrown) or melee (melee and unarmed).
 */
class AttackModifiers
{
    public const LIST = [
        // ---- bonuses ----
        'restrained' => ['label' => 'Against a restrained enemy', 'dice' => '3d10', 'side' => 'bonus', 'applies' => 'any'],
        'large' => ['label' => 'Large target', 'dice' => '1d6', 'side' => 'bonus', 'applies' => 'any'],
        'huge' => ['label' => 'Huge target', 'dice' => '2d6', 'side' => 'bonus', 'applies' => 'any'],
        'massive' => ['label' => 'Massive / Gargantuan target', 'dice' => '3d6', 'side' => 'bonus', 'applies' => 'any'],
        'colossal' => ['label' => 'Colossal target', 'dice' => '4d6', 'side' => 'bonus', 'applies' => 'any'],
        'elevated' => ['label' => 'Elevated position', 'dice' => '1d6', 'side' => 'bonus', 'applies' => 'any'],
        'point_blank' => ['label' => 'Point blank range', 'dice' => '2d10', 'side' => 'bonus', 'applies' => 'ranged'],
        'prone_close' => ['label' => 'Target prone, closer than 15ft (3")', 'dice' => '3d10', 'side' => 'bonus', 'applies' => 'ranged'],
        'kneeling_shooter' => ['label' => 'Shooter is kneeling', 'dice' => '1d6', 'side' => 'bonus', 'applies' => 'ranged'],
        'prone_shooter' => ['label' => 'Shooter is prone (not thrown)', 'dice' => '2d6', 'side' => 'bonus', 'applies' => 'ranged'],
        'rested' => ['label' => 'Rested weapon', 'dice' => '1d6', 'side' => 'bonus', 'applies' => 'ranged'],
        'stealth_shooter' => ['label' => 'Shooter in stealth', 'dice' => '1d10', 'side' => 'bonus', 'applies' => 'ranged'],
        'burst' => ['label' => 'Burst fire', 'dice' => '1d10', 'side' => 'bonus', 'applies' => 'ranged'],
        'aim_1' => ['label' => 'Aimed (1 AP)', 'dice' => '1d4', 'side' => 'bonus', 'applies' => 'ranged'],
        'aim_2' => ['label' => 'Aimed (2 AP)', 'dice' => '2d4', 'side' => 'bonus', 'applies' => 'ranged'],
        'aim_3' => ['label' => 'Aimed (3 AP)', 'dice' => '3d4', 'side' => 'bonus', 'applies' => 'ranged'],
        'prone_target_melee' => ['label' => 'Target prone', 'dice' => '3d10', 'side' => 'bonus', 'applies' => 'melee'],
        'stealth_melee' => ['label' => 'Attacker in stealth', 'dice' => '3d10', 'side' => 'bonus', 'applies' => 'melee'],
        'charge' => ['label' => 'Charge', 'dice' => '1d10', 'side' => 'bonus', 'applies' => 'melee'],
        'blind_target' => ['label' => 'Target is blinded', 'dice' => '3d10', 'side' => 'bonus', 'applies' => 'melee'],

        // ---- penalties ----
        'called' => ['label' => 'Called shot', 'dice' => '2d10', 'side' => 'penalty', 'applies' => 'any'],
        'fast_target' => ['label' => 'Target moving at high speed', 'dice' => '3d10', 'side' => 'penalty', 'applies' => 'any'],
        'fast_attacker' => ['label' => 'Attacking a slow target at high speed', 'dice' => '1d10', 'side' => 'penalty', 'applies' => 'any'],
        'miniscule' => ['label' => 'Miniscule target', 'dice' => '3d6', 'side' => 'penalty', 'applies' => 'any'],
        'tiny' => ['label' => 'Tiny target', 'dice' => '2d6', 'side' => 'penalty', 'applies' => 'any'],
        'small' => ['label' => 'Small target', 'dice' => '1d6', 'side' => 'penalty', 'applies' => 'any'],
        'low' => ['label' => 'Low position', 'dice' => '1d6', 'side' => 'penalty', 'applies' => 'any'],
        'dim' => ['label' => 'Dim light / lightly obscured', 'dice' => '1d10', 'side' => 'penalty', 'applies' => 'any'],
        'dark' => ['label' => 'Darkness, blindness & obscurity', 'dice' => '3d10', 'side' => 'penalty', 'applies' => 'any'],
        'half_cover' => ['label' => 'Target in ½ cover', 'dice' => '2d10', 'side' => 'penalty', 'applies' => 'any'],
        'defensive_stance' => ['label' => 'Target in defensive stance', 'dice' => '2d10', 'side' => 'penalty', 'applies' => 'any'],
        'long_range' => ['label' => 'Long range', 'dice' => '3d10', 'side' => 'penalty', 'applies' => 'ranged'],
        'three_quarter' => ['label' => 'Target prone beyond 15ft (3") or in ¾ cover', 'dice' => '3d10', 'side' => 'penalty', 'applies' => 'ranged'],
        'long_gun_adjacent' => ['label' => 'Long gun vs adjacent / threatened', 'dice' => '3d10', 'side' => 'penalty', 'applies' => 'ranged'],
        'weather' => ['label' => 'Inclement weather', 'dice' => '1d10', 'side' => 'penalty', 'applies' => 'ranged'],
        'run_gun_walk' => ['label' => 'Run & gun (walking)', 'dice' => '1d10', 'side' => 'penalty', 'applies' => 'ranged'],
        'run_gun' => ['label' => 'Run & gun (running)', 'dice' => '2d10', 'side' => 'penalty', 'applies' => 'ranged'],
        'prone_attacker_melee' => ['label' => 'Attacking from prone', 'dice' => '2d6', 'side' => 'penalty', 'applies' => 'melee'],
        'kneeling_melee' => ['label' => 'Attacker is kneeling', 'dice' => '1d6', 'side' => 'penalty', 'applies' => 'melee'],
        'blind_attacker' => ['label' => 'Attacker is blinded', 'dice' => '3d10', 'side' => 'penalty', 'applies' => 'any'],
        'off_hand' => ['label' => 'Off-hand weapon (not Ambidextrous)', 'dice' => '1d10', 'side' => 'penalty', 'applies' => 'any'],
    ];

    /** Size words (Rules tab: Target Size) to the modifier they give attackers. */
    public const SIZE = ['miniscule' => 'miniscule', 'tiny' => 'tiny', 'small' => 'small', 'large' => 'large', 'huge' => 'huge', 'massive' => 'massive', 'gargantuan' => 'massive', 'colossal' => 'colossal'];

    public const MELEE_SKILLS = ['Melee', 'Unarmed'];

    /** Checklist for the attack screen. */
    public static function list(): array
    {
        return collect(self::LIST)->map(fn ($m, $key) => ['key' => $key, ...$m])->values()->all();
    }

    public static function kind(string $skill): string
    {
        return in_array($skill, self::MELEE_SKILLS, true) ? 'melee' : 'ranged';
    }

    /** A tag built from the checklist. */
    public static function tag(string $key, string $source = 'rule', bool $on = true): array
    {
        $m = self::LIST[$key];

        return ['id' => $key, 'key' => $key, 'label' => $m['label'], 'dice' => $m['dice'], 'side' => $m['side'], 'source' => $source, 'on' => $on];
    }

    /** "Large (1d6p)", "Medium" → "large"; null when it gives no modifier. */
    public static function sizeKey(?string $size): ?string
    {
        $word = strtolower(strtok(trim((string) $size), ' ('));

        return self::SIZE[$word] ?? null;
    }
}
