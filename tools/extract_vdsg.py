"""Turn the VDSG workbook into JSON seed files for the D100 app.

usage: python3 -I extract_vdsg.py <vdsg.xlsx> <out-dir>
Writes skills.json, origins.json, traits.json, perks.json, mutations.json, items.json.
"""
import datetime
import json
import re
import sys

import openpyxl

src, out = sys.argv[1], sys.argv[2]
wb = openpyxl.load_workbook(src, data_only=True)


def clean(v):
    if v is None:
        return None
    if isinstance(v, datetime.datetime):  # "1-3" style ranges that Sheets stored as dates
        return f"{v.month}-{v.day}"
    if isinstance(v, float):
        return int(v) if v.is_integer() else v
    s = str(v).replace("\r", "").strip()
    return s or None


def oneline(s):
    """Join hand-wrapped lines (the sheet wraps text manually at ~50 chars)."""
    if s is None:
        return None
    paras = re.split(r"\n\s*\n", s)
    return "\n\n".join(re.sub(r"\s*\n\s*", " ", p).strip() for p in paras).strip()


def keep_modifiers(name, data):
    """Carry hand-written stat modifiers over from the existing JSON file (matched by name)."""
    try:
        with open(f"{out}/{name}.json") as f:
            old = {d["name"]: d.get("modifiers") for d in json.load(f)}
    except FileNotFoundError:
        return
    for d in data:
        d["modifiers"] = old.get(d["name"])


def dump(name, data):
    with open(f"{out}/{name}.json", "w") as f:
        json.dump(data, f, indent=2, ensure_ascii=False)
    print(f"{name}: {len(data)}")


# ---------------------------------------------------------------- skills
ABBR = {"Willpower": "W", "Intelligence": "I", "Luck": "L", "Dexterity": "D", "Charisma": "C",
        "Agility": "A", "Perception": "P", "Endurance": "E", "Strength": "S"}
skills, cat = [], None
for row in wb["Rules"].iter_rows(values_only=True):
    a, b = clean(row[0]), clean(row[1]) if len(row) > 1 else None
    if a in ("Combat skills", "Vocational Skills"):
        cat = "combat" if a.startswith("Combat") else "vocational"
        continue
    if cat and a and b and "+" in str(b):
        parts = [p.strip().title() for p in str(b).split("+")]
        if all(p in ABBR for p in parts):
            name = "Handguns" if a == "Hand Guns" else a
            if name == "Knowledge":
                continue  # knowledge areas come from origins
            skills.append({"name": name, "category": cat, "abilities": [ABBR[p] for p in parts]})
    elif cat and a == "Combat Rules":
        break
dump("skills", skills)

# ---------------------------------------------------------------- origins
ws = wb["Origins"]
col = [clean(r[0]) for r in ws.iter_rows(values_only=True)]
HEADERS = ("bonus tag", "knowledge", "feature", "starting")
origins, i = [], 0
while i < len(col):
    v = col[i]
    nxt = [col[j] for j in range(i + 1, min(i + 5, len(col)))]
    is_name = v and len(v) < 40 and "." not in v and not any(v.lower().startswith(h) for h in HEADERS) and any(
        (n or "").lower().startswith("bonus tag") for n in nxt[1:4])
    if is_name and v.lower() != "origins":
        o = {"name": v.strip().title() if v.islower() else v.strip(), "description": None,
             "tag_skills": [], "knowledge": [], "feature": None, "starting_items": None}
        j, current = i + 1, "description"
        while j < len(col):
            w = col[j]
            nxt2 = [col[k] for k in range(j + 1, min(j + 5, len(col)))]
            if w and len(w) < 40 and "." not in w and not any(w.lower().startswith(h) for h in HEADERS) and any(
                    (n or "").lower().startswith("bonus tag") for n in nxt2[1:4]):
                break
            if w:
                low = w.lower()
                if low.startswith("bonus tag"):
                    current = "tag"
                elif low.startswith("knowledge"):
                    current = "knowledge"
                elif low.startswith("feature"):
                    current = "feature"
                elif low.startswith("starting"):
                    current = "items"
                elif current == "description":
                    o["description"] = oneline(w)
                elif current == "tag":
                    o["tag_skills"] = [s.strip() for s in re.split(r",|\bor\b", w) if s.strip()]
                elif current == "knowledge":
                    for part in re.split(r"(?<=[.\s])\s*(?=[A-Z][\w\- ]{2,25};)", oneline(w)):
                        part = part.strip()
                        if ";" in part:
                            n, d = part.split(";", 1)
                            o["knowledge"].append({"name": n.strip(), "description": d.strip()})
                        elif part:
                            o["knowledge"].append({"name": part.strip(), "description": ""})
                elif current == "feature":
                    o["feature"] = oneline(w)
                elif current == "items":
                    o["starting_items"] = oneline(w)
            j += 1
        origins.append(o)
        i = j
        continue
    i += 1
dump("origins", origins)

# ---------------------------------------------------------------- traits
traits = []
for r in list(wb["Traits"].iter_rows(values_only=True))[1:]:
    name, req, eff = (clean(x) for x in (r[0], r[1], r[2]))
    if name and eff:
        traits.append({"name": name, "requirements": None if req in (None, "-") else oneline(req),
                       "description": oneline(eff)})
keep_modifiers("traits", traits)
dump("traits", traits)

# ---------------------------------------------------------------- perks
perks = []
for r in list(wb["Perks"].iter_rows(values_only=True))[1:]:
    vals = [clean(x) for x in r[:7]]
    if not vals[0] or not vals[6]:
        continue
    lvl = vals[2]
    perks.append({"name": vals[0], "tree": vals[1], "level": int(lvl) if isinstance(lvl, (int, float)) else 1,
                  "ability_requirement": vals[3] if vals[3] not in ("-",) else None,
                  "skill_requirement": vals[4] if vals[4] not in ("-",) else None,
                  "misc_requirement": vals[5] if vals[5] not in ("-",) else None,
                  "description": oneline(vals[6])})
dump("perks", perks)

# ---------------------------------------------------------------- mutations
muts = []
for r in list(wb["Mutations"].iter_rows(values_only=True))[1:]:
    roll, name, eff, desc = (clean(x) for x in (r[0], r[1], r[2], r[3] if len(r) > 3 else None))
    if name and name != "None":
        muts.append({"roll": roll, "name": name.strip(), "effects": oneline(eff) if eff and eff != "-" else None,
                     "description": oneline(desc)})
keep_modifiers("mutations", muts)
dump("mutations", muts)

# ---------------------------------------------------------------- items
def money(v):
    if v is None:
        return None
    m = re.search(r"[\d,.]+", str(v))
    if not m:
        return None
    try:
        return float(m.group().replace(",", ""))
    except ValueError:
        return None


ITEM_TABS = ["Weapons", "Apparel", "Gear", "Ammunition", "Chems", "Remedies", "Drinks", "Food", "Poison",
             "Crafting Materials", "Weapon & Armour Mods", "Robot Parts"]
items, seen = [], set()
for tab in ITEM_TABS:
    rows = [[clean(c) for c in r] for r in wb[tab].iter_rows(values_only=True)]
    header, section = None, None
    for idx, r in enumerate(rows):
        if not any(r):
            continue
        low = [str(c).lower() if c else "" for c in r]
        if any(x in ("value", "val", "value ") for x in low[1:4]):
            header = low
            if tab == "Weapons":
                order = ["Integrated", "Archery", "Handguns", "Long Guns", "Big Guns", "Unarmed", "Melee", "Explosives"]
                wcount = sum(1 for rr in rows[:idx + 1] if rr[1] and str(rr[1]).strip().lower() in ("value", "val"))
                section = order[min(wcount, len(order)) - 1]
            else:
                first = (r[0] or "").strip()
                section = re.sub(r"\s*names?$", "", first, flags=re.I).strip() or tab
                if section.lower() in ("column 1", "name", "food", "drink", "chem", "poison", "junk", "remedies", "ammo", "gear", "mod"):
                    section = tab
            continue
        if not header or not r[0]:
            continue
        name = r[0].strip()
        vi = next(k for k, h in enumerate(header) if h.strip() in ("value", "val"))
        si = next((k for k, h in enumerate(header) if h.strip() in ("space", "spc")), None)
        if all(c is None for c in r[1:]):
            continue  # a sub-heading or a name with no stats yet
        data = {}
        for k, h in enumerate(header):
            if k == 0 or k >= len(r) or r[k] is None or not h:
                continue
            if k in (vi, si):
                continue
            data[oneline(h).strip().rstrip(":")] = oneline(str(r[k]))
        key = (tab, name.lower())
        if key in seen:
            continue
        seen.add(key)
        items.append({"name": name, "category": tab, "section": section,
                      "value": money(r[vi]), "space": money(r[si]) if si is not None else None,
                      "data": data})
dump("items", items)
