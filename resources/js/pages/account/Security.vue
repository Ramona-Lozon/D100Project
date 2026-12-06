<script setup>
// Two-factor authentication: scan a QR code with an authenticator app, confirm a code, save recovery codes.
import { Head, router, useForm } from '@inertiajs/vue3';
import QRCode from 'qrcode';
import { copyText } from '@/lib/clipboard';
import { ref, watch } from 'vue';

const props = defineProps({ enabled: Boolean, required: Boolean, recoveryLeft: Number, setup: Object, recoveryCodes: Array });
const qr = ref('');
watch(
    () => props.setup?.uri,
    async (uri) => (qr.value = uri ? await QRCode.toDataURL(uri, { margin: 1, width: 220, color: { dark: '#0b0f0c', light: '#e8f5ec' } }) : ''),
    { immediate: true },
);
const start = () => router.post('/account/security/two-factor', {}, { preserveScroll: true });
const confirm = useForm({ code: '' });
const sendConfirm = () => confirm.post('/account/security/two-factor/confirm', { preserveScroll: true, onFinish: () => confirm.reset() });
const regen = useForm({ password: '' });
const sendRegen = () => regen.post('/account/security/recovery-codes', { preserveScroll: true, onFinish: () => regen.reset() });
const off = useForm({ password: '' });
const sendOff = () => off.delete('/account/security/two-factor', { preserveScroll: true, onFinish: () => off.reset() });
const copied = ref(false);
const copyCodes = async () => (copied.value = await copyText(props.recoveryCodes.join('\n')));
</script>

<template>
    <Head title="Account security" />
    <h1 class="mb-1 font-mono text-xl font-semibold text-vault-200">Account security</h1>
    <p class="mb-5 text-sm text-vault-400">Two-factor authentication asks for a code from your phone as well as your password when you log in.</p>

    <section class="panel max-w-2xl space-y-4 p-5 text-sm">
        <div class="flex flex-wrap items-center gap-3">
            <h2 class="panel-title">Two-factor authentication</h2>
            <span class="chip" :class="enabled ? 'border-pip-500/70 text-pip-300' : 'border-danger/60 text-danger'">{{ enabled ? 'On' : 'Off' }}</span>
            <span v-if="required" class="text-xs text-amber-glow">Required for Overseer accounts</span>
        </div>

        <!-- recovery codes, shown once -->
        <div v-if="recoveryCodes?.length" class="space-y-2 border border-amber-glow/50 p-3">
            <p class="font-semibold text-amber-glow">Save these recovery codes now. They won't be shown again.</p>
            <p class="text-xs text-vault-400">Each works once, if you lose your phone. Keep them in a password manager or print them.</p>
            <ul class="grid grid-cols-2 gap-1 font-mono text-pip-300">
                <li v-for="c in recoveryCodes" :key="c">{{ c }}</li>
            </ul>
            <button class="btn-ghost px-2 py-1 text-xs" @click="copyCodes">{{ copied ? 'Copied' : 'Copy codes' }}</button>
        </div>

        <!-- off, not started -->
        <div v-if="!enabled && !setup" class="space-y-3">
            <p class="text-vault-300">You'll need an authenticator app on your phone, such as Google Authenticator, Microsoft Authenticator, Authy, 1Password or Bitwarden.</p>
            <button class="btn-primary" @click="start">Set up two-factor</button>
        </div>

        <!-- setting up -->
        <div v-if="!enabled && setup" class="grid gap-4 sm:grid-cols-[auto_1fr]">
            <!-- lifted above the CRT scanlines so phone cameras can read it -->
            <img v-if="qr" :src="qr" alt="QR code to scan with your authenticator app" class="relative z-[10000] h-[220px] w-[220px] border border-vault-700" />
            <div class="space-y-3">
                <ol class="list-inside list-decimal space-y-1 text-vault-300">
                    <li>In your authenticator app, add an account and scan this QR code.</li>
                    <li>Can't scan? Enter this key instead: <code class="font-mono break-all text-pip-300 select-all">{{ setup.secret }}</code></li>
                    <li>Type the 6-digit code the app shows.</li>
                </ol>
                <form class="flex gap-2" @submit.prevent="sendConfirm">
                    <input v-model="confirm.code" class="input w-40 text-center font-mono text-xl tracking-[0.3em]" inputmode="numeric" autocomplete="one-time-code" maxlength="7" aria-label="6-digit code" required />
                    <button class="btn-primary" :disabled="confirm.processing">Turn on</button>
                </form>
                <p v-if="confirm.errors.code" class="error">{{ confirm.errors.code }}</p>
            </div>
        </div>

        <!-- on -->
        <div v-if="enabled" class="space-y-4">
            <p class="text-vault-300">You'll be asked for a code each time you log in. Recovery codes left: <b class="font-mono">{{ recoveryLeft }}</b> of 8.</p>
            <form class="flex flex-wrap items-end gap-2" @submit.prevent="sendRegen">
                <div>
                    <label class="label" for="regen-password">Password</label>
                    <input id="regen-password" v-model="regen.password" type="password" class="input w-56" autocomplete="current-password" required />
                </div>
                <button class="btn-ghost" :disabled="regen.processing">Make new recovery codes</button>
                <p v-if="regen.errors.password" class="error w-full">{{ regen.errors.password }}</p>
            </form>
            <form v-if="!required" class="flex flex-wrap items-end gap-2" @submit.prevent="sendOff">
                <div>
                    <label class="label" for="off-password">Password</label>
                    <input id="off-password" v-model="off.password" type="password" class="input w-56" autocomplete="current-password" required />
                </div>
                <button class="btn-danger" :disabled="off.processing">Turn two-factor off</button>
                <p v-if="off.errors.password" class="error w-full">{{ off.errors.password }}</p>
            </form>
        </div>
    </section>
</template>
