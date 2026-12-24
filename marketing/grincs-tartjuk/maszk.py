import numpy as np
from collections import deque
from PIL import Image, ImageDraw
im = Image.open('src.jpg').convert('RGB')
A = np.asarray(im).astype(np.float32)
x0, y0, x1, y1 = 1185, 565, 1560, 835
R = A[y0:y1, x0:x1]
poly = [(1232, 576), (1542, 629), (1512, 820), (1199, 764)]
pm = Image.new('L', im.size, 0); ImageDraw.Draw(pm).polygon(poly, fill=255)
P = (np.asarray(pm)[y0:y1, x0:x1] > 0)
r, g, b = R[..., 0], R[..., 1], R[..., 2]
bg = P & (b > 225) & (r > 82) & (r < 215) & (g > 150) & (g < 225) & (np.abs(r - g) < 95)
H, W = bg.shape

def erode(m, k):
    out = m.copy()
    for _ in range(k):
        o = out.copy()
        o[1:] &= out[:-1]; o[:-1] &= out[1:]; o[:, 1:] &= out[:, :-1]; o[:, :-1] &= out[:, 1:]
        out = o
    return out

def flood(seed_mask, allowed):
    seen = np.zeros_like(allowed); q = deque()
    ys, xs = np.nonzero(seed_mask & allowed)
    for y, x in zip(ys, xs):
        seen[y, x] = True; q.append((y, x))
    while q:
        y, x = q.popleft()
        for dy, dx in ((1, 0), (-1, 0), (0, 1), (0, -1)):
            ny, nx = y + dy, x + dx
            if 0 <= ny < H and 0 <= nx < W and allowed[ny, nx] and not seen[ny, nx]:
                seen[ny, nx] = True; q.append((ny, nx))
    return seen

# the outer background: reached from the screen's edge through the eroded mask, then grown back into the full mask
edge = P & ~erode(P, 6)
k = int(__import__('sys').argv[1]) if len(__import__('sys').argv) > 1 else 2
core = flood(edge, erode(bg, k))
outer = flood(core, bg)
# specks: small fg islands inside the outer background become background
fg = P & ~outer
lab = np.zeros((H, W), np.int32); n = 0; sizes = {}
for y in range(H):
    for x in range(W):
        if fg[y, x] and not lab[y, x]:
            n += 1; q = deque([(y, x)]); lab[y, x] = n; c = 0
            while q:
                cy, cx = q.popleft(); c += 1
                for dy, dx in ((1, 0), (-1, 0), (0, 1), (0, -1), (1, 1), (1, -1), (-1, 1), (-1, -1)):
                    ny, nx = cy + dy, cx + dx
                    if 0 <= ny < H and 0 <= nx < W and fg[ny, nx] and not lab[ny, nx]:
                        lab[ny, nx] = n; q.append((ny, nx))
            sizes[n] = c
big = max(sizes, key=sizes.get)
small = np.isin(lab, [i for i, c in sizes.items() if c < 40 and i != big])
bgfinal = outer | small
print('components', n, 'big', sizes[big], 'small removed', int(small.sum()))
np.save('bgmask.npy', bgfinal)
vis = np.zeros((H, W, 3), np.uint8); vis[bgfinal] = (255, 255, 255); vis[small] = (255, 0, 0); vis[P & ~bgfinal & bg] = (0, 160, 255)
Image.fromarray(vis).resize((W * 2, H * 2), Image.NEAREST).save('mask1.png')
