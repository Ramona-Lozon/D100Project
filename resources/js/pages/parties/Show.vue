<script setup>
import { Head, Link, router, useForm, usePage, usePoll } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AddItemModal from '@/components/AddItemModal.vue';
import AdjustModal from '@/components/AdjustModal.vue';
import EffectModal from '@/components/EffectModal.vue';
import EntityCard from '@/components/EntityCard.vue';
import InventoryTable from '@/components/InventoryTable.vue';
import Modal from '@/components/Modal.vue';
import QuickEntityModal from '@/components/QuickEntityModal.vue';
import SendItemModal from '@/components/SendItemModal.vue';
import Tip from '@/components/Tip.vue';
import { TEAM_STYLES } from '@/lib/teams';

const props = defineProps({
    party: Object,
    isOverseer: Boolean,
    mine: Array,
    vehicles: Array,
    others: Array,
    members: Array,
    invitable: Array,
    looseCharacters: Array,
    encounters: Array,
    conditions: Array,
    kinds: Object,
});
usePoll(4000, { only: ['mine', 'vehicles', 'others', 'encounters'] });
const me = computed(() => usePage().props.auth.user);
const opts = { preserveScroll: true };

// ---------- modals ----------
const adjusting = ref(null);
const effecting = ref(null);
const giving = ref(null);
const sending = ref(null);
const quick = ref(false);
const starting = ref(false);

const everyone = computed(() => [...props.mine, ...props.vehicles, ...props.others]);
const canEdit = (c) => props.isOverseer || c.user_id === me.value.id || c.kind === 'vehicle';
const recipients = computed(() =>
    everyone.value
        .filter((c) => c.id !== sending.value?.character_id)
        .map((c) => ({ id: c.id, name: c.name, owner: c.owner, kind: c.kind, direct: canEdit(c) })),
);

const setActive = (c, active) => router.patch(`/characters/${c.id}`, { active }, { ...opts, preserveState: true });
const leave = (c) => confirm(`Take ${c.name} out of the party?`) && router.delete(`/parties/${props.party.id}/characters/${c.id}`, opts);

// ---------- inventory viewer ----------
const holderId = ref('combined');
const holders = computed(() => (props.isOverseer ? everyone.value : [...props.mine, ...props.vehicles]));
const activeHolders = computed(() => holders.value.filter((c) => c.active || c.kind === 'vehicle'));
const combined = computed(() => {
    const map = new Map();
    for (const c of activeHolders.value) {
        for (const i of c.items) {
            const key = `${i.item_id ?? 'x'}|${i.name}`;
            const row = map.get(key) || { ...i, id: key, quantity: 0, holders: [] };
            row.quantity += i.quantity;
            row.holders.push(`${c.name} (${i.quantity})`);
            map.set(key, row);
        }
    }
    return [...map.values()].map((r) => ({ ...r, holders: r.holders.join(', ') })).sort((a, b) => a.name.localeCompare(b.name));
});
const holder = computed(() => holders.value.find((c) => c.id === holderId.value));

// ---------- members ----------
const inviteIds = ref([]);
const invite = () => router.post(`/parties/${props.party.id}/invite`, { user_ids: inviteIds.value }, { ...opts, onSuccess: () => (inviteIds.value = []) });
const removeMember = (m) => confirm(`Remove ${m.name}?`) && router.delete(`/parties/${props.party.id}/members/${m.id}`, opts);
const leaveParty = () => confirm(`Leave ${props.party.name}?`) && router.delete(`/parties/${props.party.id}/members/${me.value.id}`);
const attachId = ref(null);
const attach = () => router.post(`/parties/${props.party.id}/characters`, { character_id: attachId.value }, { ...opts, onSuccess: () => (attachId.value = null) });
const disband = () => confirm(`Disband ${props.party.name}? Characters are kept.`) && router.delete(`/parties/${props.party.id}`);

// ---------- start turn based mode ----------
const tbm = useForm({ name: 'Combat', combatants: [], initiative: 'alternating' });
const picks = ref({});
const openStart = () => {
    picks.value = Object.fromEntries(
        everyone.value.map((c) => [c.id, { on: c.active !== false && c.kind !== 'vehicle', team: c.kind === 'npc' ? 'red' : 'green' }]),
    );
    starting.value = true;
};
const start = () =>
    tbm
        .transform((d) => ({
            ...d,
            combatants: Object.entries(picks.value)
                .filter(([, p]) => p.on)
                .map(([id, p]) => ({ character_id: Number(id), team: p.team })),
        }))
        .post(`/parties/${props.party.id}/encounters`);
</script>

<template>
    <Head :title="party.name" />

    <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="font-mono text-[11px] tracking-[0.2em] text-vault-500 uppercase">Party dashboard</p>
            <h1 class="font-mono text-2xl font-semibold text-vault-200">{{ party.name }}</h1>
            <p class="text-sm text-vault-400">Overseer: {{ party.gm }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button class="btn-ghost" @click="quick = true">+ {{ isOverseer ? 'NPC, mount or vehicle' : 'Mount, pet or vehicle' }}</button>
            <button v-if="isOverseer" class="btn-primary" @click="openStart">Start turn based mode</button>
        </div>
    </div>

    <div v-if="encounters.length" class="panel mb-6 flex flex-wrap items-center gap-3 border-amber-glow/50 p-4">
        <span class="panel-title text-amber-glow!">Turn based mode</span>
        <Link v-for="e in encounters" :key="e.id" :href="`/encounters/${e.id}`" class="btn-primary">{{ e.name }} · round {{ e.round }} →</Link>
    </div>

    <div class="grid gap-6 xl:grid-cols-[1fr_300px]">
        <div class="space-y-8">
            <!-- your characters -->
            <section>
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <h2 class="panel-title mr-auto">{{ isOverseer ? 'Your NPCs & creatures' : 'Your characters' }}</h2>
                    <template v-if="looseCharacters.length">
                        <select v-model="attachId" class="input max-w-60 py-1 text-xs" aria-label="Add a character to the party">
                            <option :value="null">Add a character…</option>
                            <option v-for="c in looseCharacters" :key="c.id" :value="c.id">{{ c.name }}{{ c.mine ? '' : ` (${c.owner})` }}</option>
                        </select>
                        <button class="btn-ghost px-2 py-1 text-xs" :disabled="!attachId" @click="attach">Add</button>
                    </template>
                </div>
                <p v-if="!mine.length" class="panel p-4 text-sm text-vault-400">Nobody here yet. Add one of your characters, or a mount or pet.</p>
                <div class="grid gap-3 sm:grid-cols-2 2xl:grid-cols-3">
                    <EntityCard v-for="c in mine" :key="c.id" :c="c" :show-owner="false" can-edit-effects>
                        <template #corner>
                            <label class="flex items-center gap-1 text-[11px] text-vault-400">
                                <input type="checkbox" class="accent-pip-500" :checked="c.active" @change="setActive(c, $event.target.checked)" /> Active
                                <Tip title="Active" text="Active characters are the ones you're playing right now. Their inventories count towards the combined inventory, and they're picked by default for turn based mode." />
                            </label>
                        </template>
                        <template #actions>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="adjusting = c">HP / rads</button>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="effecting = c">Effect</button>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="giving = c">Add item</button>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="holderId = c.id">Inventory</button>
                            <button class="px-1 text-xs text-vault-500 hover:text-danger" @click="leave(c)">Leave</button>
                        </template>
                    </EntityCard>
                </div>
            </section>

            <!-- vehicles -->
            <section>
                <h2 class="panel-title mb-3">Vehicles</h2>
                <p v-if="!vehicles.length" class="panel p-4 text-sm text-vault-400">No vehicles, carts or bikes yet.</p>
                <div class="grid gap-3 sm:grid-cols-2 2xl:grid-cols-3">
                    <EntityCard v-for="v in vehicles" :key="v.id" :c="v" can-edit-effects>
                        <template #actions>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="holderId = v.id">Cargo ({{ v.items.length }})</button>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="giving = v">Load item</button>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="adjusting = v">Damage / repair</button>
                            <button v-if="isOverseer || v.user_id === me.id" class="px-1 text-xs text-vault-500 hover:text-danger" @click="leave(v)">Remove</button>
                        </template>
                    </EntityCard>
                </div>
            </section>

            <!-- everyone else -->
            <section>
                <h2 class="panel-title mb-3">{{ isOverseer ? 'The party' : 'Party members' }}</h2>
                <p v-if="!others.length" class="panel p-4 text-sm text-vault-400">No one else has joined with a character yet.</p>
                <div class="grid gap-3 sm:grid-cols-2 2xl:grid-cols-3">
                    <EntityCard v-for="c in others" :key="c.id" :c="c" :can-edit-effects="isOverseer">
                        <template v-if="isOverseer" #actions>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="adjusting = c">Damage / heal / rads</button>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="effecting = c">Effect</button>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="giving = c">Give item</button>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="holderId = c.id">Inventory</button>
                        </template>
                    </EntityCard>
                </div>
            </section>

            <!-- inventory -->
            <section class="panel p-4">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <h2 class="panel-title mr-auto">Inventory</h2>
                    <select v-model="holderId" class="input max-w-64 py-1 text-sm" aria-label="Whose inventory">
                        <option value="combined">Combined: active characters & vehicles</option>
                        <option v-for="c in holders" :key="c.id" :value="c.id">{{ c.name }}{{ c.kind === 'vehicle' ? ' (vehicle)' : '' }}</option>
                    </select>
                    <button v-if="holder && canEdit(holder)" class="btn-primary px-2 py-1 text-xs" @click="giving = holder">+ Add</button>
                </div>
                <InventoryTable v-if="holderId === 'combined'" :items="combined" show-holder />
                <template v-else-if="holder">
                    <p class="mb-2 text-xs text-vault-500">
                        Weapon slots: {{ holder.slots.used }}/{{ holder.slots.total }}
                        <Tip title="Weapon slots" text="Everyone has 2 weapon slots. Armour with Equip Slots (+N) adds general slots; holsters add a slot for their weapon type (max 4 holsters)." />
                    </p>
                    <InventoryTable :items="holder.items" :can-edit="canEdit(holder)" @send="sending = $event" />
                </template>
            </section>
        </div>

        <!-- sidebar -->
        <aside class="space-y-6">
            <section class="panel p-4">
                <h2 class="panel-title mb-3">Players</h2>
                <ul class="space-y-1.5 text-sm">
                    <li class="flex items-center gap-2"><span class="text-vault-200">{{ party.gm }}</span><span class="chip border-amber-glow/60 text-[10px] text-amber-glow">Overseer</span></li>
                    <li v-for="m in members" :key="m.id" class="flex items-center gap-2">
                        <span :class="m.status === 'joined' ? 'text-vault-200' : 'text-vault-500 italic'">{{ m.name }}</span>
                        <span v-if="m.status !== 'joined'" class="chip text-[10px]">invited</span>
                        <button v-if="isOverseer" class="ml-auto text-xs text-vault-500 hover:text-danger" @click="removeMember(m)">remove</button>
                    </li>
                </ul>
                <div v-if="isOverseer && invitable.length" class="mt-4">
                    <label class="label">Invite players</label>
                    <select v-model="inviteIds" multiple class="input h-28">
                        <option v-for="u in invitable" :key="u.id" :value="u.id">{{ u.name }}</option>
                    </select>
                    <button class="btn-primary mt-2 w-full" :disabled="!inviteIds.length" @click="invite">Send invites</button>
                </div>
                <button v-if="!isOverseer" class="btn-ghost mt-4 w-full text-xs" @click="leaveParty">Leave party</button>
                <button v-else class="btn-danger mt-4 w-full text-xs" @click="disband">Disband party</button>
            </section>
        </aside>
    </div>

    <AdjustModal v-if="adjusting" :character="adjusting" @close="adjusting = null" />
    <EffectModal v-if="effecting" :character="effecting" :conditions="conditions" @close="effecting = null" />
    <AddItemModal v-if="giving" :character-id="giving.id" @close="giving = null" />
    <SendItemModal v-if="sending" :item="sending" :recipients="recipients" @close="sending = null" />
    <QuickEntityModal v-if="quick" :party-id="party.id" :is-overseer="isOverseer" :kinds="kinds" :members="members.filter((m) => m.status === 'joined')" @close="quick = false" />

    <Modal v-if="starting" title="Start turn based mode" wide @close="starting = false">
        <div class="space-y-3">
            <div>
                <label class="label">Name</label>
                <input v-model="tbm.name" class="input" />
            </div>
            <div>
                <label class="label">Initiative</label>
                <select v-model="tbm.initiative" class="input">
                    <option value="alternating">Alternating: players pick, then I pick (hostile encounters)</option>
                    <option value="overseer">I give turns to whoever I like</option>
                </select>
            </div>
            <p class="text-xs text-vault-400">Pick who's in it and their team. Team green is always friendly. For prepared fights, use the encounter builder.</p>
            <div class="max-h-[50vh] divide-y divide-vault-800 overflow-y-auto rounded border border-vault-700">
                <label v-for="c in everyone" :key="c.id" class="flex items-center gap-3 px-3 py-2 text-sm">
                    <input v-model="picks[c.id].on" type="checkbox" class="accent-pip-500" />
                    <span class="flex-1 text-vault-200">{{ c.name }} <span class="text-xs text-vault-500">{{ c.kind_label }} · {{ c.owner }}</span></span>
                    <select v-model="picks[c.id].team" class="rounded border border-vault-700 bg-vault-950 px-1 py-0.5 text-xs" :aria-label="`Team for ${c.name}`">
                        <option v-for="(t, key) in TEAM_STYLES" :key="key" :value="key">{{ t.label }}</option>
                    </select>
                </label>
            </div>
            <p v-for="(e, k) in tbm.errors" :key="k" class="error">{{ e }}</p>
            <div class="flex justify-end"><button class="btn-primary" :disabled="tbm.processing" @click="start">Start</button></div>
        </div>
    </Modal>
</template>
