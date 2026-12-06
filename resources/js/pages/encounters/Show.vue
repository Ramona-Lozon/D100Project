<script setup>
import { Head, Link, router, usePage, usePoll } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ActionEconomy from '@/components/ActionEconomy.vue';
import AttackScreen from '@/components/AttackScreen.vue';
import EntityCard from '@/components/EntityCard.vue';
import InteractModal from '@/components/InteractModal.vue';
import Modal from '@/components/Modal.vue';
import Tip from '@/components/Tip.vue';
import { TEAM_STYLES, team } from '@/lib/teams';

const props = defineProps({
    encounter: Object,
    isOverseer: Boolean,
    combatants: Array,
    attacks: Array,
    modifiers: Array,
    log: Array,
    available: Array,
    conditions: Array,
    teams: Array,
});
usePoll(2000, { only: ['encounter', 'combatants', 'attacks', 'log', 'available'] });
const me = computed(() => usePage().props.auth.user);
const opts = { preserveScroll: true, preserveState: true };

const byId = computed(() => Object.fromEntries(props.combatants.map((c) => [c.id, c])));
const current = computed(() => byId.value[props.encounter.current_combatant_id]);
const mine = computed(() => props.combatants.filter((c) => c.controlled));
const others = computed(() => props.combatants.filter((c) => !c.controlled));
const myTurn = computed(() => current.value?.controlled);

// ---------- highlight ----------
const highlightedId = ref(null);
const highlighted = computed(() => byId.value[highlightedId.value] || null);
const toggleHighlight = (c) => (highlightedId.value = highlightedId.value === c.id ? null : c.id);
// when it becomes one of my characters' turn, highlight it for me
watch(
    () => props.encounter.current_combatant_id,
    (id) => {
        if (byId.value[id]?.controlled) highlightedId.value = id;
    },
    { immediate: true },
);

// ---------- interact ----------
const interacting = ref(null);
const openInteract = (target) => (interacting.value = target);

// ---------- attacks ----------
const openAttackId = ref(null);
const openAttack = computed(() => props.attacks.find((x) => x.id === openAttackId.value && x.status === 'setup') || null);
const waitingToOpen = ref(null); // just started one from Interact: open it as soon as it arrives
const openWaiting = () => {
    const w = waitingToOpen.value;
    const found = w && props.attacks.find((x) => x.status === 'setup' && x.attacker.id === w.attacker && x.target.id === w.target);
    if (found) {
        openAttackId.value = found.id;
        waitingToOpen.value = null;
    }
};
const onAttackStarted = (pair) => {
    waitingToOpen.value = pair;
    openWaiting(); // the new attack usually came back with the response already
};
watch(() => props.attacks, openWaiting);
const setups = computed(() => props.attacks.filter((x) => x.status === 'setup'));
const results = computed(() => props.attacks.filter((x) => x.status !== 'setup'));
const needsMe = (x) => x.my_side && !x.ready[x.my_side];
const confirmHit = (x) => router.post(`/attacks/${x.id}/confirm`, {}, opts);
const denyHit = (x) => confirm(props.isOverseer ? 'Cancel this hit? Nothing will be applied.' : 'Deny this hit? The Overseer will decide.') && router.post(`/attacks/${x.id}/deny`, {}, opts);
const effectName = (key) => props.conditions.find((c) => c.key === key)?.name ?? key;

// ---------- overseer controls ----------
const control = (data) => router.patch(`/encounters/${props.encounter.id}`, data, opts);
const giveTurn = (c) => control({ do: 'set_turn', combatant_id: c.id });
const alternating = computed(() => props.encounter.initiative === 'alternating');
const pick = (c) => router.post(`/encounters/${props.encounter.id}/pick`, { combatant_id: c.id }, opts);
const endTurn = () => router.post(`/encounters/${props.encounter.id}/end-turn`, {}, opts);
const canEndTurn = computed(() => current.value && (props.isOverseer || current.value.controlled));
const sideLabel = (side) => (side === 'players' ? "Players' pick" : "Overseer's pick");
const mySidePick = computed(() => alternating.value && !current.value && props.encounter.next_side === 'players' && mine.value.some((c) => c.can_pick));
const bySide = computed(() => ({
    players: props.combatants.filter((c) => c.side === 'players'),
    overseer: props.combatants.filter((c) => c.side === 'overseer'),
}));
const end = () => confirm('End turn based mode?') && router.patch(`/encounters/${props.encounter.id}`, { do: 'end' });
const setTeam = (c, t) => router.patch(`/combatants/${c.id}`, { team: t }, opts);
const remove = (c) => confirm(`Remove ${c.character.name} from the fight?`) && router.delete(`/combatants/${c.id}`, opts);
const adding = ref(false);
const addIds = ref([]);
const addTeam = ref('red');
const add = () =>
    router.post(`/encounters/${props.encounter.id}/combatants`, { character_ids: addIds.value, team: addTeam.value }, {
        ...opts,
        onSuccess: () => {
            adding.value = false;
            addIds.value = [];
        },
    });
const ridingName = (c) => (c.riding_id ? byId.value[c.riding_id]?.character.name : null);
const time = (iso) => new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
</script>

<template>
    <Head :title="encounter.name" />

    <!-- header -->
    <div class="mb-4 flex flex-wrap items-center gap-3">
        <div class="mr-auto">
            <Link :href="`/parties/${encounter.party.id}`" class="font-mono text-[11px] tracking-[0.2em] text-vault-500 uppercase hover:text-pip-300">← {{ encounter.party.name }}</Link>
            <h1 class="font-mono text-2xl font-semibold text-vault-200">{{ encounter.name }}</h1>
            <p class="text-sm text-vault-400">
                Round <b class="font-mono text-pip-300">{{ encounter.round }}</b> ·
                <template v-if="current">
                    <span :class="team(current.team).text">{{ current.character.name }}</span>'s turn
                    <span v-if="myTurn" class="ml-1 chip border-amber-glow/70 text-amber-glow">YOUR TURN</span>
                </template>
                <template v-else-if="alternating && encounter.next_side">
                    <span :class="encounter.next_side === 'players' ? 'text-pip-300' : 'text-amber-glow'">{{ sideLabel(encounter.next_side) }}</span>
                    <span v-if="mySidePick" class="ml-1 chip border-amber-glow/70 text-amber-glow">PICK WHO ACTS</span>
                    <Tip title="Initiative" text="Players pick one of their characters to act, then the Overseer picks an NPC, and so on. When one side runs out, the other side finishes its turns. When everyone has acted, a new round starts and players pick first again." />
                </template>
                <template v-else>Waiting for the Overseer</template>
                <span v-if="encounter.status === 'ended'" class="ml-2 chip text-danger">ENDED</span>
            </p>
        </div>
        <button v-if="canEndTurn && (!isOverseer || alternating)" class="btn-primary" @click="endTurn">End {{ myTurn && !isOverseer ? 'my' : current.character.name + "'s" }} turn</button>
        <template v-if="isOverseer">
            <select :value="encounter.initiative" class="input w-auto py-1 text-xs" aria-label="Initiative" @change="control({ do: 'initiative', initiative: $event.target.value })">
                <option value="alternating">Initiative: alternating</option>
                <option value="overseer">Initiative: I give turns</option>
            </select>
            <button v-if="!alternating" class="btn-primary" @click="control({ do: 'next' })">Next turn →</button>
            <button class="btn-ghost" @click="adding = true">+ Add</button>
            <button class="btn-danger" @click="end">End</button>
        </template>
    </div>

    <!-- attacks: being set up, and hits waiting to be confirmed -->
    <section v-if="attacks.length" class="panel mb-6 border-danger/60 p-4">
        <h2 class="panel-title mb-2 text-danger!">Attacks</h2>
        <div v-for="x in setups" :key="x.id" class="flex flex-wrap items-center gap-2 border-t border-vault-800 py-2 text-sm first:border-0">
            <span class="text-vault-200">
                ⚔ <b :class="team(x.attacker.team).text">{{ x.attacker.name }}</b> → <b :class="team(x.target.team).text">{{ x.target.name }}</b>
                <span class="text-vault-400"> with {{ x.setup.weapon.label }}</span>
                <span v-if="x.setup.reaction" class="ml-1 text-xs text-amber-glow">(reaction)</span>
            </span>
            <span v-for="s in x.sides" :key="s" class="chip text-[10px]" :class="x.ready[s] ? 'border-pip-500/70 text-pip-300' : ''">
                {{ x.ready[s] ? '✓' : '…' }} {{ s === 'overseer' ? 'Overseer' : 'Player' }}
            </span>
            <button class="ml-auto px-2 py-1 text-xs" :class="needsMe(x) ? 'btn-primary' : 'btn-ghost'" @click="openAttackId = x.id">
                {{ needsMe(x) ? 'Open attack screen' : 'View' }}
            </button>
        </div>
        <div v-for="x in results" :key="x.id" class="border-t border-vault-800 py-3 text-sm first:border-0">
            <p class="text-vault-200">
                <b :class="team(x.attacker.team).text">{{ x.attacker.name }}</b> hit <b :class="team(x.target.team).text">{{ x.target.name }}</b> with {{ x.setup.weapon.label }}:
                <span v-if="x.result.roll.critical" class="text-amber-glow">critical! </span>
                <b class="font-mono text-danger">{{ x.result.damage.total }}</b> damage to the <b>{{ x.result.location_label }}</b>
                <span class="text-xs text-vault-500">
                    (rolled {{ x.result.roll.result }} vs {{ x.result.roll.target }}%<template v-if="x.result.defense">, defense +{{ x.result.defense.rolled }} → {{ x.result.defense.result }}</template>)
                </span>
            </p>
            <ul class="mt-1 text-xs text-vault-300">
                <li v-for="h in x.result.preview" :key="h.key">
                    {{ h.location }}: <template v-if="h.soaked">{{ h.soaked }} soaked by {{ h.armour }}, </template>{{ h.taken }} to HP → <b class="font-mono">{{ h.hp }}</b> left
                    <span v-if="h.crippled" class="text-danger"> · crippled!</span>
                </li>
                <li v-if="x.result.rads">+{{ x.result.rads }} rads</li>
                <li v-if="x.result.effects.length">Effects: {{ x.result.effects.map(effectName).join(', ') }}</li>
                <li v-for="n in x.result.notes" :key="n" class="text-vault-500">{{ n }}</li>
            </ul>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <template v-if="x.can_confirm">
                    <button class="btn-primary px-2 py-1 text-xs" @click="confirmHit(x)">{{ x.status === 'disputed' ? 'Apply it anyway' : x.defending ? 'Confirm: take the hit' : 'Confirm & apply' }}</button>
                    <button class="btn-ghost px-2 py-1 text-xs" @click="denyHit(x)">{{ isOverseer ? 'Cancel the hit' : 'Deny' }}</button>
                </template>
                <span v-if="x.status === 'disputed'" class="chip border-amber-glow/70 text-[10px] text-amber-glow">disputed · the Overseer decides</span>
                <span v-else-if="!x.can_confirm" class="text-xs text-vault-500">Waiting for {{ x.target.name }}'s side to confirm.</span>
            </div>
        </div>
    </section>

    <div class="grid gap-6 xl:grid-cols-[1fr_340px]">
        <div class="space-y-6">
            <!-- acting as -->
            <div class="panel flex flex-wrap items-center gap-2 p-3 text-sm">
                <span class="text-vault-400">Acting as:</span>
                <b v-if="highlighted" class="text-pip-300">{{ highlighted.character.name }}</b>
                <b v-else-if="isOverseer" class="text-amber-glow">The Overseer (nobody highlighted)</b>
                <span v-else class="text-vault-500">tap one of your characters to highlight it</span>
                <button v-if="highlighted" class="ml-auto text-xs text-vault-500 hover:text-pip-300" @click="highlightedId = null">clear</button>
            </div>

            <section>
                <h2 class="panel-title mb-3">{{ isOverseer ? 'Under your control' : 'Your characters' }}</h2>
                <p v-if="!mine.length" class="panel p-4 text-sm text-vault-400">None of your characters are in this fight.</p>
                <div class="grid gap-3 sm:grid-cols-2 2xl:grid-cols-3">
                    <EntityCard
                        v-for="c in mine"
                        :key="c.id"
                        :c="c.character"
                        :team="c.team"
                        :highlighted="highlightedId === c.id"
                        :current="encounter.current_combatant_id === c.id"
                        can-edit-effects
                        class="cursor-pointer"
                        @click="toggleHighlight(c)"
                    >
                        <p v-if="ridingName(c)" class="mt-2 text-xs text-sky-300">Riding {{ ridingName(c) }}</p>
                        <ActionEconomy :c="c" can-use :is-overseer="isOverseer" />
                        <template #actions>
                            <button v-if="alternating && c.can_pick" class="btn-primary border-amber-glow! bg-amber-glow! px-2 py-0.5 text-xs" @click.stop="pick(c)">Act now</button>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click.stop="toggleHighlight(c)">{{ highlightedId === c.id ? 'Highlighted' : 'Highlight' }}</button>
                            <button class="btn-primary px-2 py-0.5 text-xs" @click.stop="openInteract(c)">Interact</button>
                            <template v-if="isOverseer">
                                <button v-if="!alternating" class="btn-ghost px-2 py-0.5 text-xs" @click.stop="giveTurn(c)">Give turn</button>
                                <select :value="c.team" class="rounded border border-vault-700 bg-vault-950 px-1 text-xs" :aria-label="`Team for ${c.character.name}`" @click.stop @change="setTeam(c, $event.target.value)">
                                    <option v-for="t in teams" :key="t" :value="t">{{ TEAM_STYLES[t].label }}</option>
                                </select>
                                <button class="px-1 text-xs text-vault-500 hover:text-danger" @click.stop="remove(c)">✕</button>
                            </template>
                        </template>
                    </EntityCard>
                </div>
            </section>

            <section>
                <h2 class="panel-title mb-3">Everyone else</h2>
                <div class="grid gap-3 sm:grid-cols-2 2xl:grid-cols-3">
                    <EntityCard
                        v-for="c in others"
                        :key="c.id"
                        :c="c.character"
                        :team="c.team"
                        :current="encounter.current_combatant_id === c.id"
                        :can-edit-effects="isOverseer"
                    >
                        <p class="mt-2 text-xs" :class="team(c.team).text">● {{ TEAM_STYLES[c.team]?.label }}<span v-if="ridingName(c)" class="text-sky-300"> · riding {{ ridingName(c) }}</span></p>
                        <ActionEconomy :c="c" :can-use="isOverseer" :is-overseer="isOverseer" />
                        <template #actions>
                            <button v-if="isOverseer && alternating && c.can_pick" class="btn-ghost px-2 py-0.5 text-xs" @click="pick(c)">Act now</button>
                            <button class="btn-primary px-2 py-0.5 text-xs" @click="openInteract(c)">Interact</button>
                            <template v-if="isOverseer">
                                <button v-if="!alternating" class="btn-ghost px-2 py-0.5 text-xs" @click="giveTurn(c)">Give turn</button>
                                <select :value="c.team" class="rounded border border-vault-700 bg-vault-950 px-1 text-xs" :aria-label="`Team for ${c.character.name}`" @change="setTeam(c, $event.target.value)">
                                    <option v-for="t in teams" :key="t" :value="t">{{ TEAM_STYLES[t].label }}</option>
                                </select>
                                <button class="px-1 text-xs text-vault-500 hover:text-danger" @click="remove(c)">✕</button>
                            </template>
                        </template>
                    </EntityCard>
                </div>
            </section>
        </div>

        <!-- sidebar -->
        <aside class="space-y-6">
            <section class="panel p-4">
                <h2 class="panel-title mb-2">{{ alternating ? 'Who has acted' : 'Turn order' }}</h2>
                <div v-if="alternating" class="space-y-3 text-sm">
                    <div v-for="side in ['players', 'overseer']" :key="side">
                        <div class="label" :class="encounter.next_side === side && !current ? 'text-amber-glow!' : ''">{{ side === 'players' ? 'Players' : 'Overseer' }}{{ encounter.next_side === side && !current ? ' · picking' : '' }}</div>
                        <ul class="space-y-1">
                            <li v-for="c in bySide[side]" :key="c.id" class="flex items-center gap-2">
                                <span class="h-2.5 w-2.5 shrink-0 rounded-full" :class="team(c.team).bg"></span>
                                <span :class="[encounter.current_combatant_id === c.id ? 'font-semibold text-amber-glow' : c.acted ? 'text-vault-500 line-through' : 'text-vault-200']">{{ c.character.name }}</span>
                                <button v-if="c.can_pick" class="ml-auto text-[11px] text-vault-500 hover:text-pip-300" @click="pick(c)">act now</button>
                            </li>
                        </ul>
                    </div>
                </div>
                <ol v-else class="space-y-1 text-sm">
                    <li v-for="c in combatants" :key="c.id" class="flex items-center gap-2">
                        <span class="h-2.5 w-2.5 shrink-0 rounded-full" :class="team(c.team).bg"></span>
                        <span :class="[encounter.current_combatant_id === c.id ? 'font-semibold text-amber-glow' : c.acted ? 'text-vault-500 line-through' : 'text-vault-200']">{{ c.character.name }}</span>
                        <button v-if="isOverseer && encounter.current_combatant_id !== c.id" class="ml-auto text-[11px] text-vault-500 hover:text-pip-300" @click="giveTurn(c)">give turn</button>
                    </li>
                </ol>
            </section>
            <section class="panel p-4">
                <h2 class="panel-title mb-2">Combat log</h2>
                <ul class="max-h-[60vh] space-y-2 overflow-y-auto text-sm">
                    <li v-for="l in log" :key="l.id" class="border-l-2 pl-2" :class="l.status === 'pending' ? 'border-danger' : l.type === 'turn' || l.type === 'round' ? 'border-amber-glow/60' : 'border-vault-700'">
                        <span class="font-mono text-[10px] text-vault-500">{{ time(l.created_at) }}</span>
                        
                        <p class="text-vault-300">{{ l.summary }}</p>
                    </li>
                </ul>
            </section>
        </aside>
    </div>

    <InteractModal
        v-if="interacting"
        :encounter-id="encounter.id"
        :actor="highlighted"
        :target="interacting"
        :is-overseer="isOverseer"
        :current-id="encounter.current_combatant_id"
        :conditions="conditions"
        @attack="onAttackStarted"
        @close="interacting = null"
    />

    <AttackScreen v-if="openAttack" :key="openAttack.id" :attack="openAttack" :modifiers="modifiers" :conditions="conditions" @close="openAttackId = null" />

    <Modal v-if="adding" title="Add to the fight" @close="adding = false">
        <p v-if="!available.length" class="text-sm text-vault-400">Everyone in the party is already in. Add NPCs from the party dashboard first.</p>
        <div v-else class="space-y-3">
            <select v-model="addIds" multiple class="input h-40">
                <option v-for="c in available" :key="c.id" :value="c.id">{{ c.name }} ({{ c.kind }})</option>
            </select>
            <select v-model="addTeam" class="input">
                <option v-for="t in teams" :key="t" :value="t">{{ TEAM_STYLES[t].label }}</option>
            </select>
            <div class="flex justify-end"><button class="btn-primary" :disabled="!addIds.length" @click="add">Add</button></div>
        </div>
    </Modal>
</template>
