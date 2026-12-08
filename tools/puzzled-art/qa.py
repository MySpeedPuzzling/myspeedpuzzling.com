#!/usr/bin/env python3
"""QA gate of the Puzzled 2026 emblems. Prints a report; exit 1 on any failure.

    $PY -B tools/puzzled-art/qa.py                 # the committed files in public/img/puzzled/emblems
    $PY -B tools/puzzled-art/qa.py --dir /tmp/x    # a preview directory
    $PY -B tools/puzzled-art/qa.py --dir /tmp/x --variant fallback --only zen   # a variant, some keys

Checks per emblem:
  files       <key>.svg/.png/.webp exist; PNG 1024x1024 RGBA, WebP 512x512; transparent corners (no background)
  size        svg < 30 KB, webp < 60 KB
  no-text     the shipped SVG has no text, font, image, foreignObject, script or external reference
  centred     the icon alone (no plate), rendered at 1024: the bbox centre of its opaque pixels is within 2 % of the
              canvas centre; the whole emblem (plate included) as well
  icon-size   the icon's opaque bbox, longer side, is 66-72 % of the canvas
  in-plate    the icon's farthest opaque point stays PLATE_CLEAR px inside the plate
  canvas-box  EXEMPTION, the Marathoner only (an icon flagged canvas_box): its board is deliberately bigger than the
              plate and clipped to it ("the puzzle is bigger than the frame", review round 3, option b), so the
              icon-alone centring, icon-size and in-plate rules cannot hold and it is left out of the size spread.
              Instead: nothing of it lies outside the plate, and the shapes it lists as inside_plate (the gap and the
              loose piece) stay PLATE_CLEAR px inside the plate with their outline. Every other check applies.
  outline     every stroke of the outline layer is navy #2b3445; the outline renders at OUTLINE_PX on every emblem
              (one weight across the nine); no stroke is wider; interior lines >= 0.55 x the outline
  pieces      geometry.json is read here independently; every piece an emblem places must appear in its drawing as
              a path with the source's exact command sequence whose points are a uniform scale + rotation +
              translation of the source's (least squares, max residual 0.02 units, no mirror); no other piece
              construction exists in the tool's code
  knobs       every outlined geometry.json shape keeps a visible fill in its knobs and sockets: its narrowest
              neck (in px) is wider than the line drawn over it by at least half the outline
  seam        a pair's shared seam is drawn once, as exactly the pieces' own cut line: the slice of the parent piece's
              geometry.json path between its two corners on the cut (pair0: x = 100; grid3x3 cell 4: x = 200), found
              in the drawing through the SAME similarity as the parent piece itself
  palette     every colour of the shipped SVG is navy, a neutral (CIE chroma < 10: white, paper, greys, the black
              side shade) or a tint of a house hue (coral, sky, lavender, teal-aqua, sun yellow): hue within 20 deg of
              it and not darker than its floor (no mustard, no burnt orange, no muddy deep tones)
  outlines    the outline layer alone (strokes, without the deliberate navy ink dots) rendered at 1024:
              gap   - no channel between two outlines narrower than half the outline width (morphological opening
                      with a disk of radius OUTLINE_PX / 4) larger than GAP_AREA px^2; smaller hits are corner
                      wedges and line caps, not parallel lines
              fused - no navy run thicker than 1.5 x the outline (two outlines side by side) longer than FUSED_LEN px
Across the set: the icon sizes are consistent (spread <= 5 points); the opaque areas are reported side by side.
"""
import argparse
import hashlib
import io
import json
import math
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
SIDE_RANGE = (0.66, 0.72)
SIDE_SPREAD = 5.0            # percentage points between the smallest and the largest icon
INTERIOR_MIN = 0.55
GAP_AREA = 400               # px^2 at 1024: a 16 px channel running 25 px; corner wedges and caps stay below 320
FUSED_LEN = 24               # px at 1024: crossings and T-joints make compact blobs of ~10 px
# house hues (CIELAB hue angle of the reference colours) and the darkest lightness allowed per family
HOUSE = {"coral": (("#EC726F", "#fe696a"), 45.0), "sky": (("#69b3fe",), 50.0), "lavender": (("#4e54c8",), 35.0),
         "teal": (("#5fc2cb",), 50.0), "yellow": (("#ffc857",), 72.0)}
HUE_TOL = 20.0
NEUTRAL_C = 10.0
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


def neck_units(ops, pts):
    """The narrowest knob or socket neck of a geometry.json path: the shortest chord of its connector cubics."""
    i, prev, necks = 0, None, []
    for op in ops:
        k = {"M": 1, "L": 1, "C": 3}.get(op, 0)
        if op == "C":
            necks.append(abs(pts[i + 2] - prev))
        if k:
            prev = pts[i + k - 1]
        i += k
    return min(necks) if necks else None


def knob_fills(master, sources):
    """Every stroked geometry.json shape of the outline layer: (source, neck px, line px). A knob or socket keeps a
    visible fill only if its neck is wider than its line by half the outline."""
    root = ET.fromstring(master)
    ns = "{http://www.w3.org/2000/svg}"
    g = root.find(f"{ns}g")
    s = float(re.search(r"scale\(([0-9.]+)\)", g.get("transform")).group(1))
    out = next(el for el in g.iter(f"{ns}g") if el.get("id") == "outline")
    base_w = float(out.get("stroke-width"))
    res = []
    for el in out:
        if el.get("stroke") == "none":
            continue
        ops, pts = _ops_points(el.get("d"))
        for name, (sops, spts) in sources.items():
            if ops == sops and len(pts) == len(spts):
                a, _, err = similarity(spts, pts)
                if err <= 0.02 and neck_units(sops, spts):
                    res.append((name, neck_units(sops, spts) * abs(a) * s, float(el.get("stroke-width", base_w)) * s))
    return res


def lch(c):
    L, a_, b_ = kit.to_lab(c)
    return L, math.hypot(a_, b_), math.degrees(math.atan2(b_, a_)) % 360.0


def hue_gap(h1, h2):
    d = abs(h1 - h2) % 360.0
    return min(d, 360.0 - d)


def palette_offenders(svg):
    """Colours of the SVG that are neither navy, a neutral, nor a house-hue tint (with the family's floor)."""
    house = {fam: ([lch(c)[2] for c in refs], floor) for fam, (refs, floor) in HOUSE.items()}
    bad_ = []
    for c in sorted(set(x.lower() for x in re.findall(r"#[0-9a-fA-F]{6}\b", svg))):
        if c == kit.NAVY:
            continue
        L, C, h = lch(c)
        if C < NEUTRAL_C:
            continue
        fam, gap = min(((f, min(hue_gap(h, hh) for hh in hs)) for f, (hs, _) in house.items()), key=lambda t: t[1])
        if gap > HUE_TOL or L < house[fam][1] - 0.05:
            bad_.append(f"{c} (L {L:.0f}, C {C:.0f}, hue {h:.0f}; nearest {fam} {gap:.0f} deg)")
    return bad_


def outline_only(master):
    """The master SVG with only its outline strokes: no plate, no face/accent layers, no navy ink fills."""
    m = re.sub(r'<circle [^>]*fill="url\(#plate\)"/>', "", master)
    m = re.sub(r'<g id="(face|accent)">.*?</g>', "", m, flags=re.S)
    return re.sub(r'<path [^>]*stroke="none"[^>]*/>', "", m)


def disk(r):
    y, x = np.mgrid[-r:r + 1, -r:r + 1]
    return x * x + y * y <= r * r


def outline_spacing(master):
    """(gap hits, fused hits): [(area or length px, bbox)] of thin channels between outlines and of fused outlines."""
    from scipy import ndimage as ndi
    pad = 40
    navy = np.pad(alpha_of(outline_only(master)) > 127, pad)
    free = ~navy
    thin = free & ~ndi.binary_opening(free, structure=disk(int(kit.OUTLINE_PX / 4)))
    lab, n = ndi.label(thin)
    gaps = []
    for i, sl in enumerate(ndi.find_objects(lab)):
        area = int((lab[sl] == i + 1).sum())
        if area > GAP_AREA:
            gaps.append((area, (sl[1].start - pad, sl[0].start - pad, sl[1].stop - pad, sl[0].stop - pad)))
    thick = ndi.distance_transform_edt(navy) > 0.75 * kit.OUTLINE_PX
    lab, n = ndi.label(thick)
    fused = []
    for sl in ndi.find_objects(lab):
        ext = max(sl[0].stop - sl[0].start, sl[1].stop - sl[1].start)
        if ext > FUSED_LEN:
            fused.append((ext, (sl[1].start - pad, sl[0].start - pad, sl[1].stop - pad, sl[0].stop - pad)))
    return gaps, fused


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


# ----------------------------------------------------------------------------------------------- pieces (independent)
_TOK = re.compile(r"[A-Za-z]|-?\d*\.?\d+(?:[eE][-+]?\d+)?")
_ARGC = {"M": 2, "L": 2, "C": 6, "Q": 4, "A": 7, "H": 1, "V": 1, "Z": 0}


def _ops_points(d):
    """(command letters, [complex points]) of an absolute path; arcs and quadratics give no piece match."""
    toks, ops, pts, i = _TOK.findall(d), [], [], 0
    while i < len(toks):
        op = toks[i]
        n = _ARGC[op]
        nums = [float(t) for t in toks[i + 1:i + 1 + n]]
        i += 1 + n
        ops.append(op)
        if op in "MLC":
            pts.extend(complex(nums[k], nums[k + 1]) for k in range(0, n, 2))
    return "".join(ops), pts


def geometry_sources():
    """geometry.json read here on its own (not through pieces.py): name -> (ops, points)."""
    g = json.loads(kit.GEOMETRY.read_text())
    src = {"single": g["singlePiece"]["path"]}
    src.update({f"pair{i}": p for i, p in enumerate(g["pair"]["paths"])})
    src.update({f"grid{i}": p for i, p in enumerate(g["grid2x2"]["cells"])})
    src["gridlines"] = g["grid2x2"]["lines"]
    src.update({f"g3cell{i}": p for i, p in enumerate(g["grid3x3"]["cells"])})
    src["g3lines"] = g["grid3x3"]["lines"]
    out = {k: _ops_points(v) for k, v in src.items()}
    # shared seams, in their parent piece's own coordinates: pair0 from its corner (100, 0) to (100, 100); grid3x3
    # cell 4 from its corner (200, 100) to (200, 200) (its cut line with cell 5)
    out["pairseam"] = _ops_points(_slice(g["pair"]["paths"][0], (100.0, 0.0), (100.0, 100.0)))
    out["g3seam45"] = _ops_points(_slice(g["grid3x3"]["cells"][4], (200.0, 100.0), (200.0, 200.0)))
    return out


SEAM_OF = {"pair0": "pairseam", "g3cell4": "g3seam45"}       # parent piece source -> its seam source


def _slice(d, a, b):
    """The open sub-path of an absolute M/L/C path from its vertex a to its vertex b."""
    cmds, cur = [], None
    for t in re.findall(r"[MLCZ]|-?[0-9.]+", d):
        if t.isalpha():
            cur = [t]
            cmds.append(cur)
        else:
            cur.append(float(t))
    i0 = next(i for i, c in enumerate(cmds) if c[-2:] == list(a))
    i1 = next(i for i, c in enumerate(cmds) if c[-2:] == list(b))
    return f"M{a[0]:g} {a[1]:g}" + "".join(c[0] + " ".join(f"{v:g}" for v in c[1:]) for c in cmds[i0 + 1:i1 + 1])


def similarity(src_pts, pts):
    """Least-squares w = a z + b (a complex: uniform scale + rotation, no mirror); returns (a, b, max residual)."""
    zm, wm = sum(src_pts) / len(src_pts), sum(pts) / len(pts)
    den = sum(abs(z - zm) ** 2 for z in src_pts)
    a = sum((w - wm) * (z - zm).conjugate() for z, w in zip(src_pts, pts)) / den
    b = wm - a * zm
    return a, b, max(abs(a * z + b - w) for z, w in zip(src_pts, pts))


def pieces_in(icon_svg, sources, tol=0.02):
    """Every path of the drawn icon (100-unit box) that is exactly a scaled/rotated/translated geometry.json piece:
    {source: set of placements (a, b rounded)}."""
    found = {}
    for d in re.findall(r' d="([^"]+)"', icon_svg):
        ops, pts = _ops_points(d)
        for name, (sops, spts) in sources.items():
            if ops == sops and len(pts) == len(spts):
                a, b, res = similarity(spts, pts)
                if res <= tol and abs(a) > 1e-6:
                    found.setdefault(name, set()).add((round(a.real, 3), round(a.imag, 3), round(b.real, 2),
                                                       round(b.imag, 2)))
    return found


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--dir", type=Path, default=kit.OUT)
    ap.add_argument("--json", type=Path, default=kit.TOOL / "work" / "qa.json")
    ap.add_argument("--variant", choices=sorted(emblems.VARIANTS), help="check a variant's drawing (build.py --variant)")
    ap.add_argument("--only", nargs="*", help="personality keys (default: all)")
    a = ap.parse_args(argv)
    kit.check_layout()
    fails, report = [], {}
    c = kit.CANVAS / 2
    plate_px = kit.PLATE_R * kit.CANVAS
    sources = geometry_sources()
    for key in a.only or emblems.SHIPPED:            # emblems.CUT keys ship with no emblem: nothing to check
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
        del pieces.USED[:]
        del pieces.SUBPATHS[:]
        icon = emblems.draw(key, a.variant)
        logged = [(name, src) for name, src, _, _ in pieces.USED]
        found = pieces_in(kit.svg_text(icon, "pz-" + key), sources)
        r["pieces"] = {k: len(v) for k, v in found.items()}
        for src in {s_ for _, s_ in logged}:
            want = sum(1 for _, s_ in logged if s_ == src)
            if len(found.get(src, ())) < want:
                bad(f"{want} piece(s) from geometry.json {src} placed, but only {len(found.get(src, ()))} found in "
                    f"the drawing as an exact scaled/rotated/translated copy")
        srcs = {name: src for name, src, _, _ in pieces.USED}
        for name, parent, *_ in pieces.SUBPATHS:
            psrc = srcs.get(parent)
            seam_src = SEAM_OF.get(psrc)
            same = any(abs(complex(*u[:2]) - complex(*v[:2])) < 2e-3 and abs(complex(*u[2:]) - complex(*v[2:])) < 0.05
                       for u in found.get(seam_src, ()) for v in found.get(psrc, ()))
            if not seam_src or not same:
                bad(f"the seam '{name}' is not the own cut line of '{parent}' ({psrc}) in the same place")
        del pieces.SUBPATHS[:]
        offenders = palette_offenders(svg)
        if offenders:
            bad("colours outside the house palette: " + ", ".join(offenders))
        master = kit.master_svg(key, icon)
        r["knobs"] = []
        for src, neck, lw in knob_fills(master, sources):
            r["knobs"].append([src, round(neck, 1), round(lw, 1)])
            if neck - lw < kit.OUTLINE_PX / 2:
                bad(f"{src}: a knob neck of {neck:.0f} px under a {lw:.0f} px line keeps only {neck - lw:.0f} px of "
                    f"fill (< {kit.OUTLINE_PX / 2:g} px): the knob closes up navy - place the piece larger")
        gaps, fused = outline_spacing(master)
        r["outline_gaps"], r["outline_fused"] = gaps, fused
        for area, bb in gaps:
            bad(f"two outlines closer than half the outline width: {area} px^2 channel at {bb}")
        for ext, bb in fused:
            bad(f"two outlines fused side by side: {ext} px run at {bb}")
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
        ys, xs = np.nonzero(ia)
        far = float(np.sqrt((xs + 0.5 - c) ** 2 + (ys + 0.5 - c) ** 2).max())
        r["icon_farthest_px"] = round(far, 1)
        if getattr(icon, "canvas_box", False):
            # EXEMPTION (see the docstring, "canvas-box"): the Marathoner's board is bigger than the plate on
            # purpose and clipped to it, so centring, icon size and in-plate are replaced by: nothing outside the
            # plate, and its listed inner shapes (the gap, the loose piece) PLATE_CLEAR inside it with their outline
            r["canvas_box"] = True
            if far > plate_px + 1.0:
                bad(f"canvas-box icon reaches outside the plate: farthest point {far:.0f} px > {plate_px:.0f} px")
            px = kit.CANVAS / 100.0
            for shape in getattr(icon, "inside_plate", []):
                pts = [(cmd[k], cmd[k + 1]) for cmd in shape.c if cmd[0] in "MLC" for k in range(1, len(cmd), 2)]
                inner = max(math.hypot(x - 50.0, y - 50.0) for x, y in pts) * px + kit.OUTLINE_PX / 2
                r.setdefault("inside_plate_px", []).append(round(inner, 1))
                if inner > plate_px - kit.PLATE_CLEAR:
                    bad(f"an inner shape of the canvas-box icon reaches {inner:.0f} px > "
                        f"{plate_px - kit.PLATE_CLEAR:.0f} px")
        else:
            if max(off) > CENTRE_TOL * kit.CANVAS:
                bad(f"icon off centre by {r['icon_centre_off_pct']} %")
            if not SIDE_RANGE[0] * 100 <= r["icon_side_pct"] <= SIDE_RANGE[1] * 100:
                bad(f"icon longer side {r['icon_side_pct']} % outside 66-72 %")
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
    fails.extend(check_pieces_source())
    geo_sha = hashlib.sha256(kit.GEOMETRY.read_bytes()).hexdigest()[:16]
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
    sides = [r["icon_side_pct"] for r in report.values() if "icon_side_pct" in r and not r.get("canvas_box")]
    if sides and max(sides) - min(sides) > SIDE_SPREAD:
        fails.append(f"icon sizes not consistent: {min(sides)}-{max(sides)} % (spread > {SIDE_SPREAD} points)")
    print(f"icon longer side {min(sides)}-{max(sides)} % (range 66-72 %, spread <= {SIDE_SPREAD:g}; canvas-box "
          f"exempt: {', '.join(k for k, r in report.items() if r.get('canvas_box')) or '-'}, its inner shapes at "
          f"{[r.get('inside_plate_px') for r in report.values() if r.get('canvas_box')]} px); "
          f"plate radius {plate_px:.0f} px, "
          f"limit {plate_px - kit.PLATE_CLEAR:.0f} px")
    placed = {k: r["pieces"] for k, r in report.items() if r.get("pieces")}
    print(f"pieces found in the drawings as exact similarity copies of geometry.json (sha256 {geo_sha}...): {placed}")
    print(f"palette: every colour navy, neutral (C < {NEUTRAL_C:g}) or within {HUE_TOL:g} deg of a house hue "
          f"({', '.join(HOUSE)}) above its floor; outlines: no channel narrower than {kit.OUTLINE_PX / 2:g} px over "
          f"{GAP_AREA} px^2, no fused run over {FUSED_LEN} px")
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
