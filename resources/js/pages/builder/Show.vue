<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import EffectChips from '@/components/EffectChips.vue';
import ItemTip from '@/components/ItemTip.vue';
import Modal from '@/components/Modal.vue';
import QuickEntityModal from '@/components/QuickEntityModal.vue';
import Tip from '@/components/Tip.vue';
import { TEAM_STYLES, team } from '@/lib/teams';

const props = defineProps({
    encounter: Object,
    combatants: Array,
    teamXp: Object,
    teams: Array,
    statBlocks: Array,
    characters: Array,
    parties: Array,
    kinds: Object,
});
const opts = { preserveScroll: true, preserveState: true };
const ABILITIES = ['W', 'I', 'L', 'D', 'C', 'A', 'P', 'E', 'S'];

// ---------- encounter details ----------
const name = ref(props.encounter.name);
const notes = ref(props.encounter.notes || '');
const save = (data) => router.patch(`/encounter-builder/${props.encounter.id}`, data, opts);
// everything else saves as you change it; this saves the name and notes and goes back to the list
const saveAll = () => router.post(`/encounter-builder/${props.encounter.id}/save`, { name: name.value, notes: notes.value });
const destroy = () => confirm(`Delete ${props.encounter.name}? NPCs made for it are deleted too.`) && router.delete(`/encounter-builder/${props.encounter.id}`);

// ---------- combatants ----------
const byTeam = computed(() => {
    const groups = {};
    for (const c of props.combatants) (groups[c.team] ||= []).push(c);
    return props.teams.filter((t) => groups[t]).map((t) => ({ team: t, list: groups[t] }));
});
const update = (c, data) => router.patch(`/encounter-builder/combatants/${c.id}`, data, opts);
const duplicate = (c) => router.post(`/encounter-builder/combatants/${c.id}/duplicate`, {}, opts);
const rollLoot = (c) => router.post(`/encounter-builder/combatants/${c.id}/loot`, {}, opts);
const remove = (c) => confirm(`Remove ${c.character.name}?`) && router.delete(`/encounter-builder/combatants/${c.id}`, opts);

// ---------- adding ----------
const tab = ref('compendium');
const addTeam = ref('red');
const blockQuery = ref('');
const quantity = ref(1);
const blockSort = ref('name');
const blockDesc = ref(false);
// "1/2CR (25xp)" → 0.5; blocks without a CR sort last
const crValue = (cr) => {
    const m = /([\d./]+)\s*CR/i.exec(cr || '');
    if (!m) return null;
    const [a, b] = m[1].split('/').map(Number);
    return b ? a / b : a;
};
const byName = (a, b) => a.name.localeCompare(b.name, undefined, { sensitivity: 'base' });
const SORTS = {
    name: byName,
    type: (a, b) => (a.type || '~').localeCompare(b.type || '~', undefined, { sensitivity: 'base' }) || byName(a, b),
    cr: (a, b) => (crValue(a.cr) ?? Infinity) - (crValue(b.cr) ?? Infinity) || byName(a, b),
};
const blocks = computed(() => {
    const q = blockQuery.value.toLowerCase();
    const list = props.statBlocks.filter(
        (b) => !q || b.name.toLowerCase().includes(q) || (b.type || '').toLowerCase().includes(q) || (b.category || '').toLowerCase().includes(q),
    );
    list.sort(SORTS[blockSort.value]);
    if (blockDesc.value) {
        // keep blocks with no CR (or type) at the bottom either way
        const blank = list.filter((b) => (blockSort.value === 'cr' ? crValue(b.cr) === null : blockSort.value === 'type' && !b.type));
        return [...list.filter((b) => !blank.includes(b)).reverse(), ...blank];
    }
    return list;
});
const addBlock = (b) => router.post(`/encounter-builder/${props.encounter.id}/stat-blocks`, { stat_block_id: b.id, quantity: quantity.value, team: addTeam.value }, opts);
const charQuery = ref('');
const chars = computed(() => {
    const q = charQuery.value.toLowerCase();
    return props.characters.filter((c) => !q || c.name.toLowerCase().includes(q) || c.owner.toLowerCase().includes(q));
});
const addChar = (c) => router.post(`/encounter-builder/${props.encounter.id}/characters`, { character_id: c.id, team: addTeam.value }, opts);
const quick = ref(false);

// ---------- start ----------
const starting = ref(false);
const partyId = ref(props.parties[0]?.id ?? null);
const initiative = ref('alternating');
const surpriseTeam = ref('');
const picks = reactive({});
const party = computed(() => props.parties.find((p) => p.id === partyId.value));
watch(
    party,
    (p) => {
        for (const c of p?.characters || []) {
            picks[c.id] ??= { on: !c.in_encounter && !c.npc && c.active && c.kind !== 'vehicle', team: 'green' };
        }
    },
    { immediate: true },
);
const startErrors = ref({});
const start = () =>
    router.post(
        `/encounter-builder/${props.encounter.id}/start`,
        {
            party_id: partyId.value,
            initiative: initiative.value,
            surprise_team: surpriseTeam.value || null,
            members: (party.value?.characters || []).filter((c) => !c.in_encounter && picks[c.id]?.on).map((c) => ({ character_id: c.id, team: picks[c.id].team })),
        },
        { onError: (e) => (startErrors.value = e) },
    );
const totalXp = computed(() => Object.values(props.teamXp).reduce((s, t) => s + t.xp, 0));
</script>

<template>
    <Head :title="`Builder: ${encounter.name}`" />

    <div class="mb-4 flex flex-wrap items-start gap-3">
        <div class="mr-auto min-w-64 flex-1">
            <Link href="/encounter-builder" class="font-mono text-[11px] tracking-[0.2em] text-vault-500 uppercase hover:text-pip-300">← Encounter builder</Link>
            <input v-model="name" class="input mt-1 max-w-xl font-mono text-lg font-semibold" aria-label="Encounter name" @change="save({ name })" />
        </div>
        <button class="btn-danger" @click="destroy">Delete</button>
        <button class="btn-ghost" :disabled="!name.trim()" title="Changes save as you go; this saves and goes back to your encounters" @click="saveAll">Save encounter</button>
        <button class="btn-primary" :disabled="!combatants.length" @click="starting = true">Start encounter →</button>
    </div>

    <!-- team XP -->
    <section class="panel mb-6 flex flex-wrap items-center gap-3 p-3">
        <span class="panel-title">XP for defeating each team <Tip title="Team XP" text="The total of the XP values of everyone on a team: what the party earns for defeating that team. Set each NPC's XP value below or on their sheet." /></span>
        <span v-if="!combatants.length" class="text-sm text-vault-500">Add someone to the encounter.</span>
        <span v-for="(t, key) in teamXp" :key="key" class="flex items-center gap-1.5 border px-2 py-1 font-mono text-xs" :class="team(key).border">
            <span class="h-2.5 w-2.5 rounded-full" :class="team(key).bg"></span>
            <span :class="team(key).text">{{ TEAM_STYLES[key]?.label }}</span>
            <span class="text-vault-400">{{ t.count }} ·</span>
            <b class="text-pip-300">{{ t.xp }} xp</b>
        </span>
        <span v-if="combatants.length" class="ml-auto font-mono text-xs text-vault-500">all teams: {{ totalXp }} xp</span>
    </section>

    <div class="grid gap-6 xl:grid-cols-[1fr_380px]">
        <!-- combatants by team -->
        <div class="space-y-6">
            <p v-if="!combatants.length" class="panel p-6 text-sm text-vault-400">Nobody here yet. Add NPCs from the compendium, make a quick NPC, or add an existing character.</p>
            <section v-for="g in byTeam" :key="g.team">
                <h2 class="panel-title mb-2" :class="team(g.team).text">● {{ TEAM_STYLES[g.team].label }} · {{ teamXp[g.team]?.xp ?? 0 }} xp</h2>
                <div class="space-y-3">
                    <div v-for="c in g.list" :key="c.id" class="panel border-l-4 p-3" :class="team(c.team).border">
                        <div class="flex flex-wrap items-start gap-2">
                            <div class="mr-auto min-w-0">
                                <Link :href="`/characters/${c.character.id}`" class="font-semibold text-vault-200 hover:text-pip-300">{{ c.character.name }}</Link>
                                <span v-if="c.character.kind !== 'pc'" class="chip ml-1.5 text-[10px]">{{ c.character.kind_label }}</span>
                                <div class="text-xs text-vault-400">
                                    {{ c.character.concept || c.character.phenotype || '' }}
                                    <span v-if="c.character.owner"> · {{ c.character.owner }}</span>
                                    <span v-if="c.character.source && c.character.source !== c.character.name"> · from {{ c.character.source }}</span>
                                </div>
                            </div>
                            <select :value="c.team" class="rounded border border-vault-700 bg-vault-950 px-1 py-0.5 text-xs" :aria-label="`Team for ${c.character.name}`" @change="update(c, { team: $event.target.value })">
                                <option v-for="t in teams" :key="t" :value="t">{{ TEAM_STYLES[t].label }}</option>
                            </select>
                            <label class="flex items-center gap-1 text-xs text-vault-400">
                                CR
                                <input :value="c.character.cr" class="w-14 rounded border border-vault-700 bg-vault-950 px-1 py-0.5 font-mono text-xs" @change="update(c, { cr: $event.target.value || null })" />
                            </label>
                            <label class="flex items-center gap-1 text-xs text-vault-400">
                                XP
                                <input :value="c.character.xp_value" type="number" min="0" class="w-20 rounded border border-vault-700 bg-vault-950 px-1 py-0.5 font-mono text-xs" @change="update(c, { xp_value: $event.target.value === '' ? null : Number($event.target.value) })" />
                            </label>
                        </div>

                        <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 font-mono text-[11px] text-vault-400">
                            <span>HP {{ c.character.hp_total }}/{{ c.character.hp_total_max }}</span>
                            <span>AP {{ c.character.ap_max }}</span>
                            <span>
                                <template v-for="(l, i) in c.character.hit_locations" :key="l.key">{{ i ? ' · ' : '' }}{{ l.label }} {{ l.max }}<template v-if="l.soak">/{{ l.soak }}</template></template>
                            </span>
                        </div>
                        <div class="mt-1 flex flex-wrap gap-1.5 font-mono text-[11px] text-vault-300">
                            <span v-for="a in ABILITIES" :key="a">{{ a }}<b class="text-pip-300">{{ c.character.abilities?.[a] ?? '' }}</b></span>
                        </div>
                        <div v-if="c.character.weapons?.length" class="mt-2 flex flex-wrap gap-1">
                            <span v-for="w in c.character.weapons" :key="w.id" class="chip text-[10px]"
                                >⚔ {{ w.name }}<span v-if="w.damage_text" class="ml-1 text-vault-500">{{ w.damage_text }}</span><ItemTip :item="w"
                            /></span>
                        </div>
                        <EffectChips class="mt-2" :effects="c.character.effects" compact />
                        <details v-if="c.character.items.length || c.character.caps" class="mt-2 text-xs">
                            <summary class="cursor-pointer text-vault-400">
                                Inventory: {{ c.character.items.length }} item{{ c.character.items.length === 1 ? '' : 's' }}<span v-if="c.character.caps"> · {{ c.character.caps }} caps</span>
                            </summary>
                            <ul class="mt-1 grid gap-x-4 gap-y-0.5 sm:grid-cols-2">
                                <li v-for="i in c.character.items" :key="i.id" class="text-vault-300">
                                    <span v-if="i.equipped" class="text-pip-400" title="worn / equipped">●</span>
                                    {{ i.name }}<span class="font-mono text-vault-500"> ×{{ i.quantity }}</span><ItemTip :item="i" />
                                    <span v-if="i.notes" class="text-vault-500"> · {{ i.notes }}</span>
                                </li>
                            </ul>
                        </details>

                        <div class="mt-3 flex flex-wrap items-center gap-2 text-xs">
                            <Link :href="`/characters/${c.character.id}`" class="btn-ghost px-2 py-0.5 text-xs">Edit stats, perks & gear</Link>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="duplicate(c)">Duplicate</button>
                            <button v-if="c.character.from_stat_block" class="btn-ghost px-2 py-0.5 text-xs" @click="rollLoot(c)">
                                {{ c.character.items.length ? 'Roll more loot' : 'Roll loot' }}
                            </button>
                            <span class="flex items-center gap-1 font-mono text-[11px] text-vault-400">
                                Bonus
                                <button class="px-1 hover:text-pip-300" aria-label="One less bonus action" @click="update(c, { bonus_actions: Math.max(0, c.bonus_actions - 1) })">−</button>
                                {{ c.bonus_actions }}
                                <button class="px-1 hover:text-pip-300" aria-label="One more bonus action" @click="update(c, { bonus_actions: c.bonus_actions + 1 })">+</button>
                                · Reactions
                                <button class="px-1 hover:text-pip-300" aria-label="One less reaction" @click="update(c, { reactions: Math.max(0, c.reactions - 1) })">−</button>
                                {{ c.reactions }}
                                <button class="px-1 hover:text-pip-300" aria-label="One more reaction" @click="update(c, { reactions: c.reactions + 1 })">+</button>
                            </span>
                            <button class="ml-auto px-1 text-vault-500 hover:text-danger" @click="remove(c)">Remove</button>
                        </div>
                    </div>
                </div>
            </section>

            <section class="panel p-4">
                <label class="label" for="enc-notes">Notes (only you see these)</label>
                <textarea id="enc-notes" v-model="notes" rows="4" class="input" placeholder="Setting, tactics, terrain, loot…" @change="save({ notes })" />
            </section>
        </div>

        <!-- add panel -->
        <aside class="panel h-fit space-y-3 p-4 xl:sticky xl:top-20">
            <h2 class="panel-title">Add to the encounter</h2>
            <div class="flex items-center gap-2">
                <label class="label m-0" for="add-team">Team</label>
                <select id="add-team" v-model="addTeam" class="input py-1 text-sm">
                    <option v-for="t in teams" :key="t" :value="t">{{ TEAM_STYLES[t].label }}</option>
                </select>
            </div>
            <div class="flex gap-1 border-b border-vault-700">
                <button
                    v-for="t in [{ k: 'compendium', l: 'Compendium' }, { k: 'quick', l: 'Quick NPC' }, { k: 'existing', l: 'Existing' }]"
                    :key="t.k"
                    class="-mb-px border-b-2 px-3 py-1.5 text-sm"
                    :class="tab === t.k ? 'border-pip-500 text-pip-300' : 'border-transparent text-vault-400 hover:text-vault-200'"
                    @click="tab = t.k"
                >{{ t.l }}</button>
            </div>

            <div v-if="tab === 'compendium'" class="space-y-2">
                <div class="flex gap-2">
                    <input v-model="blockQuery" class="input" placeholder="Search NPCs & creatures" />
                    <input v-model.number="quantity" type="number" min="1" max="30" class="input w-16 text-center font-mono" aria-label="How many" />
                </div>
                <div class="flex items-center gap-2 text-xs">
                    <label class="label m-0" for="block-sort">Sort</label>
                    <select id="block-sort" v-model="blockSort" class="input py-1 text-xs">
                        <option value="name">Name</option>
                        <option value="type">Type</option>
                        <option value="cr">Challenge rating</option>
                    </select>
                    <button
                        class="btn-ghost shrink-0 px-2 py-1 font-mono text-xs"
                        :aria-label="blockDesc ? 'Descending' : 'Ascending'"
                        :title="blockDesc ? 'Descending' : 'Ascending'"
                        @click="blockDesc = !blockDesc"
                    >{{ blockDesc ? '↓' : '↑' }}</button>
                    <span class="ml-auto whitespace-nowrap text-vault-500">{{ blocks.length }} of {{ statBlocks.length }}</span>
                </div>
                <ul class="max-h-[50vh] divide-y divide-vault-800 overflow-y-auto">
                    <li v-for="b in blocks" :key="b.id" class="flex items-center gap-2 py-1.5 text-sm">
                        <div class="min-w-0 flex-1">
                            <div class="truncate text-vault-200">{{ b.name }}</div>
                            <div class="truncate text-[11px] text-vault-500">{{ b.category }}<span v-if="b.type"> · {{ b.type }}</span><span v-if="b.cr"> · {{ b.cr }}</span></div>
                        </div>
                        <button class="btn-ghost shrink-0 px-2 py-0.5 text-xs" @click="addBlock(b)">+ {{ quantity > 1 ? quantity : '' }}</button>
                    </li>
                </ul>
            </div>

            <div v-if="tab === 'quick'" class="space-y-2 text-sm text-vault-400">
                <p>Make an NPC, creature or vehicle from scratch: abilities, HP, skills, CR and XP.</p>
                <button class="btn-primary w-full" @click="quick = true">New quick NPC</button>
            </div>

            <div v-if="tab === 'existing'" class="space-y-2">
                <input v-model="charQuery" class="input" placeholder="Search characters and NPCs" />
                <ul class="max-h-[50vh] divide-y divide-vault-800 overflow-y-auto">
                    <li v-for="c in chars" :key="c.id" class="flex items-center gap-2 py-1.5 text-sm">
                        <div class="min-w-0 flex-1">
                            <div class="truncate text-vault-200">{{ c.name }}</div>
                            <div class="truncate text-[11px] text-vault-500">{{ kinds[c.kind] }} · {{ c.mine ? 'yours' : c.owner }}<span v-if="c.party"> · {{ c.party }}</span></div>
                        </div>
                        <button class="btn-ghost shrink-0 px-2 py-0.5 text-xs" @click="addChar(c)">+</button>
                    </li>
                </ul>
                <p class="text-[11px] text-vault-500">Existing characters join as they are; removing them from the encounter doesn't delete them.</p>
            </div>
        </aside>
    </div>

    <QuickEntityModal
        v-if="quick"
        :action="`/encounter-builder/${encounter.id}/quick`"
        :team="addTeam"
        :teams="teams"
        :kinds="kinds"
        is-overseer
        @close="quick = false"
    />

    <Modal v-if="starting" title="Start encounter" wide @close="starting = false">
        <div class="space-y-4">
            <p v-if="!parties.length" class="text-sm text-danger">You don't run any parties yet. Make one on the Party page first.</p>
            <template v-else>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="label" for="start-party">Party</label>
                        <select id="start-party" v-model="partyId" class="input">
                            <option v-for="p in parties" :key="p.id" :value="p.id">{{ p.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="label" for="start-init">Initiative <Tip title="Initiative" text="Alternating: players pick one of their characters to act, then you pick an NPC, and so on until one side runs out; the other side finishes; then a new round starts. 'I give turns' lets you hand turns to anyone in any order." /></label>
                        <select id="start-init" v-model="initiative" class="input">
                            <option value="alternating">Alternating (hostile encounter)</option>
                            <option value="overseer">I give turns</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2">
                        <label class="label" for="start-surprise">
                            Surprise round
                            <Tip title="Surprise round" text="VDSG: if one side caught the other off guard, that team acts first in a surprise round: everyone on it takes a turn, in any order. Then round 1 starts as normal for everyone." />
                        </label>
                        <select id="start-surprise" v-model="surpriseTeam" class="input">
                            <option value="">No surprise round</option>
                            <option v-for="t in teams" :key="t" :value="t">{{ TEAM_STYLES[t].label }} team surprises the rest</option>
                        </select>
                    </div>
                </div>
                <div>
                    <div class="label">Who from {{ party?.name }} takes part?</div>
                    <p v-if="!party?.characters.length" class="text-sm text-vault-400">This party has no characters yet.</p>
                    <div v-else class="max-h-[45vh] divide-y divide-vault-800 overflow-y-auto border border-vault-700">
                        <label v-for="c in party.characters" :key="c.id" class="flex items-center gap-3 px-3 py-2 text-sm" :class="c.in_encounter ? 'opacity-50' : ''">
                            <input v-model="picks[c.id].on" type="checkbox" class="accent-pip-500" :disabled="c.in_encounter" />
                            <span class="flex-1 text-vault-200">
                                {{ c.name }}
                                <span class="text-xs text-vault-500">{{ kinds[c.kind] }} · {{ c.owner }}{{ c.active ? '' : ' · inactive' }}{{ c.in_encounter ? ' · already in' : '' }}</span>
                            </span>
                            <select v-model="picks[c.id].team" class="rounded border border-vault-700 bg-vault-950 px-1 py-0.5 text-xs" :aria-label="`Team for ${c.name}`" :disabled="c.in_encounter">
                                <option v-for="t in teams" :key="t" :value="t">{{ TEAM_STYLES[t].label }}</option>
                            </select>
                        </label>
                    </div>
                </div>
                <p v-for="(e, k) in startErrors" :key="k" class="error">{{ e }}</p>
                <div class="flex justify-end"><button class="btn-primary" @click="start">Start turn based mode</button></div>
            </template>
        </div>
    </Modal>
</template>
