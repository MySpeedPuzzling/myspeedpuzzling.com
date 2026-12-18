import sys, numpy as np
from PIL import Image
import render
from compose import cutout, svg_layer, place, finish, OUT
NAVY = render.NAVY

def dashes(lines, dots):
    return "".join(f'<path d="M{a} {b} L{c} {d}" stroke="{NAVY}" stroke-width="9" stroke-linecap="round"/>' for a, b, c, d in lines) + \
        "".join(f'<circle cx="{x}" cy="{y}" r="7" fill="{NAVY}"/>' for x, y in dots)

def layer(name, body):
    svg = render.D / f"s_{name}.svg"
    svg.write_text(f'<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024" viewBox="0 0 1024 1024">{render.defs()}{body}</svg>')
    return svg_layer(svg)

def cracked(gap):
    Ec = render.edges(3, 3, 5)
    piece = render.cell(1, 1, 3, 3, Ec, 32, 32, 3.2)
    zig = [(200, 430), (330, 440), (390, 470), (440, 445), (490, 520), (545, 500), (600, 570), (650, 555), (720, 620), (830, 640)]
    rev = " ".join("L%d %d" % xy for xy in reversed(zig))
    top = f"M0 0 L1024 0 L1024 640 {rev} L0 430 Z"
    bot = f"M0 1024 L1024 1024 L1024 640 {rev} L0 430 Z"
    edge = "M" + " L".join(f"{x} {y}" for x, y in zig)
    def half(clip, tr):
        return (f'<g transform="{tr}"><g clip-path="url(#{clip})"><path d="{piece}" fill="url(#gC)"/>'
                f'<path d="{piece}" fill="none" stroke="{NAVY}" stroke-width="10" stroke-linejoin="round"/>'
                f'<path d="{edge}" fill="none" stroke="{NAVY}" stroke-width="10" stroke-linejoin="round" clip-path="url(#pc)"/></g></g>')
    return (f'<defs><clipPath id="pc"><path d="{piece}"/></clipPath><clipPath id="top"><path d="{top}"/></clipPath><clipPath id="bot"><path d="{bot}"/></clipPath></defs>'
            + half("top", f"translate(-{gap} -{gap}) rotate(-{gap/8:.1f} 512 512)") + half("bot", f"translate({gap} {gap}) rotate({gap/9:.1f} 512 512)"))

def s500_plasters(prop, v):
    body = '<ellipse cx="512" cy="835" rx="270" ry="22" fill="#e8ecf3"/>' + cracked(26) + dashes(
        [(200, 290, 245, 315), (180, 355, 228, 362), (800, 610, 845, 635), (810, 680, 858, 680)], [(800, 300), (230, 660), (512, 200)])
    c = layer(f"500p_{v}", body)
    place(c, cutout(OUT / prop, keep_dashes=False), 512, 520, 250, rot=-28)
    return finish(c, f"500_plasters_{v}")

def s500_stopwatch(prop, v):
    # small cracked piece lower left + broken stopwatch right
    body = '<ellipse cx="512" cy="900" rx="380" ry="24" fill="#e8ecf3"/>' + f'<g transform="translate(-120 300) scale(0.62)">{cracked(22)}</g>' + dashes(
        [(110, 330, 160, 330), (90, 370, 135, 370)], [(180, 280)])
    c = layer(f"500s_{v}", body)
    place(c, cutout(OUT / prop, keep_dashes=True), 650, 470, 560)
    return finish(c, f"500_stopwatch_{v}")

def s403(prop, v):
    E = render.edges(3, 3, 31)
    cols = [["s", "l", "t"], ["l", "w", "c"], ["t", "s", "l"]]
    # board: scale 1.7 -> 510 px, at x 257..767, y 420..930; hole centre (512, 675)
    big = render.cell(1, 1, 3, 3, E, 512 - 150 * 2.45, 215 - 150 * 2.45, 2.45)   # same shape, 1.45x the hole
    body = ('<ellipse cx="512" cy="965" rx="330" ry="22" fill="#e8ecf3"/>' + render.board(3, 3, E, cols, 257, 420, 1.7, skip={(1, 1)})
            + f'<g transform="rotate(-10 512 215)"><path d="{big}" fill="url(#gC)" stroke="{NAVY}" stroke-width="10" stroke-linejoin="round"/></g>'
            + dashes([(270, 150, 320, 160), (260, 205, 312, 205), (705, 170, 755, 160), (712, 225, 762, 222)], [(180, 560), (850, 600), (512, 40)]))
    c = layer(f"403_{v}", body)
    place(c, cutout(OUT / prop, keep_dashes=False), 512, 682, 92)
    return finish(c, f"403_{v}")

if __name__ == "__main__":
    fn = {"500p": s500_plasters, "500s": s500_stopwatch, "403": s403}[sys.argv[1]]
    fn(sys.argv[2], sys.argv[3])
