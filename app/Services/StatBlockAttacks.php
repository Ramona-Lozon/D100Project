<?php

namespace App\Services;

use App\Game\Hands;
use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Item;

/**
 * Turns a stat block's "Attacks" text into equipped weapons, each carrying the stat block's own numbers:
 *
 *   Pipe Revolver. Handgun: 3ap, hit: 60%+1d4 Penalty, crit: 5%, rof:1, range: 10"/20".
 *   Damage: 1d6b, (.38/6, Holdout)
 *
 * - Weapons in the catalogue (Pipe Revolver, Knife…) are linked to it, so they can be looted. If the loot
 *   already put one in the inventory, that one is equipped instead of adding another.
 * - Claws, bites, spit, built-in robot guns and the like become natural weapons: equipped, no weapon slot,
 *   not part of the inventory.
 * - Anything else ("Scavenged Sawed-off", "Junk Flamer") becomes a custom weapon item with the stat block's stats.
 * - Entries without damage (Stimpak, Defensive Stance, Full Attack) aren't attacks and are skipped.
 */
class StatBlockAttacks
{
    /** Attack names that are part of the creature, not something it carries. */
    private const NATURAL_NAMES = '/\b(claws?|killclaw|bite|pincers?|sting(er)?|nip|mandibles?|stomp|slam|kick|gore|tusks?|trample|spit|bile|scream|pulse|bash|pounce|erupt|leap|tail|grab|hurl|throw|debris|manipulator|headbutt|charge|ram|horns?|talons?|peck|swipe|maul|lash|tentacles?|breath|spray)\b/i';

    /** "Big Gun" → Big Guns… checked in order. */
    private const SKILLS = [
        '/big gun/i' => 'Big Guns',
        '/long gun|rifle/i' => 'Long Guns',
        '/handgun|pistol/i' => 'Handguns',
        '/archery|bow/i' => 'Archery',
        '/explosive/i' => 'Explosives',
        '/throw/i' => 'Throw',
        '/melee/i' => 'Melee',
        '/unarmed|charge/i' => 'Unarmed',
    ];

    /** @return array<int, array{name:string, natural:bool, item:?Item, quantity:int, data:array, notes:?string}> */
    public function parse(?string $text): array
    {
        $attacks = [];
        foreach (preg_split('/\n\s*\n/', trim((string) $text)) as $block) {
            // "Automatic Pipe Gun. Long Gun: … \nor\n Pipe Light Machine Gun. Long Gun: …" are two weapons, and so
            // is a new "Name. Type:" line straight after another attack (no blank line between them)
            foreach (preg_split('/\n\s*or\s*\n|\n(?=[^\n.:]{1,80}\.\s+(?:[A-Za-z][A-Za-z ]*:|\d+\s*AP\b))/i', $block) as $chunk) {
                if ($attack = $this->attack(trim($chunk))) {
                    $attacks[] = $attack;
                }
            }
        }

        return $attacks;
    }

    /** Equip the attacks on an NPC. Returns how many weapons they now have from it. */
    public function equip(Character $npc, ?string $text): int
    {
        $count = 0;
        $rows = [];
        foreach ($this->parse($text) as $a) {
            $count++;
            // an attack made with gear they wear ("Scrap Shield" bash): the shield stays armour, the attack
            // is listed like a natural one so it doesn't take a weapon slot or turn up as a second shield
            if (! $a['natural'] && $npc->items()->where('category', '!=', 'Weapons')->whereRaw('lower(name) = ?', [strtolower($a['name'])])->exists()) {
                [$a['natural'], $a['item'], $a['notes']] = [true, null, null];
                $a['data']['natural'] = true;
            }
            $row = [
                'name' => $a['name'],
                'category' => 'Weapons',
                'item_id' => $a['item']?->id,
                'equipped' => true,
                'data' => $a['data'],
            ];
            // the loot may already have it: equip what they carry rather than adding another
            $carried = $a['natural'] ? null : $npc->items()->where('equipped', false)
                ->where(fn ($q) => $a['item'] ? $q->where('item_id', $a['item']->id) : $q->whereNull('item_id')->where('name', $a['name']))
                ->first();
            $rows[] = $carried
                ? $this->equipFrom($carried, $a['quantity'], $row)
                : $npc->items()->create([...$row, 'quantity' => $a['quantity'], 'notes' => $a['notes']]);
        }
        Hands::drawFirst($npc, $rows); // they start the fight with their first weapon in hand

        return $count;
    }

    /** Equip $quantity of a stack, splitting the rest off so it stays in the backpack. */
    /**
     * For an NPC made before weapons could be drawn: draw the first weapon in their stat block's attack
     * list (not whatever their loot gave them first).
     */
    public function drawExisting(Character $npc): void
    {
        $block = isset($npc->npc_data['stat_block_id']) ? \App\Models\StatBlock::find($npc->npc_data['stat_block_id']) : null;
        $order = $block ? array_map(fn ($a) => strtolower($a['name']), $this->parse($block->data['attacks'] ?? null)) : [];
        $weapons = $npc->items()->with('item')->where('category', 'Weapons')->where('equipped', true)->orderBy('id')->get()
            ->sortBy(fn ($w) => ($i = array_search(strtolower($w->name), $order, true)) === false ? 999 : $i)->values();
        Hands::drawFirst($npc, $weapons);
    }

    private function equipFrom(CharacterItem $stack, int $quantity, array $row): CharacterItem
    {
        if ($stack->quantity > $quantity) {
            $stack->decrement('quantity', $quantity);

            return $stack->character->items()->create([...$row, 'quantity' => $quantity, 'notes' => $stack->notes]);
        }
        $stack->update(['equipped' => true, 'category' => 'Weapons', 'data' => $row['data']]);

        return $stack;
    }

    private function attack(string $chunk): ?array
    {
        if ($chunk === '') {
            return null;
        }
        $lines = preg_split('/\n/', $chunk);
        $header = trim(array_shift($lines));
        // "Name. Type: 3 AP, hit: …" — or a bare name on its own line ("Stinger")
        if (preg_match('/^(.+?)\.\s+(.*)$/', $header, $m) && ! preg_match('/^\d/', $m[1])) {
            [$name, $rest] = [trim($m[1]), trim($m[2])];
        } else {
            [$name, $rest] = [rtrim($header, '. '), ''];
        }
        $body = $rest."\n".implode("\n", $lines);

        // damage: "Damage: 1d8+4n each, Parry: 1d8 (Bleeding)", or Naggy's bow "Hit: 1d8n, (arrows)"
        if (preg_match('/Damage:\s*(.+)/i', $body, $d) || preg_match('/\bHit:\s*(\d*d\d+.*)/', $body, $d)) {
            $damageLine = trim($d[1]);
        } else {
            return null; // Stimpak, Defensive Stance, Full Attack…
        }

        // "Claw ×2", "Scrap Sword (x2)", "Twinflame Bumper Swords(x2)"
        $multiple = 1;
        if (preg_match('/\s*\(?\s*[x×]\s*(\d+)\s*\)?$/iu', $name, $x)) {
            $multiple = (int) $x[1];
            $name = trim(substr($name, 0, -strlen($x[0])));
        }
        $type = preg_match('/^([A-Za-z][A-Za-z ]*?):/', $rest, $t) ? trim($t[1]) : '';
        $hitSkill = preg_match('/hit:?\s*\d+%[^,]*\((\w+)\)/i', $rest, $hs) ? $hs[1] : '';

        $integrated = (bool) preg_match('/integrated|intergrated/i', $type.' '.$damageLine);
        $item = null;
        $natural = $integrated || in_array(strtolower($type), ['', 'charge'], true) || preg_match(self::NATURAL_NAMES, $name);
        if (! $natural) {
            $item = $this->catalogue($name);
            // unarmed with no catalogue match (and not a carried thing) is part of the creature
            $natural = ! $item && preg_match('/unarmed/i', $type) && ! preg_match('/gloves?|knuckles?|fist|gauntlets?/i', $name);
        }
        // a creature's claws are one "weapon" making several attacks; carried weapons are several items
        $quantity = $natural ? 1 : $multiple;
        if ($natural && $multiple > 1) {
            $name .= " ×{$multiple}";
        }

        $data = array_filter([
            'skill' => $this->skill($type ?: $hitSkill, $item),
            'damage' => $this->clean(preg_replace('/,?\s*Parry:?.*$/i', '', $damageLine)),
            'action point cost' => $this->ap($rest) ?? $this->ap($body),
            'hit' => preg_match('/hit:?\s*(\d+%[^,]*)/i', $rest, $h) || preg_match('/(\d+%[^,]*?)\s*to hit/i', $rest, $h) ? trim($h[1]) : null,
            'crit' => preg_match('/crit:?\s*(\d+%)/i', $rest, $c) ? $c[1] : null,
            'rof' => preg_match('/rof:\s*([^,]+)/i', $rest, $r) ? trim($r[1]) : null,
            'range' => preg_match('/range:?\s*(.+?)(?:\.\s|\.$|$)/i', $rest, $rg) ? trim($rg[1]) : null,
            'parry die' => preg_match('/Parry:?\s*,?\s*(\d*d\d+(?:x\d+)?|-)/i', $damageLine, $p) && $p[1] !== '-' ? $p[1] : null,
            'description' => $this->description($rest, $lines),
            'natural' => $natural ?: null,
        ], fn ($v) => $v !== null && $v !== '');

        return [
            'name' => $this->title($name),
            'natural' => (bool) $natural,
            'item' => $item,
            'quantity' => $quantity,
            'data' => $data,
            'notes' => $natural ? null : 'From the stat block',
        ];
    }

    /** "3ap", "3/-/3 AP", "AP 2", "AP: 3" → "3", "3/-/3"… */
    private function ap(string $text): ?string
    {
        if (preg_match('/([\d-]+(?:\s*\/\s*[\d-]+)*)\s*ap\b/i', $text, $m) || preg_match('/\bAP:?\s*(\d+)/i', $text, $m)) {
            return preg_replace('/\s+/', '', $m[1]);
        }

        return null;
    }

    private function skill(string $type, ?Item $item): string
    {
        foreach (self::SKILLS as $pattern => $skill) {
            if (preg_match($pattern, $type)) {
                return $skill;
            }
        }
        $section = $item?->section;

        return $section && $section !== 'Integrated' ? $section : 'Unarmed';
    }

    /** Extra rules text: "Makes two claw attacks.", "Only against prone targets.", effect lines after the damage. */
    private function description(string $rest, array $lines): ?string
    {
        $extra = [];
        if (preg_match('/range:?\s*.+?\.\s+(.+)$/i', $rest, $m)) {
            $extra[] = trim($m[1]);
        } elseif (! preg_match('/range/i', $rest) && preg_match('/%[^.]*\.\s+(.+)$/', $rest, $m)) {
            $extra[] = trim($m[1]);
        }
        // the damage itself isn't extra text: "range: 14"/28". Hit: 1d8n, (arrows)"
        $extra = array_filter(array_map(fn ($e) => trim(preg_replace('/\b(?:Damage|Hit):\s*\d*d\d+.*$/i', '', $e)), $extra));
        $afterDamage = (bool) preg_match('/\b(?:Damage|Hit):\s*\d*d\d+/i', $rest);
        foreach ($lines as $line) {
            if ($afterDamage && trim($line) !== '') {
                $extra[] = trim($line);
            }
            if (preg_match('/Damage:|^\s*Hit:/i', $line)) {
                $afterDamage = true;
                // "Damage: 3d6p, blast (2"/4"). Each armour piece hit loses 1 soak until repaired."
                if (preg_match('/\)\.\s+(.+)$|\);\s*(.+)$/', $line, $m)) {
                    $extra[] = trim($m[1] ?: $m[2]);
                }
            }
        }

        return $extra ? implode(' ', $extra) : null;
    }

    /** A catalogue weapon by name: exact, singular/plural, without a nickname ("Oakum" Pipe Machine Pistol), or one typo away. */
    private function catalogue(string $name): ?Item
    {
        static $weapons = null;
        $weapons ??= Item::where('category', 'Weapons')->orderBy('id')->get()->keyBy(fn ($i) => strtolower($i->name));
        $key = strtolower(trim($name));
        $plain = strtolower(trim(preg_replace('/["“”].*?["“”]\s*/u', '', $name)));
        foreach (array_unique([$key, $plain, preg_replace('/s$/', '', $key), $key.'s']) as $try) {
            if (isset($weapons[$try])) {
                return $weapons[$try];
            }
        }
        $allowed = max(1, intdiv(strlen($key), 10));
        foreach ($weapons as $candidate => $item) {
            if (abs(strlen($candidate) - strlen($key)) <= $allowed && levenshtein($key, $candidate) <= $allowed) {
                return $item;
            }
        }

        return null;
    }

    private function clean(string $text): string
    {
        return trim(rtrim(trim($text), ',.'));
    }

    private function title(string $name): string
    {
        return preg_match('/[A-Z]/', $name) ? $name : ucwords($name);
    }
}
