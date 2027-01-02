# Store screenshots, feature graphic and icon - storyboard

The brief for whoever produces the store visuals. Captions in all 6 locales: [captions.json](captions.json) (the
source of truth for the texts; `python3 tools/store-metadata/check.py` checks their lengths and banned words).
Why this order and these rules: [research/D-store-marketing.md](../research/D-store-marketing.md) §3 and §4.

## Tone (Jan, 2026-12-02 - binding)

- **"Track" leads.** The set opens with tracking and self-improvement: track your puzzles, see your progress, beat your
  personal best, compare with others. Headlines never *lead* with ranking, competing or racing - that scares off the
  many players who puzzle slowly and for fun. Leaderboards and the rating come later in the set.
- **Charts sell it.** Progress over time, attempts on a puzzle, comparisons, the MSP Rating history: real charts from the
  app, on real data, are the "wow" of the set.
- **Big numbers, kept true.** Rounded-down floors ("630 000+ solve times"), refreshed monthly and before every release by
  `tools/store-metadata/refresh_numbers.py` ([updating-listings.md](updating-listings.md)). In captions only the number - never "biggest", "#1", "best" (Play bans
  ranking and accolade claims in screenshots and the feature graphic; Apple bans unverifiable claims in creative
  assets, research D). The "largest" claim lives in the long description and Apple's promotional text only.
- **The feature graphic headline is final:** "Track your puzzles. Join the community."
- **Round 3 (Jan, 2026-12-02): community and timer join tracking up front.** The en-US Play short description now
  leads with "Jigsaw puzzle timer & speed puzzling community". "Jigsaw puzzle" (never "jigsaw" alone) is the term to
  use; community sits next to tracking, rankings still never lead. Whether the other locales and the App Store subtitle
  follow is open (research D §14).
- **Round 4 (Jan, 2026-12-02): screenshot captions.** Frame 1 is the puzzle detail with the time chart, "Track every
  puzzle you finish" / "See where your time lands among N puzzlers" (N = the puzzle's solo puzzler count on the final
  production capture). Rankings and leaderboards are fine further in (frame 6), never the opening frame's lead;
  "Compare with others" is welcome. No "best", "#1" or "world's" in captions ("personal best" names a feature and
  stays); the "largest public database of jigsaw puzzle solve times" claim stays in the long description and Apple's
  promotional text, never in a caption. Czech says "Zapisuj" for Track. **No Membership pill** on the frames - the
  descriptions' Membership section names the members-only features (Apple 2.3.2).
- **Round 5 (Jan, 2026-12-03): the puzzle library at frame 2.** Organising your puzzle collection matters to every
  puzzler, not only speed puzzlers, so the library is the second frame, and the Puzzle Picker and achievements join
  the set. App Store (10): track, library, progress, compare, stopwatch, puzzle picker, leaderboards, achievements,
  solve times, community. Google Play (8): the same without leaderboards and achievements. Czech says "sbírka" for the
  collection (Jan's decision 1b, the app UI follows). The personal-best frame left the set (kept below as an alternative).

- **App Store slides (Jan, 2026-12-14): a set of their own, rendered by `tools/store-assets/slides.py`** (texts:
  `slides.json`, 6 locales). They replace round 5's ten frames on the App Store; Google Play has the same
  look in a set of its own since the same day ("Google Play set" below).
  - Two audiences: regular puzzlers, whom the word "speed" scares, and speed puzzlers. Slides 1 and 2 read as one sentence,
    "Everything for puzzlers" / "and speed puzzlers", with two phones crossed over both; slide 3 "All in one app" shows
    real pieces of the app as tiles; 4-6 are the puzzler's own questions ("Who has that puzzle?", "Will I finish it
    tonight?", "What should I solve next?"); then events, the live results with "630 000+", progress, comparing.
  - The look: one wave background through the whole row in the logo's colours (navy, then coral → pink → violet → blue and
    back), running on behind the store's gap; white titles with a thick navy edge (a darker blue on the navy slide 1). **Rejected:** jigsaw-piece
    backgrounds, 3D props, holes in the phone, icon lists, ice blue and orange.
  - "The world's largest collection of puzzle times" stands on slide 8 only, right under its number (`check.py`).
  - Slide 8's people are made up (sandbox); everybody else agreed. No admin buttons, "New" badges or shop offers in a capture.

## Google Play set (Jan, 2026-12-14)

Eight pictures and a banner, `tools/store-assets/play.py`, texts in `captions.json`, 6 locales: the App Store slides' look,
words and waves. They replace round 5's frames. What differs follows Google's asset rules (Play Console help, "Add preview
assets" - recommendations, but pictures that ignore them are not shown in Play's own promotions):

- **Straight screens, no drawn phone** (Jan picked this over the App Store's crossed phones): Google advises against device
  imagery and rotated pictures. The status bar is cut off.
- **Text on at most 20 % of the picture** (`play.py` stops above it), so the screen starts higher than on the App Store.
- **Eight, not ten:** the tiles ("All in one app") and comparing are the two left out.
- **No ranking claim in a picture** ("largest", "best", "#1", "new"), no price, no "install now". Picture 7 says only the
  number. No catalogue size next to a claim: another app lists more puzzles, we have the solve times.
- **Alt text** per picture, at most 140 characters: headline + subline from captions.json, typed in the Play Console
  (fastlane cannot upload it).

| # | id | Headline / subline | Screen | Who is visible |
|---|---|---|---|---|
| 1 | `01-everything` | Everything for puzzlers / Collection, wish list, lending, statistics | a year's statistics | the hero |
| 2 | `02-speed` | and speed puzzlers / Track & compare, predictions, leaderboards | puzzle detail: the times chart with "You", the leaderboard's first rows | hero + people who agreed |
| 3 | `03-lent` | Who has that puzzle? / Keep track of what you lend and borrow | the library's Lent out tab | hero; borrowers are made-up names |
| 4 | `04-prediction` | Will I finish it tonight? / See your own predicted time before you start | puzzle detail: the predicted time | the hero |
| 5 | `05-picker` | What should I solve next? / Tell the app your mood, it picks from your shelf | the Puzzle Picker | the hero |
| 6 | `06-community` | Meet other puzzlers / Events and puzzle partners near you | events | public events |
| 7 | `07-solve-times` | 630 000+ puzzle times / Real solve times on more than 51000 puzzles | recent activity on the sandbox | made-up people |
| 8 | `08-improve` | See yourself improve / Every puzzle you add, on your own chart | Insights: the pace chart | the hero |

## Rules for every picture (both stores)

- **Real app UI, captured on the store's own platform** - never iPhone screens on Google Play or the other way round.
- **The first pictures carry the listing**: the App Store's search shows three, on Google Play nearly half of the visitors
  see only the first two (SplitMetrics 2024, ~3,500 tests).
- **Members-only features may appear** (Apple 2.3.2: the description's "Membership" section lists them), without a
  "Membership" pill (Jan, round 4). **Never a price**, a plan name, a trial or a discount, and no marketplace prices.
- **Real people only with consent.** Captures come from accounts whose owners agreed; who agreed is kept outside the repo
  (it is public). **Every other player in the picture needs consent too**, or is cropped away. No chat, no private
  messages, no private profiles, no notifications with other people's names.
- **Box art is other companies' artwork**: no brand logo as the hero of a picture, no brand name in a caption.
- **Same structure in every locale**, the screen in the caption's language - re-capture per locale.

## Sizes (what to deliver)

| Store | Required | Notes |
|---|---|---|
| App Store, iPhone | **6.9" portrait 1320 × 2868** (1290 × 2796 and 1260 × 2736 are accepted too) - App Store Connect scales the largest set down for every smaller iPhone | PNG or JPEG, no transparency. Up to 10 per locale; we ship 10. The en-GB locale reuses the en-US images |
| App Store, iPad (from 1.6.0) | **13" portrait 2064 × 2752** (2048 × 2732 is accepted too) - scaled down for every smaller iPad | At least one, up to 10. Five are prepared: the slides 4, 5, 6, 7 and 9, the ones with one device ([ipad.md](../ipad.md) "What the store needs") |
| Google Play, phone | **1080 × 1920** PNG/JPEG, 9:16 (sides 320-3840 px, long side ≤ 2.3 × short side, ≤ 8 MB) | 2-8 per device type; we ship 8 (captions.json). At least 4 at ≥ 1080 px are needed to be eligible for promotion. fastlane uploads `images/phoneScreenshots/` in file-name order: keep the frame ids as file names |
| Google Play, feature graphic | **1024 × 500** JPEG or 24-bit PNG, no transparency | See below |
| Icons | App Store 1024 × 1024 PNG, no transparency, no rounded corners (Apple masks it); Google Play 512 × 512 32-bit PNG, full square (Google masks it) | See the icon brief below |

## Google Play feature graphic (1024 × 500)

- **Chosen (2026-12-14)**: the running mascot on the waves of the pictures (`play.py`), instead of the mascot on plain coral.
- **Text**: captions.json `feature_graphic` - pictures 1 and 2 in one, "Everything for puzzlers and speed puzzlers".
  Nothing else: no "Best", "#1", "Top", "New", "Free", "Sale" (research D §4), no rating, store badge or price, no app
  name or icon (the store shows them next to it), no phone.
- **Where it shows**: as the cover of a promo video (none planned) and in large-format collections and ads.
- **Safe zone**: keep the logo and the text inside the centre ~80 % and away from the bottom-left corner; Play may
  overlay a play button (when a video exists) and crops it on some surfaces. Must still read at small sizes.
- **Background**: brand gradient or a soft coral tint; no transparency.

## App icon brief

**Chosen (2026-12-02): Prism tint** - the exact logo on a pastel coral/cyan/violet tile (`tools/store-assets/icon/build_icons.py --install prism`). The brief below is the round-1 brief, kept for reference.

- **Start from the logo** `public/img/speedpuzzling-logo.svg`: a stopwatch whose body is a jigsaw puzzle piece, navy
  outlines, a coral → purple → cyan gradient fill, speed lines on the left.
- **What it must say in one glance**: *puzzle + time*. The stopwatch-on-a-piece is exactly that; keep it.
- **Simplify for 60 px**: drop the thin speed lines (or keep 2 thick ones), thicken the outlines, fewer clock ticks
  (12, 3, 6, 9 only, or none), drop the faint second-hand shadows. Test at 29, 40, 60 and 180 px.
- **Background**: a full-bleed solid or soft gradient square (white or a very light tint of indigo `#4e54c8`), no
  transparency, no rounded corners in the file (both stores mask). Mark centred at about 70-75 % of the width, inside
  Google's safe circle (the inner 66 % stays visible under every Android mask).
- **No text**, no "MSP" letters, no badges, no price, no "free".
- Same icon on both stores and inside the apps (`ios/MySpeedPuzzling/Assets.xcassets/AppIcon`, Android adaptive icon:
  foreground = the mark, background = the colour; monochrome layer = the mark in one colour for themed icons).
