<?php

namespace App\Http\Controllers;

use App\Models\GameTrait;
use App\Models\Item;
use App\Models\Mutation;
use App\Models\Origin;
use App\Models\Perk;
use App\Models\Phenotype;
use App\Models\StatBlock;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Browse the VDSG rules data. */
class CompendiumController extends Controller
{
    public const TABS = ['items', 'perks', 'traits', 'mutations', 'origins', 'phenotypes'];

    /** How the items tab can be sorted. */
    public const ITEM_SORTS = ['category', 'name', 'value', 'space'];

    /** Tabs only the Overseer can see. */
    public const GM_TABS = ['npcs'];

    public function __invoke(Request $request)
    {
        $isGm = $request->user()->isGm();
        $tabs = $isGm ? [...self::TABS, ...self::GM_TABS] : self::TABS;
        $requested = $request->query('tab');
        abort_if(in_array($requested, self::GM_TABS, true) && ! $isGm, 403);
        $tab = in_array($requested, $tabs, true) ? $requested : 'items';
        $q = trim((string) $request->query('q'));
        $category = $request->query('category');
        $sort = in_array($request->query('sort'), self::ITEM_SORTS, true) ? $request->query('sort') : 'category';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';
        $like = fn ($query, $col = 'name') => $q === '' ? $query : $query->where($col, 'like', "%{$q}%");

        $results = match ($tab) {
            'items' => $this->sortItems($like(Item::query())->when($category, fn ($x) => $x->where('category', $category)), $sort, $dir)
                ->paginate(50)->withQueryString(),
            'perks' => $like(Perk::query())->orderBy('tree')->orderBy('level')->orderBy('name')->paginate(50)->withQueryString(),
            'traits' => $like(GameTrait::query())->orderBy('name')->paginate(50)->withQueryString(),
            'mutations' => $like(Mutation::query())->orderBy('id')->paginate(50)->withQueryString(),
            'origins' => $like(Origin::query())->orderBy('name')->paginate(50)->withQueryString(),
            'phenotypes' => $like(Phenotype::query())->orderBy('id')->paginate(50)->withQueryString(),
            'npcs' => $like(StatBlock::query())->when($category, fn ($x) => $x->where('category', $category))
                ->orderByRaw("CASE category WHEN 'Named NPC' THEN 0 WHEN 'Humanoid' THEN 1 ELSE 2 END") // named NPCs first
                ->orderBy('name')->paginate(50)->withQueryString(),
        };

        return Inertia::render('Compendium', [
            'tab' => $tab,
            'q' => $q,
            'category' => $category,
            'sort' => $sort,
            'dir' => $dir,
            'tabs' => $tabs,
            'categories' => $tab === 'npcs' ? StatBlock::CATEGORIES : Item::query()->distinct()->orderBy('category')->pluck('category'),
            'results' => $results,
        ]);
    }

    /** Items with no value or space listed always go last, whichever direction you sort. */
    private function sortItems($query, string $sort, string $dir)
    {
        return match ($sort) {
            'name' => $query->orderBy('name', $dir),
            'value', 'space' => $query->orderByRaw("{$sort} IS NULL")->orderBy($sort, $dir)->orderBy('name'),
            default => $query->orderBy('category', $dir)->orderBy('section', $dir)->orderBy('name'),
        };
    }
}
