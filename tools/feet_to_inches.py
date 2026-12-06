"""Convert distances in feet to tabletop inches in the rules data (5 feet = 1 inch).

Usage:
    python tools/feet_to_inches.py database/data            # preview
    python tools/feet_to_inches.py database/data --write    # change the files
    php artisan db:seed --class=RulesSeeder

"5ft" -> 1", "30 feet" -> 6", "10-foot radius" -> 2" radius, "blast (20/100ft)" -> blast (4"/20").
Running it again on converted files changes nothing.
"""
import json
import re
import sys
from pathlib import Path

FT = r'(?:ft|feet|foot)(?![a-z])'  # a period after "ft" is kept: it usually ends the sentence
NUM = r'\d[\d,]*(?:\.\d+)?'


def inches(feet: str) -> str:
    n = float(feet.replace(',', '')) / 5
    return f'{int(n)}"' if n.is_integer() else f'{round(n, 1)}"'


def convert(text: str) -> str:
    # typo seen in the robot parts: 1"ft/1ap -> 1"/1ap
    text = re.sub(r'(\d)"\s*ft', r'\1"', text)
    # "20/100ft" (both numbers in feet) -> 4"/20"
    text = re.sub(rf'({NUM})\s*/\s*({NUM})\s*{FT}', lambda m: f'{inches(m[1])}/{inches(m[2])}', text, flags=re.I)
    # walking speeds that also mention the old grid: "5 ft (1 hex) per AP" -> 1" per AP
    text = re.sub(rf'({NUM})\s*-?\s*{FT}\s*\(\d+ hex(?:es)?\)', lambda m: inches(m[1]), text, flags=re.I)
    # everything else: "5ft", "30 ft", "30 feet", "10-foot"
    return re.sub(rf'({NUM})\s*-?\s*{FT}', lambda m: inches(m[1]), text, flags=re.I)


def walk(value, changes, where):
    if isinstance(value, str):
        new = convert(value)
        if new != value:
            changes.append((where, value, new))
        return new
    if isinstance(value, list):
        return [walk(v, changes, where) for v in value]
    if isinstance(value, dict):
        return {k: walk(v, changes, f"{where} > {k}") for k, v in value.items()}
    return value


if __name__ == '__main__':
    folder = Path(sys.argv[1])
    total = 0
    for path in sorted(folder.glob('*.json')):
        raw = path.read_text(encoding='utf-8')
        indent = len(raw.splitlines()[1]) - len(raw.splitlines()[1].lstrip()) if raw.count('\n') > 1 else 2
        data = json.loads(raw)
        changes = []
        data = [walk(row, changes, f"{path.name}: {row.get('name') or row.get('key')}") for row in data]
        for where, old, new in changes:
            print(f'{where}\n   {old[:300]}\n-> {new[:300]}')
        total += len(changes)
        if changes and '--write' in sys.argv:
            path.write_text(json.dumps(data, indent=indent, ensure_ascii=False) + ('\n' if raw.endswith('\n') else ''), encoding='utf-8')
    print(total, 'values changed')
