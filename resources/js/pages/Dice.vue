<script setup>
import { Head, useForm, usePoll } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import LastRoll from '@/components/LastRoll.vue';
import RollLog from '@/components/RollLog.vue';

const props = defineProps({ rolls: Array, characters: Array });
usePoll(3000, { only: ['rolls'] });

const mode = ref('check');
const QUICK = ['1d4', '1d6', '1d8', '1d10', '1d12', '1d20', '1d100', '2d6', '3d6'];

// free-form dice
const expr = useForm({ type: 'expression', expression: '', label: '', character_id: null, private: false });
const rollExpr = (e) => {
    if (e) expr.expression = e;
    expr.post('/dice', { preserveScroll: true, preserveState: true });
};

// d100 checks
const SIZES = [4, 6, 8, 10, 12];
const bonus = reactive(Object.fromEntries(SIZES.map((s) => [s, 0])));
const penalty = reactive(Object.fromEntries(SIZES.map((s) => [s, 0])));
const expand = (counts) => Object.entries(counts).flatMap(([s, n]) => Array(n).fill(Number(s)));
const chk = useForm({ type: 'check', character_id: props.characters[0]?.id ?? null, skill: '', ability: '', target: 50, luck: 5, label: '', private: false, bonus: [], penalty: [] });
const character = computed(() => props.characters.find((c) => c.id === chk.character_id));
const what = ref('');
watch(what, (w) => {
    chk.skill = '';
    chk.ability = '';
    if (w.startsWith('skill:')) chk.skill = w.slice(6);
    if (w.startsWith('ability:')) chk.ability = w.slice(8);
});
watch(() => chk.character_id, () => (what.value = ''));
const target = computed(() => {
    if (!character.value) return chk.target;
    if (chk.skill) return character.value.skills.find((s) => s.name === chk.skill)?.total;
    if (chk.ability) return character.value.abilities.find((a) => a.key === chk.ability)?.check;
    return chk.target;
});
const rollCheck = () => {
    chk.bonus = expand(bonus);
    chk.penalty = expand(penalty);
    chk.post('/dice', { preserveScroll: true, preserveState: true });
};
const clearDice = () => SIZES.forEach((s) => ((bonus[s] = 0), (penalty[s] = 0)));
</script>

<template>
    <Head title="Dice" />
    <LastRoll />
    <h1 class="mb-5 font-mono text-xl font-semibold text-vault-200">Dice roller</h1>
    <div class="grid gap-6 lg:grid-cols-[1fr_380px]">
        <div class="panel p-5">
            <div class="mb-5 flex gap-1 rounded-md border border-vault-700 p-1">
                <button class="flex-1 rounded px-3 py-1.5 text-sm" :class="mode === 'check' ? 'bg-vault-800 text-pip-300' : 'text-vault-400'" @click="mode = 'check'">d100 check</button>
                <button class="flex-1 rounded px-3 py-1.5 text-sm" :class="mode === 'dice' ? 'bg-vault-800 text-pip-300' : 'text-vault-400'" @click="mode = 'dice'">Any dice</button>
            </div>

            <!-- d100 check -->
            <div v-if="mode === 'check'" class="space-y-4">
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="label">Character</label>
                        <select v-model="chk.character_id" class="input">
                            <option :value="null">No character (enter a target)</option>
                            <option v-for="ch in characters" :key="ch.id" :value="ch.id">{{ ch.name }}<template v-if="ch.owner"> ({{ ch.owner }})</template></option>
                        </select>
                    </div>
                    <div v-if="character">
                        <label class="label">Check</label>
                        <select v-model="what" class="input">
                            <option value="">Custom target</option>
                            <optgroup label="Skills">
                                <option v-for="s in character.skills" :key="s.name" :value="'skill:' + s.name">{{ s.name }} ({{ s.total }}%)</option>
                            </optgroup>
                            <optgroup label="Abilities">
                                <option v-for="a in character.abilities" :key="a.key" :value="'ability:' + a.key">{{ a.name }} ({{ a.check }}%)</option>
                            </optgroup>
                        </select>
                    </div>
                </div>
                <div class="grid gap-3 sm:grid-cols-3">
                    <div v-if="!chk.skill && !chk.ability">
                        <label class="label">Target %</label>
                        <input v-model.number="chk.target" type="number" min="0" class="input font-mono" />
                        <p v-if="chk.errors.target" class="error">{{ chk.errors.target }}</p>
                    </div>
                    <div v-if="!character">
                        <label class="label">Luck</label>
                        <input v-model.number="chk.luck" type="number" min="0" max="20" class="input font-mono" />
                    </div>
                    <div>
                        <label class="label">Label</label>
                        <input v-model="chk.label" class="input" placeholder="optional, e.g. Pick the lock" />
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-4 rounded-md border border-vault-700 p-3">
                    <div v-for="(group, name) in { Bonus: bonus, Penalty: penalty }" :key="name">
                        <div class="label" :class="name === 'Bonus' ? 'text-pip-400!' : 'text-danger!'">{{ name }} dice</div>
                        <div class="flex flex-wrap gap-1.5">
                            <span v-for="s in SIZES" :key="s" class="inline-flex">
                                <button
                                    class="rounded border px-2 py-1 font-mono text-xs"
                                    :class="group[s] ? (name === 'Bonus' ? 'border-pip-500 text-pip-300' : 'border-danger text-danger') : 'border-vault-600 text-vault-400'"
                                    :aria-label="`Add a d${s}`"
                                    @click="group[s]++"
                                    @contextmenu.prevent="group[s] && group[s]--"
                                >
                                    d{{ s }}<span v-if="group[s] > 1">×{{ group[s] }}</span>
                                </button>
                                <button v-if="group[s]" class="ml-0.5 rounded border border-vault-600 px-1.5 font-mono text-xs text-vault-400" :aria-label="`Remove a d${s}`" @click="group[s]--">−</button>
                            </span>
                        </div>
                    </div>
                    <div class="col-span-2 flex items-center justify-between text-xs text-vault-500">
                        <span>Tap a die to add it, − to remove one. Same sizes cancel.</span>
                        <button class="text-vault-400 hover:text-pip-300" @click="clearDice">Clear</button>
                    </div>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <label class="flex items-center gap-2 text-sm text-vault-300"><input v-model="chk.private" type="checkbox" class="accent-pip-500" /> Hidden roll</label>
                    <button class="btn-primary px-6" :disabled="chk.processing || target === undefined" @click="rollCheck">
                        Roll under {{ target }}%
                    </button>
                </div>
            </div>

            <!-- any dice -->
            <div v-else class="space-y-4">
                <div class="flex flex-wrap gap-1.5">
                    <button v-for="q in QUICK" :key="q" class="btn-ghost font-mono" @click="rollExpr(q)">{{ q }}</button>
                </div>
                <form class="flex gap-2" @submit.prevent="rollExpr()">
                    <input v-model="expr.expression" class="input font-mono" placeholder="e.g. 2d6+1d4+3" />
                    <button class="btn-primary" :disabled="expr.processing || !expr.expression">Roll</button>
                </form>
                <p v-if="expr.errors.expression" class="error">{{ expr.errors.expression }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="label">For character</label>
                        <select v-model="expr.character_id" class="input">
                            <option :value="null">Nobody in particular</option>
                            <option v-for="ch in characters" :key="ch.id" :value="ch.id">{{ ch.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="label">Label</label>
                        <input v-model="expr.label" class="input" placeholder="optional, e.g. Damage" />
                    </div>
                </div>
                <label class="flex items-center gap-2 text-sm text-vault-300"><input v-model="expr.private" type="checkbox" class="accent-pip-500" /> Hidden roll</label>
            </div>
        </div>
        <RollLog :rolls="rolls" />
    </div>
</template>
