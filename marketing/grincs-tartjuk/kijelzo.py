import numpy as np
from PIL import Image, ImageDraw
im = Image.open('src.jpg').convert('RGB')
A = np.asarray(im).astype(np.float32)
x0, y0, x1, y1 = 1185, 565, 1560, 835
R = A[y0:y1, x0:x1].copy()
H, W = R.shape[:2]
bg = np.load('bgmask.npy')
# the hat's fur trim has the checker's colour and touches it at the top: kept by hand
keep = Image.new('L', (W, H), 0)
ImageDraw.Draw(keep).polygon([(x - x0, y - y0) for x, y in [(1428, 660), (1432, 654), (1440, 651), (1452, 656), (1462, 663), (1468, 672), (1472, 684), (1471, 705), (1467, 725), (1462, 740), (1452, 745), (1438, 745), (1430, 735), (1430, 700)]], fill=255)
bg &= ~(np.asarray(keep) > 0)
np.save('bgmask2.npy', bg)

def gblur(a, s):
    k = np.exp(-0.5 * (np.arange(-3 * s, 3 * s + 1) / s) ** 2); k /= k.sum()
    p = len(k) // 2
    out = np.apply_along_axis(lambda v: np.convolve(np.pad(v, p, mode='edge'), k, mode='valid'), 0, a)
    return np.apply_along_axis(lambda v: np.convolve(np.pad(v, p, mode='edge'), k, mode='valid'), 1, out)

m = bg.astype(np.float32)
num = np.stack([gblur(R[..., c] * m, 6) for c in range(3)], -1); den = gblur(m, 6)[..., None]
num2 = np.stack([gblur(R[..., c] * m, 18) for c in range(3)], -1); den2 = gblur(m, 18)[..., None]
old = np.where(den > 0.05, num / np.maximum(den, 1e-6), num2 / np.maximum(den2, 1e-6))
lum = (old @ np.array([0.3, 0.59, 0.11], np.float32))
lmod = np.clip(lum / np.median(lum[bg]), 0.7, 1.15)[..., None]

# the new screen: warm gold, lighter in the middle, a few soft snowflakes
yy, xx = np.mgrid[0:H, 0:W].astype(np.float32)
cx, cy = (1372 - x0), (698 - y0)
d = np.clip(np.hypot((xx - cx) / 190, (yy - cy) / 130), 0, 1)[..., None]
inner = np.array([255, 226, 118], np.float32); outer = np.array([247, 184, 52], np.float32)
new = (inner * (1 - d ** 1.3) + outer * d ** 1.3) * lmod
rng = np.random.default_rng(23)
snow = np.zeros((H, W), np.float32)
for _ in range(34):
    sx, sy, rr = rng.uniform(0, W), rng.uniform(0, H), rng.uniform(1.0, 2.4)
    snow = np.maximum(snow, np.clip(1.4 - np.hypot(xx - sx, yy - sy) / rr, 0, 1) * rng.uniform(.35, .7))
new = new * (1 - snow[..., None]) + 255 * snow[..., None]

a = gblur(m, 1.0)
r_, g_, b_ = R[..., 0], R[..., 1], R[..., 2]
keepm = np.asarray(keep) > 0
near = (gblur(m, 2.0) > 0.02) & ~keepm
# the strands' fringe: how much of the old blue is in a pixel (the Grinch's greens and reds have little blue)
# (the strands' own blue fringe stays: the pompom and the fur trim have the checker's colour)
# the screen's own edge: blue mixed with the black bezel – its share of the screen by brightness
pm = Image.new('L', im.size, 0); ImageDraw.Draw(pm).polygon([(1229, 572), (1546, 625), (1516, 824), (1195, 768)], fill=255)
pin = Image.new('L', im.size, 0); ImageDraw.Draw(pin).polygon([(1238, 583), (1535, 634), (1506, 813), (1206, 759)], fill=255)
rim = (np.asarray(pm)[y0:y1, x0:x1] > 0) & ~(np.asarray(pin)[y0:y1, x0:x1] > 0)  # only the screen's rim, a few pixels wide
band = rim & (m < 0.5) & ~keepm & (b_ > r_ + 30)
lr = np.clip((R @ np.array([0.3, 0.59, 0.11], np.float32)) / np.maximum(lum, 1), 0, 1)
a = np.where(band, np.maximum(a, lr), a)
a = a[..., None]
out = R + a * (new - old) - a ** 4 * (R - old)
out += rng.normal(0, 1.4, out.shape) * a
B = A.copy(); B[y0:y1, x0:x1] = np.clip(out, 0, 255)
res = Image.fromarray(B.astype(np.uint8)); res.save('edited.png')
res.crop((1140, 540, 1620, 860)).resize((960, 640), Image.LANCZOS).save('edited-screen.png')
