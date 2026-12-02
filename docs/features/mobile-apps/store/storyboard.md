# Store screenshots, feature graphic and icon - storyboard

The brief for whoever produces the store visuals. Captions in all 6 locales: [captions.json](captions.json) (the
source of truth for the texts; `python3 tools/store-metadata/check.py` checks their lengths and banned words).
Why this order and these rules: [research/D-store-marketing.md](../research/D-store-marketing.md) §3 and §4.

## Rules for every frame

- **Portrait, real app UI.** Each frame is a real screen of the app (the native tab bar visible at the bottom), framed
  by a short headline at the top. No device frame needed; if one is used, the same one for all frames.
- **The first three frames carry the listing.** Search results show the first three portrait screenshots on the App
  Store; on Google Play most people see the first two or three before scrolling. They must say what the app is, on
  their own, without the description.
- **Only features that are free in the app.** Capture as a **signed-in player without a membership** (or as a guest
  where noted). Nothing that is members-only (`templates/membership/_benefits.html.twig`): no difficulty icons or
  difficulty filter, no predicted times, no statistics charts, no leaderboard chart, no achievements, no Insights, no
  own collections beyond the default one, no "Sell" / "Lend" actions. A reviewer who sees a feature in the screenshots
  and then finds it locked asks "how do I get this?" (D5, research C).
- **Nothing about buying**: no membership badge, no "Become a member", no price, no trial. Prices of second-hand
  puzzles on the marketplace are physical goods between players and are allowed, but keep them small (frame 8).
- **Made-up people only.** Capture on the **sandbox** (`sandbox.myspeedpuzzling.com`, made-up players and results,
  real catalogue pictures) or on local fixtures - never on production with real players' names and photos.
  Sandbox accounts are members by default (sandbox README §1): use a sandbox account whose membership has been
  removed, or check every frame for the members-only elements listed above. Hide the sandbox banner, if any.
- **Puzzle pictures are other companies' artwork.** Prefer puzzles whose box picture is a landscape/illustration without
  a big brand logo; never make a brand's logo the focus of a frame; no brand name in a caption. (Open question for Jan
  whether to show branded box art at all - see the launch plan's questions.)
- **Headline**: one line where possible, max two; ≤ 28 characters is the aim (captions.json). Big type: it has to be
  readable at thumbnail size in search results (about 1/3 of the phone width). Subline optional, smaller, one line.
- **Caption band ≤ 20 % of the image height** - Google Play's own rule for taglines on screenshots (research D §4); the
  same layout is used for the App Store. Apple may read caption text as a search signal (unconfirmed, research D §1), so
  the captions use the listing's words (puzzle, times, stopwatch, leaderboards).
- **Alt text** (Google Play asks for it per screenshot): the frame's headline + subline from captions.json.
- **Same structure in every locale**: the UI in the screenshot is in the caption's language (the site switches by
  locale: `/en/…`, `/cs/…` (Czech has no prefix: `/…`), `/de/…`, `/es/…`, `/fr/…`, `/ja/…`). Re-capture per locale; do
  not reuse English UI under a translated caption.
- **Status bar**: clean (full battery, signal, time 9:41 on iOS simulator, `adb shell` demo mode on Android).
- **Brand**: coral `#fe696a` (primary, the site's theme colour), indigo `#4e54c8` (accent), navy `#2C3679` (logo
  outlines), light backgrounds. Caption band in a soft tint of one brand colour, the same across all frames, so the
  set reads as one strip.

## Sizes (what to deliver)

| Store | Required | Notes |
|---|---|---|
| App Store, iPhone | **6.9" portrait 1320 × 2868** (1290 × 2796 and 1260 × 2736 are accepted too) - App Store Connect scales the largest set down for every smaller iPhone | PNG or JPEG, no transparency. Up to 10 per locale; we ship 8. iPhone only, no iPad set. The en-GB locale reuses the en-US images |
| Google Play, phone | **1080 × 1920** PNG/JPEG, 9:16 (sides 320-3840 px, long side ≤ 2.3 × short side, ≤ 8 MB) | 2-8 per device type; we ship 8. At least 4 at ≥ 1080 px are needed to be eligible for promotion. fastlane uploads `images/phoneScreenshots/` in file-name order: name them `01-….png` … `08-….png` |
| Google Play, feature graphic | **1024 × 500** JPEG or 24-bit PNG, no transparency | See below |
| Icons | App Store 1024 × 1024 PNG, no transparency, no rounded corners (Apple masks it); Google Play 512 × 512 32-bit PNG, full square (Google masks it) | See the icon brief below |

## The frames (conversion order)

Captions below are English; all locales in captions.json. "Tab" = the native tab that is selected.

### 1 - Time and track your puzzles (`01-puzzle-times`)
- **Message**: this is where your puzzle times live, and you see at once how you compare.
- **Screen**: puzzle detail `/en/puzzle/{puzzleId}` of a popular 500-piece puzzle with many solve times, as a signed-in
  non-member **who has solved it**. Tab: Puzzles.
- **Show**: the big puzzle picture at the top, the fastest / median time, the start of the times table with the
  player's own row visible (scroll so it is on screen, or pick a puzzle where they are in the top 10).
- **Headline**: "Time and track your puzzles" - subline "Log every solve and see where you rank".
- **Designer**: highlight the player's own row (soft coral outline); keep the puzzle picture large - it is the most
  colourful thing in the whole set and makes frame 1 stand out in search results.

### 2 - Built-in puzzle stopwatch (`02-stopwatch`)
- **Message**: time a solve right in the app.
- **Screen**: stopwatch `/en/puzzle-stopwatch/{puzzleId}` running (e.g. 0:47:12 - a believable 500-piece time),
  signed-in non-member. Tab: Add.
- **Headline**: "Built-in puzzle stopwatch" - subline "Solo, in pairs or as a team".
- **Designer**: the big digits are the hero; crop away empty space below them.

### 3 - Climb the leaderboards (`03-leaderboards`)
- **Message**: speed puzzling is a sport with rankings - and you can be in them.
- **Screen**: Leaderboards `/en/ladder/solo/500-pieces` (or `/en/msp-rating`), guest or non-member. No country filter
  (members-only). Tab: Community.
- **Headline**: "Climb the leaderboards" - subline "By piece count, plus the MSP Rating".
- **Designer**: the top rows with avatars and flags; made-up names only (sandbox).

### 4 - 45,000+ puzzles, real times (`04-puzzle-database`)
- **Message**: the biggest reason to install even before your first solve: every puzzle with real community times.
- **Screen**: puzzle database `/en/puzzle` (Puzzles tab), guest is fine, list showing pictures, piece counts and times.
  No difficulty column/icons (members-only).
- **Headline**: "45,000+ puzzles, real times" - subline "See how long a puzzle takes before you start".
- **Designer**: a grid/list with colourful, mixed pictures; avoid a screen full of one brand. The number must stay true:
  the homepage counter showed 46,652 puzzles on 2026-12-02 - "45,000+" is safe; update only upward.

### 5 - Find puzzle competitions (`05-events`)
- **Message**: there is a real-world scene - competitions, results, people to puzzle with.
- **Screen**: events agenda `/en/events`, guest is fine, showing upcoming events with dates and places.
- **Headline**: "Find puzzle competitions" - subline "Events calendar, results and puzzle partners".
- **Designer**: sandbox events with made-up names; if production is used, ask Jan first (questions in launch-plan.md).

### 6 - All your solves in one place (`06-profile`)
- **Message**: your own puzzling history and progress.
- **Screen**: own player profile (Profile tab), signed-in non-member with ~30 solves: header with avatar, XP level,
  the results list with photos. No achievements block, no statistics charts (members-only).
- **Headline**: "All your solves in one place" - subline "Your profile, XP levels and puzzle collection".

### 7 - Meet fellow puzzlers (`07-community`)
- **Message**: a community, not just a timer.
- **Screen**: Players page `/en/puzzlers` (Community tab) or the Hub's live activity feed with recent solves.
- **Headline**: "Meet fellow puzzlers" - subline "Follow friends and their latest solves".

### 8 - Find your next puzzle (`08-marketplace`)
- **Message**: puzzles change hands between puzzlers.
- **Screen**: marketplace `/en/marketplace`, guest or non-member, a list with pictures; prefer listings marked swap /
  lend to keep prices out of focus.
- **Headline**: "Find your next puzzle" - subline "Browse the marketplace and message sellers".
- **Designer**: optional last frame - drop it if the set looks better with 7.

## Google Play feature graphic (1024 × 500)

- **Message**: "Speed puzzling in your pocket" as an image: the MSP mark (stopwatch on a puzzle piece) on the left,
  one short line of text, and a cropped phone or a fan of 2-3 colourful puzzle pictures on the right.
- **Text**: captions.json `feature_graphic` - EN "Time it. Log it. Rank it." Nothing else - Google bans "Best", "#1",
  "Top", "New", "Free", "Discount", "Sale", "Million Downloads" on it (research D §4); no rating, no store badge, no
  price. The app name is shown by the store next to it. JPEG or 24-bit PNG without alpha.
- **Where it shows**: as the cover of a promo video (none planned) and in large-format collections and ads.
- **Safe zone**: keep the logo and the text inside the centre ~80 % and away from the bottom-left corner; Play may
  overlay a play button (when a video exists) and crops it on some surfaces. Must still read at small sizes.
- **Background**: brand gradient or a soft coral tint; no transparency.

## App icon brief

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
