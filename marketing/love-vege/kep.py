"""The end card's background: Olivia's class photo (player bar cut off) made into a full vertical phone picture –
the wall stretched up and the floor down from the photo's own top and bottom rows, seams feathered, a little grain.
   python3 kep.py <class screenshot> <out png>"""
import sys
import numpy as np
from PIL import Image, ImageFilter

src = Image.open(sys.argv[1]).convert('RGB').crop((182, 0, 1082, 690))  # Olivia in the middle, no player bar
S = 1080 / src.width
ph = src.resize((1080, round(src.height * S)), Image.LANCZOS).filter(ImageFilter.UnsharpMask(radius=1.2, percent=40, threshold=2))
P = np.asarray(ph).astype(np.float32); H = P.shape[0]
TOP = 560; BOT = TOP + H


def smooth(row, k=81):
    ker = np.ones(k) / k
    return np.stack([np.convolve(np.pad(row[:, c], k // 2, mode='edge'), ker, mode='valid') for c in range(3)], axis=1)


top_row = smooth(P[6:40].mean(axis=0)); bot_row = smooth(P[H - 40:H - 6].mean(axis=0))
C = np.zeros((1920, 1080, 3), np.float32)
ys = np.arange(TOP + 200)[:, None, None]; C[:TOP + 200] = top_row[None] * (0.84 + 0.16 * (ys / (TOP + 200)) ** 0.8)
yb = np.arange(1920 - BOT + 200)[:, None, None]; C[BOT - 200:] = bot_row[None] * (1 - 0.55 * (yb / (1920 - BOT + 200)) ** 1.1)
a = np.ones((H, 1, 1), np.float32); F = 170; ramp = (np.arange(F) / F) ** 1.6
a[:F, 0, 0] = ramp; a[H - F:, 0, 0] = ramp[::-1]
C[TOP:BOT] = P * a + C[TOP:BOT] * (1 - a)
C += np.random.default_rng(7).normal(0, 2.2, C.shape)
Image.fromarray(np.clip(C, 0, 255).astype(np.uint8)).save(sys.argv[2])
