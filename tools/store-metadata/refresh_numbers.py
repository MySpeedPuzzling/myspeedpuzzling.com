#!/usr/bin/env python3
"""
Keeps the big numbers in the store listings and screenshot captions true - run it before every release.

    python3 tools/store-metadata/refresh_numbers.py            # read the counters, update the texts if they grew
    python3 tools/store-metadata/refresh_numbers.py --check    # only report (exit 1 when an update is due)
    python3 tools/store-metadata/refresh_numbers.py --html page.html   # use a saved homepage instead of fetching it

Source: the public counters on the production homepage (https://myspeedpuzzling.com/en - one plain GET, the page every
visitor sees; never a headless browser). The listings show **rounded-down floors** ("590,000+ solve times"), so a
number stays true until the next release and only ever moves up:

    counter       homepage label            step    e.g. 593,171 -> 590,000
    solve_times   "recorded solve times"    10,000
    puzzles       "puzzles" (before brands)  5,000
    puzzlers      "puzzlers worldwide"       1,000
    brands        "brands"                     100

The published floors live in numbers.json next to this script. On an increase every occurrence of the old floor,
formatted the way each locale writes it (en 590,000 · cs/fr 590 000 · de/es 590.000 · ja 590,000), is replaced in
the App Store / Google Play metadata (ios/fastlane/metadata, android/fastlane/metadata/android, the review notes), in
docs/features/mobile-apps/store/captions.json and in the storyboard and launch-plan drafts, then numbers.json is updated. Captured screenshots are not touched:
re-render the frames whose caption changed (07-solve-times), then run check.py.

Fails closed: a non-200 answer, a counter it cannot find, or a counter lower than the published floor (a parse slip,
or data removed) stops it without writing anything. Standard library only.
"""

from __future__ import annotations

import argparse
import html
import json
import re
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
NUMBERS = Path(__file__).resolve().parent / "numbers.json"
SOURCE_URL = "https://myspeedpuzzling.com/en"
TARGETS = [
    ROOT / "ios/fastlane/metadata",
    ROOT / "android/fastlane/metadata/android",
    ROOT / "docs/features/mobile-apps/store/captions.json",
    ROOT / "docs/features/mobile-apps/store/storyboard.md",
    ROOT / "docs/features/mobile-apps/store/launch-plan.md",
]

NUM = r"(\d[\d\s,.  ]*\d|\d)"
COUNTERS = {
    # name: (regex on the homepage text, floor step)
    "solve_times": (NUM + r"\+?\s*recorded solve times", 10_000),
    "puzzles": (NUM + r"\+?\s*puzzles\s+" + NUM + r"\+?\s*brands", 5_000),
    "puzzlers": (NUM + r"\+?\s*puzzlers worldwide", 1_000),
    "brands": (NUM + r"\+?\s*brands", 100),
}

# Locale of a metadata folder / captions key -> thousands separator
SEPARATOR = {"en": ",", "cs": " ", "de": ".", "es": ".", "fr": " ", "ja": ","}


def locale_of(path: Path) -> str | None:
    for part in path.parts:
        head = part.split("-")[0].lower()
        if head in SEPARATOR:
            return head
    return None


def fmt(value: int, sep: str) -> str:
    return f"{value:,}".replace(",", sep)


def page_text(raw: str) -> str:
    raw = re.sub(r"<script.*?</script>|<style.*?</style>", " ", raw, flags=re.S)
    return re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", " ", raw)))


def to_int(s: str) -> int:
    return int(re.sub(r"\D", "", s))


def read_counters(text: str) -> dict[str, int]:
    found = {}
    for name, (pattern, _) in COUNTERS.items():
        m = re.search(pattern, text)
        if not m:
            raise SystemExit(f"counter '{name}' not found on the homepage - its wording changed; nothing written")
        found[name] = to_int(m.group(1))
    return found


def fetch() -> str:
    req = urllib.request.Request(SOURCE_URL, headers={
        "User-Agent": "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) "
                      "Chrome/131.0 Safari/537.36",
        "Accept-Language": "en"})
    with urllib.request.urlopen(req, timeout=30) as r:
        if r.status != 200:
            raise SystemExit(f"{SOURCE_URL} answered {r.status}; nothing written")
        return r.read().decode("utf-8")


def target_files() -> list[Path]:
    files = []
    for t in TARGETS:
        files += [t] if t.is_file() else sorted(p for p in t.rglob("*.txt") if "images" not in p.parts)
    return files


def replace_number(text: str, old: str, new: str) -> tuple[str, int]:
    # not glued to other digits ("1,900" inside "11,900" must not match)
    pattern = r"(?<![\d.,])" + re.escape(old) + r"(?![\d])"
    return re.subn(pattern, new, text)


def update_captions(path: Path, changes: dict[str, tuple[int, int]], write: bool) -> int:
    """Line by line, so the file keeps its one-line-per-locale layout: a caption line starts with its locale key."""
    count, out = 0, []
    for line in path.read_text(encoding="utf-8").splitlines(keepends=True):
        m = re.match(r'\s*"([a-z]{2})": \{', line)
        sep = SEPARATOR.get(m.group(1)) if m else None
        if sep:
            for old, new in changes.values():
                line, n = replace_number(line, fmt(old, sep), fmt(new, sep))
                count += n
        out.append(line)
    json.loads("".join(out))  # still valid JSON
    if write and count:
        path.write_text("".join(out), encoding="utf-8")
    return count


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--check", action="store_true", help="report only, write nothing")
    ap.add_argument("--html", type=Path, help="read this saved homepage instead of fetching it")
    a = ap.parse_args()

    raw = a.html.read_text(encoding="utf-8") if a.html else fetch()
    live = read_counters(page_text(raw))
    published = json.loads(NUMBERS.read_text())
    changes: dict[str, tuple[int, int]] = {}
    for name, value in live.items():
        step = COUNTERS[name][1]
        floor = value // step * step
        old = published[name]
        print(f"{name:12} live {value:>9,}  floor {floor:>9,}  published {old:>9,}")
        if floor < old:
            raise SystemExit(f"'{name}' floor {floor:,} is below the published {old:,} - check the homepage by hand; "
                             "nothing written")
        if floor > old:
            changes[name] = (old, floor)
    if not changes:
        print("all numbers current")
        return 0
    if a.check:
        print("update due: " + ", ".join(f"{k} {o:,} -> {n:,}" for k, (o, n) in changes.items()))
        return 1

    total = 0
    for path in target_files():
        if path.suffix == ".json":
            total += update_captions(path, changes, write=True)
            continue
        loc = locale_of(path.relative_to(ROOT))
        seps = [SEPARATOR[loc]] if loc else sorted(set(SEPARATOR.values()))  # review notes: any format
        text = original = path.read_text(encoding="utf-8")
        for old, new in changes.values():
            for sep in seps:
                text, n = replace_number(text, fmt(old, sep), fmt(new, sep))
                total += n
        if text != original:
            path.write_text(text, encoding="utf-8")  # keeps a missing trailing newline missing (Play files)
            print(f"  updated {path.relative_to(ROOT)}")
    for name, (_, new) in changes.items():
        published[name] = new
    NUMBERS.write_text(json.dumps(published, indent=2) + "\n")
    print(f"{total} replacements; re-render the frames whose caption changed, then run check.py")
    return 0


if __name__ == "__main__":
    sys.exit(main())
