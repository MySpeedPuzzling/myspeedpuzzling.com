#!/usr/bin/env python3
"""
Compares a listing downloaded from a store with the texts in the repo - the dry run of the listing workflow
(.github/workflows/store-listings.yml, runbook docs/features/mobile-apps/store/updating-listings.md).

    fastlane deliver download_metadata --metadata_path /tmp/asc ...      # App Store (read-only)
    python3 tools/store-metadata/diff_listing.py apple /tmp/asc
    fastlane supply init --metadata_path /tmp/play ...                  # Google Play (read-only)
    python3 tools/store-metadata/diff_listing.py play /tmp/play

Only the fields the repo keeps are compared (check.py's field lists), both sides stripped the way the stores and
fastlane strip them. Prints a unified diff per changed field and a summary; always exits 0 unless the downloaded
folder is missing (it is a report, the upload step decides). Standard library only.
"""

from __future__ import annotations

import difflib
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from check import ANDROID, ANDROID_FIELDS, ANDROID_LOCALES, IOS, IOS_FIELDS, IOS_LOCALES  # noqa: E402

STORES = {
    "apple": (IOS, IOS_LOCALES, list(IOS_FIELDS)),
    "play": (ANDROID, ANDROID_LOCALES, list(ANDROID_FIELDS)),
}


def text(path: Path) -> str | None:
    return path.read_text(encoding="utf-8").strip() if path.is_file() else None


def compare(store: str, downloaded: Path, repo: Path | None = None) -> tuple[list[str], dict[str, int]]:
    default_repo, locales, fields = STORES[store]
    repo = repo or default_repo
    out: list[str] = []
    summary = {"same": 0, "changed": 0, "new": 0}
    for locale in locales:
        if not (downloaded / locale).is_dir():
            out.append(f"{locale}: not in the store listing yet - the upload adds it")
        for field in fields:
            wanted = text(repo / locale / field)
            if wanted is None:
                continue
            current = text(downloaded / locale / field)
            label = f"{locale}/{field}"
            if current == wanted:
                summary["same"] += 1
                continue
            if not current:
                summary["new"] += 1
                out.append(f"{label}: empty in the store, the repo has {len(wanted)} characters")
                continue
            summary["changed"] += 1
            diff = difflib.unified_diff(current.splitlines(), wanted.splitlines(), f"store/{label}", f"repo/{label}",
                                        lineterm="", n=1)
            out.append("\n".join(diff))
    return out, summary


def main() -> int:
    if len(sys.argv) != 3 or sys.argv[1] not in STORES:
        print(__doc__)
        return 2
    downloaded = Path(sys.argv[2])
    if not downloaded.is_dir():
        print(f"{downloaded} does not exist - the download step failed")
        return 1
    lines, summary = compare(sys.argv[1], downloaded)
    for line in lines:
        print(line)
    print(f"\n{sys.argv[1]}: {summary['changed']} field(s) differ, {summary['new']} new, {summary['same']} unchanged")
    return 0


if __name__ == "__main__":
    sys.exit(main())
