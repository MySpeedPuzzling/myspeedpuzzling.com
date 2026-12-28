#!/usr/bin/env python3
"""The logo's second picture for the dark look, into both shells: the drawing untouched, under it one clean pale edge
(#dfe5f2) of its own shapes - `public/img/speedpuzzling-logo-dark.svg` (Jan's pick, 2026-12-27; mobile-apps/dark-mode.md).

    uv run --no-project --with pillow==12.3.0 --with numpy python -B tools/store-assets/icon/build_dark_logo.py ios
    … build_dark_logo.py android

At launch the drawing has the size and place of the light picture (build_splash.py) and the edge goes around it. In the
bar the picture keeps the light one's outer size, so nothing in the bar moves when the look changes: there the drawing
itself is a twentieth smaller.

Android's go beside the light ones under a name of their own (the bar's, picked by the app's look) and into
src/darkLook/res (the splash's, picked by the phone's): a build without the dark look must not carry a `-night` picture.
"""
import json
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))

import numpy as np  # noqa: E402
from PIL import Image, ImageSequence  # noqa: E402

from build_icons import ROOT, Place, logo_extent_frac, svg_doc  # noqa: E402
from build_splash import AND_CANVAS_DP, AND_CIRCLE_DP, DENSITIES, IOS_PT  # noqa: E402

IOS_ROOM = 10  # pt: the light picture ends between the two parts of the longest dash, the edge would be cut there
DARK_LOGO = ROOT / "public/img/speedpuzzling-logo-dark.svg"
LIGHT_WIDTH = 7624.51  # the light logo's viewBox
EDGE = 190  # what the dark one's viewBox has more on each side
BAR = {"ios": {"@1x": (32, 28), "@2x": (63, 56), "@3x": (95, 84)},
       "android": {"mdpi": (32, 28), "hdpi": (47, 42), "xhdpi": (63, 56), "xxhdpi": (95, 84), "xxxhdpi": (127, 112)}}


def bar(size, out: Path):
    out.parent.mkdir(parents=True, exist_ok=True)
    width, height = size
    subprocess.run(["rsvg-convert", "-w", str(width), "-h", str(height), "-a", "--page-width", str(width), "--page-height",
                    str(height), str(DARK_LOGO), "-o", str(out)], check=True)


def launch(px, frac, out: Path, room=0):
    """`room` pixels more on every side than the light picture, the drawing as large as there"""
    out.parent.mkdir(parents=True, exist_ok=True)
    place = Place(px, frac)
    place.x, place.y, px = place.x + room, place.y + room, px + 2 * room
    edge = place.w / LIGHT_WIDTH * EDGE
    image = (f'<image href="logo.svg" x="{place.x - edge:.2f}" y="{place.y - edge:.2f}" width="{place.w + 2 * edge:.2f}" '
             f'height="{place.h + 2 * edge:.2f}" preserveAspectRatio="xMidYMid meet"/>')
    with tempfile.TemporaryDirectory() as folder:
        shutil.copy(DARK_LOGO, Path(folder) / "logo.svg")
        (Path(folder) / "launch.svg").write_text(svg_doc(px, "", image))
        subprocess.run(["rsvg-convert", "-w", str(px), "-h", str(px), "launch.svg", "-o", str(out)], check=True, cwd=folder)


def edge_under(logo: Image.Image) -> Image.Image:
    """The pale edge alone, for a picture of the logo whose drawing is as wide as its opaque part"""
    fine, box = 4, logo.getchannel("A").getbbox()
    reach = (box[2] - box[0]) / LIGHT_WIDTH * 165 * fine  # half of the stroke in the dark logo
    alpha = np.asarray(logo.getchannel("A").resize([side * fine for side in logo.size], Image.LANCZOS))
    step = int(np.ceil(reach))
    padded, spread = np.pad(alpha, step), np.zeros_like(alpha)
    for dy in range(-step, step + 1):
        for dx in range(-step, step + 1):
            if dx * dx + dy * dy <= reach * reach:
                spread = np.maximum(spread, padded[step + dy:step + dy + alpha.shape[0], step + dx:step + dx + alpha.shape[1]])
    edge = Image.new("RGBA", logo.size, "#dfe5f2")
    edge.putalpha(Image.fromarray(spread).resize(logo.size, Image.LANCZOS))
    return edge


def sweep(still: Path, moving: Path, dark_still: Path, dark_moving: Path):
    """The loading logo: its minute hand moves inside the dial, the outline and so the edge stay the same"""
    logo = Image.open(still).convert("RGBA")
    edge = edge_under(logo)
    Image.alpha_composite(edge, logo).save(dark_still, optimize=True)
    source = Image.open(moving)
    frames = [Image.alpha_composite(edge, frame.convert("RGBA")) for frame in ImageSequence.Iterator(source)]
    how = {"format": "WEBP", "lossless": True, "quality": 100, "method": 6} if dark_moving.suffix == ".webp" else {"format": "PNG"}
    frames[0].save(dark_moving, save_all=True, append_images=frames[1:], duration=1000 / 24, loop=0, **how)


def ios():
    app = ROOT / "ios/MySpeedPuzzling"
    sweep(app / "LoadingSweepStatic.png", app / "LoadingSweep.apng", app / "LoadingSweepStaticDark.png", app / "LoadingSweepDark.apng")
    catalogue = ROOT / "ios/MySpeedPuzzling/Assets.xcassets"
    for name in ("BarLogo", "LaunchMark"):
        folder = catalogue / f"{name}.imageset"
        images = []
        for scale in (1, 2, 3):
            images.append({"filename": f"{name}@{scale}x.png", "idiom": "universal", "scale": f"{scale}x"})
            dark = f"{name}-dark@{scale}x.png"
            if name == "BarLogo":
                bar(BAR["ios"][f"@{scale}x"], folder / dark)
            else:
                launch(IOS_PT * scale, 0.98, folder / dark, room=IOS_ROOM * scale)
            images.append({"filename": dark, "idiom": "universal", "scale": f"{scale}x",
                           "appearances": [{"appearance": "luminosity", "value": "dark"}]})
        (folder / "Contents.json").write_text(
            json.dumps({"images": images, "info": {"author": "xcode", "version": 1}}, indent=2) + "\n")


def android():
    app = ROOT / "android/app/src"
    res = app / "main/res"
    sweep(res / "drawable-nodpi/loading_sweep_static.png", res / "raw/loading_sweep.webp",
          res / "drawable-nodpi/loading_sweep_static_dark.png", res / "raw/loading_sweep_dark.webp")
    for density, size in BAR["android"].items():
        bar(size, app / f"main/res/drawable-{density}/bar_logo_dark.png")
    frac = (AND_CIRCLE_DP / 2 * 0.94 / AND_CANVAS_DP) / logo_extent_frac()
    for density, factor in DENSITIES.items():
        launch(round(AND_CANVAS_DP * factor), frac, app / f"darkLook/res/drawable-night-{density}/splash_icon.png")


if __name__ == "__main__":
    {"ios": ios, "android": android}[sys.argv[1]]()
