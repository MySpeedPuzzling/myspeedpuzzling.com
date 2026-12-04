#!/usr/bin/env python3
"""Launch / splash screen assets that match an app-icon candidate: the EXACT logo on a calm ground, light + dark,
no text.

    PY=tools/store-assets/.venv/bin/python
    $PY -B tools/store-assets/icon/build_splash.py --out ../store-lab/splash2            # every candidate
    $PY -B tools/store-assets/icon/build_splash.py --out ../store-lab/splash2 coral

Per candidate:
  ios/LaunchMark.imageset/        the logo at 1x/2x/3x (160 pt wide), light + dark appearance, Contents.json
  ios/LaunchBackground.colorset/  the ground colour, light + dark
      -> Info.plist UILaunchScreen: {UIColorName: LaunchBackground, UIImageName: LaunchMark,
                                     UIImageRespectsSafeAreaInsets: false}
  android/res/drawable{,-night}-<dpi>/splash_icon.png   Android 12+ SplashScreen icon WITHOUT an icon background:
      288 dp canvas, the logo inside the 192 dp circle the system crops to. androidx.core:core-splashscreen draws the
      same below Android 12 (minSdk 28).
  android/res/values{,-night}/splash_colors.xml        splash_background
  preview-light.png / preview-dark.png                 393 x 852 phone previews

Light grounds stay light (the splash hands over to a white web page - no colour flash). Dark: no glow, halo or
spotlight (Jan, 2026-12-02) - a mid-dark ground the navy outlines still separate from (>= 3:1), or a light plate.

    $PY -B tools/store-assets/icon/build_splash.py --install prism            # light only into the shells' resources
    $PY -B tools/store-assets/icon/build_splash.py --install prism --dark dusk
"""

from __future__ import annotations

import argparse
import json
import shutil
import subprocess
import sys
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))

from build_icons import LOGO, ROOT, Place, logo_extent_frac, svg_doc  # noqa: E402
from PIL import Image  # noqa: E402

NIGHT = "#161A3D"
DUSK = "#8C93B8"  # the prism hues at dusk: 3.65:1 against the logo navy
SPLASH = {  # candidate -> (light ground, default dark ground)
    "paper": ("#F7F8FC", DUSK),
    "coral": ("#FFF3F0", DUSK),
    "prism": ("#F6F1FB", DUSK),
    "navy": ("#F4F5FB", DUSK),
    "glass": ("#EEF1FB", DUSK),
    "dial": ("#FFFFFF", DUSK),
}
# Android's light ground when it differs from the candidate's (iOS keeps the candidate's): white like every Android
# surface of the app since #562 (MspTheme), Jan 2026-12-04 - the splash hands over to the white app without a tint
ANDROID_LIGHT = {"prism": "#FFFFFF"}
# Dark options, matching the icon's dark options: (ground colour, plate colour behind the logo or None)
DARK_OPTIONS = {
    "dusk": (DUSK, None),
    "dim": ("#C9C2D8", None),
    "plate": (NIGHT, "#EDE6F7"),  # Android: = windowSplashScreenIconBackgroundColor (240/160 dp icon spec)
}
IOS_PT = 160
AND_CANVAS_DP, AND_CIRCLE_DP = 288, 192
DENSITIES = {"mdpi": 1, "hdpi": 1.5, "xhdpi": 2, "xxhdpi": 3, "xxxhdpi": 4}


def logo_png(px, frac, plate, out: Path):
    """Square transparent image with the logo (optically centred); `plate` = a solid light disc behind it."""
    out.parent.mkdir(parents=True, exist_ok=True)
    shutil.copy(LOGO, out.parent / "logo.svg")
    P = Place(px, frac)
    body = f'<circle cx="{px / 2}" cy="{px / 2}" r="{px / 2}" fill="{plate}"/>' if plate else ""
    src = out.with_suffix(".svg")
    src.write_text(svg_doc(px, "", body + P.image()))
    subprocess.run(["rsvg-convert", "-w", str(px), "-h", str(px), src.name, "-o", out.name], check=True, cwd=out.parent)
    src.unlink()
    (out.parent / "logo.svg").unlink()


def rgb(h):
    h = h.lstrip("#")
    return [int(h[i:i + 2], 16) for i in (0, 2, 4)]


def build(cid, out: Path, dark_key: str | None = "dusk", include_dark=True):
    light, dark = SPLASH[cid]
    plate = None
    if dark_key:
        dark, plate = DARK_OPTIONS[dark_key]
    ios = out / "ios"
    imgs = []
    for scale in (1, 2, 3):
        px = IOS_PT * scale
        for suffix, is_dark in (("", False), ("-dark", True)) if include_dark else (("", False),):
            f = f"LaunchMark{suffix}@{scale}x.png"
            logo_png(px, 0.98 if not (is_dark and plate) else 0.72, plate if is_dark else None,
                     ios / "LaunchMark.imageset" / f)
            e = {"filename": f, "idiom": "universal", "scale": f"{scale}x"}
            if is_dark:
                e["appearances"] = [{"appearance": "luminosity", "value": "dark"}]
            imgs.append(e)
    (ios / "LaunchMark.imageset/Contents.json").write_text(
        json.dumps({"images": imgs, "info": {"author": "xcode", "version": 1}}, indent=2) + "\n")

    def colour(h):
        r, g, b = rgb(h)
        return {"color-space": "srgb", "components": {"red": f"0x{r:02X}", "green": f"0x{g:02X}",
                                                      "blue": f"0x{b:02X}", "alpha": "1.000"}}
    (ios / "LaunchBackground.colorset").mkdir(parents=True, exist_ok=True)
    (ios / "LaunchBackground.colorset/Contents.json").write_text(json.dumps({
        "colors": [{"idiom": "universal", "color": colour(light)}]
        + ([{"idiom": "universal", "appearances": [{"appearance": "luminosity", "value": "dark"}],
             "color": colour(dark)}] if include_dark else []),
        "info": {"author": "xcode", "version": 1}}, indent=2) + "\n")

    # Android: the logo's farthest point stays inside the 192 dp circle (with a little air)
    frac = (AND_CIRCLE_DP / 2 * 0.94 / AND_CANVAS_DP) / logo_extent_frac()
    res = out / "android/res"
    for d, f in DENSITIES.items():
        px = round(AND_CANVAS_DP * f)
        logo_png(px, frac, None, res / f"drawable-{d}/splash_icon.png")
        if include_dark:
            logo_png(px, frac * (0.80 if plate else 1), plate, res / f"drawable-night-{d}/splash_icon.png")
    android_light = ANDROID_LIGHT.get(cid, light)
    for q, bg in (("values", android_light), ("values-night", dark)) if include_dark else (("values", android_light),):
        (res / q).mkdir(parents=True, exist_ok=True)
        (res / q / "splash_colors.xml").write_text(
            '<?xml version="1.0" encoding="utf-8"?>\n<!-- Generated by tools/store-assets/icon/build_splash.py '
            f'({cid}) -->\n<resources>\n    <color name="splash_background">{bg}</color>\n</resources>\n')

    for name, bg, is_dark in (("light", light, False), ("dark", dark, True)) if include_dark else (
            ("light", light, False),):
        im = Image.new("RGB", (393, 852), tuple(rgb(bg)))
        mk = Image.open(ios / "LaunchMark.imageset" / f"LaunchMark{'-dark' if is_dark else ''}@1x.png").convert("RGBA")
        im.paste(mk, ((393 - IOS_PT) // 2, (852 - IOS_PT) // 2), mk)
        im.save(out / f"preview-{name}.png")


def install(cid, dark_key=None):
    """Copy the splash resources into the shells (light only unless dark_key). The theme/project wiring is a one-time
    patch (core-splashscreen, MspTheme.Starting, UILaunchScreen) - see tools/store-assets/README.md."""
    tmp = ROOT / "tools/store-assets/out/splash" / cid
    shutil.rmtree(tmp, ignore_errors=True)
    build(cid, tmp, dark_key, include_dark=bool(dark_key))
    cat = ROOT / "ios/MySpeedPuzzling/Assets.xcassets"
    for name in ("LaunchMark.imageset", "LaunchBackground.colorset"):
        shutil.rmtree(cat / name, ignore_errors=True)
        shutil.copytree(tmp / "ios" / name, cat / name)
    res = ROOT / "android/app/src/main/res"
    for d in (tmp / "android/res").iterdir():
        (res / d.name).mkdir(exist_ok=True)
        for f in d.iterdir():
            shutil.copy(f, res / d.name / f.name)
    print(f"installed splash {cid} (dark: {dark_key or 'none - pending'})")


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("ids", nargs="*")
    ap.add_argument("--out", type=Path, default=ROOT / "tools/store-assets/out/splash")
    ap.add_argument("--install", metavar="ID")
    ap.add_argument("--dark", choices=list(DARK_OPTIONS), help="dark option (lab default: all previews)")
    a = ap.parse_args()
    if a.install:
        install(a.install, a.dark)
        return
    for cid in a.ids or SPLASH:
        build(cid, a.out / cid, a.dark or "dusk")
        if cid == "prism" and not a.dark:  # previews of every dark option for the review page
            for key in DARK_OPTIONS:
                tmp = a.out / f"{cid}-dark-{key}"
                build(cid, tmp, key)
                shutil.copy(tmp / "preview-dark.png", a.out / cid / f"preview-dark-{key}.png")
                shutil.rmtree(tmp)
        print("splash", cid, "->", a.out / cid)


if __name__ == "__main__":
    main()
