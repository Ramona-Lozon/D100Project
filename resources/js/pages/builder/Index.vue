<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { team } from '@/lib/teams';

defineProps({ drafts: Array, running: Array });
const form = useForm({ name: '' });
const create = () => form.post('/encounter-builder');
const resume = (r) => router.post(`/encounter-builder/${r.id}/resume`);
const reset = (r) =>
    confirm(
        `Reset ${r.name}? It moves back to Ready to run. Its NPCs go back to how they were when it started (HP, armour, effects, ammo and loot). Players' characters aren't changed. The party and log are cleared.`,
    ) && router.post(`/encounter-builder/${r.id}/reset`);
</script>

<template>
    <Head title="Encounter builder" />
    <h1 class="mb-1 font-mono text-xl font-semibold text-vault-200">Encounter builder</h1>
    <p class="mb-6 text-sm text-vault-400">Prepare fights ahead of time: add NPCs, set their teams, CR and XP, then start them with a party.</p>

    <section class="panel mb-6 max-w-lg p-4">
        <h2 class="panel-title mb-3">New encounter</h2>
        <div class="flex gap-2">
            <input v-model="form.name" class="input" placeholder="e.g. Raider ambush at the Galactic Zone" @keyup.enter="create" />
            <button class="btn-primary" :disabled="!form.name || form.processing" @click="create">Create</button>
        </div>
        <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
    </section>

    <h2 class="panel-title mb-3">Ready to run</h2>
    <p v-if="!drafts.length" class="panel mb-6 p-4 text-sm text-vault-400">No encounters prepared yet.</p>
    <div class="mb-8 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <Link v-for="d in drafts" :key="d.id" :href="`/encounter-builder/${d.id}`" class="panel block p-4 transition hover:border-pip-500/60">
            <div class="font-semibold text-vault-200">{{ d.name }}</div>
            <div class="mt-1 text-xs text-vault-400">{{ d.count }} in the encounter</div>
            <div class="mt-2 flex flex-wrap gap-1.5">
                <span v-for="(t, key) in d.xp" :key="key" class="chip text-[10px]" :class="team(key).text">● {{ t.count }} · {{ t.xp }} xp</span>
            </div>
        </Link>
    </div>

    <template v-if="running.length">
        <h2 class="panel-title mb-3">Started</h2>
        <ul class="panel divide-y divide-vault-800">
            <li v-for="r in running" :key="r.id" class="flex flex-wrap items-center gap-3 p-3 text-sm">
                <Link :href="`/encounters/${r.id}`" class="text-vault-200 hover:text-pip-300">{{ r.name }}</Link>
                <span class="text-xs text-vault-500">{{ r.party }} · round {{ r.round }}</span>
                <span class="chip ml-auto text-[10px]" :class="r.status === 'active' ? 'border-pip-500/60 text-pip-300' : ''">{{ r.status }}</span>
                <button class="btn-primary px-2 py-0.5 text-xs" @click="resume(r)">Continue</button>
                <button class="btn-ghost px-2 py-0.5 text-xs" @click="reset(r)">Reset</button>
            </li>
        </ul>
    </template>
</template>
