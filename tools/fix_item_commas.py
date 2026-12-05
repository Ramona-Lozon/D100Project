"""Add commas between separate values in items.json: crafting components, properties and craft skills.

Usage (after re-exporting the VDSG with tools/extract_vdsg.py):
    python tools/fix_item_commas.py database/data/items.json --write
    php artisan db:seed --class=RulesSeeder

Quantities like "x2", "×3" or "(1)" stay attached to the value before them. Values it can't split
confidently (sentences, "X or Y" choices) are left as they are. Without --write it only previews.
"""
import json, re, sys, collections

QTY = r'(?:\s*(?:[x×]\s*\d+|\(\d+\)))'
COMP_FIELDS = ['crafting components', 'craft components', 'craft/dissassembly parts', 'crafting materials', 'ingredients', 'installation requirements']

PROPS = [
    'Light Armour', 'Light Armor', 'Medium Armour', 'Heavy Armour', 'Powered Armour', 'Faction Armour',
    'Equip Slots', 'Equip Slot', 'Oversized', 'Rad Resistant', 'Energy Resistant', 'Resistant', 'Helmet & Mask', 'Helmet', 'Mask',
    'Filtered', 'Intimidating', 'Full Coverage', 'Dapper', 'Backpack', 'Satchel', 'Exoskeleton', 'Powered', 'Bladder', 'Chilled',
    'Radio Detonator', 'Radio', 'Survivalist', 'Chemistry Kit', 'Equipped', 'Outfitted', 'Prepared', 'Specialized Storage', 'Thiefs Tools',
    'Arcing Blast', 'Arcing', 'Blast', 'Loading', 'Suppressed', 'Two-Handed', 'Two Handed', 'Versatile', 'Charge', 'Charging',
    'Exposing', 'Incendiary', 'Recharging', 'Recharge', 'Dual Uses', 'Spread', 'Double Barreled', 'Spray and Pray',
    'Additional Equipment', 'Poisoning', 'Heavy', 'Medium', 'Reliable', 'Scoped', 'Lethal', 'Stun', 'Sweep', 'Knockdown',
]


def tokens(text, vocab):
    """Split text into known terms (longest first), each with any quantity/parenthetical after it.
    Returns None if some part isn't a known term."""
    out, pos, t = [], 0, text.strip()
    vocab = sorted(set(vocab), key=len, reverse=True)
    while pos < len(t):
        while pos < len(t) and t[pos] in ' ,':
            pos += 1
        if pos >= len(t):
            break
        for v in vocab:
            if t[pos:pos + len(v)].lower() == v.lower():
                end = pos + len(v)
                # the term must end at a word boundary (a quantity may follow straight away: "Boltsx3")
                m = re.match(r'(\s*(?:[x×]\s*\d+(?![\w])|\((?:[^()]|\([^()]*\))*\)?|\d+(?![\w/])))?', t[end:])
                if end < len(t) and t[end].isalnum() and not (m and m.group(1)):
                    continue
                end += len(m.group(1) or '')
                out.append((t[pos:pos + len(v)], t[pos + len(v):end]))
                pos = end
                break
        else:
            return None
    return out


def fmt_component(name, qty):
    # keep the quantity exactly as written ("x2", "× 2", "(3)"), right after its value
    return f'{name} {qty.strip()}'.strip()


def fix_components(value, vocab):
    segs = [s for s in re.split(r'\s*,\s*', value) if s.strip(' .')]  # drop stray "," and "." left at the end
    new = []
    for s in segs:
        if ' or ' in s or ' and ' in s.replace('Nuts and Bolts', '') or s.lower().startswith('harvested'):
            new.append(s.strip())
            continue
        tk = tokens(s, vocab)
        if tk and len(tk) > 1:
            new.extend(fmt_component(n, q) for n, q in tk)
        elif tk and len(tk) == 1:
            new.append(fmt_component(*tk[0]))
        else:
            new.append(s.strip())
    return ', '.join(new)


def fix_props(value):
    if len(value) > 140:
        return value
    segs = [s for s in re.split(r'\s*,\s*', value) if s.strip()]
    new = []
    for s in segs:
        tk = tokens(s, PROPS)
        if tk and len(tk) > 1:
            # keep each term exactly as written (e.g. "Equip Slots(+2)"), just separated
            pieces, pos = [], 0
            for n, r in tk:
                start = s.lower().find(n.lower(), pos)
                end = start + len(n) + len(r)
                pieces.append(s[start:end].strip())
                pos = end
            new.extend(pieces)
        else:
            new.append(s.strip())
    return ', '.join(new)


def vocabulary(items):
    vocab = collections.Counter()
    for i in items:
        if i['category'] == 'Crafting Materials':
            vocab[i['name']] += 1
        for k in COMP_FIELDS:
            for s in re.split(r'\s*,\s*', i['data'].get(k) or ''):
                s = re.sub(QTY + r'\s*$', '', s.strip()).strip()
                if s and len(s.split()) <= 4 and not s.lower().startswith('harvested'):
                    vocab[s] += 1
    words = {v for v in vocab}
    # schematics and parts named only inside run-on lists
    words |= {'Nuts & Bolts', 'Nuts and Bolts', 'Scrap Electronics', 'Scrap Metal', 'Scrap Pipe', 'Scrap Piping', 'Energy Cell',
              'Conductor', 'fuse', 'Capacitor', 'Vacuum Tube', 'Broken Pistol Parts', 'Broken Energy Weapon Parts', 'Leaf Blower',
              'Motorcycle Gas Tank', 'Rubber Tubing', 'Paint Gun', 'Pilot Light', 'Wonderglue', 'Drained Charge Pack',
              'Drained Microfusion Cell', 'Scrap Polymer'}
    words |= {i['name'] for i in items if i['category'] in ('Gear', 'Weapons', 'Ammunition', 'Crafting Materials')}
    return words


def schematics(value):
    """'"Gasket" Schematics', 'Gamma Gun Schematics', 'Reducer Schematic' as single terms."""
    return set(re.findall(r'(?:"[^"]+"|[A-Z][\w-]*(?: [A-Z][\w-]*){0,3}) Schematics?', value))


if __name__ == '__main__':
    path = sys.argv[1]
    items = json.load(open(path))
    vocab = vocabulary(items)
    changes = []
    for i in items:
        for k in COMP_FIELDS:
            v = i['data'].get(k)
            if isinstance(v, str) and v:
                new = fix_components(v, vocab | schematics(v))
                if new != v:
                    changes.append((i['name'], k, v, new)); i['data'][k] = new
        for k in ('craft skill', 'crafting skill'):
            v = i['data'].get(k)
            # "Repair 15 Archery 15" -> "Repair 15, Archery 15" (leave "10 Repair" style alone)
            if isinstance(v, str) and ',' not in v and re.match(r'^[A-Za-z]', v.strip()):
                new = re.sub(r'(\d+)\s+(?=[A-Za-z])', r'\1, ', v.strip())
                if new != v:
                    changes.append((i['name'], k, v, new)); i['data'][k] = new
        v = i['data'].get('properties')
        if isinstance(v, str) and v:
            new = fix_props(v)
            if new != v:
                changes.append((i['name'], 'properties', v, new)); i['data']['properties'] = new
    for c in changes:
        print(f'{c[0]} [{c[1]}]\n   {c[2]}\n-> {c[3]}')
    print(len(changes), 'changes')
    if '--write' in sys.argv:
        json.dump(items, open(path, 'w'), indent=2, ensure_ascii=False)
