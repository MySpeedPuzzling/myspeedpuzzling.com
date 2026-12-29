"""Tests for refresh_numbers.py: python3 -m unittest discover -s tools/store-metadata/tests (from the repo root)."""

from __future__ import annotations

import contextlib
import datetime
import io
import json
import shutil
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent))
import refresh_numbers as rn  # noqa: E402

REPO = HERE.parents[2]
COPIED = [
    "ios/fastlane/metadata",
    "android/fastlane/metadata/android",
    "docs/features/mobile-apps/store/captions.json",
    "docs/features/mobile-apps/store/storyboard.md",
    "docs/features/mobile-apps/store/launch-plan.md",
    "tools/store-assets/slides.json",
]


def homepage(solve_times: int, puzzles: int, puzzlers: int, brands: int) -> str:
    """The homepage's counters (label first, then the number) and the puzzle database's numbers, one after the other."""
    return (f"<html><body><dl><dt>puzzles solved</dt><dd>{solve_times + 25_000:,}</dd><dt>hours spent puzzling</dt>"
            f"<dd>715,746</dd><dt>puzzlers worldwide</dt><dd>{puzzlers:,}</dd></dl><p>See what everyone is puzzling</p></body></html>\n"
            f"<html><body><div><strong>{puzzles}</strong> puzzles</div><div><strong>{brands}</strong> brands</div>"
            f"<div><strong>31285</strong> puzzles with an EAN barcode</div>"
            f"<div><strong>{solve_times:,}</strong> recorded solve times</div></body></html>")


class RepoCopy(unittest.TestCase):
    """A copy of the listing texts in a temp dir; refresh_numbers.py works on it instead of the repo."""

    def setUp(self) -> None:
        self.tmp = Path(tempfile.mkdtemp())
        for rel in COPIED:
            src, dst = REPO / rel, self.tmp / rel
            dst.parent.mkdir(parents=True, exist_ok=True)
            if src.is_dir():
                shutil.copytree(src, dst, ignore=shutil.ignore_patterns("*.png"))
            else:
                shutil.copy2(src, dst)
        shutil.copy2(rn.NUMBERS, self.tmp / "numbers.json")
        self.saved = (rn.ROOT, rn.NUMBERS)
        rn.ROOT, rn.NUMBERS = self.tmp, self.tmp / "numbers.json"
        self.published = {k: v for k, v in json.loads(rn.NUMBERS.read_text()).items() if k in rn.COUNTERS}

    def tearDown(self) -> None:
        rn.ROOT, rn.NUMBERS = self.saved
        shutil.rmtree(self.tmp)

    def run_main(self, *args: str) -> tuple[int, str]:
        out = io.StringIO()
        argv, sys.argv = sys.argv, ["refresh_numbers.py", *args]
        try:
            with contextlib.redirect_stdout(out):
                code = rn.main()
        finally:
            sys.argv = argv
        return code, out.getvalue()

    def locale_files(self) -> list[Path]:
        return [p for p in rn.target_files() if p.suffix == ".txt" and rn.locale_of(p.relative_to(self.tmp))]


class RefreshEndToEnd(RepoCopy):
    def test_grown_counters_replace_every_old_floor_in_every_locale(self) -> None:
        p = self.published
        grown = {"solve_times": p["solve_times"] + 23_456, "puzzles": p["puzzles"] + 5_100,
                 "puzzlers": p["puzzlers"] + 1_050, "brands": p["brands"] + 150}
        page = self.tmp / "home.html"
        page.write_text(homepage(**grown), encoding="utf-8")

        code, out = self.run_main("--html", str(page))
        self.assertEqual(0, code, out)

        floors = {k: v // rn.COUNTERS[k][1] * rn.COUNTERS[k][1] for k, v in grown.items()}
        saved = json.loads(rn.NUMBERS.read_text())
        self.assertEqual(floors, {k: saved[k] for k in rn.COUNTERS})
        self.assertEqual(datetime.date.today().isoformat(), saved[rn.CHECKED_ON])

        for path in self.locale_files():
            text = path.read_text(encoding="utf-8")
            for name, old in p.items():
                self.assertEqual(0, rn.count_number(text, old), f"old {name} {old} left in {path}")
        for line, is_caption in rn.caption_lines(self.tmp / COPIED[2]):
            if is_caption:
                for name, old in p.items():
                    self.assertEqual(0, rn.count_number(line, old), f"old {name} left in captions: {line}")
        slides = json.loads((self.tmp / COPIED[5]).read_text(encoding="utf-8"))
        for loc in rn.LOCALES:
            self.assertEqual(1, rn.count_number(slides[loc]["8"]["n"], floors["solve_times"]), f"slide 8 {loc}")
        # the frame that carries the number got the new one
        self.assertIn(rn.fmt(floors["solve_times"]), (self.tmp / COPIED[2]).read_text(encoding="utf-8"))
        self.assertEqual([], rn.verify())

    def test_play_files_keep_no_trailing_newline(self) -> None:
        page = self.tmp / "home.html"
        p = self.published
        page.write_text(homepage(p["solve_times"] + 10_000, p["puzzles"], p["puzzlers"], p["brands"]), "utf-8")
        self.assertEqual(0, self.run_main("--html", str(page))[0])
        full = self.tmp / "android/fastlane/metadata/android/en-US/full_description.txt"
        self.assertFalse(full.read_bytes().endswith(b"\n"))

    def test_lower_counter_writes_nothing(self) -> None:
        page = self.tmp / "home.html"
        p = self.published
        page.write_text(homepage(p["solve_times"] - 1, p["puzzles"], p["puzzlers"], p["brands"]), "utf-8")
        before = rn.NUMBERS.read_text()
        with self.assertRaises(SystemExit):
            self.run_main("--html", str(page))
        self.assertEqual(before, rn.NUMBERS.read_text())

    def test_a_counter_that_doubled_writes_nothing(self) -> None:
        page = self.tmp / "home.html"
        p = self.published
        page.write_text(homepage(p["solve_times"], p["puzzles"], p["puzzlers"] * 60, p["brands"]), "utf-8")
        before = rn.NUMBERS.read_text()
        with self.assertRaises(SystemExit):
            self.run_main("--html", str(page))
        self.assertEqual(before, rn.NUMBERS.read_text())

    def test_the_hours_next_to_the_puzzlers_are_not_read(self) -> None:
        p = self.published
        self.assertEqual(p, rn.read_counters(rn.page_text(homepage(**p))))

    def test_check_reports_without_writing(self) -> None:
        page = self.tmp / "home.html"
        p = self.published
        page.write_text(homepage(p["solve_times"] + 10_000, p["puzzles"], p["puzzlers"], p["brands"]), "utf-8")
        before = rn.NUMBERS.read_text()
        code, out = self.run_main("--check", "--html", str(page))
        self.assertEqual(1, code)
        self.assertIn("update due", out)
        self.assertEqual(before, rn.NUMBERS.read_text())


class Verify(RepoCopy):
    def test_repo_texts_pass(self) -> None:
        self.assertEqual([], rn.verify())

    def test_a_locale_missing_a_number_fails(self) -> None:
        path = self.tmp / "ios/fastlane/metadata/de-DE/promotional_text.txt"
        old = rn.fmt(self.published["solve_times"])
        path.write_text(path.read_text(encoding="utf-8").replace(old, "viele"), encoding="utf-8")
        problems = rn.verify()
        self.assertEqual(1, len(problems), problems)
        self.assertIn("promotional_text.txt", problems[0])

    def test_a_number_with_a_comma_fails(self) -> None:
        path = self.tmp / "ios/fastlane/metadata/en-US/promotional_text.txt"
        old = self.published["solve_times"]
        path.write_text(path.read_text(encoding="utf-8").replace(rn.fmt(old), f"{old:,}"), encoding="utf-8")
        self.assertEqual(1, len(rn.verify()))

    def test_numbers_are_written_as_on_the_site(self) -> None:
        self.assertEqual("1900", rn.fmt(1_900))
        self.assertEqual("99000", rn.fmt(99_000))
        self.assertEqual("610\u00a0000", rn.fmt(610_000))

    def test_a_plain_space_counts_and_becomes_a_no_break_one(self) -> None:
        self.assertEqual(1, rn.count_number("610 000 temps", 610_000))
        self.assertEqual(("620\u00a0000 temps", 1), rn.replace_number("610 000 temps", 610_000, 620_000))

    def test_number_inside_a_bigger_number_is_not_matched(self) -> None:
        self.assertEqual(0, rn.count_number("11900 brands", 1_900))
        self.assertEqual(1, rn.count_number("1900+ brands", 1_900))


class MaxAge(RepoCopy):
    def write_checked_on(self, day: datetime.date | None) -> None:
        data = json.loads(rn.NUMBERS.read_text())
        data.pop(rn.CHECKED_ON, None)
        if day:
            data[rn.CHECKED_ON] = day.isoformat()
        rn.NUMBERS.write_text(json.dumps(data))

    def test_fresh_passes_old_and_missing_fail(self) -> None:
        today = datetime.date.today()
        self.write_checked_on(today - datetime.timedelta(days=10))
        self.assertEqual(0, self.run_main("--max-age", "35")[0])
        self.write_checked_on(today - datetime.timedelta(days=40))
        self.assertEqual(1, self.run_main("--max-age", "35")[0])
        self.write_checked_on(None)
        self.assertEqual(1, self.run_main("--max-age", "35")[0])


if __name__ == "__main__":
    unittest.main()
