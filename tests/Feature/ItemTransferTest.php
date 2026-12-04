<?php

namespace Tests\Feature;

use App\Models\CharacterItem;
use App\Models\Item;
use App\Models\ItemTransfer;

class ItemTransferTest extends GameTestCase
{
    private function setUpParty(): array
    {
        $alice = $this->player();
        $bob = $this->player();
        $a = $this->makeCharacter($alice, ['name' => 'Sola']);
        $b = $this->makeCharacter($bob, ['name' => 'Elliot']);
        $stim = Item::where('name', 'like', 'Stimpak%')->first() ?? Item::first();
        $this->actingAs($alice)->post("/characters/{$a->id}/items", ['item_id' => $stim->id, 'quantity' => 5]);
        $row = CharacterItem::where('character_id', $a->id)->where('item_id', $stim->id)->first();

        return [$alice, $bob, $a, $b, $row];
    }

    public function test_sending_holds_the_items_until_the_recipient_accepts(): void
    {
        [$alice, $bob, $a, $b, $row] = $this->setUpParty();
        $this->actingAs($alice)->post("/character-items/{$row->id}/send", ['to_character_id' => $b->id, 'quantity' => 2, 'message' => 'Patch up'])
            ->assertSessionHasNoErrors();
        $this->assertSame(3, $row->fresh()->quantity);
        $transfer = ItemTransfer::firstOrFail();
        $this->assertSame('pending', $transfer->status);
        $this->assertFalse($b->items()->where('name', $row->name)->exists());

        $this->actingAs($bob)->post("/transfers/{$transfer->id}/accept")->assertSessionHasNoErrors();
        $this->assertSame('accepted', $transfer->fresh()->status);
        $this->assertSame(2, $b->items()->where('name', $row->name)->value('quantity'));
    }

    public function test_declining_returns_the_items_to_the_sender(): void
    {
        [$alice, $bob, $a, $b, $row] = $this->setUpParty();
        $this->actingAs($alice)->post("/character-items/{$row->id}/send", ['to_character_id' => $b->id, 'quantity' => 5]);
        $this->assertNull($row->fresh()); // whole stack sent
        $transfer = ItemTransfer::firstOrFail();
        $this->actingAs($bob)->post("/transfers/{$transfer->id}/decline");
        $this->assertSame(5, $a->items()->where('name', $row->name)->value('quantity'));
    }

    public function test_sender_can_cancel_but_not_accept(): void
    {
        [$alice, $bob, $a, $b, $row] = $this->setUpParty();
        $this->actingAs($alice)->post("/character-items/{$row->id}/send", ['to_character_id' => $b->id, 'quantity' => 1]);
        $transfer = ItemTransfer::firstOrFail();
        $this->actingAs($alice)->post("/transfers/{$transfer->id}/accept")->assertForbidden();
        $this->actingAs($alice)->post("/transfers/{$transfer->id}/cancel")->assertSessionHasNoErrors();
        $this->assertSame(5, $row->fresh()->quantity);
        $this->actingAs($bob)->post("/transfers/{$transfer->id}/accept")->assertSessionHasErrors('transfer');
    }

    public function test_players_cannot_send_other_peoples_items_or_more_than_they_have(): void
    {
        [$alice, $bob, $a, $b, $row] = $this->setUpParty();
        $this->actingAs($bob)->post("/character-items/{$row->id}/send", ['to_character_id' => $b->id, 'quantity' => 1])->assertForbidden();
        $this->actingAs($alice)->post("/character-items/{$row->id}/send", ['to_character_id' => $b->id, 'quantity' => 9])->assertSessionHasErrors('quantity');
        $this->actingAs($alice)->post("/character-items/{$row->id}/send", ['to_character_id' => $a->id, 'quantity' => 1])->assertSessionHasErrors('to_character_id');
    }

    public function test_the_gm_can_move_items_for_anyone(): void
    {
        [$alice, $bob, $a, $b, $row] = $this->setUpParty();
        $gm = $this->gm();
        $before = (int) $b->items()->where('name', $row->name)->sum('quantity');
        $this->actingAs($gm)->post("/character-items/{$row->id}/send", ['to_character_id' => $b->id, 'quantity' => 1])->assertSessionHasNoErrors();
        // the Overseer controls both sheets, so the item moves straight away
        $this->assertSame(0, ItemTransfer::count());
        $this->assertSame($before + 1, (int) $b->items()->where('name', $row->name)->sum('quantity'));
    }

    public function test_incoming_count_is_shared_with_every_page(): void
    {
        [$alice, $bob, $a, $b, $row] = $this->setUpParty();
        $this->actingAs($alice)->post("/character-items/{$row->id}/send", ['to_character_id' => $b->id, 'quantity' => 1]);
        $this->actingAs($bob)->get('/')->assertInertia(fn ($p) => $p->where('incomingCount', 1));
    }
}
