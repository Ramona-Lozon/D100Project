<script setup>
import { computed } from 'vue';

const props = defineProps({ current: Number, max: Number });
const pct = computed(() => (props.max ? Math.max(0, Math.min(100, (props.current / props.max) * 100)) : 0));
const color = computed(() => (pct.value <= 0 ? 'bg-danger' : pct.value <= 34 ? 'bg-amber-glow' : 'bg-pip-500'));
</script>

<template>
    <div class="h-1.5 w-full overflow-hidden rounded-full bg-vault-800">
        <div class="h-full rounded-full transition-all" :class="color" :style="{ width: pct + '%' }"></div>
    </div>
</template>
