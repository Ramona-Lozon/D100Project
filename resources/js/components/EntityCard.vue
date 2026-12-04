<script setup>
// A character, NPC, mount, pet, beast or vehicle on the party dashboard and in turn based mode.
import { Link } from '@inertiajs/vue3';
import EffectChips from '@/components/EffectChips.vue';
import HpBar from '@/components/HpBar.vue';
import ItemTip from '@/components/ItemTip.vue';
import { team as teamStyle } from '@/lib/teams';

defineProps({
    c: Object,
    team: String,
    highlighted: Boolean,
    current: Boolean,
    canEditEffects: Boolean,
    showOwner: { type: Boolean, default: true },
});
</script>

<template>
    <div
        class="panel relative border-l-4 p-3 transition"
        :class="[team ? teamStyle(team).border : 'border-l-vault-600', highlighted ? 'ring-2 ring-pip-400' : '', current ? 'shadow-[0_0_18px_rgb(245_176_65/0.35)]' : '', c.active === false ? 'opacity-60' : '']"
    >
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-1.5">
                    <Link :href="`/characters/${c.id}`" class="truncate font-semibold text-vault-200 hover:text-pip-300">{{ c.name }}</Link>
                    <span v-if="c.kind !== 'character'" class="chip text-[10px]">{{ c.kind_label }}</span>
                    <span v-if="current" class="chip border-amber-glow/70 text-[10px] text-amber-glow">TURN</span>
                </div>
                <div class="truncate text-xs text-vault-400">
                    <span v-if="c.phenotype">{{ [c.subtype, c.phenotype].filter(Boolean).join(' ') }}</span>
                    <span v-else-if="c.concept">{{ c.concept }}</span>
                    <span v-if="showOwner && c.owner"> · {{ c.owner }}</span>
                </div>
            </div>
            <slot name="corner" />
        </div>

        <div class="mt-2 flex items-center justify-between font-mono text-[11px] text-vault-400">
            <span>HP {{ c.hp_total }}/{{ c.hp_total_max }}</span>
            <span v-if="c.kind !== 'vehicle'">AP {{ c.ap_max }} · {{ c.rads }} rads</span>
        </div>
        <HpBar class="mt-1" :current="c.hp_total" :max="c.hp_total_max" />
        <details class="mt-1 text-[11px]">
            <summary class="cursor-pointer text-vault-500">Hit locations<span v-if="c.crippled?.length" class="text-danger"> · {{ c.crippled.length }} crippled</span></summary>
            <div class="mt-1 grid grid-cols-2 gap-x-3 gap-y-1">
                <div v-for="l in c.hit_locations" :key="l.key">
                    <div class="flex justify-between" :class="l.current <= 0 ? 'text-danger' : 'text-vault-300'"><span>{{ l.label }}</span><span class="font-mono">{{ l.current }}/{{ l.max }}</span></div>
                    <HpBar :current="l.current" :max="l.max" />
                </div>
            </div>
        </details>

        <EffectChips class="mt-2" :effects="c.effects" :can-edit="canEditEffects" />

        <div v-if="c.weapons?.length" class="mt-2 flex flex-wrap gap-1">
            <span v-for="w in c.weapons" :key="w.id" class="chip text-[10px]">⚔ {{ w.name }} <span class="ml-1 text-vault-500">{{ w.damage_text }}</span><ItemTip :item="w" /></span>
        </div>
        <slot />
        <div v-if="$slots.actions" class="mt-3 flex flex-wrap gap-1.5"><slot name="actions" /></div>
    </div>
</template>
