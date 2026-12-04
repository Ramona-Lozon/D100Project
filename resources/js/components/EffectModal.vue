<script setup>
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import EffectForm from '@/components/EffectForm.vue';
import Modal from '@/components/Modal.vue';

const props = defineProps({ character: Object, conditions: Array });
const emit = defineEmits(['close']);
const busy = ref(false);
const errors = ref({});
const submit = (data) => {
    busy.value = true;
    router.post(`/characters/${props.character.id}/effects`, data, {
        preserveScroll: true,
        onError: (e) => (errors.value = e),
        onSuccess: () => emit('close'),
        onFinish: () => (busy.value = false),
    });
};
</script>

<template>
    <Modal :title="`Status effect on ${character.name}`" @close="emit('close')">
        <EffectForm :conditions="conditions" :locations="character.hit_locations" :busy="busy" :errors="errors" @submit="submit" />
    </Modal>
</template>
