"""Olivia cut out of the end card's photo, for the text that slides behind her raised hand.
   1. rembg (BiRefNet, model 'birefnet-general') on phone-full.png, the person's area only (260,520)-(860,1400).
   2. this script: the mask a hair tighter, the edge pixels take the arm's own colour (no dark halo on the white
      letters), the thin smeared fingertip rounded off a little.
   python3 kivagas.py <phone-full.png> <rembg output rgba> <cut.png>"""
import sys
import numpy as np
from PIL import Image, ImageFilter

im = np.asarray(Image.open(sys.argv[1]).convert('RGB')).astype(np.float32)
a = np.asarray(Image.open(sys.argv[2])).astype(np.float32)[..., 3] / 255
a = np.clip((a - 0.18) / 0.82, 0, 1)
a = np.asarray(Image.fromarray((a * 255).astype(np.uint8)).filter(ImageFilter.GaussianBlur(0.7))).astype(np.float32) / 255
solid = a > 0.92
col = im * solid[..., None]; w = solid.astype(np.float32)
for _ in range(24):
    cb = np.asarray(Image.fromarray(np.clip(col, 0, 255).astype(np.uint8)).filter(ImageFilter.BoxBlur(2))).astype(np.float32)
    wb = np.asarray(Image.fromarray((w * 255).astype(np.uint8)).filter(ImageFilter.BoxBlur(2))).astype(np.float32) / 255
    fill = (w < 0.5) & (wb > 0.02)
    col[fill] = cb[fill] / np.maximum(wb[fill], 1e-3)[..., None]
    w = np.maximum(w, fill.astype(np.float32))
edge = (a > 0) & (a < 0.92)
rgb = im.copy(); rgb[edge] = col[edge]
ys, xs = np.where(a[560:700, 440:640] > .5); top = ys.min() + 560
H0, H1, X0, X1 = top - 6, 705, 470, 620
h = Image.fromarray((a[H0:H1, X0:X1] * 255).astype(np.uint8))
h = np.asarray(h.filter(ImageFilter.MinFilter(3)).filter(ImageFilter.MaxFilter(3)).filter(ImageFilter.GaussianBlur(0.8))).astype(np.float32) / 255
blend = np.clip((np.arange(h.shape[0]) - (h.shape[0] - 30)) / 30.0, 0, 1)[:, None]
a[H0:H1, X0:X1] = h * (1 - blend) + a[H0:H1, X0:X1] * blend
Image.fromarray(np.dstack([rgb, a * 255]).astype(np.uint8), 'RGBA').save(sys.argv[3])
