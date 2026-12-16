"""Brochure pictures: the screenshots (shots.js) resized to what the PDF needs, as JPEG.
   python3 img.py <shots dir> <out dir>"""
import os
import sys
from PIL import Image

SRC, OUT = sys.argv[1], sys.argv[2]
os.makedirs(OUT, exist_ok=True)
# name: (width in px, optional crop box as fractions: left, top, right, bottom)
PICS = {
    'd-home': (1600, None), 'd-room': (1600, None), 'd-teacher-room': (1600, None), 'd-prices': (1600, None),
    'd-admin-orders': (1600, None), 'd-hub-today': (1600, None), 'd-hub-roster': (1600, None), 'd-after': (1600, None),
    'p-home': (620, None), 'p-cal': (620, None), 'p-book-how': (620, None), 'p-tz': (620, None),
    'p-account': (620, None), 'p-account-now': (620, None), 'p-after': (620, None), 'p-after-teacher': (620, None),
    'p-lobby': (620, None), 'p-room': (620, None), 'p-room-chat': (620, None), 'p-teacher-room': (620, None),
    'p-teacher-music': (620, None), 'p-hub-today': (620, None), 'p-hub-roster': (620, None), 'p-hub-cancel': (620, None),
    'p-hub-thread': (620, None), 'p-hub-inbox': (620, None), 'p-hub-reports': (620, None), 'p-hub-calendar': (620, None),
    'p-hub-more': (620, None),
    # close-up: the class time in Hungarian time and in the guest's own
    'p-tz-zoom': (700, (0.0, 0.145, 1.0, 0.465), 'p-tz'),
    # the payments list without the WordPress menu
    'd-orders-crop': (1500, (0.125, 0.055, 1.0, 0.62), 'd-admin-orders'),
}
for name, spec in PICS.items():
    width, crop = spec[0], spec[1]
    src = os.path.join(SRC, (spec[2] if len(spec) > 2 else name) + '.png')
    if not os.path.exists(src):
        print('nincs:', src)
        continue
    im = Image.open(src).convert('RGB')
    if crop:
        w, h = im.size
        im = im.crop((int(crop[0] * w), int(crop[1] * h), int(crop[2] * w), int(crop[3] * h)))
    if im.width > width:
        im = im.resize((width, round(im.height * width / im.width)), Image.LANCZOS)
    im.save(os.path.join(OUT, name + '.jpg'), 'JPEG', quality=84, optimize=True, progressive=True)
print('kész:', len(os.listdir(OUT)), 'kép')
