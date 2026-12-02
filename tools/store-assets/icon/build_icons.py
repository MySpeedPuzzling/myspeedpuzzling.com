#!/usr/bin/env python3
"""App icon candidates for MySpeedPuzzling (iOS + Android + Play) - deterministic SVG, rasterised with rsvg-convert.

    PY=tools/store-assets/.venv/bin/python
    $PY -B tools/store-assets/icon/build_icons.py --out ../store-lab/icons           # every candidate into a lab folder
    $PY -B tools/store-assets/icon/build_icons.py --out ../store-lab/icons coral     # one candidate
    $PY -B tools/store-assets/icon/build_icons.py --install coral                    # write the chosen one into the apps

Per candidate it writes:
  ios-1024.png          App Store / asset catalog "Any" icon, 1024x1024, no alpha (App Store Connect rejects alpha)
  ios-dark-1024.png     iOS 18+ dark appearance: the mark on transparency (the system supplies the dark backdrop)
  ios-tinted-1024.png   iOS 18+ tinted appearance: a grayscale glyph on transparency
  play-512.png          Google Play listing icon, 512x512 32-bit PNG (opaque), full-bleed (Play rounds the corners)
  android/ic_launcher_{background,foreground,monochrome}.png   adaptive icon layers, 108 dp at xxxhdpi (432 px);
                        the mark fits the 66 dp safe circle, monochrome = Android 13+ themed icon
  *.svg                 the sources

--install writes ios/MySpeedPuzzling/Assets.xcassets/AppIcon.appiconset (+ Contents.json with dark/tinted),
android/app/src/main/res/mipmap-*/ (layers per density + a legacy ic_launcher.png), mipmap-anydpi-v26/*.xml, and
points android:roundIcon at @mipmap/ic_launcher_round. The Play icon goes to tools/store-assets/out/.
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

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))

from mark import Mark, PieceWatch, extent_radius, path_d  # noqa: E402
from shapely.ops import unary_union  # noqa: E402

# STORE_ASSETS_ROOT: a scratch copy of the repo layout, to dry-run --install without touching the apps
ROOT = Path(os.environ.get("STORE_ASSETS_ROOT") or Path(__file__).resolve().parents[3])

NAVY = "#2C3679"
CORAL = "#FE696A"

# The logo's prism: coral-pink -> sky/teal -> violet (public/img/speedpuzzling-logo.svg)
PRISM_STOPS = [(0.0, "#FF6B86"), (0.48, "#62B8F0"), (1.0, "#7A45E6")]


def grad(gid, stops, x1=0, y1=0, x2=1, y2=1):
    s = "".join(f'<stop offset="{o}" stop-color="{c}"/>' for o, c in stops)
    return f'<linearGradient id="{gid}" x1="{x1}" y1="{y1}" x2="{x2}" y2="{y2}">{s}</linearGradient>'


class Placement:
    """Maps mark units onto a square canvas: the mark's bbox centre -> canvas centre, extent radius -> radius_px."""

    def __init__(self, geom_units, canvas, radius_px, outline_units=0.0):
        minx, miny, maxx, maxy = geom_units.bounds
        self.c = ((minx + maxx) / 2, (miny + maxy) / 2)
        r_units = extent_radius(geom_units, self.c) + outline_units / 2
        self.k = radius_px / r_units
        self.canvas = canvas

    def __call__(self, x, y):
        return (self.canvas / 2 + (x - self.c[0]) * self.k, self.canvas / 2 + (y - self.c[1]) * self.k)

    def len(self, units):
        return units * self.k


# --------------------------------------------------------------------------------------------- candidates
# Each candidate: background SVG (full square), mark SVG (given placement), dark-appearance mark, mono glyph.

def _parts(m):
    sil = m.silhouette()
    face = m.face()
    ink = unary_union([m.hands(), m.hub(), m.tick_marks()])
    return sil, face, ink


def mono_glyph(m, tx, colour="#FFFFFF"):
    """Silhouette with the dial cut out and the hands/ticks kept: reads as one shape in a single colour."""
    sil, face, ink = _parts(m)
    ring = sil.difference(face.buffer(-0.0))
    glyph = unary_union([ring, ink.intersection(face)])
    extra = ""
    if isinstance(m, PieceWatch):
        glyph = glyph.difference(m.crown_lines())
    return f'<path d="{path_d(glyph, tx)}" fill="{colour}" fill-rule="evenodd"/>{extra}'


def outlined_mark(m, P, case_fill, face_fill, ink=NAVY, outline=NAVY, ow=0.11, crown_lines=True):
    sil, face, inkg = _parts(m)
    sw = P.len(ow)
    d = path_d(sil, P)
    out = [f'<path d="{d}" fill="none" stroke="{outline}" stroke-width="{sw:.2f}" stroke-linejoin="round"/>']
    out += [f'<path d="{d}" fill="{f}"/>' for f in fill_layers(case_fill)]
    out += [
        f'<path d="{path_d(face, P)}" fill="{face_fill}" stroke="{outline}" stroke-width="{min(sw, P.len(0.11)):.2f}"/>',
        f'<path d="{path_d(inkg.intersection(face), P)}" fill="{ink}"/>',
    ]
    if isinstance(m, PieceWatch) and crown_lines:
        out.append(f'<path d="{path_d(m.crown_lines(), P)}" fill="{ink}"/>')
    return "".join(out)


def flat_mark(m, P, case_fill, face_fill, ink, ring=None, ring_w=0.09):
    sil, face, inkg = _parts(m)
    d = path_d(sil, P)
    out = [f'<path d="{d}" fill="{f}"/>' for f in fill_layers(case_fill)]
    if ring:
        out.append(f'<path d="{path_d(face.buffer(ring_w), P)}" fill="{ring}"/>')
    out.append(f'<path d="{path_d(face, P)}" fill="{face_fill}"/>')
    out.append(f'<path d="{path_d(inkg.intersection(face), P)}" fill="{ink}"/>')
    if isinstance(m, PieceWatch):
        out.append(f'<path d="{path_d(m.crown_lines(), P)}" fill="{ink}"/>')
    return "".join(out)


FACE_GRAD = grad("face", [(0, "#FFFFFF"), (1, "#E4EEFF")], 0.2, 0, 0.8, 1)
PRISM = grad("prism", PRISM_STOPS, 0, 0.1, 1, 0.9)
# The logo's case is not one linear ramp: coral-pink on the left, aqua/sky on the right, violet pooling at the bottom.
# Two layers reproduce it without the grey midpoint a single pink->violet ramp gives.
PRISM2 = (grad("p2a", [(0, "#FF6B8A"), (0.5, "#FF8BA0"), (1, "#4FC3E8")], 0, 0, 1, 0)
          + '<linearGradient id="p2b" x1="0" y1="0" x2="0" y2="1"><stop offset="0.35" stop-color="#7A45E6" '
          'stop-opacity="0"/><stop offset="1" stop-color="#7A45E6" stop-opacity="0.95"/></linearGradient>')


def fill_layers(fill):
    """'PRISM2' -> two stacked fills, anything else -> itself."""
    return ["url(#p2a)", "url(#p2b)"] if fill == "PRISM2" else [fill]


CANDIDATES = {
    # A - closest to the website logo: navy outlines, prism case, white face, on near-white.
    "classic": dict(
        title="Classic",
        mark=lambda: Mark(pushers=True, ticks=4),
        outline=0.17,
        radius=0.405,
        defs=PRISM2 + FACE_GRAD + grad("bg", [(0, "#FFFFFF"), (1, "#EEF0FA")], 0, 0, 0, 1),
        bg='<rect width="1" height="1" fill="url(#bg)"/>',
        bg_hex="#F6F7FC",
        draw=lambda m, P: outlined_mark(m, P, "PRISM2", "url(#face)", ow=0.17),
        dark=lambda m, P: outlined_mark(m, P, "PRISM2", "url(#face)", outline="#151A3F", ow=0.17),
    ),
    # B - brand coral field, white watch-piece, navy hands: the strongest colour on a home screen.
    "coral": dict(
        title="Coral",
        mark=lambda: Mark(pushers=True, ticks=4),
        outline=0.0,
        radius=0.40,
        defs=grad("bg", [(0, "#FF8576"), (1, "#F2506A")], 0.15, 0, 0.85, 1),
        bg='<rect width="1" height="1" fill="url(#bg)"/>',
        bg_hex=CORAL,
        draw=lambda m, P: flat_mark(m, P, "#FFFFFF", "#FFFFFF", NAVY, ring=NAVY),
        dark=lambda m, P: flat_mark(m, P, CORAL, "#FFFFFF", NAVY, ring="#FFD3D0"),
    ),
    # C - navy night: the logo's prism glowing on the logo's navy; calm on dark home screens.
    "night": dict(
        title="Night",
        mark=lambda: Mark(pushers=True, ticks=4),
        outline=0.0,
        radius=0.40,
        defs=PRISM2 + FACE_GRAD + grad("bg", [(0, "#3A4596"), (1, "#1B2152")], 0, 0, 0, 1),
        bg='<rect width="1" height="1" fill="url(#bg)"/>',
        bg_hex=NAVY,
        draw=lambda m, P: flat_mark(m, P, "PRISM2", "url(#face)", NAVY, ring="#FFFFFF", ring_w=0.07),
        dark=lambda m, P: flat_mark(m, P, "PRISM2", "url(#face)", NAVY, ring="#FFFFFF", ring_w=0.07),
    ),
    # D - prism field with a white glyph (dial cut out): modern one-colour glyph, maximum silhouette.
    "prism": dict(
        title="Prism glyph",
        mark=lambda: Mark(pushers=True, ticks=4),
        outline=0.0,
        radius=0.40,
        defs=grad("bg", PRISM_STOPS, 0, 0, 1, 1),
        bg='<rect width="1" height="1" fill="url(#bg)"/>',
        bg_hex="#8C7BEA",
        draw=lambda m, P: mono_glyph(m, P),
        dark=lambda m, P: flat_mark(m, P, "PRISM2", "#FFFFFF", NAVY),
        dark_defs=PRISM2,
    ),
    # E - a real jigsaw piece first (socket left, knobs right/bottom, the top knob is the crown), coral on light.
    "piece": dict(
        title="Piece-watch",
        mark=lambda: PieceWatch(),
        outline=0.11,
        radius=0.39,
        defs=FACE_GRAD + grad("bg", [(0, "#FFF6F3"), (1, "#FFE3DE")], 0, 0, 0, 1)
        + grad("pc", [(0, "#FF8576"), (1, "#F04F69")], 0.2, 0, 0.8, 1),
        bg='<rect width="1" height="1" fill="url(#bg)"/>',
        bg_hex="#FFF0EC",
        draw=lambda m, P: outlined_mark(m, P, "url(#pc)", "url(#face)"),
        dark=lambda m, P: flat_mark(m, P, "url(#pc)", "#FFFFFF", NAVY),
    ),
    # F - piece-watch reversed: white piece on the coral field.
    "piece-coral": dict(
        title="Piece-watch on coral",
        mark=lambda: PieceWatch(),
        outline=0.0,
        radius=0.39,
        defs=grad("bg", [(0, "#FF8576"), (1, "#F2506A")], 0.15, 0, 0.85, 1)
        + grad("pc", [(0, "#FF8576"), (1, "#F04F69")], 0.2, 0, 0.8, 1),
        bg='<rect width="1" height="1" fill="url(#bg)"/>',
        bg_hex=CORAL,
        draw=lambda m, P: flat_mark(m, P, "#FFFFFF", "#FFFFFF", NAVY, ring=NAVY),
        dark=lambda m, P: flat_mark(m, P, "url(#pc)", "#FFFFFF", NAVY),
    ),
}


# --------------------------------------------------------------------------------------------- rendering

def svg_doc(size, defs, body, bg=None):
    bg_svg = f'<g transform="scale({size})">{bg}</g>' if bg else ""
    return (f'<svg xmlns="http://www.w3.org/2000/svg" width="{size}" height="{size}" viewBox="0 0 {size} {size}">'
            f'<defs>{defs}</defs>{bg_svg}{body}</svg>')


def raster(svg: str, px: int, out: Path, opaque_bg: str | None = None):
    out.parent.mkdir(parents=True, exist_ok=True)
    svg_path = out.with_suffix(".svg")
    svg_path.write_text(svg)
    subprocess.run(["rsvg-convert", "-w", str(px), "-h", str(px), str(svg_path), "-o", str(out)], check=True)
    if opaque_bg:
        # App Store Connect refuses an icon with an alpha channel: flatten and drop it.
        subprocess.run(["magick", str(out), "-background", opaque_bg, "-alpha", "remove", "-alpha", "off",
                        "-define", "png:color-type=2", str(out)], check=True)


def build(cid: str, out: Path) -> dict:
    spec = CANDIDATES[cid]
    m = spec["mark"]()
    geom = m.silhouette()
    ow = spec["outline"]
    out.mkdir(parents=True, exist_ok=True)
    files = {}

    # iOS 1024 (Any appearance) + Play 512 share the art
    S = 1024
    P = Placement(geom, S, S * spec["radius"], ow)
    art = svg_doc(S, spec["defs"], spec["draw"](m, P), spec["bg"])
    raster(art, 1024, out / "ios-1024.png", opaque_bg=spec["bg_hex"])
    raster(art, 512, out / "play-512.png", opaque_bg=spec["bg_hex"])
    # Play asks for a 32-bit PNG: keep it fully opaque but with an alpha channel
    subprocess.run(["magick", str(out / "play-512.png"), "-alpha", "opaque", "-define", "png:color-type=6",
                    str(out / "play-512.png")], check=True)
    files["ios"] = "ios-1024.png"

    # iOS 18+ dark + tinted (transparent; system supplies the backdrop / tint)
    dark_defs = spec["defs"] + spec.get("dark_defs", "")
    raster(svg_doc(S, dark_defs, spec["dark"](m, P)), 1024, out / "ios-dark-1024.png")
    raster(svg_doc(S, "", mono_glyph(m, P, "#E6E6E6")), 1024, out / "ios-tinted-1024.png")

    # Android adaptive layers: 108 dp canvas, the visible part is the centre 72 dp, the mask-proof safe circle 66 dp
    A = 432
    PA = Placement(geom, A, A * 27 / 108, ow)  # inside the 66 dp safe circle with air (33 dp would touch the mask)
    and_dir = out / "android"
    raster(svg_doc(A, spec["defs"], "", spec["bg"]), A, and_dir / "ic_launcher_background.png")
    raster(svg_doc(A, spec["defs"], spec["draw"](m, PA)), A, and_dir / "ic_launcher_foreground.png")
    raster(svg_doc(A, "", mono_glyph(m, PA, "#000000")), A, and_dir / "ic_launcher_monochrome.png")
    return files


def check(out: Path):
    """Assert sizes + alpha rules with ImageMagick."""
    def ident(p):
        r = subprocess.run(["magick", "identify", "-format", "%w %h %[channels]", str(p)], capture_output=True,
                           text=True, check=True).stdout.split()
        return int(r[0]), int(r[1]), r[2]
    for name, size, alpha in [("ios-1024.png", 1024, False), ("play-512.png", 512, True),
                              ("ios-dark-1024.png", 1024, True), ("android/ic_launcher_foreground.png", 432, True)]:
        w, h, ch = ident(out / name)
        assert (w, h) == (size, size), (name, w, h)
        assert ("a" in ch) == alpha, (name, ch)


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


def install(cid: str):
    spec = CANDIDATES[cid]
    tmp = ROOT / "tools/store-assets/out/icon" / cid
    build(cid, tmp)
    check(tmp)

    # iOS asset catalog: Any + Dark + Tinted (iOS 18+; older iOS uses Any)
    cat = ROOT / "ios/MySpeedPuzzling/Assets.xcassets/AppIcon.appiconset"
    shutil.copy(tmp / "ios-1024.png", cat / "AppIcon.png")
    shutil.copy(tmp / "ios-dark-1024.png", cat / "AppIcon-dark.png")
    shutil.copy(tmp / "ios-tinted-1024.png", cat / "AppIcon-tinted.png")
    img = lambda f, app=None: {"filename": f, "idiom": "universal", "platform": "ios", "size": "1024x1024",
                               **({"appearances": [{"appearance": "luminosity", "value": app}]} if app else {})}
    (cat / "Contents.json").write_text(json.dumps({"images": [img("AppIcon.png"), img("AppIcon-dark.png", "dark"),
                                                              img("AppIcon-tinted.png", "tinted")],
                                                   "info": {"author": "xcode", "version": 1}}, indent=2) + "\n")

    # Android: layers per density + legacy square/round fallbacks, adaptive XML
    res = ROOT / "android/app/src/main/res"
    for d, f in DENSITIES.items():
        px = round(108 * f)
        mip = res / f"mipmap-{d}"
        mip.mkdir(exist_ok=True)
        for layer in ("background", "foreground", "monochrome"):
            subprocess.run(["magick", str(tmp / f"android/ic_launcher_{layer}.png"), "-filter", "Lanczos",
                            "-resize", f"{px}x{px}", str(mip / f"ic_launcher_{layer}.png")], check=True)
        legacy = round(48 * f)
        # legacy icon (pre-26 launchers, some third-party launchers): the 72 dp centre of the layers
        crop = round(72 * f)
        off = round(18 * f)
        subprocess.run(["magick", str(mip / "ic_launcher_background.png"), str(mip / "ic_launcher_foreground.png"),
                        "-composite", "-crop", f"{crop}x{crop}+{off}+{off}", "+repage", "-resize",
                        f"{legacy}x{legacy}", str(mip / "ic_launcher.png")], check=True)
        subprocess.run(["magick", str(mip / "ic_launcher.png"), "(", "+clone", "-alpha", "transparent", "-fill",
                        "white", "-draw", f"circle {legacy/2},{legacy/2} {legacy/2},0", ")", "-compose",
                        "DstIn", "-composite", str(mip / "ic_launcher_round.png")], check=True)
    anydpi = res / "mipmap-anydpi-v26"
    anydpi.mkdir(exist_ok=True)
    for name in ("ic_launcher.xml", "ic_launcher_round.xml"):
        (anydpi / name).write_text(ADAPTIVE_XML.format(cid=cid))
    manifest = ROOT / "android/app/src/main/AndroidManifest.xml"
    text = manifest.read_text()
    text = re.sub(r'android:roundIcon="@mipmap/ic_launcher"', 'android:roundIcon="@mipmap/ic_launcher_round"', text)
    manifest.write_text(text)

    out = ROOT / "tools/store-assets/out"
    out.mkdir(parents=True, exist_ok=True)
    shutil.copy(tmp / "play-512.png", out / "play-icon-512.png")
    print(f"installed {cid}: iOS asset catalog, Android mipmaps, Play icon -> {out / 'play-icon-512.png'}")


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("ids", nargs="*", help="candidate ids (default: all)")
    ap.add_argument("--out", type=Path, help="lab folder for candidates")
    ap.add_argument("--install", metavar="ID", help="write this candidate into the iOS/Android projects")
    a = ap.parse_args()
    if a.install:
        install(a.install)
        return
    out = a.out or ROOT / "tools/store-assets/out/icon"
    for cid in a.ids or CANDIDATES:
        build(cid, out / cid)
        check(out / cid)
        print("built", cid, "->", out / cid)


if __name__ == "__main__":
    main()
