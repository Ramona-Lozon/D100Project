<script setup>
// Pick a status effect from the rules, or make a custom one. Emits the payload; the parent decides where it goes.
import { computed, reactive } from 'vue';

const props = defineProps({ conditions: Array, locations: Array, busy: Boolean, errors: Object });
const emit = defineEmits(['submit']);
const f = reactive({ key: 'bleeding', name: '', die_size: 4, positive: false, ticks: 'start', location: '', notes: '' });
const chosen = computed(() => props.conditions.find((c) => c.key === f.key));
const pick = (key) => {
    f.key = key;
    const c = props.conditions.find((x) => x.key === key);
    if (c) Object.assign(f, { die_size: c.die, positive: c.positive, ticks: c.ticks, name: '' });
};
const submit = () =>
    emit('submit', {
        key: f.key || null,
        name: f.key ? null : f.name,
        die_size: f.die_size || null,
        positive: f.positive,
        ticks: f.ticks,
        location: f.location || null,
        notes: f.notes || null,
    });
</script>

<template>
    <div class="space-y-3">
        <div>
            <label class="label">Effect</label>
            <select :value="f.key" class="input" @change="pick($event.target.value)">
                <option v-for="c in conditions" :key="c.key" :value="c.key">{{ c.positive ? '＋' : '−' }} {{ c.name }}</option>
                <option value="">Custom…</option>
            </select>
            <p v-if="chosen" class="mt-1 text-xs text-vault-400">{{ chosen.text }}</p>
        </div>
        <div v-if="!f.key" class="grid gap-3 sm:grid-cols-2">
            <div class="sm:col-span-2">
                <label class="label">Name</label>
                <input v-model="f.name" class="input" placeholder="e.g. Radscorpion venom" />
            </div>
            <label class="flex items-center gap-2 text-sm text-vault-300"><input v-model="f.positive" type="checkbox" class="accent-pip-500" /> Positive (buff)</label>
            <div>
                <label class="label">Die drops at</label>
                <select v-model="f.ticks" class="input">
                    <option value="start">Start of their turn</option>
                    <option value="end">End of their turn</option>
                    <option value="none">Never (remove by hand)</option>
                </select>
            </div>
        </div>
        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label class="label">Status die (sides)</label>
                <select v-model.number="f.die_size" class="input">
                    <option :value="null">No die</option>
                    <option v-for="d in [1, 2, 3, 4, 6, 8, 10, 12, 20]" :key="d" :value="d">{{ d === 1 ? '1 (one turn)' : 'd' + d }}</option>
                </select>
            </div>
            <div v-if="locations?.length">
                <label class="label">Location (optional)</label>
                <select v-model="f.location" class="input">
                    <option value="">—</option>
                    <option v-for="l in locations" :key="l.key" :value="l.key">{{ l.label }}</option>
                </select>
            </div>
        </div>
        <div>
            <label class="label">Notes</label>
            <input v-model="f.notes" class="input" placeholder="optional" />
        </div>
        <p v-for="(e, k) in errors || {}" :key="k" class="error">{{ e }}</p>
        <div class="flex justify-end"><button class="btn-primary" :disabled="busy || (!f.key && !f.name)" @click="submit">Apply effect</button></div>
    </div>
</template>
