#!/usr/bin/env python3
"""Store screenshot compositor: raw app captures + captions.json -> store-ready frames (HTML/CSS, headless Chrome).

    PY=tools/store-assets/.venv/bin/python
    $PY -B tools/store-assets/screens/compose.py                          # every frame, store, locale with a capture
    $PY -B tools/store-assets/screens/compose.py --locales en ja --frames 01-puzzle-times 03-leaderboards
    $PY -B tools/store-assets/screens/compose.py --captures ../store-lab/captures --out ../store-lab/frames --placeholder

Input
  captions.json   docs/features/mobile-apps/store/captions.json (the copy agent's; `frames[].id` + `captions[locale]`
                  with `headline` / `subline`). A headline may contain "\\n" to force the line break.
                  `stores` (apple / play, default both) says which store sets carry a frame.
  captures        <captures>/<platform>/<locale>/<frame-id>.png, platform = ios | android. Raw full-screen captures from
                  a RELEASE build (prod env: production or sandbox) - see README "Captures". iOS: iPhone 6.9" simulator
                  (1320x2868); Android: any 1080-wide phone (e.g. 1080x2400). If a locale has no capture for a frame,
                  the frame is skipped (and listed).
  --layout        framed (default) | bleed | tight - see SetLayout. Every frame of a (store, locale) set shares one
                  headline size, caption block height and device position, decided from all its captions.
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
  --draft (review drafts from a local prod-mode server with real data) skips guard 1 only - the pixel guard stays on -
          stamps a small "DRAFT - local data" mark on every frame and writes to out/screens-draft unless --out is
          given. A draft is for Jan's review, never for upload; finals still need guard 1.

Extras (frames.json, or --extras PATH for a lab file next to the captures):
  "highlight": [[x, y, w, h], ...]   soft coral outline (capture pixels)
  "mask":      [[x, y, w, h], ...]   blur + veil over a region - rows of players who have not consented (storyboard)
  "callout":   [{"crop": [x, y, w, h], "width": fw}, ...]   a magnified piece of the capture (crop in capture pixels)
               floating over the device as a card, centred on where the crop sits on the device (so it follows the
               set's device position in every locale and caption set); `width` a fraction of the frame, optional
               "shift": [dx, dy] to nudge it (the bigger card can cut a line of text) or "at": [cx, cy] to place it
               elsewhere (frame fractions)
  "overlay":   [{"src": "img.png", "at": [cx, cy], "width": fw, "rotate": deg}, ...]   an image (relative to the extras
               file) floating over the device, e.g. a scanner viewfinder over a result screen - the same placement
--members-mark  a small localized "Membership" pill on frames with "members_only": true in captions.json (Apple
                2.3.2: screenshots and the description say which featured items need a purchase). Jan decides.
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
# captions.json "stores" (which sets carry a frame, default both) uses these keys
CAPTION_STORE = {"appstore": "apple", "play": "play"}
# site locale -> store folder (fastlane deliver / supply naming)
STORE_LOCALE = {
    "appstore": {"en": "en-US", "cs": "cs", "de": "de-DE", "es": "es-ES", "fr": "fr-FR", "ja": "ja"},
    "play": {"en": "en-US", "cs": "cs-CZ", "de": "de-DE", "es": "es-ES", "fr": "fr-FR", "ja": "ja-JP"},
}

THEMES = {
    # soft tint of the brand coral (storyboard: one soft brand tint for every frame, so the set reads as one strip)
    "coral": dict(bg="linear-gradient(180deg,#FFF3F0 0%,#FFE4DF 100%)", ink="#2C3679", sub="#4B566B",
                  deco="#FE696A", deco_op=0.10, bezel="#1E2233"),
    # matches the Prism tint app icon (Jan's pick, 2026-12-02): the logo's coral / cyan / violet as pastels
    "prism": dict(bg="linear-gradient(160deg,#FFE4EA 0%,#E2F4F9 52%,#EAE0FF 100%)", ink="#2C3679", sub="#4B566B",
                  deco="#7A5CE0", deco_op=0.08, bezel="#1E2233"),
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


# --members-mark pill text: the site's own word for the membership (translations/messages.*.yml)
MEMBERS_MARK = {"en": "Membership", "cs": "Členství", "de": "Mitgliedschaft", "es": "Membresía", "fr": "Adhésion",
                "ja": "メンバーシップ"}

FONT_FILES = {
    # (cjk, role) -> font file used both for measuring (PIL) and rendering (Chrome @font-face)
    (False, "h"): ROOT / "assets/fonts/Rubik/Rubik-Bold.ttf",
    (False, "s"): ROOT / "assets/fonts/Rubik/Rubik-Regular.ttf",
    (True, "h"): TOOL / "fonts/MPLUSRounded1c-ExtraBold.ttf",
    (True, "s"): TOOL / "fonts/MPLUSRounded1c-Medium.ttf",
}
LAYOUTS = ("framed", "bleed", "tight")


def _lines(text: str, font, width: float, cjk: bool) -> int:
    """How many lines `text` needs at `width` (greedy wrap; CJK per character with a safety margin, because the
    browser breaks Japanese by phrase, which needs a little more room than per-character wrapping)."""
    if not text:
        return 0
    n = 0
    for para in text.replace("\\n", "\n").split("\n"):
        units = list(para) if cjk else para.split(" ")
        sep = "" if cjk else " "
        line, n = "", n + 1
        lim = width * (0.88 if cjk else 0.97)
        for u in units:
            cand = (line + sep + u) if line else u
            if font.getlength(cand) <= lim:
                line = cand
            else:
                n, line = n + 1, u
    return n


class SetLayout:
    """One layout for every frame of a (store, locale) set: the same headline size, the same caption block height and
    the same device position in every frame, so the set reads as one family side by side.

    framed - the whole device visible, as large as the space allows, caption sitting right above it
    bleed  - the device larger, running off the bottom edge (the tab bar is cut - storyboard trade-off)
    tight  - no device frame: the capture as a rounded card, tighter spacing
    """

    def __init__(self, store, locale, captions: list[dict], layout="framed", subline=True, cap_aspect=2400 / 1080):
        from PIL import ImageFont
        platform, W, H = STORES[store]
        self.W, self.H, self.layout, self.platform = W, H, layout, platform
        cjk = locale in ("ja", "zh", "ko")
        self.cjk = cjk
        self.side = round(W * 0.075)
        text_w = W - 2 * self.side
        base = W * (0.094 if store == "appstore" else 0.086)
        hl = base
        heads = [c.get("headline", "") for c in captions]
        subs = [c.get("subline", "") if subline else "" for c in captions]
        while True:  # the biggest size at which EVERY headline of the set fits two lines
            f = ImageFont.truetype(str(FONT_FILES[(cjk, "h")]), round(hl))
            if all(_lines(h, f, text_w, cjk) <= 2 for h in heads) or hl < base * 0.55:
                break
            hl *= 0.97
        sl = hl * 0.44
        while True:
            fs = ImageFont.truetype(str(FONT_FILES[(cjk, "s")]), round(sl))
            if all(_lines(x, fs, text_w, cjk) <= 2 for x in subs) or sl < hl * 0.3:
                break
            sl *= 0.97
        self.hl, self.sl = round(hl), round(sl)
        self.hl_lh, self.sl_lh = 1.12, 1.28
        self.gap_hs = round(self.hl * 0.32)
        self.h_lines = [_lines(h, f, text_w, cjk) for h in heads]
        self.s_lines = [_lines(x, fs, text_w, cjk) for x in subs]
        block = max(hl_n * self.hl * self.hl_lh + ((self.gap_hs + sl_n * self.sl * self.sl_lh) if sl_n else 0)
                    for hl_n, sl_n in zip(self.h_lines, self.s_lines))
        self.cap_h = round(block * 1.02) + 4  # a hair of headroom: browsers round line boxes differently

        tight = layout == "tight"
        self.top = round(H * (0.042 if tight else 0.048))
        self.gap = round(H * (0.024 if tight else 0.030))
        bottom = round(H * (0.040 if tight else 0.034))
        self.bezel = 0 if tight else round(W * 0.021)
        dev_top = self.top + self.cap_h + self.gap
        if layout == "bleed":
            self.screen_w = round(W * 0.80)
            self.screen_h = round(self.screen_w * cap_aspect)
        else:
            avail = H - dev_top - bottom - 2 * self.bezel
            self.screen_h = avail
            self.screen_w = round(avail / cap_aspect)
            max_w = W * (0.84 if tight else 0.82) - 2 * self.bezel
            if self.screen_w > max_w:  # width-bound: shrink and split the spare height evenly above and below
                self.screen_w = round(max_w)
                self.screen_h = round(self.screen_w * cap_aspect)
                spare = avail - self.screen_h
                self.top += spare // 2
                dev_top += spare // 2
        self.dev_top = dev_top
        self.radius = round(self.screen_w * (0.115 if platform == "ios" else 0.07)) if not tight \
            else round(self.screen_w * 0.06)

    def describe(self):
        return (f"{self.layout}: headline {self.hl}px, subline {self.sl}px, caption block {self.cap_h}px, "
                f"device top {self.dev_top}px, screen {self.screen_w}x{self.screen_h}")


def floating_html(extra: dict, cap_path: Path, cw: int, ch: int, W: int, H: int, base: Path,
                  screen: tuple[float, float, float, float]) -> str:
    """The extras' callouts (magnified crops of the capture) and overlays (images). `screen` = the capture's
    left, top, width, height in the frame - a callout pops out of its own place on the device unless "at" says."""
    out = []
    sx, sy, sw, sh = screen
    for c in extra.get("callout", []):
        x, y, w, h = c["crop"]
        fw = c.get("width", 0.6) * W
        fh = fw * h / w
        if "at" in c:
            cx, cy = c["at"][0] * W, c["at"][1] * H
        else:
            cx, cy = sx + (x + w / 2) / cw * sw, sy + (y + h / 2) / cw * sw
            dx, dy = c.get("shift", (0, 0))  # nudge off a line of text the bigger card would cut (frame fractions)
            cx, cy = cx + dx * W, cy + dy * H
        scale = fw / w
        out.append(f'<div class="callout" style="left:{cx - fw / 2:.0f}px;top:{cy - fh / 2:.0f}px;width:{fw:.0f}px;'
                   f'height:{fh:.0f}px;background-image:url(\'{cap_path.resolve().as_uri()}\');'
                   f'background-size:{cw * scale:.0f}px {ch * scale:.0f}px;'
                   f'background-position:-{x * scale:.0f}px -{y * scale:.0f}px"></div>')
    for o in extra.get("overlay", []):
        src = Path(o["src"]) if Path(o["src"]).is_absolute() else base / o["src"]
        iw, ih = Image.open(src).size
        fw = o.get("width", 0.6) * W
        fh = fw * ih / iw
        cx, cy = o["at"][0] * W, o["at"][1] * H
        out.append(f'<img class="overlay" src="{src.resolve().as_uri()}" style="left:{cx - fw / 2:.0f}px;'
                   f'top:{cy - fh / 2:.0f}px;width:{fw:.0f}px;transform:rotate({o.get("rotate", 0)}deg)">')
    return "".join(out)


def frame_html(store, cap_path: Path, caption: dict, locale: str, theme: str, L: SetLayout, extra: dict,
               placeholder: bool, subline=True, draft=False, members_mark=False, extras_dir: Path = TOOL) -> str:
    W, H = L.W, L.H
    t = THEMES[theme]
    cw, ch = Image.open(cap_path).size
    cjk = L.cjk
    family = '"MPR1c","Rubik",sans-serif' if cjk else '"Rubik","MPR1c",sans-serif'
    headline = html.escape(caption.get("headline", "")).replace("\\n", "<br>").replace("\n", "<br>")
    sub = html.escape(caption.get("subline", "") or "") if subline else ""
    sw, sh = L.screen_w, round(L.screen_w * ch / cw)  # the capture's own aspect inside the set's width
    if L.layout != "bleed":
        sh = min(sh, L.screen_h) if L.layout == "framed" else sh
    highlights = "".join(
        f'<div class="hl" style="left:{x / cw * 100:.3f}%;top:{y / ch * 100:.3f}%;width:{w / cw * 100:.3f}%;'
        f'height:{h / ch * 100:.3f}%"></div>' for x, y, w, h in extra.get("highlight", []))
    cutout = ""
    if L.bezel:
        if L.platform == "ios":
            cutout = (f'<div class="island" style="width:{sw * 0.29:.0f}px;height:{sw * 0.085:.0f}px;'
                      f'top:{sw * 0.028:.0f}px"></div>')
        else:
            cutout = f'<div class="punch" style="width:{sw * 0.035:.0f}px;top:{sw * 0.03:.0f}px"></div>'
    stamp = '<div class="stamp">PLACEHOLDER</div>' if placeholder else ""
    masks = "".join(
        f'<div class="mask" style="left:{x / cw * 100:.3f}%;top:{y / ch * 100:.3f}%;width:{w / cw * 100:.3f}%;'
        f'height:{h / ch * 100:.3f}%"></div>' for x, y, w, h in extra.get("mask", []))
    if draft:
        stamp += '<div class="draft">DRAFT &#8211; local data</div>'
    pill = (f'<div class="pill">{html.escape(MEMBERS_MARK.get(locale, MEMBERS_MARK["en"]))}</div>'
            if members_mark else "")
    device_bg = t["bezel"] if L.bezel else "transparent"
    shadow = (f"0 {W * 0.02:.0f}px {W * 0.06:.0f}px rgba(30,34,51,.28)"
              + (f", inset 0 0 0 {max(2, round(L.bezel * 0.18))}px #3A4058" if L.bezel else ""))
    return f"""<!doctype html><html lang="{locale}"><head><meta charset="utf-8"><style>
{font_css()}
*{{margin:0;padding:0;box-sizing:border-box}}
html,body{{width:{W}px;height:{H}px;overflow:hidden}}
body{{background:{t['bg']};font-family:{family};position:relative;-webkit-font-smoothing:antialiased}}
.deco{{position:absolute;width:{W * 0.62:.0f}px;height:{W * 0.62:.0f}px}}
.deco.a{{right:-{W * 0.20:.0f}px;top:-{W * 0.16:.0f}px;transform:rotate(14deg)}}
.deco.b{{left:-{W * 0.24:.0f}px;top:{H * 0.40:.0f}px;transform:rotate(-18deg)}}
.cap{{position:absolute;left:{L.side}px;right:{L.side}px;top:{L.top}px;height:{L.cap_h}px;
  display:flex;flex-direction:column;align-items:center;justify-content:flex-end;text-align:center;gap:{L.gap_hs}px}}
h1{{color:{t['ink']};font-weight:{800 if cjk else 700};font-size:{L.hl}px;line-height:{L.hl_lh};
  letter-spacing:{'0' if cjk else '-0.01em'};text-wrap:balance;word-break:{'auto-phrase' if cjk else 'normal'};max-width:100%}}
p{{color:{t['sub']};font-weight:{500 if cjk else 400};font-size:{L.sl}px;line-height:{L.sl_lh};text-wrap:balance;
  word-break:{'auto-phrase' if cjk else 'normal'}}}
.phone{{position:absolute;left:50%;top:{L.dev_top}px;transform:translateX(-50%);padding:{L.bezel}px;
  background:{device_bg};border-radius:{L.radius + L.bezel}px;box-shadow:{shadow}}}
.screen{{position:relative;width:{sw}px;height:{sh}px;border-radius:{L.radius}px;overflow:hidden;background:#fff}}
.screen img{{display:block;width:100%;height:auto}}
.island{{position:absolute;left:50%;transform:translateX(-50%);background:#000;border-radius:999px}}
.punch{{position:absolute;left:50%;transform:translateX(-50%);aspect-ratio:1;background:#000;border-radius:50%}}
.hl{{position:absolute;border:{max(4, round(W * 0.005))}px solid #FE696A;border-radius:{W * 0.012:.0f}px;
  box-shadow:0 0 0 {W * 0.008:.0f}px rgba(254,105,106,.22)}}
.mask{{position:absolute;backdrop-filter:blur({W * 0.012:.0f}px);-webkit-backdrop-filter:blur({W * 0.012:.0f}px);
  background:rgba(255,255,255,.55)}}
.draft{{position:absolute;right:{W * 0.02:.0f}px;bottom:{H * 0.008:.0f}px;font:600 {W * 0.016:.0f}px Rubik,sans-serif;
  color:rgba(44,54,121,.55);letter-spacing:.02em}}
.pill{{position:absolute;right:{L.side * 0.55:.0f}px;top:{L.dev_top - W * 0.028:.0f}px;transform:translateY(-50%);
  background:#FE696A;color:#fff;font:700 {W * 0.026:.0f}px {family};padding:{W * 0.007:.0f}px {W * 0.022:.0f}px;
  border-radius:999px;box-shadow:0 {W * 0.004:.0f}px {W * 0.012:.0f}px rgba(254,105,106,.35);z-index:3}}
.callout{{position:absolute;z-index:2;border-radius:{W * 0.03:.0f}px;border:{W * 0.006:.0f}px solid #fff;
  box-shadow:0 {W * 0.018:.0f}px {W * 0.05:.0f}px rgba(30,34,51,.32);background-repeat:no-repeat}}
.overlay{{position:absolute;z-index:2;filter:drop-shadow(0 {W * 0.016:.0f}px {W * 0.03:.0f}px rgba(30,34,51,.35))}}
.stamp{{position:absolute;left:50%;top:62%;transform:translate(-50%,-50%) rotate(-24deg);font:800 {W * 0.11:.0f}px Rubik;
  color:rgba(220,30,60,.30);border:{W * 0.008:.0f}px solid rgba(220,30,60,.30);padding:0 {W * 0.03:.0f}px;border-radius:{W * 0.02:.0f}px;white-space:nowrap}}
</style></head><body>
<div class="deco a">{piece_svg(t['deco'], t['deco_op'])}</div>
<div class="deco b">{piece_svg(t['deco'], t['deco_op'] * 0.8)}</div>
<div class="cap"><h1 id="h">{headline}</h1>{f'<p id="s">{sub}</p>' if sub else ''}</div>
<div class="phone"><div class="screen"><img src="{cap_path.resolve().as_uri()}">{masks}{highlights}{cutout}</div></div>
{floating_html(extra, cap_path, cw, ch, W, H, extras_dir, ((W - sw) / 2, L.dev_top + L.bezel, sw, sh))}
{pill}
{stamp}
<script>
// Safety net only: the set layout already sized the type. The block is bottom-anchored, so a few px of extra line
// box height (font fallback inside a line) just grow upwards into the top margin; shrink only on a real overflow.
document.fonts.ready.then(() => {{
  const cap = document.querySelector('.cap'), h = document.getElementById('h'), s = document.getElementById('s');
  const content = () => h.getBoundingClientRect().height + (s ? s.getBoundingClientRect().height + {L.gap_hs} : 0);
  let size = {L.hl};
  while (content() > cap.clientHeight * 1.12 && size > {L.hl * 0.7:.0f}) {{ size *= 0.98; h.style.fontSize = size + 'px'; }}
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
    ap.add_argument("--layout", default="framed", choices=LAYOUTS)
    ap.add_argument("--no-subline", action="store_true", help="headline only (the caption block shrinks to match)")
    ap.add_argument("--placeholder", action="store_true",
                    help="lab run: allow dev captures and stamp PLACEHOLDER on every frame")
    ap.add_argument("--draft", action="store_true",
                    help="review draft from a local prod-mode server: no source guard, pixel guard on, DRAFT mark")
    ap.add_argument("--extras", type=Path, default=FRAMES_EXTRA, help="per-frame extras JSON (highlight, mask)")
    ap.add_argument("--members-mark", action="store_true", help="'Membership' pill on members_only frames")
    ap.add_argument("--no-pixel-guard", action="store_true",
                    help="skip the debug-toolbar pixel check (a dark full-width screen tripped it); capture.json still checked")
    a = ap.parse_args()

    data = json.loads(a.captions.read_text(encoding="utf-8"))
    extras = json.loads(a.extras.read_text()) if a.extras.exists() else {}
    if a.draft and a.out == TOOL / "out/screens":
        a.out = TOOL / "out/screens-draft"  # drafts never land where the upload tooling reads finals
    made, skipped = 0, []
    for store in a.stores:
        platform, W, H = STORES[store]
        locales = sorted({loc for f in data["frames"] for loc in f["captions"]})
        for locale in locales:
            if a.locales and locale not in a.locales:
                continue
            # the layout is decided by ALL captions of the locale, so every frame of the set matches
            caps = sorted((a.captures / platform / locale).glob("*.png"))
            aspect = (lambda im: im.size[1] / im.size[0])(Image.open(caps[0])) if caps else 2400 / 1080
            L = SetLayout(store, locale, [f["captions"][locale] for f in data["frames"] if locale in f["captions"]],
                          a.layout, subline=not a.no_subline, cap_aspect=aspect)
            print(f"{store}/{locale}: {L.describe()}")
            for n, f in enumerate(data["frames"], 1):
                if a.frames and f["id"] not in a.frames or locale not in f["captions"]:
                    continue
                if CAPTION_STORE[store] not in f.get("stores", ("apple", "play")):
                    continue  # the frame is not part of this store's set (Play takes at most 8)
                cap = a.captures / platform / locale / f"{f['id']}.png"
                if not cap.exists():
                    skipped.append(f"{store}/{locale}/{f['id']}")
                    continue
                if not (a.placeholder or a.draft):
                    check_capture_source(a.captures / platform)
                band = None if (a.placeholder or a.no_pixel_guard) else debug_toolbar_band(cap)
                if band:
                    raise SystemExit(f"{cap}: Symfony debug toolbar at y={band} - capture from a release build "
                                     f"against production or sandbox (README 'Captures')")
                name = f["id"] if f["id"][:2].isdigit() else f"{n:02d}-{f['id']}"  # ids carry the order already
                out = a.out / store / STORE_LOCALE[store][locale] / f"{name}.png"
                doc = frame_html(store, cap, f["captions"][locale], locale, a.theme, L, extras.get(f["id"], {}),
                                 a.placeholder, subline=not a.no_subline, draft=a.draft,
                                 members_mark=a.members_mark and bool(f.get("members_only")),
                                 extras_dir=a.extras.resolve().parent)
                render_html(doc, out, W, H, a.out / ".work" / store / locale)
                assert_store_png(out, W, H)
                made += 1
    print(f"{made} frames; {len(skipped)} skipped (no capture)" + (": " + ", ".join(skipped[:8]) + " ..." if skipped else ""))


if __name__ == "__main__":
    main()
