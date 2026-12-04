<script setup>
// Damage, heal or radiation for one character. Amount can be a number or dice (2d6+1).
import { useForm } from '@inertiajs/vue3';
import Modal from '@/components/Modal.vue';

const props = defineProps({ character: Object, type: { type: String, default: 'damage' } });
const emit = defineEmits(['close']);
const form = useForm({ type: props.type, amount: '', location: props.character.hit_locations?.[1]?.key || props.character.hit_locations?.[0]?.key || 'all', soak: true });
const save = () => form.post(`/characters/${props.character.id}/adjust`, { preserveScroll: true, onSuccess: () => emit('close') });
</script>

<template>
    <Modal :title="`Adjust ${character.name}`" @close="emit('close')">
        <div class="space-y-3">
            <div class="grid grid-cols-4 gap-1">
                <button
                    v-for="t in [{ k: 'damage', l: 'Damage' }, { k: 'heal', l: 'Heal' }, { k: 'rads', l: '+ Rads' }, { k: 'remove_rads', l: '− Rads' }]"
                    :key="t.k"
                    class="btn-ghost px-1 text-xs"
                    :class="form.type === t.k ? 'border-pip-500! text-pip-300!' : ''"
                    @click="form.type = t.k"
                >{{ t.l }}</button>
            </div>
            <div>
                <label class="label">Amount (number or dice, e.g. 2d6+1)</label>
                <input v-model="form.amount" class="input font-mono" autofocus @keyup.enter="save" />
                <p v-if="form.errors.amount" class="error">{{ form.errors.amount }}</p>
            </div>
            <div v-if="form.type === 'damage' || form.type === 'heal'">
                <label class="label">Hit location</label>
                <select v-model="form.location" class="input">
                    <option v-for="l in character.hit_locations" :key="l.key" :value="l.key">{{ l.label }} ({{ l.current }}/{{ l.max }})</option>
                    <option value="all">Every location (area damage / stimpak)</option>
                </select>
                <p v-if="form.errors.location" class="error">{{ form.errors.location }}</p>
            </div>
            <label v-if="form.type === 'damage'" class="flex items-center gap-2 text-sm text-vault-300">
                <input v-model="form.soak" type="checkbox" class="accent-pip-500" /> Worn armour soaks damage
            </label>
            <div class="flex justify-end"><button class="btn-primary" :disabled="!form.amount || form.processing" @click="save">Apply</button></div>
        </div>
    </Modal>
</template>
