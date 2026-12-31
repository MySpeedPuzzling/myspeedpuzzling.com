"""All the screenshots in one go: every language, both phones side by side.

    .venv/bin/python capture/all.py --ios <simulator> --android emulator-5554                  goes on where it was stopped
    .venv/bin/python capture/all.py --ios .. --android .. --locales de ja --names lent         some of them again
    .venv/bin/python capture/all.py --ios .. --android .. --ipad <simulator>                   the 13" iPad as well

The apps show pages in the language of the signed-in account, so both accounts are switched before each language. They are put
back to English at the end, also after an error or Ctrl-C; if that fails, the last line says so. Then: look.py captures
"""
import argparse
import signal
import subprocess
import sys
import threading
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import pages  # noqa: E402

CAPTURES = HERE.parent / "captures"
DEVICES: dict[str, str] = {}
STOPPED = threading.Event()


def command(platform: str, *args: str) -> list[str]:
    return [sys.executable, "-B", str(HERE / "capture.py"), platform, *args, "--device", DEVICES[platform]]


def switch(code: str, sandbox: bool) -> bool:
    """The hero account is one for both phones; the sandbox apps may be signed in as two different people"""
    done = any(subprocess.run(command(p, "language", "--locales", code)).returncode == 0 for p in ("android", "ios"))
    if sandbox:
        for p in ("android", "ios"):
            done = subprocess.run(command(p, "language", "--app", "sandbox", "--locales", code)).returncode == 0 and done
    return done


def wanted(platform: str, code: str, names: list[str] | None) -> list[str]:
    if names:
        return [n for n in pages.NAMES[platform] if n in names]
    left = [n for n in pages.NAMES[platform] if not (CAPTURES / platform / code / f"{n}.png").exists()]
    # The leaderboard tile's rows, once: alike in every language
    return left + ["board-rows"] * (platform == "ios" and code == "en" and not (CAPTURES / "ios/board.json").exists())


def shoot(platform: str, code: str, names: list[str], failed: list[str]) -> None:
    # One by one, so that a page that fails does not take the rest with it
    for name in names:
        if STOPPED.is_set():
            return
        if subprocess.run(command(platform, "shoot", "--locales", code, "--names", name)).returncode:
            failed.append(f"{platform}/{code}/{name}")


def main() -> None:
    known = sorted({n for names in pages.NAMES.values() for n in names})
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--ios", required=True, help="simulator name or udid")
    ap.add_argument("--android", required=True, help="adb serial (emulator-5554)")
    ap.add_argument("--ipad", help="simulator name or udid; without it no iPad pictures")
    ap.add_argument("--locales", nargs="*", choices=pages.LOCALES, default=pages.LOCALES)
    ap.add_argument("--names", nargs="*", choices=known, help="take only these, also when they are there already")
    a = ap.parse_args()
    DEVICES.update(ios=a.ios, android=a.android)
    if a.ipad:
        DEVICES["ipad"] = a.ipad
    sandbox = not a.names or "activity" in a.names
    failed: list[str] = []
    both: list[threading.Thread] = []
    for stop in (signal.SIGINT, signal.SIGTERM):
        signal.signal(stop, lambda *_: sys.exit("stopped"))
    try:
        for code in a.locales:
            todo = {p: wanted(p, code, a.names) for p in DEVICES}
            if not any(todo.values()):
                continue
            if not switch(code, sandbox):
                sys.exit(f"{code}: the account's language was not switched")
            both = [threading.Thread(target=shoot, args=(p, code, todo[p], failed)) for p in DEVICES]
            for t in both:
                t.start()
            for t in both:
                t.join()
    finally:
        # Stopped half way: the picture being taken is finished first, else it would come out in English
        STOPPED.set()
        for t in both:
            if t.is_alive():
                t.join()
        back = switch("en", sandbox)
        print("The accounts are back in English" if back else "NOT BACK IN ENGLISH: switch both accounts by hand", flush=True)
    if failed or not back:
        sys.exit("Failed: " + ", ".join(failed) if failed else 1)


if __name__ == "__main__":
    main()
