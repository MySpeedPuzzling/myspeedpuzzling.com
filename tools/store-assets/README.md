# Store assets (`tools/store-assets`)

Generators for the App Store / Google Play visuals of the mobile apps
([docs/features/mobile-apps](../../docs/features/mobile-apps/README.md)): the app icon, the launch/splash screen, the
Play feature graphic and the store screenshots. Everything is deterministic (Python + shapely draw SVG, `rsvg-convert`
and headless Chrome rasterise). No AI, no network except `fetch-fonts.sh`. Texts come from the copy in
[`docs/features/mobile-apps/store/captions.json`](../../docs/features/mobile-apps/store/captions.json); the storyboard
next to it is the brief. Store art never shows prices, plans or "premium" (README D5).

## Setup (once)

```sh
python3 -m venv tools/store-assets/.venv
tools/store-assets/.venv/bin/pip install -r tools/store-assets/requirements.txt
tools/store-assets/fetch-fonts.sh       # M PLUS Rounded 1c for Japanese (OFL, pinned sha256, gitignored)
# also needed: rsvg-convert + ImageMagick (brew install librsvg imagemagick), Google Chrome (or CHROME=/path)
PY=tools/store-assets/.venv/bin/python
```

Fonts: Rubik from `assets/fonts/Rubik` (Latin incl. Czech), M PLUS Rounded 1c for Japanese (Rubik has no CJK glyphs).
Japanese lines break by phrase (`word-break: auto-phrase`), headlines are balanced and shrink to fit two lines.

## App icon - `icon/build_icons.py`

The mark is the website logo's idea (a stopwatch whose case is a jigsaw piece) redrawn for 29-60 px in
`icon/mark.py`: fewer ticks, no ghost hands or speed lines, thicker parts, one round knob per side. Candidates
(`CANDIDATES`): `classic`, `coral`, `night`, `prism`, `piece`, `piece-coral`.

```sh
$PY -B tools/store-assets/icon/build_icons.py --out <lab>/icons       # all candidates, with previews of every layer
$PY -B tools/store-assets/icon/build_icons.py --install <id>          # the chosen one into the apps
```

`--install` writes the iOS asset catalog (`AppIcon.png` = Any, 1024, no alpha + `AppIcon-dark.png` +
`AppIcon-tinted.png` for iOS 18+), the Android adaptive icon (`mipmap-*/ic_launcher_{background,foreground,monochrome}`
+ legacy `ic_launcher(_round).png`, `mipmap-anydpi-v26/*.xml`, `roundIcon` in the manifest) and the Play listing icon
`out/play-icon-512.png`. Dry run against a copy: `STORE_ASSETS_ROOT=/tmp/copy $PY ... --install <id>`.
Android foreground: 108 dp layer, the mark sits well inside the 66 dp safe circle; monochrome = Android 13+ themed icon.

## Launch / splash screen - `icon/build_splash.py`

The same mark centred on a calm brand ground, light + dark, no text. Writes an iOS image set + colour set
(Info.plist `UILaunchScreen`: `UIColorName` / `UIImageName`) and Android 12+ SplashScreen resources
(`drawable{,-night}-*/splash_icon.png`: 288 dp canvas, mark inside the 192 dp circle, no icon background;
`values{,-night}/splash_colors.xml`), used through `androidx.core:core-splashscreen` (also below Android 12).

## Play feature graphic - `feature/build_feature.py`

1024 x 500 RGB from `captions.json` `feature_graphic`, variants `mark`, `mascot`, `night`, all six locales. Mark and
text stay in the centre 80 %, nothing in the bottom-left corner (Play's video button), no badges or prices.
Output: `out/feature/<variant>/<store-locale>.png`.

## Screenshots - `screens/compose.py`

Raw captures + captions -> store frames: a soft brand-tint background, big headline + subline, the capture in a
generic drawn phone (`--frame device`) or as a rounded crop (`--frame crop`); themes `coral` (default), `indigo`,
`navy`.

| Store | Size | Captures used |
|---|---|---|
| App Store (iPhone 6.9", required) | 1320 x 2868 | `captures/ios/<locale>/<frame-id>.png` |
| Google Play phone | 1080 x 1920 (9:16; Play allows at most 2:1, so a raw 1080 x 2400 capture is never uploaded as is) | `captures/android/<locale>/<frame-id>.png` |

```sh
$PY -B tools/store-assets/screens/compose.py                         # everything that has a capture
$PY -B tools/store-assets/screens/compose.py --locales en ja --stores appstore
```

Output: `out/screens/{appstore,play}/<store-locale>/<frame-id>.png` (fastlane `deliver` / `supply` locale names).
Frame ids and order come from `captions.json`. Optional `screens/frames.json`:
`{"01-puzzle-times": {"highlight": [[x, y, w, h]]}}` (capture pixels) draws a soft coral outline, e.g. around the
player's own row.

### Captures

Real screens from a **release build pointed at a prod-env server** - production, or sandbox for made-up players (the
storyboard's rule) - never local dev: the dev server adds the Symfony debug toolbar. Whoever captures writes
`captures/<ios|android>/capture.json` = `{"base_url": "https://sandbox.myspeedpuzzling.com", "build": "release"}`;
`compose.py` refuses a missing file, a non-release build or a local/http base URL, and (backstop) any capture that
shows the toolbar band (`--no-pixel-guard` if a dark full-width screen trips it). `--placeholder` (lab runs only)
skips both and stamps PLACEHOLDER on every frame.
Capture as a signed-in player **without membership**, in each locale, with the native tab bar visible.

- **iOS** - iPhone 6.9" simulator (1320 x 2868 screenshots), Release configuration (base URL = production; for
  sandbox pass `MSP_BASE_URL=https:/$()/sandbox.myspeedpuzzling.com` to `xcodebuild`). Clean status bar:
  `xcrun simctl status_bar booted override --time 9:41 --dataNetwork wifi --wifiBars 3 --cellularMode active --cellularBars 4 --batteryState charged --batteryLevel 100`.
  Language: `xcrun simctl spawn booted defaults write -g AppleLanguages '(ja)'` + restart the app.
  Shot: `xcrun simctl io booted screenshot tools/store-assets/captures/ios/ja/03-leaderboards.png`.
- **Android** - a 1080-wide phone emulator, release variant (`-Pmsp.releaseBaseUrl=https://sandbox.myspeedpuzzling.com`
  for sandbox). Demo-mode status bar: `adb shell settings put global sysui_demo_allowed 1`, then
  `adb shell am broadcast -a com.android.systemui.demo -e command enter`, `... -e command clock -e hhmm 0941`,
  `... -e command battery -e level 100 -e plugged false`, `... -e command network -e wifi show -e level 4`,
  `... -e command notifications -e visible false`. Language: `adb shell cmd locale set-app-locales com.myspeedpuzzling.app --locales ja`.
  Shot: `adb exec-out screencap -p > tools/store-assets/captures/android/ja/03-leaderboards.png`.

`captures/` and `out/` are gitignored; the chosen final store images are committed where the upload tooling reads them.
