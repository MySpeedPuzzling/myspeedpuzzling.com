# Homepage

The marketing homepage (`HomepageController`, `templates/homepage.html.twig`, `assets/styles/_homepage.scss`), redesigned
on 2026-12-07 in the spirit of the apps' new guest Home (`docs/features/mobile-apps/guest-home.md`). The proposal Jan
approved for production: https://claude.ai/artifact/QGZorJHkmj59b9bWjPtqCo.

## Who sees it

- Guests at the domain root `/` (English) and at `/cs`, `/de`, `/es`, `/fr`, `/ja`.
- Signed-in players only on the locale paths: the domain root sends them to their hub (`HomepageController`), so the page
  keeps a signed-in variant (hero: "Add a puzzle" + "Go to your hub", closing: "Finished a puzzle today?").

## The page, top to bottom

1. **Hero.** The drifting wall of puzzle covers (`_cover_wall.html.twig`, modifier `web`) on the right (on a phone on
   top, the text starts on its fade), the title "Your puzzles, all in one place" and the apps' subline - one message
   for relaxed and fast puzzlers alike (never "compete" first). Guest buttons like the apps: "Create a free account"
   (filled), "Sign in" (outline), then a text link "Browse 49 000+ puzzles without an account". The numbers label
   ("49 000+ puzzles · 12 500+ puzzlers") sits on the wall, rounded down to 500 (`RoundedDownCount`). No eyebrow line
   above the title (Jan: it read as generic AI design).
2. **Today in the community** (`_community_today.html.twig`, modifier `web`) lifted onto the hero's fade: today's count
   as the panel's big number, the all-time numbers (pieces placed, puzzles solved, hours, puzzlers - one locale format),
   the latest solves and "See what everyone is puzzling" (→ the live feed). When nobody is named yet the panel keeps
   its place with a line (`community_today.empty`).
3. **Everything for your puzzling.** Three cards with the existing illustrations (track / leaderboards / events); on a
   phone they swipe sideways and the next card peeks in.
4. **Find your next puzzle.** The catalogue count, a GET search form into the puzzle list (`?search=`, the
   `PuzzleSearch` LiveProp), the popular brands as logo chips (`CatalogueStatsProvider::mostPopularBrands()`, without
   the three brands the sentence links) and "All N brands" (→ the brand directory). No EAN count (Jan).
5. **What is speed puzzling?** The keyword section with the guide link.
6. **Closing band**, centered, running straight into the footer (the footer's `margin-top` is dropped after it).

Gone: the racetrack intro, "Why would I join?", "Help us grow", "Start today", the zig-zag sections with the icon tile,
the separate scoreboard and its count-up animation, the old "Your next puzzle could be your fastest." band.

## Data and guarantees

- `community` and `wall_rows` come from `CommunityShowcase` - one anonymous snapshot for everybody (10 minutes), the
  home-screen widget's rules for who is named (`GetCommunityPulse`: public players nobody blocked, solo, nothing
  suspicious). The signed-in variant uses the same snapshot on purpose: a viewer's own view never enters a shared
  cache, and the strictest rule already hides every blocked and private player. Pinned by `BlocklistCanaryTest` and
  `PrivateProfileCanaryTest` (guest at `/`, signed-in on `/cs`).
- The wall leaves out licensed-character art (`GetShowcaseCovers`), unapproved and hidden puzzles and hidden images.
  Five rows of six different covers (`CommunityShowcase::wall(WALL_ROWS_WEB)`, the apps' guest Home four), repeated
  only when the catalogue has fewer than 30 covers.
- "Today in the community" shows a puzzle's cover unless its image is held back (the placeholder then; the solve
  itself stays). A puzzle not approved yet shows its cover too, like its own page (Jan, 2026-12-22; 12-08 to 12-22 it
  was the placeholder) - the wall still takes approved puzzles only.
- SEO: the page `<title>` and meta description are unchanged (Jan, 2026-12-07). The H1 no longer says "speed puzzling";
  the title tag and the "What Is Speed Puzzling?" H2 still do. Every internal link the old SEO sections carried stays
  (`HomepageControllerTest::testTheHomepageKeepsItsInternalLinks`). Check the query "speed puzzling" (670 clicks,
  position 2.5 in the three months before) in Search Console a few weeks after the release.
- Performance: the largest paint stays text - the H1, or on a phone possibly the subline (both come in the same paint); the covers are 200 px images with `fetchpriority="low"` and fixed
  sizes, the illustrations below are lazy. The drift continues from the clock across reloads and stops with
  `prefers-reduced-motion`.
