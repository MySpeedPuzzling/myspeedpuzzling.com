"""The nine Puzzled 2026 personality emblems: one drawing function per PuzzledPersonality key.

Each function draws in the badge kit's 100-unit box at roughly the final size (illus.fit() then centres the stroked
bounding box on (50, 50) with its longer side = 80); the layers and fill roles are the badge kit's (README of
tools/badge-art, "Icons"): face = constant fills, accent = the personality's accent wash + the house light, outline =
navy lines at one weight (4.5) with round caps and joins, interior details >= 2.5. No text, no motion dashes, no
detached marks, no faces. Jigsaw pieces come only from pieces.py (geometry.json).
"""
import math

import pieces
from kit import (Icon, Path, SW, arc, circle, clock, fit, join, light, line, mirror_closed, polyline,  # noqa: F401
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
    pts = []
    for i in range(2 * n):
        r = ro if i % 2 == 0 else ri
        pts.append(clock(cx, cy, r, ang + 180.0 * i / n))
    return round_poly(pts, [rr[0] if i % 2 == 0 else rr[1] for i in range(2 * n)])


def sunburst(cx, cy, ro, ri, n, rr=(2.6, 2.0)):
    """A sun as ONE closed shape: n rounded rays around a disc (no detached rays)."""
    return star(cx, cy, ro, ri, n, 0.0, rr)


# =============================================================================================== explorer
def explorer():
    ic = Icon("pz-explorer", "The Explorer - a compass", symmetric=False,
              notes="a pocket compass: a thick bezel ring in the accent with a ring bail on top, a white card with "
                    "four navy cardinal ticks and a classic diamond needle (north half coral) pointing north-east")
    cx, cy, R, r = 50.0, 55.0, 34.0, 23.0
    # bail: a ring on top, its lower half hidden behind the bezel
    by, bo, bi = cy - R - 3.2, 8.6, 3.6
    bezel = circle(cx, cy, R)
    ic.clip_out("bezel", bezel)
    ic.fill("accent", Path().extend(circle(cx, by, bo)).extend(circle(cx, by, bi)), "acc", rule="evenodd",
            clip="bezel")
    ic.fill("face", circle(cx, cy, r + 0.4), "face")
    ic.fill("accent", Path().extend(bezel).extend(circle(cx, cy, r)), "acc", rule="evenodd")
    light(ic, "accent", bezel, tl={"thresh": 0.45}, br={"thresh": 0.5})
    ic.line(circle(cx, by, bo), clip="bezel")
    ic.line(circle(cx, by, bi), width=3.4)
    ic.line(bezel)
    ic.line(circle(cx, cy, r))
    for a in (0, 90, 180, 270):
        ic.line(line(*clock(cx, cy, r - 3.2, a), *clock(cx, cy, r - 6.4, a)), width=3.6)
    a = 40.0
    nl, nw = 15.5, 5.6
    tip_n, tip_s = clock(cx, cy, nl, a), clock(cx, cy, nl, a + 180)
    sl, sr = clock(cx, cy, nw, a - 90), clock(cx, cy, nw, a + 90)
    north = round_poly([tip_n, sr, sl], [1.2, 0, 0])
    south = round_poly([tip_s, sl, sr], [1.2, 0, 0])
    ic.fill("face", north, "coral", cls="asym")
    ic.fill("face", south, "#ffffff", cls="asym")
    ic.line(round_poly([tip_n, sr, tip_s, sl], [1.2, 0.6, 1.2, 0.6]), width=3.2, cls="asym")
    ic.ink(circle(cx, cy, 2.6))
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
    ic = Icon("pz-event-regular", "The Event Regular - a ticket", symmetric=False,
              notes="an admission ticket tilted up to the right: notched sides, the body in the accent with a white "
                    "star print, a perforated stub in the pale accent; a second ticket behind it (sky) - you keep "
                    "coming back")
    ang = -14.0
    x0, y0, x1, y1, rc, rn = 12.0, 33.0, 88.0, 67.0, 5.0, 6.2
    xs = x1 - 22.0
    cx, cy = 50.0, 50.0
    R = lambda x, y, a=ang: rot(x, y, a, cx, cy)  # noqa: E731
    back = ticket_shape(x0, y0, x1, y1, rc, rn).mapped(lambda x, y: rot(x - 3.0, y - 14.0, 10.0, cx, cy))
    front = ticket_shape(x0, y0, x1, y1, rc, rn).mapped(R)
    stub = ticket_stub(xs, y0, x1, y1, rc, rn).mapped(R)
    ic.clip_out("front", front)
    ic.fill("face", back, "sky", clip="front")
    ic.fill("accent", front, "acc")
    ic.fill("accent", stub, "acc-pale")
    light(ic, "accent", front, tl={"thresh": 0.5, "trim": 0.10}, br={"thresh": 0.5, "trim": 0.10})
    ic.fill("accent", star(*R(39.0, 50.0), 10.5, 4.6, 5, ang, (1.8, 1.0)), "#ffffff", opacity=0.96, cls="asym")
    ic.line(back, clip="front")
    ic.line(front)
    for k in range(5):
        y = y0 + 5.2 + k * (y1 - y0 - 10.4) / 4
        ic.ink(circle(*R(xs, y), 1.7))
    return ic


# =============================================================================================== weekender
def weekender():
    ic = Icon("pz-weekender", "The Weekend Puzzler - a sunny weekend on the calendar", symmetric=False,
              notes="a calendar page (sky header, two navy binder rings, white page) with a grid of pale day cells; "
                    "the last two cells of the week are filled in the accent (Saturday + Sunday, no letters); a "
                    "round sun rises behind the top-right corner")
    x0, x1, y0, yh, y1, rc = 14.0, 74.0, 32.0, 46.0, 88.0, 9.0
    sun = sunburst(73.0, 30.0, 20.0, 15.0, 9, (4.2, 2.6))
    page_outline = round_poly([(x0, y0), (x1, y0), (x1, y1), (x0, y1)], [rc, rc, rc, rc])
    ic.clip_out("page", page_outline)
    ic.fill("accent", sun, "acc", clip="page")
    light(ic, "accent", sun, tl={"thresh": 0.55, "trim": 0.2}, glint=False, br={"thresh": 0.5}, clip="page")
    head = round_poly([(x0, yh), (x0, y0), (x1, y0), (x1, yh)], [0, rc, rc, 0])
    page = round_poly([(x0, yh), (x1, yh), (x1, y1), (x0, y1)], [0, 0, rc, rc])
    ic.fill("face", page, "paper")
    ic.fill("face", head, "sky")
    cols, rows = 4, 3
    gx0, gx1, gy0, gy1, gap = x0 + 6.5, x1 - 6.5, yh + 6.0, y1 - 6.5, 4.6
    cw = (gx1 - gx0 - gap * (cols - 1)) / cols
    ch = (gy1 - gy0 - gap * (rows - 1)) / rows
    for j in range(rows):
        for i in range(cols):
            cxx = gx0 + cw / 2 + i * (cw + gap)
            cyy = gy0 + ch / 2 + j * (ch + gap)
            weekend = (j == rows - 1 and i >= cols - 2)
            cell = rrect(cxx, cyy, cw, ch, 2.4)
            if weekend:                                          # Saturday + Sunday
                ic.fill("accent", cell, "acc-deep")
            else:
                ic.fill("face", cell, "#dfe6f3")
    ic.line(sun, clip="page")
    ic.line(page_outline)
    ic.line(line(x0, yh, x1, yh))
    for rx in (30.0, 58.0):
        ic.ink(rrect(rx, y0, 6.0, 13.0, 3.0))
    return ic


# =============================================================================================== no_peeking
def no_peeking():
    ic = Icon("pz-no-peeking", "The No-Peeker - a closed box with a shut eye", symmetric=True,
              notes="a closed puzzle box (lid band + body in the accent) with a big shut eye on its front: the "
                    "upper lid line with four lashes hanging down - puzzled without looking at the box picture")
    lid = rrect(50.0, 30.0, 80.0, 17.0, 5.0)
    body = round_poly([(15.0, 30.0), (85.0, 30.0), (85.0, 82.0), (15.0, 82.0)], [0, 0, 10.0, 10.0])
    ic.fill("accent", body, "acc")
    ic.clip_out("lid", lid)
    light(ic, "accent", body, tl={"thresh": 0.3, "trim": 0.08}, br={"thresh": 0.45}, clip="lid")
    ic.fill("accent", lid, "acc-pale")
    light(ic, "accent", lid, tl={"thresh": 0.5}, glint=False, shade=False)
    ic.line(body, clip="lid")
    ic.line(lid)
    ex, ey, ew = 50.0, 52.0, 40.0
    hw = ew / 2
    sag = 9.0
    lidline = Path().M(ex - hw, ey).C(ex - hw * 0.45, ey + sag * 1.33, ex + hw * 0.45, ey + sag * 1.33, ex + hw, ey)
    ic.line(lidline)
    for t, L in ((0.16, 6.2), (0.38, 7.4), (0.62, 7.4), (0.84, 6.2)):
        # point and outward normal of the lid curve at parameter t (cubic Bezier)
        p0, p1, p2, p3 = (ex - hw, ey), (ex - hw * 0.45, ey + sag * 1.33), (ex + hw * 0.45, ey + sag * 1.33), (ex + hw, ey)
        bx = (1 - t) ** 3 * p0[0] + 3 * (1 - t) ** 2 * t * p1[0] + 3 * (1 - t) * t ** 2 * p2[0] + t ** 3 * p3[0]
        by = (1 - t) ** 3 * p0[1] + 3 * (1 - t) ** 2 * t * p1[1] + 3 * (1 - t) * t ** 2 * p2[1] + t ** 3 * p3[1]
        dx = 3 * (1 - t) ** 2 * (p1[0] - p0[0]) + 6 * (1 - t) * t * (p2[0] - p1[0]) + 3 * t ** 2 * (p3[0] - p2[0])
        dy = 3 * (1 - t) ** 2 * (p1[1] - p0[1]) + 6 * (1 - t) * t * (p2[1] - p1[1]) + 3 * t ** 2 * (p3[1] - p2[1])
        dl = math.hypot(dx, dy)
        nx, ny = -dy / dl, dx / dl
        if ny < 0:
            nx, ny = -nx, -ny
        ic.line(line(bx + nx * 2.0, by + ny * 2.0, bx + nx * L, by + ny * L), width=3.8)
    return ic


# =============================================================================================== zen
def hourglass_lying(cx, cy, L, H):
    """An hourglass on its side: two end caps joined by two posts (navy) around the glass (two bulbs and a waist),
    the sand settled along the lower side of both bulbs. Returns (glass, caps, posts, sand)."""
    hl, hh = L / 2, H / 2
    cw = 8.0                                        # cap thickness
    gx0, gx1 = cx - hl + cw - 0.5, cx + hl - cw + 0.5
    gh = hh - 8.0                                   # the bulbs' half height (posts run 2.5 clear of them)
    w = 3.0                                         # half the waist
    g = Path().M(gx0, cy - gh + 1.5)
    g.C(gx0 + 6.0, cy - gh - 2.0, cx - 10.0, cy - gh - 1.0, cx - 4.0, cy - w)
    g.C(cx - 2.0, cy - w + 0.4, cx + 2.0, cy - w + 0.4, cx + 4.0, cy - w)
    g.C(cx + 10.0, cy - gh - 1.0, gx1 - 6.0, cy - gh - 2.0, gx1, cy - gh + 1.5)
    g.L(gx1, cy + gh - 1.5)
    g.C(gx1 - 6.0, cy + gh + 2.0, cx + 10.0, cy + gh + 1.0, cx + 4.0, cy + w)
    g.C(cx + 2.0, cy + w - 0.4, cx - 2.0, cy + w - 0.4, cx - 4.0, cy + w)
    g.C(cx - 10.0, cy + gh + 1.0, gx0 + 6.0, cy + gh + 2.0, gx0, cy + gh - 1.5).Z()
    caps = [rrect(cx - hl + cw / 2, cy, cw, H, 3.0), rrect(cx + hl - cw / 2, cy, cw, H, 3.0)]
    posts = [line(gx0, cy - hh + 3.2, gx1, cy - hh + 3.2), line(gx0, cy + hh - 3.2, gx1, cy + hh - 3.2)]
    sand = []
    for sgn in (-1, 1):                             # a pool of sand along the bottom of each bulb
        xa, xb = cx + sgn * 6.0, (gx0 + 1.0) if sgn < 0 else (gx1 - 1.0)
        top = cy + 1.6
        s = Path().M(xa, cy + w + 0.6).C(xa + sgn * 2.0, top, xb - sgn * 4.0, top, xb, top)
        s.L(xb, cy + gh).C(xb - sgn * 6.0, cy + gh + 1.0, xa + sgn * 3.0, cy + gh, xa, cy + w + 0.6).Z()
        sand.append(s)
    return g, caps, posts, sand


def zen():
    ic = Icon("pz-zen", "The Zen Puzzler - a cup of tea and an hourglass lying down", symmetric=False,
              notes="a round teacup in the accent with its handle on the right, and in front of it a big hourglass "
                    "laid on its side, the sand resting in both bulbs - nobody is counting the time")
    cx, top, bot, hw = 46.0, 14.0, 62.0, 25.0
    cup = Path().M(cx - hw, top).L(cx + hw, top).C(cx + hw, bot - 14.0, cx + 15.0, bot, cx, bot)
    cup.C(cx - 15.0, bot, cx - hw, bot - 14.0, cx - hw, top).Z()
    hx, hy = cx + hw + 1.0, top + 14.0
    handle = Path().extend(ellipse(hx, hy, 10.0, 10.5)).extend(ellipse(hx, hy, 4.6, 5.0))
    glass, caps, posts, sand = hourglass_lying(50.0, 72.0, 72.0, 32.0)
    front = Path().extend(caps[0]).extend(caps[1]).extend(rrect(50.0, 72.0, 60.0, 32.0, 2.0))
    ic.clip_out("hg", front)
    ic.clip_out("cup", cup)
    ic.clip_out("hg-cup", Path().extend(front).extend(cup))
    ic.fill("accent", handle, "acc", rule="evenodd", clip="hg-cup")
    ic.fill("accent", cup, "acc", clip="hg")
    light(ic, "accent", cup, tl={"thresh": 0.30, "trim": 0.10}, br={"thresh": 0.45}, clip="hg")
    ic.fill("face", glass, "sky-pale")
    for s_ in sand:
        ic.fill("face", s_, "butter")
    for c in caps:
        ic.fill("accent", c, "acc")
        light(ic, "accent", c, tl={"side": "l", "thresh": 0.5, "min_len": 4.0}, glint=False, shade=False)
    ic.line(ellipse(hx, hy, 10.0, 10.5), clip="hg-cup")
    ic.line(ellipse(hx, hy, 4.6, 5.0), width=3.4, clip="hg-cup")
    ic.line(cup, clip="hg")
    ic.line(glass, width=3.4)
    for p in posts:
        ic.line(p)
    for c in caps:
        ic.line(c)
    return ic


# =============================================================================================== steady
def steady():
    ic = Icon("pz-steady", "The Metronome - a metronome", symmetric=False,
              notes="a classic pyramid metronome: the case in the accent on a base, a white front panel, a navy "
                    "pendulum rod leaning to the right with a coral sliding weight; no swing arcs")
    top_y, bot_y = 14.0, 80.0
    case = round_poly([(38.0, top_y), (62.0, top_y), (80.0, bot_y), (20.0, bot_y)], [5.0, 5.0, 3.0, 3.0])
    base = rrect(50.0, 84.5, 70.0, 11.0, 4.5)
    panel = round_poly([(43.5, 24.0), (56.5, 24.0), (68.0, 71.0), (32.0, 71.0)], [3.0, 3.0, 3.0, 3.0])
    ic.fill("accent", case, "acc")
    light(ic, "accent", case, tl={"thresh": 0.3, "trim": 0.1}, br={"thresh": 0.4}, glint=True)
    ic.fill("accent", base, "acc-deep")
    ic.fill("accent", panel, "paper")
    piv = (50.0, 64.0)
    ang = 20.0
    tip = clock(*piv, 50.0, ang)
    wc = clock(*piv, 28.0, ang)
    weight = round_poly([rot(x, y, ang, *wc) for x, y in ((wc[0] - 6.5, wc[1] - 5.5), (wc[0] + 6.5, wc[1] - 5.5),
                                                          (wc[0] + 9.0, wc[1] + 5.5), (wc[0] - 9.0, wc[1] + 5.5))],
                        [1.8, 1.8, 2.0, 2.0])
    ic.line(case)
    ic.line(base)
    ic.line(panel, width=3.0)
    for k in range(4):                                               # the tempo scale on the panel
        y = 32.0 + k * 7.0
        ic.line(line(48.0, y, 52.0, y), width=2.6)
    ic.line(line(*piv, *tip))
    ic.fill("accent", weight, "coral")
    ic.line(weight, width=3.6)
    ic.ink(circle(*piv, 3.4))
    return ic


# =============================================================================================== perfectionist
def sparkle(cx, cy, r, k=0.36):
    """A four-point shine star (one closed shape, concave sides)."""
    p = Path().M(cx, cy - r)
    for i in range(4):
        a0 = i * 90.0
        x1, y1 = clock(cx, cy, r, a0 + 90.0)
        p.Q(*clock(cx, cy, r * k, a0 + 45.0), x1, y1)
    return p.Z()


def perfectionist():
    ic = Icon("pz-perfectionist", "The Polisher - a cloth polishing a jigsaw piece", symmetric=False,
              notes="the project's single jigsaw piece (geometry.json) in the accent, a butter polishing cloth draped "
                    "diagonally over its lower-left half (two folds, wavy hem), and a white four-point shine on its upper-right "
                    "body corner, overlapping the piece")
    pc = pieces.piece("single", scale=1.08, origin=(50.0, 50.0), at=(52.0, 50.0), name="polished piece")
    ic.fill("accent", pc, "acc")
    # the cloth lies diagonally over the lower-left half (both sockets under it: the piece reads by its two knobs)
    # and hangs out below and to the left with a soft wavy hem
    cloth = Path().M(7.0, 35.0).C(30.0, 33.0, 60.0, 60.0, 69.0, 86.0)             # the fold over the piece
    cloth.Q(65.0, 93.0, 58.0, 89.0).Q(51.0, 85.0, 45.0, 91.0)                      # the hem, wavy
    cloth.Q(39.0, 97.0, 32.0, 91.0).Q(26.0, 86.0, 20.0, 92.0)
    cloth.Q(13.0, 97.0, 8.0, 89.0)
    cloth.C(3.0, 74.0, 2.0, 50.0, 7.0, 35.0).Z()
    ic.clip_out("cloth", cloth)
    light(ic, "accent", pc, tl={"thresh": 0.35, "max_runs": 2, "min_len": 5.0, "trim": 0.12}, glint=False,
          br={"thresh": 0.45, "max_runs": 2, "min_len": 5.0}, clip="cloth")
    ic.fill("accent", cloth, "butter")
    light(ic, "accent", cloth, tl={"thresh": 0.4, "trim": 0.15}, glint=False, shade=False)
    shine = sparkle(74.0, 27.0, 13.0)
    ic.fill("accent", shine, "#ffffff")
    ic.clip_out("front", Path().extend(cloth).extend(shine))
    ic.line(pc, clip="front")
    ic.line(cloth)
    ic.line(Path().M(36.0, 49.0).Q(40.0, 66.0, 39.0, 83.0), width=2.8)            # two folds
    ic.line(Path().M(19.0, 41.0).Q(23.0, 60.0, 21.0, 82.0), width=2.8)
    ic.line(shine, width=3.6)
    return ic


# =============================================================================================== team_player
def hand(cx, top, w=24.0):
    """A hand holding a card from below, seen from the front: four rounded fingers curl over the bottom edge of
    what it holds (their tips at y = top), the back of the hand below; and the cuff of a sleeve. Returns
    (hand, finger lines, cuff)."""
    n, fw = 4, w / 4
    r = fw / 2
    x0 = cx - w / 2
    p = Path().M(x0, top + r + 6.0).L(x0, top + r)
    for i in range(n):
        p.A(r, x0 + (i + 1) * fw, top + r, 0, 1)
    p.L(x0 + w, top + r + 6.0)
    p.C(x0 + w, top + 20.0, cx + w * 0.30, top + 24.0, cx + w * 0.30, top + 26.0)
    p.L(cx - w * 0.30, top + 26.0)
    p.C(cx - w * 0.30, top + 24.0, x0, top + 20.0, x0, top + r + 6.0).Z()
    seams = [line(x0 + i * fw, top + r + 0.5, x0 + i * fw, top + r + 6.0) for i in range(1, n)]
    cuff = rrect(cx, top + 29.5, w * 0.78, 9.0, 3.6)
    return p, seams, cuff


def team_player():
    ic = Icon("pz-team-player", "The Team Player - two hands joining two jigsaw pieces", symmetric=False,
              notes="the project's two fitting pieces (geometry.json pair) - the left one in the accent, the right "
                    "one in sky, the knob just entering its socket - each held up by a hand from below (fingers over "
                    "the bottom edge, white), each sleeve cuff in the colour of its piece")
    s = 0.40
    gap = 5.0
    cy = 34.0
    left = pieces.piece("pair0", scale=s, origin=(100.0, 50.0), at=(50.0 - gap / 2, cy), name="left piece")
    right = pieces.piece("pair1", scale=s, origin=(100.0, 50.0), at=(50.0 + gap / 2, cy), name="right piece")
    bottom = cy + 50.0 * s
    hands = [hand(50.0 - gap / 2 - 50.0 * s, bottom - 5.0), hand(50.0 + gap / 2 + 50.0 * s, bottom - 5.0)]
    front = Path()
    for h, _, _ in hands:
        front.extend(h)
    ic.clip_out("hands", front)
    ic.fill("accent", left, "acc")
    ic.fill("accent", right, "sky")
    light(ic, "accent", left, tl={"thresh": 0.4, "min_len": 5.0, "max_runs": 2}, glint=False, shade=False,
          clip="hands")
    light(ic, "accent", right, tl={"thresh": 0.4, "min_len": 5.0, "max_runs": 2}, glint=False, shade=False,
          clip="hands")
    for (h, seams, cuff), paint in zip(hands, ("acc", "sky")):
        ic.fill("accent", cuff, paint)
        ic.fill("accent", h, "paper")
    ic.line(left, clip="hands")
    ic.line(right, clip="hands")
    for i, (h, seams, cuff) in enumerate(hands):
        ic.clip_out(f"hand{i}", h)
        ic.line(cuff, clip=f"hand{i}")
        ic.line(h)
        for sm in seams:
            ic.line(sm, width=2.6)
    return ic


# =============================================================================================== marathoner
def marathoner():
    ic = Icon("pz-marathoner", "The Marathoner - a tall stack of puzzle boxes", symmetric=False,
              notes="a tall, slightly uneven stack of three thick puzzle boxes in the accent, sky and coral, each "
                    "with a white print of the project's jigsaw piece (geometry.json) on its side, and one more "
                    "piece standing on the top box - the big ones, one after another")
    bh = 19.0
    yb0 = 88.0
    boxes = [(50.0, yb0, 62.0, "acc"), (46.0, yb0 - bh, 56.0, "sky"), (53.0, yb0 - 2 * bh, 58.0, "coral")]
    parts = []
    for bx, yb, w, paint in boxes:
        parts.append((rrect(bx, yb - bh / 2, w, bh, 4.5), bx, yb, w, paint))
    for i, (lid, bx, yb, w, paint) in enumerate(parts):
        ic.fill("accent", lid, paint)
        if paint == "acc":
            light(ic, "accent", lid, tl={"thresh": 0.5, "trim": 0.1, "min_len": 5.0}, glint=False, shade=False)
        pr = pieces.piece("single", scale=0.16, at=(bx - w / 2 + 13.0, yb - bh / 2), name=f"print on box {i + 1}")
        ic.fill("accent", pr, "#ffffff", opacity=0.96, cls="asym")
    top_y = yb0 - 3 * bh
    tx = boxes[-1][0]
    pc = pieces.piece("single", scale=0.42, origin=(50.0, 80.0), at=(tx, top_y + 1.2), name="piece on top")
    ic.fill("accent", pc, "acc")
    light(ic, "accent", pc, tl={"thresh": 0.4, "min_len": 4.0, "max_runs": 2}, glint=False, shade=False)
    for i, (lid, bx, yb, w, paint) in enumerate(parts):
        ic.line(lid)
    ic.clip_out("toplid", parts[-1][0])
    ic.line(pc, clip="toplid")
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
