"""The eight Google Play pictures and the banner (feature graphic), in the look of the App Store slides (slides.py).

    .venv/bin/python play.py --captures DIR --out DIR [--locales en cs ..] [--install]

DIR/<locale>/<capture>.png are 1080 x 2400 screenshots of the Android app (never committed). Texts: captions.json.
What differs from the App Store follows Google's asset rules (storyboard.md "Google Play set"): 8 pictures of
1080 x 1920, text on at most 20 % of the picture, straight screens without a drawn phone, the status bar cut off,
no ranking claim. Prints the lowest contrast of the headline (3:1 needed) and stops on a text that does not fit.
"""
import argparse
import json
import math
import sys
from pathlib import Path

from PIL import Image

import slides as s
from lib.render import ROOT, font_css, render_html

CAPTIONS = ROOT / "docs/features/mobile-apps/store/captions.json"
ANDROID = ROOT / "android/fastlane/metadata/android"
MASCOT = ROOT / "public/img/puzzlie-1.png"
STORE_LOCALE = {"en": "en-US", "cs": "cs-CZ", "de": "de-DE", "es": "es-ES", "fr": "fr-FR", "ja": "ja-JP"}
W, H = 1320, 2347  # drawn as wide as the App Store slides, saved at 1080 x 1920
STATUS_BAR = 132  # of a capture
CARD_X, CARD_Y, CARD_W = 120, 560, 1080
TEXT_TOP, TEXT_MAX = 76, .20

s.H, s.COUNT = H, 8
s.LAYERS = [row[:8] for row in s.LAYERS]
s.WAVES = [(900, 140, 2500, .4), (1270, 170, 3100, 2.1), (1730, 170, 2700, 4.0)]


class Play(s.Locale):
    def __init__(self, code: str, captures: Path):
        super().__init__(code, captures, {code: {}})

    def cap(self, name: str) -> Path:
        p = self.dir / f"{name}.png"
        if not p.exists() or Image.open(p).size != (1080, 2400):
            sys.exit(f"{p}: missing or not 1080 x 2400")
        return p

    def picture(self, n: int, frames: list[dict]) -> str:
        lines = lambda f: f["captions"][self.code]["headline"].split("|")  # noqa: E731
        # 1 and 2 are one sentence: the same size
        both = lines(frames[0]) + lines(frames[1]) if n < 2 else lines(frames[n])
        z = self.size(both, 158 if self.ja else 172, 1230)
        small = self.small_line(frames[n]["captions"][self.code]["subline"], 1, 1250)
        px = int(small.split("font-size:")[1].split("px")[0])
        used = (z * len(lines(frames[n])) * (1.14 if self.ja else 1.02) + px * 1.25) / H
        if used > TEXT_MAX:
            sys.exit(f"{self.code} {n + 1}: the text takes {used:.0%} of the picture")
        k = CARD_W / 1080
        return (f'<div class="t"><h1 style="font-size:{z}px">{"<br>".join(lines(frames[n]))}</h1>{small}</div><div class="sc">'
                f'<img src="{self.cap(frames[n]["capture"]).as_uri()}" style="width:{CARD_W}px;margin-top:{-STATUS_BAR * k}px"></div>')

    def css(self, n: int = 0) -> str:
        return super().css(n) + f""".t{{top:{TEXT_TOP}px;left:35px;width:1250px}}p{{margin-top:28px;white-space:nowrap}}
.sc{{position:absolute;left:{CARD_X}px;top:{CARD_Y}px;width:{CARD_W}px;height:{H}px;overflow:hidden;border-radius:72px 72px 0 0;background:#fff;box-shadow:0 0 0 10px rgba(255,255,255,.34),0 44px 90px rgba(40,10,50,.34),0 12px 26px rgba(40,10,50,.2)}}.sc img{{display:block}}"""

    def banner(self, headline: str) -> str:
        lines = headline.split("|")
        z = self.size(lines, 70 if self.ja else 80, 450)

        def wave(base: float, amp: float, length: float, shift: float) -> str:
            y = lambda x: base + amp * math.sin(x / length * 2 * math.pi + shift) + amp * .45 * math.sin(x / length * 4.6 + shift * 2)  # noqa: E731
            return "M" + "L".join(f"{x} {y(x):.1f}" for x in range(-10, 1041, 10)) + "L1040 520L-10 520Z"

        defs = "".join(f'<linearGradient id="b{i}">' + "".join(f'<stop offset="{k / 2}" stop-color="{row[c]}"/>' for k, c in enumerate((0, 2, 4)))
                       + "</linearGradient>" for i, row in enumerate(s.LAYERS[:3]))
        edge = ",".join(f"0 {i}px 0 {s.NAVY}" for i in range(1, 7))
        return (f"<style>{font_css()}*{{margin:0}}body{{width:1024px;height:500px;overflow:hidden;position:relative}}"
                f"svg{{position:absolute;inset:0}}h1{{position:absolute;left:92px;top:50%;transform:translateY(-50%);color:#fff;white-space:nowrap;"
                f"font:800 {z}px/{1.16 if self.ja else 1.03} {'MPR1c,Rubik' if self.ja else 'Rubik'};letter-spacing:{'-.01em' if self.ja else '-.035em'};"
                f"text-shadow:{edge},0 14px 24px rgba(60,4,40,.32)}}img{{position:absolute;right:70px;top:54px;width:400px;height:384px;"
                f"object-fit:contain;filter:drop-shadow(0 10px 18px rgba(60,10,30,.3))}}</style>"
                f'<svg width="1024" height="500"><defs>{defs}</defs><rect width="1024" height="500" fill="url(#b0)"/>'
                f'<path d="{wave(330, 34, 900, .4)}" fill="url(#b1)"/><path d="{wave(415, 30, 1100, 2.1)}" fill="url(#b2)"/></svg>'
                f'<h1>{"<br>".join(lines)}</h1><img src="{MASCOT.as_uri()}">')


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--captures", type=Path, help="leave out to draw only the banners")
    ap.add_argument("--out", type=Path, required=True)
    ap.add_argument("--locales", nargs="*", default=list(STORE_LOCALE))
    ap.add_argument("--install", action="store_true", help=f"also write into {ANDROID.relative_to(ROOT)}/<locale>/images")
    a = ap.parse_args()
    data = json.loads(CAPTIONS.read_text("utf-8"))
    frames, work = data["frames"], a.out / ".work"
    page = '<!doctype html><html lang="{}"><meta charset="utf-8">{}'
    for n in range(len(frames)) if a.captures else ():
        bg = render_html(page.format("en", "<style>*{margin:0}.bg{position:absolute;inset:0}</style>" + s.background(n)), work / f"bg{n}.png", W, H, work)
        low = s.contrast(bg, 1, (35, TEXT_TOP, 1285, TEXT_TOP + round(TEXT_MAX * H)))
        print(f"picture {n + 1}: lowest contrast of white text {low:.2f}")
        if low < 3:
            sys.exit("under 3:1")
    for code in a.locales:
        loc = Play(code, (a.captures or a.out).resolve())
        images = ANDROID / STORE_LOCALE[code] / "images"
        banner = render_html(page.format(code, loc.banner(data["feature_graphic"]["captions"][code]["headline"])), a.out / code / "banner.png", 1024, 500, work)
        if a.install:
            images.mkdir(parents=True, exist_ok=True)
            Image.open(banner).convert("RGB").save(images / "featureGraphic.png", optimize=True)
        for n, frame in enumerate(frames if a.captures else ()):
            html = page.format(code, f"<style>{loc.css(n + 1)}</style>{s.background(n)}{loc.picture(n, frames)}")
            out = a.out / code / f"{frame['id']}.png"
            if not any(s.complete(render_html(html, out, W, H, work), work / f"bg{n}.png", H - 600) for _ in range(4)):
                sys.exit(f"{code} {frame['id']}: Chrome keeps leaving a blank strip")
            picture = Image.open(out).convert("RGB").resize((1080, 1920), Image.Resampling.LANCZOS)
            picture.save(out)
            if a.install:
                (images / "phoneScreenshots").mkdir(exist_ok=True)
                picture.save(images / "phoneScreenshots" / f"{frame['id']}.jpg", quality=93, subsampling=0, optimize=True)
        print(code, "done")


if __name__ == "__main__":
    main()
