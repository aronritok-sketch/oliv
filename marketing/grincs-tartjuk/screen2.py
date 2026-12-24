"""The screen again, the Grinch upright (the picture was shown sideways), a little bigger, his neck coming up from the
screen's bottom edge; gold background with soft snowflakes; put back onto the photo through the screen's perspective."""
import numpy as np
from PIL import Image, ImageDraw, ImageFilter
exec(open('rect.py').read())
src = np.asarray(Image.open('src.jpg').convert('RGB')).astype(np.float64)
r = np.asarray(Image.open('rect.png')).astype(np.float64)
mbg = np.load('rect_bg.npy')

def gblur(a, s):
    k = np.exp(-0.5 * (np.arange(-3 * s, 3 * s + 1) / s) ** 2); k /= k.sum(); p = len(k) // 2
    a = np.apply_along_axis(lambda v: np.convolve(np.pad(v, p, mode='edge'), k, mode='valid'), 0, a)
    return np.apply_along_axis(lambda v: np.convolve(np.pad(v, p, mode='edge'), k, mode='valid'), 1, a)

# the screen's own brightness (glare, darker corners) from the old background, without the checker
lum = r @ np.array([.3, .59, .11]); w = (mbg > 0.9).astype(np.float64)
d16, d60 = gblur(w, 16), gblur(w, 60)
f16 = gblur(lum * w, 16) / np.maximum(d16, 1e-6); f60 = gblur(lum * w, 60) / np.maximum(d60, 1e-6)
med = np.median(lum[w > 0])
# where the old Grinch covered a wide area there is no background nearby: the wider surroundings, else the median
field = np.where(d16 > 0.08, f16, np.where(d60 > 0.02, f60, med))
field = gblur(field, 10)
lmod = np.clip(field / np.median(field[w > 0]), 0.75, 1.12)[..., None]

yy, xx = np.mgrid[0:H, 0:W].astype(np.float64)
d = np.clip(np.hypot((xx - W * .5) / (W * .62), (yy - H * .55) / (H * .7)), 0, 1)[..., None]
inner = np.array([255, 226, 118.]); outer = np.array([247, 184, 52.])
scr = (inner * (1 - d ** 1.3) + outer * d ** 1.3) * lmod
rng = np.random.default_rng(23); snow = np.zeros((H, W))
for _ in range(46):
    sx, sy, rr = rng.uniform(0, W), rng.uniform(0, H), rng.uniform(2.0, 4.6)
    snow = np.maximum(snow, np.clip(1.4 - np.hypot(xx - sx, yy - sy) / rr, 0, 1) * rng.uniform(.35, .7))
scr = scr * (1 - snow[..., None]) + 255 * snow[..., None]

S = float(__import__('os').environ.get('GS', '1.15'))
# the Grinch stays as the photo showed him: sideways, his head where the woman's head is behind the phone, his neck
# coming in from the screen's left edge, where her shoulder and body run behind it („mintha a háttérben lévő ember feje
# lenne”)
up = Image.open('sprite.png')
up = up.resize((round(up.width * S), round(up.height * S)), Image.LANCZOS)
a = np.asarray(up).astype(np.float64)[..., 3] / 255
a = np.clip((a - 0.12) / 0.88, 0, 1) ** 1.3          # a hair tighter edge: less of the old blue around the strands
import os
CHIN = 160 * S                                          # where the neck fur meets the head (from the left end of the cut-out)
left = int(round(float(os.environ.get('GCHIN', '96')) - CHIN)); top = int(round(float(os.environ.get('GMID', '158')) - up.height / 2))
canvas = Image.fromarray(np.clip(scr, 0, 255).astype(np.uint8)).convert('RGBA')
spr = np.asarray(up).copy(); spr[..., 3] = (a * 255).astype(np.uint8)
canvas.alpha_composite(Image.fromarray(spr, 'RGBA'), (left, top))
new = np.asarray(canvas.convert('RGB')).astype(np.float64)
Image.fromarray(new.astype(np.uint8)).save('rect-new.png')

# back onto the photo: every pixel inside the screen takes the new screen through the perspective, edge feathered
B = src.copy()
x0, y0, x1, y1 = 1185, 565, 1560, 835
yy, xx = np.mgrid[y0:y1, x0:x1].astype(np.float64)
u, v = apply(H_p2r, xx + 0.5, yy + 0.5)
inside = np.clip(np.minimum.reduce([u, W - u, v, H - v]) / 2.2, 0, 1)[..., None]   # ~1 photo pixel feather at the rim
smp = sample(new, u - 0.5, v - 0.5)
smp += rng.normal(0, 1.3, smp.shape)
B[y0:y1, x0:x1] = B[y0:y1, x0:x1] * (1 - inside) + smp * inside
out = Image.fromarray(np.clip(B, 0, 255).astype(np.uint8))
out.save('edited.png')
out.crop((1140, 540, 1620, 860)).resize((960, 640), Image.LANCZOS).save('edited-screen.png')
print('scale', S, 'top', top, 'left', left, 'sprite', up.size)
