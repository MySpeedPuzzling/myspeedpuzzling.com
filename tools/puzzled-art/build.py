#!/usr/bin/env python3
"""Build the nine Puzzled 2026 personality emblems -> public/img/puzzled/emblems/<key>.svg|png|webp.

    PY=tools/badge-art/.venv/bin/python
    $PY -B tools/puzzled-art/build.py                       # write the emblems (only files that changed)
    $PY -B tools/puzzled-art/build.py --check               # exit 1 if any output would change (nothing written)
    $PY -B tools/puzzled-art/build.py --only zen --out /tmp/x   # preview into another directory
    $PY -B tools/puzzled-art/build.py --variant fallback --only zen --out /tmp/x   # the plain-piece fallback

Per key: draw (emblems.py) -> fit -> master SVG (plate + icon, 1024 canvas) -> optimised SVG (lib/svgopt.py of the
badge kit) -> PNG 1024 and WebP 512, both rendered from the optimised SVG by rsvg-convert (WebP: cwebp q90 sharp_yuv,
lossless alpha, like the badges). Deterministic: a second run writes nothing; --check compares bytes.
Exit codes: 0 ok, 1 outputs differ (--check) or a build error, 2 bad command line.
"""
import argparse
import sys
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))

import kit  # noqa: E402
import emblems  # noqa: E402

PNG_PX = 1024
WEBP_PX = 512
EXTS = ("svg", "png", "webp")


def outputs(key, variant=None):
    """All output files of one emblem as {filename: bytes}."""
    icon = emblems.draw(key, variant)
    svg = kit.shipped_svg(key, icon).encode()
    png = kit.raster.png_optimized(kit.raster.render_rgba(svg, PNG_PX))
    webp = kit.raster.webp_sharp(kit.raster.rsvg_png(svg, WEBP_PX))
    return {f"{key}.svg": svg, f"{key}.png": png, f"{key}.webp": webp}


def out_is_public(a):
    return a.out.resolve() == kit.OUT.resolve()


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--check", action="store_true", help="compare with the committed files, write nothing")
    ap.add_argument("--only", nargs="*", help="personality keys (default: all)")
    ap.add_argument("--out", type=Path, default=kit.OUT, help="output directory (default: public/img/puzzled/emblems)")
    ap.add_argument("--variant", choices=sorted(emblems.VARIANTS), help="an alternative drawing (never into public/)")
    a = ap.parse_args(argv)
    if a.variant and a.out.resolve() == kit.OUT.resolve():
        print("--variant needs --out outside public/img/puzzled/emblems", file=sys.stderr)
        return 2
    kit.check_layout()
    keys = a.only or list(emblems.SHIPPED)
    if out_is_public(a) and set(keys) & set(emblems.CUT):
        print(f"{', '.join(sorted(set(keys) & set(emblems.CUT)))}: ships with no emblem - preview with --out <dir>",
              file=sys.stderr)
        return 2
    bad = [k for k in keys if k not in emblems.EMBLEMS]
    if bad:
        print(f"unknown key(s): {', '.join(bad)}; known: {', '.join(emblems.EMBLEMS)}", file=sys.stderr)
        return 2
    out = a.out.resolve()
    changed, expected = [], set()
    for key in keys:
        for name, data in outputs(key, a.variant).items():
            expected.add(name)
            path = out / name
            if path.is_file() and path.read_bytes() == data:
                continue
            changed.append(name)
            if not a.check:
                out.mkdir(parents=True, exist_ok=True)
                path.write_bytes(data)
    stale = []
    if not a.only and out == kit.OUT.resolve() and out.is_dir():
        stale = sorted(p.name for p in out.iterdir() if p.is_file() and p.name not in expected)
    if a.check:
        if changed or stale:
            print("puzzled-art --check: FAIL, outputs would change: " + ", ".join(changed + [f"stale {s}" for s in stale]))
            return 1
        print(f"puzzled-art --check: OK, {len(expected)} files up to date")
        return 0
    for s in stale:
        (out / s).unlink()
    print(f"puzzled-art: {len(changed)} file(s) written, {len(stale)} stale removed, {len(expected)} total -> {out}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
