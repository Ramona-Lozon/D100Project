<script setup>
import { Link } from '@inertiajs/vue3';
import HpBar from '@/components/HpBar.vue';

defineProps({ c: Object, showOwner: Boolean });
</script>

<template>
    <Link :href="`/characters/${c.id}`" class="panel block p-4 transition hover:border-pip-500/60">
        <div class="flex items-start justify-between gap-2">
            <div>
                <div class="font-semibold text-vault-200">{{ c.name }}</div>
                <div class="text-xs text-vault-400">
                    {{ [c.subtype, c.phenotype].filter(Boolean).join(' ') }}<span v-if="c.origin"> · {{ c.origin }}</span>
                </div>
            </div>
            <span class="chip">LVL {{ c.level }}</span>
        </div>
        <div class="mt-3 flex items-center justify-between font-mono text-[11px] text-vault-400">
            <span>HP {{ c.hp_total }}/{{ c.hp_total_max }}</span>
            <span>{{ c.caps }} caps</span>
        </div>
        <HpBar class="mt-1" :current="c.hp_total" :max="c.hp_total_max" />
        <div v-if="c.crippled?.length" class="mt-2 text-xs text-danger">Crippled: {{ c.crippled.join(', ').replaceAll('_', ' ') }}</div>
        <div v-if="showOwner" class="mt-2 text-xs text-vault-500">Played by {{ c.owner }}</div>
    </Link>
</template>
