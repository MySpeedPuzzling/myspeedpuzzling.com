#!/usr/bin/env python3
"""QA gate of the Puzzled 2026 emblems. Prints a report; exit 1 on any failure.

    $PY -B tools/puzzled-art/qa.py                 # the committed files in public/img/puzzled/emblems
    $PY -B tools/puzzled-art/qa.py --dir /tmp/x    # a preview directory

Checks per emblem:
  files       <key>.svg/.png/.webp exist; PNG 1024x1024 RGBA, WebP 512x512; transparent corners (no background)
  size        svg < 30 KB, webp < 60 KB
  no-text     the shipped SVG has no text, font, image, foreignObject, script or external reference
  centred     the icon alone (no plate), rendered at 1024: the bbox centre of its opaque pixels is within 2 % of the
              canvas centre; the whole emblem (plate included) as well
  icon-size   the icon's opaque bbox, longer side, is 50-60 % of the canvas
  in-plate    the icon's farthest opaque point stays PLATE_CLEAR px inside the plate
  outline     every stroke of the outline layer is navy #2b3445; the outline renders at OUTLINE_PX on every emblem
              (one weight across the nine); no stroke is wider; interior lines >= 0.55 x the outline
  pieces      every jigsaw piece re-derives exactly from geometry.json (scale/rotate/translate only); no other
              piece construction exists in the tool's code
Across the set: the accent hues are distinct (CIE76 distance between every pair >= 15), the icon sizes and the
opaque area are reported side by side.
"""
import argparse
import hashlib
import io
import json
import re
import sys
import xml.etree.ElementTree as ET
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))

import numpy as np  # noqa: E402
from PIL import Image  # noqa: E402

import kit  # noqa: E402
import emblems  # noqa: E402
import pieces  # noqa: E402

SVG_MAX, WEBP_MAX = 30 * 1024, 60 * 1024
CENTRE_TOL = 0.02
SIDE_RANGE = (0.50, 0.60)
INTERIOR_MIN = 0.55
DE_MIN = 15.0
FORBIDDEN = re.compile(r"<(text|tspan|textPath|font|image|foreignObject|script|style)\b|(?:xlink:)?href=\"(?!#)",
                       re.I)


def alpha_of(svg_text, px=kit.CANVAS):
    return np.asarray(kit.raster.render_rgba(svg_text.encode(), px))[:, :, 3]


def bbox(mask):
    ys, xs = np.nonzero(mask)
    return xs.min(), xs.max() + 1, ys.min(), ys.max() + 1


def outline_strokes(master):
    """(width, colour) of every stroke in the icon's outline layer of the master SVG, in canvas px."""
    root = ET.fromstring(master)
    ns = "{http://www.w3.org/2000/svg}"
    g = root.find(f"{ns}g")
    s = float(re.search(r"scale\(([0-9.]+)\)", g.get("transform")).group(1))
    out = None
    for el in g.iter(f"{ns}g"):
        if el.get("id") == "outline":
            out = el
    base_w, base_c = float(out.get("stroke-width")), out.get("stroke")
    res = []
    for el in out:
        if el.get("fill", "none") != "none" and el.get("stroke") == "none":
            res.append(("ink", None, el.get("fill")))
            continue
        res.append(("stroke", float(el.get("stroke-width", base_w)) * s, el.get("stroke", base_c)))
    return res


def de76(a, b):
    la, lb = kit.to_lab(a), kit.to_lab(b)
    return sum((x - y) ** 2 for x, y in zip(la, lb)) ** 0.5


def check_pieces_source():
    """The tool's own code never constructs a piece: no badge-kit piece builder, no knob maths."""
    probs = []
    for f in sorted(kit.TOOL.glob("*.py")):
        if f.name == "qa.py":
            continue
        code = re.sub(r'""".*?"""', "", f.read_text(), flags=re.S)
        code = re.sub(r"#.*", "", code)
        for bad in ("jigsaw_piece", "knob_geometry", "piece_at", "piece_metrics"):
            if bad in code:
                probs.append(f"{f.name} uses {bad}() - pieces must come from geometry.json")
    return probs


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--dir", type=Path, default=kit.OUT)
    ap.add_argument("--json", type=Path, default=kit.TOOL / "work" / "qa.json")
    a = ap.parse_args(argv)
    kit.check_layout()
    fails, report = [], {}
    c = kit.CANVAS / 2
    plate_px = kit.PLATE_R * kit.CANVAS
    for key in emblems.EMBLEMS:
        r = report[key] = {}
        bad = lambda msg, key=key: fails.append(f"{key}: {msg}")  # noqa: E731
        paths = {e: a.dir / f"{key}.{e}" for e in ("svg", "png", "webp")}
        missing = [str(p) for p in paths.values() if not p.is_file()]
        if missing:
            bad("missing " + ", ".join(missing))
            continue
        svg = paths["svg"].read_text()
        r["svg_kb"] = round(len(svg.encode()) / 1024, 1)
        r["webp_kb"] = round(paths["webp"].stat().st_size / 1024, 1)
        r["png_kb"] = round(paths["png"].stat().st_size / 1024, 1)
        if len(svg.encode()) >= SVG_MAX:
            bad(f"svg {r['svg_kb']} KB >= 30 KB")
        if paths["webp"].stat().st_size >= WEBP_MAX:
            bad(f"webp {r['webp_kb']} KB >= 60 KB")
        if FORBIDDEN.search(svg):
            bad(f"forbidden element/reference in svg: {FORBIDDEN.search(svg).group(0)}")
        if 'viewBox="0 0 1024 1024"' not in svg:
            bad("svg viewBox is not 0 0 1024 1024")
        png = Image.open(paths["png"])
        webp = Image.open(paths["webp"])
        if png.size != (1024, 1024) or png.mode != "RGBA":
            bad(f"png {png.size} {png.mode}, expected 1024x1024 RGBA")
        if webp.size != (512, 512):
            bad(f"webp {webp.size}, expected 512x512")
        pa = np.asarray(png.convert("RGBA"))[:, :, 3]
        if max(pa[0, 0], pa[0, -1], pa[-1, 0], pa[-1, -1]) != 0:
            bad("png corners are not transparent (no background allowed)")
        # whole emblem (plate included), from the committed PNG
        x0, x1, y0, y1 = bbox(pa > 127)
        r["emblem_centre_off_pct"] = round(max(abs((x0 + x1) / 2 - c), abs((y0 + y1) / 2 - c)) / kit.CANVAS * 100, 2)
        if r["emblem_centre_off_pct"] > CENTRE_TOL * 100:
            bad(f"emblem off centre by {r['emblem_centre_off_pct']} %")
        # icon alone (the same drawing, no plate)
        icon = emblems.draw(key)
        master = kit.master_svg(key, icon)
        if kit.shipped_svg(key, icon) != svg:
            bad("the svg on disk is not what build.py makes now (run build.py)")
        ia = alpha_of(kit.master_svg(key, icon, plate=False)) > 127
        x0, x1, y0, y1 = bbox(ia)
        w, h = x1 - x0, y1 - y0
        off = (abs((x0 + x1) / 2 - c), abs((y0 + y1) / 2 - c))
        r["icon_centre_off_pct"] = [round(float(v) / kit.CANVAS * 100, 2) for v in off]
        r["icon_side_pct"] = round(max(w, h) / kit.CANVAS * 100, 1)
        r["icon_bbox_px"] = [int(w), int(h)]
        r["icon_area_pct"] = round(float(ia.mean()) * 100, 1)
        if max(off) > CENTRE_TOL * kit.CANVAS:
            bad(f"icon off centre by {r['icon_centre_off_pct']} %")
        if not SIDE_RANGE[0] * 100 <= r["icon_side_pct"] <= SIDE_RANGE[1] * 100:
            bad(f"icon longer side {r['icon_side_pct']} % outside 50-60 %")
        ys, xs = np.nonzero(ia)
        far = float(np.sqrt((xs + 0.5 - c) ** 2 + (ys + 0.5 - c) ** 2).max())
        r["icon_farthest_px"] = round(far, 1)
        if far > plate_px - kit.PLATE_CLEAR:
            bad(f"icon leaves the plate: farthest point {far:.0f} px > {plate_px - kit.PLATE_CLEAR:.0f} px")
        # outline: one navy, one weight
        st = outline_strokes(master)
        widths = [w_ for kind, w_, _ in st if kind == "stroke"]
        colours = {col.lower() for kind, _, col in st}
        r["outline_px"] = round(max(widths), 2)
        r["interior_min_px"] = round(min(widths), 2)
        if colours != {kit.NAVY}:
            bad(f"outline layer colours {sorted(colours)}, expected only {kit.NAVY}")
        if abs(max(widths) - kit.OUTLINE_PX) > 0.01:
            bad(f"outline {max(widths):.2f} px, expected {kit.OUTLINE_PX} px")
        if min(widths) < INTERIOR_MIN * kit.OUTLINE_PX - 0.01:
            bad(f"an interior line is {min(widths):.2f} px < {INTERIOR_MIN} x the outline")
    # pieces: logged during drawing above; each must re-derive from geometry.json
    seen = set()
    for name, src, tr, p in pieces.USED:
        if (name, src) in seen:
            continue
        seen.add((name, src))
        n = len(pieces.USED)
        again = pieces.piece(src, tr["scale"], tr["ang"], tr["origin"], tr["at"], name)
        del pieces.USED[n:]
        if again.d(4) != p.d(4):
            fails.append(f"piece {name}: does not re-derive from geometry.json {src}")
    fails.extend(check_pieces_source())
    geo_sha = hashlib.sha256(kit.GEOMETRY.read_bytes()).hexdigest()[:16]
    # accents distinct
    acc = kit.ACCENTS
    pairs = [(de76(acc[k1], acc[k2]), k1, k2) for i, k1 in enumerate(acc) for k2 in list(acc)[i + 1:]]
    dmin = min(pairs)
    if dmin[0] < DE_MIN:
        fails.append(f"accents too close: {dmin[1]} / {dmin[2]} dE {dmin[0]:.1f} < {DE_MIN}")
    # report
    print(f"Puzzled 2026 emblems QA - {a.dir}")
    print(f"{'key':<15}{'icon %':>7}{'bbox px':>11}{'area %':>8}{'centre off %':>14}{'far px':>8}{'outline':>9}"
          f"{'min line':>9}{'svg KB':>8}{'webp KB':>8}{'png KB':>8}")
    for key, r in report.items():
        if "icon_side_pct" not in r:
            continue
        print(f"{key:<15}{r['icon_side_pct']:>7}{'x'.join(map(str, r['icon_bbox_px'])):>11}{r['icon_area_pct']:>8}"
              f"{str(r['icon_centre_off_pct']):>14}{r['icon_farthest_px']:>8}{r['outline_px']:>9}"
              f"{r['interior_min_px']:>9}{r['svg_kb']:>8}{r['webp_kb']:>8}{r['png_kb']:>8}")
    sides = [r["icon_side_pct"] for r in report.values() if "icon_side_pct" in r]
    print(f"icon longer side {min(sides)}-{max(sides)} % (range 50-60 %); plate radius {plate_px:.0f} px, "
          f"limit {plate_px - kit.PLATE_CLEAR:.0f} px")
    print(f"pieces: {len(seen)} placed, all from geometry.json (sha256 {geo_sha}...)")
    print(f"accents: closest pair {dmin[1]} / {dmin[2]} dE76 {dmin[0]:.1f} (>= {DE_MIN})")
    a.json.parent.mkdir(parents=True, exist_ok=True)
    a.json.write_text(json.dumps({"emblems": report, "fails": fails, "geometry_sha256": geo_sha}, indent=1) + "\n")
    if fails:
        print("FAIL")
        for f in fails:
            print("  - " + f)
        return 1
    print("PASS")
    return 0


if __name__ == "__main__":
    sys.exit(main())
