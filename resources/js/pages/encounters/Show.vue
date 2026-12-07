<script setup>
import { Head, Link, router, usePage, usePoll } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ActionEconomy from '@/components/ActionEconomy.vue';
import ActNowPanel from '@/components/ActNowPanel.vue';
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
    ground: Array,
    stanceCosts: Object,
    contests: Array,
});
usePoll(2000, { only: ['encounter', 'combatants', 'attacks', 'log', 'available', 'ground', 'contests'] });
const resist = (x, w) => router.post(`/contests/${x.id}/respond`, { with: w }, opts);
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
// Act now: take the turn, then open the Act Now overlay
const actNowId = ref(null);
const actNow = computed(() => byId.value[actNowId.value] || null);
const pick = (c) => router.post(`/encounters/${props.encounter.id}/pick`, { combatant_id: c.id }, { ...opts, onSuccess: () => (actNowId.value = c.id) });
const canOpenActions = (c) => props.encounter.current_combatant_id === c.id && (c.controlled || props.isOverseer);
// held AP: the player asks, the Overseer lets them act
const actOn = (c, action) => router.post(`/combatants/${c.id}/act`, { action }, opts);
const requests = computed(() => props.combatants.filter((c) => c.turn.held_request));
// surprise round: before anyone acts in round 1
const surpriseRound = computed(() => props.encounter.round === 0 && props.encounter.surprise_team);
const canSurprise = computed(() => props.encounter.round === 1 && !current.value && !props.combatants.some((c) => c.acted) && props.encounter.status === 'active');
const surpriseTeams = computed(() => [...new Set(props.combatants.map((c) => c.team))]);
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
                <template v-if="surpriseRound">
                    <span class="chip mr-1 border-amber-glow/70 text-amber-glow">SURPRISE ROUND</span>
                    <span :class="team(encounter.surprise_team).text">{{ TEAM_STYLES[encounter.surprise_team]?.label }}</span> team acts first ·
                </template>
                <template v-else>Round <b class="font-mono text-pip-300">{{ encounter.round }}</b> ·</template>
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
        <button v-if="current && canOpenActions(current)" class="btn-primary border-amber-glow! bg-amber-glow!" @click="actNowId = current.id">Actions · {{ current.turn.ap_left }} AP</button>
        <button v-if="canEndTurn && (!isOverseer || alternating)" class="btn-primary" @click="endTurn">End {{ myTurn && !isOverseer ? 'my' : current.character.name + "'s" }} turn</button>
        <template v-if="isOverseer">
            <select v-if="canSurprise || surpriseRound" :value="encounter.surprise_team || ''" class="input w-auto py-1 text-xs" aria-label="Surprise round" @change="control({ do: 'surprise', team: $event.target.value || null })">
                <option value="">No surprise round</option>
                <option v-for="t in surpriseTeams" :key="t" :value="t">Surprise round: {{ TEAM_STYLES[t].label }}</option>
            </select>
            <select :value="encounter.initiative" class="input w-auto py-1 text-xs" aria-label="Initiative" @change="control({ do: 'initiative', initiative: $event.target.value })">
                <option value="alternating">Initiative: alternating</option>
                <option value="overseer">Initiative: I give turns</option>
            </select>
            <button v-if="!alternating" class="btn-primary" @click="control({ do: 'next' })">Next turn →</button>
            <button class="btn-ghost" @click="adding = true">+ Add</button>
            <button class="btn-danger" @click="end">End</button>
        </template>
    </div>

    <!-- held AP: a player wants to act now -->
    <section v-if="isOverseer && requests.length" class="panel mb-4 border-amber-glow/70 p-3">
        <div v-for="c in requests" :key="c.id" class="flex flex-wrap items-center gap-2 text-sm">
            <span class="text-amber-glow">⏱ <b>{{ c.character.name }}</b> wants to act now with their held AP ({{ c.turn.held_ap }}).</span>
            <button class="btn-primary ml-auto px-2 py-0.5 text-xs" @click="actOn(c, 'activate_held')">Let them act</button>
        </div>
    </section>

    <!-- grapples and pushes waiting for the target's side -->
    <section v-if="contests.length" class="panel mb-4 border-danger/60 p-3">
        <div v-for="x in contests" :key="x.id" class="space-y-1 border-t border-vault-800 py-2 text-sm first:border-0">
            <p class="text-vault-200">
                ✊ <b :class="team(x.attacker.team).text">{{ x.attacker.name }}</b> tries to {{ x.kind === 'grapple' ? 'grab' : 'push' }}
                <b :class="team(x.target.team).text">{{ x.target.name }}</b>.
                <span v-if="!x.can_respond" class="text-vault-500">Waiting for {{ x.target.name }}'s side to resist.</span>
            </p>
            <div v-if="x.can_respond" class="flex flex-wrap items-center gap-1">
                <span class="text-xs text-vault-400">Resist with:</span>
                <button v-for="o in x.options" :key="o.key" class="btn-primary px-2 py-0.5 text-xs" :title="o.means || ''" @click="resist(x, o.key)">{{ o.label }} {{ o.total }}%</button>
            </div>
        </div>
    </section>

    <!-- attacks: being set up, and hits waiting to be confirmed -->
    <section v-if="attacks.length" class="panel mb-6 border-danger/60 p-4">
        <h2 class="panel-title mb-2 text-danger!">Attacks</h2>
        <div v-for="x in setups" :key="x.id" class="flex flex-wrap items-center gap-2 border-t border-vault-800 py-2 text-sm first:border-0">
            <span class="text-vault-200">
                ⚔ <b :class="team(x.attacker.team).text">{{ x.attacker.name }}</b> → <b :class="team(x.target.team).text">{{ x.target.name }}</b>
                <span class="text-vault-400"> with {{ x.setup.weapon.label }}<template v-if="x.setup.mode && x.setup.mode.key !== 'single'"> · {{ x.setup.mode.label }}</template></span>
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
                <template v-if="x.result.hits?.length > 1">
                    <b class="font-mono text-danger">{{ x.result.bullets.landed }}/{{ x.result.bullets.fired }}</b> bullets,
                    <b class="font-mono text-danger">{{ x.result.damage.total }}</b> damage:
                    {{ x.result.hits.map((h) => `${h.location_label} ${h.damage.total}`).join(', ') }}
                </template>
                <template v-else><b class="font-mono text-danger">{{ x.result.damage.total }}</b> damage to the <b>{{ x.result.location_label }}</b></template>
                <span class="text-xs text-vault-500">
                    (rolled {{ x.result.roll.result }} vs {{ x.result.roll.target }}%<template v-if="x.result.defense">, defense +{{ x.result.defense.rolled }} → {{ x.result.defense.result }}</template><template v-if="x.result.bullets">, bullet dice {{ x.result.bullets.rolls.join(' ') }} needing {{ x.result.bullets.need }}+</template>)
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
                            <button v-if="canOpenActions(c)" class="btn-primary border-amber-glow! bg-amber-glow! px-2 py-0.5 text-xs" @click.stop="actNowId = c.id">Actions</button>
                            <template v-if="c.turn.held_ap !== null && !canOpenActions(c)">
                                <button v-if="isOverseer" class="btn-primary px-2 py-0.5 text-xs" @click.stop="actOn(c, 'activate_held')">Let act now ({{ c.turn.held_ap }} held AP)</button>
                                <button v-else-if="!c.turn.held_request" class="btn-primary px-2 py-0.5 text-xs" @click.stop="actOn(c, 'request_held')">Use held AP ({{ c.turn.held_ap }})</button>
                                <span v-else class="chip text-[10px] text-amber-glow">asked the Overseer…</span>
                            </template>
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
                            <button v-if="canOpenActions(c)" class="btn-primary border-amber-glow! bg-amber-glow! px-2 py-0.5 text-xs" @click="actNowId = c.id">Actions</button>
                            <button v-if="isOverseer && c.turn.held_ap !== null && !canOpenActions(c)" class="btn-primary px-2 py-0.5 text-xs" @click="actOn(c, 'activate_held')">Let act now ({{ c.turn.held_ap }} held AP)</button>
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
                                <span v-if="c.waits_for_surprise" class="text-[10px] text-vault-500">surprised</span>
                                <span v-if="c.turn.held_ap !== null" class="text-[10px] text-amber-glow">holding {{ c.turn.held_ap }} AP</span>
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
            <section v-if="ground.length" class="panel p-4">
                <h2 class="panel-title mb-2">On the ground</h2>
                <ul class="space-y-1 text-sm">
                    <li v-for="g in ground" :key="g.id" class="text-vault-300">
                        {{ g.name }}<span v-if="g.quantity > 1"> ×{{ g.quantity }}</span> <span class="text-xs text-vault-500">· dropped by {{ g.dropped_by }}</span>
                    </li>
                </ul>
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

    <ActNowPanel
        v-if="actNow"
        :key="actNow.id"
        :c="actNow"
        :encounter="encounter"
        :combatants="combatants"
        :ground="ground"
        :stance-costs="stanceCosts"
        :is-overseer="isOverseer"
        @attack="onAttackStarted"
        @close="actNowId = null"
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
