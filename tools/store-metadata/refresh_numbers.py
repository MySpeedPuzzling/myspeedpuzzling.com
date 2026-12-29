#!/usr/bin/env python3
"""
Keeps the big numbers in the store listings and screenshot captions true - run it monthly and before every release
(runbook: docs/features/mobile-apps/store/updating-listings.md).

    python3 tools/store-metadata/refresh_numbers.py            # read the counters, update the texts if they grew
    python3 tools/store-metadata/refresh_numbers.py --check    # only report (exit 1 when an update is due)
    python3 tools/store-metadata/refresh_numbers.py --html home.html puzzle.html   # saved pages instead of fetching
    python3 tools/store-metadata/refresh_numbers.py --verify   # offline: every locale carries the published numbers
    python3 tools/store-metadata/refresh_numbers.py --max-age 35       # offline: exit 1 when the last check is older

Source: the public counters on the production homepage and puzzle database (SOURCE_URLS - plain GETs, the pages every
visitor sees; never a headless browser, never the database). When the bot protection refuses them (403), save both
pages from a signed-out browser and pass them with --html. The listings show **rounded-down floors**
("590,000+ solve times"), so a number stays true until the next refresh and only ever moves up:

    counter       label (page)                          step    e.g. 593,171 -> 590,000
    solve_times   "recorded solve times" (/puzzle)      10,000
    puzzles       "puzzles" before brands (/puzzle)      1,000
    puzzlers      "puzzlers worldwide" (homepage)        1,000
    brands        "brands" (/puzzle)                       100

The published floors live in numbers.json next to this script, with "checked_on" = the day the counters were last
read (written by every run without --check, also when nothing changed - --max-age reads it). On an increase every
occurrence of the old floor is replaced, written like every number on the site (src/Value/PlainNumber.php), the same in every
locale: never a comma or a dot between the thousands, "49000", from 100000 on a no-break space, "590 000" (a plain or narrow space
is found too and becomes a no-break one). The places: the App Store /
Google Play metadata (ios/fastlane/metadata, android/fastlane/metadata/android, the review notes), in
docs/features/mobile-apps/store/captions.json and in the storyboard and launch-plan drafts, then numbers.json is
updated. Captured screenshots are not touched: re-render the frames whose caption changed (09-solve-times), then run
check.py and --verify.

--verify (offline, CI) fails when a store field or caption carries a published number in some locales but not in the
others - a hand-typed number, one with a comma or a dot, a translation that dropped it - because such an
occurrence would silently stay behind on the next refresh.

Fails closed: a non-200 answer, a counter it cannot find, or a counter lower than the published floor (a parse slip,
or data removed) stops it without writing anything. Standard library only.
"""

from __future__ import annotations

import argparse
import datetime
import html
import json
import re
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
NUMBERS = Path(__file__).resolve().parent / "numbers.json"
# The homepage ("puzzlers worldwide") and the puzzle database as a guest sees it ("recorded solve times", puzzles, brands).
# Never the homepage's "puzzles solved": it counts every member of a pair or team, so it is higher than the number of
# recorded solve times the listings claim.
SOURCE_URLS = ("https://myspeedpuzzling.com/en", "https://myspeedpuzzling.com/en/puzzle")
CHECKED_ON = "checked_on"


def targets() -> list[Path]:
    return [
        ROOT / "ios/fastlane/metadata",
        ROOT / "android/fastlane/metadata/android",
        ROOT / "docs/features/mobile-apps/store/captions.json",
        ROOT / "tools/store-assets/slides.json",
        ROOT / "docs/features/mobile-apps/store/storyboard.md",
        ROOT / "docs/features/mobile-apps/store/launch-plan.md",
    ]


NUM = r"(\d[\d\s,.  ]*\d|\d)"
COUNTERS = {
    # name: (regex on the homepage text, floor step)
    "solve_times": (NUM + r"\+?\s*recorded solve times", 10_000),
    "puzzles": (NUM + r"\+?\s*puzzles\s+" + NUM + r"\+?\s*brands", 1_000),
    # The homepage counters write the label first: "puzzlers worldwide 12,994" (the number before it counts hours)
    "puzzlers": (r"puzzlers worldwide\s+" + NUM, 1_000),
    "brands": (NUM + r"\+?\s*brands", 100),
}

# The locales of the metadata folders, the captions and the slides
LOCALES = ("en", "cs", "de", "es", "fr", "ja")
GROUPING_FROM = 100_000
NO_BREAK_SPACE = "\u00a0"
# What may stand between the thousands of a number typed by hand: a plain, no-break or narrow no-break space
SPACES = " \u00a0\u202f"


def locale_of(path: Path) -> str | None:
    for part in path.parts:
        head = part.split("-")[0].lower()
        if head in LOCALES:
            return head
    return None


def fmt(value: int) -> str:
    """As the site writes it (src/Value/PlainNumber.php)"""
    return str(value) if value < GROUPING_FROM else f"{value:,}".replace(",", NO_BREAK_SPACE)


def number_pattern(value: int) -> str:
    """The value as the listings write it, not glued to other digits ("1900" inside "11900" must not match)"""
    groups = [str(value)] if value < GROUPING_FROM else f"{value:,}".split(",")
    return r"(?<![\d.,])" + f"[{SPACES}]".join(groups) + r"(?!\d)"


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
    pages = []
    for url in SOURCE_URLS:
        req = urllib.request.Request(url, headers={
            "User-Agent": "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) "
                          "Chrome/131.0 Safari/537.36",
            "Accept-Language": "en"})
        with urllib.request.urlopen(req, timeout=30) as r:
            if r.status != 200:
                raise SystemExit(f"{url} answered {r.status}; nothing written")
            pages.append(r.read().decode("utf-8"))
    return "\n".join(pages)


def target_files() -> list[Path]:
    files = []
    for t in targets():
        files += [t] if t.is_file() else sorted(p for p in t.rglob("*.txt") if "images" not in p.parts)
    return files


def replace_number(text: str, old: int, new: int) -> tuple[str, int]:
    return re.subn(number_pattern(old), fmt(new), text)


def count_number(text: str, value: int) -> int:
    return len(re.findall(number_pattern(value), text))


def caption_lines(path: Path) -> list[tuple[str, bool]]:
    """(line, is it a caption) - a caption line starts with its locale key."""
    lines = path.read_text(encoding="utf-8").splitlines(keepends=True)
    return [(line, bool((m := re.match(r'\s*"([a-z]{2})": \{', line)) and m.group(1) in LOCALES)) for line in lines]


def update_captions(path: Path, changes: dict[str, tuple[int, int]], write: bool) -> int:
    """Line by line, so the file keeps its one-line-per-locale layout."""
    count, out = 0, []
    for line, is_caption in caption_lines(path):
        if is_caption:
            for old, new in changes.values():
                line, n = replace_number(line, old, new)
                count += n
        out.append(line)
    json.loads("".join(out))  # still valid JSON
    if write and count:
        path.write_text("".join(out), encoding="utf-8")
    return count


def update_slides(path: Path, changes: dict[str, tuple[int, int]]) -> int:
    """The App Store slides: locale -> slide -> texts (tools/store-assets/slides.py)."""
    data, count = json.loads(path.read_text(encoding="utf-8")), 0
    for loc, texts in data.items():
        for slide in texts.values() if loc in LOCALES else ():
            for key in slide:
                for old, new in changes.values():
                    slide[key], n = replace_number(slide[key], old, new)
                    count += n
    if count:
        path.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    return count


def load_published() -> dict:
    return json.loads(NUMBERS.read_text())


def save_published(published: dict) -> None:
    published[CHECKED_ON] = datetime.date.today().isoformat()
    NUMBERS.write_text(json.dumps(published, indent=2) + "\n")


def verify() -> list[str]:
    """Every published floor appears the same number of times in every locale of a field / caption."""
    published = {k: v for k, v in load_published().items() if k in COUNTERS}
    groups: dict[str, dict[str, tuple[int, ...]]] = {}
    for path in target_files():
        rel = path.relative_to(ROOT)
        if path.suffix == ".json":
            data = json.loads(path.read_text(encoding="utf-8"))
            if path.name == "slides.json":
                for loc in LOCALES:
                    for n, slide in data[loc].items():
                        groups.setdefault(f"slides.json {n}", {})[loc] = tuple(
                            count_number(" ".join(slide.values()), v) for v in published.values())
                continue
            frames = list(data.get("frames", [])) + ([data["feature_graphic"]] if "feature_graphic" in data else [])
            for frame in frames:
                for loc, entry in frame.get("captions", {}).items():
                    if loc not in LOCALES:
                        continue
                    text = entry.get("headline", "") + " " + entry.get("subline", "")
                    counts = tuple(count_number(text, v) for v in published.values())
                    groups.setdefault(f"captions.json {frame.get('id', '?')}", {})[loc] = counts
            continue
        loc = locale_of(rel)
        if loc is None or rel.suffix != ".txt":
            continue  # review notes, drafts: not per locale
        text = path.read_text(encoding="utf-8")
        counts = tuple(count_number(text, v) for v in published.values())
        store = "ios" if rel.parts[0] == "ios" else "android"
        groups.setdefault(f"{store} {rel.name}", {})[rel.parent.name] = counts

    problems = []
    names = list(published)
    for group, by_locale in sorted(groups.items()):
        if len(set(by_locale.values())) <= 1:
            continue
        detail = "; ".join(
            f"{loc}: " + ", ".join(f"{n}×{c}" for n, c in zip(names, counts) if c) if any(counts) else f"{loc}: none"
            for loc, counts in sorted(by_locale.items()))
        problems.append(f"{group}: the published numbers differ between locales ({detail}) - write each one as "
                        f"numbers.json has it, without a comma or a dot, in every locale")
    return problems


def max_age(days: int) -> int:
    checked = load_published().get(CHECKED_ON)
    if not checked:
        print(f"numbers.json has no '{CHECKED_ON}' date - run refresh_numbers.py")
        return 1
    age = (datetime.date.today() - datetime.date.fromisoformat(checked)).days
    if age > days:
        print(f"the numbers were last checked {checked} ({age} days ago, limit {days}) - run refresh_numbers.py")
        return 1
    print(f"the numbers were last checked {checked} ({age} days ago, limit {days})")
    return 0


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--check", action="store_true", help="report only, write nothing")
    ap.add_argument("--html", type=Path, nargs="+",
                    help="read these saved pages (the homepage and /en/puzzle, signed out) instead of fetching them")
    ap.add_argument("--verify", action="store_true", help="offline: the published numbers appear alike in every locale")
    ap.add_argument("--max-age", type=int, metavar="DAYS", help="offline: exit 1 when the last check is older")
    a = ap.parse_args()

    if a.verify or a.max_age is not None:
        status = 0
        if a.verify:
            problems = verify()
            for p in problems:
                print(f"ERROR: {p}")
            print(f"verify: {len(problems)} problem(s)")
            status |= 1 if problems else 0
        if a.max_age is not None:
            status |= max_age(a.max_age)
        return status

    raw = "\n".join(p.read_text(encoding="utf-8") for p in a.html) if a.html else fetch()
    live = read_counters(page_text(raw))
    published = load_published()
    changes: dict[str, tuple[int, int]] = {}
    for name, value in live.items():
        step = COUNTERS[name][1]
        floor = value // step * step
        old = published[name]
        print(f"{name:12} live {value:>9,}  floor {floor:>9,}  published {old:>9,}")
        if floor < old:
            raise SystemExit(f"'{name}' floor {floor:,} is below the published {old:,} - check the homepage by hand; "
                             "nothing written")
        if floor > old * 2:
            # 2026-12-13: a homepage redesign moved the labels and the hours counter was read as 715,746 puzzlers
            raise SystemExit(f"'{name}' floor {floor:,} is over twice the published {old:,} - is this the right counter? "
                             "Check the pages by hand; nothing written")
        if floor > old:
            changes[name] = (old, floor)
    if not changes:
        print("all numbers current")
        if not a.check:
            save_published(published)  # records the check (--max-age)
        return 0
    if a.check:
        print("update due: " + ", ".join(f"{k} {o:,} -> {n:,}" for k, (o, n) in changes.items()))
        return 1

    total = 0
    for path in target_files():
        if path.suffix == ".json":
            total += update_slides(path, changes) if path.name == "slides.json" else update_captions(path, changes, write=True)
            continue
        text = original = path.read_text(encoding="utf-8")
        for old, new in changes.values():
            text, n = replace_number(text, old, new)
            total += n
        if text != original:
            path.write_text(text, encoding="utf-8")  # keeps a missing trailing newline missing (Play files)
            print(f"  updated {path.relative_to(ROOT)}")
    for name, (_, new) in changes.items():
        published[name] = new
    save_published(published)
    print(f"{total} replacements; re-render the frames whose caption changed, then run check.py and --verify")
    return 0


if __name__ == "__main__":
    sys.exit(main())
