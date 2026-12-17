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
is no longer used by the store pictures.

```sh
$PY -B tools/store-assets/icon/build_icons.py --out <lab>/icons       # all candidates
$PY -B tools/store-assets/icon/build_icons.py --install <id>          # the chosen one into the apps
```

`--install` writes the iOS asset catalog (`AppIcon.png` = Any, 1024, no alpha + `AppIcon-dark.png` +
`AppIcon-tinted.png` for iOS 18+), the Android adaptive icon (`mipmap-*/ic_launcher_{background,foreground,monochrome}`
+ legacy `ic_launcher(_round).png`, `mipmap-anydpi-v26/*.xml`, `roundIcon` in the manifest) and the Play listing icon
`out/play-icon-512.png`. Dry run against a copy: `STORE_ASSETS_ROOT=/tmp/copy $PY ... --install <id>`.
Android foreground: 108 dp layer, the mark sits well inside the 66 dp safe circle; monochrome = Android 13+ themed icon.

### The Santa hat (Christmas 2026)

The same icon with a hat drawn over the unchanged logo, approved by Jan on 2026-12-16 for iOS 1.1.1 and asked for on
Android on 2026-12-17. Both stores change the icon only with a new version and its review, and a player who does not
update keeps the icon of the installed version.

```sh
$PY -B tools/store-assets/icon/build_icons.py --install prism --ios-only --santa       # iPhone: the hat on
$PY -B tools/store-assets/icon/build_icons.py --install prism --ios-only               # the normal icon back
$PY -B tools/store-assets/icon/build_icons.py --install prism --android-only --santa   # Android launcher + Play icon: the hat on
$PY -B tools/store-assets/icon/build_icons.py --install prism --android-only           # the normal icon back
```

Android: logo and hat together are fitted into the same 34 dp circle as the normal icon, so no launcher shape cuts the
bobble; the themed (one-colour) icon has the hat's lines too. It came out with build 1577
(branch `android-1-2-0-santa`) and is in main since 1.2.1. **Every build of both apps has the hat until Jan says otherwise**
(2026-12-17). Then the normal icon comes back in both apps together, with the two commands without `--santa`; the Play listing icon is changed by
hand in the Console.

## Launch / splash screen - `icon/build_splash.py`

The exact logo centred on a calm ground (light: a soft tint, never a full colour flash before the white web
page; dark: deep navy with a light halo behind the logo), no text. Writes an iOS image set + colour set
(Info.plist `UILaunchScreen`: `UIColorName` / `UIImageName`) and Android 12+ SplashScreen resources
(`drawable{,-night}-*/splash_icon.png`: 288 dp canvas, mark inside the 192 dp circle, no icon background;
`values{,-night}/splash_colors.xml`), used through `androidx.core:core-splashscreen` (also below Android 12).
The theme names `drawable/splash_logo.xml`, a one-frame animation around it: Android 12+ stretches a still icon from 108 dp (blurry).
The installed light ground can differ from the candidate's lab tint (`LIGHT_GROUND`): white for `prism` on both
platforms (Jan 2026-12-04), the same white as the apps' surfaces.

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

## Google Play pictures and banner - `play.py`

The eight pictures (1080 x 1920) and the banner (1024 x 500) in the look of the slides, which it reuses; what differs and why:
storyboard.md "Google Play set". Texts in `captions.json`.

```sh
$PY tools/store-assets/play.py --captures <lab>/cap-android --out <lab>/out-play             # 48 PNGs + 6 banners
$PY tools/store-assets/play.py --captures <lab>/cap-android --out <lab>/out-play --install   # also into android/fastlane
$PY tools/store-assets/play.py --out <lab>/out-play --install                                # only the banners
```

It stops on a capture of another size, text over 20 % of the picture, white text under 3:1 and a blank strip.

## Captures

Never committed. Real screens from a **release build** on production, or on the sandbox for made-up people, as the hero accounts
(storyboard "Rules for every picture"), in each locale. Never local dev: it adds the Symfony debug toolbar.

- **iOS** - the 6.9" simulator (1320 x 2868). Clean status bar:
  `xcrun simctl status_bar booted override --time 9:41 --dataNetwork wifi --wifiBars 3 --cellularMode active --cellularBars 4 --batteryState charged --batteryLevel 100`.
  Language: launch with `-AppleLanguages "(ja)"`. Shot: `xcrun simctl io booted screenshot <file>`.
- **Android** - an emulator of 1080 x 2400 (the status bar is cut off by `play.py`), release variant (`-Pmsp.releaseBaseUrl=https://sandbox.myspeedpuzzling.com`
  for the sandbox). Language: `adb shell cmd locale set-app-locales com.myspeedpuzzling.app --locales ja`.
  Shot: `adb exec-out screencap -p > <file>`.
  To open and scroll pages from a script: a local release build with `Hotwire.config.webViewDebuggingEnabled = true` (never committed), then the
  DevTools port (`adb forward tcp:9333 localabstract:webview_devtools_remote_<pid>`). Every tab is a page there; the one on screen has
  `"empty":false` in its description. `Turbo.visit()` opens a page, `data[id^=native-nav-badge-]` with value 0 clears the bell's number. On the
  sandbox press its Enter button first. The events list overfills the emulator's WebView: use the page's own `Page.captureScreenshot` under the bar.

`captures/` and `out/` are gitignored; the chosen final store images are committed where the upload tooling reads them
(`ios/fastlane/screenshots/<locale>/`, `android/fastlane/metadata/android/<locale>/images/` - install commands and
upload: [docs/features/mobile-apps/store/updating-listings.md](../../docs/features/mobile-apps/store/updating-listings.md)).
