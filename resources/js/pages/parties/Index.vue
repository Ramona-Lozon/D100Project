<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps({ parties: Array, invites: Array });
const user = computed(() => usePage().props.auth.user);
const form = useForm({ name: '' });
const create = () => form.post('/parties');
const respond = (p, accept) => router.post(`/parties/${p.id}/respond`, { accept });
</script>

<template>
    <Head title="Parties" />
    <h1 class="mb-6 font-mono text-xl font-semibold text-vault-200">Parties</h1>

    <section v-if="invites.length" class="panel mb-6 border-amber-glow/40 p-4">
        <h2 class="panel-title mb-3 text-amber-glow!">Invitations</h2>
        <div v-for="p in invites" :key="p.id" class="flex flex-wrap items-center gap-3 py-1 text-sm">
            <span><b class="text-vault-200">{{ p.gm }}</b> invited you to <b class="text-vault-200">{{ p.name }}</b></span>
            <span class="ml-auto flex gap-2">
                <button class="btn-primary" @click="respond(p, true)">Join</button>
                <button class="btn-ghost" @click="respond(p, false)">Decline</button>
            </span>
        </div>
    </section>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <Link v-for="p in parties" :key="p.id" :href="`/parties/${p.id}`" class="panel block p-4 transition hover:border-pip-500/60">
            <div class="flex items-center justify-between">
                <span class="font-semibold text-vault-200">{{ p.name }}</span>
                <span v-if="p.is_overseer" class="chip border-amber-glow/60 text-amber-glow">Overseer</span>
            </div>
            <div class="mt-1 text-xs text-vault-400">Run by {{ p.gm }} · {{ p.members_count }} players · {{ p.characters_count }} on the roster</div>
        </Link>
        <div v-if="!parties.length" class="panel p-6 text-sm text-vault-400 sm:col-span-2 lg:col-span-3">
            {{ user.is_gm ? 'No parties yet. Start one below and invite your players.' : "You're not in a party yet. Ask the Overseer for an invite." }}
        </div>
    </div>

    <section v-if="user.is_gm" class="panel mt-6 max-w-md p-4">
        <h2 class="panel-title mb-3">Start a party</h2>
        <div class="flex gap-2">
            <input v-model="form.name" class="input" placeholder="e.g. Welcome to Big River" @keyup.enter="create" />
            <button class="btn-primary" :disabled="!form.name || form.processing" @click="create">Create</button>
        </div>
        <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
    </section>
</template>
