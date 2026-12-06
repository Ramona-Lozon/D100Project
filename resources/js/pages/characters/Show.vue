<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import AddItemModal from '@/components/AddItemModal.vue';
import AdjustModal from '@/components/AdjustModal.vue';
import EffectChips from '@/components/EffectChips.vue';
import EffectModal from '@/components/EffectModal.vue';
import InventoryTable from '@/components/InventoryTable.vue';
import ItemTip from '@/components/ItemTip.vue';
import Tip from '@/components/Tip.vue';
import CheckDialog from '@/components/CheckDialog.vue';
import HpBar from '@/components/HpBar.vue';
import LastRoll from '@/components/LastRoll.vue';
import Modal from '@/components/Modal.vue';
import PerkItem from '@/components/PerkItem.vue';
import PerkPicker from '@/components/PerkPicker.vue';
import SendItemModal from '@/components/SendItemModal.vue';

const props = defineProps({
    character: Object,
    canEdit: Boolean,
    isGm: Boolean,
    recipients: Array,
    incoming: Array,
    outgoing: Array,
    perkOptions: Array,
    traitOptions: Array,
    mutationOptions: Array,
    conditions: Array,
});

const c = computed(() => props.character);
const patch = (data) => router.patch(`/characters/${c.value.id}`, data, { preserveScroll: true, preserveState: true });

// ---------- vitals ----------
const vitals = reactive({});
watch(
    c,
    (v) => Object.assign(vitals, { level: v.level, xp: v.xp, caps: v.caps, rads: v.rads, fatigue: v.fatigue, special_dice: v.special_dice }),
    { immediate: true },
);
const saveVital = (key) => vitals[key] !== c.value[key] && patch({ [key]: Number(vitals[key]) || 0 });

const setHp = (loc, value) => {
    const hp = Object.fromEntries(c.value.hit_locations.map((l) => [l.key, l.current]));
    hp[loc.key] = Math.max(0, Math.min(loc.max, value));
    patch({ hp_current: hp });
};
const growthCheck = (cause) => router.post(`/characters/${c.value.id}/growth-check`, { cause }, { preserveScroll: true });
const stressCheck = () => router.post(`/characters/${c.value.id}/stress-check`, {}, { preserveScroll: true });
const rest = () => router.post(`/characters/${c.value.id}/rest`, {}, { preserveScroll: true });
const adjusting = ref(false);
const addingEffect = ref(false);
const setArmourHp = (loc, value) => {
    const item = c.value.items.find((i) => i.id === loc.armour.item_id);
    router.patch(`/character-items/${item.id}`, { condition: { ...(item.condition || {}), [loc.key]: Math.max(0, Math.min(loc.armour.hp_max, value)) } }, { preserveScroll: true, preserveState: true });
};

// ---------- abilities ----------
const editingAbilities = ref(false);
const abilityDraft = reactive({});
const openAbilities = () => {
    c.value.abilities.forEach((a) => (abilityDraft[a.key] = a.base));
    editingAbilities.value = true;
};
const saveAbilities = () => {
    patch({ base_abilities: { ...abilityDraft } });
    editingAbilities.value = false;
};

// ---------- checks ----------
const check = ref(null);
const rollSkill = (s) => (check.value = { label: `${s.name} check`, target: s.total, characterId: c.value.id, skill: s.name, always: s.dice });
const rollAbility = (a) => (check.value = { label: `${a.name} check`, target: a.check, characterId: c.value.id, ability: a.key });
const rollKnowledge = (k) => (check.value = { label: `${k.name} knowledge`, target: k.total, characterId: c.value.id });
const setRank = (skill, rank) => patch({ skill_ranks: { ...c.value.skill_ranks, [skill]: Number(rank) } });
// player characters buy ranks one at a time with skill points
const nextRankCost = (s) => c.value.rank_cost?.[s.rank + 1] ?? null;
const rankBonus = (r) => (c.value.rank_bonus ?? RANK_BONUS)[r] ?? 0;
// rank bonuses replace each other (rank 2 is +20% in total, not +15 +20), so a rank adds the difference
const rankGain = (r) => rankBonus(r) - rankBonus(r - 1);
const rankChart = computed(() => [1, 2, 3, 4, 5].map((r) => ({ rank: r, cost: c.value.rank_cost?.[r], bonus: rankBonus(r), gain: rankGain(r) })));
const canRaise = (s) => nextRankCost(s) !== null && c.value.skill_points >= nextRankCost(s);
// the skill lightbox: looked up by name so it updates after buying a rank
const viewSkill = ref(null);
const skill = computed(() => c.value.skills.find((x) => x.name === viewSkill.value) || null);
const tagBonus = (s) => (s.tag ? s.total - s.base - rankBonus(s.rank) - s.bonus : 0);
const ABILITY_NAMES = computed(() => Object.fromEntries(c.value.abilities.map((a) => [a.key, a.name])));

// ---------- levelling ----------
const levellingUp = ref(false);
const resetting = ref(false);
const resetName = ref('');
const levelUp = () => router.post(`/characters/${c.value.id}/level-up`, {}, { preserveScroll: true, onSuccess: () => (levellingUp.value = false) });
const resetLevel = () =>
    router.post(`/characters/${c.value.id}/reset-level`, { name: resetName.value }, {
        preserveScroll: true,
        onSuccess: () => {
            resetting.value = false;
            resetName.value = '';
        },
    });
const levelTip = 'Level up spends the next level\'s XP (whatever is left over carries on) for 8 skill points, plus a perk point on even levels. XP level is how high your current XP could take you.';

// ---------- perks / traits / mutations ----------
const editing = ref(null); // 'traits' | 'mutations' (perks have their own picker)
const picked = ref([]);
const filter = ref('');
const optionKey = { traits: 'traitOptions', mutations: 'mutationOptions' };
const openEditor = (kind) => {
    editing.value = kind;
    picked.value = c.value[kind].map((x) => x.id);
    filter.value = '';
    if (!props[optionKey[kind]]) router.reload({ only: [optionKey[kind]] });
};
const options = computed(() => {
    const list = props[optionKey[editing.value]] || [];
    const q = filter.value.toLowerCase();
    return list.filter((o) => !q || o.name.toLowerCase().includes(q) || (o.tree || '').toLowerCase().includes(q));
});
const togglePick = (id) => (picked.value.includes(id) ? (picked.value = picked.value.filter((x) => x !== id)) : picked.value.push(id));
// ---------- perks ----------
const addingPerk = ref(false);
const openPerkPicker = () => {
    addingPerk.value = true;
    if (!props.perkOptions) router.reload({ only: ['perkOptions'] });
};
const isFavourite = (p) => (c.value.favourite_perks || []).includes(p.id);
const isStarting = (p) => c.value.levels_up && (c.value.starting_perks || []).includes(p.id);
const myPerks = computed(() => [...c.value.perks].sort((a, b) => isFavourite(b) - isFavourite(a)));
const favouritePerk = (p) => router.post(`/characters/${c.value.id}/perks/${p.id}/favourite`, {}, { preserveScroll: true, preserveState: true });
const removePerk = (p) =>
    confirm(c.value.levels_up ? `Remove ${p.name}? Its perk point comes back.` : `Remove ${p.name}?`) &&
    router.delete(`/characters/${c.value.id}/perks/${p.id}`, { preserveScroll: true, preserveState: true });
const perkButtonHot = computed(() => c.value.levels_up && c.value.perk_points > 0);
const saveEditor = () => {
    patch({ [editing.value]: picked.value });
    editing.value = null;
};

// ---------- inventory ----------
const adding = ref(false);
const sending = ref(null);
const itemFilter = ref('');
const items = computed(() => {
    const q = itemFilter.value.toLowerCase();
    return c.value.items.filter((i) => !q || i.name.toLowerCase().includes(q) || (i.category || '').toLowerCase().includes(q));
});
const removeAttack = (w) => confirm(`Remove the ${w.name} attack?`) && router.delete(`/character-items/${w.id}`, { preserveScroll: true });
const worn = computed(() => c.value.items.filter((i) => i.equipped && !i.is_weapon && i.equippable));
const transfer = (t, action) => router.post(`/transfers/${t.id}/${action}`, {}, { preserveScroll: true });

// ---------- notes ----------
const notes = ref(c.value.notes || '');
const backstory = ref(c.value.backstory || '');
const destroy = () => confirm(`Delete ${c.value.name} for good?`) && router.delete(`/characters/${c.value.id}`);

const tab = ref('skills');
const combat = computed(() => c.value.skills.filter((s) => s.category === 'combat'));
const vocational = computed(() => c.value.skills.filter((s) => s.category === 'vocational'));
const RANKS = [0, 1, 2, 3, 4, 5];
const RANK_BONUS = { 0: 0, 1: 15, 2: 20, 3: 30, 4: 40, 5: 50 };
</script>

<template>
    <Head :title="c.name" />
    <LastRoll />

    <!-- header -->
    <div v-if="isGm && c.builder?.length" class="mb-3 flex flex-wrap gap-3">
        <Link v-for="b in c.builder" :key="b.id" :href="`/encounter-builder/${b.id}`" class="font-mono text-[11px] tracking-[0.2em] text-vault-500 uppercase hover:text-pip-300">
            ← Encounter builder: {{ b.name }}
        </Link>
    </div>
    <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="font-mono text-2xl font-semibold text-vault-200">{{ c.name }}</h1>
            <p class="text-sm text-vault-400">
                {{ [[c.subtype, c.phenotype].filter(Boolean).join(' '), c.origin, c.concept].filter(Boolean).join(' · ') }}
            </p>
            <p class="text-xs text-vault-500">
                <span v-if="c.kind !== 'character'" class="chip mr-1 text-[10px]">{{ c.kind_label }}</span>
                <span v-if="isGm">Controlled by {{ c.owner }}</span>
                <Link v-if="c.party" :href="`/parties/${c.party.id}`" class="ml-1 text-pip-400 hover:underline">· {{ c.party.name }}</Link>
            </p>
        </div>
        <div v-if="canEdit" class="flex flex-wrap gap-2">
            <button class="btn-ghost" @click="adjusting = true">Damage / heal / rads</button>
            <button class="btn-ghost" @click="rest">Full heal</button>
            <button class="btn-danger" @click="destroy">Delete</button>
        </div>
    </div>

    <!-- vitals strip -->
    <div class="panel mb-6 grid grid-cols-2 gap-3 p-4 sm:grid-cols-4 lg:grid-cols-7">
        <template v-if="c.levels_up">
            <div>
                <div class="label">Level <Tip title="Levelling up" :text="levelTip" /></div>
                <div class="flex items-center gap-2">
                    <span class="font-mono text-lg text-pip-300">{{ c.level }}</span>
                    <button v-if="canEdit" class="btn-primary px-2 py-0.5 text-xs" :disabled="c.xp_level <= c.level" :title="c.xp_level <= c.level ? `Needs ${c.xp_next ?? '—'} XP` : ''" @click="levellingUp = true">
                        Level up
                    </button>
                </div>
            </div>
            <div>
                <label class="label" for="xp">{{ c.xp_next ? `XP / ${c.xp_next}` : 'XP' }}</label>
                <input id="xp" v-model.number="vitals.xp" type="number" min="0" class="input font-mono" :disabled="!canEdit" @change="saveVital('xp')" />
            </div>
            <div>
                <div class="label">XP level <Tip title="XP level" text="The level your XP is worth, spending it one level at a time. Press Level up to get there." /></div>
                <div class="py-1.5 font-mono text-lg" :class="c.xp_level > c.level ? 'text-amber-glow' : 'text-vault-300'">{{ c.xp_level }}</div>
            </div>
        </template>
        <div v-for="v in [
            ...(c.levels_up ? [] : [{ key: 'level', label: 'Level' }, { key: 'xp', label: c.xp_next ? `XP / ${c.xp_next}` : 'XP' }]),
            { key: 'caps', label: 'Caps' },
            { key: 'rads', label: 'Rads' },
            { key: 'fatigue', label: 'Fatigue' },
            { key: 'special_dice', label: 'Special dice' },
        ]" :key="v.key">
            <label class="label" :for="v.key">{{ v.label }}</label>
            <input :id="v.key" v-model.number="vitals[v.key]" type="number" class="input font-mono" :disabled="!canEdit" @change="saveVital(v.key)" />
        </div>
        <div>
            <div class="label">Action points</div>
            <div class="py-1.5 font-mono text-lg text-pip-300">{{ c.ap_max }}</div>
        </div>
        <template v-if="c.levels_up">
            <div v-for="p in [{ key: 'skill_points', label: 'Skill points' }, { key: 'perk_points', label: 'Perk points' }]" :key="p.key">
                <label class="label" :for="p.key">{{ p.label }}</label>
                <input v-if="isGm" :id="p.key" :value="c[p.key]" type="number" min="0" class="input font-mono" title="The Overseer can hand out extra points" @change="patch({ [p.key]: Number($event.target.value) || 0 })" />
                <div v-else class="py-1.5 font-mono text-lg" :class="c[p.key] ? 'text-amber-glow' : 'text-vault-300'">{{ c[p.key] }}</div>
            </div>
            <div v-if="canEdit" class="flex items-end">
                <button class="btn-ghost px-2 py-1 text-xs" :disabled="c.level <= 1" @click="resetting = true">Reset to level 1</button>
            </div>
        </template>
        <template v-if="isGm && (c.kind !== 'character' || c.cr || c.xp_value)">
            <div>
                <label class="label" for="cr">Challenge rating</label>
                <input id="cr" :value="c.cr" class="input font-mono" @change="patch({ cr: $event.target.value || null })" />
            </div>
            <div>
                <label class="label" for="xp_value">XP value <Tip title="XP value" text="XP the party earns for defeating this character. Totalled per team in the encounter builder." /></label>
                <input id="xp_value" :value="c.xp_value" type="number" min="0" class="input font-mono" @change="patch({ xp_value: $event.target.value === '' ? null : Number($event.target.value) })" />
            </div>
        </template>
    </div>

    <section v-if="c.effects.length || canEdit" class="panel mb-6 flex flex-wrap items-center gap-3 p-3">
        <h2 class="panel-title">Status effects</h2>
        <EffectChips :effects="c.effects" :can-edit="canEdit" />
        <span v-if="!c.effects.length" class="text-sm text-vault-500">None.</span>
        <button v-if="canEdit" class="btn-ghost ml-auto px-2 py-0.5 text-xs" @click="addingEffect = true">+ Effect</button>
    </section>

    <div class="grid gap-6 lg:grid-cols-[320px_1fr]">
        <!-- left column -->
        <div class="space-y-6">
            <section class="panel p-4">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="panel-title">Core abilities</h2>
                    <button v-if="canEdit" class="btn-ghost px-2 py-0.5 text-xs" @click="openAbilities">Edit</button>
                </div>
                <div class="grid grid-cols-3 gap-2">
                    <button
                        v-for="a in c.abilities"
                        :key="a.key"
                        class="rounded-md border border-vault-700 p-2 text-center transition hover:border-pip-500"
                        :aria-label="`Roll a ${a.name} check (${a.check}%)`"
                        @click="canEdit && rollAbility(a)"
                    >
                        <div class="font-mono text-[10px] tracking-wider text-vault-500 uppercase">{{ a.name }}</div>
                        <div class="font-mono text-2xl font-bold text-pip-300">{{ a.score }}</div>
                        <div class="font-mono text-[10px] text-vault-400">{{ a.die || '—' }} · {{ a.check }}%</div>
                    </button>
                </div>
                <p class="mt-2 text-[11px] text-vault-500">
                    Tap an ability to roll a check.
                    <Tip title="Abilities" text="Each box shows the score, its ability die and its check percentage (8 × score). Tap to roll a d100 check against it." />
                </p>
            </section>

            <section class="panel p-4">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="panel-title">Hit points</h2>
                    <span class="font-mono text-xs text-vault-400">{{ c.hp_total }}/{{ c.hp_total_max }}</span>
                </div>
                <div class="space-y-2.5">
                    <div v-for="loc in c.hit_locations" :key="loc.key">
                        <div class="mb-1 flex items-center justify-between text-sm">
                            <span :class="loc.current <= 0 ? 'text-danger' : 'text-vault-300'">
                                {{ loc.label }} <span v-if="loc.current <= 0" class="text-xs">(crippled)</span>
                            </span>
                            <span class="flex items-center gap-1.5">
                                <button v-if="canEdit" class="btn-ghost h-6 w-6 p-0" @click="setHp(loc, loc.current - 1)" :aria-label="`Damage ${loc.label}`">−</button>
                                <span class="w-12 text-center font-mono text-xs">{{ loc.current }}/{{ loc.max }}</span>
                                <button v-if="canEdit" class="btn-ghost h-6 w-6 p-0" @click="setHp(loc, loc.current + 1)" :aria-label="`Heal ${loc.label}`">+</button>
                            </span>
                        </div>
                        <HpBar :current="loc.current" :max="loc.max" />
                        <div v-if="loc.soak" class="mt-1 text-[11px] text-vault-400">Natural armour · soak {{ loc.soak }}</div>
                        <div v-if="loc.armour" class="mt-1 flex items-center justify-between text-[11px] text-vault-400">
                            <span>
                                {{ loc.armour.name }} · soak {{ loc.armour.soak }}
                                <Tip :title="loc.armour.name" text="Armour soaks damage up to its Soak; the soaked amount comes off the armour's own HP and the rest goes to this hit location. At 0 armour HP it stops soaking until repaired." />
                            </span>
                            <span class="flex items-center gap-1">
                                <button v-if="canEdit" class="px-1 hover:text-pip-300" :aria-label="`Damage ${loc.armour.name}`" @click="setArmourHp(loc, loc.armour.hp - 1)">−</button>
                                <span class="font-mono">{{ loc.armour.hp }}/{{ loc.armour.hp_max }}</span>
                                <button v-if="canEdit" class="px-1 hover:text-pip-300" :aria-label="`Repair ${loc.armour.name}`" @click="setArmourHp(loc, loc.armour.hp + 1)">+</button>
                            </span>
                        </div>
                    </div>
                </div>
            </section>

            <section class="panel space-y-3 p-4 text-sm">
                <div class="flex items-center justify-between">
                    <h2 class="panel-title">Equipped</h2>
                    <span class="font-mono text-xs" :class="c.slots.fits ? 'text-vault-400' : 'text-danger'">
                        {{ c.slots.used }}/{{ c.slots.total }} weapon slots
                        <Tip title="Weapon slots" :text="`Everyone has 2 weapon slots. Armour with Equip Slots (+N) adds general slots; holsters add a slot for their weapon type (max 4 holsters).\n\nGeneral slots: ${c.slots.general}${Object.entries(c.slots.typed).map(([t, n]) => `\n${t} slots: ${n}`).join('')}\nHolsters worn: ${c.slots.holsters}/4`" />
                    </span>
                </div>
                <ul v-if="c.weapons.length" class="space-y-1">
                    <li v-for="w in c.weapons" :key="w.id" class="flex items-center justify-between gap-2">
                        <span class="text-vault-200">
                            ⚔ {{ w.name }}<span v-if="w.quantity > 1"> ×{{ w.quantity }}</span><ItemTip :item="w" />
                            <span v-if="w.natural" class="ml-1 text-[10px] tracking-wider text-vault-500 uppercase">natural</span>
                        </span>
                        <span class="flex items-center gap-2 font-mono text-xs text-vault-400">
                            {{ w.skill }} · {{ w.damage_text || w.damage }}
                            <button v-if="w.natural && canEdit" class="hover:text-danger" :aria-label="`Remove ${w.name}`" title="Remove this attack" @click="removeAttack(w)">
                                ×
                            </button>
                        </span>
                    </li>
                </ul>
                <p v-else class="text-xs text-vault-500">No weapons equipped. Tick “Equipped” on a weapon in the inventory.</p>
                <div v-if="worn.length">
                    <div class="label mt-2">Wearing</div>
                    <div class="flex flex-wrap gap-1">
                        <span v-for="i in worn" :key="i.id" class="chip">{{ i.name }}<span v-if="i.quantity > 1"> ×{{ i.quantity }}</span><ItemTip :item="i" /></span>
                    </div>
                </div>
                <div v-if="c.defense.length">
                    <div class="label mt-2">Defense dice <Tip title="Defense dice" text="When an attack hits you, you can react by rolling one of these. It's added to the attacker's roll; if that pushes it over their skill, the attack misses." /></div>
                    <div class="flex flex-wrap gap-1"><span v-for="d in c.defense" :key="d.label" class="chip">{{ d.label }}</span></div>
                </div>
            </section>

            <section v-if="c.npc_data && (c.npc_data.movement || c.npc_data.defense || c.npc_data.size)" class="panel space-y-2 p-4 text-sm">
                <h2 class="panel-title">Stat block<span v-if="c.npc_data.source" class="normal-case"> · {{ c.npc_data.source }}</span></h2>
                <div v-for="f in [{ k: 'size', l: 'Size' }, { k: 'movement', l: 'Movement' }, { k: 'defense', l: 'Defense dice' }]" :key="f.k">
                    <template v-if="c.npc_data[f.k]">
                        <div class="label">{{ f.l }}</div>
                        <p class="font-mono text-xs whitespace-pre-line text-vault-300">{{ c.npc_data[f.k] }}</p>
                    </template>
                </div>
                <p class="text-[11px] text-vault-500">Traits, attacks and loot are in the Notes tab.</p>
            </section>

            <section v-if="c.phenotype_detail" class="panel space-y-3 p-4 text-sm">
                <h2 class="panel-title">Phenotype</h2>
                <div class="font-mono text-xs text-vault-400">
                    <div>Size: <span class="text-vault-200">{{ c.phenotype_detail?.size }}</span></div>
                    <div>Speed: <span class="text-vault-200">{{ c.phenotype_detail?.speed }}</span></div>
                    <div>Unarmed: <span class="text-vault-200">{{ c.phenotype_detail?.unarmed }}</span></div>
                </div>
                <details v-for="f in c.phenotype_detail?.features" :key="f.name">
                    <summary class="cursor-pointer text-vault-200">{{ f.name }}</summary>
                    <p class="mt-1 text-xs text-vault-400">{{ f.description }}</p>
                </details>
                <details v-if="c.subtype_detail" open>
                    <summary class="cursor-pointer text-vault-200">{{ c.phenotype_detail.key === 'super_mutant' ? 'Feature' : 'Subtype' }}: {{ c.subtype_detail.name }}</summary>
                    <p class="mt-1 text-xs text-vault-400">{{ c.subtype_detail.description }}</p>
                </details>

                <!-- super mutant: Continued Growth -->
                <div v-if="c.growth.behemoth" class="border border-danger/60 p-3 text-xs text-danger">Behemoth. This character is now controlled by the Overseer.</div>
                <div v-else-if="c.growth.active" class="space-y-2 border border-vault-700 p-3">
                    <div class="flex items-center justify-between text-xs">
                        <span class="text-vault-300">
                            Growth: <b class="font-mono text-pip-300">+{{ c.growth.amount }}</b>
                            <Tip title="Continued Growth" :text="`Each failed check: +1 Strength and +1 Endurance (maximums too), -1 Intelligence. At Intelligence 1 you become a Behemoth. A check is due for every ${c.growth.per} rads absorbed, and whenever you're exposed to FEV.`" />
                        </span>
                        <span v-if="c.growth.due" class="chip border-amber-glow/70 text-amber-glow">{{ c.growth.due }} check{{ c.growth.due > 1 ? 's' : '' }} due</span>
                    </div>
                    <div v-if="canEdit" class="flex flex-wrap gap-1.5">
                        <button class="btn-ghost px-2 py-0.5 text-xs" :class="c.growth.due ? 'border-amber-glow! text-amber-glow!' : ''" :disabled="!c.growth.due" @click="growthCheck('rads')">
                            Check: {{ c.growth.per }} rads
                        </button>
                        <button class="btn-ghost px-2 py-0.5 text-xs" @click="growthCheck('fev')">Check: FEV exposure</button>
                    </div>
                </div>

                <!-- super mutant: Nightkin -->
                <div v-if="c.subtype_detail?.stress_check && canEdit" class="flex items-center justify-between gap-2 border border-vault-700 p-3 text-xs">
                    <span class="text-vault-300">
                        Under stress?
                        <Tip title="Nightkin stress" text="When you take damage, see an ally drop, or something else stressful happens, make a Willpower check. If you fail, the Overseer feeds you a hallucination or a voice that turns on you." />
                    </span>
                    <button class="btn-ghost px-2 py-0.5 text-xs" @click="stressCheck">Willpower check</button>
                </div>
            </section>
        </div>

        <!-- right column -->
        <div class="space-y-6">
            <div class="flex gap-1 border-b border-vault-700">
                <button
                    v-for="t in [
                        { key: 'skills', label: 'Skills' },
                        { key: 'features', label: 'Features & perks' },
                        { key: 'inventory', label: `Inventory (${c.items.length})` },
                        { key: 'notes', label: 'Notes' },
                    ]"
                    :key="t.key"
                    class="-mb-px border-b-2 px-4 py-2 text-sm transition"
                    :class="tab === t.key ? 'border-pip-500 text-pip-300' : 'border-transparent text-vault-400 hover:text-vault-200'"
                    @click="tab = t.key"
                >
                    {{ t.label }}
                </button>
            </div>

            <!-- skills: name, ranks and total; tap one for everything else -->
            <section v-if="tab === 'skills'" class="space-y-6">
                <div v-if="c.levels_up" class="panel flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                    <span class="label m-0">Skill points available</span>
                    <span class="font-mono text-2xl" :class="c.skill_points ? 'text-amber-glow' : 'text-vault-400'">{{ c.skill_points }}</span>
                    <span class="text-xs text-vault-500 sm:ml-auto">Tap a skill to see its breakdown and buy ranks.</span>
                </div>
                <div class="grid gap-6 lg:grid-cols-2">
                    <div v-for="group in [{ title: 'Combat skills', rows: combat }, { title: 'Vocational skills', rows: vocational }]" :key="group.title" class="panel p-4">
                        <div class="mb-1 flex items-center justify-between font-mono text-[10px] tracking-wider text-vault-500 uppercase">
                            <h2 class="panel-title">{{ group.title }}</h2>
                            <span class="flex gap-6 pr-1"><span>Ranks</span><span class="w-10 text-right">Total</span></span>
                        </div>
                        <ul>
                            <li v-for="s in group.rows" :key="s.name" class="border-t border-vault-800">
                                <button class="flex w-full items-center gap-3 py-2 text-left text-sm hover:bg-vault-900/60" :aria-label="`${s.name}: ${s.total}%, ${s.rank} of 5 ranks. Show details`" @click="viewSkill = s.name">
                                    <span class="min-w-0 flex-1 truncate" :class="s.tag ? 'text-pip-300' : 'text-vault-200'">
                                        {{ s.name }}
                                        <span v-if="s.tag" class="ml-1 font-mono text-[10px] text-pip-500">TAG</span>
                                        <span v-if="s.dice" class="ml-1 font-mono text-[10px]" :class="s.dice > 0 ? 'text-pip-400' : 'text-danger'">{{ s.dice > 0 ? '+' : '−' }}1d{{ Math.abs(s.dice) }}</span>
                                    </span>
                                    <span class="inline-flex items-center gap-0.5" aria-hidden="true">
                                        <span v-for="r in 5" :key="r" class="h-2 w-2 rounded-full border" :class="r <= s.rank ? 'border-pip-400 bg-pip-400' : 'border-vault-600'"></span>
                                    </span>
                                    <span class="w-10 text-right font-mono font-bold text-pip-300">{{ s.total }}%</span>
                                </button>
                            </li>
                        </ul>
                    </div>
                </div>
                <div v-if="c.knowledge.length" class="panel p-4">
                    <h2 class="panel-title mb-2">Knowledge skills <span class="text-vault-500 normal-case">(Intelligence check)</span></h2>
                    <ul class="divide-y divide-vault-800 text-sm">
                        <li v-for="k in c.knowledge" :key="k.name" class="flex items-start gap-3 py-2">
                            <div class="flex-1">
                                <span class="font-semibold text-vault-200">{{ k.name }}</span>
                                <span class="text-vault-400"> — {{ k.description }}</span>
                            </div>
                            <span class="font-mono font-bold text-pip-300">{{ k.total }}%</span>
                            <button v-if="canEdit" class="btn-ghost px-2 py-0.5 text-xs" @click="rollKnowledge(k)">Roll</button>
                        </li>
                    </ul>
                </div>
            </section>

            <!-- features -->
            <section v-if="tab === 'features'" class="space-y-4">
                <div v-if="c.origin_detail" class="panel p-4 text-sm">
                    <h2 class="panel-title mb-2">Origin: {{ c.origin_detail?.name }}</h2>
                    <p class="text-vault-300">{{ c.origin_detail?.feature }}</p>
                    <p class="mt-2 text-xs text-vault-500">Origin tag skill: {{ c.origin_detail?.tag || '—' }}</p>
                </div>
                <div class="panel p-4 text-sm">
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <h2 class="panel-title">Perks</h2>
                        <button
                            v-if="canEdit"
                            class="px-3 py-1 text-xs"
                            :class="perkButtonHot ? 'btn-primary shadow-[0_0_12px] shadow-amber-glow/60 ring-1 ring-amber-glow' : 'btn-ghost'"
                            @click="openPerkPicker"
                        >
                            + Add perk<template v-if="perkButtonHot"> ({{ c.perk_points }} point{{ c.perk_points === 1 ? '' : 's' }} to spend)</template>
                        </button>
                    </div>
                    <p v-if="!myPerks.length" class="text-vault-500">None yet.</p>
                    <ul>
                        <PerkItem v-for="p in myPerks" :key="p.id" :perk="p" :favourite="isFavourite(p)" :can-favourite="canEdit" @favourite="favouritePerk">
                            <span v-if="isStarting(p)" class="chip text-[10px]">starting</span>
                            <template #details>
                                <button v-if="canEdit" class="btn-ghost mt-2 px-2 py-0.5 text-xs" @click="removePerk(p)">
                                    Remove{{ c.levels_up && !isStarting(p) ? ' (refund the point)' : '' }}
                                </button>
                            </template>
                        </PerkItem>
                    </ul>
                </div>
                <div v-for="kind in [
                    { key: 'traits', title: 'Traits', canChange: canEdit, text: (t) => t.description },
                    { key: 'mutations', title: 'Mutations', canChange: canEdit, text: (m) => m.effects },
                ]" :key="kind.key" class="panel p-4 text-sm">
                    <div class="mb-2 flex items-center justify-between">
                        <h2 class="panel-title">{{ kind.title }}</h2>
                        <button v-if="kind.canChange" class="btn-ghost px-2 py-0.5 text-xs" @click="openEditor(kind.key)">Edit</button>
                    </div>
                    <p v-if="!c[kind.key].length" class="text-vault-500">None.</p>
                    <dl class="space-y-2">
                        <div v-for="x in c[kind.key]" :key="x.id">
                            <dt class="font-semibold text-vault-200">{{ x.name }} <span v-if="kind.sub" class="font-normal text-vault-500">· {{ kind.sub(x) }}</span></dt>
                            <dd class="text-xs whitespace-pre-line text-vault-400">{{ kind.text(x) }}</dd>
                        </div>
                    </dl>
                </div>
            </section>

            <!-- inventory -->
            <section v-if="tab === 'inventory'" class="space-y-4">
                <div v-if="incoming.length || outgoing.length" class="panel border-amber-glow/40 p-4 text-sm">
                    <h2 class="panel-title mb-2 text-amber-glow!">Item mail</h2>
                    <div v-for="t in incoming" :key="'i' + t.id" class="flex flex-wrap items-center gap-2 py-1">
                        <span>From <b>{{ t.from.name }}</b>: {{ t.quantity }} × {{ t.name }}</span>
                        <span v-if="t.message" class="text-vault-400 italic">“{{ t.message }}”</span>
                        <span v-if="canEdit" class="ml-auto flex gap-2">
                            <button class="btn-primary px-2 py-0.5 text-xs" @click="transfer(t, 'accept')">Accept</button>
                            <button class="btn-ghost px-2 py-0.5 text-xs" @click="transfer(t, 'decline')">Decline</button>
                        </span>
                    </div>
                    <div v-for="t in outgoing" :key="'o' + t.id" class="flex flex-wrap items-center gap-2 py-1 text-vault-400">
                        <span>Waiting for <b class="text-vault-200">{{ t.to.name }}</b> to accept {{ t.quantity }} × {{ t.name }}</span>
                        <button v-if="canEdit" class="btn-ghost ml-auto px-2 py-0.5 text-xs" @click="transfer(t, 'cancel')">Cancel</button>
                    </div>
                </div>

                <div class="panel p-4">
                    <div class="mb-3 flex flex-wrap items-center gap-2">
                        <h2 class="panel-title mr-auto">Inventory</h2>
                        <input v-model="itemFilter" class="input max-w-48" placeholder="Filter" />
                        <button v-if="canEdit" class="btn-primary" @click="adding = true">+ Add item</button>
                    </div>
                    <InventoryTable :items="items" :can-edit="canEdit" @send="sending = $event" />
                </div>
            </section>

            <!-- notes -->
            <section v-if="tab === 'notes'" class="space-y-4">
                <div class="panel p-4">
                    <h2 class="panel-title mb-2">Session notes</h2>
                    <textarea v-model="notes" rows="8" class="input" :disabled="!canEdit" />
                    <button v-if="canEdit" class="btn-primary mt-2" @click="patch({ notes })">Save notes</button>
                </div>
                <div class="panel p-4">
                    <h2 class="panel-title mb-2">Backstory</h2>
                    <textarea v-model="backstory" rows="8" class="input" :disabled="!canEdit" />
                    <button v-if="canEdit" class="btn-primary mt-2" @click="patch({ backstory })">Save backstory</button>
                </div>
            </section>
        </div>
    </div>

    <CheckDialog v-if="check" :check="check" @close="check = null" />
    <AddItemModal v-if="adding" :character-id="c.id" @close="adding = false" />
    <AdjustModal v-if="adjusting" :character="c" @close="adjusting = false" />
    <EffectModal v-if="addingEffect" :character="c" :conditions="conditions" @close="addingEffect = false" />
    <Modal v-if="editingAbilities" title="Edit abilities" @close="editingAbilities = false">
        <p class="mb-3 text-xs text-vault-400">
            {{ c.kind === 'character' ? 'These are the scores bought with points; phenotype, traits and mutations are applied on top.' : 'Ability scores (0–20).' }}
        </p>
        <div class="grid grid-cols-3 gap-2">
            <div v-for="a in c.abilities" :key="a.key">
                <label class="label" :for="`edit-${a.key}`">{{ a.name }}</label>
                <input :id="`edit-${a.key}`" v-model.number="abilityDraft[a.key]" type="number" min="0" :max="c.kind === 'character' ? 14 : 20" class="input font-mono" />
            </div>
        </div>
        <div class="mt-4 flex justify-end"><button class="btn-primary" @click="saveAbilities">Save</button></div>
    </Modal>
    <SendItemModal v-if="sending" :item="sending" :recipients="recipients" @close="sending = null" />

    <Modal v-if="editing" :title="`Edit ${editing}`" wide @close="editing = null">
        <input v-model="filter" class="input mb-3" placeholder="Filter" />
        <p v-if="!props[optionKey[editing]]" class="text-sm text-vault-400">Loading…</p>
        <div class="grid max-h-[55vh] gap-1.5 overflow-y-auto sm:grid-cols-2">
            <button
                v-for="o in options"
                :key="o.id"
                class="rounded border p-2 text-left text-xs"
                :class="picked.includes(o.id) ? 'border-pip-500 bg-pip-500/10' : 'border-vault-700 hover:border-vault-500'"
                @click="togglePick(o.id)"
            >
                <div class="font-semibold text-vault-200">{{ o.name }} <span v-if="o.tree" class="font-normal text-vault-500">· {{ o.tree }} · lvl {{ o.level }}</span></div>
                <div class="mt-0.5 line-clamp-2 text-vault-400">{{ o.description || o.effects }}</div>
            </button>
        </div>
        <div class="mt-4 flex justify-end"><button class="btn-primary" @click="saveEditor">Save</button></div>
    </Modal>

    <Modal v-if="skill" :title="skill.name" @close="viewSkill = null">
        <div class="space-y-4 text-sm">
            <p class="text-xs text-vault-400">
                {{ skill.category === 'combat' ? 'Combat' : 'Vocational' }} skill ·
                {{ skill.abilities.map((k) => ABILITY_NAMES[k] || k).join(' + ') }}<span v-if="skill.tag" class="text-pip-400"> · tag skill</span>
            </p>

            <table class="w-full font-mono text-sm">
                <tbody>
                    <tr>
                        <td class="py-1 text-vault-400">Base ({{ skill.abilities.join(' + ') }})</td>
                        <td class="text-right">{{ skill.base }}</td>
                    </tr>
                    <tr v-if="skill.tag">
                        <td class="py-1 text-vault-400">Tag skill</td>
                        <td class="text-right text-pip-300">+{{ tagBonus(skill) }}</td>
                    </tr>
                    <tr>
                        <td class="py-1 text-vault-400">Rank {{ skill.rank }}/5</td>
                        <td class="text-right" :class="skill.rank ? 'text-pip-300' : 'text-vault-600'">+{{ rankBonus(skill.rank) }}</td>
                    </tr>
                    <tr v-if="skill.bonus">
                        <td class="py-1 text-vault-400">Other bonuses <Tip title="Other bonuses" text="From your phenotype subtype, features or the Overseer." /></td>
                        <td class="text-right text-amber-glow">{{ skill.bonus > 0 ? '+' : '' }}{{ skill.bonus }}</td>
                    </tr>
                    <tr class="border-t border-vault-700">
                        <td class="py-1.5 font-sans font-semibold text-vault-200">Total</td>
                        <td class="text-right text-lg font-bold text-pip-300">{{ skill.total }}%</td>
                    </tr>
                </tbody>
            </table>
            <p v-if="skill.dice" class="text-xs" :class="skill.dice > 0 ? 'text-pip-400' : 'text-danger'">
                {{ skill.dice > 0 ? 'Bonus' : 'Penalty' }} die 1d{{ Math.abs(skill.dice) }} on every {{ skill.name }} check (phenotype or feature), added automatically when you roll.
            </p>

            <!-- ranks -->
            <div class="border-t border-vault-800 pt-3">
                <div class="flex items-center justify-between">
                    <span class="label m-0">Ranks</span>
                    <span v-if="c.levels_up" class="text-xs text-vault-400">Skill points: <b class="font-mono" :class="c.skill_points ? 'text-amber-glow' : ''">{{ c.skill_points }}</b></span>
                </div>
                <div class="mt-2 flex items-center gap-3">
                    <template v-if="c.levels_up && canEdit">
                        <button class="btn-ghost px-2 py-0.5" :disabled="!skill.rank" :aria-label="`Lower ${skill.name} rank`" @click="setRank(skill.name, skill.rank - 1)">−</button>
                    </template>
                    <span class="inline-flex items-center gap-1" :aria-label="`${skill.rank} of 5 ranks`">
                        <span v-for="r in 5" :key="r" class="h-3 w-3 rounded-full border" :class="r <= skill.rank ? 'border-pip-400 bg-pip-400' : 'border-vault-600'"></span>
                        <span class="ml-1 font-mono text-xs text-vault-400">{{ skill.rank }}/5</span>
                    </span>
                    <template v-if="c.levels_up && canEdit">
                        <button class="btn-primary px-2 py-0.5" :disabled="!canRaise(skill)" :aria-label="`Raise ${skill.name} rank`" @click="setRank(skill.name, skill.rank + 1)">+</button>
                    </template>
                    <select v-else-if="canEdit" :value="skill.rank" class="input w-auto py-0.5 font-mono text-xs" aria-label="Rank" @change="setRank(skill.name, $event.target.value)">
                        <option v-for="r in RANKS" :key="r" :value="r">{{ r }}{{ r ? ` (+${RANK_BONUS[r]})` : '' }}</option>
                    </select>
                </div>
                <p v-if="c.levels_up" class="mt-2 text-xs text-vault-400">
                    <template v-if="nextRankCost(skill) !== null">
                        Next rank: <b class="font-mono" :class="canRaise(skill) ? 'text-amber-glow' : ''">{{ nextRankCost(skill) }} skill points</b>
                        for <b class="font-mono text-pip-300">+{{ rankGain(skill.rank + 1) }}%</b> ({{ skill.total + rankGain(skill.rank + 1) }}% total).
                        <span v-if="!canRaise(skill)" class="text-vault-500">Not enough skill points.</span>
                    </template>
                    <template v-else>All 5 ranks bought.</template>
                    <span v-if="skill.rank"> Selling rank {{ skill.rank }} back returns {{ c.rank_cost[skill.rank] }} points.</span>
                </p>
                <details class="mt-2 text-xs">
                    <summary class="cursor-pointer text-vault-500">Rank costs</summary>
                    <ul class="mt-1 space-y-0.5 font-mono text-vault-400">
                        <li v-for="r in rankChart" :key="r.rank" :class="r.rank <= skill.rank ? 'text-pip-300' : ''">
                            Rank {{ r.rank }}: {{ r.cost }} pts → +{{ r.bonus }}% <span v-if="r.rank > 1" class="text-vault-500">(+{{ r.gain }} over rank {{ r.rank - 1 }})</span>
                        </li>
                    </ul>
                    <p class="mt-1 text-vault-500">Ranks are bought in order. A rank's bonus replaces the one before it.</p>
                </details>
            </div>

            <div v-if="canEdit" class="flex justify-end border-t border-vault-800 pt-3">
                <button class="btn-primary" @click="rollSkill(skill); viewSkill = null">Roll {{ skill.name }} ({{ skill.total }}%)</button>
            </div>
        </div>
    </Modal>

    <PerkPicker v-if="addingPerk" :character="c" :options="perkOptions" @close="addingPerk = false" />

    <Modal v-if="levellingUp" :title="`Level up ${c.name}?`" @close="levellingUp = false">
        <div class="space-y-2 text-sm text-vault-300">
            <p>
                {{ c.name }} goes to <b class="text-pip-300">level {{ c.level + 1 }}</b>, spending <b class="font-mono">{{ c.xp_next }}</b> XP
                (<span class="font-mono">{{ c.xp - c.xp_next }}</span> left over).
            </p>
            <p>
                Gains <b class="text-pip-300">8 skill points</b><template v-if="c.level_perk"> and <b class="text-pip-300">a perk point</b></template>.
            </p>
            <p v-if="c.xp_level > c.level + 1" class="text-xs text-vault-500">There's enough XP to go up to level {{ c.xp_level }}; each level is a separate press.</p>
        </div>
        <div class="mt-4 flex justify-end gap-2">
            <button class="btn-ghost" @click="levellingUp = false">Not yet</button>
            <button class="btn-primary" @click="levelUp">Level up</button>
        </div>
    </Modal>

    <Modal v-if="resetting" :title="`Reset ${c.name} to level 1?`" @close="resetting = false">
        <div class="space-y-2 text-sm text-vault-300">
            <p>This takes {{ c.name }} back to level 1 so they can level up again:</p>
            <ul class="list-inside list-disc text-xs text-vault-400">
                <li>the XP spent on levels is given back</li>
                <li>all skill ranks and unspent skill and perk points are cleared</li>
                <li>perks taken while levelling are removed; the starting perk stays</li>
            </ul>
            <label class="label mt-3" for="reset-name">Type <b class="text-vault-200 normal-case">{{ c.name }}</b> to confirm</label>
            <input id="reset-name" v-model="resetName" class="input" autocomplete="off" @keyup.enter="resetName.trim() === c.name.trim() && resetLevel()" />
            <p v-if="$page.props.errors?.name" class="error">{{ $page.props.errors.name }}</p>
        </div>
        <div class="mt-4 flex justify-end gap-2">
            <button class="btn-ghost" @click="resetting = false">Cancel</button>
            <button class="btn-danger" :disabled="resetName.trim() !== c.name.trim()" @click="resetLevel">Reset to level 1</button>
        </div>
    </Modal>
</template>
