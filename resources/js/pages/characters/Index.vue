<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import CharacterCard from '@/components/CharacterCard.vue';

defineProps({ characters: Array });
const isGm = usePage().props.auth.user.is_gm;
</script>

<template>
    <Head title="Characters" />
    <div class="mb-6 flex items-end justify-between">
        <h1 class="font-mono text-xl font-semibold text-vault-200">{{ isGm ? 'All characters' : 'Your characters' }}</h1>
        <Link href="/characters/create" class="btn-primary">+ New character</Link>
    </div>
    <div v-if="!characters.length" class="panel p-8 text-center text-vault-400">Nothing here yet.</div>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <CharacterCard v-for="c in characters" :key="c.id" :c="c" :show-owner="isGm" />
    </div>
</template>
