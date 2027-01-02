"""The screenshots behind the store pictures, taken from the real apps (README "Take the screenshots").

    capture.py ios build                      build the app with the screenshot hook, install it (production + sandbox)
    capture.py ios open [--app sandbox]       open it by hand, to sign in once
    capture.py ios shoot [--locales en ..] [--names year ..]
    capture.py ios language --locales cs [--app sandbox]     the signed-in account's language, see LANGUAGE
    capture.py ipad build | open | shoot | language      the same on a 13" iPad
    capture.py android build | open | shoot | language   the same on an emulator

The screenshots go to captures/<platform>/ (gitignored: they show real players, and the repository is public).
"""
import argparse
import json
import os
import plistlib
import re
import shutil
import subprocess
import sys
import time
from pathlib import Path
from urllib.parse import quote, unquote

import numpy as np
from PIL import Image

import pages

ROOT = Path(__file__).resolve().parents[3]
WORK = ROOT / "tools/store-assets/out/capture"  # gitignored
CAPTURES = ROOT / "tools/store-assets/captures"  # gitignored
SITE = {"production": "https://myspeedpuzzling.com", "sandbox": "https://sandbox.myspeedpuzzling.com"}
APP = {"production": "com.myspeedpuzzling.app", "sandbox": "com.myspeedpuzzling.sandboxshots"}
# The apps show every page in the language of the signed-in account, whatever the address says. So before the pictures of a
# language the account is switched to it, as its own menu does - and back to what it was after the last one
LANGUAGE = "fetch('/native/%s/language',{method:'POST',credentials:'same-origin'}).then(function(r){return window.__language=r.status})"


def run(*cmd, **kw) -> str:
    r = subprocess.run([str(c) for c in cmd], capture_output=True, text=True, **kw)
    if r.returncode:
        sys.exit(f"{' '.join(str(c) for c in cmd[:4])} .. failed:\n{(r.stdout + r.stderr)[-2500:]}")
    return r.stdout


class IOS:
    size = (1320, 2868)
    hook = "MSP_STORE_SHOTS"
    simulator, model = "msp-store-shots", "iPhone 18 Pro Max"

    def __init__(self, device: str | None):
        self.name = device or self.simulator

    @property
    def udid(self) -> str:
        found = re.findall(rf"^\s+(.+?) \(([0-9A-F-]{{36}})\)", run("xcrun", "simctl", "list", "devices", "available"), re.M)
        hits = [u for n, u in found if self.name in (n, u)]
        return hits[0] if hits else run("xcrun", "simctl", "create", self.name, self.model).strip()

    def boot(self) -> str:
        u = self.udid
        subprocess.run(["xcrun", "simctl", "boot", u], capture_output=True)  # fails when it already runs
        run("xcrun", "simctl", "bootstatus", u, "-b")
        run("xcrun", "simctl", "status_bar", u, "override", "--time", "9:41", "--dataNetwork", "wifi", "--wifiBars", "3",
            "--cellularMode", "active", "--cellularBars", "4", "--batteryState", "charged", "--batteryLevel", "100")
        run("xcrun", "simctl", "ui", u, "appearance", "light")
        return u

    def build(self) -> None:
        run("xcodegen", "generate", cwd=ROOT / "ios")
        run("nice", "xcodebuild", "-project", "MySpeedPuzzling.xcodeproj", "-scheme", "MySpeedPuzzling", "-configuration", "Release",
            "-destination", "generic/platform=iOS Simulator", "-derivedDataPath", WORK / "ios", "CODE_SIGN_IDENTITY=-",
            "MSP_SENTRY_DSN=", f"SWIFT_ACTIVE_COMPILATION_CONDITIONS=$(inherited) {self.hook}", "build", cwd=ROOT / "ios")
        app = WORK / "ios/Build/Products/Release-iphonesimulator/MySpeedPuzzling.app"
        # The sandbox's app: the same build under its own id, without the widget (its id would no longer match)
        sandbox = WORK / "sandbox/MySpeedPuzzling.app"
        shutil.rmtree(sandbox.parent, ignore_errors=True)
        shutil.copytree(app, sandbox, symlinks=True)
        shutil.rmtree(sandbox / "PlugIns", ignore_errors=True)
        info = plistlib.loads((sandbox / "Info.plist").read_bytes())
        info |= {"CFBundleIdentifier": APP["sandbox"], "MSPBaseURL": SITE["sandbox"]}
        (sandbox / "Info.plist").write_bytes(plistlib.dumps(info, fmt=plistlib.FMT_BINARY))
        run("codesign", "--force", "--deep", "-s", "-", sandbox)
        u = self.boot()
        for a in (app, sandbox):
            run("xcrun", "simctl", "install", u, a)

    def open(self, app: str) -> None:
        run("open", "-a", "Simulator")
        run("xcrun", "simctl", "launch", "--terminate-running-process", self.boot(), APP[app])

    def language(self, app: str, code: str) -> str:
        u = self.boot()
        documents = Path(run("xcrun", "simctl", "get_app_container", u, APP[app], "data").strip()) / "Documents"
        (documents / "shot-ready").unlink(missing_ok=True)
        env = {"TAB": "1", "URL": SITE[app] + "/en/puzzle", "WAIT_JS": "performance.now()>3000", "JS": LANGUAGE % code, "PROBE": "window.__language"}
        run("xcrun", "simctl", "launch", "--terminate-running-process", u, APP[app],
            env=os.environ | {f"SIMCTL_CHILD_MSP_SHOT_{k}": v for k, v in env.items()})
        for _ in range(60):
            if (documents / "shot-ready").exists():
                return (documents / "shot-probe").read_text()
            time.sleep(1)
        sys.exit(f"{app}: the app never reported back")

    def shoot(self, name: str, code: str, out: Path) -> str:
        u, p = self.device, pages.ios(name, code)
        documents = Path(run("xcrun", "simctl", "get_app_container", u, APP[p.app], "data").strip()) / "Documents"
        ready, probe = documents / "shot-ready", documents / "shot-probe"
        ready.unlink(missing_ok=True)
        for other in APP.values():  # started over a running app, the status bar shows a way back to it
            subprocess.run(["xcrun", "simctl", "terminate", u, other], capture_output=True)
        env = {"TAB": str(p.tab), "URL": SITE[p.app] + quote(p.path, safe="/?&=,-%"), "WAIT_JS": p.ready,
               "JS": pages.QUIET + "try{" + p.script + "\nwindow.__done=1}catch(e){window.__done=String(e)}",
               "PROBE": f"window.__done===1?({p.probe}):'FAILED '+window.__done"}
        run("xcrun", "simctl", "launch", "--terminate-running-process", u, APP[p.app], "-AppleLanguages", f"({code})",
            "-AppleLocale", "en_US" if code == "en" else code, env=os.environ | {f"SIMCTL_CHILD_MSP_SHOT_{k}": v for k, v in env.items()})
        for _ in range(120):
            if ready.exists():
                break
            time.sleep(1)
        else:
            sys.exit(f"{code}/{name}: the app never reported back - was it built with `capture.py ios build`?")
        answer = unquote(probe.read_text())
        if answer.startswith("/") and answer != p.path.split("?")[0]:
            sys.exit(f"{code}/{name}: the app shows {answer} - signed in? (capture.py ios open)")
        if ready.read_text() == "60" or answer.startswith(("FAILED", "ERR", "nil")):
            sys.exit(f"{code}/{name}: the page has not what the picture needs - {answer}. Signed in? Otherwise the page changed: pages.py")
        run("xcrun", "simctl", "io", u, "screenshot", out)
        if name == "board-rows":
            return self.board(json.loads(probe.read_text()), out)
        return answer

    @staticmethod
    def board(rows: list[list[str]], shot: Path) -> str:
        """The leaderboard tile of slide 3: first name, time without the hours, the face cut out of the screenshot."""
        folder, people, im = shot.parent.parent, [], Image.open(shot).convert("RGB")
        a = np.asarray(im).astype(int)
        frame = (a[..., 0] > 240) & (a[..., 1] < 20) & (a[..., 2] > 240)  # pages.py FACES
        lines = np.flatnonzero(frame.sum(axis=1) > 60)  # the frames' top and bottom sides
        sides = np.split(lines, np.flatnonzero(np.diff(lines) > 1) + 1)
        if len(rows) != 3 or len(sides) != 6:
            sys.exit(f"{shot}: the first three faces of the leaderboard are not all in the picture")
        for i, (name, spent) in enumerate(rows):
            top, bottom = sides[2 * i][-1] + 1, sides[2 * i + 1][0]
            across = np.flatnonzero(frame[(top + bottom) // 2])
            gap = np.flatnonzero(np.diff(across) > 1)[0]
            im.crop((across[gap] + 1, top, across[gap + 1], bottom)).save(folder / f"face{i}.png")
            people.append([name.split()[0], re.sub(r"^00:", "", spent), f"face{i}.png"])
        (folder / "board.json").write_text(json.dumps(people, ensure_ascii=False), "utf-8")
        shot.unlink()
        return "board.json: " + ", ".join(f"{name} {spent}" for name, spent, _ in people)

    def start(self) -> None:
        self.device = self.boot()


class IPad(IOS):
    """Upright and over the whole screen, as Apple's 13" size wants it. The same pages as on the iPhone"""
    size = (2064, 2752)
    simulator, model = "msp-store-shots-ipad", "iPad Pro 13-inch (M5)"


class Android:
    size = (1080, 2400)
    ports = {"production": 9333, "sandbox": 9334}
    locale = dict(en="en-US", cs="cs-CZ", de="de-DE", es="es-ES", fr="fr-FR", ja="ja-JP")

    def __init__(self, device: str | None):
        home = os.environ.get("ANDROID_HOME") or "/opt/homebrew/share/android-commandlinetools"
        self.serial, self.sdk = device or "emulator-5554", Path(home)
        self.bin = shutil.which("adb") or str(self.sdk / "platform-tools/adb")

    def adb(self, *a) -> str:
        return subprocess.run([self.bin, "-s", self.serial, *a], capture_output=True, text=True).stdout

    def build(self) -> None:
        apk = ROOT / "android/app/build/outputs/apk/release/app-release.apk"
        for app in APP:
            run("nice", "./gradlew", "-q", ":app:assembleRelease", "-Pmsp.storeShots=true", f"-Pmsp.applicationId={APP[app]}",
                f"-Pmsp.releaseBaseUrl={SITE[app]}", cwd=ROOT / "android", env=os.environ | {"ANDROID_HOME": str(self.sdk)})
            WORK.mkdir(parents=True, exist_ok=True)
            shutil.move(apk, WORK / f"{app}.apk")
            print(run(self.bin, "-s", self.serial, "install", "-r", WORK / f"{app}.apk").strip())

    def open(self, app: str) -> None:
        self.adb("shell", "am", "start", "-n", f"{APP[app]}/com.myspeedpuzzling.app.MainActivity")

    def start(self) -> None:
        if "1080x2400" not in self.adb("shell", "wm", "size"):
            sys.exit(f"{self.serial}: no emulator with a 1080 x 2400 screen runs there")

    def script(self, port: int, part: str, wait: int, js: str) -> str:
        return run("node", Path(__file__).with_name("webview.mjs"), "run", port, part, wait, input=js).strip()

    def language(self, app: str, code: str) -> str:
        return self.script(self.connect(app, code), SITE[app].split("//")[1], 2500, LANGUAGE % code)

    def connect(self, site: str, code: str) -> int:
        """Starts the app anew, in this language, and opens the way to its pages"""
        app, port = APP[site], self.ports[site]
        self.adb("shell", "am", "force-stop", app)
        self.adb("shell", "cmd", "locale", "set-app-locales", app, "--locales", self.locale[code])
        self.open(site)
        time.sleep(5)
        for _ in range(30):
            pid = self.adb("shell", "pidof", app).strip()
            if pid and f"webview_devtools_remote_{pid}" in self.adb("shell", "cat", "/proc/net/unix"):
                break
            time.sleep(1)
        else:
            sys.exit(f"{app} opens no DevTools port - was it built with `capture.py android build`?")
        self.adb("forward", f"tcp:{port}", f"localabstract:webview_devtools_remote_{pid}")
        return port

    def shoot(self, name: str, code: str, out: Path) -> str:
        p = pages.android(name, code)
        app, port, host = APP[p.app], self.connect(p.app, code), SITE[p.app].split("//")[1]
        path = quote(p.path, safe="/?&=,-%")
        # The sandbox's welcome page: pressed by hand, the app shows "Not available" over the pages until its next start
        if "welcome" in self.script(port, host, 2500, "document.querySelector('form[action$=\"/sandbox/enter\"]')?'welcome':1"):
            sys.exit(f"{code}/{name}: press Enter on the sandbox's welcome page first (capture.py android open --app sandbox)")
        # Then the page itself; the bell's number goes
        self.script(port, host, 1500, f"Turbo.visit('{path}');1")
        answer = self.script(port, path.split("?")[0], p.wait, "(function(){" + pages.QUIET + f"var at=decodeURIComponent(location.pathname);if(at!=={json.dumps(p.path.split('?')[0])})"
                             "throw new Error('the app shows '+at+' - signed in? (capture.py android open)');" + "document.querySelectorAll('[id^=native-nav-badge-]')"
                             ".forEach(function(e){var c=e.cloneNode();c.setAttribute('value','0');e.replaceWith(c)});" + p.script
                             + f"return {pages.WHERE}}})()")
        if answer in ("false", "null", "undefined", ""):
            sys.exit(f"{code}/{name}: the page has not what the picture needs. Signed in? Otherwise the page changed: pages.py")
        time.sleep(p.settle)
        front = re.search(r"topResumedActivity=.*? (\S+)/", self.adb("shell", "dumpsys", "activity", "activities"))
        if not front or front[1] != app:
            sys.exit(f"{code}/{name}: {front[1] if front else 'nothing'} is in front on {self.serial}, not {app}")
        out.write_bytes(subprocess.run([self.bin, "-s", self.serial, "exec-out", "screencap", "-p"], capture_output=True).stdout)
        if p.own_picture:
            page = out.with_suffix(".page.png")
            run("node", Path(__file__).with_name("webview.mjs"), "shot", port, page)
            screen, inner = Image.open(out).convert("RGB"), Image.open(page).convert("RGB")
            screen.paste(inner.crop((0, 0, 1080, inner.height)), (0, 300))  # under the status bar and the app's bar
            screen.save(out)
            page.unlink()
        return answer


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("platform", choices=("ios", "ipad", "android"))
    ap.add_argument("action", choices=("build", "open", "shoot", "language"))
    ap.add_argument("--device", help="simulator name or udid (created when missing: msp-store-shots, msp-store-shots-ipad); adb serial (emulator-5554)")
    ap.add_argument("--app", choices=tuple(APP), default="production")
    ap.add_argument("--out", type=Path)
    ap.add_argument("--locales", nargs="*", choices=pages.LOCALES, default=pages.LOCALES)
    ap.add_argument("--names", nargs="*")
    ap.add_argument("--again", action="store_true", help="also take the ones that are there already")
    a = ap.parse_args()
    device = {"ios": IOS, "ipad": IPad, "android": Android}[a.platform](a.device)
    if a.action == "build":
        return device.build()
    if a.action == "open":
        return device.open(a.app)
    if a.action == "language":
        if len(a.locales) != 1:
            sys.exit("language: --locales with one language")
        answer = device.language(a.app, a.locales[0])
        return print(f"{a.app}: {a.locales[0]}") if answer == "200" else sys.exit(f"{a.app}: not switched - {answer}")
    folder = a.out or CAPTURES / a.platform
    device.start()
    wanted = [(code, name) for code in a.locales for name in a.names or pages.NAMES[a.platform]]
    if a.platform == "ios" and not a.names:
        wanted.insert(0, (a.locales[0], "board-rows"))  # once: the tile is the same in every language
    for code, name in wanted:
        out = folder / code / f"{name}.png"
        done = folder / "board.json" if name == "board-rows" else out
        if done.exists() and not a.again and not a.names:
            continue  # taken before: a stopped run goes on where it was
        out.parent.mkdir(parents=True, exist_ok=True)
        print(f"{code}/{name}: {device.shoot(name, code, out)}", flush=True)
        if out.exists():
            if Image.open(out).size != device.size:
                sys.exit(f"{out}: {Image.open(out).size}, the pictures need {device.size}")


if __name__ == "__main__":
    main()
