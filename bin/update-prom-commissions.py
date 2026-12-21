"""
Refresh includes/marketplace/data/prom-prosale-commissions.tsv from Prom's official
ProSale commission table (Google Sheets linked from support.prom.ua).

Columns in output TSV:
    id<TAB>standard<TAB>econom<TAB>more_sales<TAB>turbo

All percentages are plain decimals without '%' (e.g. 15.5 means 15.5%).

Usage:
    python bin/update-prom-commissions.py [path/to/commissions.csv]
"""

import csv
import datetime
import io
import os
import sys
import urllib.request

SOURCE = (
    'https://docs.google.com/spreadsheets/d/'
    '1mQ86nxmPTsEj23MAAu4bGn4iKtaX-yEIiKefu4SqvkA/export?format=csv&gid=688167001'
)
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
TARGET = os.path.join(ROOT, 'includes', 'marketplace', 'data', 'prom-prosale-commissions.tsv')


def parse_pct(raw: str) -> str:
    s = (raw or '').strip().replace('%', '').replace(',', '.').strip()
    if not s:
        return ''
    try:
        val = float(s)
    except ValueError:
        return ''
    if val < 0:
        return ''
    # Strip trailing zeros nicely (e.g. 15.00 -> 15, 12.50 -> 12.5, 9.31 -> 9.31)
    return ('%.2f' % val).rstrip('0').rstrip('.')


def load_csv_text(path: str | None) -> str:
    if path:
        with open(path, encoding='utf-8-sig') as fh:
            return fh.read()
    req = urllib.request.Request(SOURCE, headers={'User-Agent': 'Mozilla/5.0'})
    with urllib.request.urlopen(req, timeout=60) as resp:
        return resp.read().decode('utf-8-sig', 'replace')


def main() -> None:
    src_path = sys.argv[1] if len(sys.argv) > 1 else None
    text = load_csv_text(src_path)
    reader = csv.reader(io.StringIO(text))

    header_idx = None
    col_id = col_econ = col_std = col_more = col_turbo = None
    rows: dict[int, tuple[str, str, str, str]] = {}

    for idx, row in enumerate(reader):
        if header_idx is None:
            lower = [c.strip().lower() for c in row]
            if 'id категорії' in lower and 'єдина комісія' in lower:
                header_idx = idx
                col_id = lower.index('id категорії')
                col_std = lower.index('єдина комісія')
                col_econ = next((i for i, c in enumerate(lower) if 'економ' in c), None)
                col_more = next((i for i, c in enumerate(lower) if 'більше продажів' in c), None)
                col_turbo = next((i for i, c in enumerate(lower) if 'турбо' in c and 'перехід' not in c), None)
            continue

        if len(row) <= max(col_id, col_std):
            continue

        raw_id = row[col_id].strip()
        if not raw_id.isdigit():
            continue

        std = parse_pct(row[col_std])
        if not std:
            continue

        econ = parse_pct(row[col_econ]) if col_econ is not None and len(row) > col_econ else ''
        more = parse_pct(row[col_more]) if col_more is not None and len(row) > col_more else ''
        turbo = parse_pct(row[col_turbo]) if col_turbo is not None and len(row) > col_turbo else ''
        rows[int(raw_id)] = (std, econ, more, turbo)

    if not rows:
        sys.exit('No commission rows parsed from source.')

    os.makedirs(os.path.dirname(TARGET), exist_ok=True)
    with open(TARGET, 'w', encoding='utf-8', newline='\n') as out:
        out.write(
            '# Prom.ua ProSale commissions (%%): id<TAB>standard<TAB>econom<TAB>more_sales<TAB>turbo. '
            'Source: support.prom.ua Google Sheet (%s). Regenerate: bin/update-prom-commissions.py\n'
            % datetime.date.today().isoformat()
        )
        for cid in sorted(rows):
            std, econ, more, turbo = rows[cid]
            out.write('%d\t%s\t%s\t%s\t%s\n' % (cid, std, econ, more, turbo))

    print('%d category commissions -> %s' % (len(rows), TARGET))


if __name__ == '__main__':
    main()
