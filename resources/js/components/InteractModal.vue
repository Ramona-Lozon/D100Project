<script setup>
// The interact lightbox: what the highlighted character (or the Overseer) can do to/with another character.
import { router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import EffectForm from '@/components/EffectForm.vue';
import ItemTip from '@/components/ItemTip.vue';
import Modal from '@/components/Modal.vue';
import Tip from '@/components/Tip.vue';

const props = defineProps({
    encounterId: Number,
    actor: Object, // combatant or null
    target: Object, // combatant
    isOverseer: Boolean,
    currentId: Number,
    conditions: Array,
});
const emit = defineEmits(['close', 'attack']);

const RIDEABLE = ['mount', 'beast', 'vehicle'];
const a = computed(() => props.actor?.character);
const t = computed(() => props.target.character);
const self = computed(() => props.actor && props.actor.id === props.target.id);
const myTurn = computed(() => props.isOverseer || (props.actor && props.actor.id === props.currentId));

const reactionsLeft = computed(() => (props.actor ? props.actor.reactions - props.actor.reactions_used : 0));
const options = computed(() => {
    const list = [];
    // out of turn, the only thing a player can do is an attack of opportunity (it uses a reaction)
    if (props.actor && !myTurn.value) return self.value || reactionsLeft.value < 1 ? [] : [{ key: 'attack', label: 'Attack (reaction)' }];
    if (props.actor) {
        if (!self.value) list.push({ key: 'attack', label: 'Attack' });
        if (!self.value && a.value.items.length) list.push({ key: 'give', label: 'Give item' });
        if (a.value.items.length) list.push({ key: 'use_item', label: self.value ? 'Use item' : 'Use item on' });
        if (!self.value) list.push({ key: 'assist', label: 'Assist' });
        if (!self.value && RIDEABLE.includes(t.value.kind) && props.actor.riding_id !== props.target.id)
            list.push({ key: 'ride', label: t.value.kind === 'vehicle' ? 'Get in / drive' : 'Ride' });
        if (props.actor.riding_id) list.push({ key: 'dismount', label: 'Get off' });
    }
    if (props.isOverseer) {
        list.push(
            { key: 'damage', label: 'Damage', gm: true },
            { key: 'heal', label: 'Heal', gm: true },
            { key: 'rads', label: 'Radiation', gm: true },
            { key: 'effect', label: 'Apply effect', gm: true },
        );
        if (t.value.effects.length) list.push({ key: 'remove_effect', label: 'Remove effect', gm: true });
        list.push({ key: 'new_item', label: 'Give new item', gm: true }, { key: 'note', label: 'Log a note', gm: true });
    }
    return list;
});
const action = ref(options.value[0]?.key);

// ---------- form state ----------
const f = reactive({
    item_id: a.value?.items[0]?.id ?? null,
    quantity: 1,
    heal: '',
    location: 'all',
    remove_bleeding: false,
    notes: '',
    amount: '',
    soak: true,
    effect_id: t.value.effects[0]?.id ?? null,
    catalogue_item: null,
    name: '',
});
const chosenItem = computed(() => a.value?.items.find((i) => i.id === f.item_id));
watch(
    () => f.item_id,
    () => {
        const heal = chosenItem.value?.details?.['healing die'];
        f.heal = heal ? heal.split('/')[0] : '';
        f.remove_bleeding = /bleed/i.test(chosenItem.value?.details?.effect || '');
    },
    { immediate: true },
);

// catalogue search for "give new item"
const q = ref('');
const results = ref([]);
let timer;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        if (v.trim().length < 2) return (results.value = []);
        const res = await fetch(`/items/search?q=${encodeURIComponent(v)}`, { headers: { Accept: 'application/json' } });
        results.value = await res.json();
    }, 200);
});

const busy = ref(false);
const errors = ref({});
// attacks open the attack screen, shared with the Overseer
const startAttack = () => {
    busy.value = true;
    errors.value = {};
    router.post(
        `/encounters/${props.encounterId}/attacks`,
        { actor_id: props.actor.id, target_id: props.target.id },
        {
            preserveScroll: true,
            onError: (e) => (errors.value = e),
            onSuccess: () => {
                emit('attack', { attacker: props.actor.id, target: props.target.id });
                emit('close');
            },
            onFinish: () => (busy.value = false),
        },
    );
};
const send = (extra = {}) => {
    if (action.value === 'attack') return startAttack();
    busy.value = true;
    errors.value = {};
    const payload = { action: action.value, actor_id: props.actor?.id ?? null, target_id: props.target.id };
    const pick = {
        give: ['item_id', 'quantity'],
        use_item: ['item_id', 'heal', 'location', 'remove_bleeding'],
        assist: ['notes'],
        ride: [],
        dismount: [],
        damage: ['amount', 'location', 'soak'],
        heal: ['amount', 'location'],
        rads: ['amount'],
        remove_effect: ['effect_id'],
        new_item: ['quantity', 'name'],
        note: ['notes'],
    }[action.value] || [];
    for (const k of pick) payload[k] = f[k];
    if (action.value === 'new_item') payload.item_id = f.catalogue_item?.id ?? null;
    router.post(`/encounters/${props.encounterId}/interact`, { ...payload, ...extra }, {
        preserveScroll: true,
        onError: (e) => (errors.value = e),
        onSuccess: () => emit('close'),
        onFinish: () => (busy.value = false),
    });
};
</script>

<template>
    <Modal :title="`${a ? a.name : 'Overseer'} → ${t.name}`" wide @close="emit('close')">
        <p v-if="!myTurn && actor" class="mb-3 border border-amber-glow/40 p-3 text-sm text-amber-glow">
            It's not {{ a.name }}'s turn. Out of turn, {{ a.name }} can only make an attack of opportunity, which uses a reaction
            ({{ reactionsLeft }} left this round). Everything else waits for their turn.
        </p>
        <p v-if="!options.length" class="text-sm text-vault-400">
            {{ actor && !myTurn ? `${a.name} has no reaction left this round, so they'll have to wait for their turn.` : `Highlight one of your characters first, then interact with ${t.name}.` }}
        </p>
        <template v-else>
            <div class="mb-4 flex flex-wrap gap-1.5">
                <button
                    v-for="o in options"
                    :key="o.key"
                    class="btn-ghost px-2.5 py-1 text-xs"
                    :class="[action === o.key ? 'border-pip-500! text-pip-300!' : '', o.gm ? 'border-amber-glow/30' : '']"
                    @click="action = o.key"
                >{{ o.label }}</button>
            </div>

            <!-- attack -->
            <div v-if="action === 'attack'" class="space-y-2 text-sm text-vault-300">
                <p>
                    Opens the attack screen{{ isOverseer && actor.side === 'overseer' ? '' : ', shared with the Overseer' }}: pick a weapon (or a vehicle you're driving, or
                    hand-to-hand), agree on the bonus and penalty dice, then roll.
                </p>
                <p v-if="!myTurn" class="text-xs text-amber-glow">This is a reaction: it uses one of {{ a.name }}'s reactions when it's rolled.</p>
            </div>

            <!-- give / use -->
            <div v-if="action === 'give' || action === 'use_item'" class="space-y-3">
                <div class="grid gap-3 sm:grid-cols-3">
                    <div class="sm:col-span-2">
                        <label class="label">Item from {{ a.name }}</label>
                        <select v-model="f.item_id" class="input">
                            <option v-for="i in a.items" :key="i.id" :value="i.id">{{ i.name }} ×{{ i.quantity }}</option>
                        </select>
                    </div>
                    <div v-if="action === 'give'">
                        <label class="label">Quantity</label>
                        <input v-model.number="f.quantity" type="number" min="1" :max="chosenItem?.quantity" class="input" />
                    </div>
                </div>
                <div v-if="chosenItem" class="text-xs text-vault-400">{{ chosenItem.details?.effect || chosenItem.category }} <ItemTip :item="chosenItem" /></div>
                <div v-if="action === 'use_item'" class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="label">Heal (number or dice, optional)</label>
                        <input v-model="f.heal" class="input font-mono" placeholder="e.g. 1d6" />
                    </div>
                    <div>
                        <label class="label">Where</label>
                        <select v-model="f.location" class="input">
                            <option value="all">Every location</option>
                            <option v-for="l in t.hit_locations" :key="l.key" :value="l.key">{{ l.label }}</option>
                        </select>
                    </div>
                    <label class="flex items-center gap-2 text-sm text-vault-300"><input v-model="f.remove_bleeding" type="checkbox" class="accent-pip-500" /> Stops bleeding</label>
                </div>
            </div>

            <!-- assist / note -->
            <div v-if="action === 'assist' || action === 'note'">
                <label class="label">{{ action === 'assist' ? 'How are they helping? (optional)' : 'Note' }}</label>
                <input v-model="f.notes" class="input" />
            </div>
            <p v-if="action === 'ride'" class="text-sm text-vault-300">{{ a.name }} {{ t.kind === 'vehicle' ? 'gets into' : 'climbs onto' }} {{ t.name }}.</p>
            <p v-if="action === 'dismount'" class="text-sm text-vault-300">{{ a.name }} gets off.</p>

            <!-- overseer tools -->
            <div v-if="['damage', 'heal', 'rads'].includes(action)" class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label class="label">Amount (number or dice)</label>
                    <input v-model="f.amount" class="input font-mono" placeholder="e.g. 2d6" />
                </div>
                <div v-if="action !== 'rads'">
                    <label class="label">Where</label>
                    <select v-model="f.location" class="input">
                        <option v-for="l in t.hit_locations" :key="l.key" :value="l.key">{{ l.label }} ({{ l.current }}/{{ l.max }})</option>
                        <option value="all">Every location</option>
                    </select>
                </div>
                <label v-if="action === 'damage'" class="flex items-center gap-2 text-sm text-vault-300"><input v-model="f.soak" type="checkbox" class="accent-pip-500" /> Armour soaks</label>
            </div>
            <EffectForm v-if="action === 'effect'" :conditions="conditions" :locations="t.hit_locations" :busy="busy" :errors="errors" @submit="send" />
            <div v-if="action === 'remove_effect'">
                <label class="label">Effect</label>
                <select v-model="f.effect_id" class="input">
                    <option v-for="e in t.effects" :key="e.id" :value="e.id">{{ e.name }}</option>
                </select>
            </div>
            <div v-if="action === 'new_item'" class="space-y-2">
                <input v-model="q" class="input" placeholder="Search the catalogue…" />
                <div v-if="results.length && !f.catalogue_item" class="max-h-48 divide-y divide-vault-800 overflow-y-auto border border-vault-700">
                    <button v-for="r in results" :key="r.id" class="block w-full px-3 py-1.5 text-left text-sm hover:bg-vault-800" @click="f.catalogue_item = r; f.name = r.name">
                        {{ r.name }} <span class="text-xs text-vault-500">{{ r.category }}</span>
                    </button>
                </div>
                <div class="grid gap-3 sm:grid-cols-3">
                    <div class="sm:col-span-2">
                        <label class="label">Item</label>
                        <input v-model="f.name" class="input" placeholder="or type a custom item" @input="f.catalogue_item = null" />
                    </div>
                    <div>
                        <label class="label">Quantity</label>
                        <input v-model.number="f.quantity" type="number" min="1" class="input" />
                    </div>
                </div>
            </div>

            <p v-for="(e, k) in action === 'effect' ? {} : errors" :key="k" class="error">{{ e }}</p>
            <div v-if="action !== 'effect'" class="mt-4 flex justify-end">
                <button class="btn-primary" :disabled="busy" @click="send()">{{ options.find((o) => o.key === action)?.label }}</button>
            </div>
        </template>
    </Modal>
</template>
