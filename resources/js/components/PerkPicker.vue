<script setup>
// Adding perks: every perk as an expandable bullet with an Add button. Favourites go to the top, then
// what can be taken right now; anything that can't be taken says why.
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Modal from '@/components/Modal.vue';
import PerkItem from '@/components/PerkItem.vue';

const props = defineProps({ character: Object, options: Array });
const emit = defineEmits(['close']);
const c = computed(() => props.character);

// the perk list is only sent when asked for, so keep it once it arrives (later reloads leave it out)
const all = ref(props.options || null);
watch(
    () => props.options,
    (v) => v && (all.value = v),
);
const filter = ref('');
const onlyAvailable = ref(false);
const busy = ref(null);
const owned = computed(() => new Set(c.value.perks.map((p) => p.id)));
const favourites = computed(() => new Set(c.value.favourite_perks));
const usesPoints = computed(() => c.value.levels_up);

/** null when it can be added, otherwise why not */
const blocked = (p) => {
    if (owned.value.has(p.id)) return 'Taken';
    if (usesPoints.value && p.level > c.value.level) return `Level ${p.level}`;
    if (usesPoints.value && c.value.perk_points < 1) return 'No points';
    return null;
};
const list = computed(() => {
    const q = filter.value.trim().toLowerCase();
    return (all.value || [])
        .filter((p) => !q || p.name.toLowerCase().includes(q) || (p.tree || '').toLowerCase().includes(q) || (p.description || '').toLowerCase().includes(q))
        .filter((p) => !onlyAvailable.value || !blocked(p))
        .map((p) => ({ p, fav: favourites.value.has(p.id), ok: !blocked(p) }))
        .sort((a, b) => b.fav - a.fav || b.ok - a.ok || a.p.level - b.p.level || a.p.name.localeCompare(b.p.name))
        .map((x) => x.p);
});

const opts = { preserveScroll: true, preserveState: true, onFinish: () => (busy.value = null) };
const add = (p) => {
    busy.value = p.id;
    router.post(`/characters/${c.value.id}/perks`, { perk_id: p.id }, opts);
};
const favourite = (p) => router.post(`/characters/${c.value.id}/perks/${p.id}/favourite`, {}, opts);
</script>

<template>
    <Modal title="Add a perk" wide @close="emit('close')">
        <div class="mb-3 flex flex-wrap items-center gap-3 text-sm">
            <span v-if="usesPoints" class="chip" :class="c.perk_points ? 'border-amber-glow/70 text-amber-glow' : ''">
                Perk points: <b class="ml-1 font-mono">{{ c.perk_points }}</b>
            </span>
            <label class="flex items-center gap-2 text-xs text-vault-400">
                <input v-model="onlyAvailable" type="checkbox" class="accent-pip-500" /> Only perks I can take now
            </label>
        </div>
        <input v-model="filter" class="input mb-2" placeholder="Search perks, trees or descriptions" aria-label="Search perks" />
        <p v-if="!all" class="py-4 text-sm text-vault-400">Loading…</p>
        <p v-else-if="!list.length" class="py-4 text-sm text-vault-500">No perks match.</p>
        <ul v-else class="text-sm">
            <PerkItem
                v-for="p in list"
                :key="p.id"
                :perk="p"
                :favourite="favourites.has(p.id)"
                can-favourite
                :muted="!!blocked(p)"
                @favourite="favourite"
            >
                <button v-if="!blocked(p)" class="btn-primary px-2 py-0.5 text-xs" :disabled="busy === p.id" @click="add(p)">Add</button>
                <span v-else class="chip text-[10px]" :class="blocked(p) === 'Taken' ? 'border-pip-500/60 text-pip-300' : ''">{{ blocked(p) }}</span>
            </PerkItem>
        </ul>
        <p class="mt-3 text-xs text-vault-500">
            Tap a perk to read it. ♥ favourites a perk (even one you can't take yet) so it sits at the top of this list.
            <template v-if="usesPoints"> Each perk costs a perk point; you get one every even level.</template>
        </p>
    </Modal>
</template>
