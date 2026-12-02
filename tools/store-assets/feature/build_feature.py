#!/usr/bin/env python3
"""Google Play feature graphic (1024 x 500, RGB, no alpha) from captions.json `feature_graphic`.

    PY=tools/store-assets/.venv/bin/python
    $PY -B tools/store-assets/feature/build_feature.py                       # every variant, every locale
    $PY -B tools/store-assets/feature/build_feature.py mascot --locales en ja --out ../store-lab/feature

Layout rules (storyboard + Play guidance): mark and text inside the centre ~80 % (x 102-922, y 50-450), nothing
important in the bottom-left corner (Play overlays a play button when a promo video exists), no store badges, prices,
"free", ratings or device frames. The app name is not repeated - the store shows it next to the graphic.
"""

from __future__ import annotations

import argparse
import html
import json
import sys
from pathlib import Path

sys.dont_write_bytecode = True
TOOL = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(TOOL))
sys.path.insert(0, str(TOOL / "icon"))

from lib.render import ROOT, assert_store_png, font_css, render_html  # noqa: E402
from screens.compose import piece_svg  # noqa: E402

CAPTIONS = ROOT / "docs/features/mobile-apps/store/captions.json"
MASCOT = ROOT / "public/img/puzzlie-1.png"
LOGO = ROOT / "public/img/speedpuzzling-logo.svg"  # the exact logo, never redrawn or recoloured (Jan, 2026-12-02)
W, H = 1024, 500
STORE_LOCALE = {"en": "en-US", "cs": "cs-CZ", "de": "de-DE", "es": "es-ES", "fr": "fr-FR", "ja": "ja-JP"}


def speed_lines(colour, opacity):
    rows = [(0, 46), (30, 30), (60, 56), (90, 24)]
    return "".join(f'<div class="sl" style="top:{y}px;width:{w}px;background:{colour};opacity:{opacity}"></div>'
                   for y, w in rows)


def mascot_img(w=400, h=380, shadow="rgba(80,10,30,.25)"):
    return (f'<img src="{MASCOT.as_uri()}" style="width:{w}px;height:{h}px;object-fit:contain;'
            f'filter:drop-shadow(0 10px 18px {shadow})">')


CORAL_BG = "linear-gradient(115deg,#FF8576 0%,#FE696A 45%,#EE4F69 100%)"
VARIANTS = {
    # Jan 2026-12-02: "not bad" - the lead direction. The running mascot from the welcome page on brand coral.
    "mascot": dict(
        bg=CORAL_BG, ink="#FFFFFF",
        body=lambda hl: f"""
<div class="deco" style="left:-70px;top:-110px;width:340px;height:340px;transform:rotate(-14deg)">{piece_svg('#FFFFFF', .10)}</div>
<div class="deco" style="right:-40px;bottom:-140px;width:300px;height:300px;transform:rotate(20deg)">{piece_svg('#FFFFFF', .10)}</div>
<div class="row" style="gap:70px"><h1 style="text-align:right">{hl}</h1>
<div style="position:relative;flex:none"><div class="lines" style="left:34px;top:170px">{speed_lines('#FFFFFF', .7)}</div>
{mascot_img()}</div></div>"""),
    # refinement 1: stronger headline - deeper coral, bigger type with a soft navy shadow, mascot a little larger
    "mascot-bold": dict(
        bg="linear-gradient(115deg,#FF6F6F 0%,#F2526A 55%,#DC3D60 100%)", ink="#FFFFFF", size=96,
        shadow="0 3px 0 rgba(44,54,121,.35), 0 8px 24px rgba(44,54,121,.30)",
        body=lambda hl: f"""
<div class="deco" style="left:-70px;top:-110px;width:340px;height:340px;transform:rotate(-14deg)">{piece_svg('#FFFFFF', .09)}</div>
<div class="deco" style="right:-40px;bottom:-140px;width:300px;height:300px;transform:rotate(20deg)">{piece_svg('#FFFFFF', .09)}</div>
<div class="row" style="gap:36px"><h1 style="text-align:right">{hl}</h1>
<div style="position:relative;flex:none">{mascot_img(400, 384, "rgba(60,10,30,.30)")}</div></div>"""),
    # refinement 2: headline left-aligned as a block on the left; the mascot (it runs to the left, towards the text)
    # bigger, its speed lines trailing behind it on the right
    "mascot-trail": dict(
        bg=CORAL_BG, ink="#FFFFFF", size=90, shadow="0 4px 18px rgba(120,20,50,.25)",
        body=lambda hl: f"""
<div class="deco" style="left:-70px;top:-110px;width:340px;height:340px;transform:rotate(-14deg)">{piece_svg('#FFFFFF', .10)}</div>
<div class="deco" style="right:-60px;bottom:-150px;width:300px;height:300px;transform:rotate(20deg)">{piece_svg('#FFFFFF', .08)}</div>
<div class="row" style="justify-content:space-between;gap:20px"><h1 style="text-align:left">{hl}</h1>
<div style="position:relative;flex:none"><div class="lines" style="left:452px;top:200px;transform:scaleX(-1)">{speed_lines('#FFFFFF', .75)}</div>
{mascot_img(450, 428, "rgba(60,10,30,.28)")}</div></div>"""),
    # the exact logo + one line on a soft coral tint (the storyboard's brief)
    "mark": dict(
        bg="linear-gradient(120deg,#FFF5F2 0%,#FFE2DC 100%)", ink="#2C3679",
        body=lambda hl: f"""
<div class="deco" style="right:-60px;top:-90px;width:330px;height:330px;transform:rotate(16deg)">{piece_svg('#FE696A', .10)}</div>
<div class="deco" style="right:150px;bottom:-150px;width:240px;height:240px;transform:rotate(-12deg)">{piece_svg('#4E54C8', .08)}</div>
<div class="row"><img class="mk" src="{LOGO.as_uri()}" style="width:340px;height:auto"><h1>{hl}</h1></div>"""),
    # the exact logo on navy; a soft light halo keeps its navy outlines readable
    "night": dict(
        bg="radial-gradient(120% 140% at 30% 40%,#3E4AA0 0%,#252C6B 55%,#171C47 100%)", ink="#FFFFFF",
        body=lambda hl: f"""
<div class="deco" style="right:-50px;top:-100px;width:320px;height:320px;transform:rotate(12deg)">{piece_svg('#FE696A', .14)}</div>
<div class="row"><div style="position:relative;flex:none"><div class="glow"></div>
<img class="mk" src="{LOGO.as_uri()}" style="width:340px;height:auto;position:relative"></div><h1>{hl}</h1></div>"""),
}


def page(variant: str, headline: str, locale: str, work: Path) -> str:
    v = VARIANTS[variant]
    cjk = locale == "ja"
    family = '"MPR1c","Rubik",sans-serif' if cjk else '"Rubik","MPR1c",sans-serif'
    # longer sentences ("Track your puzzles.") wrap to two lines each: smaller type keeps the block in the safe zone
    longest = max(len(x) for x in headline.replace(". ", ".|").split("|"))
    hl = html.escape(headline)
    if not cjk:  # one phrase per line: "Time it. / Log it. / Rank it."
        hl = hl.replace(". ", ".<br>")
    return f"""<!doctype html><html lang="{locale}"><head><meta charset="utf-8"><style>
{font_css()}
*{{margin:0;padding:0;box-sizing:border-box}}
html,body{{width:{W}px;height:{H}px;overflow:hidden}}
body{{background:{v['bg']};font-family:{family};position:relative;-webkit-font-smoothing:antialiased}}
.deco{{position:absolute}}
.row{{position:absolute;left:102px;right:102px;top:50px;bottom:50px;display:flex;align-items:center;justify-content:center;gap:44px}}
h1{{color:{v['ink']};font-weight:{800 if cjk else 700};font-size:{round(v.get("size", 84) * (0.82 if cjk else 1) * (0.70 if longest > 12 else 1))}px;line-height:1.08;letter-spacing:-0.01em;
  text-wrap:balance;word-break:{'auto-phrase' if cjk else 'normal'};max-width:{430 if cjk else 470}px;text-shadow:{v.get("shadow", "none")}}}
.lines{{position:absolute}} .sl{{position:absolute;right:0;height:14px;border-radius:7px}}
.glow{{position:absolute;inset:-20px;border-radius:50%;background:radial-gradient(circle,rgba(233,236,255,.85),rgba(233,236,255,.35) 45%,rgba(233,236,255,0) 70%)}}
</style></head><body>{v['body'](hl)}
<script>document.fonts.ready.then(()=>{{const h=document.querySelector('h1');let s=parseFloat(getComputedStyle(h).fontSize);
const box=document.querySelector('.row');while(h.getBoundingClientRect().height>box.clientHeight-10&&s>30){{s*=0.97;h.style.fontSize=s+'px'}}}});</script>
</body></html>"""


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("variants", nargs="*", default=list(VARIANTS))
    ap.add_argument("--locales", nargs="*")
    ap.add_argument("--captions", type=Path, default=CAPTIONS)
    ap.add_argument("--out", type=Path, default=TOOL / "out/feature")
    ap.add_argument("--headline", help="override the caption (use with one --locales value)")
    ap.add_argument("--install", action="store_true",
                    help="write the first variant's EN render to android/fastlane/.../featureGraphic.png")
    a = ap.parse_args()
    caps = json.loads(a.captions.read_text(encoding="utf-8"))["feature_graphic"]["captions"]
    for variant in a.variants:
        for locale, c in caps.items():
            if a.locales and locale not in a.locales:
                continue
            out = a.out / variant / f"{STORE_LOCALE[locale]}.png"
            render_html(page(variant, a.headline or c["headline"], locale, a.out / ".work"), out, W, H, a.out / ".work")
            assert_store_png(out, W, H)
            print("feature", out.relative_to(a.out))
            if a.install and locale == "en" and variant == a.variants[0]:
                dst = ROOT / "android/fastlane/metadata/android/en-US/images/featureGraphic.png"
                dst.parent.mkdir(parents=True, exist_ok=True)
                dst.write_bytes(out.read_bytes())
                print("installed", dst)


if __name__ == "__main__":
    main()
