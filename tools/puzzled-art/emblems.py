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
from kit import (NAVY, Icon, Path, SW, arc, circle, clip_in, clock, fit, join, light, line, polyline,  # noqa: F401
                 reverse, rot, round_poly, rrect)
from icons.draw import replay_arrow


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


HL_SEG = {   # one short straight highlight per piece, along its top edge, in the source's units: (edge y, x from, x to)
    "single": (20.0, 20.0, 42.8),               # top edge up to the knob's neck
    "pair0": (0.0, 0.0, 100.0),
    "pair1": (0.0, 100.0, 200.0),
    "board": (0.0, 0.0, 300.0),
    "grid8": (200.0, 200.0, 238.0),             # up to the socket's neck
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
                    "short straight highlight; a coral 'again' arrow (a 270 deg loop with a filled triangle head) at "
                    "its top right, clear of the piece by a stroke width; a white shine at the top left")
    pc = pieces.piece("single", scale=0.80, at=(42.0, 58.0), name="polished piece")
    loop = replay_arrow(94.0, 16.0, 12.5, 23.0, 240.0, 510.0, 5.5, 40.0)
    lit_piece(ic, pc, "acc", "piece-in")
    ic.fill("face", loop, "coral")
    shine = sparkle(12.0, 22.0, 8.0)
    ic.fill("accent", shine, "#ffffff")
    ic.line(loop)
    ic.line(pc)
    ic.line(shine, width=3.4)
    return ic


# =============================================================================================== weekender
def weekender():
    ic = Icon("pz-weekender", "The Weekend Puzzler - the weekend columns of a calendar under the sun", symmetric=False,
              notes="a wide calendar page (sky header, two navy binder rings, white page) with a 7-column grid of "
                    "chunky day cells; the last two columns (Saturday, Sunday) in coral; a round yellow sun with "
                    "separate rounded rays, clear of the page, above its top-right corner")
    x0, x1, y0, yh, y1, rc = 8.0, 80.0, 32.0, 45.0, 88.0, 8.0
    page_outline = round_poly([(x0, y0), (x1, y0), (x1, y1), (x0, y1)], [rc, rc, rc, rc])
    ic.clip_out("page", page_outline)
    sx, sy, sr = 88.0, 17.0, 10.0
    rays = [rrect(*clock(sx, sy, sr + 8.5, a), 6.6, 9.5, 3.3, a) for a in (270, 315, 0, 45, 90, 135)]
    sun = circle(sx, sy, sr)
    for r_ in rays:
        ic.fill("face", r_, "yellow")
    ic.fill("accent", sun, "acc")
    clip_in(ic, "sun-in", sun)
    light(ic, "accent", sun, tl={"thresh": 0.5}, glint=False, shade=False, clip="sun-in")
    head = round_poly([(x0, yh), (x0, y0), (x1, y0), (x1, yh)], [0, rc, rc, 0])
    page = round_poly([(x0, yh), (x1, yh), (x1, y1), (x0, y1)], [0, 0, rc, rc])
    ic.fill("face", page, "paper")
    ic.fill("face", head, "sky")
    cols, rows = 7, 3
    gx0, gx1, gy0, gy1, gap = x0 + 5.0, x1 - 5.0, yh + 5.0, y1 - 5.5, 2.4
    cw = (gx1 - gx0 - gap * (cols - 1)) / cols
    ch = (gy1 - gy0 - gap * (rows - 1)) / rows
    for j in range(rows):
        for i in range(cols):
            cell = rrect(gx0 + cw / 2 + i * (cw + gap), gy0 + ch / 2 + j * (ch + gap), cw, ch, 1.8)
            ic.fill("face", cell, "coral" if i >= cols - 2 else "#dfe6f3")
    for r_ in rays:
        ic.line(r_, width=3.0)
    ic.line(sun)
    ic.line(page_outline)
    ic.line(line(x0, yh, x1, yh))
    for rx in (26.0, 62.0):
        ic.ink(rrect(rx, y0, 5.6, 12.0, 2.8))
    return ic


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
              notes="two admission tickets fanned from the left: the front one in the accent with a white print of "
                    "the project's jigsaw piece (geometry.json) and a perforated pale stub; a sky ticket behind it, "
                    "turned further up, showing its whole stub and notch - you keep coming back")
    x0, y0, x1, y1, rc, rn = 10.0, 34.0, 86.0, 66.0, 5.0, 6.0
    xs = x1 - 20.0
    cx, cy = 48.0, 50.0
    fa, ba, piv = -3.0, -22.0, (16.0, 66.0)
    F = lambda x, y: rot(x, y + 12.0, fa, *piv)                    # noqa: E731
    B = lambda x, y: rot(x + 21.0, y + 4.0, ba, *piv)               # noqa: E731
    front = ticket_shape(x0, y0, x1, y1, rc, rn).mapped(F)
    fstub = ticket_stub(xs, y0, x1, y1, rc, rn).mapped(F)
    back = ticket_shape(x0, y0, x1, y1, rc, rn).mapped(B)
    bstub = ticket_stub(xs, y0, x1, y1, rc, rn).mapped(B)
    # what hides the back ticket: the front ticket WITH its notches filled, so no sliver of the back ticket shows
    # through a notch and the back outline never meets the front outline inside a notch
    cover = rrect(cx, cy, x1 - x0, y1 - y0, rc).mapped(F)
    ic.clip_out("cover", cover)
    ic.fill("face", back, "sky", clip="cover")
    ic.fill("face", bstub, "sky-pale", clip="cover")
    ic.fill("accent", front, "acc")
    ic.fill("accent", fstub, "acc-pale")
    clip_in(ic, "front-in", front)
    light(ic, "accent", front, tl={"thresh": 0.5, "trim": 0.10}, glint=False, shade=False, clip="front-in")
    pr = pieces.piece("single", scale=0.34, ang=fa, at=F(36.0, 52.8), name="ticket print")
    ic.fill("accent", pr, "#ffffff", opacity=0.96, cls="asym")
    ic.line(back, clip="cover")
    for k in range(5):                                           # perforations: navy dots (behind: clipped)
        ic.layers["outline"].append(("fill", circle(*B(xs, y0 + 5.0 + k * (y1 - y0 - 10.0) / 4), 1.6), NAVY, 1.0,
                                     "nonzero", "cover", None))
    ic.line(front)
    for k in range(5):
        ic.ink(circle(*F(xs, y0 + 5.0 + k * (y1 - y0 - 10.0) / 4), 1.6))
    return ic


# =============================================================================================== no_peeking
def no_peeking():
    ic = Icon("pz-no-peeking", "The No-Peeker - a puzzle box with a blindfold over its picture", symmetric=False,
              notes="a puzzle box seen straight on: a coral lid whose picture panel (no frame line) shows a tiny "
                    "landscape - a sun and a teal hill on a pale sky; a lavender blindfold strip tied across the "
                    "panel carries a big closed eye (about 60 % of the lid width, three thick lashes); the sky "
                    "bottom box shows under the lid")
    lid = rrect(50.0, 44.0, 88.0, 66.0, 6.0)                     # x 6..94, y 11..77
    base = polyline([(11.0, 70.0), (89.0, 70.0), (89.0, 86.0), (11.0, 86.0)], closed=True)
    panel = rrect(50.0, 44.0, 74.0, 52.0, 3.0)                   # x 13..87, y 18..70: colour edge only
    ba = 4.0                                                     # the blindfold's tilt (clockwise)
    B = lambda x, y: rot(x, y, ba, 50.0, 46.0)                   # noqa: E731
    band = rrect(50.0, 46.0, 96.0, 23.0, 5.0, ba)
    hill = Path().M(10.0, 74.0).L(10.0, 64.0).C(20.0, 55.0, 38.0, 52.0, 50.0, 59.0).C(60.0, 64.0, 66.0, 68.0, 70.0, 74.0).Z()
    sun = circle(73.0, 25.0, 5.5)
    ic.clip_out("lid", lid)
    ic.clip_out("band", band)
    base_u = polyline([(11.0, 77.0), (11.0, 86.0), (89.0, 86.0), (89.0, 77.0)])   # the base below the lid
    clip_in(ic, "panel", panel)
    ic.fill("accent", base, "acc", clip="lid")
    ic.fill("face", lid, "coral")
    ic.fill("face", panel, "sky-pale")
    ic.fill("face", hill, "teal-deep", clip="panel")
    ic.fill("face", sun, "yellow", clip="panel")
    clip_in(ic, "lid-in", lid)
    ic.hl("accent", line(12.5, 15.5, 40.0, 15.5), width=2.0, clip="lid-in")
    ic.fill("face", band, "lavender")
    ic.line(base_u)
    ic.line(lid, clip="band")
    ic.line(band)
    hw, sag, ey = 25.0, 8.0, -5.0                                # the eye in the band's frame (centre 50, 47)
    p0, p1, p2, p3 = (-hw, ey), (-hw * 0.45, ey + sag * 1.33), (hw * 0.45, ey + sag * 1.33), (hw, ey)
    pts = [B(50.0 + x, 46.0 + y) for x, y in (p0, p1, p2, p3)]
    ic.line(Path().M(*pts[0]).C(*pts[1], *pts[2], *pts[3]))
    for t in (0.22, 0.5, 0.78):                                  # three thick lashes
        bx = (1 - t) ** 3 * p0[0] + 3 * (1 - t) ** 2 * t * p1[0] + 3 * (1 - t) * t ** 2 * p2[0] + t ** 3 * p3[0]
        by_ = (1 - t) ** 3 * p0[1] + 3 * (1 - t) ** 2 * t * p1[1] + 3 * (1 - t) * t ** 2 * p2[1] + t ** 3 * p3[1]
        ddx = 3 * (1 - t) ** 2 * (p1[0] - p0[0]) + 6 * (1 - t) * t * (p2[0] - p1[0]) + 3 * t ** 2 * (p3[0] - p2[0])
        ddy = 3 * (1 - t) ** 2 * (p1[1] - p0[1]) + 6 * (1 - t) * t * (p2[1] - p1[1]) + 3 * t ** 2 * (p3[1] - p2[1])
        dl = math.hypot(ddx, ddy)
        nx, ny = -ddy / dl, ddx / dl
        if ny < 0:
            nx, ny = -nx, -ny
        ic.line(line(*B(50.0 + bx + nx * 2.2, 46.0 + by_ + ny * 2.2), *B(50.0 + bx + nx * 4.9, 46.0 + by_ + ny * 4.9)),
                width=4.0)
    return ic


# =============================================================================================== team_player
def team_player():
    ic = Icon("pz-team-player", "The Team Player - two jigsaw pieces clicking together", symmetric=False,
              notes="the project's pair (geometry.json): two pieces of a 2 x 1 puzzle that fit, coral and the "
                    "accent, joined along ONE shared seam (the pieces' own cut line, drawn once), tilted up to the "
                    "right; two small white sparkles at its outer corners - a good match")
    s, ang, c = 0.40, -14.0, (50.0, 54.0)
    left = pieces.piece("pair0", scale=s, ang=ang, origin=(100.0, 50.0), at=c, name="left piece")
    right = pieces.piece("pair1", scale=s, ang=ang, origin=(100.0, 50.0), at=c, name="right piece")
    # pair0 = M0 0 L100 0 | L100 38 C.. L100 100 | L0 100 Z: commands 2..4 are the cut line between the pieces
    seam = pieces.sub(left, 2, 5, "seam", "left piece")
    lit_piece(ic, left, "coral", "left-in", layer="face", seg="pair0")
    lit_piece(ic, right, "acc", "right-in", seg="pair1")
    P = lambda x, y: rot(c[0] + (x - 100.0) * s, c[1] + (y - 50.0) * s, ang, *c)      # noqa: E731
    border = polyline([P(0, 0), P(200, 0), P(200, 100), P(0, 100)], closed=True)      # the pair's outer border
    ic.line(seam, width=3.4)
    ic.line(border)
    for x, y in ((-30.0, -16.0), (230.0, 116.0)):              # two small sparkles at the outer corners
        sp = sparkle(*P(x, y), 6.5)
        ic.fill("accent", sp, "#ffffff")
        ic.line(sp, width=3.2)
    return ic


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
    ic = Icon("pz-marathoner", "The Marathoner - a big puzzle, one piece to go", symmetric=False,
              notes="a big 3 x 3 jigsaw (geometry.json grid3x3) seen from above, nearly finished: one flat sky "
                    "board with its cut lines drawn once, its bottom-right cell empty; that cell's own piece, in "
                    "coral and outlined at its siblings' cut-line weight, lies beside the board, flat and slightly "
                    "turned, clear of it - the last piece of a long haul")
    g, gx, gy = 0.25, 4.0, 4.0
    G = lambda x, y: (gx + x * g, gy + y * g)                    # noqa: E731
    cuts = pieces.piece("g3lines", scale=g, origin=(0.0, 0.0), at=(gx, gy), name="board cut lines")
    loose = pieces.piece("g3cell8", scale=g, ang=-10.0, origin=(250.0, 250.0),
                         at=G(250.0 + 48.0, 250.0 + 30.0), name="last piece")
    # the board's silhouette: the outer square without the bottom-right cell, following that cell's own cut line
    # (geometry.json grid3x3 cell 8 = M200 200 | L238 200 C.. L300 200 | L300 300 L200 300 | L200 262 C.. | Z)
    hole = pieces.place("g3cell8", scale=g, origin=(0.0, 0.0), at=(gx, gy)).c
    border = Path().M(*G(300.0, 200.0)).L(*G(300.0, 0.0)).L(*G(0.0, 0.0)).L(*G(0.0, 300.0)).L(*G(200.0, 300.0))
    sil = Path().extend(border)
    for c in hole[6:8] + [["L", *G(200.0, 200.0)]] + hole[1:4]:
        sil.c.append(list(c))
    sil.Z()
    ic.fill("accent", sil, "acc")
    clip_in(ic, "b-in", sil)
    ic.hl("accent", line(*G(19.0, 19.0), *G(150.0, 19.0)), width=2.0, clip="b-in")
    lit_piece(ic, loose, "coral", "loose-in", seg="grid8")
    ic.line(cuts, width=2.6)                                     # every cut line once (the empty cell's edges too)
    ic.line(border)                                              # the board's outer border, at the outline weight
    ic.line(loose, width=3.2)                                    # a piece of the same puzzle: its siblings' weight
    return ic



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


def draw(key):
    icon, _ = fit(EMBLEMS[key]())
    return icon
