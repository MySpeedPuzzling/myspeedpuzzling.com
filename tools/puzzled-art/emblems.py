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


def lit_piece(ic, pc, paint, cid, layer="accent"):
    """A geometry.json piece filled, with the house rim light clipped INSIDE its fill (never across the outline);
    no shade band (on a knobbed outline it cannot follow the edge)."""
    ic.fill(layer, pc, paint)
    clip_in(ic, cid, pc)
    light(ic, "accent", pc, tl={"thresh": 0.45, "max_runs": 1, "min_len": 8.0, "trim": 0.15}, glint=False,
          shade=False, clip=cid)


# =============================================================================================== perfectionist
def perfectionist():
    ic = Icon("pz-perfectionist", "The Polisher - a jigsaw piece, again and again", symmetric=False,
              notes="the project's single jigsaw piece (geometry.json) as the one big shape, in the accent; a small "
                    "coral 'again' arrow (one loop with an arrowhead) behind its top-right corner; a white shine "
                    "at the top left, fully outside the piece")
    pc = pieces.piece("single", scale=0.80, at=(44.0, 56.0), name="polished piece")
    loop = replay_arrow(79.0, 24.0, 8.5, 16.5, 175.0, 455.0, 3.6, 34.0)
    ic.clip_out("piece", pc)
    ic.fill("face", loop, "coral", clip="piece")
    lit_piece(ic, pc, "acc", "piece-in")
    shine = sparkle(15.0, 22.0, 8.0)
    ic.fill("accent", shine, "#ffffff")
    ic.line(loop, clip="piece")
    ic.line(pc)
    ic.line(shine, width=3.4)
    return ic


# =============================================================================================== weekender
def weekender():
    ic = Icon("pz-weekender", "The Weekend Puzzler - the weekend columns of a calendar under the sun", symmetric=False,
              notes="a wide calendar page (sky header, two navy binder rings, white page) with a 7-column grid of "
                    "chunky day cells; the last two columns (Saturday, Sunday) in coral; a round yellow sun with "
                    "separate rounded rays rising behind the top-right corner")
    x0, x1, y0, yh, y1, rc = 8.0, 80.0, 32.0, 45.0, 88.0, 8.0
    page_outline = round_poly([(x0, y0), (x1, y0), (x1, y1), (x0, y1)], [rc, rc, rc, rc])
    ic.clip_out("page", page_outline)
    sx, sy, sr = 78.0, 27.0, 11.0
    rays = [rrect(*clock(sx, sy, sr + 8.5, a), 6.6, 9.5, 3.3, a) for a in (315, 0, 45, 90, 135)]   # outside the page
    sun = circle(sx, sy, sr)
    for r_ in rays:
        ic.fill("face", r_, "yellow")
    ic.fill("accent", sun, "acc", clip="page")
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
    ic.line(sun, clip="page")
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
                    "north half, sky south half) pointing north-east")
    cx, cy, R, r = 50.0, 50.0, 40.0, 28.0
    bezel = circle(cx, cy, R)
    ic.fill("face", circle(cx, cy, r + 0.4), "paper")
    ic.fill("accent", Path().extend(bezel).extend(circle(cx, cy, r)), "acc", rule="evenodd")
    ring = Path().extend(bezel).extend(circle(cx, cy, r))
    clip_in(ic, "ring-in", ring)
    light(ic, "accent", bezel, tl={"thresh": 0.45}, glint=False, br={"thresh": 0.5}, clip="ring-in")
    ic.line(bezel)
    ic.line(circle(cx, cy, r))
    ic.ink(star(cx, cy - r + 7.0, 5.2, 1.9, 4, 0.0, (0.8, 0.5)))                # north: a star point
    for a in (90, 180, 270):
        ic.line(line(*clock(cx, cy, r - 3.4, a), *clock(cx, cy, r - 6.4, a)), width=3.2)
    a = 40.0
    nl, nw = r - 4.5, 6.8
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
    B = lambda x, y: rot(x + 7.0, y + 5.0, ba, *piv)               # noqa: E731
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
    pr = pieces.piece("single", scale=0.30, ang=fa, at=F(37.0, 51.5), name="ticket print")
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
    ic = Icon("pz-no-peeking", "The No-Peeker - a closed puzzle box with its picture shut away", symmetric=True,
              notes="a flat, wide puzzle box lying closed, seen from the front and a little above: a coral lid (top "
                    "+ front rim as one silhouette) whose top carries a framed picture area that is blank (white) "
                    "with a big shut eye (lid line + four lashes) on it; the sky bottom box shows under the rim")
    x0, x1, k, tt, ty, ry, by = 4.0, 96.0, 9.0, 26.0, 62.0, 72.0, 81.0   # top tt..ty, rim ty..ry, bottom box ry..by
    sil = round_poly([(x0, ry), (x0, ty), (x0 + k, tt), (x1 - k, tt), (x1, ty), (x1, ry)],
                     [2.5, 2.0, 4.0, 4.0, 2.0, 2.5])               # the lid's silhouette, outlined once
    top = polyline([(x0, ty), (x0 + k, tt), (x1 - k, tt), (x1, ty)], closed=True)
    box = round_poly([(x0 + 4.0, ry - 2.0), (x1 - 4.0, ry - 2.0), (x1 - 4.0, by), (x0 + 4.0, by)], [0, 0, 3.0, 3.0])
    m = 7.5                                                      # picture inset (keeps a clear coral band)
    pic = round_poly([(x0 + m + 3.0, ty - m - 1.0), (x0 + k + m + 1.0, tt + m), (x1 - k - m - 1.0, tt + m),
                      (x1 - m - 3.0, ty - m - 1.0)], [2.5, 2.5, 2.5, 2.5])
    ic.clip_out("lid", sil)
    clip_in(ic, "lid-in", sil)
    ic.fill("accent", box, "acc", clip="lid")
    ic.fill("face", sil, "coral")
    ic.fill("face", top, "#ffffff", opacity=0.16, clip="lid-in")   # the top face a little lighter than the rim
    ic.fill("face", pic, "paper")
    ic.line(box, clip="lid")
    ic.line(sil)
    ic.line(line(x0, ty, x1, ty), width=3.4)                     # the lid's front edge (inner line)
    ic.line(pic, width=3.0)
    ex, ey, hw, sag = 50.0, 40.0, 15.0, 5.5
    p0, p1, p2, p3 = (ex - hw, ey), (ex - hw * 0.45, ey + sag * 1.33), (ex + hw * 0.45, ey + sag * 1.33), (ex + hw, ey)
    ic.line(Path().M(*p0).C(*p1, *p2, *p3), width=4.0)
    for t, L in ((0.10, 4.0), (0.37, 4.8), (0.63, 4.8), (0.90, 4.0)):
        bx = (1 - t) ** 3 * p0[0] + 3 * (1 - t) ** 2 * t * p1[0] + 3 * (1 - t) * t ** 2 * p2[0] + t ** 3 * p3[0]
        by_ = (1 - t) ** 3 * p0[1] + 3 * (1 - t) ** 2 * t * p1[1] + 3 * (1 - t) * t ** 2 * p2[1] + t ** 3 * p3[1]
        ddx = 3 * (1 - t) ** 2 * (p1[0] - p0[0]) + 6 * (1 - t) * t * (p2[0] - p1[0]) + 3 * t ** 2 * (p3[0] - p2[0])
        ddy = 3 * (1 - t) ** 2 * (p1[1] - p0[1]) + 6 * (1 - t) * t * (p2[1] - p1[1]) + 3 * t ** 2 * (p3[1] - p2[1])
        dl = math.hypot(ddx, ddy)
        nx, ny = -ddy / dl, ddx / dl
        if ny < 0:
            nx, ny = -nx, -ny
        ic.line(line(bx + nx * 1.8, by_ + ny * 1.8, bx + nx * L, by_ + ny * L), width=3.2)
    return ic


# =============================================================================================== team_player
def team_player():
    ic = Icon("pz-team-player", "The Team Player - two jigsaw pieces clicking together", symmetric=False,
              notes="the project's pair (geometry.json): two pieces of a 2 x 1 puzzle that fit, coral and the "
                    "accent, joined along ONE shared seam (the pieces' own cut line, drawn once), tilted up to the "
                    "right; a small three-line click fan over the top of the seam - they just clicked together")
    s, ang, c = 0.40, -14.0, (50.0, 54.0)
    left = pieces.piece("pair0", scale=s, ang=ang, origin=(100.0, 50.0), at=c, name="left piece")
    right = pieces.piece("pair1", scale=s, ang=ang, origin=(100.0, 50.0), at=c, name="right piece")
    # pair0 = M0 0 L100 0 | L100 38 C.. L100 100 | L0 100 Z: commands 2..4 are the cut line between the pieces
    seam = pieces.sub(left, 2, 5, "seam", "left piece")
    lit_piece(ic, left, "coral", "left-in", layer="face")
    lit_piece(ic, right, "acc", "right-in")
    P = lambda x, y: rot(c[0] + (x - 100.0) * s, c[1] + (y - 50.0) * s, ang, *c)      # noqa: E731
    border = polyline([P(0, 0), P(200, 0), P(200, 100), P(0, 100)], closed=True)      # the pair's outer border
    ic.line(seam, width=3.4)
    ic.line(border)
    for t in (-34.0, 0.0, 34.0):                                  # a small 'click' fan over the top of the seam
        ic.line(polyline([P(100.0 + 34.0 * math.sin(math.radians(t)), -14.0 - 34.0 * (1 - math.cos(math.radians(t)))),
                          P(100.0 + 66.0 * math.sin(math.radians(t)), -46.0 + 22.0 * (1 - math.cos(math.radians(t))))]),
                width=3.6)
    return ic


# =============================================================================================== zen
def zen():
    ic = Icon("pz-zen", "The Zen Puzzler - a steaming cup of tea and one piece", symmetric=False,
              notes="a round teacup in the accent with a loop handle on the right, two soft steam curls rising, and "
                    "one yellow jigsaw piece (geometry.json) leaning against it in front - all the time in the world")
    cx, top, bot, hw = 60.0, 44.0, 82.0, 26.0
    cup = Path().M(cx - hw, top).L(cx + hw, top).C(cx + hw, bot - 14.0, cx + 15.0, bot, cx, bot)
    cup.C(cx - 15.0, bot, cx - hw, bot - 14.0, cx - hw, top).Z()
    hx, hy = cx + hw - 1.0, top + 13.0
    handle = ellipse(hx, hy, 10.0, 9.0)                          # the handle: one outline-weight loop
    pc = pieces.piece("single", scale=0.58, ang=-12.0, origin=(50.0, 80.0), at=(26.0, bot + 11.0), name="resting piece")
    ic.clip_out("cup", cup)
    ic.clip_out("piece", pc)
    ic.fill("accent", cup, "acc", clip="piece")
    clip_in(ic, "cup-in", cup)
    light(ic, "accent", cup, tl={"thresh": 0.30, "trim": 0.10}, glint=False, shade=False, clip="cup-in")
    lit_piece(ic, pc, "yellow", "pc-in", layer="face")
    ic.line(handle, clip="cup")
    ic.line(cup, clip="piece")
    ic.line(pc)
    for sx_ in (51.0, 68.0):                                    # two soft steam curls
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
    case = round_poly([(31.0, 12.0), (69.0, 12.0), (84.0, 80.0), (16.0, 80.0)], [6.0, 6.0, 3.0, 3.0])
    base = rrect(50.0, 84.5, 78.0, 10.0, 5.0)
    win = round_poly([(39.0, 21.0), (61.0, 21.0), (71.0, 70.0), (29.0, 70.0)], [3.0, 3.0, 3.0, 3.0])
    ic.clip_out("case", case)
    ic.fill("face", base, "lavender", clip="case")
    ic.fill("accent", case, "acc")
    clip_in(ic, "case-in", Path().extend(case).extend(win))
    light(ic, "accent", case, tl={"thresh": 0.3, "trim": 0.1}, glint=False, shade=False, clip="case-in")
    ic.fill("face", win, "paper")
    piv, ang, L = (50.0, 62.0), 11.0, 33.0
    tip = clock(*piv, L, ang)
    wc = clock(*piv, 17.0, ang)
    wt = round_poly([rot(x, y, ang, *wc) for x, y in ((wc[0] - 5.5, wc[1] - 4.8), (wc[0] + 5.5, wc[1] - 4.8),
                                                      (wc[0] + 8.0, wc[1] + 4.8), (wc[0] - 8.0, wc[1] + 4.8))],
                    [2.0, 2.0, 2.2, 2.2])
    ic.fill("accent", wt, "sky")
    ic.clip_out("weight", wt)
    ic.line(base, clip="case")
    ic.line(case)
    ic.line(win, width=3.0)
    ic.line(line(*piv, *tip), clip="weight")
    ic.line(wt, width=3.4)
    ic.ink(circle(*piv, 4.0))
    for r_, a0, a1 in ((L - 1.0, ang - 26.0, ang - 12.0), (L - 7.0, ang - 27.0, ang - 15.0)):   # trailing arcs
        ic.line(arc(*piv, r_, a0, a1), width=3.0)
    return ic


# =============================================================================================== marathoner
def marathoner():
    ic = Icon("pz-marathoner", "The Marathoner - one big puzzle box", symmetric=False,
              notes="one big, deep puzzle box standing upright (front, top and side as one silhouette, outlined "
                    "once), its front (the accent) framing the picture: the project's 2 x 2 jigsaw grid "
                    "(geometry.json cells + cut lines) in four palette tints; a single small jigsaw piece "
                    "(geometry.json) stands on the ground in front of its bottom-right corner, for scale")
    bx0, by0, bw = 4.0, 18.0, 64.0
    dx, dy = 13.0, -12.0
    X1, Y1 = bx0 + bw, by0 + bw
    sil = round_poly([(bx0, Y1), (bx0, by0), (bx0 + dx, by0 + dy), (X1 + dx, by0 + dy), (X1 + dx, Y1 + dy), (X1, Y1)],
                     [4.0, 1.5, 3.0, 3.0, 3.0, 4.0])
    face = polyline([(bx0, by0), (X1, by0), (X1, Y1), (bx0, Y1)], closed=True)
    side = polyline([(X1, by0), (X1 + dx, by0 + dy), (X1 + dx, Y1 + dy), (X1, Y1)], closed=True)
    top = polyline([(bx0, by0), (bx0 + dx, by0 + dy), (X1 + dx, by0 + dy), (X1, by0)], closed=True)
    m = 8.0
    g = (bw - 2 * m) / 200.0                                     # the 200-unit grid into the picture area
    gx, gy = bx0 + m, by0 + m
    cells = [pieces.piece(f"grid{i}", scale=g, origin=(0.0, 0.0), at=(gx, gy), name=f"lid cell {i + 1}")
             for i in range(4)]
    cuts = pieces.piece("gridlines", scale=g, origin=(0.0, 0.0), at=(gx, gy), name="lid cut lines")
    pc = pieces.piece("single", scale=0.55, origin=(50.0, 80.0), at=(X1 + 5.0, Y1 + 6.0), name="piece for scale")
    frame = polyline([(gx, gy), (gx + 200 * g, gy), (gx + 200 * g, gy + 200 * g), (gx, gy + 200 * g)], closed=True)
    ic.clip_out("piece", pc)
    clip_in(ic, "sil", sil)
    ic.fill("accent", side, "acc-deep", opacity=0.55, clip="sil")
    ic.fill("accent", top, "acc-pale", clip="sil")
    ic.fill("accent", face, "acc", clip="sil")
    clip_in(ic, "face-in", Path().extend(face).extend(frame))
    light(ic, "accent", face, tl={"thresh": 0.4}, glint=False, shade=False, clip="face-in")
    for cell, paint in zip(cells, ("yellow", "coral", "teal-deep", "lavender")):
        ic.fill("accent", cell, paint)
    lit_piece(ic, pc, "coral", "pc-in", layer="accent")
    ic.line(sil, clip="piece")
    ic.line(polyline([(bx0, by0), (X1, by0), (X1 + dx, by0 + dy)]), width=3.4, clip="piece")
    ic.line(line(X1, by0, X1, Y1), width=3.4, clip="piece")
    ic.line(cuts, width=2.6, clip="piece")
    ic.line(frame, width=3.0, clip="piece")
    ic.line(pc)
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
