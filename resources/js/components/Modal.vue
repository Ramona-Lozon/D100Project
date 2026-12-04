<script setup>
import { onBeforeUnmount, onMounted } from 'vue';

defineProps({ title: String, wide: Boolean });
const emit = defineEmits(['close']);
const onKey = (e) => e.key === 'Escape' && emit('close');
onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <Teleport to="body">
        <div class="fixed inset-0 z-50 grid place-items-center bg-black/70 p-4" @mousedown.self="emit('close')">
            <div class="panel max-h-[90vh] w-full overflow-y-auto p-5" :class="wide ? 'max-w-3xl' : 'max-w-md'" role="dialog" :aria-label="title">
                <div class="mb-4 flex items-center justify-between">
                    <h2 class="panel-title">{{ title }}</h2>
                    <button class="text-vault-400 hover:text-pip-300" @click="emit('close')" aria-label="Close">×</button>
                </div>
                <slot />
            </div>
        </div>
    </Teleport>
</template>
