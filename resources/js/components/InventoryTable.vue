<script setup>
// Inventory rows with tap-friendly item details, equip toggles, sending and dropping.
import { router } from '@inertiajs/vue3';
import ItemTip from '@/components/ItemTip.vue';

defineProps({ items: Array, canEdit: Boolean, showHolder: Boolean });
const emit = defineEmits(['send']);
const opts = { preserveScroll: true, preserveState: true };
const update = (item, data) => router.patch(`/character-items/${item.id}`, data, opts);
const drop = (item) => confirm(`Drop ${item.name}?`) && router.delete(`/character-items/${item.id}`, opts);
</script>

<template>
    <p v-if="!items.length" class="text-sm text-vault-500">Empty.</p>
    <div v-else class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="font-mono text-[10px] tracking-wider text-vault-500 uppercase">
                <tr>
                    <th class="py-1 text-left">Item</th>
                    <th v-if="showHolder" class="text-left">Carried by</th>
                    <th class="text-left">Category</th>
                    <th>Qty</th>
                    <th v-if="!showHolder">Equipped</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="item in items" :key="item.id ?? item.name" class="border-t border-vault-800">
                    <td class="py-1.5">
                        <span class="text-vault-200">{{ item.name }}</span><ItemTip :item="item" />
                        <div v-if="item.notes" class="text-xs text-amber-glow">{{ item.notes }}</div>
                    </td>
                    <td v-if="showHolder" class="text-xs text-vault-400">{{ item.holders }}</td>
                    <td class="text-xs text-vault-400">{{ item.section && item.section !== item.category ? item.section : item.category }}</td>
                    <td class="text-center">
                        <input
                            v-if="canEdit && !showHolder"
                            :value="item.quantity"
                            type="number"
                            min="1"
                            class="w-16 rounded border border-vault-700 bg-vault-950 px-1 py-0.5 text-center font-mono text-xs"
                            :aria-label="`Quantity of ${item.name}`"
                            @change="update(item, { quantity: Number($event.target.value) })"
                        />
                        <span v-else class="font-mono">{{ item.quantity }}</span>
                    </td>
                    <td v-if="!showHolder" class="text-center">
                        <input
                            v-if="item.equippable"
                            type="checkbox"
                            class="accent-pip-500"
                            :checked="item.equipped"
                            :disabled="!canEdit"
                            :aria-label="`Equip ${item.name}`"
                            @change="update(item, { equipped: $event.target.checked })"
                        />
                    </td>
                    <td class="text-right whitespace-nowrap">
                        <template v-if="canEdit && !showHolder">
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="emit('send', item)">Send</button>
                            <button class="ml-1 px-2 text-xs text-vault-500 hover:text-danger" :aria-label="`Drop ${item.name}`" @click="drop(item)">✕</button>
                        </template>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
