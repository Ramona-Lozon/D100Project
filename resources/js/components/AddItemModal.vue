<script setup>
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import Modal from '@/components/Modal.vue';

const props = defineProps({ characterId: Number });
const emit = defineEmits(['close']);
const q = ref('');
const results = ref([]);
const picked = ref(null);
const form = useForm({ item_id: null, name: '', category: 'Gear', quantity: 1, notes: '' });
let t;

watch(q, (v) => {
    clearTimeout(t);
    t = setTimeout(async () => {
        if (v.trim().length < 2) return (results.value = []);
        const res = await fetch(`/items/search?q=${encodeURIComponent(v)}`, { headers: { Accept: 'application/json' } });
        results.value = await res.json();
    }, 200);
});
const pick = (item) => {
    picked.value = item;
    form.item_id = item.id;
    form.name = item.name;
    form.category = item.category;
};
const custom = () => {
    picked.value = null;
    form.item_id = null;
    form.name = q.value;
};
const save = () => form.post(`/characters/${props.characterId}/items`, { preserveScroll: true, onSuccess: () => emit('close') });
const fmtKey = (k) => k.replace(/\b\w/g, (c) => c.toUpperCase());
</script>

<template>
    <Modal title="Add item" wide @close="emit('close')">
        <input v-model="q" class="input" placeholder="Search the catalogue: stimpak, 10mm, leather armour…" autofocus />
        <div v-if="results.length && !form.name" class="mt-2 max-h-72 divide-y divide-vault-800 overflow-y-auto rounded-md border border-vault-700">
            <button v-for="r in results" :key="r.id" class="flex w-full items-center justify-between px-3 py-2 text-left text-sm hover:bg-vault-800" @click="pick(r)">
                <span class="text-vault-200">{{ r.name }}</span>
                <span class="font-mono text-xs text-vault-500">{{ r.section !== r.category ? r.section + ' · ' : '' }}{{ r.category }}<span v-if="r.value"> · {{ r.value }}c</span></span>
            </button>
        </div>
        <button v-if="q && !form.name" class="mt-2 text-sm text-pip-400 hover:underline" @click="custom">Not in the list? Add “{{ q }}” as a custom item</button>

        <div v-if="form.name" class="mt-4 space-y-3">
            <div class="rounded-md border border-vault-700 p-3">
                <div class="flex items-center justify-between">
                    <span class="font-semibold text-vault-200">{{ form.name }}</span>
                    <button class="text-xs text-vault-400 hover:text-pip-300" @click="form.reset(); picked = null">Change</button>
                </div>
                <dl v-if="picked?.data" class="mt-2 grid gap-x-4 gap-y-1 text-xs sm:grid-cols-2">
                    <div v-for="(v, k) in picked.data" :key="k">
                        <dt class="inline text-vault-500">{{ fmtKey(k) }}:</dt> <dd class="inline text-vault-300">{{ v }}</dd>
                    </div>
                </dl>
            </div>
            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label class="label">Quantity</label>
                    <input v-model.number="form.quantity" type="number" min="1" class="input" />
                    <p v-if="form.errors.quantity" class="error">{{ form.errors.quantity }}</p>
                </div>
                <div v-if="!form.item_id">
                    <label class="label">Category</label>
                    <input v-model="form.category" class="input" />
                </div>
                <div :class="form.item_id ? 'sm:col-span-2' : ''">
                    <label class="label">Notes</label>
                    <input v-model="form.notes" class="input" placeholder="optional" />
                </div>
            </div>
            <div class="flex justify-end"><button class="btn-primary" :disabled="form.processing" @click="save">Add to inventory</button></div>
        </div>
    </Modal>
</template>
