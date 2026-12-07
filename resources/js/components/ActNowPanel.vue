<script setup>
// The Act Now overlay: everything a combatant can do on their turn, with what it costs in AP.
// Rules: VDSG Rules tab, Actions in Combat. Attacks open the attack screen.
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Modal from '@/components/Modal.vue';
import Tip from '@/components/Tip.vue';
import { team } from '@/lib/teams';

const props = defineProps({
    c: Object, // the combatant
    encounter: Object,
    combatants: Array,
    ground: Array,
    stanceCosts: Object,
    isOverseer: Boolean,
});
const emit = defineEmits(['close', 'attack']);

const t = computed(() => props.c.turn);
const name = computed(() => props.c.character.name);
const myTurn = computed(() => props.encounter.current_combatant_id === props.c.id);
const downed = computed(() => t.value.downed);
const canAct = computed(() => (myTurn.value || props.isOverseer) && !downed.value);
const errors = ref({});
const busy = ref(false);
const act = (data, after) => {
    busy.value = true;
    router.post(`/combatants/${props.c.id}/act`, data, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            errors.value = {};
            after?.();
        },
        onError: (e) => (errors.value = e),
        onFinish: () => (busy.value = false),
    });
};
const firstError = computed(() => Object.values(errors.value)[0]);

// ---------- AP ----------
const pips = computed(() => Array.from({ length: Math.max(t.value.ap_max, t.value.ap_spent) }, (_, i) => i < t.value.ap_left));
const bonusLeft = computed(() => props.c.bonus_actions - props.c.bonus_used);

// ---------- movement ----------
const moveAp = ref(1);
watch(
    () => t.value.ap_left,
    (left) => (moveAp.value = Math.max(1, Math.min(moveAp.value, left || 1))),
);
const inches = (perAp, ap) => Math.round(perAp * ap * 10) / 10;
const prone = computed(() => t.value.stance === 'prone');
const crawl = computed(() => (prone.value ? 3 : 1));
const move = (mode) => act({ action: 'move', mode, ap: moveAp.value });

// ---------- hold ----------
const trigger = ref('');
const hold = () =>
    confirm(`Hold ${t.value.ap_left} AP? ${name.value}'s turn ends now. They can act with the held AP later this round when the Overseer allows it; anything not used is lost when the round ends.`) &&
    act({ action: 'hold', trigger: trigger.value || null }, () => emit('close'));

// ---------- stance ----------
const STANCE_LABEL = { standing: 'Standing', kneeling: 'Kneeling', prone: 'Prone' };
const stanceOptions = computed(() =>
    ['standing', 'kneeling', 'prone']
        .filter((to) => to !== t.value.stance)
        .map((to) => {
            const [ap, bonusOk] = props.stanceCosts[`${t.value.stance}>${to}`];
            const onTheMove = t.value.stance !== 'prone' && to !== 'prone' && t.value.move.shareable >= ap;
            return { to, ap, bonusOk: bonusOk && bonusLeft.value > 0, onTheMove };
        }),
);
const stanceVerb = (to) => (to === 'standing' ? 'Stand up' : to === 'kneeling' ? 'Kneel' : 'Go prone');

// ---------- hands ----------
const HAND = { main: 'Dominant hand', off: 'Off hand', both: 'Both hands' };
const handsFree = computed(() => ({
    main: !t.value.hands.main && !t.value.hands.crippled.includes('main'),
    off: !t.value.hands.off && !t.value.hands.crippled.includes('off'),
}));
// the hands an item can go into right now
const handChoices = (item) => {
    const [min, max] = item.hands;
    const out = [];
    if (min <= 1 && handsFree.value.main) out.push('main');
    if (min <= 1 && handsFree.value.off) out.push('off');
    if (max >= 2 && handsFree.value.main && handsFree.value.off) out.push('both');
    return out;
};
const draw = (item, hand) => act({ action: 'draw', item_id: item.id, hand });
const holster = (item) => act({ action: 'holster', item_id: item.id });
const drop = (item) => act({ action: 'drop', item_id: item.id });
const holstered = computed(() => t.value.drawable.filter((i) => i.equipped && i.category === 'Weapons'));
const inventory = computed(() => t.value.drawable.filter((i) => !(i.equipped && i.category === 'Weapons')));
const showInventory = ref(false);

// ---------- pick up ----------
const object = ref('');
const pickHand = computed(() => (handsFree.value.main ? 'main' : handsFree.value.off ? 'off' : null));
const pickUp = (ground) => act({ action: 'pick_up', ground_item_id: ground?.id ?? null, object: ground ? null : object.value, hand: pickHand.value }, () => (object.value = ''));

// ---------- attack ----------
const drawAndAttack = computed(() => holstered.value.filter((w) => handChoices(w).length));
const targets = computed(() => props.combatants.filter((x) => x.id !== props.c.id));
const targetId = ref(null);
watch(
    targets,
    (list) => {
        if (!list.some((x) => x.id === targetId.value)) targetId.value = (list.find((x) => x.team !== props.c.team) ?? list[0])?.id ?? null;
    },
    { immediate: true },
);
const attack = (weaponKey, mode = null) => {
    if (!targetId.value) return;
    router.post(
        `/encounters/${props.encounter.id}/attacks`,
        { actor_id: props.c.id, target_id: targetId.value, weapon_key: weaponKey, mode },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                emit('attack', { attacker: props.c.id, target: targetId.value });
                emit('close');
            },
            onError: (e) => (errors.value = e),
        },
    );
};

// ---------- getting a weapon ready ----------
const aimAp = ref({});
const chargeLevels = ref({});
const reloadAp = ref({});
const charged = (w) => (t.value.prep.charge?.item_id === w.id ? t.value.prep.charge : null);
const aimed = (w) => (t.value.prep.aim?.item_id === w.id ? t.value.prep.aim.ap : 0);
const HAND_SHORT = { main: 'dominant hand', off: 'off hand', both: 'both hands' };

// ---------- grapple & push ----------
const grabAp = ref(1);
const pushObject = ref('');
const pushObjectAp = ref(1);
const targetName = computed(() => targets.value.find((x) => x.id === targetId.value)?.character.name);

// ---------- overseer ----------
const adjust = (delta) => act({ action: 'adjust_ap', delta });
const endTurn = () => router.post(`/encounters/${props.encounter.id}/end-turn`, {}, { preserveScroll: true, onSuccess: () => emit('close') });
</script>

<template>
    <Modal :title="`Act now · ${name}`" wide @close="emit('close')">
        <div class="space-y-4 text-sm">
            <!-- AP -->
            <div class="flex flex-wrap items-center gap-3 border border-vault-700 bg-vault-950/60 p-3">
                <div>
                    <div class="label mb-0">Action Points</div>
                    <div class="font-mono text-2xl text-amber-glow">{{ t.ap_left }}<span class="text-base text-vault-500"> / {{ t.ap_max }}</span></div>
                </div>
                <div class="flex flex-wrap gap-1">
                    <span v-for="(left, i) in pips" :key="i" class="h-3.5 w-3.5 border border-amber-glow" :class="left ? 'bg-amber-glow' : ''"></span>
                </div>
                <div class="ml-auto text-right font-mono text-[11px] text-vault-400">
                    <div>Bonus action: {{ bonusLeft > 0 ? 'available' : 'used' }}</div>
                    <div>Reaction: {{ c.reactions - c.reactions_used > 0 ? 'available' : 'used' }}</div>
                    <div v-if="isOverseer" class="mt-1 flex items-center justify-end gap-1">
                        Overseer:
                        <button class="btn-ghost px-1.5 py-0 text-[10px]" :disabled="busy" @click="adjust(-1)">−1 AP</button>
                        <button class="btn-ghost px-1.5 py-0 text-[10px]" :disabled="busy" @click="adjust(1)">+1 AP</button>
                    </div>
                </div>
            </div>
            <div v-if="downed" class="flex flex-wrap items-center gap-2 border border-danger/70 p-3 text-danger">
                <b>{{ name }} is downed.</b> Their head or torso is at 0 HP: they can't spend AP or act, only end their turn.
                <button v-if="myTurn" class="btn-primary ml-auto px-2 py-1 text-xs" @click="endTurn">End turn</button>
            </div>
            <p v-else-if="!canAct" class="text-amber-glow">It isn't {{ name }}'s turn. You can look, but actions wait for their turn.</p>
            <p v-if="firstError" class="error">{{ firstError }}</p>

            <!-- movement -->
            <section class="space-y-2">
                <h3 class="panel-title">
                    Movement
                    <Tip title="Movement" text="Each AP buys movement. Walking AP can also pay for something you do on the move: a charge attack, run & gun, or reloading. Running doubles your distance but only a charge can share it. Prone characters crawl (triple cost) and can't run. Moving takes you out of cover." />
                </h3>
                <p class="text-vault-400">
                    Walk {{ inches(t.move.walk_per_ap / crawl, 1) }}" ({{ inches((t.move.walk_per_ap * 5) / crawl, 1) }}ft) per AP<template v-if="!prone"> · run {{ t.move.run_per_ap }}" ({{ t.move.run_per_ap * 5 }}ft) per AP</template>.
                    <template v-if="t.move.walked || t.move.ran">
                        This turn: {{ t.move.walked }} AP walking<template v-if="t.move.ran">, {{ t.move.ran }} AP running</template>&nbsp;<span class="text-pip-300">({{ t.move.shareable_running }} AP still shareable)</span>.
                    </template>
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <button class="btn-ghost px-2 py-0.5" :disabled="moveAp <= 1" @click="moveAp--">−</button>
                    <span class="w-14 text-center font-mono">{{ moveAp }} AP</span>
                    <button class="btn-ghost px-2 py-0.5" :disabled="moveAp >= t.ap_left" @click="moveAp++">+</button>
                    <button class="btn-primary px-2 py-1 text-xs" :disabled="busy || !canAct || t.ap_left < moveAp" @click="move('walk')">
                        {{ prone ? 'Crawl' : 'Walk' }} {{ inches(t.move.walk_per_ap / crawl, moveAp) }}"
                    </button>
                    <button v-if="!prone" class="btn-ghost px-2 py-1 text-xs" :disabled="busy || !canAct || t.ap_left < moveAp" @click="move('run')">Run {{ inches(t.move.run_per_ap, moveAp) }}"</button>
                </div>
            </section>

            <!-- cover & stance -->
            <section class="grid gap-4 sm:grid-cols-2">
                <div class="space-y-2">
                    <h3 class="panel-title">
                        Take cover
                        <Tip title="Cover" text="Free once you're behind something (getting there is movement). ½ cover: attacks against you get 2d10 penalty. ¾ cover: ranged attacks get 3d10 penalty. Cover's soak also protects the parts behind it. Moving ends it." />
                    </h3>
                    <div class="flex flex-wrap gap-1">
                        <button v-for="o in [{ v: null, l: 'None' }, { v: 'half', l: '½ cover' }, { v: 'three_quarter', l: '¾ cover' }]" :key="o.l" class="px-2 py-1 text-xs" :class="t.cover === o.v ? 'btn-primary' : 'btn-ghost'" :disabled="busy || !canAct" @click="act({ action: 'cover', level: o.v })">
                            {{ o.l }}
                        </button>
                    </div>
                </div>
                <div class="space-y-2">
                    <h3 class="panel-title">
                        Stance · <span class="text-pip-300">{{ STANCE_LABEL[t.stance] }}</span>
                        <Tip title="Stance" text="Kneeling: ranged 1d6 bonus, melee 1d6 penalty, bullet dice +1. Prone: ranged 2d6 bonus (not thrown), melee 2d6 penalty, melee attacks against you get 3d10 bonus. Getting up from prone while threatened provokes an attack of opportunity." />
                    </h3>
                    <div v-for="o in stanceOptions" :key="o.to" class="flex flex-wrap items-center gap-1">
                        <span class="w-24 text-vault-300">{{ stanceVerb(o.to) }}</span>
                        <button class="btn-ghost px-2 py-0.5 text-xs" :disabled="busy || !canAct || t.ap_left < o.ap" @click="act({ action: 'stance', to: o.to, pay: 'ap' })">{{ o.ap }} AP</button>
                        <button v-if="o.bonusOk" class="btn-ghost px-2 py-0.5 text-xs" :disabled="busy || !canAct" @click="act({ action: 'stance', to: o.to, pay: 'bonus' })">bonus action</button>
                        <button v-if="o.onTheMove" class="btn-ghost px-2 py-0.5 text-xs" :disabled="busy || !canAct" @click="act({ action: 'stance', to: o.to, pay: 'movement' })">on the move</button>
                    </div>
                </div>
            </section>

            <!-- hands -->
            <section class="space-y-2">
                <h3 class="panel-title">
                    Hands
                    <span v-if="t.ambidextrous" class="chip ml-1 text-[10px]">Ambidextrous</span>
                    <Tip title="Drawn & held" text="Drawing a weapon costs 3 AP, or nothing if you attack with it straight away. Holstering or sheathing costs the same AP as one attack with it. Dropping is free (it lands on the ground). Two-handed weapons fill both hands. Off-hand attacks get a 1d10 penalty unless you're Ambidextrous." />
                </h3>
                <div class="grid gap-2 sm:grid-cols-2">
                    <div v-for="hand in ['main', 'off']" :key="hand" class="border border-vault-700 p-2">
                        <div class="label mb-1">{{ HAND[hand] }}<span v-if="t.hands.crippled.includes(hand)" class="text-danger"> · arm crippled</span></div>
                        <template v-if="t.hands[hand]">
                            <div class="text-vault-200">
                                {{ t.hands[hand].name }}
                                <span v-if="t.hands[hand].held === 'both'" class="text-xs text-vault-500">(both hands)</span>
                            </div>
                            <div class="mt-1 flex flex-wrap gap-1">
                                <button class="btn-ghost px-2 py-0.5 text-xs" :disabled="busy || !canAct || t.ap_left < t.hands[hand].holster_ap" @click="holster(t.hands[hand])">
                                    {{ t.hands[hand].category === 'Weapons' ? (t.hands[hand].kind === 'melee' ? 'Sheathe' : 'Holster') : 'Put away' }} · {{ t.hands[hand].holster_ap }} AP
                                </button>
                                <button class="btn-ghost px-2 py-0.5 text-xs" :disabled="busy || !canAct" @click="drop(t.hands[hand])">Drop · 0 AP</button>
                            </div>
                        </template>
                        <p v-else-if="hand === 'off' && t.hands.main?.held === 'both'" class="text-vault-500">Holding {{ t.hands.main.name }}</p>
                        <p v-else class="text-vault-500">Empty</p>
                    </div>
                </div>
                <p v-if="t.hands.natural?.length" class="text-xs text-vault-400">Always ready (natural): {{ t.hands.natural.join(', ') }}</p>
                <div v-if="holstered.length" class="space-y-1">
                    <div class="label mb-0">Draw · 3 AP (free if you attack with it straight away)</div>
                    <div v-for="w in holstered" :key="w.id" class="flex flex-wrap items-center gap-1">
                        <span class="mr-1 text-vault-300">{{ w.name }}</span>
                        <button v-for="h in handChoices(w)" :key="h" class="btn-ghost px-2 py-0.5 text-xs" :disabled="busy || !canAct || t.ap_left < 3" @click="draw(w, h)">{{ HAND[h] }}</button>
                        <span v-if="!handChoices(w).length" class="text-xs text-vault-500">needs {{ w.hands[0] === 2 ? 'both hands' : 'a free hand' }}</span>
                    </div>
                </div>
                <div>
                    <button class="text-xs text-vault-500 hover:text-pip-300" @click="showInventory = !showInventory">{{ showInventory ? '▾' : '▸' }} Get something out of the inventory · 3 AP</button>
                    <div v-if="showInventory" class="mt-1 max-h-48 space-y-1 overflow-y-auto">
                        <p v-if="!inventory.length" class="text-xs text-vault-500">Nothing else to take out.</p>
                        <div v-for="w in inventory" :key="w.id" class="flex flex-wrap items-center gap-1">
                            <span class="mr-1 text-vault-300">{{ w.name }}</span>
                            <button v-for="h in handChoices(w)" :key="h" class="btn-ghost px-2 py-0.5 text-xs" :disabled="busy || !canAct || t.ap_left < 3" @click="draw(w, h)">{{ HAND[h] }}</button>
                            <span v-if="!handChoices(w).length" class="text-xs text-vault-500">no free hand</span>
                        </div>
                    </div>
                </div>
            </section>

            <!-- pick up -->
            <section class="space-y-2">
                <h3 class="panel-title">
                    Pick up · 3 AP
                    <Tip title="Pick up" text="Pick up something next to you into a free hand. If an enemy threatens you it provokes an attack of opportunity; if that hits, you don't get it and lose the AP. Anything can be picked up and used as an improvised weapon." />
                </h3>
                <p v-if="!pickHand" class="text-xs text-vault-500">Both hands are full.</p>
                <div v-for="g in ground" :key="g.id" class="flex items-center gap-2">
                    <span class="text-vault-300">{{ g.name }}<span v-if="g.quantity > 1"> ×{{ g.quantity }}</span></span>
                    <span class="text-xs text-vault-500">dropped by {{ g.dropped_by }}</span>
                    <button class="btn-ghost ml-auto px-2 py-0.5 text-xs" :disabled="busy || !canAct || !pickHand || t.ap_left < 3" @click="pickUp(g)">Pick up</button>
                </div>
                <div class="flex gap-2">
                    <input v-model="object" class="input py-1" placeholder="Something else: a rock, a chair leg…" @keyup.enter="object && pickUp(null)" />
                    <button class="btn-ghost px-2 py-0.5 text-xs whitespace-nowrap" :disabled="busy || !canAct || !object || !pickHand || t.ap_left < 3" @click="pickUp(null)">Pick up</button>
                </div>
            </section>

            <!-- attack -->
            <section class="space-y-3">
                <h3 class="panel-title">
                    Attack
                    <Tip title="Using weapons" text="Each weapon lists the ways it can be used and what they cost. Charging and run & gun spend the movement you've already bought this turn on the attack. Aim (1d4 per AP), charge-ups, rest and mount get the next shot ready. A thrown weapon lands near the target." />
                </h3>
                <div class="flex flex-wrap items-center gap-2">
                    <label class="text-vault-400" for="actnow-target">Target</label>
                    <select id="actnow-target" v-model="targetId" class="input w-auto py-1">
                        <option v-for="x in targets" :key="x.id" :value="x.id">{{ x.character.name }}</option>
                    </select>
                    <span v-if="targetId" class="h-2.5 w-2.5 rounded-full" :class="team(targets.find((x) => x.id === targetId)?.team).bg"></span>
                </div>

                <!-- what's in hand -->
                <div v-for="w in t.ready" :key="w.id" class="space-y-2 border border-vault-700 p-2">
                    <div class="flex flex-wrap items-baseline gap-2">
                        <b class="text-vault-200">{{ w.name }}</b>
                        <span class="text-xs text-vault-500">{{ w.held ? HAND_SHORT[w.held] : 'natural · always ready' }}<template v-if="w.kind === 'object'"> · improvised</template></span>
                        <span v-if="aimed(w)" class="chip text-[10px] text-pip-300">aimed +{{ aimed(w) }}d4</span>
                        <span v-if="charged(w)" class="chip text-[10px] text-pip-300">charged +{{ charged(w).dice }}</span>
                        <span v-if="t.prep.rested === w.id" class="chip text-[10px]">rested</span>
                        <span v-if="t.prep.mounted === w.id" class="chip text-[10px]">mounted</span>
                        <span v-if="w.unfit" class="chip border-danger/60 text-[10px] text-danger">3d10 penalty: {{ w.unfit }}</span>
                        <span v-if="w.ammo" class="chip text-[10px]" :class="w.ammo.loaded ? '' : 'border-danger/60 text-danger'">
                            <template v-if="w.ammo.fed">{{ w.ammo.loaded }} {{ w.ammo.type }} left</template>
                            <template v-else>{{ w.ammo.loaded }}/{{ w.ammo.capacity }} {{ w.ammo.type }} · {{ w.ammo.spare }} spare</template>
                        </span>
                    </div>
                    <div class="flex flex-wrap gap-1">
                        <button
                            v-for="m in w.modes"
                            :key="m.key"
                            class="px-2 py-1 text-xs"
                            :class="m.blocked ? 'btn-ghost opacity-60' : 'btn-primary'"
                            :disabled="!targetId || !canAct"
                            :title="m.blocked || m.note || ''"
                            @click="attack(`item:${w.id}`, m.key)"
                        >
                            {{ m.label }}<span v-if="m.ap !== null"> · {{ m.ap }} AP</span><span v-if="m.share" class="text-[10px]"> (movement pays)</span>
                        </button>
                    </div>
                    <p v-for="m in w.modes.filter((m) => m.blocked)" :key="'b' + m.key" class="text-[11px] text-vault-500">{{ m.label }}: {{ m.blocked }}</p>
                    <!-- getting it ready -->
                    <div v-if="w.aim || w.charge || w.rest || w.mount || w.reload !== null || w.reload_text" class="flex flex-wrap items-center gap-1 border-t border-vault-800 pt-2 text-xs">
                        <template v-if="w.aim">
                            <span class="text-vault-400">Aim</span>
                            <select :value="aimAp[w.id] || 1" @change="aimAp[w.id] = Number($event.target.value)" class="rounded border border-vault-700 bg-vault-950 px-1 py-0.5" :aria-label="`AP to aim ${w.name}`">
                                <option v-for="n in Math.max(1, t.ap_left)" :key="n" :value="n">{{ n }} AP (+{{ n }}d4)</option>
                            </select>
                            <button class="btn-ghost px-2 py-0.5" :disabled="busy || !canAct || t.ap_left < (aimAp[w.id] || 1)" @click="act({ action: 'aim', item_id: w.id, ap: aimAp[w.id] || 1 })">Aim</button>
                        </template>
                        <template v-if="w.charge">
                            <span class="ml-2 text-vault-400">Charge</span>
                            <select :value="chargeLevels[w.id] || 1" @change="chargeLevels[w.id] = Number($event.target.value)" class="rounded border border-vault-700 bg-vault-950 px-1 py-0.5" :aria-label="`Charge levels for ${w.name}`">
                                <option v-for="n in Math.max(1, Math.floor(w.charge.max / w.charge.count))" :key="n" :value="n">+{{ n * w.charge.count }}d{{ w.charge.size }} · {{ n * w.charge.ap }} AP</option>
                            </select>
                            <button class="btn-ghost px-2 py-0.5" :disabled="busy || !canAct" @click="act({ action: 'charge_weapon', item_id: w.id, levels: chargeLevels[w.id] || 1 })">Charge up</button>
                        </template>
                        <button v-if="w.rest && t.prep.rested !== w.id" class="btn-ghost ml-2 px-2 py-0.5" :disabled="busy || !canAct || t.ap_left < 2" @click="act({ action: 'rest', item_id: w.id })">Rest it · 2 AP</button>
                        <button v-if="w.mount && t.prep.mounted !== w.id" class="btn-ghost ml-2 px-2 py-0.5" :disabled="busy || !canAct || t.ap_left < 3" title="Needs you prone or in cover" @click="act({ action: 'mount', item_id: w.id })">Mount it · 3 AP</button>
                        <template v-if="w.reload !== null && !w.ammo?.fed">
                            <span class="ml-2 text-vault-400">Reload</span>
                            <select v-if="w.reload_text" :value="reloadAp[w.id] || w.reload" @change="reloadAp[w.id] = Number($event.target.value)" class="rounded border border-vault-700 bg-vault-950 px-1 py-0.5" :aria-label="`AP to reload ${w.name}`">
                                <option v-for="n in Math.max(1, Math.floor(t.ap_max / w.reload))" :key="n" :value="n * w.reload">{{ n * w.reload }} AP</option>
                            </select>
                            <button class="btn-ghost px-2 py-0.5" :disabled="busy || !canAct || (w.ammo && (!w.ammo.spare || w.ammo.loaded >= w.ammo.capacity))" @click="act({ action: 'reload', item_id: w.id, ap: reloadAp[w.id] || w.reload })">{{ reloadAp[w.id] || w.reload }} AP</button>
                            <button v-if="t.move.shareable" class="btn-ghost px-2 py-0.5" :disabled="busy || !canAct || (w.ammo && (!w.ammo.spare || w.ammo.loaded >= w.ammo.capacity))" @click="act({ action: 'reload', item_id: w.id, ap: reloadAp[w.id] || w.reload, on_the_move: true })">on the move</button>
                            <span v-if="w.ammo && !w.ammo.spare" class="text-vault-500">no {{ w.ammo.type }} in the inventory</span>
                        </template>
                        <span v-else-if="w.ammo?.fed" class="ml-2 text-vault-500">fed straight from the inventory</span>
                        <span v-else-if="w.kind === 'ranged'" class="ml-2 text-vault-500">reloads as part of the attack</span>
                    </div>
                </div>

                <!-- holstered: drawn as part of the attack -->
                <div v-if="drawAndAttack.length" class="flex flex-wrap gap-1">
                    <button v-for="w in drawAndAttack" :key="w.id" class="btn-primary px-2 py-1 text-xs" :disabled="!targetId || !canAct" @click="attack(`item:${w.id}`)">
                        Draw & attack with {{ w.name }}<span v-if="w.ap"> · {{ w.ap }} AP</span>
                    </button>
                </div>
                <div class="flex flex-wrap gap-1">
                    <button class="btn-ghost px-2 py-1 text-xs" :disabled="!targetId || !canAct" @click="attack('unarmed')">Hand-to-hand</button>
                    <button class="btn-ghost px-2 py-1 text-xs" :disabled="!targetId || !canAct || !t.move.shareable_running" :title="t.move.shareable_running ? '' : 'Buy movement first'" @click="attack('unarmed', 'charge')">Charge hand-to-hand</button>
                </div>
            </section>

            <!-- grapple / push / throw -->
            <section class="space-y-2">
                <h3 class="panel-title">
                    Grapple, push & throw
                    <Tip title="Grapple & push" text="Grapple (6 AP): your Unarmed against their Unarmed, Coordination or Dodge; you need more levels of success. Win and they're grappled and restrained: drag them (double movement cost), throw them (your Strength in feet: they take 1d6 per inch (5ft) and land prone unless they pass an Agility check), or let go. Push (3 AP): your Strength against their Strength or Agility; win and the AP comes back and you can move them at double cost." />
                </h3>
                <p v-if="t.grappled_by" class="text-amber-glow">{{ t.grappled_by.name }} is holding {{ name }}.</p>
                <div v-if="t.grappled_by" class="flex flex-wrap items-center gap-1">
                    <span class="text-vault-400">Break free · 6 AP with</span>
                    <button v-for="w in ['Unarmed', 'Coordination', 'Dodge']" :key="w" class="btn-ghost px-2 py-0.5 text-xs" :disabled="busy || !canAct || t.ap_left < 6" @click="act({ action: 'break_free', with: w })">
                        {{ w === 'Dodge' ? 'Dodge (Agility)' : w }}
                    </button>
                </div>
                <template v-else-if="t.grappling">
                    <p class="text-pip-300">{{ name }} is holding {{ t.grappling.name }}.</p>
                    <div class="flex flex-wrap items-center gap-1">
                        <button class="btn-ghost px-2 py-0.5" :disabled="grabAp <= 1" @click="grabAp--">−</button>
                        <span class="w-12 text-center font-mono">{{ grabAp }} AP</span>
                        <button class="btn-ghost px-2 py-0.5" :disabled="grabAp >= t.ap_left" @click="grabAp++">+</button>
                        <button class="btn-primary px-2 py-1 text-xs" :disabled="busy || !canAct || t.ap_left < grabAp" @click="act({ action: 'drag', ap: grabAp })">Drag them {{ inches(t.move.walk_per_ap / 2, grabAp) }}"</button>
                        <button class="btn-ghost px-2 py-1 text-xs" :disabled="busy || !canAct || t.ap_left < 3" @click="act({ action: 'throw_held' })">Throw them {{ Math.round(((c.character.abilities?.S ?? 5) / 5) * 10) / 10 }}" · 3 AP</button>
                        <button class="btn-ghost px-2 py-1 text-xs" :disabled="busy" @click="act({ action: 'let_go' })">Let go</button>
                    </div>
                </template>
                <div v-else class="flex flex-wrap gap-1">
                    <button class="btn-primary px-2 py-1 text-xs" :disabled="busy || !canAct || !targetId || t.ap_left < 6" @click="act({ action: 'grapple', target_id: targetId })">Grapple {{ targetName }} · 6 AP</button>
                    <button class="btn-primary px-2 py-1 text-xs" :disabled="busy || !canAct || !targetId || t.ap_left < 3" @click="act({ action: 'push', target_id: targetId })">Push {{ targetName }} · 3 AP</button>
                </div>
                <div v-if="t.pushing" class="flex flex-wrap items-center gap-1">
                    <span class="text-pip-300">Move {{ t.pushing.name }} back:</span>
                    <button class="btn-ghost px-2 py-0.5" :disabled="grabAp <= 1" @click="grabAp--">−</button>
                    <span class="w-12 text-center font-mono">{{ grabAp }} AP</span>
                    <button class="btn-ghost px-2 py-0.5" :disabled="grabAp >= t.ap_left" @click="grabAp++">+</button>
                    <button class="btn-primary px-2 py-1 text-xs" :disabled="busy || !canAct || t.ap_left < grabAp" @click="act({ action: 'push_move', ap: grabAp })">Push {{ inches(t.move.walk_per_ap / 2, grabAp) }}"</button>
                </div>
                <div class="flex flex-wrap items-center gap-1">
                    <input v-model="pushObject" class="input flex-1 py-1" placeholder="Push something out of the way: a crate, a door…" />
                    <select v-model.number="pushObjectAp" class="rounded border border-vault-700 bg-vault-950 px-1 py-1 text-xs" aria-label="AP to push it">
                        <option v-for="n in Math.max(1, t.ap_left)" :key="n" :value="n">{{ n }} AP · {{ inches(t.move.walk_per_ap / 2, n) }}"</option>
                    </select>
                    <button class="btn-ghost px-2 py-1 text-xs" :disabled="busy || !canAct || !pushObject || t.ap_left < pushObjectAp" @click="act({ action: 'push_object', object: pushObject, ap: pushObjectAp }, () => (pushObject = ''))">Push it</button>
                </div>
                <p class="text-[11px] text-vault-500">To throw an item, hold it and use its "Improvised throw" (or a weapon's Throw) above.</p>
            </section>

            <!-- hold / end -->
            <section class="space-y-2 border-t border-vault-800 pt-3">
                <h3 class="panel-title">
                    Hold AP for later
                    <Tip title="Ready actions & overwatch" text="Hold your remaining AP for a trigger (an enemy rounding the corner, someone opening a door). Your turn ends now; when the moment comes, press 'Use held AP' and the Overseer lets you act. Held AP you don't use is lost when the round ends." />
                </h3>
                <div class="flex flex-wrap gap-2">
                    <input v-model="trigger" class="input flex-1 py-1" placeholder="Waiting for… (optional)" />
                    <button class="btn-ghost px-2 py-1 text-xs" :disabled="busy || !myTurn || t.ap_left < 1" @click="hold">Hold {{ t.ap_left }} AP</button>
                    <button v-if="myTurn" class="btn-primary px-2 py-1 text-xs" @click="endTurn">End turn</button>
                </div>
            </section>
        </div>
    </Modal>
</template>
