<?php

namespace App\Http\Controllers;

use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\ItemTransfer;
use App\Services\ItemTransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class ItemTransferController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $mine = $user->isGm() ? null : $user->characters()->pluck('id');
        $scope = fn ($q, $col) => $mine ? $q->whereIn($col, $mine) : $q;

        return Inertia::render('Transfers', [
            'incoming' => $scope(ItemTransfer::with('from.user', 'to.user'), 'to_character_id')
                ->where('status', ItemTransfer::PENDING)->latest()->get(),
            'outgoing' => $scope(ItemTransfer::with('from.user', 'to.user'), 'from_character_id')
                ->where('status', ItemTransfer::PENDING)->latest()->get(),
            'history' => ItemTransfer::with('from', 'to')
                ->when($mine, fn ($q) => $q->where(fn ($w) => $w->whereIn('from_character_id', $mine)->orWhereIn('to_character_id', $mine)))
                ->where('status', '!=', ItemTransfer::PENDING)->latest('resolved_at')->limit(30)->get(),
        ]);
    }

    public function store(Request $request, CharacterItem $characterItem, ItemTransferService $service)
    {
        Gate::authorize('update', $characterItem->character);
        $data = $request->validate([
            'to_character_id' => ['required', 'integer', 'exists:characters,id'],
            'quantity' => ['required', 'integer', 'min:1'],
            'message' => ['nullable', 'string', 'max:255'],
        ]);
        $to = Character::findOrFail($data['to_character_id']);
        $name = $characterItem->name;
        // You control both ends (your own characters, party vehicles, or you're the Overseer): move it now.
        if ($request->user()->can('update', $to)) {
            $service->move($characterItem, $to, $data['quantity']);

            return back()->with('success', "Moved {$data['quantity']} × {$name} to {$to->name}.");
        }
        $transfer = $service->send($request->user(), $characterItem, $to, $data['quantity'], $data['message'] ?? null);

        return back()->with('success', "Sent {$transfer->quantity} × {$transfer->name} to {$to->name}. It arrives when they accept it.");
    }

    public function accept(ItemTransfer $transfer, ItemTransferService $service)
    {
        Gate::authorize('update', $transfer->to);
        $service->accept($transfer);

        return back()->with('success', "{$transfer->to->name} received {$transfer->quantity} × {$transfer->name}.");
    }

    public function decline(ItemTransfer $transfer, ItemTransferService $service)
    {
        Gate::authorize('update', $transfer->to);
        $service->decline($transfer);

        return back()->with('success', "Declined {$transfer->name}. It went back to {$transfer->from->name}.");
    }

    public function cancel(ItemTransfer $transfer, ItemTransferService $service)
    {
        Gate::authorize('update', $transfer->from);
        $service->cancel($transfer);

        return back()->with('success', "Cancelled. {$transfer->name} is back in {$transfer->from->name}'s inventory.");
    }
}
