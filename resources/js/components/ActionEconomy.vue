<script setup>
// Bonus actions and reactions for one combatant this round. The Overseer can change how many they get.
import { router } from '@inertiajs/vue3';
import Tip from '@/components/Tip.vue';

const props = defineProps({ c: Object, canUse: Boolean, isOverseer: Boolean });
const opts = { preserveScroll: true, preserveState: true };
const useBonus = () => router.post(`/combatants/${props.c.id}/bonus`, {}, opts);
const set = (data) => router.patch(`/combatants/${props.c.id}`, data, opts);
const pips = (total, used) => Array.from({ length: total }, (_, i) => i < used);
const inHand = (t) => {
    if (!t) return '';
    const main = t.hands.main;
    const natural = (t.hands.natural || []).map((n) => `${n} (natural)`);
    if (main?.held === 'both') return [`${main.name} (both hands)`, ...natural].join(' · ');
    return [main?.name, t.hands.off ? `${t.hands.off.name} (off hand)` : null, ...natural].filter(Boolean).join(' · ');
};
</script>

<template>
    <div v-if="c.turn" class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-vault-400">
        <span v-if="c.turn.downed" class="chip border-danger/70 text-[10px] font-semibold text-danger">DOWNED</span>
        <span class="font-mono" :class="c.turn.ap_left ? 'text-amber-glow' : 'text-vault-500'">AP {{ c.turn.ap_left }}/{{ c.turn.ap_max }}</span>
        <span v-if="c.turn.held_ap !== null" class="font-mono text-amber-glow">holding {{ c.turn.held_ap }} AP</span>
        <span v-if="c.turn.stance !== 'standing'" class="capitalize">{{ c.turn.stance }}</span>
        <span v-if="c.turn.cover">{{ c.turn.cover === 'half' ? '½' : '¾' }} cover</span>
        <span class="truncate">✋ {{ inHand(c.turn) || 'empty hands' }}</span>
    </div>
    <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 font-mono text-[11px] text-vault-400" @click.stop>
        <span class="flex items-center gap-1">
            Bonus
            <span v-for="(spent, i) in pips(c.bonus_actions, c.bonus_used)" :key="'b' + i" class="h-2.5 w-2.5 border border-pip-500" :class="spent ? '' : 'bg-pip-500'"></span>
            <button v-if="canUse && c.bonus_used < c.bonus_actions" class="btn-ghost px-1.5 py-0 text-[10px]" @click="useBonus">use</button>
            <template v-if="isOverseer">
                <button class="px-1 hover:text-pip-300" aria-label="One less bonus action" @click="set({ bonus_actions: Math.max(0, c.bonus_actions - 1) })">−</button>
                <button class="px-1 hover:text-pip-300" aria-label="One more bonus action" @click="set({ bonus_actions: c.bonus_actions + 1 })">+</button>
            </template>
        </span>
        <span class="flex items-center gap-1">
            Reaction
            <span v-for="(spent, i) in pips(c.reactions, c.reactions_used)" :key="'r' + i" class="h-2.5 w-2.5 border border-amber-glow" :class="spent ? '' : 'bg-amber-glow'"></span>
            <template v-if="isOverseer">
                <button class="px-1 hover:text-pip-300" aria-label="One less reaction" @click="set({ reactions: Math.max(0, c.reactions - 1) })">−</button>
                <button class="px-1 hover:text-pip-300" aria-label="One more reaction" @click="set({ reactions: c.reactions + 1 })">+</button>
            </template>
            <Tip title="Bonus actions and reactions" text="Everyone gets 1 bonus action and 1 reaction per round unless their abilities say otherwise. Reactions are for attacks of opportunity and the like; defense dice don't use one. Filled squares are still available; they refill at the start of each round." />
        </span>
    </div>
</template>
