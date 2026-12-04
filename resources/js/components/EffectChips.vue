<script setup>
import { router } from '@inertiajs/vue3';
import Tip from '@/components/Tip.vue';

defineProps({ effects: Array, canEdit: Boolean, compact: Boolean });
const opts = { preserveScroll: true, preserveState: true };
const tick = (e) => router.patch(`/effects/${e.id}`, { die_value: e.die_value - 1 }, opts);
const remove = (e) => router.delete(`/effects/${e.id}`, opts);
const tipText = (e) =>
    [e.description, e.notes, e.die_size ? `Status die d${e.die_size}, now ${e.die_value}. Drops by 1 at the ${e.ticks} of the turn.` : null]
        .filter(Boolean)
        .join('\n\n') || e.name;
</script>

<template>
    <div v-if="effects?.length" class="flex flex-wrap gap-1">
        <span
            v-for="e in effects"
            :key="e.id"
            class="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 font-mono text-[11px]"
            :class="e.positive ? 'border-pip-500/60 text-pip-300' : 'border-danger/60 text-danger'"
        >
            {{ e.name }}<span v-if="e.die_size" class="text-vault-300">· {{ e.die_value }}/d{{ e.die_size }}</span>
            <Tip :text="tipText(e)" :title="e.name" />
            <template v-if="canEdit && !compact">
                <button v-if="e.die_size" class="px-0.5 text-vault-400 hover:text-pip-300" :aria-label="`Lower ${e.name} die`" @click="tick(e)">−1</button>
                <button class="px-0.5 text-vault-400 hover:text-danger" :aria-label="`Remove ${e.name}`" @click="remove(e)">✕</button>
            </template>
        </span>
    </div>
</template>
