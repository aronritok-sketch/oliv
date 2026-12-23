#!/usr/bin/env python3
"""The studio's looks (kérés a chatből, 2026-12-23: „Lehessen választani 1-2 féle arculatot a hathaflown belül az
adminban is nekik! … Jógastúdióknál és oktatóknál inkább a bézs és minimalista földszínek jönnek be.”).

Every stylesheet the guests and the studio see is copied once per look with its colours swapped, so the cascade stays
exactly as it is and no vivid colour is left behind:

    olivia-yoga/assets/{site,online}.css   ->  olivia-yoga/assets/looks/{site,online}-<look>.css
    olivia-studio/assets/{oys,hub}.css     ->  olivia-studio/assets/looks/{oys,hub}-<look>.css

How a colour is swapped (hex, %23hex in data URIs, rgb()/rgba() – the alpha stays):
  1. the palette's own colours: by hand, from TABLE (the token values a designer chose);
  2. status colours (paid green, warning brown, error red, Facebook blue) and pure greys stay (KEEP);
  3. anything else: in OKLCH, the hue moves into the look's family (greens and teals → the look's dark, pinks → its
     accent, yellows → ochre, peach → sand …) with less chroma, the lightness stays.

    python3 dev/build-looks.py          # writes the files
    python3 dev/build-looks.py --check  # exit 1 if a written file is out of date (the tests run this)
"""
import math
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SOURCES = [
    ('olivia-yoga/assets/site.css', 'olivia-yoga/assets/looks/site-{}.css'),
    ('olivia-yoga/assets/online.css', 'olivia-yoga/assets/looks/online-{}.css'),
    ('olivia-yoga/assets/wp.css', 'olivia-yoga/assets/looks/wp-{}.css'),
    ('olivia-studio/assets/oys.css', 'olivia-studio/assets/looks/oys-{}.css'),
    ('olivia-studio/assets/hub.css', 'olivia-studio/assets/looks/hub-{}.css'),
    ('olivia-studio/assets/feedback.css', 'olivia-studio/assets/looks/feedback-{}.css'),
]

# Status colours keep their meaning in every look.
KEEP = {
    '1D8A5B', '1D6B45', 'E3F4EA', 'BFE3CF', '1D6B3A', '4ADE80', '00602B', 'D7F0DD',  # paid, here, done, live
    'E5484D', 'F05A5F', 'B3261E', 'FFA3A6', 'FFB7B9', 'B32D2E', '8A3A52',            # errors, the red record dot
    '7A4B00', '8A4B00', '6B4A00', '8A3B12',                                          # warning text
    '1877F2',                                                                        # Facebook
}

LOOKS = {
    # Homok: sand paper, espresso, terracotta, caramel, muted ochre, sage
    'sand': {
        'neutral_hue': 70,
        'families': {'green': (60, .55), 'red': (42, .55), 'orange': (62, .5), 'yellow': (82, .45), 'blue': (110, .3), 'purple': (50, .45)},
        'table': {
            # online palette (oliviajoga.online)
            '002E2C': '3B3129', '002220': '2C241E', '013220': '3B3129', '072624': '2A221C', '1E3432': '3D342D',
            '4D5F5D': '6B5F55', '4B5B59': '6B5F55', '4A5A50': '6B5F55', '3E7C64': '7D8C6E',
            'DB2E5C': '9E5A3C', 'D92B86': '9E5A3C', 'E63462': 'B8704F', 'B5214A': '84472D',
            'FFDF22': 'E6CFA7', 'C9A400': 'B08A45', 'EBC400': 'C9A35E', 'FFF4C2': 'F3E9D2', '4A3A0A': '4A3A22',
            'FFAC81': 'D9B79A', 'F7934C': 'C98B5E', 'FFE2CC': 'F1E4D6', 'FCE4EA': 'EFD9CC', 'FFF3EA': 'F7EEE5', 'FFD2B8': 'E6CDB8',
            'F0EDEE': 'F4EEE6', 'FAF8F9': 'FBF8F3', 'DEE5D3': 'E4E6DA', 'DAFFEF': 'EEEDE4', '9ED8DB': 'B9BFAE',
            '2E9E74': '7D8C6E', '3E9C78': '7D8C6E', '6FA085': '8A9A7B', '5E8F72': '7D8C6E', 'A9BFA0': 'B9C2A8',
            'BFCEB9': 'C9CDBA', 'E3EBDF': 'E7E8DD', '12231A': '2A221C',
            # the Hub
            '0D4441': '4A3D33', 'FFC94A': 'E6CFA7', 'F7F3EE': 'F4EEE6', '5D6B64': '6B5F55', 'FDEEF2': 'F4E6DC',
            'F3C3D0': 'E2C3AE', 'FFE3D4': 'F1E4D6', 'E7EFE9': 'ECE8DF',
            # the shared palette (site.css)
            '2B5036': '3B3129', '1B3324': '2C241E', '5B8560': '7D8C6E', 'DEE7D6': 'E7E4D8', 'F3F2EC': 'F4EEE6',
            'FBFBF8': 'FBF8F3', '26352B': '3D342D', '53635A': '6B5F55', 'C6A3EE': 'D9B79A', 'ECE1FA': 'F1E4D6',
            'FF72B6': 'B8704F', 'FFE0EE': 'EFD9CC', 'B51F6F': '84472D', 'B81E70': '84472D', 'FF8C42': 'C98B5E',
            'E6EEE1': 'E4E6DA',
        },
    },
    # Föld: stone paper, olive, clay, rust, ochre
    'earth': {
        'neutral_hue': 95,
        'families': {'green': (125, .8), 'red': (40, .7), 'orange': (58, .6), 'yellow': (88, .6), 'blue': (140, .35), 'purple': (45, .5)},
        'table': {
            '002E2C': '3A4430', '002220': '2B3223', '013220': '3A4430', '072624': '232820', '1E3432': '343A2D',
            '4D5F5D': '5E6555', '4B5B59': '5E6555', '4A5A50': '5E6555', '3E7C64': '6B7B56',
            'DB2E5C': 'A2502D', 'D92B86': 'A2502D', 'E63462': 'C2663F', 'B5214A': '873F22',
            'FFDF22': 'D9C27E', 'C9A400': 'A7852E', 'EBC400': 'BF9A3C', 'FFF4C2': 'F1E6C8', '4A3A0A': '45391A',
            'FFAC81': 'D7A77E', 'F7934C': 'B97A4E', 'FFE2CC': 'EFE0D0', 'FCE4EA': 'F0DCCF', 'FFF3EA': 'F6EDE3', 'FFD2B8': 'E4C8AE',
            'F0EDEE': 'EEEBE3', 'FAF8F9': 'F8F6F1', 'DEE5D3': 'DFE3D3', 'DAFFEF': 'E8EBDF', '9ED8DB': 'AEB99E',
            '2E9E74': '6B7B56', '3E9C78': '6B7B56', '6FA085': '7F8E69', '5E8F72': '6B7B56', 'A9BFA0': 'B4BE9F',
            'BFCEB9': 'C6CCB6', 'E3EBDF': 'E3E6D8', '12231A': '232820',
            '0D4441': '4A5640', 'FFC94A': 'D9C27E', 'F7F3EE': 'EEEBE3', '5D6B64': '5E6555', 'FDEEF2': 'F2E4DA',
            'F3C3D0': 'E0BFA8', 'FFE3D4': 'EFE0D0', 'E7EFE9': 'E5E8DC',
            '2B5036': '3A4430', '1B3324': '2B3223', '5B8560': '6B7B56', 'DEE7D6': 'E3E6D8', 'F3F2EC': 'EEEBE3',
            'FBFBF8': 'F8F6F1', '26352B': '343A2D', '53635A': '5E6555', 'C6A3EE': 'D7A77E', 'ECE1FA': 'EFE0D0',
            'FF72B6': 'C2663F', 'FFE0EE': 'F0DCCF', 'B51F6F': '873F22', 'B81E70': '873F22', 'FF8C42': 'B97A4E',
            'E6EEE1': 'DFE3D3',
        },
    },
}


# ---- OKLab / OKLCH ----
def _lin(c):
    return c / 12.92 if c <= 0.04045 else ((c + 0.055) / 1.055) ** 2.4


def _gam(c):
    return 12.92 * c if c <= 0.0031308 else 1.055 * c ** (1 / 2.4) - 0.055


def to_oklch(hx):
    r, g, b = [_lin(int(hx[i:i + 2], 16) / 255) for i in (0, 2, 4)]
    l = (0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b) ** (1 / 3)
    m = (0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b) ** (1 / 3)
    s = (0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b) ** (1 / 3)
    L = 0.2104542553 * l + 0.7936177850 * m - 0.0040720468 * s
    a = 1.9779984951 * l - 2.4285922050 * m + 0.4505937099 * s
    bb = 0.0259040371 * l + 0.7827717662 * m - 0.8086757660 * s
    return L, math.hypot(a, bb), math.degrees(math.atan2(bb, a)) % 360


def _rgb(L, C, H):
    a, b = C * math.cos(math.radians(H)), C * math.sin(math.radians(H))
    l = (L + 0.3963377774 * a + 0.2158037573 * b) ** 3
    m = (L - 0.1055613458 * a - 0.0638541728 * b) ** 3
    s = (L - 0.0894841775 * a - 1.2914855480 * b) ** 3
    return (4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s,
            -1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s,
            -0.0041960863 * l - 0.7034186147 * m + 1.7076147010 * s)


def from_oklch(L, C, H):
    while True:  # into sRGB: less chroma until it fits
        rgb = _rgb(L, C, H)
        if all(-1e-4 <= v <= 1 + 1e-4 for v in rgb) or C < 1e-4:
            break
        C *= 0.96
    return ''.join('%02X' % round(min(1, max(0, _gam(min(1, max(0, v))))) * 255) for v in rgb)


def family(h):
    if 120 <= h < 230:
        return 'green'
    if 230 <= h < 280:
        return 'blue'
    if 280 <= h < 330:
        return 'purple'
    if 75 <= h < 120:
        return 'yellow'
    if 30 <= h < 75:
        return 'orange'
    return 'red'


def swap(hx, look):
    hx = hx.upper()
    spec = LOOKS[look]
    if hx in spec['table']:
        return spec['table'][hx]
    if hx in KEEP:
        return hx
    L, C, H = to_oklch(hx)
    if C < 0.004:
        return hx  # white, black, pure greys
    if C < 0.035:
        return from_oklch(L, C, spec['neutral_hue'])  # the tinted greys take the look's warmth
    hue, keep = spec['families'][family(H)]
    return from_oklch(L, C * keep, hue)


HEX = re.compile(r'(#|%23)([0-9a-fA-F]{6}|[0-9a-fA-F]{3})(?![0-9a-zA-Z])')
RGB = re.compile(r'rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*([,)])')


def recolour(css, look):
    def hexrep(m):
        h = m.group(2)
        full = ''.join(c * 2 for c in h) if len(h) == 3 else h
        new = swap(full, look)
        if new == full.upper():
            return m.group(0)
        return m.group(1) + (new if h.isupper() or len(h) == 3 else new.lower())

    def rgbrep(m):
        full = '%02X%02X%02X' % tuple(int(x) for x in m.group(1, 2, 3))
        new = swap(full, look)
        if new == full:
            return m.group(0)
        r, g, b = (int(new[i:i + 2], 16) for i in (0, 2, 4))
        head = m.group(0)[:m.group(0).index('(') + 1]
        return '%s%d, %d, %d%s' % (head, r, g, b, m.group(4))

    # attribute selectors ([fill="#D92B86"] matches the logo's own markup) are left exactly as they are
    parts = re.split(r'(\[[^\]\n]*\])', css)
    out = ''.join(p if i % 2 else RGB.sub(rgbrep, HEX.sub(hexrep, p)) for i, p in enumerate(parts))
    note = '/* GENERATED by dev/build-looks.py from the stylesheet beside this folder – the „%s” look. Do not edit by hand. */\n' % look
    return note + out


# Colours written in PHP (the emails, the login page): their swaps in one JSON file the plugin reads (oys_look_hex)
PHP_DIRS = ['olivia-studio/includes', 'olivia-yoga/inc', 'olivia-yoga']
COLOURS = 'olivia-studio/assets/looks/colours.json'


def colour_map():
    found = set()
    for src, _ in SOURCES:
        found |= {m.group(2) for m in HEX.finditer(open(os.path.join(ROOT, src), encoding='utf-8').read())}
    for d in PHP_DIRS:
        for root, dirs, files in os.walk(os.path.join(ROOT, d)):
            if d == 'olivia-yoga' and root != os.path.join(ROOT, d):
                continue
            for fn in files:
                if fn.endswith('.php'):
                    found |= {m.group(2) for m in HEX.finditer(open(os.path.join(root, fn), encoding='utf-8').read())}
    full = sorted({(''.join(c * 2 for c in h) if len(h) == 3 else h).upper() for h in found})
    out = {}
    for look in LOOKS:
        out[look] = {h: swap(h, look) for h in full if swap(h, look) != h}
    import json
    return json.dumps(out, indent=0, sort_keys=True) + '\n'


def main():
    check = '--check' in sys.argv
    stale = []
    path = os.path.join(ROOT, COLOURS)
    new = colour_map()
    if (open(path, encoding='utf-8').read() if os.path.exists(path) else None) != new:
        stale.append(COLOURS)
        if not check:
            os.makedirs(os.path.dirname(path), exist_ok=True)
            with open(path, 'w', encoding='utf-8') as f:
                f.write(new)
    for src, dst in SOURCES:
        css = open(os.path.join(ROOT, src), encoding='utf-8').read()
        for look in LOOKS:
            path = os.path.join(ROOT, dst.format(look))
            new = recolour(css, look)
            old = open(path, encoding='utf-8').read() if os.path.exists(path) else None
            if old != new:
                stale.append(os.path.relpath(path, ROOT))
                if not check:
                    os.makedirs(os.path.dirname(path), exist_ok=True)
                    with open(path, 'w', encoding='utf-8') as f:
                        f.write(new)
    if check:
        if stale:
            print('out of date:', ', '.join(stale))
            sys.exit(1)
        print('looks up to date')
    else:
        print('written:', ', '.join(stale) if stale else 'nothing changed')


if __name__ == '__main__':
    main()
