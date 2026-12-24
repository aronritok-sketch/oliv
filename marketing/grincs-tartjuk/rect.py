import numpy as np
from PIL import Image
CORN = np.array([(1232, 575), (1541, 629), (1511, 819), (1198, 764)], np.float64)  # TL TR BR BL on the photo
W, H = 630, 384

def homography(src, dst):
    M = []
    for (x, y), (u, v) in zip(src, dst):
        M.append([x, y, 1, 0, 0, 0, -u * x, -u * y, -u]); M.append([0, 0, 0, x, y, 1, -v * x, -v * y, -v])
    _, _, Vt = np.linalg.svd(np.array(M)); h = Vt[-1].reshape(3, 3); return h / h[2, 2]

RECT = np.array([(0, 0), (W, 0), (W, H), (0, H)], np.float64)
H_r2p = homography(RECT, CORN)   # rectified → photo
H_p2r = homography(CORN, RECT)   # photo → rectified

def sample(img, x, y):
    """bilinear; img HxWxC float"""
    h, w = img.shape[:2]
    x = np.clip(x, 0, w - 1.001); y = np.clip(y, 0, h - 1.001)
    x0 = np.floor(x).astype(int); y0 = np.floor(y).astype(int); fx = (x - x0)[..., None]; fy = (y - y0)[..., None]
    a = img[y0, x0]; b = img[y0, x0 + 1]; c = img[y0 + 1, x0]; d = img[y0 + 1, x0 + 1]
    return (a * (1 - fx) + b * fx) * (1 - fy) + (c * (1 - fx) + d * fx) * fy

def apply(Hm, x, y):
    p = Hm @ np.stack([x.ravel(), y.ravel(), np.ones(x.size)])
    return (p[0] / p[2]).reshape(x.shape), (p[1] / p[2]).reshape(x.shape)

def to_rect(img, scale=1):
    vv, uu = np.mgrid[0:H * scale, 0:W * scale].astype(np.float64) / scale + 0.5 / scale
    x, y = apply(H_r2p, uu, vv)
    return sample(img, x, y)
