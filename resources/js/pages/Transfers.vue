<script setup>
import { Head, Link, router, usePoll } from '@inertiajs/vue3';

defineProps({ incoming: Array, outgoing: Array, history: Array });
usePoll(5000, { only: ['incoming', 'outgoing', 'history', 'incomingCount'] });
const act = (t, a) => router.post(`/transfers/${t.id}/${a}`, {}, { preserveScroll: true });
const when = (iso) => (iso ? new Date(iso).toLocaleString([], { dateStyle: 'short', timeStyle: 'short' }) : '');
</script>

<template>
    <Head title="Item mail" />
    <h1 class="mb-1 font-mono text-xl font-semibold text-vault-200">Item mail</h1>
    <p class="mb-5 text-sm text-vault-400">Send items from a character's Inventory tab. They arrive here for the other player to accept.</p>
    <div class="grid gap-6 lg:grid-cols-2">
        <section class="panel p-4">
            <h2 class="panel-title mb-3">Incoming</h2>
            <p v-if="!incoming.length" class="text-sm text-vault-500">Nothing waiting.</p>
            <ul class="divide-y divide-vault-800">
                <li v-for="t in incoming" :key="t.id" class="py-3 text-sm">
                    <div><b class="text-vault-200">{{ t.quantity }} × {{ t.name }}</b> for <Link :href="`/characters/${t.to.id}`" class="text-pip-400">{{ t.to.name }}</Link></div>
                    <div class="text-xs text-vault-400">from {{ t.from.name }} ({{ t.from.user?.name }}) · {{ when(t.created_at) }}</div>
                    <div v-if="t.message" class="mt-1 text-vault-300 italic">“{{ t.message }}”</div>
                    <div class="mt-2 flex gap-2">
                        <button class="btn-primary" @click="act(t, 'accept')">Accept</button>
                        <button class="btn-ghost" @click="act(t, 'decline')">Decline</button>
                    </div>
                </li>
            </ul>
        </section>
        <section class="panel p-4">
            <h2 class="panel-title mb-3">Sent, waiting to be accepted</h2>
            <p v-if="!outgoing.length" class="text-sm text-vault-500">Nothing in transit.</p>
            <ul class="divide-y divide-vault-800">
                <li v-for="t in outgoing" :key="t.id" class="flex items-center gap-3 py-3 text-sm">
                    <div class="flex-1">
                        <div><b class="text-vault-200">{{ t.quantity }} × {{ t.name }}</b> → {{ t.to.name }}</div>
                        <div class="text-xs text-vault-400">from {{ t.from.name }} · {{ when(t.created_at) }}</div>
                    </div>
                    <button class="btn-ghost" @click="act(t, 'cancel')">Cancel</button>
                </li>
            </ul>
        </section>
        <section class="panel p-4 lg:col-span-2">
            <h2 class="panel-title mb-3">Recent history</h2>
            <p v-if="!history.length" class="text-sm text-vault-500">No completed transfers yet.</p>
            <table v-else class="w-full text-sm">
                <tbody>
                    <tr v-for="t in history" :key="t.id" class="border-t border-vault-800">
                        <td class="py-1.5 text-vault-200">{{ t.quantity }} × {{ t.name }}</td>
                        <td class="text-vault-400">{{ t.from.name }} → {{ t.to.name }}</td>
                        <td>
                            <span class="chip" :class="t.status === 'accepted' ? 'border-pip-500/50 text-pip-300' : 'text-vault-400'">{{ t.status }}</span>
                        </td>
                        <td class="text-right font-mono text-xs text-vault-500">{{ when(t.resolved_at) }}</td>
                    </tr>
                </tbody>
            </table>
        </section>
    </div>
</template>
