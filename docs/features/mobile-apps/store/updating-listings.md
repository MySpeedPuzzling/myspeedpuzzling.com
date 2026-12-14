# Updating the store listings (App Store + Google Play)

The runbook for keeping both store pages current: the numbers in them ("600,000+ solve times"), the texts in all
locales, and the artwork (screenshots, Play feature graphic, icon). A person or an agent follows it top to bottom; the
[checklist](#checklist) at the end is the short form.

Where the rules come from: [research/D-store-marketing.md](../research/D-store-marketing.md) (store fields, limits,
policies; §13 keywords, §14 tone and the "largest" claim), [storyboard.md](storyboard.md) (screenshots, consent, tone),
[captions.json](captions.json) (Google Play screenshot texts; App Store: `tools/store-assets/slides.json`), [releasing.md](../releasing.md) (app builds).

## What lives where

| Piece | Source in the repo | Goes live on the App Store | Goes live on Google Play |
|---|---|---|---|
| Promotional text (iOS only) | `ios/fastlane/metadata/<locale>/promotional_text.txt` | **any time, no review** | - |
| Name, subtitle, keywords, description, What's New, URLs | `ios/fastlane/metadata/<locale>/*.txt` (+ `copyright.txt`, categories) | **only with a new app version** (review) | - |
| Title, short + full description | `android/fastlane/metadata/android/<locale>/*.txt` | - | **any time**, after Google's review |
| Screenshots | `ios/fastlane/screenshots/<locale>/`, `android/fastlane/metadata/android/<locale>/images/phoneScreenshots/` | only with a new version | any time, after review |
| Feature graphic, Play icon | `android/fastlane/metadata/android/<locale>/images/{featureGraphic,icon}.png` | - | any time, after review |
| App Store icon | inside the app binary (`ios/MySpeedPuzzling/Assets.xcassets/AppIcon`) | new build + version | - (the launcher icon is in the bundle too) |
| Review notes | `ios/fastlane/metadata/review_information/notes.txt` (no credentials, ever) | with the version | - (Play Console → App content) |
| Published numbers | `tools/store-metadata/numbers.json` | | |

Locales: App Store `en-US`, `en-GB`, `cs`, `de-DE`, `es-ES`, `fr-FR`, `ja`; Google Play `en-US`, `cs-CZ`, `de-DE`,
`es-ES`, `fr-FR`, `ja-JP`. `captions.json` uses the site's codes (`en`, `cs`, `de`, `es`, `fr`, `ja`). Every change
goes into **all locales in the same commit** - no locale may keep an older text.

**Why Apple is different.** App Store Connect ties every listing field except the promotional text to an app version.
Once a version is live, its description, keywords, screenshots and What's New are locked; the name, subtitle and
privacy URL (app information) can only be edited while a new version is being prepared. So between releases the App
Store shows the old description - which stays **true**, because the numbers are rounded-down floors that only grow -
and only the promotional text (170 characters, not indexed for search) can carry today's number. That is why the
promotional text holds the claim and its number in every locale. Google Play has no such coupling: a listing edit is
reviewed (usually hours, up to a few days) and then goes live by itself, independent of releases (unless *Managed
publishing* is on in Play Console - then it waits for "Publish").

## When

- **Monthly.** On the 1st the scheduled job *Store listings → numbers vs the homepage* (`.github/workflows/store-listings.yml`)
  fails when a published floor is behind the homepage counters - that failure e-mail is the reminder. The PR/push checks
  of the same workflow also warn once `numbers.json` was not checked for 35 days.
- **Before every store release** (releasing.md "Before every store release"): the App Store texts only move with a
  version, so refresh them then, together with What's New.
- **When the wording changes** - a tone decision, a feature added to or removed from the apps, the members-only list
  (the description's "Membership" section must name every members-only feature shown, Apple 2.3.2), a URL.

## 1. Numbers

`tools/store-metadata/refresh_numbers.py` reads the **public counters on production** - the homepage (`/en`) and the
puzzle database as a guest sees it (`/en/puzzle`), two plain GETs, no database, no headless browser, nothing written
anywhere but the repo - and turns them into **rounded-down floors**. Never the homepage's "puzzles solved": it counts
every member of a pair or team (632,230 on 2026-12-13, when 605,670 solve times were recorded):

| Counter (`numbers.json`) | Label | Floor step | Example |
|---|---|---|---|
| `solve_times` | "recorded solve times" | 10,000 | 593,822 → 590,000 |
| `puzzles` | "puzzles" (before "brands") | 5,000 | 46,652 → 45,000 |
| `puzzlers` | "puzzlers worldwide" | 1,000 | 12,761 → 12,000 |
| `brands` | "brands" | 100 | 1,989 → 1,900 |

Where the numbers appear (and nowhere else - never in a name, subtitle, keywords, Play title or short description,
never on the feature graphic):

| Field | Numbers |
|---|---|
| App Store `description.txt` (7 locales), Play `full_description.txt` (6 locales) | all four (puzzles twice) |
| App Store `promotional_text.txt` (7 locales) | solve times, next to the "largest public database" claim |
| `captions.json` frame `09-solve-times` (6 locales) → the rendered screenshots | solve times |
| `review_information/notes.txt` | puzzles |
| `tools/store-assets/slides.json` slide 8 (6 locales) → the rendered slide | solve times |
| storyboard.md, launch-plan.md (drafts) | as written there |

Each locale writes them its own way: en/ja `590,000`, cs/fr `590 000` (a no-break or narrow no-break space is fine and
is kept), de/es `590.000`. Type a number exactly as `numbers.json` has it, in the locale's format - the script finds
and replaces only those.

```sh
python3 tools/store-metadata/refresh_numbers.py --check    # report only; exit 1 = an update is due
python3 tools/store-metadata/refresh_numbers.py            # replace the old floors everywhere, update numbers.json
python3 tools/store-metadata/refresh_numbers.py --verify   # every locale carries the same published numbers
python3 tools/store-metadata/check.py                      # lengths and banned words still fine
```

- Without `--check` it always writes `checked_on` into `numbers.json`, also when nothing changed - commit that too (it
  is what the 35-day warning reads).
- It **fails closed** and writes nothing when a page does not answer 200, a counter's wording changed (fix the
  regex in `COUNTERS`), or a counter is below the published floor or more than twice it (a parse slip - look by hand).
- If the GitHub runner cannot read the homepage (the bot protection may block datacenter IPs), the monthly job fails
  with "could not be read" - run the script from a Mac instead. Refused there too (403): save both pages from a
  signed-out browser and run it with `--html home.html puzzle.html` - never work around the bot protection.
- When `solve_times` changed, frame `09-solve-times` must be re-rendered in every locale of both stores (step 3).
  The other counters appear only in texts.

## 2. Texts

Edit the files directly; `check.py` enforces the limits and words below and runs in CI on every PR that touches them.

| Store | File | Limit | Indexed for search |
|---|---|---|---|
| App Store | `name.txt` | 30 characters | yes (strongest) |
| | `subtitle.txt` | 30 characters | yes |
| | `keywords.txt` | 100 **bytes** (Japanese and Czech pay for multi-byte letters), comma-separated, no spaces after commas, no word already in name/subtitle | yes |
| | `promotional_text.txt` | 170 characters | **no** - changeable any time |
| | `description.txt` | 4,000 characters, no HTML | no (written for people; first sentence matters) |
| | `release_notes.txt` (What's New) | 4,000 characters; skipped on the first version | no |
| | `support_url.txt`, `marketing_url.txt`, `privacy_url.txt` | https, 255 | - |
| Google Play | `title.txt` | 30 characters | yes (strongest) |
| | `short_description.txt` | 80 characters | yes |
| | `full_description.txt` | 4,000 characters (equals the App Store description) | yes |
| | `changelogs/default.txt` | 500 characters (release notes, not uploaded by the listing workflow) | - |

Rules the checker enforces (`BANNED_*` lists in check.py, per locale):

- **No purchase words** (premium, subscribe, buy, trial, free, discount, price...) - except the membership words in the
  long descriptions, which must name the members-only features (Apple 2.3.2). Never a price anywhere.
- **No ranking or promotion claims** ("#1", "best", "top", "new", "popular"): Google Play bans them in the title, short
  description, icon, screenshots and feature graphic; Apple bans unverifiable claims in subtitle and artwork.
  "Largest" is allowed **only** in the long descriptions and Apple's promotional text, **always next to its number**
  (research D §14: provable - drop it if a competitor ever publishes a bigger count of solve times).
- No other platform (no "Android"/"Google Play" on Apple, no "iPhone"/"App Store" on Play), no emoji, no ALL CAPS, never
  "rival" (.claude/rules/translations.md), no features the apps lack (offline, widgets, push before it ships).
- Play files have **no trailing newline** (fastlane supply uploads them byte for byte) - write them with
  `printf '%s' "…" > file` or an editor set not to add one.

Tone (Jan, binding - storyboard.md "Tone"): **"Track" leads**, then self-improvement (progress, personal best, compare
with others); rankings and competing never lead. Say "jigsaw puzzle", never "jigsaw" alone. Same meaning in every
locale, natural wording per locale (keyword choices per locale: research D §13).

## 3. Artwork

Sizes (storyboard.md "Sizes"; `check.py` checks every committed image):

| Asset | Size | Count | Folder |
|---|---|---|---|
| App Store iPhone 6.9" | 1320 × 2868 PNG/JPEG, no alpha | 10 per locale (the slides of `slides.json`); en-GB uses the en-US set unless it has its own | `ios/fastlane/screenshots/<locale>/01.jpg` … `10.jpg` |
| Google Play phone | 1080 × 1920, no alpha (sides 320-3840, ≤ 2.3:1, ≤ 8 MB) | 8 per locale (the frames of `captions.json`) | `android/fastlane/metadata/android/<locale>/images/phoneScreenshots/01-….png` |
| Play feature graphic | 1024 × 500, no alpha | 1 per locale | `…/<locale>/images/featureGraphic.png` |
| Play icon | 512 × 512 | en-US (the default) | `…/en-US/images/icon.png` |

Files upload in name order - keep the numbers (Play: the frame ids `01-track` … `10-community`, without 07 and 08).

**Consent and data (never skip):** captures show **production data** from a release build, signed in as one of the
consenting hero accounts (who agreed is recorded outside the repo - the repo is public; never put their names or ids
here). Every other player visible in a frame must have consented too or be masked (`mask` rectangles in the extras
file, compose.py) or cropped away. No prices, no marketplace frame, no chat or messages, no private profiles, no
notifications with other people's names (storyboard.md "Rules for every frame").

```sh
PY=tools/store-assets/.venv/bin/python          # setup once: tools/store-assets/README.md
# 1. capture (README "Captures"): release build -> production, clean status bar, each locale,
#    into tools/store-assets/captures/<ios|android>/<locale>/<frame-id>.png + capture.json
# 2. render (the set's look: theme prism, layout framed - storyboard.md; --members-mark if the current set has it)
$PY -B tools/store-assets/screens/compose.py --theme prism --layout framed --extras <lab>/frames.json
#    only the number frame after a solve-times change:
$PY -B tools/store-assets/screens/compose.py --theme prism --layout framed --extras <lab>/frames.json --frames 09-solve-times
#    App Store: the ten slides (captures and what they need: tools/store-assets/README.md "App Store slides"),
#    installed as JPEG (quality 93, 4:4:4 - half the size of PNG in the repo)
$PY tools/store-assets/slides.py --captures <lab>/cap --out <lab>/out --install ios/fastlane/screenshots
# 3. install the Play set into the folders fastlane reads
for l in en-US cs-CZ de-DE es-ES fr-FR ja-JP; do
    d=android/fastlane/metadata/android/$l/images/phoneScreenshots
    mkdir -p $d && cp tools/store-assets/out/screens/play/$l/*.png $d/
done
# feature graphic (chosen variant mascot-bold, all six locales) and Play icon (chosen candidate prism)
$PY -B tools/store-assets/feature/build_feature.py mascot-bold
for l in en-US cs-CZ de-DE es-ES fr-FR ja-JP; do
    cp tools/store-assets/out/feature/mascot-bold/$l.png android/fastlane/metadata/android/$l/images/featureGraphic.png
done
$PY -B tools/store-assets/icon/build_icons.py --install prism   # also rewrites the app icons: a new build for those
# 4. check: sizes, alpha, and a full set in every locale
python3 tools/store-metadata/check.py --screenshots both
```

Never upload a `--draft` or `--placeholder` render (compose.py stamps them). Look at every frame before committing -
the checker cannot see a stray name or a price.

## 4. Publish

### The workflow: Actions → *Store listings* → Run workflow

| Input | Values | What it does |
|---|---|---|
| `store` | both / app-store / play | which job(s) run; each waits for Jan's approval (environments `app-store`, `play`) |
| `mode` | **dry-run** (default) / upload | dry-run downloads the current listing (read-only) and prints a diff against the repo; Play also validates the edit with Google (`validate_only`, nothing committed). upload writes |
| `apple_scope` | **promotional-text** (default) / version | promotional-text: only that field, on the **live** version (`app_store.rb`), live within minutes, no review. version: every text field (and with `artwork` the screenshots) onto the version **being prepared** - fails if there is none |
| `artwork` | false / true | also screenshots (App Store: scope version only, replaces the sets of the uploaded locales) and the Play feature graphic + icon. Refuses unless every locale has the full set (`check.py --screenshots`) |
| `play_track` | **internal** / alpha / beta / production | fastlane supply needs a track with exactly one release even for a listing-only edit |
| `play_version_code` | empty / a number | only when that track has more than one release |
| `play_hold_for_console` | false / true | true = the edit is saved but "Send for review" is left to Play Console |

What it never does: build or upload a binary, create an App Store version, set a release type, run precheck or submit
for review (also pinned in `tools/store-metadata/Deliverfile`), change a Play track, rollout or release notes. The App
Review details (notes, demo account) go up only when the optional `APP_REVIEW_DEMO_USER` / `APP_REVIEW_DEMO_PASSWORD`
secrets exist - without demo credentials fastlane switches "Sign-in required" off on the version (and App Review
would then not get the demo account); without them App Store Connect keeps what is there (type the notes from
`notes.txt` by hand). `notes.txt` promises the lifetime account's password on its last line: after every upload with
the demo secrets, type `Lifetime account password: …` at the end of the Notes in App Store Connect (the upload replaces
the Notes; `notes.txt` stays under ~3,900 characters to leave room for it).

Always run **dry-run first**, read the diff in the job log (it shows exactly which fields of which locale change), then
the same inputs with `upload`.

### Monthly (numbers only)

1. Step 1 on a branch → PR (CI runs check.py, `--verify`, the tool tests) → merge.
2. Run the workflow: `store` both, `apple_scope` promotional-text, dry-run → read → upload.
   - App Store: today's number is live in the promotional text of every locale within minutes.
   - Google Play: the full description with the new numbers goes to review, live after it.
3. If `solve_times` changed and Play's screenshots are current otherwise: re-render frame 09 (step 3), commit, run
   again for `play` with `artwork` true. The App Store screenshots follow with the next version.

### With an app release

1. Texts and numbers current (steps 1-2), What's New written in all 7 iOS locales, artwork current (step 3).
2. App Store Connect → the app → iOS App → **(+)** → the version number from `ios/project.yml` `MARKETING_VERSION`.
3. Workflow: `store` app-store, `apple_scope` version, dry-run → upload (with `artwork` if the screenshots changed).
4. Build via the *iOS* workflow (releasing.md), then in App Store Connect pick the build (never an "MSP Sandbox" one),
   check the page, **Add for Review** - by hand.
5. Google Play: the listing does not wait for the release - run `store` play whenever its texts changed.

### By hand (fallback, from a Mac)

```sh
cd tools/store-metadata && bundle install          # Ruby 3.4 (.ruby-version); fastlane pinned in Gemfile.lock
# App Store: an API key JSON {"key_id", "issuer_id", "key"} in a temp file (key from the password manager), never in the repo
ASC_API_KEY_JSON=/tmp/k.json bundle exec ruby app_store.rb promo            # dry run; --write to update
bundle exec fastlane deliver download_metadata --api_key_path /tmp/k.json --metadata_path /tmp/asc --force true
python3 diff_listing.py apple /tmp/asc
# a version upload from a copy without review_information (see above: it would switch "Sign-in required" off)
rm -rf /tmp/asc-up && cp -R ../../ios/fastlane/metadata /tmp/asc-up && rm -rf /tmp/asc-up/review_information
bundle exec fastlane deliver --api_key_path /tmp/k.json --metadata_path /tmp/asc-up --skip_screenshots true
rm -rf /tmp/k.json /tmp/asc-up
```

Or paste the texts into App Store Connect / Play Console - the files in the repo stay the source of truth either way.

## Setup (once) - what the workflow needs

- **App Store** (works now): environment `app-store` with `APP_STORE_CONNECT_API_KEY_P8`, `APP_STORE_CONNECT_KEY_ID`,
  `APP_STORE_CONNECT_ISSUER_ID` and Jan as required reviewer (releasing.md). Optional `APP_REVIEW_DEMO_USER` /
  `APP_REVIEW_DEMO_PASSWORD` (the **expired** account `app-review-expired@` of releasing.md "Store review demo accounts" -
  App Review must reach the paywall, which the lifetime account never sees; changed 2026-12-07) so the version upload
  also fills App Review details.
- **Google Play** (inert until done - the job then only prints a notice): a Google Cloud service account for CI with a
  JSON key, invited in Play Console → Users and permissions with access to the app and the permission to **edit the
  store listing** ("Manage store presence") - the billing runbook's `play-api` account (research H, step 6) only gets
  financial and order permissions, so either add the listing permission to it or (better, least privilege) make a
  separate CI account. Store its JSON as **`GOOGLE_PLAY_SERVICE_ACCOUNT_JSON`** in the `play` environment. Note: the
  bundle upload in `android.yml` reads `PLAY_SERVICE_ACCOUNT_JSON`; one CI account with release + store presence rights
  can serve both (the same JSON under both names, or rename one). The Play API also needs the app record and the first,
  hand-uploaded bundle (releasing.md).
- Tools: `tools/store-metadata/Gemfile` + `Gemfile.lock` (fastlane 2.242.0; update with `bundle update fastlane` there,
  read its changelog first), `ruby/setup-ruby` pinned to a commit in the workflow.

## Checklist

- [ ] `refresh_numbers.py` run (or `--check` says current); `numbers.json` committed with today's `checked_on`
- [ ] Texts edited in **every** locale of both stores; tone: Track first, no ranking lead, "jigsaw puzzle"
- [ ] `python3 tools/store-metadata/check.py` and `refresh_numbers.py --verify` clean; CI green on the PR
- [ ] Artwork: frame 09 re-rendered if solve times changed; consent for every visible player; no prices, chat, drafts;
      `check.py --screenshots both` clean
- [ ] Workflow dry-run read: only the intended fields change
- [ ] App Store: promotional text uploaded (monthly) / version metadata uploaded to the version being prepared (release)
- [ ] App Store release: build picked (not "MSP Sandbox"), Add for Review by hand
- [ ] Google Play: listing uploaded; check Play Console → Publishing overview until it is live

## Troubleshooting

| Message | Meaning |
|---|---|
| `No version is being prepared` | create the version in App Store Connect first (step "With an app release") |
| `No live version yet` | before the first release the promotional text goes up with the version (scope version) |
| `Could not find release for version code ''` / `Unable to find the requested track` | the chosen Play track has no release: pick one that has (internal) |
| `More than one release found in this track` | set `play_version_code` to the release on that track |
| `counter '…' not found on the homepage` | the homepage wording changed: update `COUNTERS` in refresh_numbers.py |
| `--verify`: numbers differ between locales | a locale lacks a number or writes it differently - fix it to `numbers.json`'s value in that locale's format |
