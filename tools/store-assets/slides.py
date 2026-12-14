"""The ten App Store slides: one wave background through the whole row, whole phones with the real app.

    .venv/bin/python slides.py --captures DIR --out DIR [--locales en cs ..] [--slides 1 2 ..]

DIR/<locale>/<name>.png are simulator screenshots at 1320 x 2868 (never committed). Texts: slides.json.
Slides 1 and 2 share one big phone, so they always stand next to each other. Prints the lowest contrast of the
headline against the background (large text needs 3:1) and stops on a text that does not fit.
"""
import argparse
import json
import math
import sys
from pathlib import Path

import numpy as np
from PIL import Image, ImageFont

from lib.render import JP_FONTS, RUBIK, font_css, render_html

HERE = Path(__file__).resolve().parent
ICONS = HERE / "slide-icons"  # from bootstrap-icons (MIT), the icons the app uses
W, H, COUNT = 1320, 2868, 10
# The store shows the slides with a gap, and the background runs on behind it, so the waves meet again on the other side
# like one picture behind ten windows. Measured on an iPhone 18 Pro (2026-12-14), in slide pixels: 101 in search results,
# 55 on the product page. 80 sits between them: a wave is then off by 1-2 points at most in either place. The phone over
# slides 1 and 2 does not skip the gap - that would lose a strip of the app's screen.
GAP = 80
STEP = W + GAP
# The logo's own colours (public/img/speedpuzzling-logo.svg) and the brand coral.
NAVY, PINK, BLUE, VIOLET, TEAL, CORAL = "#2C3679", "#FD6993", "#6E85DA", "#8947E6", "#52C3CD", "#FE696A"
# One gradient per layer over all ten slides: the background, then three waves in front of each other.
LAYERS = [
    ["#F95053", "#F8506B", "#EE4F8A", "#B04FC9", "#7E50DB", "#5A63CF", "#4A74C9", "#5A63CF", "#B04FC9", "#F8506B"],
    ["#FF8A7C", "#FF87A2", "#F58BC0", "#CF8BE8", "#A88BF0", "#8C97EC", "#7FA9EE", "#8C97EC", "#CF8BE8", "#FF87A2"],
    ["#FFB59E", "#FFB3C1", "#FFB6DB", "#E6BDF8", "#CDBBFB", "#B9C3FA", "#AFD0FB", "#B9C3FA", "#E6BDF8", "#FFB3C1"],
    ["#FFDCCB", "#FFE0E7", "#FFE0F1", "#F3DFFD", "#E7DEFF", "#DEE4FF", "#D8ECFF", "#DEE4FF", "#F3DFFD", "#FFE0E7"],
]
WAVES = [(1080, 170, 2500, 0.4), (1520, 210, 3100, 2.1), (2080, 200, 2700, 4.0)]  # height, swing, length, shift
LIST = [("collection", CORAL), ("heart", PINK), ("box-arrow-right", VIOLET), ("shop", BLUE), ("shuffle", TEAL),
        ("stopwatch", CORAL), ("bar-chart-line", PINK), ("calendar-event", VIOLET), ("people", BLUE)]
TEXT_W = 1190


def background(n: int) -> str:
    def gradient(i: int, stops: list[str]) -> str:
        s = "".join(f'<stop offset="{k / (len(stops) - 1):.3f}" stop-color="{c}"/>' for k, c in enumerate(stops))
        return (f'<linearGradient id="g{i}" gradientUnits="userSpaceOnUse" x1="{-n * STEP}" y1="0" '
                f'x2="{(COUNT - n) * STEP}" y2="900">{s}</linearGradient>')

    def wave(base: float, amp: float, length: float, shift: float) -> str:
        def y(x: int) -> float:
            a = (x + n * STEP) / length
            return base + amp * math.sin(a * 2 * math.pi + shift) + amp * .45 * math.sin(a * 4.6 + shift * 2)
        return "M" + "L".join(f"{x} {y(x):.1f}" for x in range(-40, W + 41, 20)) + f"L{W + 60} {H + 20}L-60 {H + 20}Z"

    defs = "".join(gradient(i, s) for i, s in enumerate(LAYERS))
    paths = "".join(f'<path d="{wave(*w)}" fill="url(#g{i + 1})"/>' for i, w in enumerate(WAVES))
    return (f'<svg class="bg" width="{W}" height="{H}" viewBox="0 0 {W} {H}"><defs>{defs}</defs>'
            f'<rect width="{W}" height="{H}" fill="url(#g0)"/>{paths}</svg>')


def phone(src: Path, x: float, y: float, w: float, z: int = 1) -> str:
    b, r = w * .021, w * .128
    s = (w - 2 * b) / 1320
    island = f"left:{474 * s}px;top:{40 * s}px;width:{372 * s}px;height:{108 * s}px;border-radius:{60 * s}px"
    return (f'<div class="ph" style="left:{x}px;top:{y}px;width:{w}px;height:{2868 * s + 2 * b}px;border-radius:{r}px;'
            f'padding:{b}px;z-index:{z}"><i style="border-radius:{r - b}px"><img src="{src.as_uri()}" '
            f'style="width:{1320 * s}px"><u style="{island}"></u></i></div>')


class Locale:
    def __init__(self, code: str, captures: Path, texts: dict):
        self.code, self.dir, self.texts, self.ja = code, captures / code, texts[code], code == "ja"
        bold = JP_FONTS / "MPLUSRounded1c-ExtraBold.ttf" if self.ja else RUBIK / "Rubik-ExtraBold.ttf"
        small = JP_FONTS / "MPLUSRounded1c-Medium.ttf" if self.ja else RUBIK / "Rubik-Medium.ttf"
        self.bold, self.small = ImageFont.truetype(str(bold), 200), ImageFont.truetype(str(small), 200)

    def size(self, lines: list[str], top: int, width: int = TEXT_W) -> int:
        return min(top, *(int(width / (self.bold.getlength(t) / 200 * (1 if self.ja else .965))) for t in lines))

    def cap(self, name: str) -> Path:
        p = self.dir / f"{name}.png"
        if not p.exists() or Image.open(p).size != (W, H):
            sys.exit(f"{p}: missing or not {W} x {H}")
        return p

    def small_line(self, text: str, rows: int) -> str:
        for size in range(54, 45, -1):
            if self.small.getlength(text) / 200 * size / 1220 <= rows * .95:
                return f'<p style="font-size:{size}px">{text}</p>'
        sys.exit(f'{self.code}: "{text}" does not fit into {rows} line(s)')

    def say(self, n: int, top: int, rows: int = 2) -> str:
        t = self.texts[str(n)]
        lines = t["h"].split("|")
        z = self.size(lines, top)
        return (f'<div class="t"><h1 style="font-size:{z}px">{"<br>".join(lines)}</h1>'
                f'{self.small_line(t["p"], rows)}</div>')

    def slide(self, n: int) -> str:
        one = lambda name: phone(self.cap(name), 150, 930, 1020)  # noqa: E731
        big = 1500
        if n == 1:
            return self.say(1, 186, 1) + phone(self.cap("library-hub"), W - big / 2, 900, big)
        if n == 2:
            return self.say(2, 250, 1) + phone(self.cap("library-hub"), -big / 2, 900, big)
        if n == 3:
            t = self.texts["3"]
            z = min(76, *(int(850 / (self.bold.getlength(v) / 200)) for v in t["list"]))
            rows = "".join(f'<li><b style="background:{c}">{self.icon(i)}</b><span>{v}</span></li>'
                           for (i, c), v in zip(LIST, t["list"], strict=True))
            return f'<div class="t"><h1 style="font-size:{self.size([t["h"]], 190, 1140)}px">{t["h"]}</h1></div><ul style="font-size:{z}px">{rows}</ul>'
        if n == 8:
            t = self.texts["8"]
            return (f'<div class="t"><h1 style="font-size:{self.size([t["n"]], 262)}px">{t["n"]}</h1>'
                    f'<h2 style="font-size:{self.size([t["h"]], 98, 1160)}px">{t["h"]}</h2>{self.small_line(t["p"], 2)}</div>'
                    + one("01-track"))
        if n == 10:
            return self.say(10, 206) + phone(self.cap("cmp-d"), 490, 860, 790) + phone(self.cap("cmp-f"), 60, 1450, 960, 2)
        return self.say(n, 206) + one({4: "lent", 5: "09-solve-times", 6: "06-picker", 7: "10-community", 9: "03-progress"}[n])

    @staticmethod
    def icon(name: str) -> str:
        return (ICONS / f"{name}.svg").read_text().replace('width="16" height="16"', 'width="70" height="70"')

    def css(self) -> str:
        edge = lambda k: ",".join(f"0 {i}px 0 {NAVY}" for i in range(1, k + 1))  # noqa: E731
        sh = "rgba(60,4,40,.32)"
        family = "MPR1c,Rubik" if self.ja else "Rubik"
        track = "-.01em" if self.ja else "-.035em"
        return f"""{font_css()}*{{margin:0;box-sizing:border-box}}
body{{width:{W}px;height:{H}px;overflow:hidden;position:relative;font-family:{family},sans-serif}}.bg{{position:absolute;inset:0}}
.ph{{position:absolute;background:#0d0c14;box-shadow:0 0 0 3px #3b3a46,0 50px 90px rgba(40,10,50,.34),0 12px 26px rgba(40,10,50,.22)}}
.ph i{{display:block;position:relative;overflow:hidden;width:100%;height:100%;background:#fff}}.ph img{{display:block}}.ph u{{position:absolute;background:#000}}
.t{{position:absolute;left:50px;top:{110 if self.ja else 130}px;width:1220px;text-align:center;z-index:5;color:#fff}}
h1{{font-weight:800;line-height:{1.14 if self.ja else 1.02};letter-spacing:{track};white-space:nowrap;text-shadow:{edge(13)},0 26px 44px {sh}}}
h2{{font-weight:{800 if self.ja else 700};line-height:1.06;letter-spacing:-.024em;margin-top:30px;white-space:nowrap;text-shadow:{edge(7)},0 14px 26px {sh}}}
p{{font-weight:500;line-height:1.25;margin-top:42px;text-wrap:balance;{'word-break:auto-phrase;' if self.ja else ''}text-shadow:0 2px 3px {sh},0 6px 18px {sh}}}
ul{{position:absolute;left:80px;width:1160px;top:470px;list-style:none;padding:56px 64px;z-index:5;color:{NAVY};background:#fff;border-radius:72px;box-shadow:0 40px 80px rgba(40,10,50,.28),0 10px 24px rgba(40,10,50,.16)}}
li{{display:flex;align-items:center;gap:44px;font-weight:{800 if self.ja else 700};letter-spacing:-.02em;height:232px;white-space:nowrap}}li+li{{border-top:3px solid #EDEEF6}}
li b{{flex:none;width:136px;height:136px;border-radius:40px;color:#fff;display:grid;place-items:center}}"""


def contrast(bg: Path, n: int) -> float:
    """Lowest contrast of white text on the bare background behind the headline and the small line."""
    q = np.asarray(Image.open(bg).convert("RGB").crop((60, 110, 1260, 360 if n == 3 else 760))) / 255
    lum = np.where(q <= .04045, q / 12.92, ((q + .055) / 1.055) ** 2.4) @ np.array([.2126, .7152, .0722])
    return float((1.05 / (lum + .05)).min())


def complete(slide: Path, bg: Path) -> bool:
    """Headless Chrome now and then leaves a blank strip at the bottom: the free outer edge must equal the background."""
    a, b = (np.asarray(Image.open(p).convert("RGB")).astype(int) for p in (slide, bg))
    return any(np.abs(a[2200:, x] - b[2200:, x]).max() < 12 for x in (4, W - 5))


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--captures", type=Path, required=True)
    ap.add_argument("--out", type=Path, required=True)
    ap.add_argument("--locales", nargs="*")
    ap.add_argument("--slides", nargs="*", type=int, default=list(range(1, COUNT + 1)))
    a = ap.parse_args()
    texts = {k: v for k, v in json.loads((HERE / "slides.json").read_text("utf-8")).items() if k != "_about"}
    work = a.out / ".work"
    page = '<!doctype html><meta charset="utf-8"><html lang="{}"><style>{}</style>{}'
    for n in a.slides:
        low = contrast(render_html(page.format("en", "*{margin:0}.bg{position:absolute;inset:0}", background(n - 1)),
                                   work / f"bg{n}.png", W, H, work), n)
        print(f"slide {n}: lowest contrast of white text {low:.2f}")
        if low < 3:
            sys.exit("under 3:1")
    for code in a.locales or texts:
        loc = Locale(code, a.captures.resolve(), texts)
        for n in a.slides:
            html = page.format(code, loc.css(), background(n - 1) + loc.slide(n))
            if not any(complete(render_html(html, a.out / code / f"{n:02d}.png", W, H, work), work / f"bg{n}.png")
                       for _ in range(4)):
                sys.exit(f"{code} slide {n}: Chrome keeps leaving a blank strip")
        print(code, "done")


if __name__ == "__main__":
    main()
