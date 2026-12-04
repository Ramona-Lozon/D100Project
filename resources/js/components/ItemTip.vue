<script setup>
import { computed } from 'vue';
import Tip from '@/components/Tip.vue';
import { titleCase } from '@/lib/teams';

const props = defineProps({ item: Object });
const text = computed(() =>
    Object.entries(props.item.details || {})
        .map(([k, v]) => `${titleCase(k)}: ${v}`)
        .concat(props.item.notes ? [`Notes: ${props.item.notes}`] : [])
        .join('\n'),
);
</script>

<template>
    <Tip v-if="text" :text="text" :title="item.name" />
</template>
