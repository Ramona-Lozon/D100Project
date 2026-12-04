<script setup>
import { computed } from 'vue';

const props = defineProps({ roll: Object, compact: Boolean });
const d = computed(() => props.roll?.detail || {});
const tone = computed(() => {
    if (props.roll?.type !== 'check') return 'text-pip-300';
    if (d.value.critical) return 'text-amber-glow';
    if (d.value.fumble) return 'text-danger';
    return d.value.success ? 'text-pip-300' : 'text-danger';
});
</script>

<template>
    <div v-if="roll">
        <div class="flex items-baseline gap-3">
            <span class="font-mono text-3xl font-bold" :class="[tone, compact ? 'text-2xl' : '']">{{ roll.total }}</span>
            <span v-if="roll.type === 'check'" class="font-mono text-sm font-semibold" :class="tone">{{ d.outcome }}</span>
        </div>
        <div class="mt-1 space-y-0.5 font-mono text-xs text-vault-400">
            <template v-if="roll.type === 'check'">
                <div>
                    d100 <span class="text-vault-200">{{ d.d100 }}</span>
                    <template v-for="b in d.bonus" :key="'b' + b.die + b.roll"> − {{ b.die }}<span class="text-pip-400">({{ b.roll }})</span></template>
                    <template v-for="p in d.penalty" :key="'p' + p.die + p.roll"> + {{ p.die }}<span class="text-danger">({{ p.roll }})</span></template>
                    = {{ d.result }} vs <span class="text-vault-200">{{ d.target }}%</span>
                </div>
                <div>crit ≤ {{ d.luck }} · fumble ≥ {{ 101 - d.luck }}</div>
            </template>
            <template v-else>
                <div>
                    <template v-for="(g, i) in d.groups" :key="i">
                        {{ i > 0 || g.sign < 0 ? (g.sign < 0 ? ' − ' : ' + ') : '' }}{{ g.dice }}[{{ g.rolls.join(', ') }}]
                    </template>
                    <template v-if="d.modifier"> {{ d.modifier > 0 ? '+' : '−' }} {{ Math.abs(d.modifier) }}</template>
                </div>
            </template>
        </div>
    </div>
</template>
