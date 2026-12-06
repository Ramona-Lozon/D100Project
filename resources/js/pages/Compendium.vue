<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';

const props = defineProps({ tab: String, tabs: Array, q: String, category: String, sort: String, dir: String, categories: Array, results: Object });
const LABELS = { npcs: 'NPCs & creatures' };
const ABILITY_ORDER = ['W', 'I', 'L', 'D', 'C', 'A', 'P', 'E', 'S'];
const search = ref(props.q || '');
const cat = ref(props.category || '');
const sort = ref(props.sort || 'category');
const dir = ref(props.dir || 'asc');
const SORTS = { category: 'Category', name: 'Name', value: 'Value', space: 'Space' };
let t;
const go = (extra = {}) =>
    router.get(
        '/compendium',
        {
            tab: props.tab,
            q: search.value || undefined,
            category: cat.value || undefined,
            sort: props.tab === 'items' && sort.value !== 'category' ? sort.value : undefined,
            dir: props.tab === 'items' && dir.value === 'desc' ? 'desc' : undefined,
            ...extra,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
watch(search, () => {
    clearTimeout(t);
    t = setTimeout(() => go(), 250);
});
watch([cat, sort, dir], () => go());
const fmtKey = (k) => k.replace(/\b\w/g, (c) => c.toUpperCase());
</script>

<template>
    <Head title="Compendium" />
    <h1 class="mb-1 font-mono text-xl font-semibold text-vault-200">Compendium</h1>
    <p class="mb-5 text-sm text-vault-400">
        {{ tab === 'npcs' ? "Stat blocks from the Overseer's Handbook. Players can't see this tab." : 'Everything from the VDSG spreadsheet.' }}
    </p>
    <div class="mb-4 flex flex-wrap items-center gap-2">
        <Link
            v-for="x in tabs"
            :key="x"
            :href="`/compendium?tab=${x}`"
            class="rounded-md border px-3 py-1.5 text-sm capitalize"
            :class="[
                tab === x ? 'border-pip-500 bg-pip-500/10 text-pip-300' : 'border-vault-700 text-vault-400 hover:text-vault-200',
                x === 'npcs' ? 'border-amber-glow/50' : '',
            ]"
            preserve-scroll
        >
            {{ LABELS[x] || x }}<span v-if="x === 'npcs'" class="ml-1 font-mono text-[10px] text-amber-glow normal-case">Overseer only</span>
        </Link>
        <input v-model="search" class="input ml-auto max-w-60" placeholder="Search by name" />
        <select v-if="tab === 'items' || tab === 'npcs'" v-model="cat" class="input max-w-48">
            <option value="">{{ tab === 'npcs' ? 'NPCs, humanoids & creatures' : 'All categories' }}</option>
            <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
        </select>
        <template v-if="tab === 'items'">
            <select v-model="sort" class="input max-w-40" aria-label="Sort by">
                <option v-for="(label, key) in SORTS" :key="key" :value="key">Sort: {{ label }}</option>
            </select>
            <button
                class="btn-ghost px-2 font-mono text-xs"
                :aria-label="dir === 'asc' ? 'Sorted low to high, switch to high to low' : 'Sorted high to low, switch to low to high'"
                @click="dir = dir === 'asc' ? 'desc' : 'asc'"
            >
                {{ dir === 'asc' ? (sort === 'value' || sort === 'space' ? 'Low → high' : 'A → Z') : sort === 'value' || sort === 'space' ? 'High → low' : 'Z → A' }}
            </button>
        </template>
    </div>

    <div class="panel divide-y divide-vault-800">
        <p v-if="!results.data.length" class="p-4 text-sm text-vault-500">No matches.</p>
        <details v-for="r in results.data" :key="r.id" class="group p-3">
            <summary class="flex cursor-pointer items-center gap-3 text-sm">
                <span class="font-medium text-vault-200 group-open:text-pip-300">{{ r.name }}</span>
                <span v-if="tab === 'items'" class="font-mono text-xs text-vault-500">{{ r.section !== r.category ? r.section + ' · ' : '' }}{{ r.category }}</span>
                <span v-if="tab === 'perks'" class="font-mono text-xs text-vault-500">{{ r.tree }} · lvl {{ r.level }}</span>
                <span v-if="tab === 'mutations'" class="font-mono text-xs text-vault-500">{{ r.roll }}</span>
                <span v-if="tab === 'npcs'" class="font-mono text-xs text-vault-500">{{ r.category }}<span v-if="r.type"> · {{ r.type }}</span></span>
                <span v-if="tab === 'npcs' && r.cr" class="ml-auto font-mono text-xs text-vault-400">{{ r.cr }}</span>
                <span v-if="tab === 'items'" class="ml-auto shrink-0 font-mono text-xs text-vault-400">
                    <span :class="sort === 'value' ? 'text-pip-300' : ''">{{ r.value ?? '–' }}c</span> ·
                    <span :class="sort === 'space' ? 'text-pip-300' : ''">{{ r.space ?? '–' }} space</span>
                </span>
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
                <template v-else-if="tab === 'npcs'">
                    <div class="grid gap-x-6 gap-y-1 font-mono text-xs sm:grid-cols-4">
                        <div><span class="text-vault-500">Size:</span> <span class="text-vault-300">{{ r.data.size || '—' }}</span></div>
                        <div><span class="text-vault-500">AP:</span> <span class="text-vault-300">{{ r.data.ap || '—' }}</span></div>
                        <div class="sm:col-span-2"><span class="text-vault-500">Movement:</span> <span class="text-vault-300">{{ (r.data.movement || '—').replaceAll('\n', ', ') }}</span></div>
                    </div>
                    <div v-if="Object.keys(r.data.abilities || {}).length" class="grid grid-cols-9 gap-1 text-center">
                        <div v-for="k in ABILITY_ORDER" :key="k" class="rounded border border-vault-700 py-1">
                            <div class="font-mono text-[10px] text-vault-500">{{ k }}</div>
                            <div class="font-mono text-sm text-pip-300">{{ r.data.abilities[k] ?? '–' }}</div>
                        </div>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <div class="label">Hit points <span class="normal-case">(soak / hp)</span></div>
                            <ul v-if="r.data.hit_locations?.length" class="font-mono text-xs text-vault-300">
                                <li v-for="l in r.data.hit_locations" :key="l.label">{{ l.label }}: {{ l.soak ? l.soak + ' / ' : '' }}{{ l.hp }}</li>
                            </ul>
                            <p v-else class="font-mono text-xs whitespace-pre-line text-vault-300">{{ r.data.hit_points || '—' }}</p>
                        </div>
                        <div>
                            <div class="label">Defense dice</div>
                            <p class="font-mono text-xs whitespace-pre-line text-vault-300">{{ r.data.defense || '—' }}</p>
                        </div>
                    </div>
                    <div v-if="r.data.skills_text">
                        <div class="label">Skills</div>
                        <p class="font-mono text-xs text-vault-300">{{ r.data.skills_text.split('\n').filter((l) => !/^-+$/.test(l)).join(' · ') }}</p>
                    </div>
                    <div v-if="r.data.traits">
                        <div class="label">Traits, perks & abilities</div>
                        <p class="text-xs whitespace-pre-line text-vault-300">{{ r.data.traits }}</p>
                    </div>
                    <div v-if="r.data.attacks">
                        <div class="label">Attacks</div>
                        <p class="text-xs whitespace-pre-line text-vault-300">{{ r.data.attacks }}</p>
                    </div>
                    <div v-if="r.data.loot">
                        <div class="label">Loot</div>
                        <p class="text-xs text-vault-300">{{ r.data.loot }}</p>
                    </div>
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
