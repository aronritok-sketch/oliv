#!/usr/bin/env python3
"""Minified copies of the front-end stylesheets (SEO round, 28 December 2026).

The pages load four stylesheets before the first text; written out with comments they were ~90 KB gzipped, minified
~55 KB. The readable files stay the source: edit them, then run

    python3 -m pip install rcssmin   # once
    python3 wordpress/dev/build-min.py

Each copy starts with the SHA-1 of its source (/*! oy-min sha1:… */). The theme and the plugin serve the .min.css when it
exists (oy_look_css / oys_look_css; SCRIPT_DEBUG serves the source), and the test suite fails when a copy no longer
matches its source – so a style change without this step cannot be released.
"""
import hashlib, os, sys

try:
    import rcssmin
except ImportError:
    sys.exit('rcssmin is missing: python3 -m pip install rcssmin')

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SOURCES = [
    'olivia-yoga/assets/site.css',
    'olivia-yoga/assets/wp.css',
    'olivia-yoga/assets/online.css',
    'olivia-studio/assets/oys.css',
]


def main():
    for rel in SOURCES:
        src = os.path.join(ROOT, rel)
        raw = open(src, 'rb').read()
        css = raw.decode('utf-8')
        out = '/*! oy-min sha1:%s */\n%s\n' % (hashlib.sha1(raw).hexdigest(), rcssmin.cssmin(css))
        dst = src[:-4] + '.min.css'
        with open(dst, 'w', encoding='utf-8', newline='\n') as f:
            f.write(out)
        print('%-34s %7d → %7d bytes' % (rel, len(raw), len(out.encode('utf-8'))))


if __name__ == '__main__':
    main()
