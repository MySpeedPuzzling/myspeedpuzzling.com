#!/usr/bin/env python3
"""Launch / splash screen assets that match an app-icon candidate (build_icons.py) - light + dark, no text.

    PY=tools/store-assets/.venv/bin/python
    $PY -B tools/store-assets/icon/build_splash.py --out ../store-lab/splash            # every candidate
    $PY -B tools/store-assets/icon/build_splash.py --out ../store-lab/splash coral

Per candidate:
  ios/LaunchMark.imageset/        the mark at 1x/2x/3x (128 pt), light + dark appearance, Contents.json
  ios/LaunchBackground.colorset/  the background colour, light + dark, Contents.json
      -> Info.plist UILaunchScreen: {UIColorName: LaunchBackground, UIImageName: LaunchMark,
                                     UIImageRespectsSafeAreaInsets: false}
  android/res/drawable{,-night}-<dpi>/splash_icon.png   Android 12+ SplashScreen icon WITHOUT an icon background:
      288 dp canvas, the mark inside the 192 dp circle (the system crops to that circle). Used through
      androidx.core:core-splashscreen, which also draws it on Android < 12 (our minSdk 28).
  android/res/values{,-night}/splash_colors.xml        splash_background colour
  preview-light.png / preview-dark.png                 393 x 852 phone-sized previews
"""

from __future__ import annotations

import argparse
import json
import subprocess
import sys
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))

from build_icons import CANDIDATES, Placement, ROOT, svg_doc  # noqa: E402
from PIL import Image  # noqa: E402

# candidate -> (light background, style of the mark on it, dark background, style on dark)
# "draw" = the icon's own mark, "dark" = its dark-appearance mark. Dark grounds are the logo navy, darker (the
# Instagram house style: navy grounds, coral as the highlight).
NIGHT = "#161A3D"
# Light grounds stay light on purpose: the splash hands over to a white web page, so a full-screen coral or navy flash
# would not be calm. The coral-field icons put their coral mark ("dark" style) on a soft coral tint instead.
SPLASH = {
    "classic": ("#F6F7FC", "draw", NIGHT, "dark"),
    "coral": ("#FFF3F0", "dark", NIGHT, "dark"),
    "night": ("#F6F7FC", "draw", NIGHT, "draw"),
    "prism": ("#F6F7FC", "dark", NIGHT, "dark"),
    "piece": ("#FFF0EC", "draw", NIGHT, "dark"),
    "piece-coral": ("#FFF3F0", "dark", NIGHT, "dark"),
}
IOS_PT = 128                       # launch mark size in points (the mark's extent fits this square)
AND_CANVAS_DP, AND_CIRCLE_DP = 288, 192
DENSITIES = {"mdpi": 1, "hdpi": 1.5, "xhdpi": 2, "xxhdpi": 3, "xxxhdpi": 4}


def mark_png(cid, style, px, radius_px, out: Path):
    spec = CANDIDATES[cid]
    m = spec["mark"]()
    P = Placement(m.silhouette(), px, radius_px, spec["outline"])
    defs = spec["defs"] + spec.get("dark_defs", "")
    svg = out.with_suffix(".svg")
    out.parent.mkdir(parents=True, exist_ok=True)
    svg.write_text(svg_doc(px, defs, spec[style](m, P)))
    subprocess.run(["rsvg-convert", "-w", str(px), "-h", str(px), str(svg), "-o", str(out)], check=True)
    svg.unlink()


def rgb(hexs):
    h = hexs.lstrip("#")
    return [int(h[i:i + 2], 16) for i in (0, 2, 4)]


def build(cid, out: Path):
    light_bg, light_style, dark_bg, dark_style = SPLASH[cid]
    ios = out / "ios"
    # iOS image set: 1x/2x/3x, light + dark
    imgs = []
    for scale in (1, 2, 3):
        px = IOS_PT * scale
        for app, style in (("", light_style), ("-dark", dark_style)):
            f = f"LaunchMark{app}@{scale}x.png"
            mark_png(cid, style, px, px * 0.5, ios / "LaunchMark.imageset" / f)
            entry = {"filename": f, "idiom": "universal", "scale": f"{scale}x"}
            if app:
                entry["appearances"] = [{"appearance": "luminosity", "value": "dark"}]
            imgs.append(entry)
    (ios / "LaunchMark.imageset/Contents.json").write_text(
        json.dumps({"images": imgs, "info": {"author": "xcode", "version": 1}}, indent=2) + "\n")

    def colour(hexs):
        r, g, b = rgb(hexs)
        return {"color-space": "srgb", "components": {"red": f"0x{r:02X}", "green": f"0x{g:02X}",
                                                      "blue": f"0x{b:02X}", "alpha": "1.000"}}
    (ios / "LaunchBackground.colorset").mkdir(parents=True, exist_ok=True)
    (ios / "LaunchBackground.colorset/Contents.json").write_text(json.dumps({
        "colors": [{"idiom": "universal", "color": colour(light_bg)},
                   {"idiom": "universal", "appearances": [{"appearance": "luminosity", "value": "dark"}],
                    "color": colour(dark_bg)}],
        "info": {"author": "xcode", "version": 1}}, indent=2) + "\n")

    # Android: splash icon per density, light + night; colours
    res = out / "android/res"
    for d, f in DENSITIES.items():
        px = round(AND_CANVAS_DP * f)
        r = AND_CIRCLE_DP / 2 * f * 0.86  # a little air inside the crop circle
        mark_png(cid, light_style, px, r, res / f"drawable-{d}/splash_icon.png")
        mark_png(cid, dark_style, px, r, res / f"drawable-night-{d}/splash_icon.png")
    for q, bg in (("values", light_bg), ("values-night", dark_bg)):
        (res / q).mkdir(parents=True, exist_ok=True)
        (res / q / "splash_colors.xml").write_text(
            '<?xml version="1.0" encoding="utf-8"?>\n<!-- Generated by tools/store-assets/icon/build_splash.py '
            f'({cid}) -->\n<resources>\n    <color name="splash_background">{bg}</color>\n</resources>\n')

    # previews (393 x 852 pt phone at 1x, mark at its real 128 pt / Android 192 dp circle ~ 1 dp = 1 px)
    for name, bg, style in (("light", light_bg, light_style), ("dark", dark_bg, dark_style)):
        im = Image.new("RGB", (393, 852), tuple(rgb(bg)))
        tmp = out / f".mark-{name}.png"
        mark_png(cid, style, 256, 128, tmp)
        mk = Image.open(tmp).convert("RGBA").resize((IOS_PT, IOS_PT), Image.LANCZOS)
        im.paste(mk, ((393 - IOS_PT) // 2, (852 - IOS_PT) // 2), mk)
        im.save(out / f"preview-{name}.png")
        tmp.unlink()


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("ids", nargs="*")
    ap.add_argument("--out", type=Path, default=ROOT / "tools/store-assets/out/splash")
    a = ap.parse_args()
    for cid in a.ids or SPLASH:
        build(cid, a.out / cid)
        print("splash", cid, "->", a.out / cid)


if __name__ == "__main__":
    main()
