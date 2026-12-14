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

The icon is **the exact website logo** (`public/img/speedpuzzling-logo.svg`, embedded as a vector `<image>`, never
redrawn, simplified or recoloured - Jan, 2026-12-02). Candidates (`CANDIDATES`) differ only in the ground and the gloss:
`coral`, `paper`, `glass`, `dial`, `prism`, `navy`. The logo sits on its optical centre (alpha centroid - the speed
dashes make the left side long but light). Dark appearance = the same logo, ground darkened (+ a light halo so the
navy outlines read); tinted = the logo in grayscale (the system multiplies it by the user's tint); Android monochrome =
the logo's own navy line art (class `fil2` of the SVG). `icon/mark.py` (the redrawn mark of the rejected round 1)
only supplies the decorative jigsaw pieces of the screenshot and feature-graphic backgrounds now.

```sh
$PY -B tools/store-assets/icon/build_icons.py --out <lab>/icons       # all candidates
$PY -B tools/store-assets/icon/build_icons.py --install <id>          # the chosen one into the apps
```

`--install` writes the iOS asset catalog (`AppIcon.png` = Any, 1024, no alpha + `AppIcon-dark.png` +
`AppIcon-tinted.png` for iOS 18+), the Android adaptive icon (`mipmap-*/ic_launcher_{background,foreground,monochrome}`
+ legacy `ic_launcher(_round).png`, `mipmap-anydpi-v26/*.xml`, `roundIcon` in the manifest) and the Play listing icon
`out/play-icon-512.png`. Dry run against a copy: `STORE_ASSETS_ROOT=/tmp/copy $PY ... --install <id>`.
Android foreground: 108 dp layer, the mark sits well inside the 66 dp safe circle; monochrome = Android 13+ themed icon.

## Launch / splash screen - `icon/build_splash.py`

The exact logo centred on a calm ground (light: a soft tint, never a full colour flash before the white web
page; dark: deep navy with a light halo behind the logo), no text. Writes an iOS image set + colour set
(Info.plist `UILaunchScreen`: `UIColorName` / `UIImageName`) and Android 12+ SplashScreen resources
(`drawable{,-night}-*/splash_icon.png`: 288 dp canvas, mark inside the 192 dp circle, no icon background;
`values{,-night}/splash_colors.xml`), used through `androidx.core:core-splashscreen` (also below Android 12).
The installed light ground can differ from the candidate's lab tint (`LIGHT_GROUND`): white for `prism` on both
platforms (Jan 2026-12-04), the same white as the apps' surfaces.

## Play feature graphic - `feature/build_feature.py`

1024 x 500 RGB from `captions.json` `feature_graphic`, all six locales. Variants: `mascot` (Jan's lead pick),
`mascot-bold`, `mascot-trail` (refinements), `mark` and `night` (the exact logo + the line). Mark and
text stay in the centre 80 %, nothing in the bottom-left corner (Play's video button), no badges or prices.
Output: `out/feature/<variant>/<store-locale>.png`.

## App Store slides - `slides.py`

The ten App Store screenshots (Jan, 2026-12-14; why and what was rejected: storyboard.md "App Store slides"). Texts in
`slides.json`, 6 locales; one wave background runs through all ten and on behind the store's gap (`GAP`, measured on a
phone).

```sh
$PY tools/store-assets/slides.py --captures <lab>/cap --out <lab>/out                  # 60 PNGs
$PY tools/store-assets/slides.py --captures <lab>/cap --out <lab>/out --install ios/fastlane/screenshots
```

Captures (never committed): `<lab>/cap/<locale>/<name>.png`, 1320 x 2868 from the 6.9" simulator - `year` (a year's
statistics), `board` (puzzle detail: chart + leaderboard), `cmp-d` and `cmp-f` (compare: head to head, charts),
`progress` (Insights: pace chart), `lent`, `prediction`, `picker`, `10-community` (events), `activity` (recent activity on
the **sandbox**: made-up people). `<lab>/cap/board.json` = the leaderboard tile's three rows (real names stay out of the
repo). The script checks the titles' contrast (3:1), that every text fits and that Chrome left no blank strip.

## Google Play screenshots - `screens/compose.py`

Raw captures + captions -> store frames: a soft brand-tint background, big headline + subline and the capture.
Every frame of a (store, locale) set shares one layout decided from all of its captions (`SetLayout`): the biggest
headline size at which every caption fits two lines, one caption block height (bottom-anchored on the device, a
fixed gap) and one device position - the set reads as one family side by side. `--layout framed` (default: the
whole generic drawn phone, tab bar visible), `bleed` (bigger device running off the bottom), `tight` (no device
frame, a rounded card); `--no-subline` for headline-only sets; themes `coral` (default), `indigo`, `navy`.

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
`{"07-leaderboards": {"highlight": [[x, y, w, h]], "mask": [[x, y, w, h]]}}` (capture pixels): `highlight` draws a
soft coral outline (e.g. around the player's own row), `mask` blurs a region (rows of players without consent).
Two more extras float over the device: `callout` = `[{"crop": [x, y, w, h], "width": fw}]` lifts a piece of the
capture out as a magnified card centred on its own place on the device (a chart that must read at store size; it follows
the set's device position, `"shift": [dx, dy]` nudges it off a line of text it would cut), `overlay` =
`[{"src": "img.png", "at": [cx, cy], "width": fw, "rotate": deg}]` places an image (path relative to the extras file),
e.g. a scanner viewfinder over the result screen; `at`, `shift` and `width` are fractions of the frame.

### Captures

Real screens from a **release build pointed at a prod-env server** - production, or sandbox for made-up players (the
storyboard's rule) - never local dev: the dev server adds the Symfony debug toolbar. Whoever captures writes
`captures/<ios|android>/capture.json` = `{"base_url": "https://sandbox.myspeedpuzzling.com", "build": "release"}`;
`compose.py` refuses a missing file, a non-release build or a local/http base URL, and (backstop) any capture that
shows the toolbar band (`--no-pixel-guard` if a dark full-width screen trips it). `--placeholder` (lab runs only)
skips both and stamps PLACEHOLDER on every frame.
Capture as the consenting hero accounts (storyboard "Real people only with consent"), in each locale, with the native
tab bar visible. Members-only screens are allowed; `--members-mark` adds a localized "Membership" pill to the frames
marked `"members_only"` in captions.json.

### Drafts from local real data (`--draft`)

For Jan's review before the release builds exist: a local **prod-mode** server (no Symfony toolbar) on the dev
database copy, a Release build of the app pointed at it, and

```sh
$PY -B tools/store-assets/screens/compose.py --draft --captures <lab>/captures --extras <lab>/frames.json \
    --theme prism --layout framed --members-mark --stores appstore --locales en cs
```

`--draft` skips the capture.json source guard only (the pixel guard against the debug toolbar stays on), stamps a
small "DRAFT - local data" mark on every frame and writes to `out/screens-draft/` unless `--out` is given. `mask`
rectangles in the extras file blur rows of players who have not consented. Never upload a draft.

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

`captures/` and `out/` are gitignored; the chosen final store images are committed where the upload tooling reads them
(`ios/fastlane/screenshots/<locale>/`, `android/fastlane/metadata/android/<locale>/images/` - install commands and
upload: [docs/features/mobile-apps/store/updating-listings.md](../../docs/features/mobile-apps/store/updating-listings.md)).
