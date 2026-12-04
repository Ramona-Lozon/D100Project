<script setup>
import { usePage } from '@inertiajs/vue3';
import { ref, watch } from 'vue';

const page = usePage();
const success = ref(null);
const error = ref(null);
let timer;

watch(
    () => page.props.flash,
    (f) => {
        success.value = f?.success || null;
        error.value = f?.error || null;
        clearTimeout(timer);
        if (success.value) timer = setTimeout(() => (success.value = null), 4000);
    },
    { immediate: true, deep: true },
);
// Validation errors from actions without their own form (equipping, turn based mode, transfers) show here too.
watch(
    () => page.props.errors,
    (e) => {
        const messages = Object.values(e || {});
        if (messages.length) error.value = messages.join(' ');
    },
    { deep: true },
);
</script>

<template>
    <div v-if="success || error" class="mb-4 space-y-2">
        <div v-if="success" class="flex items-start justify-between rounded-md border border-pip-500/40 bg-pip-500/10 px-4 py-2 text-sm text-pip-300">
            <span>{{ success }}</span>
            <button class="ml-4 text-pip-400" @click="success = null" aria-label="Dismiss">×</button>
        </div>
        <div v-if="error" class="flex items-start justify-between rounded-md border border-danger/50 bg-danger/10 px-4 py-2 text-sm text-danger">
            <span>{{ error }}</span>
            <button class="ml-4" @click="error = null" aria-label="Dismiss">×</button>
        </div>
    </div>
</template>
