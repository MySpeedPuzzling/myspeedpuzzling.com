"""Jigsaw pieces of the emblems: ONLY from geometry.json, ONLY transformed (uniform scale, rotation, translation).

geometry.json is exported from the PHP class `Services\\Puzzled\\JigsawGeometry` (the project's one piece geometry,
PLAN §6.1, guarded by JigsawGeometryExportTest) and copied here byte for byte as an input of this tool. No other piece
shape exists in this tool: the badge kit's `jigsaw_piece()` is never called.

Every piece an emblem uses is logged in USED (name, source, transform, path). qa.py reads geometry.json on its own and
checks that each logged piece appears in the emblem's drawing as an exact similarity copy (same commands, points =
uniform scale + rotation + translation of the source's).
"""
import json
import math
import re

from kit import GEOMETRY, Path

_TOKEN = re.compile(r"[MLCZ]|-?\d+(?:\.\d+)?")
USED = []          # [(name, source key, transform dict, Path)]


def _load():
    with open(GEOMETRY, encoding="utf-8") as fh:
        return json.load(fh)


def source(key):
    """A path string of geometry.json by key: 'single', 'pair0', 'pair1', 'grid0'..'grid3', 'gridlines' (2 x 2),
    'g3cell0'..'g3cell8', 'g3lines' (3 x 3, row-major)."""
    g = _load()
    if key == "single":
        return g["singlePiece"]["path"]
    if key.startswith("pair"):
        return g["pair"]["paths"][int(key[4:])]
    if key == "g3lines":
        return g["grid3x3"]["lines"]
    if key.startswith("g3cell"):
        return g["grid3x3"]["cells"][int(key[6:])]
    if key == "gridlines":
        return g["grid2x2"]["lines"]                  # the inner cut lines of the 2x2 grid (open path)
    if key.startswith("grid"):
        return g["grid2x2"]["cells"][int(key[4:])]
    raise KeyError(key)


def parse(d):
    """Absolute M / L / C / Z only (what JigsawGeometry writes); anything else is an error."""
    toks = _TOKEN.findall(d)
    if not toks:
        raise ValueError("empty path")
    p, i = Path(), 0
    argc = {"M": 2, "L": 2, "C": 6, "Z": 0}
    while i < len(toks):
        op = toks[i]
        if op not in argc:
            raise ValueError(f"geometry.json: unexpected path token {op!r}")
        args = [float(t) for t in toks[i + 1:i + 1 + argc[op]]]
        i += 1 + argc[op]
        getattr(p, op)(*args)
    return p


def place(key, scale=1.0, ang=0.0, origin=(50.0, 50.0), at=(50.0, 50.0)):
    """piece() without logging it: for a shape BUILT from a piece's own commands (e.g. a board's silhouette that
    follows an empty cell's cut line), which is not itself drawn as that piece."""
    a = math.radians(ang)
    ca, sa = math.cos(a), math.sin(a)

    def f(x, y):
        dx, dy = (x - origin[0]) * scale, (y - origin[1]) * scale
        return at[0] + dx * ca - dy * sa, at[1] + dx * sa + dy * ca

    return parse(source(key)).mapped(f, scale)


def piece(key, scale=1.0, ang=0.0, origin=(50.0, 50.0), at=(50.0, 50.0), name=None):
    """The geometry.json path `key`, scaled by `scale` and rotated by `ang` degrees (clockwise on screen) about
    `origin` (in the source's units), then moved so that `origin` lands on `at`."""
    a = math.radians(ang)
    ca, sa = math.cos(a), math.sin(a)
    ox, oy = origin
    ax, ay = at

    def f(x, y):
        dx, dy = (x - ox) * scale, (y - oy) * scale
        return ax + dx * ca - dy * sa, ay + dx * sa + dy * ca

    p = parse(source(key)).mapped(f, scale)
    p.src_map, p.src_scale = f, scale          # for details placed in the piece's own units (its highlight)
    USED.append((name or key, key, {"scale": scale, "ang": ang, "origin": origin, "at": at}, p))
    return p


SUBPATHS = []      # [(name, parent name, i0, i1, Path)]: slices of a placed piece (e.g. the shared seam of a pair)


def sub(parent, i0, i1, name, parent_name):
    """Commands i0..i1-1 of an already placed piece path as an open path (starting with M at the point the slice
    starts from). Used for a pair's shared seam, so the seam is exactly the pieces' own cut line."""
    cmds = parent.c
    start = cmds[i0 - 1][-2:]
    p = Path().M(*start)
    for c in cmds[i0:i1]:
        p.c.append(list(c))
    SUBPATHS.append((name, parent_name, i0, i1, p))
    return p
