"""Tests for diff_listing.py: python3 -m unittest discover -s tools/store-metadata/tests (from the repo root)."""

from __future__ import annotations

import shutil
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent))
import diff_listing  # noqa: E402
from check import ANDROID, IOS  # noqa: E402


class DiffListing(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = Path(tempfile.mkdtemp())

    def tearDown(self) -> None:
        shutil.rmtree(self.tmp)

    def test_identical_download_with_trailing_newlines_is_unchanged(self) -> None:
        for locale_dir in IOS.iterdir():
            if not locale_dir.is_dir() or locale_dir.name == "review_information":
                continue
            (self.tmp / locale_dir.name).mkdir()
            for f in locale_dir.glob("*.txt"):
                (self.tmp / locale_dir.name / f.name).write_text(f.read_text(encoding="utf-8").strip() + "\n", "utf-8")
        lines, summary = diff_listing.compare("apple", self.tmp)
        self.assertEqual(0, summary["changed"] + summary["new"], lines)
        self.assertGreater(summary["same"], 0)

    def test_changed_and_missing_fields_are_reported(self) -> None:
        (self.tmp / "en-US").mkdir()
        (self.tmp / "en-US" / "title.txt").write_text((ANDROID / "en-US" / "title.txt").read_text("utf-8"), "utf-8")
        (self.tmp / "en-US" / "short_description.txt").write_text("Something else", "utf-8")
        lines, summary = diff_listing.compare("play", self.tmp)
        self.assertEqual(1, summary["changed"])
        self.assertGreaterEqual(summary["new"], 1)  # full_description missing in the store
        self.assertTrue(any("-Something else" in line for line in lines))
        self.assertTrue(any(line.startswith("cs-CZ: not in the store listing") for line in lines))


if __name__ == "__main__":
    unittest.main()
