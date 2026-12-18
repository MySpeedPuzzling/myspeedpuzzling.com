"""Turn the chosen renders into public/img/errors/*.webp (run with the ComfyUI venv Python: Pillow).

Chosen 2026-12-18: 404 = seed 2 whole scene; 500 = seed 2 and 403 = seed 1, both only the bottom row
(Z-Image added loose pieces above the characters, which are cut away here).
"""
import pathlib
from PIL import Image, ImageDraw

HERE = pathlib.Path(__file__).parent
OUT = HERE / "out"
DEST = HERE.parents[2] / "public" / "img" / "errors"


def clean_500(im):
    """Seed 2 has a blue knob resting on the hard hat: white out everything 13 px above the hat's yellow."""
    px = im.load()
    yellow = lambda c: c[0] > 180 and c[1] > 120 and c[2] < 170
    for x in range(560, 900):
        col = [y for y in range(480, 640) if yellow(px[x, y])]
        top = min(min(col) - 13 if col else 640, 560)
        for y in range(470, top):
            px[x, y] = (255, 255, 255)
    for x in range(600, 770):  # light-blue sliver left on the hat's outline
        for y in range(520, 565):
            r, g, b = px[x, y]
            if b > 150 and b > r + 40:
                px[x, y] = (255, 255, 255)
    ImageDraw.Draw(im).rectangle((830, 530, 905, 580), fill="white")  # a cut decoration dot
    return im


def finish(src, crop, whites, name, width, prep=None):
    im = Image.open(OUT / src).convert("RGB")
    if prep:
        im = prep(im)
    im = im.crop(crop)
    d = ImageDraw.Draw(im)
    for r in whites:
        d.rectangle(r, fill="white")
    x0, y0, x1, y1 = im.convert("L").point(lambda v: 255 if v < 238 else 0).getbbox()
    p = 20
    im = im.crop((max(0, x0 - p), max(0, y0 - p), min(im.width, x1 + p), min(im.height, y1 + p)))
    im = im.resize((width, round(im.height * width / im.width)), Image.LANCZOS)
    im.save(DEST / name, "WEBP", quality=84, method=6)
    print(name, im.size)


finish("z404_2.png", (0, 0, 1024, 1024), [], "404-missing-piece.webp", 560)
finish("z500_2.png", (0, 480, 1024, 1024), [(0, 0, 560, 40)], "500-broken-piece.webp", 640, clean_500)
finish("z403_1.png", (0, 440, 1024, 1024), [(0, 0, 1024, 14), (560, 0, 1024, 82)], "403-piece-does-not-fit.webp", 640)
