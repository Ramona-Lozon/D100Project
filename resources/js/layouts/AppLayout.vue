<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Flash from '@/components/Flash.vue';
import { crtOn, toggleCrt } from '@/lib/crt';

const page = usePage();
const user = computed(() => page.props.auth.user);
const incoming = computed(() => page.props.incomingCount || 0);
const partyAlerts = computed(() => page.props.partyAlerts || 0);
const open = ref(false);

const links = computed(() => [
    { href: '/', label: 'Dashboard', match: (u) => u === '/' },
    { href: '/parties', label: 'Party', match: (u) => u.startsWith('/parties') || u.startsWith('/encounters'), badge: partyAlerts.value },
    { href: '/characters', label: 'Characters', match: (u) => u.startsWith('/characters') },
    { href: '/dice', label: 'Dice', match: (u) => u.startsWith('/dice') },
    { href: '/transfers', label: 'Item Mail', match: (u) => u.startsWith('/transfers'), badge: incoming.value },
    { href: '/compendium', label: 'Compendium', match: (u) => u.startsWith('/compendium') },
    ...(user.value?.is_gm
        ? [
              { href: '/encounter-builder', label: 'Encounters', match: (u) => u.startsWith('/encounter-builder') },
              { href: '/players', label: 'Players', match: (u) => u.startsWith('/players') },
          ]
        : []),
]);

const logout = () => router.post('/logout');
</script>

<template>
    <div class="min-h-screen">
        <header class="sticky top-0 z-30 border-b border-vault-700 bg-vault-950/90 backdrop-blur">
            <div class="mx-auto flex max-w-7xl items-center gap-6 px-4 py-3">
                <Link href="/" class="flex items-center gap-2">
                    <span class="grid h-8 w-8 place-items-center border border-pip-500/60 font-mono text-sm font-bold text-pip-400">
                        D%
                    </span>
                    <span class="font-mono text-sm font-semibold tracking-[0.2em] text-vault-200 uppercase">D100 Terminal</span>
                </Link>
                <nav class="hidden flex-1 items-center gap-1 md:flex">
                    <Link
                        v-for="l in links"
                        :key="l.href"
                        :href="l.href"
                        class="relative px-3 py-1.5 text-sm transition"
                        :class="l.match(page.url.split('?')[0]) ? 'bg-vault-800 text-pip-300' : 'text-vault-300 hover:text-pip-300'"
                    >
                        {{ l.label }}
                        <span
                            v-if="l.badge"
                            class="ml-1 bg-amber-glow px-1.5 py-0.5 font-mono text-[10px] font-bold text-vault-950"
                            >{{ l.badge }}</span
                        >
                    </Link>
                </nav>
                <div class="ml-auto hidden items-center gap-3 md:flex">
                    <Link href="/account/security" class="text-sm text-vault-300 hover:text-pip-300" title="Account security">{{ user?.name }}</Link>
                    <span class="chip" :class="user?.is_gm ? 'border-amber-glow/60 text-amber-glow' : ''">{{ user?.is_gm ? 'Overseer' : 'Player' }}</span>
                    <button class="btn-ghost px-2 font-mono text-xs" :aria-pressed="crtOn" title="CRT screen effect" @click="toggleCrt">CRT {{ crtOn ? 'on' : 'off' }}</button>
                    <button class="btn-ghost" @click="logout">Log out</button>
                </div>
                <button class="btn-ghost ml-auto md:hidden" @click="open = !open" aria-label="Menu">☰</button>
            </div>
            <div v-if="open" class="border-t border-vault-700 px-4 py-2 md:hidden">
                <Link v-for="l in links" :key="l.href" :href="l.href" class="block py-2 text-vault-200" @click="open = false">
                    {{ l.label }} <span v-if="l.badge" class="text-amber-glow">({{ l.badge }})</span>
                </Link>
                <button class="btn-ghost mt-2 w-full" :aria-pressed="crtOn" @click="toggleCrt">CRT effect: {{ crtOn ? 'on' : 'off' }}</button>
                <Link href="/account/security" class="block py-2 text-vault-200" @click="open = false">Account security</Link>
                <button class="btn-ghost mt-2 w-full" @click="logout">Log out</button>
            </div>
        </header>
        <main class="mx-auto max-w-7xl px-4 py-6">
            <Flash />
            <slot />
        </main>
    </div>
</template>
