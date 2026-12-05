<?php

namespace App\Http\Controllers;

use App\Game\Equipment;
use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Item;
use App\Services\ItemTransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CharacterItemController extends Controller
{
    /** Search the item catalogue (used by the "Add item" box). */
    public function search(Request $request)
    {
        $q = trim((string) $request->query('q'));

        return Item::query()
            ->when($q !== '', fn ($query) => $query->where('name', 'like', "%{$q}%"))
            ->when($request->query('category'), fn ($query, $cat) => $query->where('category', $cat))
            ->orderBy('name')->limit(25)
            ->get(['id', 'name', 'category', 'section', 'value', 'space', 'data']);
    }

    public function store(Request $request, Character $character, ItemTransferService $items)
    {
        Gate::authorize('update', $character);
        $data = $request->validate([
            'item_id' => ['nullable', 'integer', 'exists:items,id'],
            'name' => ['required_without:item_id', 'nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $item = isset($data['item_id']) ? Item::find($data['item_id']) : null;
        $row = $items->give(
            $character->id,
            $item?->id,
            $item?->name ?? $data['name'],
            $item?->category ?? ($data['category'] ?? 'Gear'),
            $data['quantity'],
            $data['notes'] ?? null,
        );

        return back()->with('success', "Added {$data['quantity']} × {$row->name}.");
    }

    public function update(Request $request, CharacterItem $characterItem)
    {
        Gate::authorize('update', $characterItem->character);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'equipped' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:255'],
            'condition' => ['sometimes', 'nullable', 'array'],
            'condition.*' => ['integer', 'min:0', 'max:9999'],
        ]);
        if ($characterItem->isNatural() && ($data['equipped'] ?? true) === false) {
            throw ValidationException::withMessages(['equipped' => "{$characterItem->name} is part of {$characterItem->character->name}; it can't be unequipped. Delete it to remove the attack."]);
        }
        $characterItem->fill($data);
        if ($characterItem->isDirty(['equipped', 'quantity'])) {
            $this->checkSlots($characterItem);
        }
        $characterItem->save();

        return back();
    }

    /**
     * Equipped weapons must fit the character's weapon slots (2 hands + armour Equip Slots + holsters),
     * and no more than 4 holsters can be worn.
     */
    private function checkSlots(CharacterItem $changed): void
    {
        $character = $changed->character;
        // NPCs carry what their stat block says; slot limits are for player characters and their companions
        if ($character->kind === 'npc') {
            return;
        }
        $items = $character->items()->with('item')->get()->map(fn ($i) => $i->id === $changed->id ? $changed->setRelation('item', $changed->item) : $i);
        $holsters = $items->filter(fn ($i) => $i->equipped && Equipment::isHolster($i))->sum('quantity');
        if ($holsters > Equipment::MAX_HOLSTERS) {
            throw ValidationException::withMessages(['equipped' => 'A maximum of '.Equipment::MAX_HOLSTERS.' holsters can be worn at one time.']);
        }
        $slots = Equipment::weaponSlots($character, $items);
        if (! $slots['fits']) {
            throw ValidationException::withMessages(['equipped' => Equipment::isWeapon($changed) && $changed->equipped
                ? "No free weapon slot for {$changed->name}. Unequip a weapon, or wear armour or a holster with more Equip Slots."
                : "{$character->name} would have more weapons equipped than slots. Unequip a weapon first."]);
        }
    }

    public function destroy(CharacterItem $characterItem)
    {
        Gate::authorize('update', $characterItem->character);
        $characterItem->delete();

        return back()->with('success', "Dropped {$characterItem->name}.");
    }
}
