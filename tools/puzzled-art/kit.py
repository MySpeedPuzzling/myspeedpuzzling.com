"""Shared kit of the Puzzled 2026 personality emblems: paths, palettes, the plate and the 1024 px composition.

The emblems belong to the badge family, so they are drawn with the badge kit itself (imported, never copied or
changed): `tools/badge-art/icons/illus.py` (Path, Icon, fit, svg_text, the house light), the helpers of
`tools/badge-art/icons/draw.py` (light, round_poly, join, reverse, mirror_closed), `lib/svgopt.py` (optimiser) and
`lib/raster.py` (rsvg-convert, cwebp, PNG). The ONE exception: the badge kit's `jigsaw_piece()` is never used here -
every jigsaw piece of an emblem comes from `geometry.json` (pieces.py), the project's one piece geometry.
"""
import os
import re
import math
import sys
from pathlib import Path as FsPath

os.environ.setdefault("PYTHONDONTWRITEBYTECODE", "1")
sys.dont_write_bytecode = True

TOOL = FsPath(__file__).resolve().parent                 # tools/puzzled-art
REPO = TOOL.parent.parent
BADGE_ART = REPO / "tools" / "badge-art"
OUT = REPO / "public" / "img" / "puzzled" / "emblems"
GEOMETRY = TOOL / "geometry.json"

if str(TOOL) not in sys.path:
    sys.path.insert(0, str(TOOL))
if str(BADGE_ART) not in sys.path:
    sys.path.append(str(BADGE_ART))                       # after our own dir: our build/qa win over badge-art's

from icons import illus  # noqa: E402
from icons.draw import join, light, mirror_closed, reverse, round_poly  # noqa: E402,F401
from icons.illus import (FACE, NAVY, SW, TIERS, Icon, Path, arc, circle, clock, fit, line,  # noqa: E402,F401
                         polyline, rot, rrect, sector, shift, svg_text, to_lab, wash)
from lib import raster, svgopt  # noqa: E402,F401


def check_layout():
    need = [REPO / "composer.json", BADGE_ART / "icons" / "illus.py", BADGE_ART / "lib" / "svgopt.py"]
    missing = [p for p in need if not p.is_file()]
    if TOOL.name != "puzzled-art" or TOOL.parent.name != "tools" or missing:
        raise SystemExit("puzzled-art: unexpected location (must be <repo>/tools/puzzled-art next to "
                         "tools/badge-art); missing: " + ", ".join(str(p) for p in missing))


# ----------------------------------------------------------------------------------------------- canvas
CANVAS = 1024
# The icon's stroked bounding box, longer side, as a share of the canvas. Optical sizing: a square icon gets
# SIDE_SQUARE; a tall or wide one grows with its aspect (longer / shorter side) ** SIDE_ASPECT_EXP, so all nine carry
# about the same visual weight; always within [SIDE_MIN, SIDE_MAX] (qa.py checks 66-72 %; round 3 scaled the art
# about 1.2x inside the plate so that inner details survive at 48 px).
SIDE_SQUARE, SIDE_ASPECT_EXP, SIDE_MIN, SIDE_MAX = 0.685, 0.40, 0.66, 0.72
PLATE_R = 0.48              # the round plate behind the icon, radius as a share of the canvas (492 px)
PLATE_CLEAR = 16            # px: the icon's farthest opaque point stays this far inside the plate edge
OUTLINE_PX = 32.0           # the navy outline (4.5 units in the icon box) on every emblem, whatever its size
                            # (3.1 % of the canvas; 1.5 px at 48 px); every other stroke scales with it


def icon_side(icon):
    """Optical size: the longer side of the stroked bbox as a share of the canvas."""
    x0, x1, y0, y1 = illus.stroked_bbox(icon)
    w, h = x1 - x0, y1 - y0
    aspect = max(w, h) / min(w, h)
    return max(SIDE_MIN, min(SIDE_MAX, SIDE_SQUARE * aspect ** SIDE_ASPECT_EXP))


# ----------------------------------------------------------------------------------------------- palette
def tone(base, L, kC):
    """The base hue at CIELAB lightness L with chroma x kC (fits sRGB, hue kept)."""
    L0 = to_lab(base)[0]
    return shift(base, L - L0, kC)


def accent(base, name, rim=0.85):
    """One personality accent in the badge kit's tier format: main wash, pale pair, deep tone."""
    return {"name": name, "main": wash(base), "pale": [(0, tone(base, 97.0, 0.22)), (1, tone(base, 90.0, 0.45))],
            "deep": shift(base, -14.0, 1.05), "rim": rim}


# The house palette (docs/design-system/prompts/style-prefix.md, as the badges use it): every chromatic fill of an
# emblem is a tint of one of these hues (qa.py checks hue and lightness of every fill).
PALETTE = {
    "coral": "#fb8180",       # tint of #EC726F / #fe696a (the badge kit's coral wash)
    "sky": "#75b5fa",         # tint of #69b3fe (the badge kit's sky wash)
    "lavender": "#9a93f4",    # tint of #4e54c8 (the badge kit's lavender wash)
    "teal": "#5fc2cb",        # teal-aqua
    "yellow": "#ffc857",      # warm sun yellow
}

# One accent per personality, always a palette hue. Five hues for nine personalities, so hues repeat; the subjects
# differ, and no two emblems that share a hue sit next to each other in the enum order.
ACCENTS = {
    "perfectionist": PALETTE["lavender"],
    "weekender": PALETTE["yellow"],
    "explorer": PALETTE["teal"],
    "event_regular": PALETTE["coral"],
    "no_peeking": PALETTE["sky"],
    "team_player": PALETTE["lavender"],
    "zen": PALETTE["teal"],
    "steady": PALETTE["coral"],
    "marathoner": PALETTE["sky"],
}

# Constant paints the emblems add to the badge kit's FACE paints (palette tints only, same S1 wash rule).
EXTRA_FACE = {
    "yellow": wash(PALETTE["yellow"]),
    "yellow-pale": [(0.0, "#fffaec"), (1.0, "#ffe9b8")],
    "teal-deep": wash(PALETTE["teal"]),
    "coral-pale": [(0.0, "#fff0ee"), (1.0, "#fdd6d2")],
    "teal-pale": [(0.0, "#effafb"), (1.0, "#cdeef0")],
    "paper": [(0.0, "#ffffff"), (1.0, "#eef2f9")],
}


def register_palettes():
    for k, v in EXTRA_FACE.items():
        FACE.setdefault(k, v)
    for key, base in ACCENTS.items():
        TIERS["pz-" + key] = accent(base, f"Puzzled 2026 {key} ({base})")


register_palettes()


def clip_in(ic, cid, shape):
    """A clip that keeps only the INSIDE of `shape` (illus only offers clip_out = outside): a frame far larger than
    the kit's own -10..110 frame plus the shape, so the evenodd count is odd exactly inside the shape. Used to keep
    every highlight and shade band inside its fill."""
    big = Path().M(-1000.0, -1000.0).L(1100.0, -1000.0).L(1100.0, 1100.0).L(-1000.0, 1100.0).Z()
    return ic.clip_out(cid, Path().extend(big).extend(shape))


def plate_stops(key):
    base = ACCENTS[key]
    return [(0.0, tone(base, 98.5, 0.16)), (0.55, tone(base, 95.5, 0.30)), (1.0, tone(base, 91.5, 0.42))]


# ----------------------------------------------------------------------------------------------- composition
def icon_inner(icon_svg):
    """svg_text() output without its <svg> wrapper and comment."""
    inner = re.sub(r"^.*?<svg[^>]*>", "", icon_svg, flags=re.S)
    inner = re.sub(r"<!--.*?-->", "", inner, flags=re.S)
    return re.sub(r"</svg>\s*$", "", inner, flags=re.S)


def _scale_strokes(inner, f):
    return re.sub(r'stroke-width="([0-9.]+)"', lambda m: f'stroke-width="{float(m.group(1)) * f:.4f}"', inner)


def placement(icon, raw=None):
    """(px per icon unit, stroke factor): the fitted icon (bbox longer side 80 units, centred on 50/50) scaled to its
    optical size, then, if a corner of it would come closer than PLATE_CLEAR to the plate's edge, scaled down just
    enough to stay inside (measured on the rendered icon); every stroke rescaled so the 4.5-unit outline renders at
    OUTLINE_PX.

    An icon flagged `canvas_box` (the Marathoner: a board deliberately bigger than the plate, clipped to it) is not
    fitted: its 100-unit box IS the canvas (10.24 px per unit, the plate = circle(50, 50, 100 * PLATE_R))."""
    if getattr(icon, "canvas_box", False):
        s = CANVAS / 100.0
        return s, OUTLINE_PX / (SW * s)
    s = icon_side(icon) * CANVAS / illus.FIT
    if raw is not None:
        limit = PLATE_R * CANVAS - PLATE_CLEAR - 0.5
        for _ in range(3):
            far = _farthest(raw, s)
            if far <= limit:
                break
            s *= limit / far
            s = math.floor(s * 1e4) / 1e4
    return s, OUTLINE_PX / (SW * s)


def _icon_svg(raw, s):
    t = CANVAS / 2 - 50.0 * s                      # the fitted icon is centred on (50, 50) of its 100-unit box
    return (f'<svg xmlns="http://www.w3.org/2000/svg" width="{CANVAS}" height="{CANVAS}" viewBox="0 0 {CANVAS} '
            f'{CANVAS}"><g transform="translate({t:.4f} {t:.4f}) scale({s:.6f})">'
            f'{_scale_strokes(icon_inner(raw), OUTLINE_PX / (SW * s))}</g></svg>')


def _farthest(raw, s):
    import numpy as np
    a = np.asarray(raster.render_rgba(_icon_svg(raw, s).encode(), CANVAS))[:, :, 3] > 127
    ys, xs = np.nonzero(a)
    c = CANVAS / 2
    return float(np.sqrt((xs + 0.5 - c) ** 2 + (ys + 0.5 - c) ** 2).max())


def master_svg(key, icon, plate=True):
    """The emblem master: the plate (a soft same-hue disc, no outline) + the fitted icon scaled to the canvas."""
    raw = svg_text(icon, "pz-" + key)
    s, f = placement(icon, raw)
    t = CANVAS / 2 - 50.0 * s                      # the fitted icon is centred on (50, 50) of its 100-unit box
    parts = [f'<svg xmlns="http://www.w3.org/2000/svg" width="{CANVAS}" height="{CANVAS}" '
             f'viewBox="0 0 {CANVAS} {CANVAS}">']
    if plate:
        st = "".join(f'<stop offset="{o:g}" stop-color="{c}"/>' for o, c in plate_stops(key))
        parts.append(f'<defs><linearGradient id="plate" x1="0.15" y1="0.05" x2="0.85" y2="0.95">{st}'
                     f'</linearGradient></defs>')
        parts.append(f'<circle cx="{CANVAS / 2:g}" cy="{CANVAS / 2:g}" r="{PLATE_R * CANVAS:.2f}" fill="url(#plate)"/>')
    parts.append(f'<g transform="translate({t:.4f} {t:.4f}) scale({s:.6f})">{_scale_strokes(icon_inner(raw), f)}</g>')
    parts.append("</svg>")
    return "".join(parts)


def shipped_svg(key, icon):
    opt = svgopt.optimise(master_svg(key, icon), id_prefix=f"pz-{key.replace('_', '-')}-")
    return opt
