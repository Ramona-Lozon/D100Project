<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import BotGuard from '@/components/BotGuard.vue';
import { guardFields } from '@/lib/botGuard';
import PasswordHint from '@/components/PasswordHint.vue';

const props = defineProps({ firstUser: Boolean, setupOpen: Boolean, code: String, guard: Object });
const form = useForm({ name: '', email: '', password: '', password_confirmation: '', code: props.code || '', ...guardFields(props.guard) });
const bot = ref(null);
const submit = () => form.post('/register', { onFinish: () => form.reset('password', 'password_confirmation'), onError: () => bot.value?.reset() });
</script>

<template>
    <Head title="Register" />
    <div v-if="firstUser && !setupOpen" class="space-y-2 text-sm text-vault-300">
        <p class="font-semibold text-amber-glow">This game manager hasn't been set up yet.</p>
        <p>The first account is the Overseer's. To create it, set <code class="font-mono text-pip-300">D100_SETUP_CODE</code> in the server's <code class="font-mono">.env</code> and come back, or run <code class="font-mono text-pip-300">php artisan d100:overseer</code>.</p>
    </div>
    <form v-else class="space-y-4" @submit.prevent="submit">
        <div v-if="firstUser" class="rounded-md border border-amber-glow/40 bg-amber-glow/10 px-3 py-2 text-xs text-amber-glow">
            This is the first account, so it becomes the Overseer (game master). Enter the setup code from the server's .env.
        </div>
        <div>
            <label class="label" for="code">{{ firstUser ? 'Setup code' : 'Invite code' }}</label>
            <input id="code" v-model="form.code" class="input font-mono uppercase" autocomplete="off" required :autofocus="!form.code" placeholder="XXXX-XXXX-XXXX" />
            <p v-if="form.errors.code" class="error">{{ form.errors.code }}</p>
            <p v-else-if="!firstUser" class="mt-1 text-xs text-vault-500">Accounts are invite-only. Ask the Overseer for an invite link.</p>
        </div>
        <div>
            <label class="label" for="name">Name</label>
            <input id="name" v-model="form.name" class="input" required :autofocus="!!form.code" />
            <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
        </div>
        <div>
            <label class="label" for="email">Email</label>
            <input id="email" v-model="form.email" type="email" class="input" autocomplete="username" required />
            <p v-if="form.errors.email" class="error">{{ form.errors.email }}</p>
        </div>
        <div>
            <label class="label" for="password">Password</label>
            <input id="password" v-model="form.password" type="password" class="input" autocomplete="new-password" required minlength="12" />
            <p v-if="form.errors.password" class="error">{{ form.errors.password }}</p>
            <PasswordHint v-else :password="form.password" />
        </div>
        <div>
            <label class="label" for="password_confirmation">Confirm password</label>
            <input id="password_confirmation" v-model="form.password_confirmation" type="password" class="input" autocomplete="new-password" required />
        </div>
        <BotGuard ref="bot" :guard="guard" :form="form" :error="form.errors.form" />
        <button class="btn-primary w-full" :disabled="form.processing">Create account</button>
        <p class="text-center text-sm text-vault-400">Already have an account? <Link href="/login" class="text-pip-400 hover:underline">Log in</Link></p>
    </form>
</template>
