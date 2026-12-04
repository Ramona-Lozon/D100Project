<script setup>
import { usePage } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import RollResult from '@/components/RollResult.vue';

// Shows the result of the roll you just made (flashed by the server) in the corner.
const page = usePage();
const roll = ref(null);
let timer;
watch(
    () => page.props.flash?.roll,
    (r) => {
        if (!r) return;
        roll.value = r;
        clearTimeout(timer);
        timer = setTimeout(() => (roll.value = null), 9000);
    },
    { immediate: true },
);
</script>

<template>
    <Transition enter-from-class="translate-y-4 opacity-0" enter-active-class="transition" leave-to-class="opacity-0" leave-active-class="transition">
        <div v-if="roll" class="panel fixed right-4 bottom-4 z-40 w-80 border-pip-500/50 p-4 shadow-2xl">
            <div class="mb-1 flex items-center justify-between">
                <span class="panel-title">{{ roll.label || roll.expression }}</span>
                <button class="text-vault-400" @click="roll = null" aria-label="Dismiss">×</button>
            </div>
            <RollResult :roll="roll" />
        </div>
    </Transition>
</template>
