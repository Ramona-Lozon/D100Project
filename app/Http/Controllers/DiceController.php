<?php

namespace App\Http\Controllers;

use App\Game\CharacterSheet;
use App\Game\Dice;
use App\Game\Vdsg;
use App\Models\Character;
use App\Models\DiceRoll;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

class DiceController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $characters = Character::with('user', 'origin')
            ->when(! $user->isGm(), fn ($q) => $q->where('user_id', $user->id))
            ->orderBy('name')->get();

        return Inertia::render('Dice', [
            'rolls' => fn () => self::feed($user),
            'characters' => $characters->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'owner' => $c->user->name,
                'luck' => (int) ($c->abilities['L'] ?? 5),
                'abilities' => collect(Vdsg::ABILITIES)->map(fn ($name, $key) => [
                    'key' => $key, 'name' => $name, 'check' => Vdsg::checkPercent((int) ($c->abilities[$key] ?? 1)),
                ])->values(),
                'skills' => collect(Vdsg::skillTable($c))->map(fn ($s) => ['name' => $s['name'], 'total' => $s['total'], 'tag' => $s['tag']]),
            ]),
        ]);
    }

    /** The latest rolls this user may see (polled by the roll log). */
    public static function feed($user, int $limit = 40)
    {
        return DiceRoll::with('user:id,name', 'character:id,name')
            ->visibleTo($user)->latest('id')->limit($limit)->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'type' => $r->type,
                'label' => $r->label,
                'expression' => $r->expression,
                'total' => $r->total,
                'detail' => $r->detail,
                'is_private' => $r->is_private,
                'user' => $r->user?->name,
                'character' => $r->character?->name,
                'created_at' => $r->created_at?->toIso8601String(),
            ]);
    }

    public function store(Request $request, Dice $dice)
    {
        $user = $request->user();
        $data = $request->validate([
            'type' => ['required', 'in:expression,check'],
            'expression' => ['required_if:type,expression', 'nullable', 'string', 'max:100'],
            'character_id' => ['nullable', 'integer', 'exists:characters,id'],
            'skill' => ['nullable', 'string', 'max:100'],
            'ability' => ['nullable', 'string', 'size:1'],
            'target' => ['nullable', 'integer', 'min:0', 'max:300'],
            'luck' => ['nullable', 'integer', 'min:0', 'max:20'],
            'bonus' => ['array'],
            'bonus.*' => ['integer', 'in:4,6,8,10,12,20'],
            'penalty' => ['array'],
            'penalty.*' => ['integer', 'in:4,6,8,10,12,20'],
            'label' => ['nullable', 'string', 'max:100'],
            'private' => ['boolean'],
        ]);
        $character = isset($data['character_id']) ? Character::find($data['character_id']) : null;
        if ($character) {
            Gate::authorize('update', $character);
        }

        if ($data['type'] === 'expression') {
            try {
                $result = $dice->expression($data['expression']);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['expression' => $e->getMessage()]);
            }
            $roll = DiceRoll::create([
                'user_id' => $user->id,
                'character_id' => $character?->id,
                'type' => 'expression',
                'label' => $data['label'] ?? null,
                'expression' => $result['expression'],
                'total' => $result['total'],
                'detail' => $result,
                'is_private' => $data['private'] ?? false,
            ]);
        } else {
            [$target, $label] = $this->target($character, $data);
            $luck = $character ? (int) ($character->abilities['L'] ?? 5) : (int) ($data['luck'] ?? 5);
            $bonus = $data['bonus'] ?? [];
            $penalty = $data['penalty'] ?? [];
            // dice that always apply to this skill (e.g. Oversized: 1d10 penalty to Stealth; Nightkin: 1d10 bonus)
            if ($character && ! empty($data['skill']) && ($die = Vdsg::skillDice($character)[$data['skill']] ?? 0)) {
                $die > 0 ? $bonus[] = $die : $penalty[] = -$die;
            }
            $result = $dice->check($target, $luck, $bonus, $penalty);
            $roll = DiceRoll::create([
                'user_id' => $user->id,
                'character_id' => $character?->id,
                'type' => 'check',
                'label' => $data['label'] ?? $label,
                'expression' => 'd100',
                'total' => $result['result'],
                'detail' => $result,
                'is_private' => $data['private'] ?? false,
            ]);
        }

        return back()->with('roll', ['id' => $roll->id, 'label' => $roll->label, 'total' => $roll->total, 'detail' => $roll->detail, 'type' => $roll->type, 'expression' => $roll->expression]);
    }

    /** Work out the target number from the sheet when a skill or ability is named. */
    private function target(?Character $character, array $data): array
    {
        if ($character && ! empty($data['skill'])) {
            $row = collect(Vdsg::skillTable($character))->firstWhere('name', $data['skill']);
            if ($row) {
                return [$row['total'], "{$data['skill']} check"];
            }
        }
        if ($character && ! empty($data['ability']) && isset(Vdsg::ABILITIES[$data['ability']])) {
            $score = (int) ($character->abilities[$data['ability']] ?? 1);

            return [Vdsg::checkPercent($score), Vdsg::ABILITIES[$data['ability']].' check'];
        }
        if (! isset($data['target'])) {
            throw ValidationException::withMessages(['target' => 'Enter the number to roll under, or pick a skill.']);
        }

        return [(int) $data['target'], 'Check'];
    }
}
