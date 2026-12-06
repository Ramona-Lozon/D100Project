<?php

namespace App\Http\Controllers;

use App\Game\CharacterSheet;
use App\Game\Conditions;
use App\Models\Character;
use App\Models\Party;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Parties (game sessions): the Overseer invites players, everyone gets a party dashboard. */
class PartyController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        return Inertia::render('parties/Index', [
            'parties' => Party::forUser($user)->with('gm:id,name')->withCount('members', 'characters')->orderBy('name')->get()
                ->map(fn ($p) => [
                    'id' => $p->id, 'name' => $p->name, 'gm' => $p->gm->name, 'is_overseer' => $p->isOverseer($user),
                    'members_count' => $p->members_count, 'characters_count' => $p->characters_count,
                ]),
            'invites' => $user->belongsToMany(Party::class)->wherePivot('status', 'invited')->with('gm:id,name')->get()
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'gm' => $p->gm->name]),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'notes' => ['nullable', 'string', 'max:2000']]);
        $party = Party::create([...$data, 'gm_id' => $request->user()->id]);

        return redirect()->route('parties.show', $party)->with('success', "{$party->name} is ready. Invite your players.");
    }

    public function show(Request $request, Party $party)
    {
        $user = $request->user();
        abort_unless($party->hasMember($user), 403);
        $overseer = $party->isOverseer($user);
        $all = $party->characters()->with('user', 'origin', 'party')->orderBy('name')->get();
        $cards = fn ($list) => $list->map(fn ($c) => CharacterSheet::card($c))->values();

        return Inertia::render('parties/Show', [
            'party' => ['id' => $party->id, 'name' => $party->name, 'notes' => $party->notes, 'gm' => $party->gm->name, 'gm_id' => $party->gm_id],
            'isOverseer' => $overseer,
            'mine' => fn () => $cards($all->where('user_id', $user->id)->where('kind', '!=', 'vehicle')),
            'vehicles' => fn () => $cards($all->where('kind', 'vehicle')),
            // the Overseer's NPCs stay off players' dashboards (no spoilers); they show up in turn based mode
            'others' => fn () => $cards($all->where('user_id', '!=', $user->id)->where('kind', '!=', 'vehicle')
                ->reject(fn ($c) => ! $overseer && $c->kind === 'npc' && $c->user_id === $party->gm_id)),
            'members' => $party->users()->orderBy('name')->get(['users.id', 'users.name'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'status' => $u->pivot->status]),
            'invitable' => $overseer ? User::whereNotIn('id', $party->users()->pluck('users.id')->push($party->gm_id))->orderBy('name')->get(['id', 'name']) : [],
            // characters not in any party that this user can add: their own, and for the Overseer, every party member's too
            'looseCharacters' => Character::with('user:id,name')->whereNull('party_id')->whereNull('npc_data->made_for_encounter')
                ->whereIn('user_id', $overseer ? $party->members()->pluck('users.id')->push($user->id) : [$user->id])
                ->orderBy('name')->get(['id', 'name', 'kind', 'user_id'])
                ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'kind' => $c->kind, 'owner' => $c->user->name, 'mine' => $c->user_id === $user->id]),
            'encounters' => fn () => $party->encounters()->where('status', 'active')->latest()->get(['id', 'name', 'round']),
            'conditions' => Conditions::list(),
            'kinds' => Character::KINDS,
        ]);
    }

    public function update(Request $request, Party $party)
    {
        abort_unless($party->isOverseer($request->user()), 403);
        $party->update($request->validate(['name' => ['sometimes', 'required', 'string', 'max:100'], 'notes' => ['sometimes', 'nullable', 'string', 'max:2000']]));

        return back();
    }

    public function destroy(Request $request, Party $party)
    {
        abort_unless($party->isOverseer($request->user()), 403);
        $party->delete();

        return redirect()->route('parties.index')->with('success', 'Party disbanded. Characters were kept.');
    }

    public function invite(Request $request, Party $party)
    {
        abort_unless($party->isOverseer($request->user()), 403);
        $data = $request->validate(['user_ids' => ['required', 'array', 'min:1'], 'user_ids.*' => ['integer', Rule::exists('users', 'id')]]);
        foreach ($data['user_ids'] as $id) {
            if ($id !== $party->gm_id) {
                $party->users()->syncWithoutDetaching([$id => ['status' => 'invited']]);
            }
        }

        return back()->with('success', 'Invites sent.');
    }

    /** The invited player accepts or declines. */
    public function respond(Request $request, Party $party)
    {
        $user = $request->user();
        $data = $request->validate(['accept' => ['required', 'boolean']]);
        abort_unless($party->users()->whereKey($user->id)->exists(), 404);
        if ($data['accept']) {
            $party->users()->updateExistingPivot($user->id, ['status' => 'joined']);

            return redirect()->route('parties.show', $party)->with('success', "Welcome to {$party->name}.");
        }
        $party->users()->detach($user->id);

        return back()->with('success', 'Invite declined.');
    }

    /** The Overseer removes someone, or a player leaves. Their characters leave the party with them. */
    public function removeMember(Request $request, Party $party, User $member)
    {
        $user = $request->user();
        abort_unless($party->isOverseer($user) || $user->id === $member->id, 403);
        $party->users()->detach($member->id);
        $party->characters()->where('user_id', $member->id)->where('kind', '!=', 'vehicle')->update(['party_id' => null]);

        return $user->id === $member->id
            ? redirect()->route('parties.index')->with('success', "You left {$party->name}.")
            : back()->with('success', "{$member->name} was removed from the party.");
    }
}
