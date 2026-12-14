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
- **Big numbers, kept true.** Rounded-down floors ("600,000+ solve times"), refreshed monthly and before every release by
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
  `slides.json`, 6 locales). They replace round 5's ten frames on the App Store; Google Play keeps the eight frames
  below until it gets the same look (at 1080 × 1920, with the number only - Play bans "largest" in screenshots).
  - Two audiences: regular puzzlers, whom the word "speed" scares, and speed puzzlers. Slides 1 and 2 read as one sentence,
    "Everything for puzzlers" / "and speed puzzlers", with two phones crossed over both; slide 3 "All in one app" shows
    real pieces of the app as tiles; 4-6 are the puzzler's own questions ("Who has that puzzle?", "Will I finish it
    tonight?", "What should I solve next?"); then events, the live results with "600,000+", progress, comparing.
  - The look: one wave background through the whole row in the logo's colours (navy, then coral → pink → violet → blue and
    back), running on behind the store's gap; white titles with a thick navy edge (a darker blue on the navy slide 1). **Rejected:** jigsaw-piece
    backgrounds, 3D props, holes in the phone, icon lists, ice blue and orange.
  - "The world's largest collection of puzzle times" stands on slide 8 only, right under its number (`check.py`).
  - Slide 8's people are made up (sandbox); everybody else agreed. No admin buttons, "New" badges or shop offers in a capture.

## Rules for every frame (Google Play set)

- **Portrait, real app UI.** Each frame is a real screen of the app (the native tab bar visible at the bottom), framed
  by a short headline at the top. The compositor (`tools/store-assets/screens/compose.py`) draws one generic device
  frame (layout A) or a rounded card (layout C) - the same for every frame of a set.
- **The first three frames carry the listing.** Search results show the first three portrait screenshots on the App
  Store; on Google Play nearly half of the visitors see only the first two (SplitMetrics 2024, ~3,500 tests). Frames
  1-3 therefore tell the whole story on their own: track (1), the puzzle library (2), progress (3). Frame 1's chart is
  members-only (the time-distribution chart of a puzzle), and so is frame 3's; the descriptions name them.
- **Members-only features may appear** (the apps sell the membership by in-app purchase, V1-PLAN WP10). Apple 2.3.2:
  the description must say which featured items need a purchase - every store description has a "Membership"
  section listing them, and `captions.json` marks such frames `"members_only": true`. The frames themselves carry no
  "Membership" pill (Jan, round 4): render without `--members-mark`. **Never a price**, a plan
  name, a "Become a member" button, a trial or a discount in a frame. Marketplace prices are other players' prices
  for physical puzzles, but a price is a price: no marketplace frame, and no "offers from $…" chip in any frame
  (puzzle detail: crop or scroll past it).
- **Real people only with consent.** Captures come from real accounts whose owners agreed (the hero accounts; the
  list of who agreed is kept outside the repo, in the store lab, never here - the repo is public). **Every other
  player visible in a frame needs consent too**: pick screens whose only subject is a consenting player (profile,
  statistics, result detail, rating card, compare between two consenting players), and on a leaderboard show only
  the consenting rows - mask or crop the rest. No chat, no private messages, no private profiles, no notifications
  with other people's names.
- **Box art is other companies' artwork.** Prefer puzzles whose picture is a landscape or illustration without a big
  logo; never make a brand logo the hero of a frame; no brand name in a caption.
- **Headline**: one line where possible, max two; ≤ 28 characters is the aim (captions.json). Big type, readable at
  search-result size. Subline one line, smaller.
- **Caption band ≤ 20 % of the image height** - Google Play's rule for taglines; the same layout serves both stores.
  Apple may read caption text as a search signal (unconfirmed, research D §1), so captions use the listing's words
  (track, puzzle, times, stopwatch, leaderboards).
- **Alt text** (Google Play asks for it per screenshot): the frame's headline + subline from captions.json.
- **Same structure in every locale**: the UI in the screenshot is in the caption's language (the app follows the
  phone language; on the simulator `-AppleLanguages "(cs)"`). Re-capture per locale; never English UI under a
  translated caption.
- **Status bar**: 9:41, full battery, full signal (`xcrun simctl status_bar … override`, Android demo mode).
- **Brand**: coral `#fe696a`, indigo `#4e54c8`, navy `#2C3679`. One background theme for the whole set: **prism**
  (the pastel coral/cyan/violet of the chosen Prism tint icon) unless Jan picks another.

## Sizes (what to deliver)

| Store | Required | Notes |
|---|---|---|
| App Store, iPhone | **6.9" portrait 1320 × 2868** (1290 × 2796 and 1260 × 2736 are accepted too) - App Store Connect scales the largest set down for every smaller iPhone | PNG or JPEG, no transparency. Up to 10 per locale; we ship 10. iPhone only, no iPad set. The en-GB locale reuses the en-US images |
| Google Play, phone | **1080 × 1920** PNG/JPEG, 9:16 (sides 320-3840 px, long side ≤ 2.3 × short side, ≤ 8 MB) | 2-8 per device type; we ship 8 (the frames marked `play` in captions.json - their numbers skip 07 and 08, the order is kept). At least 4 at ≥ 1080 px are needed to be eligible for promotion. fastlane uploads `images/phoneScreenshots/` in file-name order: keep the frame ids as file names |
| Google Play, feature graphic | **1024 × 500** JPEG or 24-bit PNG, no transparency | See below |
| Icons | App Store 1024 × 1024 PNG, no transparency, no rounded corners (Apple masks it); Google Play 512 × 512 32-bit PNG, full square (Google masks it) | See the icon brief below |

## The frames (conversion order)

**Google Play's 8 frames** (Jan, round 5; 7 and 8 below were App Store only and left with the App Store's own slides, 2026-12-14). Play allows 2-8 phone screenshots and needs ≥ 4 at
≥ 1080 px for promotion; Apple allows 10, but only the first three show in search and most visitors never scroll past
the second (research D §3, SplitMetrics 2024). The order: **track → library → progress** (frames 1-3, the ones in
search results), then compare, the tools (stopwatch, puzzle picker), the sport (leaderboards, achievements - App Store
only), the numbers and the community. `captions.json` says per frame which sets carry it (`stores`); `check.py` keeps
the App Store set at ≤ 10 and the Play set at ≤ 8.

Captions below are English; all locales in captions.json. "Hero A/B" = the consenting accounts (names in the store
lab's draft notes only). "Members" = the hero feature needs a membership (listed in the description).

| # | id | Stores | Headline (EN) / subline | Screen | Who is visible | Members |
|---|---|---|---|---|---|---|
| 1 | `01-track` | both | **Track every puzzle you finish** / See where your time lands among N puzzlers | Puzzle detail of a well-known landscape puzzle as the hero sees it: solo stats with her best time, the time-distribution chart with "You" in the middle of the pack (lifted out as a magnified callout) | the signed-in hero only (her avatar, her time as "You"); the leaderboard rows stay below the fold | yes (chart) |
| 2 | `02-library` | both | **Track your puzzle collection** / Wishlist, lending and swaps in one place | The hero's own puzzle library: her collection with box pictures and her times on the cards (Display: My times), the wishlist and lending entries in view | hero only; no sell/swap list, no marketplace prices in view | no |
| 3 | `03-progress` | both | **See how much faster you get** / Your average time, month by month | Own profile scrolled to the average-time-by-month chart | hero only | yes |
| 4 | `04-compare` | both | **Compare with others** / Your times next to friends and the fastest puzzlers | Compare (`/compare?with=…`, no write): hero A next to hero B, head to head on the puzzles both solved | heroes A and B only | no (1 person); charts tab yes |
| 5 | `05-stopwatch` | both | **Time your solves in the app** / Solo, in pairs or as a team | Stopwatch running with a puzzle attached (Add tab) | nobody | no |
| 6 | `06-picker` | both | **Pick your next puzzle** / Tell it your mood, get a puzzle from your shelf | Puzzle Picker ("What should I solve next?") after a draw from the hero's collection: one puzzle with her times and the community average, the free mood filters (pieces, brand, never solved) above | hero only | no (free filters) |
| 7 | `07-leaderboards` | App Store | **Leaderboards on every puzzle** / See who leads and how close you are | Puzzle detail of a landscape puzzle where heroes A and B hold places 1 and 2: the time-distribution chart with "You" marked, then the top four rows of the solo table | heroes A and B and places 3-4 (all four consented, nothing masked) | yes (chart) |
| 8 | `08-achievements` | App Store | **Collect achievements** / From Bronze to Diamond, shown on your profile | The hero's achievements page, medals from Bronze to Diamond | hero only | yes |
| 9 | `09-solve-times` | both | **600,000+ solve times** / Know how long a puzzle takes before you start | Puzzles tab: the database list, pictures, piece counts, community times | nobody | no |
| 10 | `10-community` | both | **Join the puzzling community** / Events, results and puzzle partners | Events agenda (`/events`) | organisers' event names (public events) | no |

Notes per frame:

- **1** is the only frame that must explain the app alone: a real puzzle, how many people solved it and where *your*
  time lands. "You" in the middle of the pack (not near the top) says the app is for every puzzler, not only the fast
  ones. The subline's N is the solo puzzler count shown on the final production capture, typed to match the screen
  in each locale's number format (not a floor, not touched by `refresh_numbers.py`). Hide one-off hints and moderator
  bars by dismissing them before the capture - never by editing the page; scroll the price chip out of view.
- **2** is the puzzle library (Jan, round 5: it matters to every puzzler, collectors too). Pick a hero whose
  collection has recognisable box art without big brand logos; keep the sell/swap list and any price out of view.
- **3** is the self-improvement promise. A long, falling line is the point - pick the hero and piece count whose
  average time visibly drops.
- **4** Jan's "Compare with others": the free head-to-head with one other puzzler. With a top speed puzzler as the other
  side it doubles as "you vs the fastest". The members' Charts tab is the alternative capture.
- **6** the Picker draws at random: capture after a draw that lands on a puzzle with good box art; the free filters
  only (no members' difficulty or predicted-time filter in view).
- **7** the two fastest players on a well-known puzzle, places 1 and 2, with places 3 and 4 below them - all four
  consented. Mask any further row that comes into view. Scroll past the marketplace chip. Its subline must not repeat
  frame 1's "where your time lands".
- **8** achievements are members-only; the description's Membership section names them.
- **9** carries the big number; `refresh_numbers.py` updates the caption, then re-render this frame.
- **10** answers the feature graphic's "Join the community". Real events need Jan's OK (launch-plan question 3).

Alternatives kept for A/B tests later (Apple product page optimisation, Play store listing experiments, research D §7):
the MSP Rating card with "Place day by day" (free, a strong chart, but it shows the current ladder place, so only
when that place is the story), the members' Compare charts, the own profile with the latest solves and finish photos
(round 3's frame 1: "Track every puzzle you solve" / "Times, photos and your whole puzzling history"), and round 4's
frame 5 `personal-best` ("Beat your personal best" / "Every attempt on a puzzle, charted": the result detail with one
hero's attempts chart, members), which left the set in round 5.

## Google Play feature graphic (1024 × 500)

- **Chosen (2026-12-02)**: the running mascot on coral, "Mascot, bolder headline" (`build_feature.py` variant
  `mascot-bold`), with the final headline.
- **Text**: captions.json `feature_graphic` - EN "Track your puzzles. Join the community." Nothing else - Google bans "Best", "#1",
  "Top", "New", "Free", "Discount", "Sale", "Million Downloads" on it (research D §4); no rating, no store badge, no
  price. The app name is shown by the store next to it. JPEG or 24-bit PNG without alpha.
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
