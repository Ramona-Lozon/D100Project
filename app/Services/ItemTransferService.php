<?php

namespace App\Services;

use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\ItemTransfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sending items between character sheets.
 * Items leave the sender's inventory when sent (held "in the mail"), and either land in the
 * recipient's inventory when accepted or go back to the sender when declined or cancelled.
 */
class ItemTransferService
{
    public function send(User $user, CharacterItem $item, Character $to, int $quantity, ?string $message): ItemTransfer
    {
        if ($item->isNatural()) {
            throw ValidationException::withMessages(['quantity' => "{$item->name} is part of {$item->character->name} and can't be handed over."]);
        }
        if ($item->character_id === $to->id) {
            throw ValidationException::withMessages(['to_character_id' => 'Pick a different character to send this to.']);
        }
        if ($quantity < 1 || $quantity > $item->quantity) {
            throw ValidationException::withMessages(['quantity' => "You can send between 1 and {$item->quantity}."]);
        }

        return DB::transaction(function () use ($user, $item, $to, $quantity, $message) {
            $transfer = ItemTransfer::create([
                'from_character_id' => $item->character_id,
                'to_character_id' => $to->id,
                'sent_by_user_id' => $user->id,
                'item_id' => $item->item_id,
                'name' => $item->name,
                'category' => $item->category,
                'notes' => $item->notes,
                'quantity' => $quantity,
                'message' => $message,
                'status' => ItemTransfer::PENDING,
            ]);
            $this->remove($item, $quantity);

            return $transfer;
        });
    }

    /**
     * Move items straight into another inventory (no accept step). Used when the sender controls both
     * ends: their own characters, the party's vehicles, or the Overseer handing things out.
     */
    public function move(CharacterItem $item, Character $to, int $quantity): CharacterItem
    {
        if ($item->isNatural()) {
            throw ValidationException::withMessages(['quantity' => "{$item->name} is part of {$item->character->name} and can't be handed over."]);
        }
        if ($item->character_id === $to->id) {
            throw ValidationException::withMessages(['to_character_id' => 'Pick a different character to send this to.']);
        }
        if ($quantity < 1 || $quantity > $item->quantity) {
            throw ValidationException::withMessages(['quantity' => "You can move between 1 and {$item->quantity}."]);
        }

        return DB::transaction(function () use ($item, $to, $quantity) {
            $row = $this->give($to->id, $item->item_id, $item->name, $item->category, $quantity, $item->notes);
            $this->remove($item, $quantity);

            return $row;
        });
    }

    public function accept(ItemTransfer $transfer): void
    {
        $this->resolve($transfer, ItemTransfer::ACCEPTED, $transfer->to_character_id);
    }

    public function decline(ItemTransfer $transfer): void
    {
        $this->resolve($transfer, ItemTransfer::DECLINED, $transfer->from_character_id);
    }

    public function cancel(ItemTransfer $transfer): void
    {
        $this->resolve($transfer, ItemTransfer::CANCELLED, $transfer->from_character_id);
    }

    /** Add items to a character, stacking with an identical unequipped stack. */
    public function give(int $characterId, ?int $itemId, string $name, ?string $category, int $quantity, ?string $notes = null): CharacterItem
    {
        $stack = CharacterItem::where('character_id', $characterId)
            ->where('name', $name)
            ->where('equipped', false)
            ->whereNull('held') // not onto something in someone's hand
            ->when($itemId, fn ($q) => $q->where('item_id', $itemId), fn ($q) => $q->whereNull('item_id'))
            ->when($notes, fn ($q) => $q->where('notes', $notes), fn ($q) => $q->whereNull('notes'))
            ->first();
        if ($stack) {
            $stack->increment('quantity', $quantity);

            return $stack;
        }

        return CharacterItem::create([
            'character_id' => $characterId, 'item_id' => $itemId, 'name' => $name,
            'category' => $category, 'quantity' => $quantity, 'notes' => $notes,
        ]);
    }

    private function resolve(ItemTransfer $transfer, string $status, int $destinationId): void
    {
        DB::transaction(function () use ($transfer, $status, $destinationId) {
            $locked = ItemTransfer::whereKey($transfer->id)->lockForUpdate()->first();
            if ($locked->status !== ItemTransfer::PENDING) {
                throw ValidationException::withMessages(['transfer' => 'This transfer has already been handled.']);
            }
            $locked->update(['status' => $status, 'resolved_at' => now()]);
            $this->give($destinationId, $locked->item_id, $locked->name, $locked->category, $locked->quantity, $locked->notes);
        });
    }

    private function remove(CharacterItem $item, int $quantity): void
    {
        if ($quantity >= $item->quantity) {
            $item->delete();
        } else {
            $item->decrement('quantity', $quantity);
        }
    }
}
