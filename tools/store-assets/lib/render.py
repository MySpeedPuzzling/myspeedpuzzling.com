"""Shared helpers: headless Chrome -> PNG, store-size checks, the debug-toolbar guard, font CSS."""

from __future__ import annotations

import os
import shutil
import subprocess
from pathlib import Path

from PIL import Image

TOOL = Path(__file__).resolve().parents[1]
ROOT = TOOL.parents[1]
RUBIK = ROOT / "assets/fonts/Rubik"
JP_FONTS = TOOL / "fonts"  # fetched by fetch-fonts.sh (gitignored)

CHROME_CANDIDATES = [
    os.environ.get("CHROME", ""),
    "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome",
    "/Applications/Chromium.app/Contents/MacOS/Chromium",
    shutil.which("google-chrome") or "",
    shutil.which("chromium") or "",
]


def chrome() -> str:
    for c in CHROME_CANDIDATES:
        if c and Path(c).exists():
            return c
    raise SystemExit("Chrome/Chromium not found - set CHROME=/path/to/chrome")


def font_css() -> str:
    """@font-face for Rubik (Latin, Czech diacritics) + M PLUS Rounded 1c (Japanese, rounded like Rubik)."""
    if not (JP_FONTS / "MPLUSRounded1c-ExtraBold.ttf").exists():
        raise SystemExit("Japanese fonts missing - run tools/store-assets/fetch-fonts.sh")
    faces = []
    for w, f in [(400, "Rubik-Regular.ttf"), (500, "Rubik-Medium.ttf"), (700, "Rubik-Bold.ttf"),
                 (800, "Rubik-ExtraBold.ttf")]:
        faces.append(f'@font-face{{font-family:"Rubik";font-weight:{w};src:url("{(RUBIK / f).as_uri()}")}}')
    for w, f in [(400, "MPLUSRounded1c-Medium.ttf"), (500, "MPLUSRounded1c-Medium.ttf"),
                 (700, "MPLUSRounded1c-Bold.ttf"), (800, "MPLUSRounded1c-ExtraBold.ttf")]:
        faces.append(f'@font-face{{font-family:"MPR1c";font-weight:{w};src:url("{(JP_FONTS / f).as_uri()}")}}')
    return "\n".join(faces)


SPARE = 400  # headless Chrome now and then leaves the lowest part of its window blank: drawn below the picture, cut off


def render_html(html: str, out: Path, w: int, h: int, work: Path) -> Path:
    """Render an HTML string to an exact w x h PNG with no alpha channel (both stores refuse alpha)."""
    work.mkdir(parents=True, exist_ok=True)
    out.parent.mkdir(parents=True, exist_ok=True)
    src = (work / (out.stem + ".html")).resolve()  # a relative --out still makes a valid file:// URI
    src.write_text(html, encoding="utf-8")
    raw = work / (out.stem + ".raw.png")
    raw.unlink(missing_ok=True)
    # --virtual-time-budget lets web fonts and images finish before the shot; scale factor 1 = 1 CSS px per pixel.
    subprocess.run([chrome(), "--headless=new", "--disable-gpu", "--hide-scrollbars", "--force-device-scale-factor=1",
                    "--allow-file-access-from-files", "--virtual-time-budget=4000",
                    f"--window-size={w},{h + SPARE}", f"--screenshot={raw.resolve()}", src.as_uri()],
                   check=False, capture_output=True)
    # Chrome sometimes exits non-zero after writing the shot ("Teardown watchdog expired") - the file decides
    if not raw.exists():
        raise SystemExit(f"{out}: Chrome wrote no screenshot")
    im = Image.open(raw).convert("RGB")
    if im.size != (w, h + SPARE):
        raise SystemExit(f"{out}: Chrome produced {im.size}, wanted {w}x{h + SPARE}")
    im = im.crop((0, 0, w, h))
    im.save(out, optimize=True)
    raw.unlink()
    return out


def assert_store_png(path: Path, w: int, h: int):
    im = Image.open(path)
    assert im.size == (w, h), f"{path}: {im.size} != {(w, h)}"
    assert im.mode == "RGB", f"{path}: mode {im.mode} (must be RGB, no alpha)"


def debug_toolbar_band(path: Path):
    """Find the Symfony web debug toolbar in a capture: a near-black, colourless band across the full width in the lower
    half (the toolbar is #222 with a green status badge). Returns (y0, y1) or None.

    Store captures must come from a prod-env server (production or sandbox) through a release build, where the toolbar
    does not exist - this guard catches a capture taken against local dev by mistake."""
    im = Image.open(path).convert("RGB")
    w, h = im.size
    small = im.resize((max(1, w // 4), max(1, h // 4)))
    sw, sh = small.size
    px = small.load()
    dark_rows = []
    for y in range(sh // 2, sh):
        dark = 0
        for x in range(sw):
            r, g, b = px[x, y]
            if max(r, g, b) < 70 and max(r, g, b) - min(r, g, b) < 18:
                dark += 1
        dark_rows.append(dark / sw > 0.55)
    best, run, start = (0, 0), 0, 0
    for i, d in enumerate(dark_rows):
        if d:
            if run == 0:
                start = i
            run += 1
            if run > best[1] - best[0]:
                best = (start, start + run)
        else:
            run = 0
    y0, y1 = best
    if (y1 - y0) * 4 >= h * 0.025:  # >= 2.5 % of the height: a toolbar, not a divider line
        return ((y0 + sh // 2) * 4, (y1 + sh // 2) * 4)
    return None
