<script setup>
// One perk as an expandable bullet: name, tree and level; tap to read the full description and requirements.
// The heart favourites it; the slot holds an action (Add / Remove).
defineProps({ perk: Object, favourite: Boolean, canFavourite: Boolean, muted: Boolean });
const emit = defineEmits(['favourite']);
const requirements = (p) => [p.ability_requirement, p.skill_requirement, p.misc_requirement].filter(Boolean);
</script>

<template>
    <li class="border-b border-vault-800 last:border-0">
        <details class="group">
            <summary class="flex cursor-pointer list-none items-start gap-2 py-2 [&::-webkit-details-marker]:hidden">
                <span class="mt-0.5 font-mono text-xs text-pip-500 transition-transform group-open:rotate-90" aria-hidden="true">▸</span>
                <span class="min-w-0 flex-1">
                    <span class="font-semibold" :class="muted ? 'text-vault-400' : 'text-vault-200'">{{ perk.name }}</span>
                    <span class="block text-xs text-vault-500 sm:ml-1 sm:inline">{{ [perk.tree, `level ${perk.level}`].filter(Boolean).join(' · ') }}</span>
                </span>
                <button
                    v-if="canFavourite || favourite"
                    type="button"
                    class="shrink-0 px-1 text-base leading-none"
                    :class="favourite ? 'text-danger' : 'text-vault-600 hover:text-danger'"
                    :disabled="!canFavourite"
                    :aria-label="favourite ? `Unfavourite ${perk.name}` : `Favourite ${perk.name}`"
                    :aria-pressed="favourite"
                    :title="favourite ? 'Favourite (tap to remove)' : 'Favourite'"
                    @click.prevent.stop="emit('favourite', perk)"
                >{{ favourite ? '♥' : '♡' }}</button>
                <span class="shrink-0" @click.stop><slot /></span>
            </summary>
            <div class="pb-3 pl-5 text-sm">
                <p class="whitespace-pre-line text-vault-300">{{ perk.description || 'No description.' }}</p>
                <p v-if="requirements(perk).length" class="mt-2 text-xs text-vault-500">Requires: {{ requirements(perk).join(' · ') }}</p>
                <slot name="details" />
            </div>
        </details>
    </li>
</template>
