<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';

defineProps({ canRegister: Boolean });
const form = useForm({ email: '', password: '', remember: true });
const submit = () => form.post('/login', { onFinish: () => form.reset('password') });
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
            <label class="label" for="password">Password</label>
            <input id="password" v-model="form.password" type="password" class="input" autocomplete="current-password" required />
        </div>
        <label class="flex items-center gap-2 text-sm text-vault-300">
            <input v-model="form.remember" type="checkbox" class="accent-pip-500" /> Remember me
        </label>
        <button class="btn-primary w-full" :disabled="form.processing">Log in</button>
        <p v-if="canRegister" class="text-center text-sm text-vault-400">
            New to the wasteland? <Link href="/register" class="text-pip-400 hover:underline">Create an account</Link>
        </p>
    </form>
</template>
