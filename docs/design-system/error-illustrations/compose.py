"""Cut out AI props (border-connected flood fill) and composite them over deterministic jigsaw geometry."""
import pathlib, subprocess, sys
import numpy as np
from PIL import Image, ImageFilter
from scipy import ndimage

ROOT = pathlib.Path(__file__).parent
OUT = ROOT / "out"
FIN = ROOT / "final"
FIN.mkdir(exist_ok=True)


def cutout(path, lens=False, keep_dashes=True):
    im = Image.open(path).convert("RGB")
    a = np.asarray(im).astype(int)
    light = (a.min(axis=2) > 228) & (a.max(axis=2) - a.min(axis=2) < 18)
    lab, n = ndimage.label(light)
    border = set(np.unique(np.concatenate([lab[0], lab[-1], lab[:, 0], lab[:, -1]]))) - {0}
    bg = np.isin(lab, list(border))
    alpha = np.where(bg, 0, 255).astype(np.uint8)
    rgba = np.dstack([a.astype(np.uint8), alpha])
    if lens:
        # the glass: the largest light-ish enclosed region that is not background -> translucent tint
        glassy = (a.min(axis=2) > 175) & ~bg
        lab2, n2 = ndimage.label(glassy)
        if n2:
            sizes = ndimage.sum(glassy, lab2, range(1, n2 + 1))
            g = lab2 == (int(np.argmax(sizes)) + 1)
            g = ndimage.binary_fill_holes(g)
            # keep shine highlights (pure white) opaque, glass ~22 %
            shine = (a.min(axis=2) > 245) & g
            rgba[g & ~shine, 3] = 70
    if not keep_dashes:
        opaque = rgba[:, :, 3] > 0
        lab3, n3 = ndimage.label(opaque)
        if n3 > 1:
            sizes = ndimage.sum(opaque, lab3, range(1, n3 + 1))
            big = int(np.argmax(sizes)) + 1
            rgba[lab3 != big, 3] = 0
    img = Image.fromarray(rgba, "RGBA")
    # soften the alpha edge 1px to avoid jaggies
    al = img.getchannel("A").filter(ImageFilter.GaussianBlur(0.6))
    img.putalpha(al)
    return img.crop(img.getbbox())


def svg_layer(svg_path, size=1024):
    png = svg_path.with_suffix(".layer.png")
    subprocess.run(["rsvg-convert", "-w", str(size), "-h", str(size), str(svg_path), "-o", str(png)], check=True)
    return Image.open(png).convert("RGBA")


def place(canvas, prop, cx, cy, width, rot=0):
    p = prop
    if rot:
        p = p.rotate(rot, resample=Image.BICUBIC, expand=True)
    s = width / p.width
    p = p.resize((int(p.width * s), int(p.height * s)), Image.LANCZOS)
    canvas.alpha_composite(p, (int(cx - p.width / 2), int(cy - p.height / 2)))


def finish(canvas, name):
    bg = Image.new("RGBA", canvas.size, (255, 255, 255, 255))
    bg.alpha_composite(canvas)
    rgb = bg.convert("RGB")
    # trim to content with an even margin, keep square
    a = np.asarray(rgb).min(axis=2) < 250
    ys, xs = np.where(a)
    x0, x1, y0, y1 = xs.min(), xs.max(), ys.min(), ys.max()
    side = int(max(x1 - x0, y1 - y0) * 1.08)
    cx, cy = (x0 + x1) // 2, (y0 + y1) // 2
    big = Image.new("RGB", (rgb.width + 2 * side, rgb.height + 2 * side), "white")
    big.paste(rgb, (side, side))
    sq = big.crop((cx + side - side // 2, cy + side - side // 2, cx + side + side // 2, cy + side + side // 2))
    sq.save(FIN / f"{name}.png")
    sq.resize((560, 560), Image.LANCZOS).save(FIN / f"{name}.webp", "WEBP", quality=86, method=6)
    return sq
