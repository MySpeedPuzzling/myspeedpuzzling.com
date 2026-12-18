import numpy as np, pathlib
from PIL import Image
import render
from compose import cutout, svg_layer, place, finish, OUT

NAVY = render.NAVY
DASH = "".join(f'<path d="M{x1} {y1} L{x2} {y2}" stroke="{NAVY}" stroke-width="9" stroke-linecap="round"/>' for x1, y1, x2, y2 in
    [(130, 300, 175, 300), (110, 340, 150, 340), (860, 250, 905, 250), (880, 290, 912, 290), (870, 700, 910, 700)]) + "".join(
    f'<circle cx="{x}" cy="{y}" r="7" fill="{NAVY}"/>' for x, y in [(160, 400), (895, 640), (520, 160)])
def scene(prop_file, variant):
    E3 = render.edges(3, 3, 23)
    cols3 = [["c", "s", "l"], ["s", "w", "c"], ["l", "c", "t"]]
    body = '<ellipse cx="512" cy="860" rx="330" ry="26" fill="#e8ecf3"/>' + DASH + render.board(3, 3, E3, cols3, 212, 212, 2.0, skip={(1, 1)})
    svg = render.D / f"s404_{variant}.svg"
    svg.write_text(f'<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024" viewBox="0 0 1024 1024">{body}</svg>')
    canvas = svg_layer(svg)
    mag = cutout(OUT / prop_file, lens=True, keep_dashes=False)
    # lens centre inside the cut-out: centroid of translucent pixels
    a = np.asarray(mag)[:, :, 3]
    ys, xs = np.where((a > 40) & (a < 110))
    lx, ly = xs.mean() / mag.width, ys.mean() / mag.height
    W = 470
    s = W / mag.width
    # hole centre = (512, 512); put the lens centre there
    cx = 512 + (0.5 - lx) * W
    cy = 512 + (0.5 - ly) * mag.height * s
    place(canvas, mag, cx, cy, W)
    return finish(canvas, f"404_{variant}")

if __name__ == "__main__":
    import sys
    scene(sys.argv[1], sys.argv[2])
