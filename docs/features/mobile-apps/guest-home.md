# The apps' guest Home

The Home tab of the iOS and Android apps when nobody is signed in: `native_welcome` (`/native/{locale}/welcome`, also
`native_signed_out` where a sign-out lands), `NativeWelcomeController` → `templates/native/welcome.html.twig`. People
see it right after installing, on every Home tap, after signing out and after deleting their account. It is a home
screen, not a tutorial - the Getting started guide after sign-up stays where it is.

Redesigned 2026-12-07 with Jan (proposals: claude.ai artifact "Guest Home Proposals", v3). Two audiences: puzzlers
who already use the website and want to sign in in one tap, and newcomers who need to see what this is in a few
seconds.

## What it shows, top to bottom

1. **The puzzle wall**: four tilted rows of real puzzle covers drifting sideways, fading to white where the text
   starts. The rows behind the text are quieter so nothing competes with it (Jan on the emulator, 2026-12-07: full opacity
   was too busy, 30 % too faint): the third (behind the title and subline) and the fourth (Jan's round 2) at 65 %. Decorative (`aria-hidden`).
2. **The numbers pill**: the mascot + "49,000+ puzzles · 12,500+ puzzlers" - every approved puzzle of the catalogue but a secret
   one (`hide_until`, `CatalogueNumbersProvider`) and the registered players, rounded down to the nearest 500 (`RoundedDownCount`, Twig
   `|rounded_down`) and written with the locale's thousands separator like the store listings (en 12,500 · cs/fr
   12 500 · de/es 12.500); below 1,000 as it is. It never counts up (the page is loaded fresh on every Home tap).
3. **Title + subline**: "Your puzzles, all in one place" / "Keep every puzzle you finish, at your own pace or against
   the clock, and see what puzzlers around the world are doing." Not "Your puzzle times": that spoke to speed puzzlers
   only and turned relaxed puzzlers away (Jan). Never "compete" or times alone.
4. **Sign in** (filled - most installs at launch are web players, Jan) and **Create an account** (outline), both with
   `return=/native/after-sign-in`; "Browse puzzles without an account" → the Puzzles tab (`tab-links`) or the list.
5. **Today in the community**: "1 271 puzzles finished by 640 puzzlers" and the three latest solves (cover, puzzle,
   player · pieces, the time small on the right - "38:12" under an hour, `|shortTime` - with "x min ago"; a relax
   solve has no time), each a link to the
   puzzle; "See what everyone is puzzling" → the live feed `recent_activity` (public; the page the home-screen widget
   opens too). Left out when nobody can be named from the last 24 hours. It refreshes on every Home tap (the page is
   never kept), not when the app comes back to the foreground - accepted for now (docs/TODO.md). Its counts are written like the pill's
   (`|locale_number`). A soft shadow lifts the card off the white page.

The account-deleted notice (`AccountDeletedNoticeCookie`, account.md) floats over the wall, so nothing moves when it
goes.

## Data and caching

Built to be reused by the web homepage next round (Jan 2026-12-07 - not built for the web yet): the data service, the
round-down helper and the two partials are platform-neutral; the apps' look comes from a modifier class.

`CommunityShowcase` (`src/Services/`) - one snapshot for everybody, its own cache pool `community_showcase_cache`
(never the widget's entry: `community_v1.json` is native contract and its ETag a hash of the payload), plain arrays:

- `today()` - 10 minutes: `GetCommunityPulse::lastDay()`, the widget's rules for who is named (public players
  nobody blocked, solo results with a tracker, not imported, not suspicious, no secret puzzle). The solves carry the
  puzzle id and its image (`hide_image_until` respected) since 2026-12-07; the widget's JSON does not. A puzzle not
  approved yet shows no image (the placeholder cover - a player's upload nobody moderated never reaches a first screen,
  2026-12-08); its solve and the counts stay. The widget's JSON is untouched by this: it carries no image.
- `wall(rows)` - 10 minutes (a cover held back or a puzzle made secret leaves the wall soon): `GetShowcaseCovers::mostSolved(30)` = the most solved approved puzzles with a landscape
  cover (`image_ratio` 1.15-1.9; held-back covers and secret puzzles never), cached as the cover list
  (`community_showcase_wall_v2`) and cut into rows of six on every read: 4 rows here, 5 on the homepage
  (`WALL_ROWS_WEB`) - every cover once while there are 30. Fewer than 8 covers (a young catalogue, dev) leave the
  wall out (`guest-home--plain`); fewer than the rows need repeat.
- The pill's numbers reuse what the site already quotes: `CatalogueNumbersProvider` (approved, not secret puzzles -
  the homepage's and the tracker page's number, 6 hours) and `HomepageStatistics` (players, a minute).

Partials: `_cover_wall.html.twig` (`rows`, `modifier`) and `_community_today.html.twig` (`today`, `modifier`), texts
`community_today.*`; styles `assets/styles/_community-showcase.scss` - `.cover-wall--app`, `.community-today--app`
and the page's own `.guest-home*` (under `html.native-app`).

Canaries: `BlocklistCanaryTest` and `PrivateProfileCanaryTest` (the widget's tests request the guest Home too).
Tests: `NativeGuestHomeTest`, `NativeEndpointsTest`, `AccountDeletedNoticeTest`.

**No licensed-character art on the wall** (decided 2026-12-07, best effort): a puzzle whose name or image file name
matches `GetShowcaseCovers::LICENSED_NAME_PATTERNS` (Disney, Pixar, Marvel, Star Wars, Spider-Man, Toy Story, Frozen,
Lilo & Stitch, Inside Out, Harry Potter, Pokémon, Peanuts / Snoopy, Minions, Barbie, Looney Tunes, Asterix - about
1,700 on production) never becomes a wall tile: a marketing collage of such art on the apps' first screen is an IP
risk in App Review (guideline 5.2), and on the public homepage hero later. A licensed title named and filed without
its licence can still slip through - add a pattern when one shows up; a moderator's "licensed art" flag on the puzzle
would be the real fix (docs/TODO.md). "Today in the community" shows real solves unfiltered.

## Motion

Each row holds its six covers twice and moves by half its width (60/70/80/90 s, alternating direction), so the loop
has no seam. The page is never kept for Back (`NativeSnapshotPolicy`), so every Home tap renders it again: the rows'
negative `animation-delay` comes from the server clock, so the drift goes on from where it was instead of starting
over. `prefers-reduced-motion` stops it. Covers load from `img.myspeedpuzzling.com` (`puzzle_small`, 200 × 147 webp)
on a `$gray-200` tile.

## Platforms

Styles: `assets/styles/_community-showcase.scss` (see above). iOS 26: the page
scrolls under the glass top bar and the floating tab bar; Android: below the solid Material bar. The web homepage hero
in the same spirit is a separate next round (Jan 2026-12-07).
