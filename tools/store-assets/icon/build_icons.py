#!/usr/bin/env python3
"""App icon candidates for MySpeedPuzzling: the EXACT website logo (public/img/speedpuzzling-logo.svg, unchanged:
shapes, colours, gradient, navy outlines, speed dashes) on different grounds with different gloss treatments.

Owner rule (Jan, 2026-12-02): the logo is the key and must stay - no redrawing, simplifying or recolouring. The logo
SVG is embedded as an <image> (vector, rendered by librsvg) - only the ground and the gloss around/over it vary.

    PY=tools/store-assets/.venv/bin/python
    $PY -B tools/store-assets/icon/build_icons.py --out ../store-lab/icons2           # every candidate
    $PY -B tools/store-assets/icon/build_icons.py --out ../store-lab/icons2 coral     # one
    $PY -B tools/store-assets/icon/build_icons.py --install coral                      # the chosen one into the apps

Per candidate:
  ios-1024.png          App Store / asset catalog "Any": 1024, RGB, no alpha
  ios-dark-1024.png     iOS 18+ dark appearance: the same logo, only the ground darkened (opaque)
  ios-tinted-1024.png   iOS 18+ tinted appearance: the logo in grayscale on transparency. The system turns it into
                        luminance x the user's tint colour on its own dark ground - light fills carry the tint, the navy
                        outlines go near black.
  play-512.png          Google Play listing icon 512, 32-bit PNG, opaque, full-bleed (Play rounds the corners)
  android/ic_launcher_background.png  ground (+ ground-only gloss), 108 dp at xxxhdpi = 432 px
  android/ic_launcher_foreground.png  the logo (+ gloss on it), inside the 66 dp safe circle
  android/ic_launcher_monochrome.png  Android 13+ themed icon: the logo's own navy line art only (the one place a
                                      single-colour version is unavoidable)
  *.svg                 sources (they reference logo.svg / logo-outline.svg copied next to them)

The Santa hat (Jan, iOS 1.1.1 on 2026-12-16, Android on 2026-12-17): the same icon, the logo untouched but a little
smaller, a hat drawn over it.

    $PY -B tools/store-assets/icon/build_icons.py --install prism --ios-only --santa   # the hat on
    $PY -B tools/store-assets/icon/build_icons.py --install prism --ios-only --dark navy   # the normal icon back, with its dark one
    (--android-only instead of --ios-only: the Android launcher icon and the Play icon)

--install writes the iOS asset catalog (Any + Tinted, + Dark with --dark), the Android adaptive icon per density
(+ legacy ic_launcher/_round PNGs, mipmap-anydpi-v26 XML, roundIcon in the manifest) and the Play listing icon
android/fastlane/metadata/android/en-US/images/icon.png.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import shutil
import subprocess
import sys
from pathlib import Path

import numpy as np
from PIL import Image

sys.dont_write_bytecode = True

# STORE_ASSETS_ROOT: a scratch copy of the repo layout, to dry-run --install without touching the apps
ROOT = Path(os.environ.get("STORE_ASSETS_ROOT") or Path(__file__).resolve().parents[3])
LOGO = Path(__file__).resolve().parents[3] / "public/img/speedpuzzling-logo.svg"

NAVY = "#2C3679"
CORAL = "#FE696A"
LOGO_DARK = LOGO.with_name("speedpuzzling-logo-dark.svg")
LOGO_ASPECT = 6739.65 / 7624.51  # height / width of the logo's viewBox

# Optical centre of the logo, as a fraction of its box: the speed dashes make the left side long but light, so the
# visual centre is the alpha-weighted centroid (measured: x 0.552, y 0.514), not the bounding box centre.
OPT_CX, OPT_CY = 0.552, 0.505
# The stopwatch glass (dial face) inside the logo box: centre + radius as fractions of the logo width.
DIAL_CX, DIAL_CY, DIAL_R = 0.556, 0.508 * LOGO_ASPECT, 0.222


def logo_outline_svg(dst: Path):
    """The logo's navy line art only (class fil2), everything else invisible - for the monochrome layers."""
    s = LOGO.read_text()
    s = re.sub(r"(\.fil(?!2\b)\d+ \{)[^}]*\}", r"\1fill:none}", s)
    s = s.replace(".fil2 {fill:#2C3679;fill-rule:nonzero}", ".fil2 {fill:#000000;fill-rule:nonzero}")
    dst.write_text(s)


class Place:
    """Logo box on a square canvas of `size`: width = frac * size, optical centre on the canvas centre (+ dy)."""

    def __init__(self, size, frac, dy=0.0, cx=OPT_CX, cy=OPT_CY):
        self.size = size
        self.w = size * frac
        self.h = self.w * LOGO_ASPECT
        self.x = size / 2 - cx * self.w
        self.y = size / 2 - cy * self.h + dy * size

    def image(self, href="logo.svg", extra=""):
        return (f'<image href="{href}" x="{self.x:.2f}" y="{self.y:.2f}" width="{self.w:.2f}" height="{self.h:.2f}" '
                f'preserveAspectRatio="xMidYMid meet" {extra}/>')

    def dial(self):
        return self.x + DIAL_CX * self.w, self.y + DIAL_CY * self.w, DIAL_R * self.w


_ALPHA = None


def logo_extent_frac(cx=OPT_CX, cy=OPT_CY):
    """Farthest opaque logo pixel (its real silhouette, not the box) from (cx, cy) of the logo box, as a fraction of
    the logo width - for fitting the logo into a circle."""
    global _ALPHA
    if _ALPHA is None:
        png = subprocess.run(["rsvg-convert", "-w", "1000", str(LOGO)], capture_output=True, check=True).stdout
        from io import BytesIO
        _ALPHA = np.array(Image.open(BytesIO(png)).convert("RGBA"))[..., 3] > 20
    ys, xs = np.nonzero(_ALPHA)
    h = _ALPHA.shape[0]
    return float(np.hypot(xs - cx * 1000, ys - cy * h).max()) / 1000


# Android adaptive icon: the visible part is the centre 72 dp of the 108 dp layer, cut by the launcher's mask (circle,
# squircle, rounded square... - the circle is the tightest). Jan 2026-12-02: the logo looked too small inside the 66 dp
# guideline circle, so it is fitted by its real silhouette into a 34 dp radius (2 dp air inside the 36 dp circle mask;
# nothing is clipped, the outermost speed-dash tip is the closest point). Centred a little left of the optical centre,
# because in a circle the enclosing-circle centre (x 0.50) buys size and the dashes are light.
AND_CX, AND_CY, AND_R_DP = 0.51, 0.52, 34.0


def android_frac():
    return (AND_R_DP / 108) / logo_extent_frac(AND_CX, AND_CY)


# --------------------------------------------------------------------------------------------- gloss pieces (1024 space)

def top_sheen(opacity=0.55, cy=-120, rx=820, ry=640):
    """Soft top light: a big white radial glow sitting above the tile."""
    return (f'<radialGradient id="sheen" cx="0.5" cy="0.5" r="0.5"><stop offset="0" stop-color="#fff" '
            f'stop-opacity="{opacity}"/><stop offset="1" stop-color="#fff" stop-opacity="0"/></radialGradient>',
            f'<ellipse cx="512" cy="{cy}" rx="{rx}" ry="{ry}" fill="url(#sheen)"/>')


def halo(opacity=0.9, r=430, colour="#FFFFFF", cx=512, cy=512):
    return (f'<radialGradient id="halo" cx="0.5" cy="0.5" r="0.5"><stop offset="0" stop-color="{colour}" '
            f'stop-opacity="{opacity}"/><stop offset="0.6" stop-color="{colour}" stop-opacity="{opacity * 0.45:.3f}"/>'
            f'<stop offset="1" stop-color="{colour}" stop-opacity="0"/></radialGradient>',
            f'<circle cx="{cx}" cy="{cy}" r="{r}" fill="url(#halo)"/>')


def logo_shadow(P, opacity=0.22, dy=14, blur=16, colour=NAVY):
    """Soft drop shadow under the logo (the logo's own silhouette, blurred)."""
    k = P.size / 1024
    return (f'<filter id="shadow" x="-20%" y="-20%" width="140%" height="140%"><feColorMatrix type="matrix" '
            f'values="0 0 0 0 {int(colour[1:3], 16) / 255:.3f} 0 0 0 0 {int(colour[3:5], 16) / 255:.3f} 0 0 0 0 '
            f'{int(colour[5:7], 16) / 255:.3f} 0 0 0 {opacity} 0"/><feGaussianBlur stdDeviation="{blur * k:.1f}"/>'
            f'</filter>',
            f'<g transform="translate(0 {dy * k:.1f})">{P.image(extra='filter="url(#shadow)"')}</g>')


def specular_arc(opacity=0.55):
    """Liquid-glass style curved specular band across the upper tile (over everything)."""
    return ('<linearGradient id="spec" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fff" '
            f'stop-opacity="{opacity}"/><stop offset="1" stop-color="#fff" stop-opacity="0"/></linearGradient>'
            '<mask id="specm"><rect width="1024" height="1024" fill="#000"/>'
            '<ellipse cx="512" cy="-330" rx="900" ry="760" fill="#fff"/>'
            '<ellipse cx="560" cy="-420" rx="900" ry="760" fill="#000"/></mask>',
            '<rect width="1024" height="560" fill="url(#spec)" mask="url(#specm)"/>')


def inner_shadow(colour=NAVY, opacity=0.18):
    return (f'<filter id="ins" x="-10%" y="-10%" width="120%" height="120%"><feGaussianBlur stdDeviation="34"/></filter>',
            f'<rect x="-40" y="-40" width="1104" height="1104" fill="none" stroke="{colour}" stroke-opacity="{opacity}" '
            f'stroke-width="120" filter="url(#ins)"/>'
            f'<rect x="10" y="10" width="1004" height="1004" rx="200" fill="none" stroke="#fff" stroke-opacity=".55" '
            f'stroke-width="6"/>')


def dial_gloss(P):
    """Gloss on the stopwatch glass only: a curved highlight arc on the upper-left of the dial + a small spot."""
    cx, cy, r = P.dial()
    k = P.size / 1024
    defs = ('<linearGradient id="dg" x1="0" y1="0" x2="0.6" y2="1"><stop offset="0" stop-color="#fff" stop-opacity=".95"/>'
            '<stop offset="1" stop-color="#fff" stop-opacity="0"/></linearGradient>'
            f'<clipPath id="dialc"><circle cx="{cx:.1f}" cy="{cy:.1f}" r="{r * 0.97:.1f}"/></clipPath>'
            f'<mask id="arcm"><rect width="{P.size}" height="{P.size}" fill="#000"/>'
            f'<circle cx="{cx:.1f}" cy="{cy:.1f}" r="{r * 0.93:.1f}" fill="#fff"/>'
            f'<circle cx="{cx + r * 0.20:.1f}" cy="{cy + r * 0.24:.1f}" r="{r * 0.88:.1f}" fill="#000"/></mask>')
    body = (f'<g clip-path="url(#dialc)"><rect x="{cx - r:.1f}" y="{cy - r:.1f}" width="{2 * r:.1f}" height="{2 * r:.1f}" '
            f'fill="url(#dg)" mask="url(#arcm)"/>'
            f'<ellipse cx="{cx - r * 0.42:.1f}" cy="{cy - r * 0.52:.1f}" rx="{r * 0.13:.1f}" ry="{r * 0.075:.1f}" '
            f'transform="rotate(-38 {cx - r * 0.42:.1f} {cy - r * 0.52:.1f})" fill="#fff" opacity=".9"/></g>')
    return defs, body


def grad(gid, stops, x1=0, y1=0, x2=0, y2=1):
    s = "".join(f'<stop offset="{o}" stop-color="{c}"/>' for o, c in stops)
    return f'<linearGradient id="{gid}" x1="{x1}" y1="{y1}" x2="{x2}" y2="{y2}">{s}</linearGradient>'


DARK_GROUND = grad("dk", [(0, "#272C52"), (1, "#0E1024")])

# --------------------------------------------------------------------------------------------- candidates
# ground(P) -> (defs, svg) in 1024 space; under(P) / over(P) -> (defs, svg) in canvas space. frac = logo width / tile.

CANDIDATES = {
    "paper": dict(
        title="Paper", frac=0.84, bg_hex="#F7F8FC",
        ground=lambda: (grad("g", [(0, "#FFFFFF"), (1, "#ECEEF8")]) + top_sheen(0.9)[0],
                        '<rect width="1024" height="1024" fill="url(#g)"/>' + top_sheen(0.9)[1]),
        under=lambda P: logo_shadow(P, 0.16),
        over=lambda P: ("", ""),
    ),
    "coral": dict(
        title="Coral gloss", frac=0.84, bg_hex=CORAL,
        ground=lambda: (grad("g", [(0, "#FF8A7C"), (0.55, "#FE696A"), (1, "#F04E68")], 0.1, 0, 0.9, 1)
                        + top_sheen(0.45)[0] + halo(0.30, 420)[0],
                        '<rect width="1024" height="1024" fill="url(#g)"/>' + top_sheen(0.45)[1] + halo(0.30, 420)[1]),
        under=lambda P: logo_shadow(P, 0.28, colour="#7A1F35"),
        over=lambda P: ("", ""),
    ),
    "prism": dict(
        title="Prism tint", frac=0.84, bg_hex="#F3E6F6",
        ground=lambda: (grad("g", [(0, "#FFD3DC"), (0.5, "#D2F1F8"), (1, "#DCCBFF")], 0, 0, 1, 1) + top_sheen(0.75)[0],
                        '<rect width="1024" height="1024" fill="url(#g)"/>' + top_sheen(0.75)[1]),
        under=lambda P: logo_shadow(P, 0.18),
        over=lambda P: ("", ""),
        # Jan 2026-12-02: no glow / halo / spotlight in dark. Four answers; Jan picked "navy" on 2026-12-29
        dark_options={
            # d) the apps' own dark blue under the logo of the dark look: the same drawing over one pale edge (build_dark_logo.py)
            "navy": dict(logo="logo-dark.svg", ground=lambda: (
                grad("dg", [(0, "#232845"), (1, "#0B1020")]), '<rect width="1024" height="1024" fill="url(#dg)"/>')),
            # a) the same three hues, dusk-dark; each stop keeps >= ~3:1 against the logo navy (#2C3679)
            "dusk": dict(ground=lambda: (grad("dg", [(0, "#B47A90"), (0.5, "#6A9FAE"), (1, "#8A7AC0")], 0, 0, 1, 1),
                                         '<rect width="1024" height="1024" fill="url(#dg)"/>')),
            # b) the light tile itself, dimmed ~15 % (no sheen)
            "dim": dict(ground=lambda: (grad("dg", [(0, "#D9B3BB"), (0.5, "#B3CDD3"), (1, "#BBADD9")], 0, 0, 1, 1),
                                        '<rect width="1024" height="1024" fill="url(#dg)"/>')),
            # c) a dark tile with the light prism tile as an inset plate under the logo - a frame, not a glow
            "plate": dict(frac=0.70, ground=lambda: (
                grad("dg", [(0, "#232845"), (1, "#121429")]) + grad("pl", [(0, "#FFD3DC"), (0.5, "#D2F1F8"),
                                                                           (1, "#DCCBFF")], 0, 0, 1, 1),
                '<rect width="1024" height="1024" fill="url(#dg)"/>'
                '<rect x="102" y="102" width="820" height="820" rx="180" fill="url(#pl)"/>')),
        },
    ),
    "navy": dict(
        title="Navy gloss", frac=0.84, bg_hex=NAVY,
        ground=lambda: (grad("g", [(0, "#3B4696"), (1, "#161B45")]) + halo(0.9, 400, "#E9ECFF")[0] + top_sheen(0.30)[0],
                        '<rect width="1024" height="1024" fill="url(#g)"/>' + halo(0.9, 400, "#E9ECFF")[1]
                        + top_sheen(0.28)[1]),
        under=lambda P: ("", ""),
        over=lambda P: ("", ""),
    ),
    "glass": dict(
        title="Liquid glass", frac=0.78, bg_hex="#EEF1FB",
        ground=lambda: (grad("g", [(0, "#FDFDFF"), (0.6, "#E9EDFA"), (1, "#DCE2F6")]) + inner_shadow()[0],
                        '<rect width="1024" height="1024" fill="url(#g)"/>' + inner_shadow()[1]),
        under=lambda P: logo_shadow(P, 0.20, dy=18, blur=20),
        over=lambda P: specular_arc(0.6),
    ),
    "dial": dict(
        title="Dial glass", frac=0.84, bg_hex="#FFFFFF",
        ground=lambda: (grad("g", [(0, "#FFFFFF"), (1, "#F3F4FA")]), '<rect width="1024" height="1024" fill="url(#g)"/>'),
        under=lambda P: ("", ""),
        over=lambda P: dial_gloss(P),
    ),
}


# --------------------------------------------------------------------------------------------- Santa hat

HAT_STROKE = 22  # the logo's own outline width at frac 0.84 on a 1024 tile
HAT_DEFS = ('<linearGradient id="red" x1="0" y1="0" x2="0.5" y2="1"><stop offset="0" stop-color="#FF4B55"/>'
            '<stop offset="1" stop-color="#CF1533"/></linearGradient>')
# The logo and the hat together on the tile: smaller and lower, so the hat has room above the watch.
SANTA_PLACE = "translate(512 570) scale(0.9) translate(-512 -512)"


def santa_hat():
    """The hat in the 1024 space of the normal icon (frac 0.84). The fur follows the round watch case (centre 519, 518),
    and the bottom of the red part follows the fur: a straight one shows below it."""
    body = ("M 372 284 C 378 160 455 52 585 46 C 690 42 770 92 806 168 C 740 150 684 200 668 285 "
            "A 290 290 0 0 0 372 284 Z")
    fur, w = "M 383 278 A 290 290 0 0 1 655 278", 64
    px, py, pr = 812, 180, 40
    line = 'fill="none" stroke-linejoin="round" stroke-linecap="round"'
    return (f'<g transform="rotate(-4 519 518) translate(0 -16)">'
            f'<path d="{body}" {line} stroke="{NAVY}" stroke-width="{2 * HAT_STROKE}"/><path d="{body}" fill="url(#red)"/>'
            f'<path d="M 418 206 C 438 146 486 100 552 86" {line} stroke="#fff" stroke-opacity=".5" stroke-width="15"/>'
            f'<path d="M 707 197 C 694 162 664 138 626 126" {line} stroke="{NAVY}" stroke-width="{HAT_STROKE}"/>'
            f'<path d="{fur}" {line} stroke="{NAVY}" stroke-width="{w + 2 * HAT_STROKE}"/>'
            f'<path d="{fur}" {line} stroke="#BFC3E3" stroke-width="{w}"/>'
            f'<path d="{fur}" {line} stroke="#fff" stroke-width="{w * .68}" transform="translate(0 {-w * .16})"/>'
            f'<circle cx="{px}" cy="{py}" r="{pr + HAT_STROKE}" fill="{NAVY}"/>'
            f'<circle cx="{px}" cy="{py}" r="{pr}" fill="#BFC3E3"/>'
            f'<circle cx="{px - pr * .14}" cy="{py - pr * .14}" r="{pr * .8}" fill="#fff"/></g>')


def santa_tile(spec, tinted=False):
    """The 1024 iOS tile with the hat. tinted: logo and hat in grayscale on transparency, as the normal tinted icon."""
    P = Place(1024, 0.84)
    art = f'<g transform="{SANTA_PLACE}">{P.image()}{santa_hat()}</g>'
    if tinted:
        return svg_doc(1024, HAT_DEFS + '<filter id="gray"><feColorMatrix type="saturate" values="0"/></filter>',
                       f'<g filter="url(#gray)">{art}</g>')
    gd, gb = spec["ground"]()
    shadow = art.replace("<g ", '<g filter="url(#shadow)" ', 1)
    return svg_doc(1024, gd + logo_shadow(P, 0.18)[0] + HAT_DEFS,
                   f'{gb}<g transform="translate(0 14)">{shadow}</g>{art}')


def santa_android(spec, out: Path):
    """The Android layers with the hat. Logo and hat together are fitted by their real silhouette into the same 34 dp
    circle as the normal icon (AND_R_DP), so no launcher mask cuts the bobble."""
    A, P = 432, Place(1024, 0.84)
    hat = santa_hat()
    # silhouette on a canvas with room around: the art in 1024 space, moved by 256
    raster(svg_doc(1536, HAT_DEFS, f'<g transform="translate(256 256)">{P.image()}{hat}</g>'), 1536, out / "santa-fit.png")
    ys, xs = np.nonzero(np.array(Image.open(out / "santa-fit.png").convert("RGBA"))[..., 3] > 20)
    pts = np.stack([xs, ys], 1).astype(float) - 256
    c = (pts.min(0) + pts.max(0)) / 2
    for i in range(1, 20001):  # smallest enclosing circle (Badoiu-Clarkson)
        c += (pts[np.argmax(((pts - c) ** 2).sum(1))] - c) / (i + 1)
    r = float(np.sqrt(((pts - c) ** 2).sum(1).max()))
    k = AND_R_DP / 108 * A / r
    fit = f'translate({A / 2} {A / 2}) scale({k:.5f}) translate({-c[0]:.2f} {-c[1]:.2f})'
    shadow = logo_shadow(P, 0.18)[0]
    art = f"{P.image()}{hat}"
    raster(svg_doc(A, shadow + HAT_DEFS, f'<g transform="{fit}"><g transform="translate(0 14)"><g filter="url(#shadow)">'
                   f'{art}</g></g>{art}</g>'), A, out / "ic_launcher_foreground.png")
    # themed icon: the line art of the logo, the hat's navy lines over it, nothing of the logo showing through the hat
    raster(svg_doc(A, "", f'<g transform="{fit}">{P.image(href="logo-outline.svg")}</g>'), A, out / "santa-logo-line.png")
    raster(svg_doc(A, HAT_DEFS, f'<g transform="{fit}">{hat}</g>'), A, out / "santa-hat.png")
    line = np.array(Image.open(out / "santa-logo-line.png").convert("RGBA"))[..., 3] / 255
    px = np.array(Image.open(out / "santa-hat.png").convert("RGBA")).astype(float) / 255
    navy = np.array([int(NAVY[i:i + 2], 16) for i in (1, 3, 5)]) / 255
    ink = np.clip(1 - np.abs(px[..., :3] - navy).max(-1) / 0.45, 0, 1) * px[..., 3]
    mono = np.zeros((A, A, 4), np.uint8)
    mono[..., 3] = np.round(np.clip(line * (1 - px[..., 3]) + ink, 0, 1) * 255)
    Image.fromarray(mono).save(out / "ic_launcher_monochrome.png", optimize=True)
    return k * 0.84 * 1024 / A * 108


# --------------------------------------------------------------------------------------------- rendering

def svg_doc(size, defs, body):
    return (f'<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="{size}" '
            f'height="{size}" viewBox="0 0 {size} {size}"><defs>{defs}</defs>{body}</svg>')


def raster(svg: str, px: int, out: Path, flatten: str | None = None, rgba_opaque=False):
    out.parent.mkdir(parents=True, exist_ok=True)
    src = out.with_suffix(".svg")
    src.write_text(svg)
    subprocess.run(["rsvg-convert", "-w", str(px), "-h", str(px), str(src), "-o", str(out)], check=True,
                   cwd=src.parent)
    if flatten:
        im = Image.open(out).convert("RGBA")
        bg = Image.new("RGBA", im.size, flatten)
        bg.alpha_composite(im)
        (bg if rgba_opaque else bg.convert("RGB")).save(out, optimize=True)


def tile(spec, size, dark=False, parts=("ground", "under", "logo", "over"), dy=0.0, frac=None, centre=None):
    """Compose a tile. Ground pieces are drawn in 1024 space and scaled to `size`. dark=True: the generic dark ground;
    dark="<key>": one of the candidate's dark_options (ground + logo size), no glow."""
    opt = spec.get("dark_options", {}).get(dark) if isinstance(dark, str) else None
    if opt:
        frac = frac or opt.get("frac")
    P = Place(size, frac or spec["frac"], dy, *(centre or (OPT_CX, OPT_CY)))
    defs, body = [], []
    k = size / 1024
    if "ground" in parts:
        if opt:
            gd, gb = opt["ground"]()
        elif dark:
            gd, gb = (DARK_GROUND + halo(0.85, 470, "#E9ECFF")[0],
                      '<rect width="1024" height="1024" fill="url(#dk)"/>' + halo(0.85, 470, "#E9ECFF")[1])
        else:
            gd, gb = spec["ground"]()
        defs.append(gd)
        body.append(f'<g transform="scale({k})">{gb}</g>')
    if "under" in parts and not dark:
        d, b = spec["under"](P)
        defs.append(d)
        body.append(b)
    if "logo" in parts:
        body.append(P.image(href=opt["logo"]) if opt and "logo" in opt else P.image())
    if "over" in parts:
        d, b = spec["over"](P)
        defs.append(d)
        # tile-wide gloss pieces are drawn in 1024 space
        body.append(b if b.startswith("<g clip-path") else f'<g transform="scale({k})">{b}</g>')
    return svg_doc(size, "".join(defs), "".join(body))


def build(cid: str, out: Path):
    spec = CANDIDATES[cid]
    out.mkdir(parents=True, exist_ok=True)
    shutil.copy(LOGO, out / "logo.svg")
    shutil.copy(LOGO_DARK, out / "logo-dark.svg")
    logo_outline_svg(out / "logo-outline.svg")

    raster(tile(spec, 1024), 1024, out / "ios-1024.png", flatten=spec["bg_hex"])
    raster(tile(spec, 1024), 512, out / "play-512.png", flatten=spec["bg_hex"], rgba_opaque=True)
    raster(tile(spec, 1024, dark=True), 1024, out / "ios-dark-1024.png", flatten="#0E1024")
    for key in spec.get("dark_options", {}):
        raster(tile(spec, 1024, dark=key), 1024, out / f"ios-dark-{key}-1024.png", flatten="#0E1024")
    # tinted: the logo in grayscale on transparency (system applies luminance x tint on its dark ground)
    P = Place(1024, spec["frac"])
    raster(svg_doc(1024, '<filter id="gray"><feColorMatrix type="saturate" values="0"/></filter>',
                   P.image(extra='filter="url(#gray)"')), 1024, out / "ios-tinted-1024.png")

    # Android: the logo's real silhouette inside a 34 dp radius (see AND_R_DP)
    A = 432
    frac_a = android_frac()
    and_dir = out / "android"
    and_dir.mkdir(exist_ok=True)
    # before the layers are drawn: rsvg-convert leaves out an <image> whose file is missing, without an error
    shutil.copy(out / "logo.svg", and_dir / "logo.svg")
    shutil.copy(out / "logo-outline.svg", and_dir / "logo-outline.svg")
    raster(tile(spec, A, parts=("ground",)), A, and_dir / "ic_launcher_background.png")
    raster(tile(spec, A, parts=("under", "logo", "over"), frac=frac_a, centre=(AND_CX, AND_CY)), A,
           and_dir / "ic_launcher_foreground.png")
    Pm = Place(A, frac_a, 0.0, AND_CX, AND_CY)
    raster(svg_doc(A, "", Pm.image(href="logo-outline.svg")), A, and_dir / "ic_launcher_monochrome.png")
    return frac_a


def check(out: Path):
    for name, size, mode in [("ios-1024.png", 1024, "RGB"), ("play-512.png", 512, "RGBA"),
                             ("ios-dark-1024.png", 1024, "RGB"), ("android/ic_launcher_foreground.png", 432, "RGBA")]:
        im = Image.open(out / name)
        assert im.size == (size, size), (name, im.size)
        assert im.mode == mode, (name, im.mode)
    assert Image.open(out / "play-512.png").getextrema()[3][0] == 255, "play icon must be opaque"
    for layer in ("foreground", "monochrome"):
        alpha = Image.open(out / f"android/ic_launcher_{layer}.png").convert("RGBA").getchannel("A")
        assert alpha.getextrema()[1] == 255, f"the Android {layer} layer has no logo"


# --------------------------------------------------------------------------------------------- install

DENSITIES = {"mdpi": 1, "hdpi": 1.5, "xhdpi": 2, "xxhdpi": 3, "xxxhdpi": 4}
ADAPTIVE_XML = """<?xml version="1.0" encoding="utf-8"?>
<!-- Generated by tools/store-assets/icon/build_icons.py ({cid}) - do not edit by hand. -->
<adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">
    <background android:drawable="@mipmap/ic_launcher_background" />
    <foreground android:drawable="@mipmap/ic_launcher_foreground" />
    <monochrome android:drawable="@mipmap/ic_launcher_monochrome" />
</adaptive-icon>
"""


PLAY_ICON = ROOT / "android/fastlane/metadata/android/en-US/images/icon.png"


def install(cid: str, dark: str | None = None, ios_only=False, santa=False, android_only=False):
    """ios_only: leave the Android app and the Play icon alone. android_only: leave the iPhone app alone. santa: with the
    hat.
    dark: None = no dark appearance in the asset catalog (iOS then shows the light icon in dark mode),
    "default" = the generic dark ground, or a key of the candidate's dark_options."""
    tmp = ROOT / "tools/store-assets/out/icon" / cid
    build(cid, tmp)
    check(tmp)
    if santa:
        raster(santa_tile(CANDIDATES[cid]), 1024, tmp / "ios-1024.png", flatten=CANDIDATES[cid]["bg_hex"])
        raster(santa_tile(CANDIDATES[cid], tinted=True), 1024, tmp / "ios-tinted-1024.png")
        raster(santa_tile(CANDIDATES[cid]), 512, tmp / "play-512.png", flatten=CANDIDATES[cid]["bg_hex"], rgba_opaque=True)
        print(f"Android: logo under the hat {santa_android(CANDIDATES[cid], tmp / 'android'):.1f} dp wide")
        check(tmp)
    if not android_only:
        install_ios(tmp, dark)
    if ios_only:
        print(f"installed {cid}{' with the Santa hat' if santa else ''}: iOS asset catalog only")
        return
    install_android(cid, tmp)
    print(f"installed {cid}{' with the Santa hat' if santa else ''} (dark: {dark or 'none'}): "
          f"{'' if android_only else 'iOS asset catalog, '}Android mipmaps, Play icon -> {PLAY_ICON}")


def install_ios(tmp: Path, dark: str | None):
    cat = ROOT / "ios/MySpeedPuzzling/Assets.xcassets/AppIcon.appiconset"
    cat.mkdir(parents=True, exist_ok=True)
    shutil.copy(tmp / "ios-1024.png", cat / "AppIcon.png")
    shutil.copy(tmp / "ios-tinted-1024.png", cat / "AppIcon-tinted.png")
    img = lambda f, app=None: {"filename": f, "idiom": "universal", "platform": "ios", "size": "1024x1024",
                               **({"appearances": [{"appearance": "luminosity", "value": app}]} if app else {})}
    images = [img("AppIcon.png")]
    if dark:
        shutil.copy(tmp / ("ios-dark-1024.png" if dark == "default" else f"ios-dark-{dark}-1024.png"),
                    cat / "AppIcon-dark.png")
        images.append(img("AppIcon-dark.png", "dark"))
    else:
        (cat / "AppIcon-dark.png").unlink(missing_ok=True)
    images.append(img("AppIcon-tinted.png", "tinted"))
    (cat / "Contents.json").write_text(json.dumps({"images": images, "info": {"author": "xcode", "version": 1}},
                                                  indent=2) + "\n")


def install_android(cid: str, tmp: Path):
    res = ROOT / "android/app/src/main/res"
    for d, f in DENSITIES.items():
        px = round(108 * f)
        mip = res / f"mipmap-{d}"
        mip.mkdir(parents=True, exist_ok=True)
        for layer in ("background", "foreground", "monochrome"):
            Image.open(tmp / f"android/ic_launcher_{layer}.png").resize((px, px), Image.LANCZOS).save(
                mip / f"ic_launcher_{layer}.png", optimize=True)
        legacy, crop, off = round(48 * f), round(72 * f), round(18 * f)
        bg = Image.open(mip / "ic_launcher_background.png").convert("RGBA")
        bg.alpha_composite(Image.open(mip / "ic_launcher_foreground.png").convert("RGBA"))
        sq = bg.crop((off, off, off + crop, off + crop)).resize((legacy, legacy), Image.LANCZOS)
        sq.convert("RGB").save(mip / "ic_launcher.png", optimize=True)
        m = Image.new("L", (legacy * 4, legacy * 4), 0)
        from PIL import ImageDraw
        ImageDraw.Draw(m).ellipse((0, 0, legacy * 4 - 1, legacy * 4 - 1), fill=255)
        rnd = sq.copy()
        rnd.putalpha(m.resize((legacy, legacy), Image.LANCZOS))
        rnd.save(mip / "ic_launcher_round.png", optimize=True)
    anydpi = res / "mipmap-anydpi-v26"
    anydpi.mkdir(exist_ok=True)
    for name in ("ic_launcher.xml", "ic_launcher_round.xml"):
        (anydpi / name).write_text(ADAPTIVE_XML.format(cid=cid))
    manifest = ROOT / "android/app/src/main/AndroidManifest.xml"
    if manifest.exists():
        manifest.write_text(manifest.read_text().replace('android:roundIcon="@mipmap/ic_launcher"',
                                                         'android:roundIcon="@mipmap/ic_launcher_round"'))
    PLAY_ICON.parent.mkdir(parents=True, exist_ok=True)
    shutil.copy(tmp / "play-512.png", PLAY_ICON)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("ids", nargs="*", help="candidate ids (default: all)")
    ap.add_argument("--out", type=Path, help="lab folder for candidates")
    ap.add_argument("--install", metavar="ID", help="write this candidate into the iOS/Android projects")
    ap.add_argument("--dark", help="with --install: dark appearance (default | a dark_options key); none if omitted")
    ap.add_argument("--ios-only", action="store_true", help="with --install: only the iOS asset catalog")
    ap.add_argument("--android-only", action="store_true", help="with --install: only the Android icon and the Play icon")
    ap.add_argument("--santa", action="store_true",
                    help="with --install and --ios-only or --android-only: the Christmas icon with the hat")
    a = ap.parse_args()
    if a.ios_only and a.android_only:
        ap.error("--ios-only and --android-only exclude each other")
    if a.santa and not (a.install and (a.ios_only or a.android_only) and not a.dark):
        ap.error("--santa needs --install and --ios-only or --android-only, and has no dark appearance")
    if a.install:
        install(a.install, a.dark, a.ios_only, a.santa, a.android_only)
        return
    out = a.out or ROOT / "tools/store-assets/out/icon"
    for cid in a.ids or CANDIDATES:
        fa = build(cid, out / cid)
        check(out / cid)
        print(f"built {cid} -> {out / cid} (android logo width {fa * 108:.1f} dp)")


if __name__ == "__main__":
    main()
