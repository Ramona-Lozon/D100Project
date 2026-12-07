<?php

namespace App\Game;

/**
 * Status effects from the Rules tab. Status dice start at their maximum and drop by 1 on the
 * affected character's turn ("start" or "end" of it); the effect ends when the die hits 0.
 * Conditions without a die (Prone, Restrained…) stay until someone removes them.
 */
class Conditions
{
    public const CATALOGUE = [
        'bleeding' => [
            'name' => 'Bleeding', 'die' => 4, 'ticks' => 'start', 'positive' => false,
            'text' => 'Blood Die. On gaining it, take 1 bleeding damage to every hit location; more each turn while it lasts. Removed by a Medicine check (6 AP) with a first aid kit, doctor\'s bag or one unit of cloth.',
        ],
        'burning' => [
            'name' => 'Burning', 'die' => 4, 'ticks' => 'start', 'positive' => false,
            'text' => 'Burn Die. At the start of each turn the die drops by 1 and you take 1d4 damage, applied to worn armour before hit points. Spend 3 AP on a Survival check to put the fire out.',
        ],
        'blinded' => [
            'name' => 'Blinded', 'die' => 6, 'ticks' => 'end', 'positive' => false,
            'text' => 'Blindness die. Ranged attacks beyond point blank miss; other attacks take 3d10 penalty. Melee attacks against you get 3d10 bonus; your defense checks take 3d10 penalty.',
        ],
        'deafened' => [
            'name' => 'Deafened', 'die' => 6, 'ticks' => 'end', 'positive' => false,
            'text' => 'Cannot hear. Anyone sneaking up on you gains a 3d10 bonus to their Stealth check.',
        ],
        'paralyzed' => [
            'name' => 'Paralyzed', 'die' => 6, 'ticks' => 'end', 'positive' => false,
            'text' => 'Cannot move, control limbs or speak. Drop held items and fall prone. Automatically fail Strength, Agility and Defense checks; attacks against you automatically hit.',
        ],
        'poisoned' => [
            'name' => 'Poisoned', 'die' => 6, 'ticks' => 'start', 'positive' => false,
            'text' => 'Poison die for slow acting poisons, toxins and venoms. Each round it may deal damage or impose other effects.',
        ],
        'stunned' => [
            'name' => 'Stunned', 'die' => 4, 'ticks' => 'start', 'positive' => false,
            'text' => 'Action Point total is limited by the source of the effect while the die lasts.',
        ],
        'prone' => [
            'name' => 'Prone', 'die' => null, 'ticks' => 'none', 'positive' => false,
            'text' => 'Only movement is crawling (triple cost). Ranged attacks you make gain 1d10 bonus; ranged attacks against you count as half cover unless at point blank range.',
        ],
        'kneeling' => [
            'name' => 'Kneeling', 'die' => null, 'ticks' => 'none', 'positive' => true,
            'text' => 'Kneeling or crouching: 1d6 bonus to ranged attacks, 1d6 penalty to melee attacks, bullet dice hit threshold +1. Standing up costs 1 AP or a bonus action.',
        ],
        'half_cover' => [
            'name' => 'In ½ cover', 'die' => null, 'ticks' => 'none', 'positive' => true,
            'text' => 'Attacks against you have a 2d10 penalty. Cover adds its soak to the body parts behind it. Ends when you move out of cover.',
        ],
        'three_quarter_cover' => [
            'name' => 'In ¾ cover', 'die' => null, 'ticks' => 'none', 'positive' => true,
            'text' => 'Ranged attacks against you have a 3d10 penalty (melee 2d10). Cover adds its soak to the body parts behind it. Ends when you move out of cover.',
        ],
        'restrained' => [
            'name' => 'Restrained', 'die' => null, 'ticks' => 'none', 'positive' => false,
            'text' => 'Cannot spend AP on movement or attack until free. Attacks against you have a 3d10 bonus.',
        ],
        'grappled' => [
            'name' => 'Grappled', 'die' => null, 'ticks' => 'none', 'positive' => false,
            'text' => 'Held by another creature. Escape with a contested grapple, or Coordination/Dodge check.',
        ],
        'incapacitated' => [
            'name' => 'Incapacitated', 'die' => null, 'ticks' => 'none', 'positive' => false,
            'text' => 'Unconscious or overwhelmed. Drop held items and fall prone; cannot move, act or perceive; automatically fail Strength and Agility checks.',
        ],
        'crippled' => [
            'name' => 'Crippled', 'die' => null, 'ticks' => 'none', 'positive' => false,
            'text' => 'A hit location at 0 HP. Head/torso: incapacitated. Arm: cannot hold or use it, no two-handed weapons. Leg: Agility or Endurance save or fall prone, no running, movement costs double. Cured with a stimpak.',
        ],
        'defensive_stance' => [
            'name' => 'Defensive stance', 'die' => 1, 'ticks' => 'start', 'positive' => true,
            'text' => 'Forgo attacking to gain a second reaction; all attacks against you have a 2d10 penalty.',
        ],
        'assisted' => [
            'name' => 'Assisted', 'die' => 1, 'ticks' => 'end', 'positive' => true,
            'text' => 'Someone is helping. The Overseer decides the bonus (usually a bonus die on the next check).',
        ],
    ];

    /** Catalogue as a list for the front end. */
    public static function list(): array
    {
        return collect(self::CATALOGUE)->map(fn ($c, $key) => ['key' => $key, ...$c])->values()->all();
    }

    public static function describe(?string $key): ?string
    {
        return self::CATALOGUE[$key]['text'] ?? null;
    }
}
