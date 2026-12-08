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
    """A path string of geometry.json by key: 'single', 'pair0', 'pair1', 'grid0'..'grid3'."""
    g = _load()
    if key == "single":
        return g["singlePiece"]["path"]
    if key.startswith("pair"):
        return g["pair"]["paths"][int(key[4:])]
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
    USED.append((name or key, key, {"scale": scale, "ang": ang, "origin": origin, "at": at}, p))
    return p
