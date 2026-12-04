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
const emit = defineEmits(['close']);

const RIDEABLE = ['mount', 'beast', 'vehicle'];
const a = computed(() => props.actor?.character);
const t = computed(() => props.target.character);
const self = computed(() => props.actor && props.actor.id === props.target.id);
const myTurn = computed(() => props.isOverseer || (props.actor && props.actor.id === props.currentId));

const options = computed(() => {
    const list = [];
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
const UNARMED = { id: null, name: 'Unarmed', skill: 'Unarmed', damage: '1d4' };
const weapons = computed(() => [...(a.value?.weapons || []), UNARMED]);
const f = reactive({
    weapon_id: weapons.value[0]?.id ?? null,
    skill: weapons.value[0]?.skill ?? 'Unarmed',
    damage: weapons.value[0]?.damage ?? '1d4',
    called: '',
    bonus: '',
    penalty: '',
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
watch(
    () => f.weapon_id,
    (id) => {
        const w = weapons.value.find((x) => x.id === id) || UNARMED;
        f.skill = w.skill;
        f.damage = w.damage;
    },
);
const skillTotal = computed(() => props.actor?.skills.find((s) => s.name === f.skill)?.total ?? 0);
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
const send = (extra = {}) => {
    busy.value = true;
    errors.value = {};
    const payload = { action: action.value, actor_id: props.actor?.id ?? null, target_id: props.target.id };
    const pick = {
        attack: ['weapon_id', 'skill', 'damage', 'called', 'bonus', 'penalty'],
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
        <p v-if="!myTurn" class="rounded border border-amber-glow/40 p-3 text-sm text-amber-glow">
            It's not {{ a ? a.name + "'s" : 'your' }} turn. You can react to attacks against your characters, and change your own sheet, but interacting has to wait for the Overseer to give you the turn.
        </p>
        <p v-else-if="!options.length" class="text-sm text-vault-400">Highlight one of your characters first, then interact with {{ t.name }}.</p>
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
            <div v-if="action === 'attack'" class="space-y-3">
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="label">Weapon</label>
                        <select v-model="f.weapon_id" class="input">
                            <option v-for="w in weapons" :key="w.id ?? 'unarmed'" :value="w.id">{{ w.name }}{{ w.damage_text ? ` (${w.damage_text})` : '' }}</option>
                        </select>
                        <p v-if="a.weapons.length === 0" class="mt-1 text-xs text-vault-500">No weapons equipped. Equip one on the sheet's inventory.</p>
                    </div>
                    <div>
                        <label class="label">Skill</label>
                        <select v-model="f.skill" class="input">
                            <option v-for="s in actor.skills" :key="s.name" :value="s.name">{{ s.name }} ({{ s.total }}%)</option>
                        </select>
                    </div>
                    <div>
                        <label class="label">Damage dice <Tip title="Damage" text="Rolled when the attack lands. Critical hits double the dice. For Melee and Unarmed, the attacker's Strength die is added automatically; for ranged skills their ability die is added as a bonus die to hit." /></label>
                        <input v-model="f.damage" class="input font-mono" />
                    </div>
                    <div>
                        <label class="label">Called shot <Tip title="Called shot" text="Aim for a specific location. Adds 2d10 penalty dice; if the attack hits, it hits that location. Otherwise the d10 of the roll picks the location." /></label>
                        <select v-model="f.called" class="input">
                            <option value="">No (roll location)</option>
                            <option v-for="l in t.hit_locations" :key="l.key" :value="l.key">{{ l.label }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="label">Bonus dice</label>
                        <input v-model="f.bonus" class="input font-mono" placeholder="e.g. 1d6+1d10" />
                    </div>
                    <div>
                        <label class="label">Penalty dice</label>
                        <input v-model="f.penalty" class="input font-mono" placeholder="e.g. 2d10" />
                    </div>
                </div>
                <p class="text-sm text-vault-300">Roll under <b class="font-mono text-pip-300">{{ skillTotal }}%</b>. If it hits, {{ t.name }} gets to react with a defense die.</p>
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
                <div v-if="results.length && !f.catalogue_item" class="max-h-48 divide-y divide-vault-800 overflow-y-auto rounded border border-vault-700">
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
