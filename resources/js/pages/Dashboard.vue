<script setup>
import { Head, Link, router, usePage, usePoll } from '@inertiajs/vue3';
import { computed } from 'vue';
import CharacterCard from '@/components/CharacterCard.vue';
import RollLog from '@/components/RollLog.vue';

defineProps({ myCharacters: Array, party: Array, incoming: Array, rolls: Array });
const user = computed(() => usePage().props.auth.user);
usePoll(4000, { only: ['rolls', 'incoming', 'incomingCount'] });

const accept = (t) => router.post(`/transfers/${t.id}/accept`, {}, { preserveScroll: true });
const decline = (t) => router.post(`/transfers/${t.id}/decline`, {}, { preserveScroll: true });
</script>

<template>
    <Head title="Dashboard" />
    <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="font-mono text-xl font-semibold tracking-wide text-vault-200">Welcome back, {{ user.name }}</h1>
            <p class="text-sm text-vault-400">{{ user.is_gm ? 'You are running this game as the Overseer.' : 'Pick up where you left off.' }}</p>
        </div>
        <Link href="/characters/create" class="btn-primary">+ New character</Link>
    </div>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <section v-if="incoming.length" class="panel border-amber-glow/40 p-4">
                <h2 class="panel-title mb-3 text-amber-glow!">Items waiting for you</h2>
                <ul class="space-y-2">
                    <li v-for="t in incoming" :key="t.id" class="flex flex-wrap items-center gap-3 text-sm">
                        <span><b class="text-vault-200">{{ t.from.name }}</b> → {{ t.to.name }}: {{ t.quantity }} × {{ t.name }}</span>
                        <span v-if="t.message" class="text-vault-400 italic">“{{ t.message }}”</span>
                        <span class="ml-auto flex gap-2">
                            <button class="btn-primary" @click="accept(t)">Accept</button>
                            <button class="btn-ghost" @click="decline(t)">Decline</button>
                        </span>
                    </li>
                </ul>
            </section>

            <section>
                <h2 class="panel-title mb-3">Your characters</h2>
                <div v-if="!myCharacters.length" class="panel p-6 text-center text-sm text-vault-400">
                    You don't have a character yet.
                    <Link href="/characters/create" class="text-pip-400 hover:underline">Build one</Link>.
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                    <CharacterCard v-for="c in myCharacters" :key="c.id" :c="c" />
                </div>
            </section>

            <section v-if="user.is_gm">
                <h2 class="panel-title mb-3">The party</h2>
                <div v-if="!party.length" class="panel p-6 text-center text-sm text-vault-400">No characters yet. Players can sign up and build theirs.</div>
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    <CharacterCard v-for="c in party" :key="c.id" :c="c" show-owner />
                </div>
            </section>
        </div>
        <RollLog :rolls="rolls" title="Latest rolls" />
    </div>
</template>
