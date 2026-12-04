// Mirrors app/Game/Vdsg.php so the builder can preview numbers instantly.
// The server recalculates everything when the character is saved.

export const ABILITY_ORDER = ['W', 'I', 'L', 'D', 'C', 'A', 'P', 'E', 'S'];

export function abilityDie(score) {
    if (score <= 3) return '—';
    return { 4: '1d4', 5: '1d6', 6: '1d8', 7: '1d10', 8: '1d12', 9: '2d6', 10: '2d8' }[score] ?? '2d10';
}

export const abilityBonus = (score) => Math.min(score, 11) - 5;
export const checkPercent = (score) => score * 8;

export function pointCost(base, costTable) {
    return ABILITY_ORDER.reduce((sum, a) => sum + (costTable[Math.max(1, Math.min(10, base[a] || 1))] ?? 0), 0);
}

export function applyModifiers(base, sets, bonusChoice = null, bonusAmount = 0, defaultMax = 10) {
    const abilities = {};
    const max = {};
    const caps = {};
    let hp = 0;
    let ap = 0;
    for (const a of ABILITY_ORDER) {
        abilities[a] = base[a] || 1;
        max[a] = defaultMax;
    }
    for (const set of sets) {
        if (!set) continue;
        for (const [a, v] of Object.entries(set.mods || {})) abilities[a] += v;
        for (const [a, v] of Object.entries(set.max || {})) max[a] += v;
        for (const [a, v] of Object.entries(set.cap || {})) caps[a] = v;
        hp += set.hp || 0;
        ap += set.ap || 0;
    }
    Object.assign(max, caps);
    if (bonusChoice && abilities[bonusChoice] !== undefined) abilities[bonusChoice] += bonusAmount;
    for (const a of ABILITY_ORDER) abilities[a] = Math.max(1, Math.min(abilities[a], max[a]));
    return { abilities, max, hp, ap };
}
