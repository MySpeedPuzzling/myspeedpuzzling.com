"""The ten App Store slides: one wave background through the whole row, whole phones with the real app.

    .venv/bin/python slides.py --captures DIR --out DIR [--locales en cs ..] [--slides 1 2 ..]
    .venv/bin/python slides.py --device ipad --captures DIR --out DIR      the 13" iPad's five (IPAD_SLIDES)

DIR/<locale>/<name>.png are simulator screenshots at 1320 x 2868 (capture/capture.py takes them; never committed). Texts: slides.json.
DIR/board.json (also from capture.py) holds the three rows of the leaderboard tile, [[name, time, "face.png"], ..]: real players who agreed, so
their names and faces stay out of the repository. Slides 1 (navy) and 2 (coral) share two crossed phones, so they always
stand next to each other. Prints the lowest contrast of the headline against the background (large text needs 3:1) and
stops on a text that does not fit.
"""
import argparse
import json
import math
import sys
from dataclasses import dataclass
from pathlib import Path

import numpy as np
from PIL import Image, ImageFont

from lib.render import JP_FONTS, RUBIK, font_css, render_html

HERE = Path(__file__).resolve().parent
W, H, COUNT = 1320, 2868, 10


@dataclass(frozen=True)
class Device:
    """The screen a capture shows, and how a slide with one device is laid out"""
    screen: tuple[int, int]
    bezel: float  # of the device's width, like the corner
    corner: float
    island: tuple[int, int, int, int, int] | None  # left, top, width, height, corner
    at: tuple[int, int, int]  # left, top, width on the slide
    text: tuple[int, int]  # widest headline, widest small line
    headline: int
    small: tuple[int, int]  # largest and smallest size of the small line


IPHONE = Device((1320, 2868), .021, .128, (474, 40, 372, 108, 60), (150, 930, 1020), (1190, 1220), 206, (54, 46))
IPAD = Device((2064, 2752), .026, .05, None, (232, 860, 1600), (1880, 1900), 250, (72, 60))
# The ones with one device and nothing cut out of a phone's screenshot. Apple asks for one, and takes ten
IPAD_SLIDES = [4, 5, 6, 7, 9]
DEVICE = IPHONE
# The store shows the slides with a gap, and the background runs on behind it, so the waves meet again on the other side
# like one picture behind ten windows. Measured on an iPhone 18 Pro (2026-12-14), in slide pixels: 101 in search results,
# 55 on the product page. 80 sits between them: a wave is then off by 1-2 points at most in either place. The phones
# over slides 1 and 2 skip it too.
GAP = 80
STEP = W + GAP


def draw_for(device: Device) -> None:
    global DEVICE, W, H, STEP
    DEVICE, (W, H) = device, device.screen
    STEP = W + GAP


# The logo's own colours (public/img/speedpuzzling-logo.svg) and the brand coral.
NAVY, CORAL, RED = "#2C3679", "#FE696A", "#F95053"
# One gradient per layer over all ten slides: the background, then three waves in front of each other. Slide 1
# lies under a navy of its own (FIRST), which ends in a wavy edge at the start of slide 2.
LAYERS = [
    ["#F95053", "#F8506B", "#EE4F8A", "#B04FC9", "#7E50DB", "#5A63CF", "#4A74C9", "#5A63CF", "#B04FC9", "#F8506B"],
    ["#FF8A7C", "#FF87A2", "#F58BC0", "#CF8BE8", "#A88BF0", "#8C97EC", "#7FA9EE", "#8C97EC", "#CF8BE8", "#FF87A2"],
    ["#FFB59E", "#FFB3C1", "#FFB6DB", "#E6BDF8", "#CDBBFB", "#B9C3FA", "#AFD0FB", "#B9C3FA", "#E6BDF8", "#FFB3C1"],
    ["#FFDCCB", "#FFE0E7", "#FFE0F1", "#F3DFFD", "#E7DEFF", "#DEE4FF", "#D8ECFF", "#DEE4FF", "#F3DFFD", "#FFE0E7"],
]
WAVES = [(1080, 170, 2500, 0.4), (1520, 210, 3100, 2.1), (2080, 200, 2700, 4.0)]  # height, swing, length, shift
FIRST = [("#2C3679", "#3E4AA8"), ("#6E85DA", "#7F8DE2"), ("#A9BBF3", "#B3BDF6"), ("#D8E4FF", "#DEE4FF")]  # slide 1: the navy
FIRST_EDGE = "#10153D"  # a darker blue: the navy edge of the other slides would vanish on navy
BARS = [(0, 8), (14, 4), (24, 12), (42, 4), (52, 4), (62, 12), (80, 8), (94, 4), (104, 4), (114, 12), (132, 4), (142, 8),
        (156, 12), (174, 4), (184, 4), (194, 12), (212, 8), (226, 4), (236, 12), (254, 4), (264, 8)]  # x, width
STORE_LOCALE = {"en": "en-US", "cs": "cs", "de": "de-DE", "es": "es-ES", "fr": "fr-FR", "ja": "ja"}


def first_edge(y: float) -> float:
    """Where slide 1's navy ends, in the space of slides 1 and 2 with the gap between them."""
    return W + GAP / 2 + 40 + 110 * math.sin(y / H * 2.2 * math.pi + .6)


def background(n: int) -> str:
    def gradient(name: str, stops: list[tuple[float, str]], end: float, y2: int) -> str:
        s = "".join(f'<stop offset="{o:.3f}" stop-color="{c}"/>' for o, c in stops)
        return (f'<linearGradient id="{name}" gradientUnits="userSpaceOnUse" x1="{-n * STEP}" y1="0" '
                f'x2="{(end - n) * STEP}" y2="{y2}">{s}</linearGradient>')

    def wave(base: float, amp: float, length: float, shift: float) -> str:
        def y(x: int) -> float:
            a = (x + n * STEP) / length
            return base + amp * math.sin(a * 2 * math.pi + shift) + amp * .45 * math.sin(a * 4.6 + shift * 2)
        return "M" + "L".join(f"{x} {y(x):.1f}" for x in range(-40, W + 41, 20)) + f"L{W + 60} {H + 20}L-60 {H + 20}Z"

    def paint(name: str) -> str:
        return (f'<rect width="{W}" height="{H}" fill="url(#{name}0)"/>'
                + "".join(f'<path d="{wave(*w)}" fill="url(#{name}{i + 1})"/>' for i, w in enumerate(WAVES)))

    defs = "".join(gradient(f"g{i}", [((k + .5) / COUNT, c) for k, c in enumerate(row)], COUNT, 900)
                   for i, row in enumerate(LAYERS))
    first = ""
    if n < 2:
        defs += "".join(gradient(f"i{i}", [(0, a), (1, b)], 1.4, 600) for i, (a, b) in enumerate(FIRST))
        edge = "L".join(f"{first_edge(y) - n * STEP:.1f} {y}" for y in range(-20, H + 41, 20))
        defs += (f'<clipPath id="first"><path d="M-60 -20L{edge}L-60 {H + 40}Z"/></clipPath>'
                 f'<filter id="soft" filterUnits="userSpaceOnUse" x="-200" y="-200" width="{W + 400}" height="{H + 400}"><feGaussianBlur stdDeviation="26"/></filter>')
        first = (f'<path d="M{edge}" fill="none" stroke="rgba(60,0,40,.45)" stroke-width="46" filter="url(#soft)"/>'
               f'<g clip-path="url(#first)">{paint("i")}</g>')
    return f'<svg class="bg" width="{W}" height="{H}" viewBox="0 0 {W} {H}"><defs>{defs}</defs>{paint("g")}{first}</svg>'


def phone(src: Path, x: float, y: float, w: float, z: int = 1) -> str:
    b, r = w * DEVICE.bezel, w * DEVICE.corner
    width, height = DEVICE.screen
    s = (w - 2 * b) / width
    island = ""
    if DEVICE.island is not None:
        left, top, across, high, round_ = DEVICE.island
        island = (f'<u style="left:{left * s}px;top:{top * s}px;width:{across * s}px;height:{high * s}px;'
                  f'border-radius:{round_ * s}px"></u>')
    return (f'<div class="ph" style="left:{x}px;top:{y}px;width:{w}px;height:{height * s + 2 * b}px;border-radius:{r}px;'
            f'padding:{b}px;z-index:{z}"><i style="border-radius:{r - b}px"><img src="{src.as_uri()}" '
            f'style="width:{width * s}px">{island}</i></div>')


def tilted(src: Path, n: int, cx: float, cy: float, w: float, angle: float, z: int) -> str:
    """A phone around (cx, cy) in the space of slides 1 and 2, as seen from the slide at index n."""
    h = H * w * .958 / W + w * .042
    return (f'<div style="position:absolute;inset:0;z-index:{z};transform-origin:{cx - n * STEP}px {cy}px;'
            f'transform:rotate({angle}deg)">{phone(src, cx - n * STEP - w / 2, cy - h / 2, w, z)}</div>')


class Locale:
    def __init__(self, code: str, captures: Path, texts: dict):
        self.code, self.dir, self.texts, self.ja = code, captures / code, texts[code], code == "ja"
        bold = JP_FONTS / "MPLUSRounded1c-ExtraBold.ttf" if self.ja else RUBIK / "Rubik-ExtraBold.ttf"
        small = JP_FONTS / "MPLUSRounded1c-Medium.ttf" if self.ja else RUBIK / "Rubik-Medium.ttf"
        self.bold, self.small = ImageFont.truetype(str(bold), 200), ImageFont.truetype(str(small), 200)

    def size(self, lines: list[str], top: int, width: int | None = None) -> int:
        width = width or DEVICE.text[0]
        return min(top, *(int(width / (self.bold.getlength(t) / 200 * (1 if self.ja else .965))) for t in lines))

    def cap(self, name: str) -> Path:
        p = self.dir / f"{name}.png"
        if not p.exists() or Image.open(p).size != (W, H):
            sys.exit(f"{p}: missing or not {W} x {H}")
        return p

    def small_line(self, text: str, rows: int, width: int | None = None) -> str:
        width, (largest, smallest) = width or DEVICE.text[1], DEVICE.small
        for size in range(largest, smallest - 1, -1):
            if self.small.getlength(text) / 200 * size / width <= rows * .95:
                return f'<p style="font-size:{size}px">{text}</p>'
        sys.exit(f'{self.code}: "{text}" does not fit into {rows} line(s)')

    def say(self, n: int, top: int, rows: int = 2) -> str:
        t = self.texts[str(n)]
        lines = t["h"].split("|")
        z = self.size(lines + (self.texts["2"]["h"].split("|") if n == 1 else self.texts["1"]["h"].split("|") if n == 2 else []), top)
        return (f'<div class="t"><h1 style="font-size:{z}px">{"<br>".join(lines)}</h1>'
                f'{self.small_line(t["p"], rows, 1120 if n < 3 else None)}</div>')

    def slide(self, n: int) -> str:
        one = lambda name: phone(self.cap(name), *DEVICE.at)  # noqa: E731
        if n < 3:
            return (self.say(n, 250, 1) + tilted(self.cap("year"), n - 1, W * .80, 2120, 1180, 13, 2)
                    + tilted(self.cap("board"), n - 1, STEP + W * .30, 2180, 1180, -13, 3))
        if n == 3:
            return self.tiles()
        if n == 8:
            t = self.texts["8"]
            return (f'<div class="t"><h1 style="font-size:{self.size([t["n"]], 262)}px">{t["n"]}</h1>'
                    f'<h2 style="font-size:{self.size([t["h"]], 98, 1160)}px">{t["h"]}</h2>{self.small_line(t["p"], 2)}</div>'
                    + one("activity"))
        if n == 10:
            return self.say(10, 206) + phone(self.cap("cmp-d"), 490, 860, 790) + phone(self.cap("cmp-f"), 60, 1450, 960, 2)
        return self.say(n, DEVICE.headline) + one({4: "lent", 5: "prediction", 6: "picker", 7: "10-community", 9: "progress"}[n])

    def crop(self, name: str, box: tuple[int, int, int, int]) -> str:
        p = self.dir / ".crops" / f"{name}.png"
        p.parent.mkdir(exist_ok=True)
        Image.open(self.cap(name)).convert("RGB").crop(box).save(p)
        return p.as_uri()

    def tiles(self) -> str:
        t = self.texts["3"]
        fit = lambda text, top, width: min(top, int(width / (self.bold.getlength(text) / 200 * (1 if self.ja else .97))))  # noqa: E731
        half = fit(max(t["prediction"], t["scan"], t["board"], key=self.bold.getlength), 66, 480)
        wide = fit(max(t["track"], t["stats"], key=self.bold.getlength), 72, 1090)
        many = t["many"].split("|")
        people = json.loads((self.dir.parent / "board.json").read_text("utf-8"))
        rows = "".join(f'<div class="lr"><b>{i}</b><img src="{(self.dir.parent / face).as_uri()}"><span>{name}</span><em>{time}</em></div>'
                       for i, (name, time, face) in enumerate(people, 1))
        # The text above the chart is longer in some languages: the crop starts at the chart's first grid line
        grey = np.asarray(Image.open(self.cap("progress")).convert("L"))[:, 320:1200]
        top = next(y for y in range(900, 1500) if all(abs(np.median(grey[y + k]) - 240) < 3 for k in range(3)))
        code = "".join(f'<rect x="{x}" width="{w}" height="150"/>' for x, w in BARS)
        return f'''<div class="t"><h1 style="font-size:{self.size([t["h"]], 190, 1180)}px">{t["h"]}</h1></div><div class="b">
<div class="w"><h3 style="font-size:{wide}px">{t["track"]}</h3><img src="{self.crop("cmp-d", (64, 505, 1256, 1096))}" style="width:1090px;margin:36px auto 0"></div>
<div><h3 style="font-size:{half}px">{t["prediction"]}</h3><div class="time">{t["time"]}</div><div class="range"><i></i><i></i></div></div>
<div><h3 style="font-size:{half}px">{t["scan"]}</h3><svg viewBox="-24 -18 320 186" fill="{NAVY}">{code}<g fill="none" stroke="{RED}" stroke-width="7" stroke-linecap="round"><path d="M-18 16V-12H14M258-12h32v28M290 134v28h-32M14 162H-18v-28"/><path d="M-8 75H280"/></g></svg></div>
<div class="w"><h3 style="font-size:{wide}px">{t["stats"]}</h3><img src="{self.crop("progress", (80, top - 26, 1250, top + 660))}" style="width:950px;margin:-14px auto 0"></div>
<div><h3 style="font-size:{half}px">{t["board"]}</h3>{rows}</div>
<div class="m"><p>{t["more"]}</p><h3 style="font-size:{min(fit(v, 84, 490) for v in many)}px">{"<br>".join(many)}</h3></div></div>'''

    def css(self, n: int = 0) -> str:
        depth = FIRST_EDGE if n == 1 else NAVY  # navy would vanish on slide 1
        edge = lambda k: ",".join(f"0 {i}px 0 {depth}" for i in range(1, k + 1))  # noqa: E731
        sh = "rgba(60,4,40,.32)"
        family = "MPR1c,Rubik" if self.ja else "Rubik"
        track = "-.01em" if self.ja else "-.035em"
        return f"""{font_css()}*{{margin:0;box-sizing:border-box}}
body{{width:{W}px;height:{H}px;overflow:hidden;position:relative;font-family:{family},sans-serif}}.bg{{position:absolute;inset:0}}
.ph{{position:absolute;background:#0d0c14;box-shadow:0 0 0 3px #3b3a46,0 50px 90px rgba(40,10,50,.34),0 12px 26px rgba(40,10,50,.22)}}
.ph i{{display:block;position:relative;overflow:hidden;width:100%;height:100%;background:#fff}}.ph img{{display:block}}.ph u{{position:absolute;background:#000}}
.t{{position:absolute;left:50px;top:{110 if self.ja else 130}px;width:{W - 100}px;text-align:center;z-index:5;color:#fff}}
h1{{font-weight:800;line-height:{1.14 if self.ja else 1.02};letter-spacing:{track};white-space:nowrap;text-shadow:{edge(13)},0 26px 44px {sh}}}
h2{{font-weight:{800 if self.ja else 700};line-height:1.06;letter-spacing:-.024em;margin-top:30px;white-space:nowrap;text-shadow:{edge(7)},0 14px 26px {sh}}}
p{{font-weight:500;line-height:1.25;margin-top:42px;text-wrap:balance;{'word-break:auto-phrase;' if self.ja else ''}text-shadow:0 2px 3px {sh},0 6px 18px {sh}}}
.b{{position:absolute;left:60px;right:60px;top:400px;bottom:70px;display:grid;grid-template-columns:1fr 1fr;grid-template-rows:750px 366px 704px 1fr;gap:32px;z-index:5}}
.b>div{{background:#fff;border-radius:56px;padding:38px 44px;overflow:hidden;box-shadow:0 26px 60px rgba(40,10,50,.26),0 8px 20px rgba(40,10,50,.14);color:{NAVY}}}.b .w{{grid-column:1/3}}.b img{{display:block}}
.b h3{{line-height:1.08;letter-spacing:-.03em;font-weight:800;margin-bottom:22px;white-space:nowrap}}.b svg{{display:block;height:200px;margin:20px auto 0}}
.time{{font-size:92px;font-weight:800;letter-spacing:-.04em;margin-top:20px;white-space:nowrap}}.range{{height:26px;border-radius:20px;background:#E6E9F2;margin:34px 0 0;position:relative}}
.range i{{position:absolute;left:36%;width:22%;height:26px;border-radius:20px;background:#A9ADE6}}.range i+i{{left:48%;width:10px;height:54px;top:-14px;border-radius:6px;background:#4A52C9}}
.lr{{display:flex;align-items:center;gap:20px;font-size:44px;font-weight:500;padding:12px 0}}.lr b{{width:30px;color:{RED}}}.lr img{{width:76px;height:76px;border-radius:50%}}.lr span{{flex:1}}.lr em{{font-style:normal;font-weight:700}}
.b .m{{background:{NAVY};color:#fff;display:flex;flex-direction:column;justify-content:center}}.m p{{font-size:{38 if self.ja else 41}px;line-height:1.32;margin:0;text-shadow:none;text-wrap:wrap}}.m h3{{margin:24px 0 0}}"""


def contrast(bg: Path, n: int, box: tuple[int, int, int, int] | None = None) -> float:
    """Lowest contrast of white text on the bare background behind the headline and the small line."""
    q = np.asarray(Image.open(bg).convert("RGB").crop(box or (60, 110, W - 60, 360 if n == 3 else 760))) / 255
    lum = np.where(q <= .04045, q / 12.92, ((q + .055) / 1.055) ** 2.4) @ np.array([.2126, .7152, .0722])
    return float((1.05 / (lum + .05)).min())


def complete(slide: Path, bg: Path, top: int = 2200, edges: int = 2) -> bool:
    """No blank strip at the bottom (lib/render.py SPARE): where the background has a colour, the free outer edges are not
    white - both of them, a strip can start halfway. Slides 1 and 2 have one free edge, the phones cross the other."""
    a, b = (np.asarray(Image.open(p).convert("RGB")).min(axis=2) for p in (slide, bg))
    return sum(not ((a[top:, x] > 251) & (b[top:, x] < 246)).any() for x in (4, W - 5)) >= edges


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--captures", type=Path, required=True)
    ap.add_argument("--out", type=Path, required=True)
    ap.add_argument("--locales", nargs="*")
    ap.add_argument("--device", choices=("iphone", "ipad"), default="iphone")
    ap.add_argument("--slides", nargs="*", type=int)
    ap.add_argument("--install", type=Path, help="also write <store locale>/NN.jpg here (ios/fastlane/screenshots); the iPad's as ipad-NN.jpg")
    a = ap.parse_args()
    ipad = a.device == "ipad"
    if ipad:
        draw_for(IPAD)
        if set(a.slides or []) - set(IPAD_SLIDES):
            sys.exit(f"The iPad has the slides {IPAD_SLIDES}")
    a.slides = a.slides or (IPAD_SLIDES if ipad else list(range(1, COUNT + 1)))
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
            html = page.format(code, loc.css(n), background(n - 1) + loc.slide(n))
            if not any(complete(render_html(html, a.out / code / f"{n:02d}.png", W, H, work), work / f"bg{n}.png", edges=1 if n < 3 else 2)
                       for _ in range(4)):
                sys.exit(f"{code} slide {n}: Chrome keeps leaving a blank strip")
            if a.install:
                to = a.install / STORE_LOCALE[code] / f"{'ipad-' if ipad else ''}{n:02d}.jpg"
                to.parent.mkdir(parents=True, exist_ok=True)
                Image.open(a.out / code / f"{n:02d}.png").convert("RGB").save(to, quality=93, subsampling=0, optimize=True)
        print(code, "done")


if __name__ == "__main__":
    main()
