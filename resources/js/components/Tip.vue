<script setup>
// A tooltip that works everywhere: hover shows it on desktop, tapping the ⓘ button opens it as a pop up (mobile).
import { ref } from 'vue';
import Modal from '@/components/Modal.vue';

defineProps({ text: String, title: { type: String, default: 'Details' } });
const open = ref(false);
</script>

<template>
    <span class="inline-flex align-middle">
        <button
            type="button"
            class="ml-1 grid h-4 w-4 shrink-0 place-items-center rounded-full border border-vault-500 font-mono text-[9px] leading-none text-vault-400 hover:border-pip-400 hover:text-pip-300"
            :title="text"
            :aria-label="`About ${title}`"
            @click.stop.prevent="open = true"
        >i</button>
        <Modal v-if="open" :title="title" @close="open = false">
            <slot><p class="text-sm whitespace-pre-line text-vault-300">{{ text }}</p></slot>
        </Modal>
    </span>
</template>
