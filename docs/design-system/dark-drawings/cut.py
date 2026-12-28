"""The dark files of our drawings: the white ground is taken out, the drawing itself is not touched.

    uv run --no-project --with numpy --with pillow --with scipy python docs/design-system/dark-drawings/cut.py [name...]

Run it from the root of the repo after a drawing has changed. The ground is the near-white that touches the border of the
picture (or one of the points given by hand, where a line closes a piece of the ground in). A soft edge of a line gets its share
of transparency, so no white fringe is left, and a pale shadow on the ground becomes a dark see-through one.
"""

import pathlib
import sys

import numpy as np
from PIL import Image, ImageDraw
from scipy import ndimage

IMG = pathlib.Path(__file__).parents[3] / 'public/img'
WHITE = 253.0  # the files are not quite white
LINE = 30.0  # the darkest value of the navy lines and of the shadows they would cast

# The notebook's white page reaches the lower border: it is paper, not ground
NOTEBOOK = [(26, 604), (45, 597), (170, 574), (306, 550), (328, 554), (484, 752), (487, 765), (484, 778), (300, 818),
            (200, 840), (118, 840), (70, 720)]

# file, near-white from this value on,
#   holes: points of the ground closed in by lines,
#   keep: polygons that are part of the drawing,
#   boxes: x0, y0, x1, y1, near-white from, darkest value - shadows and sleeves that fade into the white
#   pale: x0, y0, x1, y1 - a line so pale that its soft edge counts as ground: it is un-mixed there as well
DRAWINGS = [
    ('homepage/leaderboards.png', 215, [(602, 459), (711, 372), (546, 372)], [], []),
    ('homepage/competitions.png', 215, [(839, 492)], [], []),
    ('homepage/puzzle-database.png', 195, [], [], []),
    ('homepage/track-times.png', 200, [(977, 171)], [NOTEBOOK], [
        (0, 380, 190, 480, 182, LINE), (730, 230, 1010, 330, 182, LINE), (780, 500, 830, 550, 165, LINE)]),
    ('homepage/community.png', 188, [(1452, 432), (214, 453)], [], [
        (50, 370, 330, 530, 150, LINE), (1220, 370, 1600, 530, 150, LINE),
        (180, 590, 560, 721, 150, LINE), (1170, 590, 1440, 721, 150, LINE)]),
    ('errors/403-piece-does-not-fit.webp', 205, [(95, 250), (100, 230), (429, 228)], [], []),
    ('errors/404-missing-piece.webp', 196, [(324, 473)], [], [], [(4, 195, 112, 300), (440, 30, 560, 280), (40, 320, 100, 380)]),
    ('errors/500-broken-piece.webp', 198, [(320, 242), (460, 266), (324, 137), (191, 260)], [], [(155, 235, 235, 300, 160, LINE)]),
    ('xp/xp-hero-1200.webp', 222, [(731, 370)], [], [
        (745, 395, 900, 590, 165, 165), (525, 385, 612, 480, 165, 165), (80, 588, 1060, 645, 188, LINE)]),
]


def cut(name, near_from, holes, keep, boxes, pale=()):
    colours = np.asarray(Image.open(IMG / name).convert('RGB')).astype(float)
    value = colours.min(2)
    height, width = value.shape

    limit = np.full((height, width), float(near_from))
    darkest = np.full((height, width), LINE)
    for x0, y0, x1, y1, from_here, darkest_here in boxes:
        limit[y0:y1, x0:x1] = from_here
        darkest[y0:y1, x0:x1] = darkest_here

    near = value >= limit
    for polygon in keep:
        mask = Image.new('1', (width, height))
        ImageDraw.Draw(mask).polygon(polygon, fill=1)
        near &= ~np.asarray(mask)

    parts, _ = ndimage.label(near)
    wanted = set(np.r_[parts[0], parts[-1], parts[:, 0], parts[:, -1]])
    for x, y in holes:
        if parts[y, x] == 0:
            raise SystemExit(f'{name}: no ground at {x}, {y}')
        wanted.add(parts[y, x])
    ground = np.isin(parts, list(wanted - {0}))

    # Crumbs of the ground between a line and its shadow
    crumbs, count = ndimage.label((value >= min(near_from, 185)) & ~ground)
    sizes = ndimage.sum(np.ones_like(value), crumbs, range(1, count + 1))
    touching = np.unique(crumbs[ndimage.binary_dilation(ground, iterations=3)])
    ground |= np.isin(crumbs, [part for part in touching if part and sizes[part - 1] < 70])

    alpha = np.ones_like(value)
    rim = ndimage.binary_dilation(ground, iterations=2)
    line = ndimage.minimum_filter(value, size=7)
    alpha[rim] = np.clip((WHITE - value) / np.maximum(WHITE - line, 60), 0, 1)[rim]
    shade = ground.copy()
    beside = ndimage.binary_dilation(~ground, iterations=2)
    for x0, y0, x1, y1 in pale:
        shade[y0:y1, x0:x1] &= ~beside[y0:y1, x0:x1]
    alpha[shade] = np.clip((WHITE - value) / (WHITE - darkest), 0, 1)[shade]
    alpha[alpha < .045] = 0  # the grain of the paper

    share = alpha[..., None]
    own = np.where(share > 0, (colours - (1 - share) * WHITE) / np.maximum(share, 1e-6), 0)
    result = Image.fromarray(np.dstack([np.clip(own, 0, 255), alpha * 255]).round().astype('uint8'), 'RGBA')
    target = (IMG / name).with_name(pathlib.Path(name).stem + '-dark.webp')
    result.save(target, quality=80, alpha_quality=80, method=6)
    print(target.name, target.stat().st_size // 1024, 'KB')


for drawing in DRAWINGS:
    if len(sys.argv) < 2 or any(word in drawing[0] for word in sys.argv[1:]):
        cut(*drawing)
