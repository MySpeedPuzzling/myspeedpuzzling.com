#!/usr/bin/env python3
"""Store screenshot compositor: raw app captures + captions.json -> store-ready frames (HTML/CSS, headless Chrome).

    PY=tools/store-assets/.venv/bin/python
    $PY -B tools/store-assets/screens/compose.py                          # every frame, store, locale with a capture
    $PY -B tools/store-assets/screens/compose.py --locales en ja --frames 01-puzzle-times 03-leaderboards
    $PY -B tools/store-assets/screens/compose.py --captures ../store-lab/captures --out ../store-lab/frames --placeholder

Input
  captions.json   docs/features/mobile-apps/store/captions.json (the copy agent's; `frames[].id` + `captions[locale]`
                  with `headline` / `subline`). A headline may contain "\\n" to force the line break.
  captures        <captures>/<platform>/<locale>/<frame-id>.png, platform = ios | android. Raw full-screen captures from
                  a RELEASE build (prod env: production or sandbox) - see README "Captures". iOS: iPhone 6.9" simulator
                  (1320x2868); Android: any 1080-wide phone (e.g. 1080x2400). If a locale has no capture for a frame,
                  the frame is skipped (and listed).
  frames.json     optional per-frame extras (tools/store-assets/screens/frames.json): "highlight": [[x, y, w, h], ...]
                  in capture pixels - a soft coral outline (e.g. the player's own row on frame 1).

Output  <out>/appstore/<store-locale>/NN-<id>.png  1320 x 2868 (App Store 6.9" iPhone, the required size)
        <out>/play/<store-locale>/NN-<id>.png      1080 x 1920 (Play phone, 9:16, inside the 2:1 limit)
Both are RGB PNG without alpha.

Guards (a store frame must come from a prod-env server through a release build, never local dev):
  1. <captures>/<platform>/capture.json is required: {"base_url": "https://myspeedpuzzling.com", "build": "release"}
     (written by whoever captures; README "Captures"). A missing file, build != release or a local base URL
     (localhost, 127.0.0.1, 10.0.2.2, *.local, http://) is refused.
  2. Backstop: a capture showing the Symfony debug toolbar band is refused. A screen with a full-width dark area can
     trip it - then --no-pixel-guard for that run (the capture.json check stays).
  --placeholder (lab runs only) skips both and stamps PLACEHOLDER on every frame so it can never be uploaded.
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

from PIL import Image  # noqa: E402

from lib.render import ROOT, assert_store_png, debug_toolbar_band, font_css, render_html  # noqa: E402

CAPTIONS = ROOT / "docs/features/mobile-apps/store/captions.json"
FRAMES_EXTRA = TOOL / "screens/frames.json"

STORES = {
    # store: (platform of the captures, width, height)
    "appstore": ("ios", 1320, 2868),
    "play": ("android", 1080, 1920),
}
# site locale -> store folder (fastlane deliver / supply naming)
STORE_LOCALE = {
    "appstore": {"en": "en-US", "cs": "cs", "de": "de-DE", "es": "es-ES", "fr": "fr-FR", "ja": "ja"},
    "play": {"en": "en-US", "cs": "cs-CZ", "de": "de-DE", "es": "es-ES", "fr": "fr-FR", "ja": "ja-JP"},
}

THEMES = {
    # soft tint of the brand coral (storyboard: one soft brand tint for every frame, so the set reads as one strip)
    "coral": dict(bg="linear-gradient(180deg,#FFF3F0 0%,#FFE4DF 100%)", ink="#2C3679", sub="#4B566B",
                  deco="#FE696A", deco_op=0.10, bezel="#1E2233"),
    "indigo": dict(bg="linear-gradient(180deg,#F1F1FD 0%,#E2E3FA 100%)", ink="#2C3679", sub="#4B566B",
                   deco="#4E54C8", deco_op=0.09, bezel="#1E2233"),
    "navy": dict(bg="linear-gradient(180deg,#36418F 0%,#1D2354 100%)", ink="#FFFFFF", sub="#D7DBF5",
                 deco="#FE696A", deco_op=0.16, bezel="#0E1126"),
}


def piece_svg(colour, opacity):
    """A decorative jigsaw piece (exact geometry: one round knob/socket per side) from the icon's geometry module."""
    from mark import knob, path_d, rounded_box, socket
    from shapely.ops import unary_union
    g = unary_union([rounded_box(-1, -1, 1, 1, 0.18), knob("top"), knob("right")]).difference(
        unary_union([socket("left"), socket("bottom")]))
    d = path_d(g, lambda x, y: (x * 100 + 160, y * 100 + 160))
    return (f'<svg viewBox="0 0 320 320" xmlns="http://www.w3.org/2000/svg"><path d="{d}" fill="{colour}" '
            f'fill-opacity="{opacity}"/></svg>')


def frame_html(store, cap_path: Path, caption: dict, locale: str, theme: str, frame: str, extra: dict,
               placeholder: bool) -> str:
    platform, W, H = STORES[store]
    t = THEMES[theme]
    cw, ch = Image.open(cap_path).size

    # layout (all in output px)
    top_pad = round(H * (0.055 if store == "appstore" else 0.05))
    cap_h = round(H * (0.215 if store == "appstore" else 0.23))  # headline + subline block
    bottom_pad = round(H * 0.035)
    avail_h = H - top_pad - cap_h - bottom_pad
    bezel = round(W * 0.022) if frame == "device" else 0
    screen_h = avail_h - 2 * bezel
    screen_w = round(screen_h * cw / ch)
    max_w = round(W * 0.80)
    if screen_w + 2 * bezel > max_w:
        screen_w = max_w - 2 * bezel
        screen_h = round(screen_w * ch / cw)
    radius = round(screen_w * (0.115 if platform == "ios" else 0.07))
    phone_top = top_pad + cap_h + (avail_h - screen_h - 2 * bezel)

    hl = max(40, round(W * (0.094 if store == "appstore" else 0.088)))  # headline px, auto-shrunk by the script
    sl = round(hl * 0.46)
    is_cjk = locale in ("ja", "zh", "ko")
    family = '"MPR1c","Rubik",sans-serif' if is_cjk else '"Rubik","MPR1c",sans-serif'

    headline = html.escape(caption.get("headline", "")).replace("\\n", "<br>").replace("\n", "<br>")
    subline = html.escape(caption.get("subline", "") or "")

    highlights = "".join(
        f'<div class="hl" style="left:{x / cw * 100:.3f}%;top:{y / ch * 100:.3f}%;width:{w / cw * 100:.3f}%;'
        f'height:{h / ch * 100:.3f}%"></div>' for x, y, w, h in extra.get("highlight", []))
    cutout = ""
    if frame == "device":
        if platform == "ios":
            cutout = (f'<div class="island" style="width:{screen_w * 0.29:.0f}px;height:{screen_w * 0.085:.0f}px;'
                      f'top:{screen_w * 0.028:.0f}px"></div>')
        else:
            cutout = f'<div class="punch" style="width:{screen_w * 0.035:.0f}px;top:{screen_w * 0.03:.0f}px"></div>'
    stamp = '<div class="stamp">PLACEHOLDER</div>' if placeholder else ""

    return f"""<!doctype html><html lang="{locale}"><head><meta charset="utf-8"><style>
{font_css()}
*{{margin:0;padding:0;box-sizing:border-box}}
html,body{{width:{W}px;height:{H}px;overflow:hidden}}
body{{background:{t['bg']};font-family:{family};position:relative;-webkit-font-smoothing:antialiased}}
.deco{{position:absolute;width:{W * 0.62:.0f}px;height:{W * 0.62:.0f}px}}
.deco.a{{right:-{W * 0.20:.0f}px;top:-{W * 0.16:.0f}px;transform:rotate(14deg)}}
.deco.b{{left:-{W * 0.24:.0f}px;top:{H * 0.40:.0f}px;transform:rotate(-18deg)}}
.cap{{position:absolute;left:{W * 0.07:.0f}px;right:{W * 0.07:.0f}px;top:{top_pad}px;height:{cap_h}px;
  display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;gap:{sl * 0.55:.0f}px}}
h1{{color:{t['ink']};font-weight:{800 if is_cjk else 700};font-size:{hl}px;line-height:1.12;letter-spacing:{'0' if is_cjk else '-0.01em'};
  text-wrap:balance;word-break:{'auto-phrase' if is_cjk else 'normal'};max-width:100%}}
p{{color:{t['sub']};font-weight:{500 if is_cjk else 400};font-size:{sl}px;line-height:1.3;text-wrap:balance;
  word-break:{'auto-phrase' if is_cjk else 'normal'}}}
.phone{{position:absolute;left:50%;top:{phone_top}px;transform:translateX(-50%);padding:{bezel}px;
  background:{t['bezel'] if frame == 'device' else 'transparent'};border-radius:{radius + bezel}px;
  box-shadow:0 {W * 0.02:.0f}px {W * 0.06:.0f}px rgba(30,34,51,.28){', inset 0 0 0 ' + str(max(2, round(bezel * 0.18))) + 'px #3A4058' if frame == 'device' else ''}}}
.screen{{position:relative;width:{screen_w}px;height:{screen_h}px;border-radius:{radius}px;overflow:hidden;background:#fff}}
.screen img{{display:block;width:100%;height:100%}}
.island{{position:absolute;left:50%;transform:translateX(-50%);background:#000;border-radius:999px}}
.punch{{position:absolute;left:50%;transform:translateX(-50%);aspect-ratio:1;background:#000;border-radius:50%}}
.hl{{position:absolute;border:{max(4, round(W * 0.005))}px solid #FE696A;border-radius:{W * 0.012:.0f}px;
  box-shadow:0 0 0 {W * 0.008:.0f}px rgba(254,105,106,.22)}}
.stamp{{position:absolute;left:50%;top:58%;transform:translate(-50%,-50%) rotate(-24deg);font:800 {W * 0.11:.0f}px Rubik;
  color:rgba(220,30,60,.35);border:{W * 0.008:.0f}px solid rgba(220,30,60,.35);padding:0 {W * 0.03:.0f}px;border-radius:{W * 0.02:.0f}px;white-space:nowrap}}
</style></head><body>
<div class="deco a">{piece_svg(t['deco'], t['deco_op'])}</div>
<div class="deco b">{piece_svg(t['deco'], t['deco_op'] * 0.8)}</div>
<div class="cap"><h1 id="h">{headline}</h1>{f'<p id="s">{subline}</p>' if subline else ''}</div>
<div class="phone"><div class="screen"><img src="{cap_path.resolve().as_uri()}">{highlights}{cutout}</div></div>
{stamp}
<script>
// Fit: headline at most 2 lines, subline 1 line where possible; shrink in 2 % steps (fonts loaded first).
document.fonts.ready.then(() => {{
  const fit = (el, lines, min) => {{
    if (!el) return;
    let size = parseFloat(getComputedStyle(el).fontSize);
    const lh = () => parseFloat(getComputedStyle(el).lineHeight);
    while (el.getBoundingClientRect().height > lh() * lines + 1 && size > min) {{
      size *= 0.98; el.style.fontSize = size + 'px';
    }}
  }};
  fit(document.getElementById('h'), 2, {hl * 0.6:.0f});
  fit(document.getElementById('s'), 2, {sl * 0.75:.0f});
  const cap = document.querySelector('.cap');
  if (cap.scrollHeight > cap.clientHeight) fit(document.getElementById('h'), 1, {hl * 0.5:.0f});
}});
</script></body></html>"""


LOCAL_HOSTS = ("localhost", "127.0.0.1", "10.0.2.2", "0.0.0.0", ".local", ".test")


def check_capture_source(platform_dir: Path):
    """The captures of a platform must declare a release build against a public prod-env host (production/sandbox)."""
    from urllib.parse import urlparse
    meta = platform_dir / "capture.json"
    if not meta.exists():
        raise SystemExit(f"{meta} missing - say where the captures come from: "
                         '{"base_url": "https://myspeedpuzzling.com", "build": "release"}')
    info = json.loads(meta.read_text())
    url = urlparse(info.get("base_url", ""))
    host = url.hostname or ""
    if info.get("build") != "release" or url.scheme != "https" or any(
            host == h or host.endswith(h) for h in LOCAL_HOSTS):
        raise SystemExit(f"{meta}: captures must come from a release build against https production or sandbox, "
                         f"got {info}")


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--captions", type=Path, default=CAPTIONS)
    ap.add_argument("--captures", type=Path, default=TOOL / "captures")
    ap.add_argument("--out", type=Path, default=TOOL / "out/screens")
    ap.add_argument("--stores", nargs="*", default=list(STORES))
    ap.add_argument("--locales", nargs="*")
    ap.add_argument("--frames", nargs="*", help="frame ids (default: all in captions.json)")
    ap.add_argument("--theme", default="coral", choices=list(THEMES))
    ap.add_argument("--frame", default="device", choices=["device", "crop"],
                    help="device = generic drawn phone bezel; crop = the capture with rounded corners only")
    ap.add_argument("--placeholder", action="store_true",
                    help="lab run: allow dev captures and stamp PLACEHOLDER on every frame")
    ap.add_argument("--no-pixel-guard", action="store_true",
                    help="skip the debug-toolbar pixel check (a dark full-width screen tripped it); capture.json still checked")
    a = ap.parse_args()

    data = json.loads(a.captions.read_text(encoding="utf-8"))
    extras = json.loads(FRAMES_EXTRA.read_text()) if FRAMES_EXTRA.exists() else {}
    frames = [f for f in data["frames"] if not a.frames or f["id"] in a.frames]
    made, skipped = 0, []
    for store in a.stores:
        platform, W, H = STORES[store]
        for n, f in enumerate(data["frames"], 1):
            if f not in frames:
                continue
            for locale, caption in f["captions"].items():
                if a.locales and locale not in a.locales:
                    continue
                cap = a.captures / platform / locale / f"{f['id']}.png"
                if not cap.exists():
                    skipped.append(f"{store}/{locale}/{f['id']}")
                    continue
                if not a.placeholder:
                    check_capture_source(a.captures / platform)
                band = None if (a.placeholder or a.no_pixel_guard) else debug_toolbar_band(cap)
                if band:
                    raise SystemExit(f"{cap}: Symfony debug toolbar at y={band} - capture from a release build "
                                     f"against production or sandbox (README 'Captures')")
                name = f["id"] if f["id"][:2].isdigit() else f"{n:02d}-{f['id']}"  # ids carry the order already
                out = a.out / store / STORE_LOCALE[store][locale] / f"{name}.png"
                doc = frame_html(store, cap, caption, locale, a.theme, a.frame, extras.get(f["id"], {}),
                                 a.placeholder)
                render_html(doc, out, W, H, a.out / ".work")
                assert_store_png(out, W, H)
                made += 1
                print("frame", out.relative_to(a.out))
    print(f"{made} frames; {len(skipped)} skipped (no capture)" + (": " + ", ".join(skipped[:12]) if skipped else ""))


if __name__ == "__main__":
    main()
