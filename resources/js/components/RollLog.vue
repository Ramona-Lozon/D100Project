<script setup>
import RollResult from '@/components/RollResult.vue';

defineProps({ rolls: Array, title: { type: String, default: 'Roll log' } });
const time = (iso) => (iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '');
</script>

<template>
    <div class="panel p-4">
        <div class="mb-3 flex items-center justify-between">
            <h2 class="panel-title">{{ title }}</h2>
            <span class="flex items-center gap-1.5 font-mono text-[10px] text-vault-500"><span class="h-1.5 w-1.5 animate-pulse rounded-full bg-pip-500"></span>live</span>
        </div>
        <p v-if="!rolls?.length" class="text-sm text-vault-500">No rolls yet.</p>
        <ul class="divide-y divide-vault-800">
            <li v-for="r in rolls" :key="r.id" class="py-2.5">
                <div class="mb-1 flex flex-wrap items-center gap-x-2 text-xs text-vault-400">
                    <span class="font-medium text-vault-200">{{ r.character || r.user }}</span>
                    <span v-if="r.character" class="text-vault-500">({{ r.user }})</span>
                    <span v-if="r.label" class="chip">{{ r.label }}</span>
                    <span v-else-if="r.expression" class="chip">{{ r.expression }}</span>
                    <span v-if="r.is_private" class="chip border-amber-glow/50 text-amber-glow">hidden</span>
                    <span class="ml-auto font-mono text-vault-500">{{ time(r.created_at) }}</span>
                </div>
                <RollResult :roll="r" compact />
            </li>
        </ul>
    </div>
</template>
