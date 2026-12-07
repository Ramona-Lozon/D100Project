<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import PasswordHint from '@/components/PasswordHint.vue';

const props = defineProps({ token: String, email: String });
const form = useForm({ token: props.token, email: props.email, password: '', password_confirmation: '' });
const submit = () => form.post('/reset-password', { onFinish: () => form.reset('password', 'password_confirmation') });
</script>

<template>
    <Head title="Choose a new password" />
    <form class="space-y-4" @submit.prevent="submit">
        <div>
            <label class="label" for="email">Email</label>
            <input id="email" v-model="form.email" type="email" class="input" autocomplete="username" required />
            <p v-if="form.errors.email" class="error">{{ form.errors.email }}</p>
        </div>
        <div>
            <label class="label" for="password">New password</label>
            <input id="password" v-model="form.password" type="password" class="input" autocomplete="new-password" required minlength="12" autofocus />
            <p v-if="form.errors.password" class="error">{{ form.errors.password }}</p>
            <PasswordHint v-else :password="form.password" />
        </div>
        <div>
            <label class="label" for="password_confirmation">Confirm new password</label>
            <input id="password_confirmation" v-model="form.password_confirmation" type="password" class="input" autocomplete="new-password" required />
        </div>
        <button class="btn-primary w-full" :disabled="form.processing">Save new password</button>
    </form>
</template>
