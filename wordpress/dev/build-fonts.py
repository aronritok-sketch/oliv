#!/usr/bin/env python3
"""Self-hosted web fonts for the theme (SEO round, 28 December 2026: the page no longer waits for fonts.googleapis.com
and fonts.gstatic.com – two extra connections on a phone – and visitors' addresses no longer go to Google).

Downloads the latin and latin-ext woff2 files of Anton, Cabin (normal and italic, 400–700) and Quicksand (400–700) from
Google Fonts (SIL Open Font License, the licence text: assets/fonts/OFL.txt) and writes assets/fonts/fonts.json: the
@font-face rules per family with the local file names, which the theme prints inline (oy_font_faces()).
Run again only to refresh the fonts: python3 wordpress/dev/build-fonts.py
"""
import json, os, re, urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, 'olivia-yoga', 'assets', 'fonts')
UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36'
FAMILIES = {
    'Anton': 'Anton',
    'Cabin': 'Cabin:ital,wght@0,400..700;1,400..700',
    'Quicksand': 'Quicksand:wght@400..700',
}
KEEP = ('latin-ext', 'latin')


def get(url):
    req = urllib.request.Request(url, headers={'User-Agent': UA})
    with urllib.request.urlopen(req, timeout=60) as r:
        return r.read()


def main():
    os.makedirs(OUT, exist_ok=True)
    out = {}
    for fam, spec in FAMILIES.items():
        css = get('https://fonts.googleapis.com/css2?family=' + spec + '&display=swap').decode()
        faces = []
        for subset, body in re.findall(r'/\*\s*([a-z-]+)\s*\*/\s*@font-face\s*{(.*?)}', css, re.S):
            if subset not in KEEP:
                continue
            style = re.search(r'font-style:\s*(\w+)', body).group(1)
            weight = re.search(r'font-weight:\s*([\d ]+);', body).group(1).strip()
            src = re.search(r'url\((https://[^)]+\.woff2)\)', body).group(1)
            rng = re.search(r'unicode-range:\s*([^;]+);', body).group(1).strip()
            name = '%s-%s-%s.woff2' % (fam.lower(), style, subset)
            with open(os.path.join(OUT, name), 'wb') as f:
                f.write(get(src))
            faces.append({'style': style, 'weight': weight, 'file': name, 'range': rng})
        if not faces:
            raise SystemExit('no faces for ' + fam)
        out[fam] = faces
    with open(os.path.join(OUT, 'fonts.json'), 'w', encoding='utf-8') as f:
        json.dump(out, f, indent=1)
        f.write('\n')
    print(json.dumps({k: [x['file'] for x in v] for k, v in out.items()}, indent=1))


if __name__ == '__main__':
    main()
