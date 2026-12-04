<?php

namespace App\Http\Controllers;

use App\Game\Combat;
use App\Game\Conditions;
use App\Models\Character;
use App\Models\StatusEffect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Status effects on a sheet. Owners manage their own; the Overseer manages everyone's. */
class StatusEffectController extends Controller
{
    public function store(Request $request, Character $character)
    {
        Gate::authorize('update', $character);
        $data = self::validateEffect($request);
        Combat::addEffect($character, $data['key'] ?? null, $request->user()->id, $data['location'] ?? null, null, $data);

        return back()->with('success', "{$character->name}: ".($data['name'] ?? Conditions::CATALOGUE[$data['key']]['name']).' applied.');
    }

    public function update(Request $request, StatusEffect $statusEffect)
    {
        Gate::authorize('update', $statusEffect->character);
        $data = $request->validate([
            'die_value' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        if (array_key_exists('die_value', $data) && $data['die_value'] === 0) {
            $statusEffect->delete();

            return back()->with('success', "{$statusEffect->name} ended.");
        }
        $statusEffect->update($data);

        return back();
    }

    public function destroy(StatusEffect $statusEffect)
    {
        Gate::authorize('update', $statusEffect->character);
        $statusEffect->delete();

        return back()->with('success', "{$statusEffect->name} removed.");
    }

    public static function validateEffect(Request $request, string $prefix = ''): array
    {
        return $request->validate([
            $prefix.'key' => ['nullable', Rule::in(array_keys(Conditions::CATALOGUE)), 'required_without:'.$prefix.'name'],
            $prefix.'name' => ['nullable', 'string', 'max:100'],
            $prefix.'positive' => ['nullable', 'boolean'],
            $prefix.'die_size' => ['nullable', 'integer', 'min:1', 'max:100'],
            $prefix.'ticks' => ['nullable', Rule::in(['start', 'end', 'none'])],
            $prefix.'location' => ['nullable', 'string', 'max:40'],
            $prefix.'notes' => ['nullable', 'string', 'max:1000'],
        ]);
    }
}
