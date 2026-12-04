"""Export the stat blocks in the Overseer's Handbook to database/data/npcs.json.

Usage:
    python tools/extract_handbook.py "Overseer's Handbook.xlsx" database/data
    php artisan db:seed --class=RulesSeeder

Reads the Creatures, Humanoids and NPCs tabs. Rows with only a name (placeholders you haven't
written yet) are skipped.
"""
import json
import re
import sys
from pathlib import Path

import openpyxl

SHEETS = {"NPCs": "Named NPC", "Humanoids": "Humanoid", "Creatures": "Creature"}
ABILITIES = "WILDCAPES"


def norm(header):
    return re.sub(r"\s+", " ", str(header or "")).strip().lower()


def text(value):
    if value is None:
        return None
    if isinstance(value, float) and value.is_integer():
        value = int(value)
    s = str(value).strip()
    return s or None


def lines(value):
    return [l.strip() for l in (text(value) or "").split("\n") if l.strip()]


def hit_locations(value):
    """'Head/2/14' (location/soak/hp) or 'Head/12' (location/hp)."""
    out = []
    for line in lines(value):
        parts = [p.strip() for p in line.split("/")]
        nums = [int(p) for p in parts[1:] if p.isdigit()]
        if not parts[0] or not nums:
            continue
        out.append({"label": parts[0], "soak": nums[0] if len(nums) > 1 else 0, "hp": nums[-1]})
    return out


def abilities(labels, scores):
    out = {}
    for label, score in zip(lines(labels), lines(scores)):
        key = label.rstrip(":").strip().upper()[:1]
        m = re.search(r"-?\d+", score)
        if key in ABILITIES and m:
            out[key] = int(m.group())
    return out


def skills(*values):
    out = {}
    for v in values:
        for line in lines(v):
            m = re.match(r"^([A-Za-z][A-Za-z ]+?)\s*:\s*(\d+)\s*%", line)
            if m:
                out[m.group(1).strip()] = int(m.group(2))
    return out


def extract(path):
    wb = openpyxl.load_workbook(path, data_only=True)
    blocks = []
    for sheet, category in SHEETS.items():
        if sheet not in wb.sheetnames:
            continue
        rows = list(wb[sheet].iter_rows(values_only=True))
        headers = [norm(h) for h in rows[0]]
        col = lambda row, *names: next((row[i] for i, h in enumerate(headers) if i < len(row) and h in names), None)
        for row in rows[1:]:
            name = text(col(row, "name"))
            filled = sum(1 for v in row if v not in (None, "", False, True))
            if not name or filled <= 3:
                continue
            blocks.append({
                "name": re.sub(r"\s+", " ", name),
                "category": category,
                "type": text(col(row, "type")),
                "cr": text(col(row, "xp/cr")),
                "data": {
                    "hit_points": text(col(row, "hit points", "hit points/soak")),
                    "hit_locations": hit_locations(col(row, "hit points", "hit points/soak")),
                    "ap": text(col(row, "ap")),
                    "movement": text(col(row, "movement")),
                    "defense": text(col(row, "defense dice")),
                    "size": text(col(row, "size")),
                    "abilities": abilities(col(row, "ab."), col(row, "ab. score")),
                    "skills": skills(col(row, "skills"), col(row, "combat skills"), col(row, "social skills"), col(row, "vocational skills")),
                    "skills_text": "\n".join(filter(None, [text(col(row, "skills")), text(col(row, "combat skills")), text(col(row, "social skills")), text(col(row, "vocational skills"))])) or None,
                    "traits": text(col(row, "traits, perks & abilities", "traits, perks, & abilities", "traits & perks")),
                    "attacks": text(col(row, "attacks", "attacks & actions")),
                    "loot": text(col(row, "loot")),
                },
            })
    return blocks


if __name__ == "__main__":
    src, dest = sys.argv[1], Path(sys.argv[2])
    data = extract(src)
    (dest / "npcs.json").write_text(json.dumps(data, indent=1, ensure_ascii=False), encoding="utf-8")
    counts = {}
    for b in data:
        counts[b["category"]] = counts.get(b["category"], 0) + 1
    print(f"Wrote {len(data)} stat blocks: {counts}")
