<script setup>
import { router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import Modal from '@/components/Modal.vue';

// Roll a d100 check with bonus/penalty dice. `check` = { label, target, characterId, skill?, ability? }
const props = defineProps({ check: Object });
const emit = defineEmits(['close']);

const SIZES = [4, 6, 8, 10, 12];
const bonus = reactive(Object.fromEntries(SIZES.map((s) => [s, 0])));
const penalty = reactive(Object.fromEntries(SIZES.map((s) => [s, 0])));
const isPrivate = ref(false);
const busy = ref(false);
const expand = (counts) => Object.entries(counts).flatMap(([s, n]) => Array(n).fill(Number(s)));
const summary = computed(() => {
    const b = expand(bonus).map((s) => '−d' + s);
    const p = expand(penalty).map((s) => '+d' + s);
    return ['d100', ...b, ...p].join(' ');
});

const roll = () => {
    busy.value = true;
    router.post(
        '/dice',
        {
            type: 'check',
            character_id: props.check.characterId,
            skill: props.check.skill,
            ability: props.check.ability,
            target: props.check.target,
            label: props.check.label,
            bonus: expand(bonus),
            penalty: expand(penalty),
            private: isPrivate.value,
        },
        { preserveScroll: true, onFinish: () => ((busy.value = false), emit('close')) },
    );
};
</script>

<template>
    <Modal :title="check.label" @close="emit('close')">
        <p class="mb-4 text-sm text-vault-300">
            Roll under <b class="font-mono text-pip-300">{{ check.target }}%</b>. Bonus dice subtract from the d100, penalty dice add to it, and same-size
            dice cancel out.
        </p>
        <p v-if="check.always" class="mb-4 text-xs" :class="check.always > 0 ? 'text-pip-400' : 'text-danger'">
            Always applies: a 1d{{ Math.abs(check.always) }} {{ check.always > 0 ? 'bonus' : 'penalty' }} die from your phenotype or feature. It's added for
            you; only add extra dice below.
        </p>
        <div class="grid grid-cols-2 gap-4">
            <div v-for="(group, name) in { Bonus: bonus, Penalty: penalty }" :key="name">
                <div class="label" :class="name === 'Bonus' ? 'text-pip-400!' : 'text-danger!'">{{ name }} dice</div>
                <div v-for="s in SIZES" :key="s" class="mb-1 flex items-center justify-between text-sm">
                    <span class="font-mono text-vault-300">d{{ s }}</span>
                    <span class="flex items-center gap-1.5">
                        <button class="btn-ghost h-6 w-6 p-0" :disabled="!group[s]" @click="group[s]--">−</button>
                        <span class="w-4 text-center font-mono">{{ group[s] }}</span>
                        <button class="btn-ghost h-6 w-6 p-0" @click="group[s]++">+</button>
                    </span>
                </div>
            </div>
        </div>
        <div class="mt-4 font-mono text-xs text-vault-400">{{ summary }}</div>
        <div class="mt-4 flex items-center justify-between">
            <label class="flex items-center gap-2 text-sm text-vault-300"><input v-model="isPrivate" type="checkbox" class="accent-pip-500" /> Hidden roll (GM sees it)</label>
            <button class="btn-primary" :disabled="busy" @click="roll">Roll</button>
        </div>
    </Modal>
</template>
