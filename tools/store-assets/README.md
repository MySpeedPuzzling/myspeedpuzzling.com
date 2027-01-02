# Store assets (`tools/store-assets`)

Generators for the App Store / Google Play visuals of the mobile apps
([docs/features/mobile-apps](../../docs/features/mobile-apps/README.md)): the app icon, the launch/splash screen, the
Play feature graphic and the store screenshots. Everything is deterministic (Python + shapely draw SVG, `rsvg-convert`
and headless Chrome rasterise). No AI, no network except `setup.sh`. Texts come from the copy in
[`docs/features/mobile-apps/store/captions.json`](../../docs/features/mobile-apps/store/captions.json); the storyboard
next to it is the brief. Store art never shows prices, plans or "premium" (README D5).

## Next time: the whole set again

Half a minute a picture, both phones at the same time. A computer that has never done it starts with the next section.

1. **First the pages, then the pictures.** Wait until every page of the set looks as it will be released, and ask the other sessions to
   leave those pages alone until you are done; a page that changes in between means taking its picture in twelve versions again.
2. **Numbers:** `tools/store-metadata/refresh_numbers.py` ([runbook](../../docs/features/mobile-apps/store/updating-listings.md) step 1).
   The solve times stand in a slide, so before drawing. A new wording goes into `slides.json` and `captions.json`, all six languages.
3. **Phones:** both on, signed in (below), `capture.py ios build` and `android build` from the code of the release.
4. **Try one language first** (`all.py … --locales en`), look at it, repair `pages.py` where a page moved. Only then the other five.
5. **All languages:** `capture/all.py`, both phones side by side. It goes on where it was stopped, and puts the accounts back to English.
6. **Look:** `look.py captures` makes one overview per phone and language, and stops at a missing picture or the sandbox's orange
   strip. What only eyes see: a cut name, a wrong language, a photo not loaded, a person who did not agree.
7. **Draw:** `build.sh` (three minutes), `look.py drawn`, show the set to Jan, then `build.sh --install`, `check.py --screenshots both`, pull request.
8. **Put back** what was changed for the pictures: language, loans.

What went wrong before, so that it does not again:

- The words of a page came out in the last language used: the sandbox account keeps a language of its own. `all.py` switches both.
- German and Spanish names of a page are longer: look at the bar on the iPhone in those two first.
- The emulator showed its home screen instead of the app: take that picture again.
- The red dot at the bell comes and goes with the account's messages. It may stay.

```sh
PY=tools/store-assets/.venv/bin/python
$PY tools/store-assets/capture/all.py --ios msp-store-shots --android emulator-5554                          # everything still missing
$PY tools/store-assets/capture/all.py --ios msp-store-shots --android emulator-5554 --locales de --names lent   # one again
$PY tools/store-assets/look.py captures && tools/store-assets/build.sh && $PY tools/store-assets/look.py drawn
```

## The store pictures on a new computer

A clone holds everything needed except the screenshots: they show real players and this repository is public, so the
new computer takes its own from the apps. Texts, backgrounds, fonts and the drawing are all here.

```sh
tools/store-assets/setup.sh --capture       # Homebrew tools, the Python environment, fonts, a check for Xcode and Android
#                                             1. the screenshots: "Take the screenshots" below, into captures/
tools/store-assets/build.sh                 # 2. draws 60 App Store + 48 Google Play pictures + 6 banners into out/
tools/store-assets/build.sh --install       # 3. draws and writes them into ios/fastlane and android/fastlane; look, commit
```

Without screenshots, `setup.sh` alone is enough for the icons, the splash screen and the banners (`build.sh --banners`).
The set committed on 27 Dec 2026 was drawn with Chrome 159 on macOS. Production goes on, so a set taken today shows today's
numbers and pages: the look is the same, the pixels are not. Install all the pictures of a set from one computer.

## Setup

`setup.sh` does it all. By hand: a virtual environment with `requirements.txt` in `.venv`, `fetch-fonts.sh` (M PLUS Rounded 1c
for Japanese, OFL, pinned sha256, gitignored), `brew install librsvg imagemagick`, Google Chrome (or `CHROME=/path`).
The examples below use `PY=tools/store-assets/.venv/bin/python`.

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
(branch `android-1-2-0-santa`) and is in main since 1.2.1. The normal icon is back in both apps
from 1.5.0 on (Jan, 2026-12-30), made with the two commands without `--santa`; the Play listing icon is changed by hand in the
Console with that release.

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

**The iPad's five** (apps 1.6.0): slides 4, 5, 6, 7 and 9 at 2064 × 2752, the same texts and waves with an iPad instead of the phone. Its
screenshots are taken with `capture.py ipad ..` (a simulator of its own, `msp-store-shots-ipad`, signed in once by hand) or by
`all.py --ipad msp-store-shots-ipad`; from then on `build.sh` draws them too. **Not tried yet**: how far a page is scrolled for the
picture (`pages.py`) was measured on the iPhone, so look at each one.

```sh
$PY tools/store-assets/slides.py --captures tools/store-assets/captures/ios --out tools/store-assets/out/ios                  # 60 PNGs; --locales en --slides 3 for some
$PY tools/store-assets/slides.py --captures tools/store-assets/captures/ios --out tools/store-assets/out/ios --install ios/fastlane/screenshots
```

Its screens, `captures/ios/<locale>/<name>.png`: `year` (a year's statistics), `board` (puzzle detail: chart + leaderboard),
`cmp-d` and `cmp-f` (compare: head to head, charts), `progress` (Insights: pace chart), `lent`, `prediction`, `picker`,
`10-community` (events), `activity` (recent activity on the **sandbox**: made-up people), and `captures/ios/board.json` with
`face0-2.png` (the leaderboard tile's three rows). The script checks the titles' contrast (3:1), that every text fits and that Chrome left no blank strip.

## Google Play pictures and banner - `play.py`

The eight pictures (1080 x 1920) and the banner (1024 x 500) in the look of the slides, which it reuses; what differs and why:
storyboard.md "Google Play set". Texts in `captions.json`.

```sh
$PY tools/store-assets/play.py --captures tools/store-assets/captures/android --out tools/store-assets/out/android             # 48 PNGs + 6 banners
$PY tools/store-assets/play.py --captures tools/store-assets/captures/android --out tools/store-assets/out/android --install   # also into android/fastlane
$PY tools/store-assets/play.py --out tools/store-assets/out/android --install   # only the banners
```

It stops on a capture of another size, text over 20 % of the picture, white text under 3:1 and a blank strip.

## Take the screenshots

`capture/capture.py` opens each page in the real app, scrolls it, hides what a store picture must not show ("New" badges, prices,
admin buttons, a running event's bar) and takes the picture, in six languages, into `captures/` (gitignored: **never commit
a screenshot**). `capture/pages.py` says which page and puzzle is behind each. The players stand in `capture/people.json`, which is not in the
repository because it says who agreed: ask Jan for it. It needs a Mac with Xcode, and
for Google Play the Android SDK ([development.md](../../docs/features/mobile-apps/development.md) "One-time setup").

```sh
CAP="tools/store-assets/.venv/bin/python tools/store-assets/capture/capture.py"      # zsh: run it as ${=CAP}

$CAP ios build                   # a release build with the screenshot hook, on its own simulator (msp-store-shots)
$CAP ios open                    # sign in by hand as the hero account - once, the simulator remembers it
$CAP ios open --app sandbox      # sign in on the sandbox, any account
$CAP ios shoot                   # 60 screenshots + the leaderboard tile, half a minute each; stopped, it goes on where it was
$CAP ios shoot --locales en --names year board       # some of them again

emulator -avd msp_pixel &        # 1080 x 2400
$CAP android build
$CAP android open; $CAP android open --app sandbox   # sign in, the same; on the sandbox press Enter on its welcome page first
$CAP android shoot               # 48 screenshots

$CAP ios language --locales de   # the account's own language (see below); `en` again when all is taken
```

**Signed in, the apps show every page in the language of the account**, whatever the address says. `capture/all.py` therefore goes language
by language on both phones and puts the accounts back to English at the end. By hand: `language` for the account (and with `--app sandbox`
for the sandbox's), shoot that language, and back to `en`, also after a run that was stopped.

Then **look at every screenshot** (storyboard.md "Rules for every picture": who is visible agreed) and run `build.sh`.

What the repository cannot hold:

- **The hero account's sign-in** (password, second factor) - ask Jan. It must be a member, with puzzles lent to "Grandma",
  "Puzzle club", "Tom" and "Anna" (`LENT_TO`, translated by the script), a shelf with unsolved puzzles, and `BOARD_PUZZLE` solved.
- **Who agreed to be shown** - kept outside the repository.

The script stops, and says why, when the app shows another page (signed out) or the page lacks what the picture needs. Its errors
do not reach the page's error beacon, so a try reports nothing to Sentry.

All frames were taken on both phones, in every language, on 30 and 31 Dec 2026. `prediction` needs Solo chosen on a puzzle page (the
account remembers it).

`lent` needs open loans: lend four puzzles to **typed names, never to an account**, so nobody is told, take the pictures and return them all.
A loan and its return each leave a line in the lending history; taking those out is the account owner's decision.

When a page of the site changed, its frame scrolls to the wrong place or stops: fix its script in `pages.py`. The events frame
needs an event ahead (`EVENT`); the picker's puzzle comes from `PICKER_SEED`; the sandbox lists only its newest hundred results,
so the script takes the first seven with a new player and a new puzzle.

How the apps let a script in - **never in a store build**:

- iOS: `ios/MySpeedPuzzling/StoreShots.swift`, compiled only with `MSP_STORE_SHOTS` in `SWIFT_ACTIVE_COMPILATION_CONDITIONS` on the command
  line (`capture.py ios build` does it). It reads the tab, page and script from the launch environment.
- Android: `-Pmsp.storeShots=true` opens the WebView's DevTools port. That build is signed with the debug key, so Play refuses it.
- When done: `xcrun simctl delete msp-store-shots` (a few GB), and remove `tools/store-assets/out`.
- Several emulators running: `--device emulator-5570` says which one; the script stops when another app is in front.
- Both builds send no crash reports. The sandbox gets an app of its own (`com.myspeedpuzzling.sandboxshots`).

`out/` is gitignored; the final store images are committed where the upload tooling reads them
(`ios/fastlane/screenshots/<locale>/`, `android/fastlane/metadata/android/<locale>/images/` - install commands and
upload: [docs/features/mobile-apps/store/updating-listings.md](../../docs/features/mobile-apps/store/updating-listings.md)).
