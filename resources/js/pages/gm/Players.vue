<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import CharacterCard from '@/components/CharacterCard.vue';
import { copyText } from '@/lib/clipboard';

defineProps({ users: Array, invites: Array });
const page = usePage();
const me = page.props.auth.user;

// ---------- invites ----------
const inviteForm = useForm({ note: '', email: '' });
const makeInvite = () => inviteForm.post('/invites', { preserveScroll: true, onSuccess: () => inviteForm.reset() });
const fresh = computed(() => page.props.flash?.invite);
const copied = ref(false);
const copy = async (text) => {
    copied.value = await copyText(text);
    setTimeout(() => (copied.value = false), 2000);
};
const revoke = (i) => confirm('Revoke this invite? Its link stops working.') && router.delete(`/invites/${i.id}`, { preserveScroll: true });
const statusClass = { open: 'border-pip-500/70 text-pip-300', used: '', expired: 'text-vault-500', revoked: 'text-danger border-danger/50' };
const setRole = (u, role) => router.patch(`/players/${u.id}`, { role }, { preserveScroll: true });
</script>

<template>
    <Head title="Players" />
    <h1 class="mb-1 font-mono text-xl font-semibold text-vault-200">Players</h1>
    <p class="mb-5 text-sm text-vault-400">Everyone with an account. Game masters can see and edit every character.</p>

    <section class="panel mb-6 space-y-3 p-4 text-sm">
        <h2 class="panel-title">Invites</h2>
        <p class="text-xs text-vault-400">Accounts are invite-only. Each invite link works once and expires after a week. Lock one to an email to make sure only that person can use it.</p>
        <form class="flex flex-wrap items-end gap-2" @submit.prevent="makeInvite">
            <div>
                <label class="label" for="inv-note">For (note)</label>
                <input id="inv-note" v-model="inviteForm.note" class="input w-44" placeholder="e.g. Sam" />
            </div>
            <div>
                <label class="label" for="inv-email">Email (optional)</label>
                <input id="inv-email" v-model="inviteForm.email" type="email" class="input w-56" placeholder="only this email can use it" />
                <p v-if="inviteForm.errors.email" class="error">{{ inviteForm.errors.email }}</p>
            </div>
            <button class="btn-primary" :disabled="inviteForm.processing">Make invite link</button>
        </form>
        <div v-if="fresh" class="space-y-1 border border-amber-glow/50 p-3">
            <p class="text-xs font-semibold text-amber-glow">Copy this now: for security it's only shown once.</p>
            <div class="flex flex-wrap items-center gap-2">
                <code class="font-mono break-all text-pip-300 select-all">{{ fresh.link }}</code>
                <button class="btn-ghost px-2 py-0.5 text-xs" @click="copy(fresh.link)">{{ copied ? 'Copied' : 'Copy link' }}</button>
            </div>
            <p class="text-xs text-vault-500">Code on its own: <span class="font-mono text-vault-300 select-all">{{ fresh.code }}</span></p>
        </div>
        <ul v-if="invites.length" class="divide-y divide-vault-800">
            <li v-for="i in invites" :key="i.id" class="flex flex-wrap items-center gap-2 py-1.5">
                <span class="text-vault-200">{{ i.note || 'Invite' }}</span>
                <span v-if="i.email" class="text-xs text-vault-500">{{ i.email }}</span>
                <span class="chip text-[10px]" :class="statusClass[i.status]">{{ i.status }}{{ i.used_by ? `: ${i.used_by}` : '' }}</span>
                <span class="text-xs text-vault-500">made {{ i.created }}<template v-if="i.status === 'open'"> · expires {{ i.expires }}</template></span>
                <button v-if="i.status === 'open'" class="btn-ghost ml-auto px-2 py-0.5 text-xs" @click="revoke(i)">Revoke</button>
            </li>
        </ul>
    </section>
    <div class="space-y-4">
        <section v-for="u in users" :key="u.id" class="panel p-4">
            <div class="mb-3 flex flex-wrap items-center gap-3">
                <div>
                    <div class="font-semibold text-vault-200">{{ u.name }} <span v-if="u.id === me.id" class="text-xs text-vault-500">(you)</span></div>
                    <div class="text-xs text-vault-400">{{ u.email }}</div>
                </div>
                <span class="chip" :class="u.role === 'gm' ? 'border-amber-glow/60 text-amber-glow' : ''">{{ u.role === 'gm' ? 'Game master' : 'Player' }}</span>
                <span class="chip text-[10px]" :class="u.two_factor ? 'border-pip-500/60 text-pip-300' : 'text-vault-500'" :title="u.two_factor ? 'Two-factor authentication is on' : 'Two-factor authentication is off'">2FA {{ u.two_factor ? 'on' : 'off' }}</span>
                <button v-if="u.role === 'player'" class="btn-ghost ml-auto" @click="setRole(u, 'gm')">Make game master</button>
                <button v-else class="btn-ghost ml-auto" @click="setRole(u, 'player')">Make player</button>
            </div>
            <p v-if="!u.characters.length" class="text-sm text-vault-500">No player characters yet.</p>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <CharacterCard v-for="c in u.characters" :key="c.id" :c="c" />
            </div>
        </section>
    </div>
</template>
