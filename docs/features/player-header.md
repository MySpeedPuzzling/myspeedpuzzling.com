# Player header (issue #224)

Status: **built 2026-10-03** as a header with chips and big buttons, **one small row since 2026-12-27**: first on every page but the
profile, then on the profile too. What stood beside the name there is the line under its tabs (below).

- Issue: https://github.com/MySpeedPuzzling/myspeedpuzzling.com/issues/224
- Design canvas: https://claude.ai/artifact/M45MsP7nY6Hmm7HMDr6NQU (today, variant A on phones, its edge cases,
  alternatives B and C, A on desktop)
- Reference: the puzzle page header (`docs/features/puzzle-leaderboard-chart.md` "Update 2026-10-02",
  canvas https://claude.ai/artifact/Pwno1G7wGRf3VvecqLnbbD)

## What it replaced

A sticky one-line breadcrumb (`avatar · tier icon · name (cut at 145 px) · #CODE / [Profile ▾]`) whose dropdown was
both the page switcher and the action menu (Favorite, Compare, Block hidden in it), plus three rows on the profile page
alone: the membership badge, "Send message", and the owner's share-link input. Used by 24 templates.

## Jan's decisions (2026-10-03)

| | Decision |
|---|---|
| Layout | one small row and the tabs on every page of a player (2026-12-27). Until then **A + B**: the header of variant A, the bar of variant B |
| Tab labels | short: Profile · Results · Statistics · Insights (own only) · Library (`player_header.tabs.*`). Five since 2026-12-26: they fit a phone of 390 px in all six languages. Calendar, Achievements and People you follow are rows on the profile (`docs/features/player-profile.md`) |
| Country | the flag on the avatar only - the meta line is just `#CODE` |
| Skill tier | opted out of rankings = **nothing**; not ranked yet = "No tier yet" (members only); see the rules below |
| Owner-only pages | a one-line strip instead of the header (reasoning below) |
| "Tag us @MySpeedPuzzling" | dropped with the share input |
| Favorite button | **filled while the player is in your favorites** (a toggle that shows its state), outline otherwise |
| Repeated page titles | "Puzzle library of X" is visually hidden (kept as the H1 for search engines and screen readers) - the header and its tab say it. "Activity calendar" is visible since its tab left |
| People you follow | **personal**: the way in and the page exist only for the owner, and the page also lists who follows *you* (see "The page People you follow") |
| Achievements | `player_achievements` (`/en/player-achievements/{id}`, 2026-10-11): the catalogue rows with this player's tiers, Earned / Next up / All. Only members have achievements: the page is open for a member (public) and for a non-member owner (the member tease), never a non-member's for others; its way in is a row on the profile (`docs/features/player-profile.md`), on somebody else's once there is a medal; behind the launch switch (`XpFeatureGate`); opting out of XP does not hide it. The owner's unrevealed tiers are "?" rows leading to the reveal page. The showcase summary and the user menu's "My achievements" link here; `/achievements` stays the catalogue of all achievements |

**Why the strip on owner-only pages:** the header answers *whose page is this*, *what can I do with this person*, and
*where else can I go*. On the owner's own forms and histories (edit a collection, sell/swap settings, export …)
the answer to the first is always "mine", the actions (Share, Edit profile) have nothing to do with the form, and
navigation is the back button's job. The header would also stay in sight while one scrolls a form. Visitors never reach these pages (403/404). The strip keeps the orientation for
44 px: `avatar · Name › Library`, both links.

## The header

One row and the tabs right under it, the same on every page of a player and at every width, so the page's own content is in sight at once:

```
(◯) Clara Berg                   [⇪] (⋯)      the round button: on a phone on the profile only
    #CLARAB · Member                          Share (own) or Follow (somebody else's), with its word from 768 px
 Profile   Results   Statistics   Library
```

| | |
|---|---|
| The row | 52 px high: picture 44 (52 with its ring), 14 px, name over the code, ⋯ 44 (Android 48). Name 18 px, code 13 px; from 992 px 22 and 14 |
| The tabs | 4 px under the row, from 992 px 8 px. They stand at the same height for everybody and on every page, so nothing moves when one goes from tab to tab |
| A long name | on a phone two smaller lines, as high as the one (`PlayerHeader::$nameLength` counts the letters: from 768 px there is always room). It breaks at the same place on every page: where the round button is missing, its room stays free. What is longer still ends with "…" and is whole in the `title` |
| Large letters | the name keeps its size and takes up to three lines, the code its whole height. Below 360 px the code grows to 21 px at most: six wide letters (`#MWXKWM`) are whole beside two buttons |
| Member | below 380 px the gem alone, the word for a screen reader |
| Stays | the level ring (a link to the level, its number for a screen reader: `XpRing` `variant="slim"`), the flag, Member, the H1 where the page has none |
| Only on the profile | the owner's Share, Follow on a phone, the line under the tabs. Own organizations and "Private profile" are in "About you" (`player_profile/_about_you.html.twig`) |
| Behind ⋯ | everything one can do: Message, Compare, Edit profile too. Follow and Share are there as well. Follow is a button because it shows a state, Share because it is what the profile is for |
| Hidden private profile | picture, "Hidden Puzzler", code, ⋯, Follow from 768 px; no tabs |

**It is in the page once**: one ⋯, one row of tabs. Every button of the row is white, also Share: the profile's coral button is the page's
own ("Add a solve", "Reveal it"), and a followed player's star is the filled one.

**While the page scrolls** (`slim_header_controller.js`, `_player-header-slim.scss`):

- **Below 992 px the row itself stays** under the site's header, plain `position: sticky`. A second bar would show the same picture,
  name and tabs a little smaller a moment later. Nothing in the row changes when it gets there, and it reaches 1 px under the
  site's header, so a rounded height leaves no line between them. Its white reaches the screen's edges as paint only
  (`box-shadow`, cut by `clip-path`): `50vw` counts a scroll bar and would make the page wider. One box around it clips sideways,
  `<main>` - never a second one (the lesson of Home's chips, `HomeFeedOneClipTest`).
- **In a window lower than 26em it does not stay** (`min-height: 26em`, in the styles and the script): it would take half of a phone
  held sideways (about 200 of 390 px), or of one whose browser has letters of 200 %. No other bar comes then, and the height it tells is 0.
  Not while a window is open: the keyboard of the Android app makes the page that low too, and the row behind the window went and
  came back. It keeps what it did when the window opened (`is-kept`).
- **"Member" is there whole or not at all**: what does not fit beside the code wraps with its dot out of the one line. It stays in the
  page for a screen reader.
- **A hidden private profile has no tabs** and so no line under it: it gets the thin line while the page runs under it.
- **From 992 px it becomes a bar of 58 px**, as on the puzzle page, once it has scrolled away: the same elements in one row
  (`is-thin`, set together with the height that keeps its place, so nothing under it moves). Going back it takes its own place as soon as
  that is as low as the bar, so there is never a moment without either.
- **`--compact-bar-height`** is the height of whichever stands there. "Jump to me", anchors, the search that goes to the top and the
  names of the columns land below it. What gets the focus by Tab or Shift+Tab stops below it too (`scroll-margin-top`).
- **Android app**: the row turns grey together with the app's bar (`is-stuck`, `_native-app.scss`), like every strip docked there.

`compact_bar_controller.js` and `_compact-bar.scss` are the puzzle page's alone.

- Tabs are the shared `_tabs.html.twig` (`DESIGN.md` "The Tabs Rule"). They fill the row when they fit and scroll sideways otherwise, the hidden side fading; the current tab is scrolled
  into view (`scroll_tabs_controller.js`), again when a turned phone or a resized window hides it. On a phone the words stand closer and the label "New" is left out, so that
  five fit at 390 px. Statistics carries `rel="nofollow"` (SEO plan 2026-10).

### Who sees what

`isHidden` = `player.isPrivate and not own` (`isPrivate` already means *hidden from this viewer* -
`PrivateProfileAccess` decides it in `GetPlayerProfile`). A player the viewer blocked is a 404 before the header.

| Part | Own profile | Someone else's | Hidden private profile | Guest |
|---|---|---|---|---|
| Name | real name or `#CODE` | same | "Hidden Puzzler" | same rules |
| Button | Share (profile) | Follow | Follow | Follow (→ sign-in) |
| ⋯ menu | Share profile, QR code, Edit profile, Who can see my profile (if private) / Export data, Referral Program | Add to/Remove from favorites, Send message (if `canMessage`) / Add to comparison - or Open comparison + Remove from comparison, Share profile / Block player | no comparison items | Add to favorites, Add to comparison (→ sign-in), Share profile |
| Tabs | 5 | 4 (no Insights) | none | 4 |

**Artist** (docs/features/artists/README.md "P6"): a player who looks after artist pages gets a small "Artist" link under
the line of numbers on the profile ("Artist: A, B" for several) - `PlayerProfile::$artistPages`, a subselect of `GetPlayerProfile::byId()`
(no query of its own, only pages that exist), never on a hidden private profile (`isHidden`).

**Compare** (docs/features/player-comparison.md, D11) - `PlayerHeader::$compare`, decided from the viewer's own profile
row (`comparisonLineUp`, no query): `add` = not in the viewer's Solo line-up → a POST form (`comparison_add`, stateless
CSRF, `return` = this page) that adds and comes back with a flash linking the comparison; `open` = in it →
a link to `comparison?kind=solo` and "Remove from comparison"; `sign_in` = a guest → `login?return=` this page; null = own
profile or a hidden private profile. A line behind ⋯; on somebody's profile "You both solved 12 puzzles" leads to the comparison too.

`canMessage` = signed in, not own, and `allowDirectMessages` or an accepted conversation (`HasExistingConversation`,
queried only when DMs are off). It moved from `PlayerProfileController` into the component, so Message works on every
page with the header.

**Level ring** around the picture (`<twig:XpRing variant="slim">`): an arc toward the next level and "Lv 12" on its lower edge, on every
page of the player; it takes no room, and the flag of a photo stands above it. A screen reader hears the level once, as the link's name.
The thin bar of a computer has the arc alone. The picture links to the owner's XP history (`xp_history`) or, for anybody else, to
`xp_explainer`. **A photo opens large** in the viewer of the results' photos (`photo_viewer_controller.js`), on every page with the row;
"Lv 12" is then that link, beside the photo's and never inside it (`XpRing::$pictureOpens`). Its area to tap is 44 x 24 px on a
phone, 44 x 28 on a computer: below it the tabs begin, and the middle of the picture always opens the photo. Not shown while `XpFeatureGate` hides XP from the viewer, for a player who opted out of the experience system, or on a
hidden private profile.

### The line under the tabs (`<twig:PlayerStanding>`, profile only)

Skill tier, place on the MSP Rating ladder, karma, and under them the signs hardly anybody has: the team, a moderator, an artist.
What there is nothing of is not shown, and with nothing at all there is no line.

```
+-------------------------------------------------+
| [◆]  Expert ›            | #13 ▲1 ›   | 86 ›    |
|      Top 12.4%           | MSP Rating | Karma   |
|      ▬▬▬▬▬───────── ◈    |            |         |
+-------------------------------------------------+
```

One white card, a thin line between its parts and a small arrow in each: every part opens something. The first part is the big one, with
its sign on a pale square of its colour: the tier, "No tier yet" or the lock; where there is none of them, the place or karma. At least
56 px high; one row where the three fit, otherwise place and karma go under the tier together: nothing is cut or left out. In letters of
200 % on a phone the big part drops its sign, its name says the same. From 768 px the parts are
equally wide. The template builds each part of the same pieces (sign, words, way); `_player-standing.scss` alone says where they stand.
On one's own profile the big part has the way to the next tier (`SkillTierStanding::wayToNextTier()`: from the start of this tier to the
start of the next, never drawn empty or full) with that tier's sign at its end, and without a tier "6 of 10 puzzles", how many count.
Somebody else's has no bar, and neither has the highest tier, a private profile or the lock. "Top 12.4%" is the player's own share, in every tier: the same
number in the same words as on the card on Statistics (one macro, `own_share`; `player_skill.skill_percentile` rides on the profile row).
It runs from "Top 0.1%", never 0.0, to "Top 100.0%".
Why it looks like this: `docs/design-system/decisions/puzzles-and-results.md` (`phead`, `pline`).

| Part | Shown | Leads to |
|---|---|---|
| Skill tier (500 pieces) | to a member; "not yet" without one, except for a private profile. A private player's stored tier shows its name to those who may see the profile, without the share | the skill tier card (below); for a new tab, without JavaScript and for a private profile `player_statistics#how-fast`. Without any result `methodology#skill-tier` |
| The lock in its place | to a signed-in viewer without a membership, **only beside a place or karma**: a page never opens with nothing but what one cannot see. Never to a guest | `#membersExclusiveModal` |
| Place, with ▲ ▼ since a week ago | while on the ladder; 1 to 3 wear the ladder's medal (`.lb-rank-podium`) | the MSP Rating card (`msp_rating_card`), which is a page as well |
| Karma | above 0, not hidden by its player, after the launch switch (`XpFeatureGate`); "∞" in gold for a player with kudos | own: `karma_history`, somebody else's: `karma_leaderboard` |

Out of the rankings (`ranking_opted_out`) = no tier, no lock, no place. A private profile hidden from the viewer has no line at all.

**The two cards** open in the window of the shared player card (`players_card_controller.js`, attribute `data-standing-card`, which only the
Twig functions `tier_card()` and `place_card()` write): under the tapped part on a computer, a sheet from the bottom on a phone.

- *Skill tier* (`skill_tier_card`, `SkillTierCardController`): "Faster than 87.6% of players", the share, what it was a week ago (▲ = the
  share got smaller, counted from the two numbers as they are written), the way to the next tier or how many puzzles count; links to
  Statistics, for oneself without a rating to the way to one (`#way-to-msp-rating` there), and to how it works. It answers only inside the frame; the address by itself redirects to Statistics. Whether there is
  anything to show decides `Value\SkillTierStanding`, the same object as on the line. Everybody else gets one and the same 404: guest, no
  membership, private, blocked, out of the rankings.
- *MSP Rating* (`msp_rating_card?standing=1`): the card of the ladder without the person, the shortcuts and the buttons, all of which are on
  the page behind it; instead the leaderboard and how it works.

**What it costs**: the line has no query, with one exception: one's own profile without a tier yet counts its puzzles
(`GetSkillTierProgress::countingPuzzles()`, which stops as soon as there are enough). The share a week ago is read when the card opens.
`xp_total`, `level`, `karma` ride on the profile row; `GetPlayerProfile::byId()` also carries the 500-piece skill tier and
the MSP Rating place (`GetPlayerRatingRanking::sqlRankOf()`; it counts the ladder's players by id against the few off it - partial index
`custom_player_off_ladder`, docs/database-indexes.md - instead of joining every counted row to `player`).

### Pages

| Template | `<twig:PlayerHeader …>` |
|---|---|
| `player_profile` | `tab="profile" :heading="true"` (the name is the page's H1), `<twig:PlayerStanding>` right after it |
| `player_results` | `tab="results" :heading="true"` |
| `player_statistics` | `tab="statistics" :heading="true"` |
| `insights` | `tab="insights"` |
| `player_favorite_puzzlers` (with `:heading="true"`), `activity_calendar`, `player_achievements`, `player_achievements_hidden` | `tab="profile" :within="true"`: pages behind the profile without a tab of their own. The tab "Profile" is marked and leads back up |
| `puzzle_library` | `tab="library"` (its own H1, visually hidden) |
| list views: `collections/detail`, `wishlist/detail`, `unsolved_puzzles/detail`, `solved_puzzles/detail`, `sell-swap/detail`, `lend-borrow/detail` | `tab="library"` (`aria-current="true"`, not `"page"`) |
| owner-only: `collections/{create,edit,edit_system,edit-item-comment}`, `wishlist/edit`, `unsolved_puzzles/edit`, `solved_puzzles/edit`, `sell-swap/{edit_settings,history}`, `lend-borrow/{edit_settings,history}` | `tab="library" :compact="true"` (strip) |
| `export-puzzler-data`, `result_photos/grid` (a player's photos, for visitors too: a private player's page is a 404 for strangers before it) | `:compact="true"` (strip without a section, no query) |

`tab` is validated into `Value\PlayerHeaderTab` (`from()`: a typo fails the page), which owns each tab's route,
label key, owner-only flag and nofollow.

## Code

- `src/Component/PlayerHeader.php`, `src/Value/PlayerHeaderTab.php`
- `templates/components/PlayerHeader.html.twig` (row and strip), `src/Component/PlayerStanding.php` + `templates/components/PlayerStanding.html.twig`,
  `templates/player/_follow_button.html.twig`, `templates/player/_member_word.html.twig`,
  `templates/player/_header_actions_menu.html.twig` (⋯, `data-nosnippet`),
  `templates/player/_header_tabs.html.twig`, `templates/player/_share_profile_button.html.twig`
- `assets/controllers/share_link_controller.js`: the share sheet, otherwise copy + "Link copied" for 2 s (a menu stays
  open 1.2 s to show it). The shared title follows the player's own privacy setting, never the viewer.
- `assets/controllers/scroll_tabs_controller.js`, `assets/controllers/slim_header_controller.js`
- `assets/styles/_player-header.scss`, `assets/styles/_player-header-slim.scss`, `assets/styles/_player-standing.scss`, avatar `xl` in `_leaderboard.scss`
- Favorite/Remove links carry `?return=` (the current page): `ToggleFavoritePlayerController` goes back there
  (`ReturnUrl::tryFrom()`), otherwise to the profile as before.
- `PlayerProfileController` no longer runs `GetRanking::allForPlayer()`, `GetFavoritePlayers::forPlayerId()` and
  `GetTags::allGroupedPerPuzzle()` - the template had not used them.
- Tests: `tests/Controller/PlayerHeaderTest.php`, `ProfileProgressionTest`, `KarmaPagesTest`, `MspRatingHistoryPagesTest`.

## The page "People you follow" (personal since 2026-10-03)

Jan: whom you follow is yours alone, and the page also shows who has *you* in favorites.

- `PlayerFavoritePuzzlersController` (`player_favorite_puzzlers`, `/en/player-favorites/{playerId}`): only the owner
  gets a 200 (`noindex, nofollow`, personal title); guests and other players get a **302** to that player's profile
  (old links and search results still land somewhere; never a 301 - the answer depends on the viewer). The way in
  is a row on one's own profile (`player_profile/_rows.html.twig`).
- The list = `GetFavoritePlayers::forPlayerId()`, now ordered by name, hidden private players last by code
  (this order applies to every caller). A followed private player who does not allow you stays listed by code.
- "People who follow you" = `GetFavoritePlayers::followersOf()` → `Results\PlayerFollowers` (players + a count):
  players you blocked and players who blocked you are left out completely; a private follower hidden from you is
  only **counted** ("+ 2 private puzzlers") - the statement returns no id, code or name for them. Served by the GIN
  index on `favorite_players`.
- Rows: `templates/_player_line.html.twig` (avatar with the flag, name, `#CODE`; a star on followers you have in
  favorites; `assets/styles/_player-line.scss`) - the same line as for the people chosen for a private profile or a
  collection. The page: `assets/styles/_favorite-puzzlers.scss`; two columns from 768 px.
- Tests: `PlayerFavoritePuzzlersControllerTest`, `Query/GetFavoritePlayersTest`, new methods in
  `BlocklistCanaryTest` and `PrivateProfileCanaryTest`.
