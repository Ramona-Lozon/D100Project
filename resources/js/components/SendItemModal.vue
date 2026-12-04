<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import Modal from '@/components/Modal.vue';

const props = defineProps({ item: Object, recipients: Array });
const emit = defineEmits(['close']);
const form = useForm({ to_character_id: null, quantity: 1, message: '' });
const target = computed(() => props.recipients.find((r) => r.id === form.to_character_id));
const direct = computed(() => target.value?.direct);
const send = () => form.post(`/character-items/${props.item.id}/send`, { preserveScroll: true, onSuccess: () => emit('close') });
</script>

<template>
    <Modal :title="`Send ${item.name}`" @close="emit('close')">
        <div class="space-y-3">
            <div>
                <label class="label">To</label>
                <select v-model="form.to_character_id" class="input">
                    <option :value="null" disabled>Choose a character</option>
                    <option v-for="r in recipients" :key="r.id" :value="r.id">{{ r.name }} ({{ r.kind === 'vehicle' ? 'vehicle' : r.owner }})</option>
                </select>
                <p v-if="form.errors.to_character_id" class="error">{{ form.errors.to_character_id }}</p>
            </div>
            <div>
                <label class="label">Quantity (you have {{ item.quantity }})</label>
                <input v-model.number="form.quantity" type="number" min="1" :max="item.quantity" class="input" />
                <p v-if="form.errors.quantity" class="error">{{ form.errors.quantity }}</p>
            </div>
            <div>
                <label class="label">Message</label>
                <input v-model="form.message" class="input" placeholder="optional" maxlength="255" />
            </div>
            <p v-if="direct" class="text-xs text-vault-500">You control {{ target.name }}, so the item moves straight away.</p>
            <p v-else class="text-xs text-vault-500">The item leaves your inventory now and arrives when they accept it. If they decline, it comes back.</p>
            <div class="flex justify-end"><button class="btn-primary" :disabled="!form.to_character_id || form.processing" @click="send">Send</button></div>
        </div>
    </Modal>
</template>
