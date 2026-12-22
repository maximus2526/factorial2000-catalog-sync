"""
Refresh includes/marketplace/data/google-taxonomy.tsv from Google's product taxonomy.

Google publishes the categories behind google_product_category as a text file with
"id - path" lines. There is no Ukrainian edition (uk-UA answers 404), so the plugin
ships the English one: its paths are also what Google accepts as a text value in any
country. Run this when Google releases a new version (the first line has its date).

Usage:
    python bin/update-google-taxonomy.py [path/to/taxonomy-with-ids.en-US.txt]

Without an argument the file is downloaded.
"""

import os
import re
import sys
import urllib.request

SOURCE = 'https://www.google.com/basepages/producttype/taxonomy-with-ids.en-US.txt'
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
TARGET = os.path.join(ROOT, 'includes', 'marketplace', 'data', 'google-taxonomy.tsv')

# A much shorter list means a broken download, not a new version.
MIN_ROWS = 5000


def load() -> str:
    if len(sys.argv) > 1:
        with open(sys.argv[1], encoding='utf-8-sig') as source:
            return source.read()

    request = urllib.request.Request(SOURCE, headers={'User-Agent': 'Mozilla/5.0'})

    with urllib.request.urlopen(request, timeout=120) as response:
        return response.read().decode('utf-8-sig')


def main() -> None:
    version = 'unknown'
    rows = {}

    for line in load().splitlines():
        line = line.strip()

        if line.startswith('#'):
            found = re.search(r'Version:\s*(\S+)', line)
            version = found.group(1) if found else version
            continue

        if not line:
            continue

        match = re.match(r'^(\d+) - (.+)$', line)

        if not match:
            sys.exit('Unexpected line: %r' % line)

        cid = int(match.group(1))

        if cid in rows:
            sys.exit('Duplicate id: %d' % cid)

        rows[cid] = match.group(2).replace('\t', ' ')

    if len(rows) < MIN_ROWS:
        sys.exit('Only %d categories found, the data file is left as it was.' % len(rows))

    with open(TARGET, 'w', encoding='utf-8', newline='\n') as out:
        out.write('# Google product taxonomy: id<TAB>path. Source: %s (version %s). Regenerate: bin/update-google-taxonomy.py\n'
                  % (SOURCE, version))

        for cid, path in rows.items():
            out.write('%d\t%s\n' % (cid, path))

    print('%d categories, version %s -> %s' % (len(rows), version, TARGET))


if __name__ == '__main__':
    main()
