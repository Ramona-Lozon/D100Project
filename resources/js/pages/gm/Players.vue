<script setup>
import { Head, router, usePage } from '@inertiajs/vue3';
import CharacterCard from '@/components/CharacterCard.vue';

defineProps({ users: Array });
const me = usePage().props.auth.user;
const setRole = (u, role) => router.patch(`/players/${u.id}`, { role }, { preserveScroll: true });
</script>

<template>
    <Head title="Players" />
    <h1 class="mb-1 font-mono text-xl font-semibold text-vault-200">Players</h1>
    <p class="mb-5 text-sm text-vault-400">Everyone with an account. Game masters can see and edit every character.</p>
    <div class="space-y-4">
        <section v-for="u in users" :key="u.id" class="panel p-4">
            <div class="mb-3 flex flex-wrap items-center gap-3">
                <div>
                    <div class="font-semibold text-vault-200">{{ u.name }} <span v-if="u.id === me.id" class="text-xs text-vault-500">(you)</span></div>
                    <div class="text-xs text-vault-400">{{ u.email }}</div>
                </div>
                <span class="chip" :class="u.role === 'gm' ? 'border-amber-glow/60 text-amber-glow' : ''">{{ u.role === 'gm' ? 'Game master' : 'Player' }}</span>
                <button v-if="u.role === 'player'" class="btn-ghost ml-auto" @click="setRole(u, 'gm')">Make game master</button>
                <button v-else class="btn-ghost ml-auto" @click="setRole(u, 'player')">Make player</button>
            </div>
            <p v-if="!u.characters.length" class="text-sm text-vault-500">No characters yet.</p>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <CharacterCard v-for="c in u.characters" :key="c.id" :c="c" />
            </div>
        </section>
    </div>
</template>
