"""Tests for check.py's store image checks: python3 -m unittest discover -s tools/store-metadata/tests."""

from __future__ import annotations

import shutil
import struct
import sys
import tempfile
import unittest
import unittest.mock
import zlib
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent))
import check  # noqa: E402


def png(path: Path, width: int, height: int, alpha: bool) -> Path:
    def chunk(kind: bytes, body: bytes) -> bytes:
        return struct.pack(">I", len(body)) + kind + body + struct.pack(">I", zlib.crc32(kind + body))
    color_type, channels = (6, 4) if alpha else (2, 3)
    raw = b"".join(b"\x00" + b"\x80" * (width * channels) for _ in range(height))
    path.write_bytes(b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, color_type, 0, 0, 0))
                     + chunk(b"IDAT", zlib.compress(raw)) + chunk(b"IEND", b""))
    return path


class Images(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = Path(tempfile.mkdtemp())
        check.errors.clear()
        check.warnings.clear()

    def tearDown(self) -> None:
        shutil.rmtree(self.tmp)
        check.errors.clear()
        check.warnings.clear()

    def test_reads_png_size_and_alpha(self) -> None:
        self.assertEqual((40, 20, False), check.image_info(png(self.tmp / "a.png", 40, 20, alpha=False)))
        self.assertEqual((40, 20, True), check.image_info(png(self.tmp / "b.png", 40, 20, alpha=True)))

    def test_apple_screenshot_with_alpha_or_wrong_size_fails(self) -> None:
        check.check_image("ok", png(self.tmp / "ok.png", 1320, 2868, False), check.APPLE_SCREENSHOT_SIZES, False)
        self.assertEqual([], check.errors)
        check.check_image("alpha", png(self.tmp / "al.png", 1320, 2868, True), check.APPLE_SCREENSHOT_SIZES, False)
        check.check_image("size", png(self.tmp / "sz.png", 1080, 1920, False), check.APPLE_SCREENSHOT_SIZES, False)
        self.assertEqual(2, len(check.errors), check.errors)

    def test_the_ipad_set_is_there_in_every_language_or_in_none(self) -> None:
        def problems(ipad: dict[str, int]) -> list[str]:
            shutil.rmtree(self.tmp / "shots", ignore_errors=True)
            check.errors.clear()
            for loc in check.IOS_LOCALES:
                (self.tmp / "shots" / loc).mkdir(parents=True)
                shutil.copy(phone, self.tmp / "shots" / loc / "01.png")
                for n in range(ipad.get(loc, 0)):
                    shutil.copy(pad, self.tmp / "shots" / loc / f"ipad-{n}.png")
            with unittest.mock.patch.object(check, "IOS_SCREENSHOTS", self.tmp / "shots"):
                check.check_images(set())
            return [e for e in check.errors if e.startswith("ios/")]

        phone, pad = png(self.tmp / "p.png", 1320, 2868, False), png(self.tmp / "i.png", 2064, 2752, False)
        self.assertEqual([], problems({}))
        self.assertEqual([], problems({loc: check.IPAD_SLIDES for loc in check.IOS_LOCALES}))
        self.assertEqual(len(check.IOS_LOCALES) - 1, len(problems({"en-US": check.IPAD_SLIDES})))

    def test_play_screenshot_ratio_limit(self) -> None:
        check.check_image("ok", png(self.tmp / "ok.png", 1080, 1920, False), None, False)
        self.assertEqual([], check.errors)
        check.check_image("tall", png(self.tmp / "tall.png", 1080, 2600, False), None, False)
        self.assertEqual(1, len(check.errors), check.errors)


class FrameSets(unittest.TestCase):
    def setUp(self) -> None:
        check.errors.clear()

    def tearDown(self) -> None:
        check.errors.clear()

    def test_frames_without_stores_belong_to_both_sets(self) -> None:
        data = {"frames": [{"id": "01"}, {"id": "02", "stores": ["apple"]}, {"id": "03", "stores": ["play"]}]}
        self.assertEqual(["01", "02"], [f["id"] for f in check.frames_for("apple", data)])
        self.assertEqual(["01", "03"], [f["id"] for f in check.frames_for("play", data)])

    def test_set_sizes_and_store_names_are_checked(self) -> None:
        check.check_frame_sets({"frames": [{"id": f"{n:02d}"} for n in range(1, 9)]
                                + [{"id": "09", "stores": ["apple"]}, {"id": "10", "stores": ["apple"]}]})
        self.assertEqual([], check.errors)
        check.check_frame_sets({"frames": [{"id": f"{n:02d}"} for n in range(1, 10)] + [{"id": "x", "stores": ["ios"]}]})
        self.assertEqual(2, len(check.errors), check.errors)  # 9 Play frames, unknown store name

    def test_the_committed_sets_fit_both_stores(self) -> None:
        import json
        data = json.loads(check.CAPTIONS.read_text(encoding="utf-8"))
        check.check_frame_sets(data)
        self.assertEqual([], check.errors)
        self.assertEqual([], check.frames_for("apple", data))  # the App Store set is slides.json
        self.assertEqual(10, len(check.slides()["en"]))
        self.assertEqual(8, len(check.frames_for("play", data)))


class Slides(unittest.TestCase):
    def setUp(self) -> None:
        self.committed = check.slides()
        check.errors.clear()

    def tearDown(self) -> None:
        check.errors.clear()

    def check(self, data: dict) -> list[str]:
        with unittest.mock.patch.object(check, "slides", return_value=data):
            check.check_slides()
        return check.errors

    def test_the_committed_slides_pass(self) -> None:
        self.assertEqual([], self.check(self.committed))

    def test_largest_only_next_to_its_number_and_the_same_texts_in_every_locale(self) -> None:
        self.committed["en"]["4"]["p"] = "The largest puzzle library"
        del self.committed["cs"]["8"]["n"]
        errors = self.check(self.committed)
        self.assertTrue(any(e.startswith("slides/4/en: banned term 'largest'") for e in errors), errors)
        self.assertIn("slides/cs: not the same slides and texts as en", errors)


if __name__ == "__main__":
    unittest.main()
