<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const recovery = ref(false);
const form = useForm({ code: '', recovery_code: '' });
const submit = () => form.post('/two-factor-challenge', { onFinish: () => form.reset() });
</script>

<template>
    <Head title="Two-factor check" />
    <form class="space-y-4" @submit.prevent="submit">
        <template v-if="!recovery">
            <p class="text-sm text-vault-300">Enter the 6-digit code from your authenticator app.</p>
            <div>
                <label class="label" for="code">Code</label>
                <input id="code" v-model="form.code" class="input text-center font-mono text-2xl tracking-[0.4em]" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus />
                <p v-if="form.errors.code" class="error">{{ form.errors.code }}</p>
            </div>
        </template>
        <template v-else>
            <p class="text-sm text-vault-300">Enter one of the recovery codes you saved when you turned two-factor on. Each one works once.</p>
            <div>
                <label class="label" for="recovery_code">Recovery code</label>
                <input id="recovery_code" v-model="form.recovery_code" class="input font-mono" autocomplete="off" required autofocus />
                <p v-if="form.errors.recovery_code" class="error">{{ form.errors.recovery_code }}</p>
            </div>
        </template>
        <button class="btn-primary w-full" :disabled="form.processing">Continue</button>
        <button type="button" class="w-full text-center text-xs text-pip-400 hover:underline" @click="recovery = !recovery; form.clearErrors()">
            {{ recovery ? 'Use an authenticator code' : 'Lost your phone? Use a recovery code' }}
        </button>
        <p class="text-center text-sm text-vault-400"><Link href="/login" class="text-pip-400 hover:underline">Back to log in</Link></p>
    </form>
</template>
