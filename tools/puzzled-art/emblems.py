"""The nine Puzzled 2026 personality emblems: one drawing function per PuzzledPersonality key (round 2).

Each function draws in the badge kit's 100-unit box at roughly the final size (illus.fit() then centres the stroked
bounding box on (50, 50) with its longer side = 80); the layers and fill roles are the badge kit's (README of
tools/badge-art, "Icons"): face = constant fills, accent = the personality's accent wash + the house light, outline =
navy lines at one weight (4.5) with round caps and joins, interior details >= 2.5.

Round 2 rules (independent review + orchestrator, 2026-12-08): one dominant shape per emblem plus at most one accent;
at every overlap only ONE outline shows (never two outlines side by side: shared seams are drawn once); every
highlight and shade band is clipped inside its fill (kit.clip_in); fills only from the house palette (kit.PALETTE);
no text, letters or digits; jigsaw pieces only from geometry.json (pieces.py), large enough that each knob keeps its
fill, and never a socket filled navy.
"""
import math

import pieces
from kit import (NAVY, PLATE_R, Icon, Path, SW, arc, circle, clip_in, clock, fit, join, light, line, polyline,  # noqa: F401
                 reverse, rot, round_poly, rrect)


def ellipse(cx, cy, rx, ry):
    """An ellipse as 4 cubic Beziers (kappa)."""
    k = 0.5522847498
    p = Path().M(cx + rx, cy)
    p.C(cx + rx, cy + ry * k, cx + rx * k, cy + ry, cx, cy + ry)
    p.C(cx - rx * k, cy + ry, cx - rx, cy + ry * k, cx - rx, cy)
    p.C(cx - rx, cy - ry * k, cx - rx * k, cy - ry, cx, cy - ry)
    p.C(cx + rx * k, cy - ry, cx + rx, cy - ry * k, cx + rx, cy)
    return p.Z()


def star(cx, cy, ro, ri, n=5, ang=0.0, rr=(1.6, 0.9)):
    pts = [clock(cx, cy, ro if i % 2 == 0 else ri, ang + 180.0 * i / n) for i in range(2 * n)]
    return round_poly(pts, [rr[0] if i % 2 == 0 else rr[1] for i in range(2 * n)])


def sparkle(cx, cy, r, k=0.36):
    """A four-point shine star (one closed shape, concave sides)."""
    p = Path().M(cx, cy - r)
    for i in range(4):
        a0 = i * 90.0
        p.Q(*clock(cx, cy, r * k, a0 + 45.0), *clock(cx, cy, r, a0 + 90.0))
    return p.Z()


PIECE_MID = (55.8, 44.2)     # the middle of geometry.json's single piece WITH its knobs (top and right): centring it

HL_SEG = {   # one short straight highlight per piece, along its top edge, in the source's units: (edge y, x from, x to)
    "single": (20.0, 20.0, 42.8),               # top edge up to the knob's neck
    "pair0": (0.0, 0.0, 100.0),
    "pair1": (0.0, 100.0, 200.0),
    "board": (0.0, 0.0, 300.0),
    "grid8": (200.0, 200.0, 238.0),             # up to the socket's neck
    "g3cell4": (100.0, 100.0, 138.0),           # grid3x3 cell 4: top edge up to its socket's neck
    "g3cell5": (100.0, 200.0, 238.0),           # grid3x3 cell 5: top edge up to its knob's neck
}


def lit_piece(ic, pc, paint, cid, layer="accent", seg="single", share=0.75):
    """A geometry.json piece filled, with the house light as ONE short straight white stroke inside its body along
    the top edge, from the top-left corner and ending at least a stroke width before the first connector (never
    across an outline, never into a knob)."""
    ic.fill(layer, pc, paint)
    clip_in(ic, cid, pc)
    y, xa, xb = HL_SEG[seg]
    f, s = pc.src_map, pc.src_scale
    inset = (SW / 2 + 1.0 + 1.3) / s                  # half the outline + half the highlight + a gap
    x0, x1 = xa + inset + 1.2 / s, xb - (SW + 1.0) / s
    x1 = x0 + (x1 - x0) * share if seg in ("pair0", "pair1", "board") else x1
    ic.hl("accent", line(*f(x0, y + inset), *f(x1, y + inset)), width=2.0, clip=cid)

# =============================================================================================== perfectionist
def perfectionist():
    ic = Icon("pz-perfectionist", "The Polisher - a jigsaw piece, again and again", symmetric=False,
              notes="the project's single jigsaw piece (geometry.json) as the one big shape, in the accent, with one "
                    "short straight highlight; a thick coral 'again' arrow beside it, clear of it all the way, that "
                    "swings round the piece's right side and ends with its head pointing back at the piece; a "
                    "yellow sparkle above the piece, clear of it")
    pc = pieces.piece("single", scale=0.80, at=(42.0, 58.0), name="polished piece")
    w = LOOP_W
    loop = loop_arrow(LOOP_C[0], LOOP_C[1], LOOP_R_IN, LOOP_R_IN + w, LOOP_A[0], LOOP_A[1], LOOP_BARB * w,
                      LOOP_DEPTH * w)
    ic.fill("face", loop, "coral")
    lit_piece(ic, pc, "acc", "piece-in")
    shine = sparkle(*SHINE)
    ic.fill("face", shine, "yellow")
    ic.line(loop)
    ic.line(pc)
    ic.line(shine, width=3.4)
    return ic


LOOP_W = 13.6                    # the arrow band: 1.3 x round 3's 10.5
LOOP_R_IN = 20.0
LOOP_C = (88.0, 52.0)            # the loop's centre: right of the piece; its hole faces the right knob
LOOP_A = (330.0, 520.0)          # clock angles of the band: its tail starts CLEAR of the piece (review round 5: a
                                 # tail tucked behind the corner knotted the outlines), over, round and back to it
LOOP_BARB, LOOP_DEPTH = 0.25, 1.4    # the head: 1.5 x the band wide (0.25 x the band beyond each edge), 1.4 x deep
SHINE = (55.0, 1.0, 16.5)        # the sparkle (centre, radius): 106 px; 50 px of air to the piece, 82 px to the arrow


def loop_arrow(cx, cy, r_in, r_out, a0, a1, barb, depth):
    """A thick circular 'again' arrow as ONE closed outline (the muscle_memory badge's construction, replay_arrow):
    the annular band from clock angle a0 clockwise to a1, then an isosceles head whose base is the radius at a1
    (perpendicular to the band's end tangent), standing `barb` beyond both edges of the band, and whose tip lies
    `depth` along that tangent from the band's middle - straight, not bent onto the curve."""
    from shapely.geometry import Polygon
    from icons.draw import shapely_path
    rm = (r_in + r_out) / 2
    n = max(8, int(abs(a1 - a0) / 3))
    t = math.radians(a1)
    mx, my = clock(cx, cy, rm, a1)
    tip = (mx + depth * math.cos(t), my + depth * math.sin(t))
    pts = [clock(cx, cy, r_out, a0 + (a1 - a0) * i / n) for i in range(n + 1)]
    pts += [clock(cx, cy, r_out + barb, a1), tip, clock(cx, cy, r_in - barb, a1)]
    pts += [clock(cx, cy, r_in, a1 - (a1 - a0) * i / n) for i in range(n + 1)]
    return shapely_path(Polygon(pts).buffer(1.2, join_style="round").buffer(-1.2, join_style="round"))


# =============================================================================================== weekender
def weekender():
    ic = Icon("pz-weekender", "The Weekend Puzzler - a weekend calendar block with a piece, under a rising sun",
              symmetric=False,
              notes="a wide calendar page (sky header, two navy binder rings, white page): pale weekday cells and ONE "
                    "tall coral weekend block over all rows carrying a big white jigsaw piece (geometry.json, about "
                    "a third of the page's width, unoutlined); a yellow sun rising behind the page's top-right "
                    "corner, its eight rays plain navy strokes - the corner hides the lower ones")
    x0, x1, y0, yh, y1, rc = WK_PAGE
    page_outline = round_poly([(x0, y0), (x1, y0), (x1, y1), (x0, y1)], [rc, rc, rc, rc])
    ic.clip_out("page", page_outline)
    sx, sy, sr = WK_SUN
    sun = circle(sx, sy, sr)
    # the sun sits BEHIND the page: drawn first in the face layer, so the page's own fill hides its lower left
    ic.fill("face", sun, "acc")
    clip_in(ic, "sun-in", sun)
    light(ic, "face", sun, tl={"thresh": 0.5}, glint=False, shade=False, clip="sun-in")
    head = round_poly([(x0, yh), (x0, y0), (x1, y0), (x1, yh)], [0, rc, rc, 0])
    page = round_poly([(x0, yh), (x1, yh), (x1, y1), (x0, y1)], [0, 0, rc, rc])
    ic.fill("face", page, "paper")
    ic.fill("face", head, "sky")
    gx0, gx1, gy0, gy1, gap, bw = x0 + 5.0, x1 - 5.0, yh + 5.0, y1 - 5.5, 2.4, WK_BLOCK_W
    cols, rows = 5, 3
    cw = (gx1 - bw - gap - gx0 - gap * (cols - 1)) / cols
    ch = (gy1 - gy0 - gap * (rows - 1)) / rows
    for j in range(rows):
        for i in range(cols):
            ic.fill("face", rrect(gx0 + cw / 2 + i * (cw + gap), gy0 + ch / 2 + j * (ch + gap), cw, ch, 1.8), "#dfe6f3")
    bx = gx1 - bw / 2
    ic.fill("face", rrect(bx, (gy0 + gy1) / 2, bw, gy1 - gy0, 2.4), "coral")     # the weekend: one block
    pr = pieces.piece("single", scale=WK_PIECE, origin=PIECE_MID, at=(bx, (gy0 + gy1) / 2), name="weekend piece")
    ic.fill("face", pr, "#ffffff", opacity=0.96, cls="asym")
    ic.line(sun, clip="page")
    for a in WK_RAYS:                                          # eight rays; the page hides the ones behind it
        r0, r1 = sr + WK_RAY_GAP, sr + WK_RAY_GAP + WK_RAY_LEN
        if a in WK_HIDDEN:
            continue
        ic.line(line(*clock(sx, sy, r0, a), *clock(sx, sy, r1, a)), width=WK_RAY_W)
    ic.line(page_outline)
    ic.line(line(x0, yh, x1, yh))
    for rx in WK_RINGS:
        ic.ink(rrect(rx, y0, 5.6, 12.0, 2.8))
    return ic


WK_PAGE = (4.0, 86.0, 34.0, 47.0, 90.0, 8.0)        # x0, x1, y0 (top), yh (header line), y1, corner radius
WK_SUN = (84.0, 32.0, 12.5)
WK_RAY_W, WK_RAY_LEN = 3.6, 7.0
WK_RAY_GAP = 9.4                 # sun outline half (16 px) + one outline width of air (32 px) + the ray's cap (13 px)
                                 # at this drawing's ~6.6 px per unit (strokes do not scale with fit)
WK_RAYS = tuple(22.5 + 45.0 * k for k in range(8))
WK_HIDDEN = (202.5, 247.5)       # these two lie wholly behind the page; the other six wholly outside it, clear
                                 # of its outline (qa.py's outline gap check)
WK_RINGS = (20.0, 46.0)
WK_BLOCK_W, WK_PIECE = 32.0, 0.36


# =============================================================================================== explorer
def explorer():
    ic = Icon("pz-explorer", "The Explorer - a compass", symmetric=False,
              notes="a plain round compass: a thick bezel ring in the accent, a white dial with a navy star point at "
                    "north and short ticks at east, south and west, and a full-length two-colour needle (coral "
                    "north half, sky south half) pointing straight north")
    cx, cy, R, r = 50.0, 50.0, 40.0, 28.0
    bezel = circle(cx, cy, R)
    ic.fill("face", circle(cx, cy, r + 0.4), "paper")
    ic.fill("accent", Path().extend(bezel).extend(circle(cx, cy, r)), "acc", rule="evenodd")
    ring = Path().extend(bezel).extend(circle(cx, cy, r))
    clip_in(ic, "ring-in", ring)
    light(ic, "accent", bezel, tl={"thresh": 0.45}, glint=False, br={"thresh": 0.5}, clip="ring-in")
    ic.line(bezel)
    ic.line(circle(cx, cy, r))
    ic.ink(star(cx, cy - r + 6.0, 4.4, 1.6, 4, 0.0, (0.7, 0.4)))                # north: a star point
    for a in (90, 180, 270):
        ic.line(line(*clock(cx, cy, r - 3.4, a), *clock(cx, cy, r - 6.4, a)), width=3.2)
    a = 0.0
    nl, nw = r - 13.0, 6.2
    tip_n, tip_s = clock(cx, cy, nl, a), clock(cx, cy, nl, a + 180)
    sl, sr = clock(cx, cy, nw, a - 90), clock(cx, cy, nw, a + 90)
    ic.fill("face", round_poly([tip_n, sr, sl], [1.4, 0, 0]), "coral", cls="asym")
    ic.fill("face", round_poly([tip_s, sl, sr], [1.4, 0, 0]), "sky", cls="asym")
    ic.line(round_poly([tip_n, sr, tip_s, sl], [1.4, 0.8, 1.4, 0.8]), width=3.2, cls="asym")
    ic.line(line(*sl, *sr), width=2.6, cls="asym")
    ic.ink(circle(cx, cy, 3.2))
    return ic


# =============================================================================================== event_regular
def ticket_shape(x0, y0, x1, y1, rc, rn):
    cy = (y0 + y1) / 2
    p = Path().M(x0 + rc, y0).L(x1 - rc, y0).A(rc, x1, y0 + rc, 0, 1).L(x1, cy - rn).A(rn, x1, cy + rn, 0, 0)
    p.L(x1, y1 - rc).A(rc, x1 - rc, y1, 0, 1).L(x0 + rc, y1).A(rc, x0, y1 - rc, 0, 1).L(x0, cy + rn)
    p.A(rn, x0, cy - rn, 0, 0).L(x0, y0 + rc).A(rc, x0 + rc, y0, 0, 1).Z()
    return p


def ticket_stub(xs, y0, x1, y1, rc, rn):
    cy = (y0 + y1) / 2
    p = Path().M(xs, y0).L(x1 - rc, y0).A(rc, x1, y0 + rc, 0, 1).L(x1, cy - rn).A(rn, x1, cy + rn, 0, 0)
    p.L(x1, y1 - rc).A(rc, x1 - rc, y1, 0, 1).L(xs, y1).Z()
    return p


def event_regular():
    ic = Icon("pz-event-regular", "The Event Regular - two admission tickets", symmetric=False,
              notes="two admission tickets fanned from the left: the front one in the accent with a big white print "
                    "of the project's jigsaw piece (geometry.json) and a perforated pale stub; a sky ticket behind "
                    "it, turned further up, its left notch wholly above the front ticket, showing its whole stub - "
                    "you keep coming back")
    x0, y0, x1, y1, rc, rn = 10.0, 28.0, 86.0, 72.0, 5.0, 6.5
    xs = x1 - 20.0
    cx, cy = (x0 + x1) / 2, (y0 + y1) / 2
    fa, piv = -3.0, (16.0, 70.0)
    bdx, bdy, ba = EV_BACK
    F = lambda x, y: rot(x, y + 12.0, fa, *piv)                    # noqa: E731
    B = lambda x, y: rot(x + bdx, y + bdy, ba, *piv)                # noqa: E731
    front = ticket_shape(x0, y0, x1, y1, rc, rn).mapped(F)
    fstub = ticket_stub(xs, y0, x1, y1, rc, rn).mapped(F)
    back = ticket_shape(x0, y0, x1, y1, rc, rn).mapped(B)
    bstub = ticket_stub(xs, y0, x1, y1, rc, rn).mapped(B)
    # what hides the back ticket: the front ticket WITH its notches filled, grown by (a hair less than) half the
    # rendered outline, so the back ticket's lines end on the OUTER edge of the front outline, not on its middle
    e = EV_COVER_GROW
    cover = rrect(cx, cy, x1 - x0 + 2 * e, y1 - y0 + 2 * e, rc + e).mapped(F)
    ic.clip_out("cover", cover)
    ic.fill("face", back, "sky", clip="cover")
    ic.fill("face", bstub, "sky-pale", clip="cover")
    ic.fill("accent", front, "acc")
    ic.fill("accent", fstub, "acc-pale")
    clip_in(ic, "front-in", front)
    hy = y0 + 4.2                                                # one straight highlight, ending before the perforation
    ic.hl("accent", line(*F(x0 + rc + 1.0, hy), *F(xs - 6.0, hy)), width=2.0, clip="front-in")
    pr = pieces.piece("single", scale=EV_PIECE, ang=fa, origin=PIECE_MID, at=F((x0 + xs) / 2, cy),
                      name="ticket print")
    ic.fill("accent", pr, "#ffffff", opacity=0.96, cls="asym")
    ic.line(back, clip="cover")
    for k in range(5):                                           # perforations: navy dots (behind: clipped)
        ic.layers["outline"].append(("fill", circle(*B(xs, y0 + 5.0 + k * (y1 - y0 - 10.0) / 4), 1.6), NAVY, 1.0,
                                     "nonzero", "cover", None))
    ic.line(front)
    for k in range(5):
        ic.ink(circle(*F(xs, y0 + 5.0 + k * (y1 - y0 - 10.0) / 4), 1.6))
    return ic


EV_BACK = (21.0, 4.0, -22.0)     # the back ticket: shift x, shift y, turn (about the shared pivot)
EV_PIECE = 0.44                  # 1.3 x round 3's 0.34
EV_COVER_GROW = 2.0              # drawing units: the 32 px outline's half is 16 px = 2.1 units here (fit 0.82 x 9.2 px)


# =============================================================================================== no_peeking
def no_peeking():
    ic = Icon("pz-no-peeking", "The No-Peeker - a puzzle box picture under a blindfold", symmetric=False,
              notes="a puzzle box lid seen straight on: a coral frame whose picture panel (no frame line) shows one "
                    "big teal hill on a pale sky; a tall lavender blindfold strip tied across the panel carries a "
                    "wide closed eye (about 70 % of the strip) with three thick lashes")
    lid = rrect(50.0, 44.0, 88.0, 66.0, 6.0)                     # x 6..94, y 11..77
    panel = rrect(50.0, 44.0, 74.0, 52.0, 3.0)                   # x 13..87, y 18..70: colour edge only
    ba, bh, by = 4.0, NP_BAND_H, NP_BAND_Y                                     # the blindfold's tilt (clockwise) and height
    B = lambda x, y: rot(x, y, ba, 50.0, by)                   # noqa: E731
    band = rrect(50.0, by, 96.0, bh, 5.0, ba)
    hill = Path().M(10.0, 74.0).L(10.0, 66.0).C(22.0, 56.0, 42.0, 54.0, 58.0, 60.0).C(70.0, 64.0, 82.0, 69.0, 92.0, 74.0).Z()
    ic.clip_out("band", band)
    clip_in(ic, "panel", panel)
    ic.fill("face", lid, "coral")
    ic.fill("face", panel, "sky-pale")
    ic.fill("face", hill, "teal-deep", clip="panel")
    clip_in(ic, "lid-in", lid)
    ic.hl("accent", line(12.5, 15.5, 40.0, 15.5), width=2.0, clip="lid-in")
    ic.fill("face", band, "lavender")
    ic.line(lid, clip="band")
    ic.line(band)
    hw, sag, ey = NP_EYE_HW, NP_EYE_SAG, NP_EYE_Y                 # the eye in the band's frame (centre 50, by)
    p0, p1, p2, p3 = (-hw, ey), (-hw * 0.45, ey + sag * 1.33), (hw * 0.45, ey + sag * 1.33), (hw, ey)
    pts = [B(50.0 + x, by + y) for x, y in (p0, p1, p2, p3)]
    ic.line(Path().M(*pts[0]).C(*pts[1], *pts[2], *pts[3]))
    for t in (0.24, 0.5, 0.76):                                  # three thick lashes: navy capsules on the lid line
        bx = (1 - t) ** 3 * p0[0] + 3 * (1 - t) ** 2 * t * p1[0] + 3 * (1 - t) * t ** 2 * p2[0] + t ** 3 * p3[0]
        by_ = (1 - t) ** 3 * p0[1] + 3 * (1 - t) ** 2 * t * p1[1] + 3 * (1 - t) * t ** 2 * p2[1] + t ** 3 * p3[1]
        ddx = 3 * (1 - t) ** 2 * (p1[0] - p0[0]) + 6 * (1 - t) * t * (p2[0] - p1[0]) + 3 * t ** 2 * (p3[0] - p2[0])
        ddy = 3 * (1 - t) ** 2 * (p1[1] - p0[1]) + 6 * (1 - t) * t * (p2[1] - p1[1]) + 3 * t ** 2 * (p3[1] - p2[1])
        dl = math.hypot(ddx, ddy)
        nx, ny = -ddy / dl, ddx / dl
        if ny < 0:
            nx, ny = -nx, -ny
        r0, r1 = 1.0, 1.0 + NP_LASH_LEN                          # from on the lid line out to its tip
        mx, my = bx + nx * (r0 + r1) / 2, by_ + ny * (r0 + r1) / 2
        lash = rrect(*B(50.0 + mx, by + my), NP_LASH_W, r1 - r0 + NP_LASH_W, NP_LASH_W / 2,
                     ba + math.degrees(math.atan2(nx, -ny)) + 180.0)
        ic.ink(lash)
    return ic


NP_BAND_H, NP_BAND_Y = 30.0, 42.0     # 1.3 x round 3's 23; a little higher, so the hill shows below it
NP_EYE_HW, NP_EYE_SAG, NP_EYE_Y = 33.5, 10.0, -7.5     # the eye: 67 of the strip's 96 (70 %)
NP_LASH_W, NP_LASH_LEN = 5.6, 4.2                       # lashes: ink capsules 1.4 x as thick as round 3's 4.0 strokes,
                                                        # 1.5 x as long overall


# =============================================================================================== team_player
def team_player():
    ic = Icon("pz-team-player", "The Team Player - two jigsaw pieces clicking together", symmetric=False,
              notes="two side-by-side pieces of the project's 3 x 3 puzzle (geometry.json grid3x3, middle row: "
                    "cells 4 and 5), coral and the accent, joined along ONE shared seam (their own cut line, drawn "
                    "once); each keeps its other knobs and sockets, so the pair reads as jigsaw pieces first; "
                    "tilted slightly up to the right, filling three quarters of the plate's width")
    s_, ang, c = TP_SCALE, TP_ANG, (50.0, 50.0)
    o = (200.0, 150.0)                                           # the middle of the pair: on the seam
    left = pieces.piece("g3cell4", scale=s_, ang=ang, origin=o, at=c, name="left piece")
    right = pieces.piece("g3cell5", scale=s_, ang=ang, origin=o, at=c, name="right piece")
    # cell 4 = M100 100 L138 100 C.. L162 100 L200 100 | L200 138 C.. L200 162 L200 200 | L162 200 ...: commands
    # 4..6 are the cut line between cells 4 and 5 (x = 200), from corner (200, 100) to corner (200, 200)
    seam = pieces.sub(left, 4, 7, "seam", "left piece")
    lit_piece(ic, left, "coral", "left-in", layer="face", seg="g3cell4")
    lit_piece(ic, right, "acc", "right-in", seg="g3cell5")
    # the pair's outer border, from the cells' own commands: cell 5 from the seam's top corner round to its bottom
    # corner, then cell 4 from there round to the top corner (the seam itself is drawn once, above)
    L, R = left.c, right.c
    border = Path().M(*R[0][-2:])
    for cmd in R[1:7] + L[7:12] + [["L", *L[0][-2:]]] + L[1:4]:
        border.c.append(list(cmd))
    border.Z()
    ic.line(seam, width=3.4)
    ic.line(border)
    return ic


TP_SCALE, TP_ANG = 0.40, -8.0


# =============================================================================================== zen
def zen():
    ic = Icon("pz-zen", "The Zen Puzzler - a steaming cup of tea and one piece", symmetric=False,
              notes="a round teacup in the accent with a loop handle on the right, two soft steam curls rising, and "
                    "one big yellow jigsaw piece (geometry.json, about the cup's height, barely turned) resting "
                    "beside it with a clear gap - all the time in the world")
    cx, top, bot, hw = 64.0, 44.0, 82.0, 26.0
    cup = Path().M(cx - hw, top).L(cx + hw, top).C(cx + hw, bot - 14.0, cx + 15.0, bot, cx, bot)
    cup.C(cx - 15.0, bot, cx - hw, bot - 14.0, cx - hw, top).Z()
    hx, hy = cx + hw - 1.0, top + 13.0
    handle = ellipse(hx, hy, 10.0, 9.0)                          # the handle: one outline-weight loop
    pc = pieces.piece("single", scale=0.66, ang=-6.0, origin=(50.0, 80.0), at=(4.0, bot), name="resting piece")
    ic.clip_out("cup", cup)
    ic.fill("accent", cup, "acc")
    clip_in(ic, "cup-in", cup)
    light(ic, "accent", cup, tl={"thresh": 0.30, "trim": 0.10}, glint=False, shade=False, clip="cup-in")
    lit_piece(ic, pc, "yellow", "pc-in", layer="face")
    ic.line(handle, clip="cup")
    ic.line(cup)
    ic.line(pc)
    for sx_ in (55.0, 72.0):                                    # two soft steam curls
        st = Path().M(sx_, top - 6.0).C(sx_ - 6.0, top - 12.0, sx_ + 6.0, top - 18.0, sx_, top - 24.0)
        st.C(sx_ - 5.0, top - 29.0, sx_ + 2.0, top - 33.0, sx_ + 1.0, top - 36.0)
        ic.line(st, width=3.6)
    return ic


# =============================================================================================== steady
def steady():
    ic = Icon("pz-steady", "The Metronome - a ticking metronome", symmetric=False,
              notes="a pyramid metronome: a coral case on a lavender base, a white window, a navy rod (behind its "
                    "weight) leaning right from a round pivot, a sky weight (one rounded trapezoid) on the rod, and "
                    "two small motion arcs trailing the rod tip; the tip stays inside the window")
    case = round_poly([(31.0, 12.0), (69.0, 12.0), (84.0, 80.0), (16.0, 80.0)], [6.0, 6.0, 0.0, 0.0])
    base = rrect(50.0, 85.0, 78.0, 10.0, 5.0)
    win = round_poly([(39.0, 21.0), (61.0, 21.0), (71.0, 70.0), (29.0, 70.0)], [3.0, 3.0, 3.0, 3.0])
    ic.clip_out("case", case)
    ic.fill("face", base, "lavender")
    ic.fill("accent", case, "acc")
    clip_in(ic, "case-in", Path().extend(case).extend(win))
    light(ic, "accent", case, tl={"thresh": 0.3, "trim": 0.1}, glint=False, shade=False, clip="case-in")
    ic.fill("face", win, "paper")
    piv, ang, L = (50.0, 62.0), 8.0, 33.0
    tip = clock(*piv, L, ang)
    wc = clock(*piv, 15.5, ang)
    wt = round_poly([rot(x, y, ang, *wc) for x, y in ((wc[0] - 7.0, wc[1] - 6.5), (wc[0] + 7.0, wc[1] - 6.5),
                                                      (wc[0] + 10.0, wc[1] + 6.5), (wc[0] - 10.0, wc[1] + 6.5))],
                    [2.6, 2.6, 2.8, 2.8])
    ic.fill("accent", wt, "sky")
    ic.clip_out("weight", wt)
    ic.line(base, clip="case")
    ic.line(case)
    ic.line(win, width=3.0)
    rod = round_poly([rot(x, y, ang, *piv) for x, y in ((piv[0] - 3.2, piv[1]), (piv[0] - 3.2, piv[1] - L),
                                                         (piv[0] + 3.2, piv[1] - L), (piv[0] + 3.2, piv[1]))],
                     [0, 3.2, 3.2, 0])                         # the rod: a solid navy bar, behind the weight
    ic.layers["outline"].append(("fill", rod, NAVY, 1.0, "nonzero", "weight", None))
    ic.line(wt, width=3.4)
    ic.ink(circle(*piv, 5.0))
    for r_, a0, a1 in ((L - 1.0, ang - 26.0, ang - 12.0), (L - 7.0, ang - 27.0, ang - 15.0)):   # trailing arcs
        ic.line(arc(*piv, r_, a0, a1), width=3.0)
    return ic


# =============================================================================================== marathoner
def marathoner():
    ic = Icon("pz-marathoner", "The Marathoner - a puzzle bigger than the frame, one piece to go", symmetric=False,
              notes="a big 3 x 3 jigsaw (geometry.json grid3x3) seen from above, larger than the plate on every side: "
                    "it stops a thin ring inside the plate's rim, so no board edge or corner shows; flat sky board, "
                    "its cut lines drawn once; its middle cell is empty and that cell's own four-connector piece, in "
                    "coral, lies on the board beside the gap, slightly turned - the last piece of a long haul")
    ic.canvas_box = True                       # drawn in canvas units: 100 = 1024 px, the plate = circle(50, 50, 48)
    rc = PLATE_R * 100.0 - MA_RING                               # the board stops this far inside the plate's rim
    g = MA_CELL / 100.0
    gx = gy = 50.0 - 1.5 * MA_CELL                               # the board's top-left corner (off the plate)
    G = lambda x, y: (gx + x * g, gy + y * g)                    # noqa: E731
    cut = circle(50.0, 50.0, rc)
    cuts = pieces.piece("g3lines", scale=g, origin=(0.0, 0.0), at=(gx, gy), name="board cut lines")
    ldx, ldy, lang = MA_LOOSE
    loose = pieces.piece("g3cell4", scale=g, ang=lang, origin=(150.0, 150.0), at=G(150.0 + ldx / g, 150.0 + ldy / g),
                         name="last piece")
    # the gap: the middle cell's own outline (geometry.json grid3x3 cell 4, placed, not drawn as a piece)
    hole = pieces.place("g3cell4", scale=g, origin=(0.0, 0.0), at=(gx, gy))
    board = Path().M(*G(0.0, 0.0)).L(*G(300.0, 0.0)).L(*G(300.0, 300.0)).L(*G(0.0, 300.0)).Z().extend(hole)
    clip_in(ic, "cut", cut)
    clip_in(ic, "board-vis", Path().extend(cut).extend(loose))   # evenodd: the board's disc minus the loose piece
    ic.fill("accent", board, "acc", rule="evenodd", clip="cut")
    # the one highlight: inside the loose piece only, along its top edge from the corner to before its socket
    # (canvas units: the outline is 3.125 units here, not illus.SW, so lit_piece's insets do not apply)
    ic.fill("accent", loose, "coral")
    clip_in(ic, "loose-in", loose)
    f = loose.src_map
    ins = (MA_OUTLINE / 2 + 0.7 + 0.9) / g                     # half the outline + half the highlight + a gap
    ic.hl("accent", line(*f(100.0 + ins + 0.6 / g, 100.0 + ins), *f(138.0 - (MA_OUTLINE + 0.7) / g, 100.0 + ins)),
          width=2.0, clip="loose-in")
    ic.line(cuts, width=MA_SEAM, clip="board-vis")              # every cut line once
    ic.line(hole, clip="board-vis")                              # the gap's edge at the outline weight
    ic.line(loose)
    ic.inside_plate = [loose, hole]                              # qa.py: these stay PLATE_CLEAR inside the plate
    return ic


MA_CELL = 31.5                   # a cell, in canvas units (323 px): 3 cells cover the board's disc on every side
MA_RING = 14.0 / 10.24           # a 14 px ring of the plate's colour between the board and the plate's rim
MA_SEAM = 3.4                    # the cut lines: 24 px (as the Team Player's seam)
MA_LOOSE = (10.0, -6.0, -6.0)    # the loose piece: just off its gap (x, y), turned; every knob and socket of the
                                 # board it overlaps is wholly under it or clear of its outline
MA_OUTLINE = 32.0 / 10.24        # the 32 px outline in canvas units
# Grid offset (centred) and cell size: the ring cuts only straight runs of the cut lines - every knob and socket
# stays at least 6 units off it - and the smallest piece left inside the ring is 43 % of a cell (no slivers).


EMBLEMS = {  # PuzzledPersonality key -> drawing function (the ONE list; build.py and qa.py read it), enum order
    "perfectionist": perfectionist,
    "weekender": weekender,
    "explorer": explorer,
    "event_regular": event_regular,
    "no_peeking": no_peeking,
    "team_player": team_player,
    "zen": zen,
    "steady": steady,
    "marathoner": marathoner,
}

# Keys that ship WITHOUT an emblem (2026-12-08: no Polisher drawing passed review round 6, no Marathoner drawing passed
# round 5). Their drawing code stays
# for previews (build.py --only <key> --out <dir>), but nothing is written to public/ for them: the page shows a plain
# accent disc with the name, the share card the piece fallback.
CUT = ("perfectionist", "marathoner")
SHIPPED = [k for k in EMBLEMS if k not in CUT]   # what build.py writes and --check / qa.py check, enum order


def plain_piece(key):
    """The plain fallback of any key: ONE big geometry.json single piece in the key's accent, with the house outline
    and one short highlight, on the same plate. Nothing else."""
    ic = Icon("pz-" + key.replace("_", "-"), "Puzzled 2026 - a jigsaw piece", symmetric=False,
              notes="the project's single jigsaw piece (geometry.json), centred, in the accent, one short highlight")
    pc = pieces.piece("single", scale=0.8, origin=PIECE_MID, at=(50.0, 50.0), name="piece")
    lit_piece(ic, pc, "acc", "piece-in")
    ic.line(pc)
    return ic


VARIANTS = {"fallback": plain_piece}     # build.py / qa.py --variant: an alternative drawing for any key


def draw(key, variant=None):
    icon = VARIANTS[variant](key) if variant else EMBLEMS[key]()
    if getattr(icon, "canvas_box", False):           # drawn in canvas units already (kit.placement): never fitted
        return icon
    icon, _ = fit(icon)
    return icon
