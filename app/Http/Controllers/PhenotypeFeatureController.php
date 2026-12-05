<?php

namespace App\Http\Controllers;

use App\Game\Dice;
use App\Game\Vdsg;
use App\Models\Character;
use App\Models\DiceRoll;
use App\Models\Party;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Rolls that phenotype features call for: super mutant Continued Growth and Nightkin stress. */
class PhenotypeFeatureController extends Controller
{
    /**
     * Continued Growth: after absorbing 1000 rads or new FEV exposure, make a Willpower check.
     * On a failure: +1 Strength and Endurance (maximums too), -1 Intelligence. At Intelligence 1 the
     * character becomes a Behemoth and control passes to the Overseer permanently.
     */
    public function growth(Request $request, Character $character, Dice $dice)
    {
        Gate::authorize('update', $character);
        $data = $request->validate(['cause' => ['required', 'in:rads,fev']]);
        if (! $character->hasContinuedGrowth()) {
            throw ValidationException::withMessages(['cause' => "{$character->name} doesn't have Continued Growth."]);
        }
        if ($data['cause'] === 'rads' && $character->growthChecksDue() < 1) {
            throw ValidationException::withMessages(['cause' => 'No growth check is due: one is due for every '.Character::GROWTH_RADS.' rads absorbed.']);
        }

        return DB::transaction(function () use ($request, $character, $dice, $data) {
            $result = $this->willpower($request->user(), $character, $dice, $data['cause'] === 'rads' ? 'Continued Growth (1000 rads)' : 'Continued Growth (FEV exposure)');
            if ($data['cause'] === 'rads') {
                $character->growth_rads_checked++;
            }
            if ($result['success']) {
                $character->save();

                return back()->with('success', "{$character->name} resists the change ({$result['result']} vs {$result['target']}%).");
            }

            $character->growth++;
            Vdsg::recalculate($character);
            $character->normaliseHp();
            $message = "{$character->name} grows: +1 Strength, +1 Endurance, -1 Intelligence ({$result['result']} vs {$result['target']}%).";
            if ((int) $character->abilities['I'] <= 1) {
                $character->behemoth = true;
                $gm = $character->party_id ? Party::find($character->party_id)?->gm : null;
                $gm ??= User::where('role', 'gm')->orderBy('id')->first();
                if ($gm) {
                    $character->user_id = $gm->id;
                }
                $message = "{$character->name} has become a Behemoth. Control passes to the Overseer.";
            }
            $character->save();

            return $character->behemoth && $character->user_id !== $request->user()->id
                ? redirect()->route('characters.index')->with('error', $message)
                : back()->with('error', $message);
        });
    }

    /** Nightkin: under stress, a Willpower check. On a failure the Overseer feeds them a hallucination. */
    public function stress(Request $request, Character $character, Dice $dice)
    {
        Gate::authorize('update', $character);
        if (empty($character->subtypeData()['stress_check'])) {
            throw ValidationException::withMessages(['stress' => "{$character->name} isn't Nightkin."]);
        }
        $result = $this->willpower($request->user(), $character, $dice, 'Nightkin stress');

        return $result['success']
            ? back()->with('success', "{$character->name} keeps it together ({$result['result']} vs {$result['target']}%).")
            : back()->with('error', "{$character->name} fails ({$result['result']} vs {$result['target']}%). The Overseer feeds you a hallucination, or a voice that turns on you.");
    }

    /** Roll a Willpower check and put it in the dice log, where the Overseer sees it. */
    private function willpower(User $user, Character $character, Dice $dice, string $label): array
    {
        $result = $dice->check(Vdsg::checkPercent((int) ($character->abilities['W'] ?? 1)), (int) ($character->abilities['L'] ?? 5));
        DiceRoll::create([
            'user_id' => $user->id, 'character_id' => $character->id, 'type' => 'check',
            'label' => "{$label}: Willpower", 'expression' => 'd100', 'total' => $result['result'], 'detail' => $result,
        ]);

        return $result;
    }
}
