<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import BotGuard from '@/components/BotGuard.vue';
import { guardFields } from '@/lib/botGuard';

const props = defineProps({ guard: Object });
const form = useForm({ email: '', password: '', remember: true, ...guardFields(props.guard) });
const bot = ref(null);
const submit = () => form.post('/login', { onFinish: () => form.reset('password'), onError: () => bot.value?.reset() });
</script>

<template>
    <Head title="Log in" />
    <form class="space-y-4" @submit.prevent="submit">
        <div>
            <label class="label" for="email">Email</label>
            <input id="email" v-model="form.email" type="email" class="input" autocomplete="username" required autofocus />
            <p v-if="form.errors.email" class="error">{{ form.errors.email }}</p>
        </div>
        <div>
            <div class="flex items-baseline justify-between">
                <label class="label" for="password">Password</label>
                <Link href="/forgot-password" class="text-xs text-pip-400 hover:underline">Forgot password?</Link>
            </div>
            <input id="password" v-model="form.password" type="password" class="input" autocomplete="current-password" required />
        </div>
        <label class="flex items-center gap-2 text-sm text-vault-300">
            <input v-model="form.remember" type="checkbox" class="accent-pip-500" /> Remember me
        </label>
        <BotGuard ref="bot" :guard="guard" :form="form" :error="form.errors.form" />
        <button class="btn-primary w-full" :disabled="form.processing">Log in</button>
        <p class="text-center text-sm text-vault-400">
            Got an invite? <Link href="/register" class="text-pip-400 hover:underline">Create an account</Link>
        </p>
    </form>
</template>
