<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';

const props = defineProps({ tab: String, q: String, category: String, categories: Array, results: Object });
const tabs = ['items', 'perks', 'traits', 'mutations', 'origins', 'phenotypes'];
const search = ref(props.q || '');
const cat = ref(props.category || '');
let t;
const go = (extra = {}) =>
    router.get('/compendium', { tab: props.tab, q: search.value || undefined, category: cat.value || undefined, ...extra }, { preserveState: true, preserveScroll: true, replace: true });
watch(search, () => {
    clearTimeout(t);
    t = setTimeout(() => go(), 250);
});
watch(cat, () => go());
const fmtKey = (k) => k.replace(/\b\w/g, (c) => c.toUpperCase());
</script>

<template>
    <Head title="Compendium" />
    <h1 class="mb-1 font-mono text-xl font-semibold text-vault-200">Compendium</h1>
    <p class="mb-5 text-sm text-vault-400">Everything from the VDSG spreadsheet.</p>
    <div class="mb-4 flex flex-wrap items-center gap-2">
        <Link
            v-for="x in tabs"
            :key="x"
            :href="`/compendium?tab=${x}`"
            class="rounded-md border px-3 py-1.5 text-sm capitalize"
            :class="tab === x ? 'border-pip-500 bg-pip-500/10 text-pip-300' : 'border-vault-700 text-vault-400 hover:text-vault-200'"
            preserve-scroll
        >
            {{ x }}
        </Link>
        <input v-model="search" class="input ml-auto max-w-60" placeholder="Search by name" />
        <select v-if="tab === 'items'" v-model="cat" class="input max-w-48">
            <option value="">All categories</option>
            <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
        </select>
    </div>

    <div class="panel divide-y divide-vault-800">
        <p v-if="!results.data.length" class="p-4 text-sm text-vault-500">No matches.</p>
        <details v-for="r in results.data" :key="r.id" class="group p-3">
            <summary class="flex cursor-pointer items-center gap-3 text-sm">
                <span class="font-medium text-vault-200 group-open:text-pip-300">{{ r.name }}</span>
                <span v-if="tab === 'items'" class="font-mono text-xs text-vault-500">{{ r.section !== r.category ? r.section + ' · ' : '' }}{{ r.category }}</span>
                <span v-if="tab === 'perks'" class="font-mono text-xs text-vault-500">{{ r.tree }} · lvl {{ r.level }}</span>
                <span v-if="tab === 'mutations'" class="font-mono text-xs text-vault-500">{{ r.roll }}</span>
                <span v-if="tab === 'items' && r.value" class="ml-auto font-mono text-xs text-vault-400">{{ r.value }}c · {{ r.space ?? '–' }} space</span>
            </summary>
            <div class="mt-2 space-y-2 pl-1 text-sm text-vault-400">
                <template v-if="tab === 'items'">
                    <dl class="grid gap-x-6 gap-y-1 text-xs sm:grid-cols-2">
                        <div v-for="(v, k) in r.data" :key="k"><dt class="inline text-vault-500">{{ fmtKey(k) }}:</dt> <dd class="inline text-vault-300">{{ v }}</dd></div>
                    </dl>
                </template>
                <template v-else-if="tab === 'perks'">
                    <p v-if="r.ability_requirement || r.skill_requirement || r.misc_requirement" class="text-xs text-amber-glow">
                        Requires {{ [r.ability_requirement, r.skill_requirement, r.misc_requirement].filter(Boolean).join(', ') }}
                    </p>
                    <p class="whitespace-pre-line">{{ r.description }}</p>
                </template>
                <template v-else-if="tab === 'traits'">
                    <p v-if="r.requirements" class="text-xs text-amber-glow">Requires {{ r.requirements }}</p>
                    <p class="whitespace-pre-line">{{ r.description }}</p>
                </template>
                <template v-else-if="tab === 'mutations'">
                    <p class="text-vault-300">{{ r.effects || 'No effects written yet.' }}</p>
                    <p class="text-xs">{{ r.description }}</p>
                </template>
                <template v-else-if="tab === 'origins'">
                    <p>{{ r.description }}</p>
                    <p><b class="text-vault-300">Tag skills:</b> {{ r.tag_skills?.join(', ') }}</p>
                    <p><b class="text-vault-300">Feature:</b> {{ r.feature }}</p>
                    <p><b class="text-vault-300">Starting items:</b> {{ r.starting_items }}</p>
                </template>
                <template v-else>
                    <p>{{ r.description }}</p>
                    <div v-for="f in r.features" :key="f.name"><b class="text-vault-300">{{ f.name }}.</b> {{ f.description }}</div>
                </template>
            </div>
        </details>
    </div>
    <div v-if="results.last_page > 1" class="mt-4 flex items-center justify-center gap-3 text-sm">
        <Link v-if="results.prev_page_url" :href="results.prev_page_url" class="btn-ghost" preserve-scroll>← Prev</Link>
        <span class="font-mono text-vault-400">{{ results.current_page }} / {{ results.last_page }}</span>
        <Link v-if="results.next_page_url" :href="results.next_page_url" class="btn-ghost" preserve-scroll>Next →</Link>
    </div>
</template>
