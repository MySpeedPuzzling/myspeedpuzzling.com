"""Deterministic base geometry for the error illustrations (approved Puzzled grid curve:
cell 100, neck 38->62, cubic controls 28/72 along and +-26 across, one tab/blank per inner side)."""
import pathlib, subprocess

D = pathlib.Path(__file__).parent / "base"
D.mkdir(exist_ok=True)
NAVY = "#2b3445"
FILL = {"c": "#F4A09D", "s": "#AFD5FE", "l": "#BDB9EE", "t": "#A3DED6", "w": "#F3F6FB", "C": "#EC726F"}


def edges(cols, rows, seed):
    q = seed
    def r():
        nonlocal q
        q = q * 16807 % 2147483647
        return 1 if q % 2 else -1
    h = {y: [r() for _ in range(cols)] for y in range(1, rows)}
    v = {c: [r() for _ in range(rows)] for c in range(1, cols)}
    return h, v


def cell(c, r, cols, rows, E, ox=0, oy=0, s=1.0):
    h, v = E
    x, y = c * 100, r * 100
    X, Y = x + 100, y + 100
    P = lambda a, b: f"{ox + a * s:.1f} {oy + b * s:.1f}"
    d = f"M{P(x, y)}"
    if r > 0:
        k = h[r][c]; d += f"L{P(x+38, y)}C{P(x+28, y+k*26)} {P(x+72, y+k*26)} {P(x+62, y)}"
    d += f"L{P(X, y)}"
    if c < cols - 1:
        k = v[c+1][r]; d += f"L{P(X, y+38)}C{P(X+k*26, y+28)} {P(X+k*26, y+72)} {P(X, y+62)}"
    d += f"L{P(X, Y)}"
    if r < rows - 1:
        k = h[r+1][c]; d += f"L{P(x+62, Y)}C{P(x+72, Y+k*26)} {P(x+28, Y+k*26)} {P(x+38, Y)}"
    d += f"L{P(x, Y)}"
    if c > 0:
        k = v[c][r]; d += f"L{P(x, y+62)}C{P(x+k*26, y+72)} {P(x+k*26, y+28)} {P(x, y+38)}"
    return d + "Z"


GRAD = {k: v for k, v in {"c": ("#F7B3B0", "#EE8A86"), "s": ("#C7E1FF", "#95C6FD"), "l": ("#D0CDF4", "#A9A4E6"),
        "t": ("#BDE9E3", "#8DD3C9"), "w": ("#FAFBFD", "#E9EEF5"), "C": ("#F39592", "#E8625F")}.items()}


def defs():
    return "<defs>" + "".join(
        f'<linearGradient id="g{k}" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="{a}"/><stop offset="1" stop-color="{b}"/></linearGradient>'
        for k, (a, b) in GRAD.items()) + "</defs>"


def board(cols, rows, E, colors, ox, oy, s, skip=(), sw=9):
    out = [defs()]
    for r in range(rows):
        for c in range(cols):
            if (c, r) in skip:
                continue
            col = f"url(#g{colors[r][c]})"
            out.append(f'<path d="{cell(c, r, cols, rows, E, ox, oy, s)}" fill="{col}" stroke="{NAVY}" stroke-width="{sw}" stroke-linejoin="round"/>')
    return "\n".join(out)


def save(name, body):
    svg = f'<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024" viewBox="0 0 1024 1024"><rect width="1024" height="1024" fill="#fff"/>{body}</svg>'
    (D / f"{name}.svg").write_text(svg)
    subprocess.run(["rsvg-convert", "-w", "1024", "-h", "1024", str(D / f"{name}.svg"), "-o", str(D / f"{name}.png")], check=True)


# 404: 3x3 board, centre-right piece missing (the hole shows white, outlined by its neighbours)
E3 = edges(3, 3, 23)
cols3 = [["c", "s", "l"], ["s", "w", "c"], ["l", "c", "t"]]
save("404", board(3, 3, E3, cols3, 212, 212, 2.0, skip={(1, 1)}))

# 404b: same board, missing piece, and nothing else (more room for props)
#save("404b", board(3, 3, E3, cols3, 150, 260, 1.7, skip={(2, 1)}))

# 500: one standalone centre piece (4 connectors), cracked in two halves drifting apart
Ec = edges(3, 3, 5)
piece = cell(1, 1, 3, 3, Ec, 32, 32, 3.2)  # body 352..672, knobs reach ~269..755
zig = [(200, 420), (330, 420), (400, 380), (470, 450), (545, 385), (615, 455), (690, 400), (830, 440)]
zs = " ".join(f"L{x} {y}" for x, y in zig)
top = f"M0 0 L1024 0 L1024 440 {zs[::-1] and ' '.join('L%d %d' % xy for xy in reversed(zig))} L0 420 Z"
bot = f"M0 1024 L1024 1024 L1024 440 {' '.join('L%d %d' % xy for xy in reversed(zig))} L0 420 Z"
edge = "M" + " L".join(f"{x} {y}" for x, y in zig)
def half(clip, tr):
    return (f'<g transform="{tr}"><g clip-path="url(#{clip})"><path d="{piece}" fill="{FILL["C"]}"/></g>'
            f'<g clip-path="url(#{clip})"><path d="{piece}" fill="none" stroke="{NAVY}" stroke-width="6" stroke-linejoin="round"/>'
            f'<path d="{edge}" fill="none" stroke="{NAVY}" stroke-width="6" stroke-linejoin="round" clip-path="url(#pc)"/></g></g>')
body500 = (f'<defs><clipPath id="pc"><path d="{piece}"/></clipPath><clipPath id="top"><path d="{top}"/></clipPath><clipPath id="bot"><path d="{bot}"/></clipPath></defs>'
           + half("top", "translate(-50 -60) rotate(-8 512 500)") + half("bot", "translate(50 60) rotate(7 512 500)"))
save("500", body500)

# 403: 3x2 board with one hole; an oversized coral piece hovers beside it (it obviously will not fit)
E32 = edges(3, 2, 17)
cols32 = [["s", "l", "t"], ["l", "w", "s"]]
hole = (1, 1)
big = cell(1, 1, 3, 2, E32, -150 * 1.0 + 560, -150 * 1.0 + 150, 2.6)
body403 = board(3, 2, E32, cols32, 120, 470, 2.2, skip={hole})
body403 += f'<g transform="rotate(-12 760 300)"><path d="{cell(1, 1, 3, 2, E32, 300, -150, 2.9)}" fill="{FILL["C"]}" stroke="{NAVY}" stroke-width="6" stroke-linejoin="round"/></g>'
save("403", body403)
print("ok")
