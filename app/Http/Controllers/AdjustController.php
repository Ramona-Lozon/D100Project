<?php

namespace App\Http\Controllers;

use App\Game\Combat;
use App\Game\Dice;
use App\Models\Character;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Illuminate\Validation\ValidationException;

/** Damage, healing and radiation for a sheet (owners for their own, the Overseer for anyone). */
class AdjustController extends Controller
{
    public function __invoke(Request $request, Character $character, Dice $dice)
    {
        Gate::authorize('update', $character);
        $data = self::validateAdjust($request, $character);
        $message = self::apply($character, $data, $dice, $request->user()->id);

        return back()->with('success', $message);
    }

    public static function validateAdjust(Request $request, Character $character): array
    {
        return $request->validate([
            'type' => ['required', 'in:damage,heal,rads,remove_rads'],
            'amount' => ['required', 'string', 'max:40'], // a number or dice like 2d6+1
            'location' => ['nullable', 'string', function ($attr, $value, $fail) use ($character) {
                if ($value !== 'all' && ! isset($character->locations()[$value])) {
                    $fail('Pick a hit location.');
                }
            }],
            'soak' => ['nullable', 'boolean'],
        ]);
    }

    /** Roll (if needed) and apply. Returns a one-line summary for the flash message or log. */
    public static function apply(Character $character, array $data, Dice $dice, ?int $userId): string
    {
        try {
            $roll = preg_match('/^\d+$/', trim($data['amount'])) ? null : $dice->expression($data['amount']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }
        $amount = max(0, $roll ? $roll['total'] : (int) $data['amount']);
        $rolled = $roll ? " (rolled {$data['amount']})" : '';
        $location = $data['location'] ?? 'torso';
        $where = $location === 'all' ? 'every location' : ($character->locations()[$location]['label'] ?? $location);

        switch ($data['type']) {
            case 'damage':
                $report = Combat::applyDamage($character, $location, $amount, (bool) ($data['soak'] ?? true), $userId);
                $taken = array_sum(array_column($report, 'taken'));
                $soaked = array_sum(array_column($report, 'soaked'));
                $crippled = array_column(array_filter($report, fn ($r) => $r['crippled']), 'location');

                return "{$character->name} took {$amount} damage{$rolled} to {$where}".($soaked ? " ({$soaked} soaked by armour, {$taken} to HP)" : '')
                    .($crippled ? '. Crippled: '.implode(', ', $crippled) : '').'.';
            case 'heal':
                Combat::heal($character, $location, $amount);

                return "{$character->name} healed {$amount}{$rolled} on {$where}.";
            case 'rads':
                $character->increment('rads', $amount);

                return "{$character->name} took {$amount} rads{$rolled} (now {$character->rads}).";
            default:
                $character->rads = max(0, $character->rads - $amount);
                $character->save();

                return "{$character->name} lost {$amount} rads{$rolled} (now {$character->rads}).";
        }
    }
}
