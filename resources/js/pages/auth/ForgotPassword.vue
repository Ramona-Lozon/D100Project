<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import BotGuard from '@/components/BotGuard.vue';
import { guardFields } from '@/lib/botGuard';

const props = defineProps({ guard: Object });
const form = useForm({ email: '', ...guardFields(props.guard) });
const bot = ref(null);
const submit = () => form.post('/forgot-password', { onError: () => bot.value?.reset(), onSuccess: () => bot.value?.reset() });
</script>

<template>
    <Head title="Forgot password" />
    <form class="space-y-4" @submit.prevent="submit">
        <p class="text-sm text-vault-300">Enter your account's email and we'll send a link to choose a new password.</p>
        <div>
            <label class="label" for="email">Email</label>
            <input id="email" v-model="form.email" type="email" class="input" autocomplete="username" required autofocus />
            <p v-if="form.errors.email" class="error">{{ form.errors.email }}</p>
        </div>
        <BotGuard ref="bot" :guard="guard" :form="form" :error="form.errors.form" />
        <button class="btn-primary w-full" :disabled="form.processing">Send reset link</button>
        <p class="text-center text-sm text-vault-400"><Link href="/login" class="text-pip-400 hover:underline">Back to log in</Link></p>
    </form>
</template>
