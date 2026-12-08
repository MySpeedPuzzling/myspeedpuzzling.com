#!/usr/bin/env python3
"""Review contact sheet of the emblems (written OUTSIDE the repository; the files are copied next to it).

    $PY -B tools/puzzled-art/contact.py --dest .claude/worktrees/puzzled-lab/art/round1
    $PY -B tools/puzzled-art/contact.py --src tools/puzzled-art/work/preview --dest <dir>

Writes <dest>/index.html (the SVGs; index-webp.html: the WebPs) with all nine at 512, 160 and 48 px on the three
backgrounds they will sit on: white, the dark story background #1b2033 -> #0d1020 and the coral -> indigo gradient
#fe696a -> #4e54c8; and one page per size x background x format (<dest>/s<px>-<bg>-<svg|webp>.html) for tight
screenshots.
"""
import argparse
import shutil
import sys
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))

import kit  # noqa: E402
import emblems  # noqa: E402

BGS = [("white", "#ffffff"), ("story", "linear-gradient(180deg,#1b2033,#0d1020)"),
       ("gradient", "linear-gradient(135deg,#fe696a,#4e54c8)")]
CSS = ("body{margin:0;font:14px/1.3 -apple-system,Helvetica,Arial,sans-serif;background:#f4f5f8;color:#2b3445}"
       "h2{margin:18px 16px 6px}.bg{padding:14px 16px;display:flex;flex-wrap:wrap;gap:14px;align-items:flex-end}"
       ".bg.story,.bg.gradient{color:#fff}figure{margin:0;text-align:center}figcaption{font-size:11px;opacity:.8}")


def page(keys, sizes, title, fmt, bgs):
    rows = [f"<!doctype html><meta charset=utf-8><title>{title}</title><style>{CSS}</style><h2>{title}</h2>"]
    for px in sizes:
        for name, bg in bgs:
            rows.append(f'<div class="bg {name}" style="background:{bg}">')
            for k in keys:
                src = f"{k}.{fmt}"
                rows.append(f'<figure><img src="{src}" width="{px}" height="{px}" alt="{k}">'
                            f'<figcaption>{k if px >= 48 else ""}</figcaption></figure>')
            rows.append(f"<figure><figcaption>{px} px on {name}</figcaption></figure></div>")
    return "\n".join(rows) + "\n"


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--src", type=Path, default=kit.OUT)
    ap.add_argument("--dest", type=Path, required=True)
    a = ap.parse_args(argv)
    keys = [k for k in emblems.EMBLEMS if (a.src / f"{k}.svg").is_file()]
    a.dest.mkdir(parents=True, exist_ok=True)
    for k in keys:
        for ext in ("svg", "png", "webp"):
            shutil.copyfile(a.src / f"{k}.{ext}", a.dest / f"{k}.{ext}")
    (a.dest / "index.html").write_text(page(keys, (512, 160, 96, 48), "Puzzled 2026 emblems (SVG)", "svg", BGS))
    (a.dest / "index-webp.html").write_text(page(keys, (512, 160, 96, 48), "Puzzled 2026 emblems (WebP 512)", "webp",
                                                 BGS))
    for px in (512, 160, 96, 48):
        for bg in BGS:
            for fmt in ("svg", "webp"):
                (a.dest / f"s{px}-{bg[0]}-{fmt}.html").write_text(page(keys, (px,), f"{px} px, {fmt}", fmt, [bg]))
    print(f"contact sheet: {a.dest / 'index.html'} ({len(keys)} emblems)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
