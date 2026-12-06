<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Tip from '@/components/Tip.vue';
import { ABILITY_ORDER, abilityBonus, abilityDie, applyModifiers, checkPercent, pointCost } from '@/lib/vdsg';

const props = defineProps({
    rules: Object,
    phenotypes: Array,
    origins: Array,
    traits: Array,
    skills: Array,
    mutations: Array,
    perks: Array,
});

const steps = ['Concept', 'Phenotype', 'Abilities', 'Traits', 'Origin', 'Skills', 'Review'];
const step = ref(0);

const form = useForm({
    name: '',
    concept: '',
    backstory: '',
    phenotype_key: 'human',
    subtype_key: null,
    ability_bonus_choice: null,
    courser_skill: null,
    base_abilities: Object.fromEntries(ABILITY_ORDER.map((a) => [a, 5])),
    traits: [],
    mutations: [],
    perks: [],
    origin_id: null,
    origin_tag_skill: null,
    tag_skills: [],
});

// ---------- phenotype ----------
const phenotype = computed(() => props.phenotypes.find((p) => p.key === form.phenotype_key));
const subtypes = computed(() => phenotype.value?.subtypes || []);
const subtype = computed(() => subtypes.value.find((s) => s.key === form.subtype_key) || null);
watch(
    () => form.phenotype_key,
    () => {
        form.subtype_key = subtypes.value.length ? subtypes.value[0].key : null;
    },
    { immediate: true },
);
watch(subtype, (s) => {
    if (!s?.choose_ability_bonus) form.ability_bonus_choice = null;
    if (!s?.bonus_perk) form.perks = [];
    if (maxMutations.value < form.mutations.length) form.mutations = form.mutations.slice(0, maxMutations.value);
});

const maxMutations = computed(() => ({ mildly_mutated: 2, mutant: 5 })[form.subtype_key] ?? 0);
const mutationById = (id) => props.mutations.find((m) => m.id === id);
const rolling = ref(false);
const lastMutationRoll = ref(null);
async function rollMutation() {
    rolling.value = true;
    try {
        const res = await fetch('/builder/random-mutation', { headers: { Accept: 'application/json' } });
        const data = await res.json();
        lastMutationRoll.value = data;
        if (data.mutation && !form.mutations.includes(data.mutation.id) && form.mutations.length < maxMutations.value) {
            form.mutations.push(data.mutation.id);
        }
    } finally {
        rolling.value = false;
    }
}
const toggleMutation = (id) => {
    const i = form.mutations.indexOf(id);
    if (i >= 0) form.mutations.splice(i, 1);
    else if (form.mutations.length < maxMutations.value) form.mutations.push(id);
};

// ---------- abilities ----------
const spent = computed(() => pointCost(form.base_abilities, props.rules.pointCost));
const remaining = computed(() => props.rules.budget - spent.value);
const costOf = (v) => props.rules.pointCost[v];
const canRaise = (a) => form.base_abilities[a] < 10 && remaining.value - (costOf(form.base_abilities[a] + 1) - costOf(form.base_abilities[a])) >= 0;
const raise = (a) => canRaise(a) && form.base_abilities[a]++;
const lower = (a) => form.base_abilities[a] > 1 && form.base_abilities[a]--;

const selectedTraits = computed(() => props.traits.filter((t) => form.traits.includes(t.id)));
const selectedMutations = computed(() => props.mutations.filter((m) => form.mutations.includes(m.id)));
const final = computed(() =>
    applyModifiers(
        form.base_abilities,
        [phenotype.value?.modifiers, subtype.value?.modifiers, ...selectedTraits.value.map((t) => t.modifiers), ...selectedMutations.value.map((m) => m.modifiers)],
        form.ability_bonus_choice,
        subtype.value?.choose_ability_bonus || 0,
        props.rules.defaultMax,
    ),
);
// e.g. super mutants add their Endurance ability bonus to every location
const hpAbilityBonus = computed(() => (phenotype.value?.modifiers?.hp_ability_bonus || []).reduce((sum, a) => sum + abilityBonus(final.value.abilities[a]), 0));
const hpPerLocation = computed(() => Math.max(1, final.value.abilities.E * (phenotype.value?.hp_multiplier || 2) + hpAbilityBonus.value + final.value.hp));

// ---------- traits ----------
const toggleTrait = (id) => {
    const i = form.traits.indexOf(id);
    if (i >= 0) form.traits.splice(i, 1);
    else if (form.traits.length < props.rules.maxTraits) form.traits.push(id);
};

// ---------- origin & skills ----------
const origin = computed(() => props.origins.find((o) => o.id === form.origin_id));
watch(origin, (o) => {
    form.origin_tag_skill = o?.tag_options?.length === 1 ? o.tag_options[0] : null;
    form.tag_skills = form.tag_skills.filter((s) => s !== form.origin_tag_skill);
});
const tagCount = computed(() => props.rules.baseTagSkills + (subtype.value?.extra_tag_skills || 0));
const toggleTag = (name) => {
    if (name === form.origin_tag_skill) return;
    const i = form.tag_skills.indexOf(name);
    if (i >= 0) form.tag_skills.splice(i, 1);
    else if (form.tag_skills.length < tagCount.value) form.tag_skills.push(name);
};
watch(tagCount, (n) => (form.tag_skills = form.tag_skills.slice(0, n)));
const skillRows = computed(() =>
    props.skills.map((s) => {
        const base = s.abilities.reduce((sum, a) => sum + final.value.abilities[a], 0);
        const tag = form.tag_skills.includes(s.name) || form.origin_tag_skill === s.name;
        const extra = (subtype.value?.skill_bonus?.[s.name] || 0) + (form.courser_skill === s.name ? 15 : 0);
        return { ...s, base, tag, total: base + (tag ? props.rules.tagBonus : 0) + extra };
    }),
);
const combatSkills = computed(() => props.skills.filter((s) => s.category === 'combat'));

// ---------- step checks (client side; the server validates again) ----------
const stepProblems = computed(() => [
    !form.name.trim() ? 'Give your character a name.' : null,
    subtypes.value.length && !form.subtype_key
        ? 'Choose a subtype.'
        : subtype.value?.choose_ability_bonus && !form.ability_bonus_choice
          ? 'Choose which ability gets +1.'
          : form.subtype_key === 'courser' && !form.courser_skill
            ? 'Choose the combat skill for Combat Training.'
            : null,
    remaining.value < 0 ? 'You have spent too many points.' : null,
    null,
    !form.origin_id ? 'Choose an origin.' : origin.value?.tag_options?.length && !form.origin_tag_skill ? 'Choose your origin bonus tag skill.' : null,
    form.tag_skills.length !== tagCount.value
        ? `Choose ${tagCount.value} tag skills (${form.tag_skills.length} picked).`
        : subtype.value?.bonus_perk && form.perks.length !== 1
          ? 'Choose your bonus perk.'
          : null,
    null,
]);
const next = () => {
    if (!stepProblems.value[step.value]) step.value = Math.min(step.value + 1, steps.length - 1);
};

const errorStep = {
    name: 0, subtype_key: 1, ability_bonus_choice: 1, courser_skill: 1, mutations: 1, phenotype_key: 1,
    base_abilities: 2, traits: 3, origin_id: 4, origin_tag_skill: 4, tag_skills: 5, perks: 5,
};
const submit = () =>
    form.post('/characters', {
        onError: (errors) => {
            const steps = Object.keys(errors).map((k) => errorStep[k.split('.')[0]] ?? 6);
            step.value = Math.min(...steps);
        },
    });
const perkFilter = ref('');
const filteredPerks = computed(() => {
    const q = perkFilter.value.toLowerCase();
    return props.perks.filter((p) => !q || p.name.toLowerCase().includes(q) || (p.tree || '').toLowerCase().includes(q));
});
</script>

<template>
    <Head title="Character builder" />
    <h1 class="mb-1 font-mono text-xl font-semibold text-vault-200">Character builder</h1>
    <p class="mb-5 text-sm text-vault-400">Follows the VDSG character creation steps. Numbers update as you go.</p>

    <!-- step tabs -->
    <ol class="mb-6 flex flex-wrap gap-1.5">
        <li v-for="(s, i) in steps" :key="s">
            <button
                class="rounded-md border px-3 py-1.5 font-mono text-xs tracking-wider uppercase transition"
                :class="i === step ? 'border-pip-500 bg-pip-500/15 text-pip-300' : i < step ? 'border-vault-600 text-vault-300 hover:border-pip-500' : 'border-vault-700 text-vault-500'"
                @click="i <= step || !stepProblems.slice(0, i).some(Boolean) ? (step = i) : null"
            >
                {{ i + 1 }}. {{ s }}
            </button>
        </li>
    </ol>

    <div class="grid gap-6 lg:grid-cols-[1fr_300px]">
        <div class="panel p-5">
            <!-- 1. Concept -->
            <section v-if="step === 0" class="space-y-4">
                <div>
                    <label class="label" for="name">Name</label>
                    <input id="name" v-model="form.name" class="input" placeholder="e.g. Sola" />
                    <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
                </div>
                <div>
                    <label class="label" for="concept">Concept <span class="normal-case">(optional)</span></label>
                    <input id="concept" v-model="form.concept" class="input" placeholder="e.g. Scavenger with a heart of gold" />
                </div>
                <div>
                    <label class="label" for="backstory">Backstory <span class="normal-case">(optional)</span></label>
                    <textarea id="backstory" v-model="form.backstory" rows="6" class="input" />
                </div>
            </section>

            <!-- 2. Phenotype -->
            <section v-if="step === 1" class="space-y-5">
                <div class="grid gap-2 sm:grid-cols-3">
                    <button
                        v-for="p in phenotypes"
                        :key="p.key"
                        class="rounded-md border p-3 text-left transition"
                        :class="form.phenotype_key === p.key ? 'border-pip-500 bg-pip-500/10' : 'border-vault-700 hover:border-vault-500'"
                        @click="form.phenotype_key = p.key"
                    >
                        <div class="font-semibold text-vault-200">{{ p.name }}</div>
                        <div class="text-xs text-vault-400">{{ p.size }} · HP {{ p.hp_multiplier }}× END{{ p.modifiers?.hp_ability_bonus?.length ? ' + END bonus' : '' }}</div>
                    </button>
                </div>
                <div v-if="phenotype" class="space-y-3">
                    <p class="text-sm text-vault-300">{{ phenotype.description }}</p>
                    <div class="grid gap-2 font-mono text-xs text-vault-400 sm:grid-cols-2">
                        <div>Speed: <span class="text-vault-200">{{ phenotype.speed }}</span></div>
                        <div>Unarmed: <span class="text-vault-200">{{ phenotype.unarmed }}</span></div>
                    </div>
                    <details class="rounded-md border border-vault-700 p-3">
                        <summary class="cursor-pointer text-sm text-pip-400">Phenotype features ({{ phenotype.features?.length || 0 }})</summary>
                        <dl class="mt-2 space-y-2 text-sm">
                            <div v-for="f in phenotype.features" :key="f.name">
                                <dt class="font-semibold text-vault-200">{{ f.name }}</dt>
                                <dd class="text-vault-400">{{ f.description }}</dd>
                            </div>
                        </dl>
                    </details>
                </div>
                <div v-if="subtypes.length">
                    <div class="label">{{ phenotype.key === 'super_mutant' ? 'Super mutant feature' : 'Subtype' }}</div>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label
                            v-for="s in subtypes"
                            :key="s.key"
                            class="cursor-pointer rounded-md border p-3 transition"
                            :class="form.subtype_key === s.key ? 'border-pip-500 bg-pip-500/10' : 'border-vault-700 hover:border-vault-500'"
                        >
                            <input v-model="form.subtype_key" type="radio" :value="s.key" class="sr-only" />
                            <div class="font-semibold text-vault-200">{{ s.name }}</div>
                            <div class="mt-1 text-xs text-vault-400">{{ s.description }}</div>
                        </label>
                    </div>
                    <p v-if="form.errors.subtype_key" class="error">{{ form.errors.subtype_key }}</p>
                </div>
                <div v-if="subtype?.choose_ability_bonus">
                    <div class="label">+{{ subtype.choose_ability_bonus }} to one ability</div>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="a in ABILITY_ORDER"
                            :key="a"
                            class="rounded border px-3 py-1 font-mono text-sm"
                            :class="form.ability_bonus_choice === a ? 'border-pip-500 bg-pip-500/15 text-pip-300' : 'border-vault-600 text-vault-300'"
                            @click="form.ability_bonus_choice = a"
                        >
                            {{ rules.abilities[a] }}
                        </button>
                    </div>
                    <p v-if="form.errors.ability_bonus_choice" class="error">{{ form.errors.ability_bonus_choice }}</p>
                </div>
                <div v-if="form.subtype_key === 'courser'">
                    <label class="label" for="courser">Combat Training: +15% to</label>
                    <select id="courser" v-model="form.courser_skill" class="input max-w-xs">
                        <option :value="null" disabled>Choose a combat skill</option>
                        <option v-for="s in combatSkills" :key="s.name" :value="s.name">{{ s.name }}</option>
                    </select>
                    <p v-if="form.errors.courser_skill" class="error">{{ form.errors.courser_skill }}</p>
                </div>
                <div v-if="maxMutations" class="space-y-2">
                    <div class="flex flex-wrap items-center gap-3">
                        <div class="label mb-0">Mutations ({{ form.mutations.length }}/{{ maxMutations }})</div>
                        <button class="btn-ghost" :disabled="rolling || form.mutations.length >= maxMutations" @click="rollMutation">Roll d100 on the mutation table</button>
                        <span v-if="lastMutationRoll" class="font-mono text-xs text-vault-400">
                            Rolled {{ lastMutationRoll.roll }} → {{ lastMutationRoll.mutation?.name || 'empty slot, roll again' }}
                        </span>
                    </div>
                    <p class="text-xs text-vault-500">{{ subtype.description }}</p>
                    <div class="flex flex-wrap gap-1.5">
                        <span v-for="id in form.mutations" :key="id" class="chip border-pip-500/60 text-pip-300">
                            {{ mutationById(id)?.name }}
                            <button class="ml-1 text-vault-400" @click="toggleMutation(id)" aria-label="Remove">×</button>
                        </span>
                    </div>
                    <details class="rounded-md border border-vault-700 p-3">
                        <summary class="cursor-pointer text-sm text-pip-400">Pick a mutation yourself</summary>
                        <div class="mt-2 grid max-h-72 gap-1 overflow-y-auto sm:grid-cols-2">
                            <div
                                v-for="m in mutations"
                                :key="m.id"
                                class="flex items-center rounded border px-2 py-1.5 text-xs"
                                :class="form.mutations.includes(m.id) ? 'border-pip-500 text-pip-300' : 'border-vault-700 text-vault-300 hover:border-vault-500'"
                            >
                                <button class="flex-1 text-left" @click="toggleMutation(m.id)"><span class="font-mono text-vault-500">{{ m.roll }}</span> {{ m.name }}</button>
                                <Tip :title="m.name" :text="m.effects" />
                            </div>
                        </div>
                    </details>
                    <p v-if="form.errors.mutations" class="error">{{ form.errors.mutations }}</p>
                </div>
            </section>

            <!-- 3. Abilities -->
            <section v-if="step === 2">
                <div class="mb-4 flex flex-wrap items-center gap-4">
                    <div class="font-mono text-sm">
                        Points left:
                        <span class="text-lg font-bold" :class="remaining < 0 ? 'text-danger' : remaining === 0 ? 'text-pip-300' : 'text-amber-glow'">{{ remaining }}</span>
                        / {{ rules.budget }}
                    </div>
                    <p class="text-xs text-vault-500">Cost of a score: 1–3 = 1, 4 = 2, 5 = 3, 6 = 4, 7 = 6, 8 = 7, 9 = 10, 10 = 15</p>
                </div>
                <table class="w-full text-sm">
                    <thead class="font-mono text-[11px] tracking-wider text-vault-500 uppercase">
                        <tr>
                            <th class="py-1 text-left">Ability</th>
                            <th>Bought</th>
                            <th>Final</th>
                            <th>Die</th>
                            <th>Bonus</th>
                            <th>Check</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="a in ABILITY_ORDER" :key="a" class="border-t border-vault-800">
                            <td class="py-2 text-vault-200">{{ rules.abilities[a] }}</td>
                            <td class="text-center">
                                <div class="inline-flex items-center gap-2">
                                    <button class="btn-ghost h-7 w-7 p-0" :disabled="form.base_abilities[a] <= 1" @click="lower(a)" :aria-label="`Lower ${rules.abilities[a]}`">−</button>
                                    <span class="w-5 font-mono">{{ form.base_abilities[a] }}</span>
                                    <button class="btn-ghost h-7 w-7 p-0" :disabled="!canRaise(a)" @click="raise(a)" :aria-label="`Raise ${rules.abilities[a]}`">+</button>
                                </div>
                            </td>
                            <td class="text-center font-mono font-bold" :class="final.abilities[a] !== form.base_abilities[a] ? 'text-amber-glow' : 'text-pip-300'">
                                {{ final.abilities[a] }}<span class="text-[10px] font-normal text-vault-500">/{{ final.max[a] }}</span>
                            </td>
                            <td class="text-center font-mono text-vault-300">{{ abilityDie(final.abilities[a]) }}</td>
                            <td class="text-center font-mono text-vault-300">{{ abilityBonus(final.abilities[a]) > 0 ? '+' : '' }}{{ abilityBonus(final.abilities[a]) }}</td>
                            <td class="text-center font-mono text-vault-300">{{ checkPercent(final.abilities[a]) }}%</td>
                        </tr>
                    </tbody>
                </table>
                <p class="mt-3 text-xs text-vault-500">Amber final scores include phenotype, subtype, trait and mutation modifiers.</p>
                <p v-if="form.errors.base_abilities" class="error">{{ form.errors.base_abilities }}</p>
            </section>

            <!-- 4. Traits -->
            <section v-if="step === 3">
                <p class="mb-3 text-sm text-vault-400">Optional. Pick up to {{ rules.maxTraits }} traits; most have a good and a bad side.</p>
                <div class="grid gap-2 sm:grid-cols-2">
                    <button
                        v-for="t in traits"
                        :key="t.id"
                        class="rounded-md border p-3 text-left transition"
                        :class="form.traits.includes(t.id) ? 'border-pip-500 bg-pip-500/10' : 'border-vault-700 hover:border-vault-500'"
                        :disabled="!form.traits.includes(t.id) && form.traits.length >= rules.maxTraits"
                        @click="toggleTrait(t.id)"
                    >
                        <div class="font-semibold text-vault-200">{{ t.name }}</div>
                        <div v-if="t.requirements" class="text-[11px] text-amber-glow">Requires: {{ t.requirements }}</div>
                        <div class="mt-1 text-xs whitespace-pre-line text-vault-400">{{ t.description }}</div>
                    </button>
                </div>
                <p v-if="form.errors.traits" class="error">{{ form.errors.traits }}</p>
            </section>

            <!-- 5. Origin -->
            <section v-if="step === 4" class="space-y-4">
                <div class="grid gap-2 sm:grid-cols-3">
                    <button
                        v-for="o in origins"
                        :key="o.id"
                        class="rounded-md border px-3 py-2 text-left text-sm transition"
                        :class="form.origin_id === o.id ? 'border-pip-500 bg-pip-500/10 text-pip-300' : 'border-vault-700 text-vault-300 hover:border-vault-500'"
                        @click="form.origin_id = o.id"
                    >
                        {{ o.name }}
                    </button>
                </div>
                <p v-if="form.errors.origin_id" class="error">{{ form.errors.origin_id }}</p>
                <div v-if="origin" class="space-y-3 rounded-md border border-vault-700 p-4 text-sm">
                    <p class="text-vault-300">{{ origin.description }}</p>
                    <div>
                        <div class="label">Bonus tag skill</div>
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="s in origin.tag_options"
                                :key="s"
                                class="rounded border px-3 py-1 text-sm"
                                :class="form.origin_tag_skill === s ? 'border-pip-500 bg-pip-500/15 text-pip-300' : 'border-vault-600 text-vault-300'"
                                @click="form.origin_tag_skill = s"
                            >
                                {{ s }}
                            </button>
                        </div>
                        <p v-if="origin.tag_skills?.length !== origin.tag_options?.length" class="mt-1 text-xs text-vault-500">
                            Listed in the sheet: {{ origin.tag_skills.join(', ') }} (skills not in the Rules tab are hidden).
                        </p>
                        <p v-if="form.errors.origin_tag_skill" class="error">{{ form.errors.origin_tag_skill }}</p>
                    </div>
                    <div v-if="origin.knowledge?.length">
                        <div class="label">Knowledge skills</div>
                        <ul class="space-y-1 text-vault-400">
                            <li v-for="k in origin.knowledge" :key="k.name"><b class="text-vault-200">{{ k.name }}</b> — {{ k.description }}</li>
                        </ul>
                    </div>
                    <div>
                        <div class="label">Feature</div>
                        <p class="text-vault-300">{{ origin.feature }}</p>
                    </div>
                    <div>
                        <div class="label">Starting items</div>
                        <p class="text-vault-400">{{ origin.starting_items }}</p>
                    </div>
                </div>
            </section>

            <!-- 6. Skills -->
            <section v-if="step === 5" class="space-y-4">
                <p class="text-sm text-vault-400">
                    Tag <b class="text-pip-300">{{ tagCount }}</b> skills (+{{ rules.tagBonus }}% each).
                    <span v-if="form.origin_tag_skill">Your origin already tags <b class="text-vault-200">{{ form.origin_tag_skill }}</b>.</span>
                </p>
                <div class="grid gap-x-6 sm:grid-cols-2">
                    <div v-for="cat in ['combat', 'vocational']" :key="cat">
                        <div class="label mt-2">{{ cat }} skills</div>
                        <button
                            v-for="s in skillRows.filter((r) => r.category === cat)"
                            :key="s.name"
                            class="flex w-full items-center justify-between border-b border-vault-800 py-1.5 text-left text-sm"
                            :class="s.tag ? 'text-pip-300' : 'text-vault-300 hover:text-vault-200'"
                            :disabled="s.name === form.origin_tag_skill"
                            @click="toggleTag(s.name)"
                        >
                            <span>
                                <span class="mr-2 inline-block w-4 font-mono">{{ s.tag ? '■' : '□' }}</span>{{ s.name }}
                                <span class="font-mono text-[10px] text-vault-500">{{ s.abilities.join('+') }}</span>
                                <span v-if="s.name === form.origin_tag_skill" class="ml-1 text-[10px] text-amber-glow">origin</span>
                            </span>
                            <span class="font-mono">{{ s.total }}%</span>
                        </button>
                    </div>
                </div>
                <p v-if="form.errors.tag_skills" class="error">{{ form.errors.tag_skills }}</p>

                <div v-if="subtype?.bonus_perk" class="rounded-md border border-vault-700 p-4">
                    <div class="mb-2 flex items-center justify-between gap-3">
                        <div class="label mb-0">Bonus perk (Genetically Pure)</div>
                        <input v-model="perkFilter" class="input max-w-48" placeholder="Filter perks" />
                    </div>
                    <div class="grid max-h-80 gap-1.5 overflow-y-auto sm:grid-cols-2">
                        <button
                            v-for="p in filteredPerks"
                            :key="p.id"
                            class="rounded border p-2 text-left text-xs"
                            :class="form.perks.includes(p.id) ? 'border-pip-500 bg-pip-500/10' : 'border-vault-700 hover:border-vault-500'"
                            @click="form.perks = [p.id]"
                        >
                            <div class="font-semibold text-vault-200">{{ p.name }} <span class="font-normal text-vault-500">· {{ p.tree }}</span></div>
                            <div v-if="p.ability_requirement || p.skill_requirement" class="text-amber-glow">
                                {{ [p.ability_requirement, p.skill_requirement].filter(Boolean).join(', ') }}
                            </div>
                            <div class="mt-0.5 line-clamp-3 text-vault-400">{{ p.description }}</div>
                        </button>
                    </div>
                    <p v-if="form.errors.perks" class="error">{{ form.errors.perks }}</p>
                </div>
            </section>

            <!-- 7. Review -->
            <section v-if="step === 6" class="space-y-4 text-sm">
                <div>
                    <div class="text-lg font-semibold text-vault-200">{{ form.name || 'Unnamed' }}</div>
                    <div class="text-vault-400">
                        {{ [subtype?.name, phenotype?.name].filter(Boolean).join(' ') }} · {{ origin?.name || 'no origin' }}
                    </div>
                </div>
                <div class="grid grid-cols-3 gap-2 sm:grid-cols-9">
                    <div v-for="a in ABILITY_ORDER" :key="a" class="rounded border border-vault-700 p-2 text-center">
                        <div class="font-mono text-[10px] text-vault-500">{{ a }}</div>
                        <div class="font-mono text-lg font-bold text-pip-300">{{ final.abilities[a] }}</div>
                    </div>
                </div>
                <div class="font-mono text-xs text-vault-400">HP {{ hpPerLocation }} per hit location · AP {{ 6 + final.ap }}</div>
                <div>
                    <div class="label">Tag skills</div>
                    <div class="flex flex-wrap gap-1.5">
                        <span v-for="s in skillRows.filter((r) => r.tag)" :key="s.name" class="chip border-pip-500/50 text-pip-300">{{ s.name }} {{ s.total }}%</span>
                    </div>
                </div>
                <div v-if="selectedTraits.length || selectedMutations.length">
                    <div class="label">Traits & mutations</div>
                    <div class="flex flex-wrap gap-1.5">
                        <span v-for="t in selectedTraits" :key="'t' + t.id" class="chip">{{ t.name }}</span>
                        <span v-for="m in selectedMutations" :key="'m' + m.id" class="chip">{{ m.name }}</span>
                    </div>
                </div>
                <p class="text-xs text-vault-500">Starting items from your origin go into your inventory, and starting caps are rolled for you.</p>
                <div v-if="Object.keys(form.errors).length" class="rounded-md border border-danger/50 bg-danger/10 p-3 text-xs text-danger">
                    <div v-for="(e, k) in form.errors" :key="k">{{ e }}</div>
                </div>
            </section>

            <div class="mt-6 flex items-center justify-between border-t border-vault-800 pt-4">
                <button class="btn-ghost" :disabled="step === 0" @click="step--">Back</button>
                <span v-if="stepProblems[step]" class="text-xs text-amber-glow">{{ stepProblems[step] }}</span>
                <button v-if="step < steps.length - 1" class="btn-primary" :disabled="!!stepProblems[step]" @click="next">Next</button>
                <button v-else class="btn-primary" :disabled="form.processing || stepProblems.some(Boolean)" @click="submit">Create character</button>
            </div>
        </div>

        <!-- live summary -->
        <aside class="panel h-fit p-4 lg:sticky lg:top-20">
            <h2 class="panel-title mb-3">Live summary</h2>
            <div class="space-y-1 text-sm">
                <div class="font-semibold text-vault-200">{{ form.name || 'Unnamed' }}</div>
                <div class="text-vault-400">{{ [subtype?.name, phenotype?.name].filter(Boolean).join(' ') }}</div>
                <div class="text-vault-400">{{ origin?.name }}</div>
            </div>
            <div class="mt-3 grid grid-cols-3 gap-1.5">
                <div v-for="a in ABILITY_ORDER" :key="a" class="rounded border border-vault-800 px-2 py-1 text-center">
                    <span class="font-mono text-[10px] text-vault-500">{{ a }}</span>
                    <span class="ml-1 font-mono font-bold text-pip-300">{{ final.abilities[a] }}</span>
                </div>
            </div>
            <div class="mt-3 space-y-1 font-mono text-xs text-vault-400">
                <div>Points left: <span :class="remaining < 0 ? 'text-danger' : 'text-vault-200'">{{ remaining }}</span></div>
                <div>HP / location: <span class="text-vault-200">{{ hpPerLocation }}</span></div>
                <div>Tag skills: <span class="text-vault-200">{{ form.tag_skills.length + (form.origin_tag_skill ? 1 : 0) }}/{{ tagCount + (origin?.tag_options?.length ? 1 : 0) }}</span></div>
                <div>Traits: <span class="text-vault-200">{{ form.traits.length }}/{{ rules.maxTraits }}</span></div>
            </div>
        </aside>
    </div>
</template>
