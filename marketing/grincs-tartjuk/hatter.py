"""The post's background: a 4:5 window of the edited photo (the body, the reaching arm, the phone), warm and a little
darker at the top right, where the words sit on the out-of-focus wall."""
import numpy as np
from PIL import Image
X0 = 470
ph = Image.open('edited.png').convert('RGB').crop((X0, 0, X0 + 1200, 1500)).resize((1080, 1350), Image.LANCZOS)
Cn = np.asarray(ph).astype(np.float32)
yy, xx = np.mgrid[0:1350, 0:1080].astype(np.float32)
# a soft shade behind the words (top right), and the whole picture a touch warmer
shade = np.clip(1 - np.hypot((xx - 760) / 640, (yy - 170) / 430), 0, 1) ** 1.3
Cn = Cn * (1 - 0.40 * shade[..., None])
Cn[..., 0] *= 1.02; Cn[..., 2] *= 0.97
Image.fromarray(np.clip(Cn, 0, 255).astype(np.uint8)).save('post-bg.png')
print('phone on the canvas:', [(round((x - X0) * 0.9), round(y * 0.9)) for x, y in [(1140, 560), (1600, 840)]])
