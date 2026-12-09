"""
Refresh the full Prom.ua characteristics of categories from a seller-cabinet export.

Prom has no public list of every characteristic of a category: the seller cabinet
exports them per category («Товари та послуги → Категорії → Експорт характеристик»,
/cms/category/export_attributes). A dump of those exports (attributes.json and
values.json, one row per characteristic / official value) is turned into:

    includes/marketplace/data/prom-attributes.tsv  every characteristic of a category
    includes/marketplace/data/prom-values.tsv      official values of the characteristics

Rows of prom-values.tsv for categories the dump does not have are kept.

Usage:
    python bin/update-prom-attributes.py path/to/dump-dir
"""

import datetime
import json
import os
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DATA = os.path.join(ROOT, 'includes', 'marketplace', 'data')
ATTRIBUTES = os.path.join(DATA, 'prom-attributes.tsv')
VALUES = os.path.join(DATA, 'prom-values.tsv')


def cell(value) -> str:
    return ' '.join(str('' if value is None else value).replace('\t', ' ').split())


def load(path: str) -> list:
    with open(path, encoding='utf-8') as handle:
        return json.load(handle)


def write_attributes(rows: list, stamp: str) -> int:
    seen = set()
    lines = []

    for row in rows:
        key = (cell(row['category_id']), cell(row['attribute_id']))

        if not key[0].isdigit() or not key[1] or key in seen:
            continue

        seen.add(key)
        lines.append((int(key[0]), '\t'.join([
            key[0],
            key[1],
            cell(row.get('attribute_name_uk')),
            cell(row.get('attribute_name_ru')),
            cell(row.get('attribute_type')),
            cell(row.get('measure_unit_uk')),
            cell(row.get('measure_unit_ru')),
        ])))

    lines.sort(key=lambda line: line[0])

    with open(ATTRIBUTES, 'w', encoding='utf-8', newline='\n') as out:
        out.write('# Prom.ua characteristics of categories: category_id<TAB>attribute_id<TAB>name_uk<TAB>name_ru<TAB>type<TAB>unit_uk<TAB>unit_ru. '
                  'Source: seller cabinet /cms/category/export_attributes (%s). Regenerate: bin/update-prom-attributes.py\n' % stamp)

        for _, line in lines:
            out.write(line + '\n')

    return len(lines)


def write_values(rows: list, categories: set) -> int:
    kept = []

    if os.path.exists(VALUES):
        with open(VALUES, encoding='utf-8') as handle:
            for line in handle:
                parts = line.rstrip('\n').split('\t')

                if line.startswith('#') or len(parts) < 7 or parts[0] in categories:
                    continue

                kept.append((int(parts[0]) if parts[0].isdigit() else 0, line.rstrip('\n')))

    seen = set()
    lines = list(kept)

    for row in rows:
        key = (cell(row['category_id']), cell(row['attribute_id']), cell(row['value_id']))

        if not key[0].isdigit() or not key[2] or key in seen:
            continue

        seen.add(key)
        lines.append((int(key[0]), '\t'.join([
            key[0],
            key[1],
            cell(row.get('attribute_name_uk')),
            cell(row.get('attribute_name_ru')),
            key[2],
            cell(row.get('value_uk')),
            cell(row.get('value_ru')),
        ])))

    lines.sort(key=lambda line: line[0])

    with open(VALUES, 'w', encoding='utf-8', newline='\n') as out:
        out.write('# category_id\tattribute_id\tattribute_name_uk\tattribute_name_ru\tvalue_id\tvalue_uk\tvalue_ru\n')

        for _, line in lines:
            out.write(line + '\n')

    return len(lines)


def main() -> None:
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)

    source = sys.argv[1]
    meta = load(os.path.join(source, 'meta.json')) if os.path.exists(os.path.join(source, 'meta.json')) else {}
    stamp = str(meta.get('downloaded_at') or datetime.date.today().isoformat())[:10]
    attributes = load(os.path.join(source, 'attributes.json'))
    values = load(os.path.join(source, 'values.json'))
    categories = {cell(row['category_id']) for row in attributes}

    print('characteristics: %d' % write_attributes(attributes, stamp))
    print('official values: %d' % write_values(values, categories))


if __name__ == '__main__':
    main()
