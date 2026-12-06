<?php

namespace App\Services;

use App\Game\Vdsg;
use App\Models\Character;
use App\Models\Perk;
use Illuminate\Validation\ValidationException;

/**
 * Levelling up (Rules tab: Levelling up). A character's XP level is how far their XP would take them;
 * pressing Level up spends the next level's XP and gives 8 skill points, plus a perk point on even levels.
 * Skill points buy ranks (5 / 8 / 10 / 14 / 20, in order); perk points buy perks up to the character's level.
 * Reset to level 1 gives back the XP spent on levels and undoes the ranks and perks bought with it.
 *
 * Only player characters level up; NPCs, pets, mounts and vehicles are edited directly.
 */
class Levelling
{
    public function levelUp(Character $c): Character
    {
        $this->mustLevel($c);
        $cost = Vdsg::xpForNextLevel($c->level);
        if ($cost === null) {
            throw ValidationException::withMessages(['level' => "{$c->name} is at the highest level in the table."]);
        }
        if ($c->xp < $cost) {
            throw ValidationException::withMessages(['level' => "Level {$this->next($c)} costs {$cost} XP; {$c->name} has {$c->xp}."]);
        }
        $c->xp -= $cost; // what's left over carries into the next level
        $c->level++;
        $c->skill_points += Vdsg::SKILL_POINTS_PER_LEVEL;
        if (Vdsg::grantsPerk($c->level)) {
            $c->perk_points++;
        }
        $c->save();

        return $c;
    }

    /** Back to level 1: XP spent on levels comes back, ranks go, and only the starting perks stay. */
    public function reset(Character $c, string $typedName): Character
    {
        $this->mustLevel($c);
        if (trim($typedName) !== trim($c->name)) {
            throw ValidationException::withMessages(['name' => "Type {$c->name} exactly to reset."]);
        }
        $c->xp += Vdsg::xpSpent($c->level);
        $c->level = 1;
        $c->skill_ranks = [];
        $c->skill_points = 0;
        $c->perk_points = 0;
        $c->perks = array_values($c->starting_perks ?? []);
        $c->save();

        return $c;
    }

    /** New ranks from the sheet: pay (or get back) the skill points for the difference. */
    public function setRanks(Character $c, array $ranks): void
    {
        $old = $c->skill_ranks ?? [];
        $cost = 0;
        foreach (array_unique([...array_keys($old), ...array_keys($ranks)]) as $skill) {
            $from = (int) ($old[$skill] ?? 0);
            $to = (int) ($ranks[$skill] ?? $from);
            $cost += Vdsg::rankCost($from, $to);
        }
        if ($cost > $c->skill_points) {
            throw ValidationException::withMessages(['skill_ranks' => "That costs {$cost} skill points; {$c->name} has {$c->skill_points}."]);
        }
        $c->skill_points -= $cost;
        $c->skill_ranks = array_filter([...$old, ...array_map('intval', $ranks)]);
    }

    /** New perk list from the sheet: each added perk costs a perk point, removing a levelled perk refunds it. */
    public function setPerks(Character $c, array $perkIds): void
    {
        $old = array_map('intval', $c->perks ?? []);
        $new = array_values(array_unique(array_map('intval', $perkIds)));
        $added = array_diff($new, $old);
        $refund = count(array_diff(array_diff($old, $new), $c->starting_perks ?? []));
        $tooHigh = Perk::whereIn('id', $added)->where('level', '>', $c->level)->pluck('name');
        if ($tooHigh->isNotEmpty()) {
            throw ValidationException::withMessages(['perks' => "{$c->name} needs a higher level for: ".$tooHigh->implode(', ').'.']);
        }
        $points = $c->perk_points + $refund - count($added);
        if ($points < 0) {
            throw ValidationException::withMessages(['perks' => count($added).' new perk(s) need '.count($added)." perk point(s); {$c->name} has ".($c->perk_points + $refund).'.']);
        }
        $c->perk_points = $points;
        $c->perks = $new;
    }

    public function levels(Character $c): bool
    {
        return $c->kind === 'character';
    }

    private function mustLevel(Character $c): void
    {
        if (! $this->levels($c)) {
            throw ValidationException::withMessages(['level' => 'Only player characters level up.']);
        }
    }

    private function next(Character $c): int
    {
        return $c->level + 1;
    }
}
