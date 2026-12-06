<script setup>
// Quick NPCs, mounts, pets, beasts of burden and vehicles (no character builder needed).
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import Modal from '@/components/Modal.vue';
import Tip from '@/components/Tip.vue';

// action: where to post (party dashboard or encounter builder); team: shown when adding to an encounter
const props = defineProps({ partyId: Number, action: String, team: { type: String, default: null }, teams: Array, isOverseer: Boolean, kinds: Object, members: Array });
const emit = defineEmits(['close']);
const ABILITIES = { W: 'Willpower', I: 'Intelligence', L: 'Luck', D: 'Dexterity', C: 'Charisma', A: 'Agility', P: 'Perception', E: 'Endurance', S: 'Strength' };
const kindOptions = computed(() => Object.entries(props.kinds).filter(([k]) => k !== 'character' && (props.isOverseer || k !== 'npc')));
const form = useForm({
    name: '',
    kind: props.isOverseer ? 'npc' : 'mount',
    concept: '',
    abilities: Object.fromEntries(Object.keys(ABILITIES).map((k) => [k, 5])),
    hp: 10,
    locations: '',
    ap: 6,
    skills: '',
    notes: '',
    owner_id: null,
    team: props.team,
    cr: '',
    xp_value: null,
});
const isVehicle = computed(() => form.kind === 'vehicle');
const save = () =>
    form
        .transform((d) => ({
            ...d,
            ap: isVehicle.value ? 0 : d.ap,
            skill_bonus: Object.fromEntries(
                d.skills
                    .split(',')
                    .map((s) => s.split(':').map((x) => x.trim()))
                    .filter(([n, v]) => n && v && !isNaN(Number(v)))
                    .map(([n, v]) => [n, Number(v)]),
            ),
        }))
        .post(props.action || `/parties/${props.partyId}/entities`, { preserveScroll: true, onSuccess: () => emit('close') });
</script>

<template>
    <Modal title="Add to the party" wide @close="emit('close')">
        <div class="space-y-4">
            <div class="grid gap-3 sm:grid-cols-3">
                <div class="sm:col-span-2">
                    <label class="label">Name</label>
                    <input v-model="form.name" class="input" placeholder="Brahmin, Dogmeat, Raider boss, Highwayman…" autofocus />
                    <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
                </div>
                <div>
                    <label class="label">Kind</label>
                    <select v-model="form.kind" class="input">
                        <option v-for="[k, l] in kindOptions" :key="k" :value="k">{{ l }}</option>
                    </select>
                    <p v-if="form.errors.kind" class="error">{{ form.errors.kind }}</p>
                </div>
            </div>
            <div>
                <label class="label">Description</label>
                <input v-model="form.concept" class="input" placeholder="optional" />
            </div>
            <div v-if="isOverseer && form.kind !== 'npc' && members?.length">
                <label class="label">Controlled by</label>
                <select v-model="form.owner_id" class="input">
                    <option :value="null">Me (the Overseer)</option>
                    <option v-for="m in members" :key="m.id" :value="m.id">{{ m.name }}</option>
                </select>
            </div>
            <div v-if="!isVehicle">
                <div class="label">Abilities</div>
                <div class="grid grid-cols-3 gap-2 sm:grid-cols-9">
                    <div v-for="(name, key) in ABILITIES" :key="key">
                        <label class="block text-center font-mono text-[10px] text-vault-500" :for="`ab-${key}`">{{ name.slice(0, 3).toUpperCase() }}</label>
                        <input :id="`ab-${key}`" v-model.number="form.abilities[key]" type="number" min="0" max="20" class="input px-1 text-center font-mono" />
                    </div>
                </div>
            </div>
            <div class="grid gap-3 sm:grid-cols-3">
                <div v-if="!isVehicle">
                    <label class="label">HP per location</label>
                    <input v-model.number="form.hp" type="number" min="1" class="input font-mono" />
                </div>
                <div :class="isVehicle ? 'sm:col-span-3' : 'sm:col-span-2'">
                    <label class="label">
                        Custom hit locations
                        <Tip title="Custom hit locations" text="Leave blank for the six standard locations (head, torso, arms, legs) at the HP above. For vehicles and odd anatomies, type Name:HP pairs, e.g. Frame:40, Engine:20, Wheels:20. Add natural armour soak after a slash: Shell:30/2." />
                    </label>
                    <input v-model="form.locations" class="input font-mono" :placeholder="isVehicle ? 'Frame:40, Engine:20, Wheels:20' : 'Body:30, Tail:10'" />
                </div>
            </div>
            <div v-if="!isVehicle" class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label class="label">Action points</label>
                    <input v-model.number="form.ap" type="number" min="0" class="input font-mono" />
                </div>
                <div class="sm:col-span-2">
                    <label class="label">
                        Skill bonuses
                        <Tip title="Skill bonuses" text="Skills start at the sum of their two abilities. Add bonuses as Skill:amount pairs, e.g. Melee:30, Handguns:20." />
                    </label>
                    <input v-model="form.skills" class="input font-mono" placeholder="Melee:30, Unarmed:20" />
                </div>
            </div>
            <div v-if="team" class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label class="label">Team</label>
                    <select v-model="form.team" class="input">
                        <option v-for="t in teams" :key="t" :value="t">{{ t }}</option>
                    </select>
                </div>
                <div>
                    <label class="label">Challenge rating</label>
                    <input v-model="form.cr" class="input font-mono" placeholder="e.g. 2" />
                </div>
                <div>
                    <label class="label">XP value</label>
                    <input v-model.number="form.xp_value" type="number" min="0" class="input font-mono" />
                </div>
            </div>
            <div>
                <label class="label">Notes / stat block</label>
                <textarea v-model="form.notes" rows="3" class="input" placeholder="Attacks, special abilities, loot…" />
            </div>
            <div class="flex justify-end"><button class="btn-primary" :disabled="!form.name || form.processing" @click="save">Add</button></div>
        </div>
    </Modal>
</template>
