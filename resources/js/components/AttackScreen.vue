<script setup>
// The attack screen, shared by the attacking player and the Overseer (or just the Overseer for her NPCs).
// Bonus dice | tag field | penalty dice, with the Rules tab checklists underneath. Both sides press Roll.
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Modal from '@/components/Modal.vue';
import Tip from '@/components/Tip.vue';

const props = defineProps({
    attack: Object,
    modifiers: Array,
    conditions: Array,
});
const emit = defineEmits(['close']);

const a = computed(() => props.attack);
const setup = computed(() => a.value.setup);
const editable = computed(() => a.value.editable);
const errors = ref({});
const busy = ref(false);
const opts = (extra = {}) => ({
    preserveScroll: true,
    preserveState: true,
    onStart: () => (busy.value = true),
    onFinish: () => (busy.value = false),
    onError: (e) => (errors.value = e),
    onSuccess: () => (errors.value = {}),
    ...extra,
});
const change = (data) => router.patch(`/attacks/${a.value.id}`, data, opts());

// ---------- weapon ----------
const groups = computed(() => {
    const out = {};
    for (const w of a.value.weapons) (out[w.group] ||= []).push(w);
    return out;
});
// how the weapon is used: swing, charge, throw, burst, run & gun…
const modes = computed(() => a.value.weapons.find((w) => w.key === setup.value.weapon.key)?.modes ?? []);
const mode = computed(() => setup.value.mode);
const damage = ref(setup.value.damage);
const damageFocused = ref(false);
watch(
    () => setup.value.damage,
    (d) => {
        if (!damageFocused.value) damage.value = d;
    },
);
const saveDamage = () => {
    damageFocused.value = false;
    if (damage.value !== setup.value.damage) change({ op: 'damage', damage: damage.value });
};

// ---------- tags ----------
const tags = computed(() => a.value.tags);
const bySide = (side) => tags.value.filter((t) => t.side === side);
const has = (key) => tags.value.some((t) => t.id === key);
const sumDice = (list) => {
    const count = {};
    for (const t of list) {
        for (const part of t.dice.split('+')) {
            const m = /^(\d*)d(\d+)$/.exec(part);
            if (m) count[m[2]] = (count[m[2]] || 0) + (m[1] === '' ? 1 : Number(m[1]));
        }
    }
    return count;
};
const fmt = (count) =>
    Object.entries(count)
        .filter(([, n]) => n > 0)
        .sort((x, y) => Number(y[0]) - Number(x[0]))
        .map(([s, n]) => `${n}d${s}`)
        .join(' + ') || '—';
const bonusCount = computed(() => sumDice(bySide('bonus').filter((t) => t.on)));
const penaltyCount = computed(() => sumDice(bySide('penalty').filter((t) => t.on)));
// same-size bonus and penalty dice cancel out (Rules tab: Bonus & Penalty Dice)
const cancelled = computed(() => {
    const out = {};
    for (const s of Object.keys(bonusCount.value)) if (penaltyCount.value[s]) out[s] = Math.min(bonusCount.value[s], penaltyCount.value[s]);
    return out;
});
const net = (count) => Object.fromEntries(Object.entries(count).map(([s, n]) => [s, n - (cancelled.value[s] || 0)]));
const defense = computed(() => tags.value.find((t) => t.side === 'defense'));

// the called shot tag comes from the Called shot picker (it needs a location)
const checklist = (side) => props.modifiers.filter((m) => m.key !== 'called' && m.side === side && (m.applies === 'any' || m.applies === setup.value.kind));
const misc = ref({ bonus: '', penalty: '' });
const addMisc = (side) => {
    if (!misc.value[side].trim()) return;
    change({ op: 'misc', side, dice: misc.value[side] });
    misc.value[side] = '';
};
const tagClass = (t) => {
    const colour = t.side === 'bonus' ? 'border-pip-500 text-pip-300 bg-pip-500/15' : t.side === 'penalty' ? 'border-danger text-danger bg-danger/15' : 'border-amber-glow text-amber-glow bg-amber-glow/15';
    return t.on ? colour : 'border-vault-700 text-vault-500 line-through decoration-vault-600';
};

// ---------- on-hit effects ----------
const toggleEffect = (key) => {
    const list = setup.value.effects.includes(key) ? setup.value.effects.filter((k) => k !== key) : [...setup.value.effects, key];
    change({ op: 'effects', effects: list });
};
const effectName = (key) => props.conditions.find((c) => c.key === key)?.name ?? key;
const hitEffects = computed(() => props.conditions.filter((c) => !c.positive && c.key !== 'crippled'));

// ---------- roll ----------
const sideName = (side) => (side === 'overseer' ? 'Overseer' : `${a.value.attacker.name}'s player`);
const mine = computed(() => a.value.my_side);
const iAmReady = computed(() => mine.value && a.value.ready[mine.value]);
const waitingFor = computed(() => a.value.sides.filter((s) => !a.value.ready[s]).map(sideName));
const roll = () => router.post(`/attacks/${a.value.id}/roll`, { version: a.value.version }, opts());
const cancel = () => confirm('Call off this attack?') && router.post(`/attacks/${a.value.id}/cancel`, {}, opts({ onSuccess: () => emit('close') }));
</script>

<template>
    <Modal :title="`${a.attacker.name} attacks ${a.target.name}`" wide @close="emit('close')">
        <div class="space-y-4 text-sm">
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <span v-if="setup.reaction" class="chip border-amber-glow/70 text-amber-glow">Reaction · attack of opportunity</span>
                <span v-if="a.overseer_only" class="chip">Only you see this</span>
                <span v-else class="chip">Shared with {{ mine === 'overseer' ? `${a.attacker.name}'s player` : 'the Overseer' }}</span>
                <span v-if="!editable" class="text-vault-500">You can watch, but only the attacker's side and the Overseer can change it.</span>
            </div>

            <!-- weapon, damage, called shot -->
            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label class="label" for="atk-weapon">Attack with</label>
                    <select id="atk-weapon" class="input" :value="setup.weapon.key" :disabled="!editable" @change="change({ op: 'weapon', key: $event.target.value })">
                        <option v-if="!editable" :value="setup.weapon.key">{{ setup.weapon.label }}</option>
                        <optgroup v-for="(list, g) in groups" :key="g" :label="g">
                            <option v-for="w in list" :key="w.key" :value="w.key" :disabled="!!w.blocked">{{ w.label }}{{ w.ap ? ` · ${w.ap} AP` : '' }}{{ w.hand === 'off' ? ' · off hand' : '' }}{{ w.blocked ? ' · no free hand' : '' }}</option>
                        </optgroup>
                    </select>
                    <p class="mt-1 text-xs text-vault-400">
                        {{ setup.skill }} · roll under <b class="font-mono text-pip-300">{{ setup.target }}%</b>
                        <span class="text-vault-500">({{ setup.target_from }})</span>
                    </p>
                    <div v-if="editable && modes.length > 1" class="mt-2">
                        <label class="label" for="atk-mode">How</label>
                        <select id="atk-mode" class="input" :value="mode?.key" @change="change({ op: 'mode', key: $event.target.value })">
                            <option v-for="m in modes" :key="m.key" :value="m.key">{{ m.label }}{{ m.ap !== null ? ` · ${m.ap} AP` : '' }}{{ m.blocked ? ' · not now' : '' }}</option>
                        </select>
                    </div>
                    <p v-else-if="mode && mode.key !== 'single'" class="mt-1 text-xs text-vault-300">{{ mode.label }}</p>
                    <p v-if="mode?.note" class="mt-1 text-[11px] text-vault-500">{{ mode.note }}</p>
                    <div v-if="editable && mode?.key?.startsWith('improvised')" class="mt-2">
                        <label class="label" for="atk-dtype">Damage type</label>
                        <select id="atk-dtype" class="input" :value="setup.damage_type || 'n'" @change="change({ op: 'damage_type', key: $event.target.value })">
                            <option value="n">Normal</option>
                            <option value="b">Ballistic</option>
                            <option value="e">Energy</option>
                            <option value="t">Toxic</option>
                        </select>
                    </div>
                    <p v-if="mode?.blocked" class="mt-1 text-xs text-danger">{{ mode.blocked }}</p>
                    <p v-if="setup.ammo" class="mt-1 text-[11px]" :class="setup.ammo.loaded ? 'text-vault-400' : 'text-danger'">
                        Ammo: <template v-if="setup.ammo.fed">{{ setup.ammo.loaded }} {{ setup.ammo.type }} left</template>
                        <template v-else>{{ setup.ammo.loaded }}/{{ setup.ammo.capacity }} {{ setup.ammo.type }} ({{ setup.ammo.spare }} spare)</template>
                        <template v-if="!setup.ammo.loaded"> · empty, reload first</template>
                    </p>
                    <p v-if="setup.bullets > 1" class="mt-1 text-[11px] text-vault-400">{{ setup.bullets }} bullets · bullet dice hit on {{ 7 - setup.bullet_threshold }}+</p>
                    <p class="mt-1 text-xs" :class="setup.weapon.blocked ? 'text-danger' : 'text-vault-400'">
                        <template v-if="setup.reaction">Reaction: no AP.</template>
                        <template v-else>Costs <b class="font-mono text-amber-glow">{{ setup.ap }} AP</b><template v-if="mode?.share"> (movement already bought pays first)</template><template v-if="mode?.bonus"> + the bonus attack</template>.</template>
                        <template v-if="setup.weapon.blocked"> {{ setup.weapon.blocked }}</template>
                        <template v-else-if="setup.weapon.draw && setup.weapon.hand"> Draws it into {{ setup.weapon.hand === 'both' ? 'both hands' : setup.weapon.hand === 'off' ? 'the off hand' : 'the dominant hand' }} as part of the attack.</template>
                    </p>
                </div>
                <div>
                    <label class="label" for="atk-damage">
                        Damage
                        <Tip title="Damage" text="Rolled if the attack lands. A critical hit doubles the dice. Melee and Unarmed add the attacker's ability die here instead of to the roll." />
                    </label>
                    <input id="atk-damage" v-model="damage" class="input font-mono" :disabled="!editable" @focus="damageFocused = true" @blur="saveDamage" @keyup.enter="$event.target.blur()" />
                    <p class="mt-1 text-xs text-vault-500">
                        <span v-if="setup.damage_note">{{ setup.damage_note }}. </span>
                        <span v-if="setup.rads">+{{ setup.rads }} rads. </span>
                        <span v-if="setup.weapon.damage_text">Weapon: {{ setup.weapon.damage_text }}</span>
                    </p>
                    <p v-if="errors.damage" class="error">{{ errors.damage }}</p>
                </div>
                <div>
                    <label class="label" for="atk-called">
                        Called shot <Tip title="Called shot" text="Declared before rolling: 2d10 penalty dice. If it hits, it hits that location; otherwise the d10 of the roll picks it." />
                    </label>
                    <select id="atk-called" class="input" :value="setup.called || ''" :disabled="!editable" @change="change({ op: 'called', location: $event.target.value })">
                        <option value="">No (roll the location)</option>
                        <option v-for="l in a.locations" :key="l.key" :value="l.key">{{ l.label }}</option>
                        <option v-if="!editable && setup.called" :value="setup.called">{{ setup.called }}</option>
                    </select>
                </div>
            </div>

            <!-- bonus | tags | penalty -->
            <div class="grid gap-3 md:grid-cols-[1fr_1.4fr_1fr]">
                <div class="space-y-2">
                    <div class="border border-pip-500/50 p-2">
                        <div class="label m-0 text-pip-300!">Bonus dice</div>
                        <div class="font-mono text-lg text-pip-300">{{ fmt(net(bonusCount)) }}</div>
                        <div v-if="editable" class="mt-1 flex gap-1">
                            <input v-model="misc.bonus" class="input py-0.5 font-mono text-xs" placeholder="+ misc, e.g. 1d6" aria-label="Misc bonus dice" @keyup.enter="addMisc('bonus')" />
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="addMisc('bonus')">Add</button>
                        </div>
                    </div>
                    <ul class="max-h-64 space-y-0.5 overflow-y-auto pr-1 text-xs">
                        <li v-for="m in checklist('bonus')" :key="m.key">
                            <label class="flex cursor-pointer items-center gap-2" :class="has(m.key) ? 'text-pip-300' : 'text-vault-400'">
                                <input type="checkbox" class="accent-pip-500" :checked="has(m.key)" :disabled="!editable" @change="change({ op: 'check', key: m.key })" />
                                <span class="flex-1">{{ m.label }}</span><span class="font-mono">{{ m.dice }}</span>
                            </label>
                        </li>
                    </ul>
                </div>

                <div class="border border-vault-700 p-2">
                    <div class="label m-0">
                        Tags
                        <Tip title="Tags" text="Everything going into the roll. Tap a tag to leave it out (it stays here, struck through, so it can go back in). Misc tags are dice added by hand. The defense die is rolled after the d100, only if the attack would hit. It doesn't use a reaction; it's skipped if the target is paralyzed, incapacitated or downed, or the hit is critical." />
                    </div>
                    <div class="mt-2 flex flex-wrap gap-1.5">
                        <span v-for="t in tags" :key="t.id" class="inline-flex items-center gap-1 rounded border px-2 py-0.5 text-xs" :class="tagClass(t)">
                            <button class="text-left" :disabled="!editable" :title="t.on ? 'Leave this out' : 'Put this back in'" @click="change({ op: 'toggle', id: t.id })">
                                {{ t.side === 'bonus' ? '+' : t.side === 'penalty' ? '−' : '🛡' }} {{ t.label }} <b class="font-mono">{{ t.dice }}</b>
                                <span v-if="t.source === 'auto' && t.side !== 'defense'" class="opacity-60">· auto</span>
                            </button>
                            <button v-if="t.source === 'misc' && editable" class="opacity-70 hover:opacity-100" :aria-label="`Remove ${t.label}`" @click="change({ op: 'remove', id: t.id })">×</button>
                        </span>
                        <span v-if="!tags.length" class="text-xs text-vault-500">No modifiers.</span>
                    </div>
                    <div v-if="defense && editable && a.defense_options.length > 1" class="mt-3 flex items-center gap-2 text-xs">
                        <span class="text-vault-400">{{ a.target.name }} defends with</span>
                        <select class="input w-auto py-0.5 text-xs" :value="defense.dice" @change="change({ op: 'defense', die: $event.target.value })">
                            <option v-for="d in a.defense_options" :key="d.die" :value="d.die">{{ d.label }}</option>
                        </select>
                    </div>
                    <p v-if="a.target.cant_defend" class="mt-2 text-xs text-danger">{{ a.target.name }} is {{ a.target.cant_defend }}: no defense dice.</p>
                    <p v-if="Object.keys(cancelled).length" class="mt-2 text-xs text-vault-500">
                        Cancelled out: {{ fmt(cancelled) }} (same-size bonus and penalty dice cancel).
                    </p>
                    <div class="mt-3 border-t border-vault-800 pt-2">
                        <div class="label m-0">On a hit, also inflict</div>
                        <div class="mt-1 flex flex-wrap gap-1">
                            <button
                                v-for="c in hitEffects"
                                :key="c.key"
                                class="rounded border px-1.5 py-0.5 text-[11px]"
                                :class="setup.effects.includes(c.key) ? 'border-danger text-danger' : 'border-vault-800 text-vault-500'"
                                :disabled="!editable"
                                @click="toggleEffect(c.key)"
                            >{{ c.name }}</button>
                        </div>
                    </div>
                </div>

                <div class="space-y-2">
                    <div class="border border-danger/50 p-2">
                        <div class="label m-0 text-danger!">Penalty dice</div>
                        <div class="font-mono text-lg text-danger">{{ fmt(net(penaltyCount)) }}</div>
                        <div v-if="defense?.on" class="text-xs text-amber-glow">then defense {{ defense.dice }}</div>
                        <div v-if="editable" class="mt-1 flex gap-1">
                            <input v-model="misc.penalty" class="input py-0.5 font-mono text-xs" placeholder="+ misc, e.g. 1d10" aria-label="Misc penalty dice" @keyup.enter="addMisc('penalty')" />
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="addMisc('penalty')">Add</button>
                        </div>
                    </div>
                    <ul class="max-h-64 space-y-0.5 overflow-y-auto pr-1 text-xs">
                        <li v-for="m in checklist('penalty')" :key="m.key">
                            <label class="flex cursor-pointer items-center gap-2" :class="has(m.key) ? 'text-danger' : 'text-vault-400'">
                                <input type="checkbox" class="accent-pip-500" :checked="has(m.key)" :disabled="!editable" @change="change({ op: 'check', key: m.key })" />
                                <span class="flex-1">{{ m.label }}</span><span class="font-mono">{{ m.dice }}</span>
                            </label>
                        </li>
                    </ul>
                </div>
            </div>

            <p v-for="(e, k) in errors" v-show="k !== 'damage'" :key="k" class="error">{{ e }}</p>

            <!-- roll -->
            <div class="flex flex-wrap items-center gap-3 border-t border-vault-800 pt-3">
                <div class="flex flex-wrap gap-2 text-xs">
                    <span v-for="s in a.sides" :key="s" class="chip" :class="a.ready[s] ? 'border-pip-500/70 text-pip-300' : ''">{{ a.ready[s] ? '✓' : '…' }} {{ sideName(s) }}</span>
                </div>
                <button v-if="editable" class="btn-ghost ml-auto text-xs" :disabled="busy" @click="cancel">Call off</button>
                <button v-if="mine" class="btn-primary" :class="editable ? '' : 'ml-auto'" :disabled="busy || iAmReady" @click="roll">
                    {{ iAmReady ? `Waiting for ${waitingFor.join(' & ')}` : a.overseer_only ? 'Roll' : 'Roll (I agree)' }}
                </button>
            </div>
            <p v-if="!a.overseer_only" class="text-xs text-vault-500">
                Both sides press Roll once they agree. Any change to the weapon, damage or tags clears both presses.
            </p>
        </div>
    </Modal>
</template>
