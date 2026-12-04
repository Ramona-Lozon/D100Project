<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';

defineProps({ firstUser: Boolean });
const form = useForm({ name: '', email: '', password: '', password_confirmation: '' });
const submit = () => form.post('/register', { onFinish: () => form.reset('password', 'password_confirmation') });
</script>

<template>
    <Head title="Register" />
    <div v-if="firstUser" class="mb-4 rounded-md border border-amber-glow/40 bg-amber-glow/10 px-3 py-2 text-xs text-amber-glow">
        This is the first account, so it becomes the game master (Overseer). Everyone who signs up after you is a player.
    </div>
    <form class="space-y-4" @submit.prevent="submit">
        <div>
            <label class="label" for="name">Name</label>
            <input id="name" v-model="form.name" class="input" required autofocus />
            <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
        </div>
        <div>
            <label class="label" for="email">Email</label>
            <input id="email" v-model="form.email" type="email" class="input" autocomplete="username" required />
            <p v-if="form.errors.email" class="error">{{ form.errors.email }}</p>
        </div>
        <div>
            <label class="label" for="password">Password</label>
            <input id="password" v-model="form.password" type="password" class="input" autocomplete="new-password" required />
            <p v-if="form.errors.password" class="error">{{ form.errors.password }}</p>
        </div>
        <div>
            <label class="label" for="password_confirmation">Confirm password</label>
            <input id="password_confirmation" v-model="form.password_confirmation" type="password" class="input" autocomplete="new-password" required />
        </div>
        <button class="btn-primary w-full" :disabled="form.processing">Create account</button>
        <p class="text-center text-sm text-vault-400">Already have an account? <Link href="/login" class="text-pip-400 hover:underline">Log in</Link></p>
    </form>
</template>
