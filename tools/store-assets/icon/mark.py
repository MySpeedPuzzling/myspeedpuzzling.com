"""Geometry of the MySpeedPuzzling mark, redrawn for app-icon sizes.

The website logo (public/img/speedpuzzling-logo.svg) is a stopwatch fused into a jigsaw piece: the round watch case is
the piece's top side, the crown sits on top, the piece has one round knob on the left, right and bottom. At 29-60 px
its tick marks, ghost hands, glass highlights and speed lines turn to mush, so the icon redraws the same idea with
fewer, bolder parts. Everything is built with shapely in "units" (the piece body's half side = 1, y grows downwards)
and turned into SVG path data by the caller.

Jigsaw rule (docs/design-system/prompts/style-prefix.md): every knob/socket is the same circle on the same neck,
centred on its side, one per side.
"""

from __future__ import annotations

import math

from shapely import affinity
from shapely.geometry import LineString, Point, Polygon, box
from shapely.ops import unary_union

RES = 96  # circle segments per quarter: smooth at 1024 px

# One knob for every side of every piece - identical size everywhere.
KNOB_R = 0.28        # knob circle radius
KNOB_NECK = 0.15     # neck half-width: narrower than the knob, and the knob sits far enough out that the neck shows
KNOB_DIST = 1.30     # knob centre distance from the body centre (body half side = 1)


def rounded_box(x0, y0, x1, y1, r):
    return box(x0 + r, y0 + r, x1 - r, y1 - r).buffer(r, quad_segs=RES)


def knob(side: str):
    """One outward knob (circle on a neck) for side 'left' | 'right' | 'bottom' | 'top' of a body of half side 1."""
    neck = box(-KNOB_NECK, 0.0, KNOB_NECK, KNOB_DIST)  # pointing down (+y)
    shape = unary_union([neck, Point(0, KNOB_DIST).buffer(KNOB_R, quad_segs=RES)])
    angle = {"bottom": 0, "left": 90, "top": 180, "right": 270}[side]
    return affinity.rotate(shape, angle, origin=(0, 0))


def socket(side: str):
    """The matching socket: exactly the knob shape mirrored into the body."""
    neck = box(-KNOB_NECK, 1.0 - (KNOB_DIST - 1.0), KNOB_NECK, 1.01)
    shape = unary_union([neck, Point(0, 1.0 - (KNOB_DIST - 1.0)).buffer(KNOB_R, quad_segs=RES)])
    angle = {"bottom": 0, "left": 90, "top": 180, "right": 270}[side]
    return affinity.rotate(shape, angle, origin=(0, 0))


def stroke(points, width):
    return LineString(points).buffer(width / 2.0, quad_segs=RES, cap_style="round", join_style="round")


class Mark:
    """The logo idea: round watch case on top of a piece body, knobs left/right/bottom, crown + two pushers."""

    CASE_R = 1.0   # = the body's half side, so the side knobs meet the same edge above and below their neck
    FACE_R = 0.72

    def __init__(self, pushers: bool = True, ticks: int = 4, hand_w: float = 0.13):
        self.pushers = pushers
        self.ticks = ticks
        self.hand_w = hand_w

    def crown(self):
        stem = box(-0.11, -1.16, 0.11, -0.85)
        cap = rounded_box(-0.27, -1.40, 0.27, -1.12, 0.13)
        return unary_union([stem, cap])

    def pusher(self, deg):
        # a short stem + rounded cap, rotated around the case centre
        stem = box(-0.09, -1.10, 0.09, -0.85)
        cap = rounded_box(-0.19, -1.27, 0.19, -1.05, 0.11)
        return affinity.rotate(unary_union([stem, cap]), deg, origin=(0, 0))

    def silhouette(self):
        parts = [
            Point(0, 0).buffer(self.CASE_R, quad_segs=RES),
            rounded_box(-1.0, -0.02, 1.0, 1.0, 0.16),
            knob("left"), knob("right"), knob("bottom"),
            self.crown(),
        ]
        if self.pushers:
            parts += [self.pusher(-45), self.pusher(45)]
        return unary_union(parts)

    def face(self):
        return Point(0, 0).buffer(self.FACE_R, quad_segs=RES)

    def hands(self):
        w = self.hand_w
        minute = stroke([(0, 0), (0, -0.50)], w)
        a = math.radians(60)  # hour hand pointing to "2"
        hour = stroke([(0, 0), (0.36 * math.sin(a), -0.36 * math.cos(a))], w)
        return unary_union([minute, hour])

    def hub(self):
        return Point(0, 0).buffer(0.10, quad_segs=RES)

    def tick_marks(self):
        out = []
        n = self.ticks
        for i in range(n):
            ang = 2 * math.pi * i / n
            if n == 4 and i == 0:
                pass
            r0, r1 = 0.53, 0.62
            out.append(stroke([(r0 * math.sin(ang), -r0 * math.cos(ang)), (r1 * math.sin(ang), -r1 * math.cos(ang))], 0.085))
        return unary_union(out) if out else Polygon()


class PieceWatch:
    """A real jigsaw piece first: square body, socket left, knobs right + bottom, and the top knob is the crown.
    The dial sits inside the body."""

    FACE_R = 0.66

    def __init__(self, hand_w: float = 0.14):
        self.hand_w = hand_w

    def silhouette(self):
        body = rounded_box(-1.0, -1.0, 1.0, 1.0, 0.18)
        shape = unary_union([body, knob("top"), knob("right"), knob("bottom")])
        return shape.difference(socket("left"))

    def crown_lines(self):
        cy = -KNOB_DIST
        return unary_union([stroke([(x, cy - 0.15), (x, cy + 0.15)], 0.075) for x in (-0.11, 0.0, 0.11)])

    def face(self):
        return Point(0.04, 0.02).buffer(self.FACE_R, quad_segs=RES)

    def hands(self):
        c = (0.04, 0.02)
        w = self.hand_w
        minute = stroke([c, (c[0], c[1] - 0.47)], w)
        a = math.radians(60)
        hour = stroke([c, (c[0] + 0.34 * math.sin(a), c[1] - 0.34 * math.cos(a))], w)
        return unary_union([minute, hour])

    def hub(self):
        return Point(0.04, 0.02).buffer(0.10, quad_segs=RES)

    def tick_marks(self):
        c = (0.04, 0.02)
        out = []
        for i in range(4):
            ang = 2 * math.pi * i / 4
            r0, r1 = 0.49, 0.58
            out.append(stroke([(c[0] + r0 * math.sin(ang), c[1] - r0 * math.cos(ang)),
                               (c[0] + r1 * math.sin(ang), c[1] - r1 * math.cos(ang))], 0.085))
        return unary_union(out)


def path_d(geom, tx) -> str:
    """SVG path data for a (multi)polygon, mapping unit coords through tx(x, y) -> (px, py)."""
    polys = [geom] if geom.geom_type == "Polygon" else list(getattr(geom, "geoms", []))
    out = []
    for p in polys:
        if p.is_empty or p.geom_type != "Polygon":
            continue
        for ring in [p.exterior, *p.interiors]:
            pts = [tx(x, y) for x, y in ring.coords]
            out.append("M" + " L".join(f"{x:.2f},{y:.2f}" for x, y in pts) + "Z")
    return " ".join(out)


def extent_radius(geom, centre=(0.0, 0.0)) -> float:
    """Farthest point of the geometry from centre (for fitting into a safe circle)."""
    cx, cy = centre
    polys = [geom] if geom.geom_type == "Polygon" else list(geom.geoms)
    return max(math.hypot(x - cx, y - cy) for p in polys for x, y in p.exterior.coords)
