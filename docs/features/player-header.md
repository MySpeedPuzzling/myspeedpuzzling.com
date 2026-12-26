# Player header (issue #224)

Status: **built 2026-10-03**, variant "A + B" of the design canvas.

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
| Layout | **A + B**: the header of variant A, the bar of variant B (it carries the page tabs on phones too) |
| Tab labels | short: Profile · Results · Statistics · Insights (own only) · Library (`player_header.tabs.*`). Five since 2026-12-26: they fit a phone of 390 px in all six languages. Calendar, Achievements and People you follow are rows on the profile (`docs/features/player-results-page.md`) |
| Country | the flag on the avatar only - the meta line is just `#CODE` |
| Tier chip | opted out of rankings = **no chip**; not ranked yet = "No tier yet" (members only); see the rules below |
| Owner-only pages | a one-line strip instead of the header (reasoning below) |
| "Tag us @MySpeedPuzzling" | dropped with the share input |
| Favorite button | **filled while the player is in your favorites** (a toggle that shows its state), outline otherwise |
| Repeated page titles | "Puzzle library of X" is visually hidden (kept as the H1 for search engines and screen readers) - the header and its tab say it. "Activity calendar" is visible since its tab left |
| People you follow | **personal**: the way in and the page exist only for the owner, and the page also lists who follows *you* (see "The page People you follow") |
| Achievements | `player_achievements` (`/en/player-achievements/{id}`, 2026-10-11): the catalogue rows with this player's tiers, Earned / Next up / All. Only members have achievements: the page is open for a member (public) and for a non-member owner (the member tease), never a non-member's for others; its way in is "Show all" of the profile's card, else a row; behind the launch switch (`XpFeatureGate`); opting out of XP does not hide it. The owner's unrevealed tiers are "?" rows leading to the reveal page. The showcase summary and the user menu's "My achievements" link here; `/achievements` stays the catalogue of all achievements |

**Why the strip on owner-only pages:** the header answers *whose page is this*, *what can I do with this person*, and
*where else can I go*. On the owner's own forms and histories (edit a collection, sell/swap settings, export …)
the answer to the first is always "mine", the actions (Share, Edit profile) have nothing to do with the form, and
navigation is the back button's job. The full header would push the form ~200 px down on a phone and bring a compact
bar with it while scrolling a form. Visitors never reach these pages (403/404). The strip keeps the orientation for
44 px: `avatar · Name › Library`, both links.

## The header

```
┌ avatar ┐  Name (20 px; H1 where the page has none)
│ + ring │  #CODE · ♥ Member · 🕶 Private profile    (14 px, $lb-secondary)
└─Lv 12──┘  [◆ Expert] [🏆 #14 MSP Rating] [karma - workstream F]
[ ★ Favorite ][ ✉ Message ][⋯]          own: [ ⇪ Share ][ ✎ Edit profile ][⋯]
 Profile   Results   Statistics   (Insights - owner only)   Library
```

- Avatar = `_player_avatar.html.twig` size `xl` (64 px phones, 72 px tablets, 96 px desktop): photo with the flag on
  its corner, the round flag without a photo, the initial without either, hat and glasses for a hidden profile.
- From 768 px the actions sit right of the name, unstretched; from 992 px avatar 96 and name 28 px.
- Buttons are 44 px; a label too long for 320 px (German) moves the next button to its own line instead of being cut.
- Tabs are the shared `_tabs.html.twig` (`DESIGN.md` "The Tabs Rule"). They fill the row when they fit and scroll sideways otherwise, the hidden side fading; the current tab is scrolled
  into view (`scroll_tabs_controller.js`). On a phone the words stand closer and the label "New" is left out, so that
  five fit at 390 px. Statistics carries `rel="nofollow"` (SEO plan 2026-10).
- **Compact bar**: avatar · name · `#CODE` · ⋯ with the tabs on a row under them (phones) or between them (992 px+).
  It is the puzzle page's bar, generalised: `compact_bar_controller.js`, `.compact-bar*` (`_compact-bar.scss`),
  `--compact-bar-height`. Its `head` target is the tab row (the actions row on a hidden profile).

### Who sees what

`isHidden` = `player.isPrivate and not own` (`isPrivate` already means *hidden from this viewer* -
`PrivateProfileAccess` decides it in `GetPlayerProfile`). A player the viewer blocked is a 404 before the header.

| Part | Own profile | Someone else's | Hidden private profile | Guest |
|---|---|---|---|---|
| Name | real name or `#CODE` | same | "Hidden Puzzler" | same rules |
| Chips | tier rules · MSP place (Member, Private profile on the #CODE line) | tier rules · MSP place (Member on the #CODE line) | none | locked tier · MSP place |
| Buttons | Share (quiet white while achievements wait to be revealed: "Reveal them" is the coral one) · Edit profile | Favorite · Message (if `canMessage`) · compare icon | Favorite · Message (if `canMessage`) | Favorite (→ sign-in) · compare icon (→ sign-in) |
| ⋯ menu | Share profile, Edit profile, Who can see my profile (if private) / Export data, Referral Program | Add to/Remove from favorites, Send message (if `canMessage`) / Add to comparison - or Open comparison + Remove from comparison, Share profile / Block player | no comparison items | Add to favorites, Add to comparison (→ sign-in), Share profile |
| Tabs | 5 | 4 (no Insights) | none | 4 |

**Artist** (docs/features/artists/README.md "P6"): a player who looks after artist pages gets a small "Artist" link on
the #CODE line ("Artist: A, B" for several) - `PlayerProfile::$artistPages`, a subselect of `GetPlayerProfile::byId()`
(no query of its own, only pages that exist), never on a hidden private profile (`isHidden`).

**Compare** (docs/features/player-comparison.md, D11) - `PlayerHeader::$compare`, decided from the viewer's own profile
row (`comparisonLineUp`, no query): `add` = not in the viewer's Solo line-up → a POST form (`comparison_add`, stateless
CSRF, `return` = this page) whose icon button adds and comes back with a flash linking the comparison; `open` = in it →
a link to `comparison?kind=solo`, tinted (`.is-active`); `sign_in` = a guest → `login?return=` this page; null = own
profile or a hidden private profile. Always an icon (44 × 44, `.more-btn` look, label in `aria-label` + `title`)
between Message and ⋯ - a label would fit all six locales only from 424 px. **Favorite folds to its star below 380 px
when the row also holds Message** (`@media (max-width: 379.98px)` + `.player-head-actions:has(> .player-head-message)`;
the label is `.player-head-favorite-label`, visually hidden; `aria-label`/`title` name it). Re-measured on the built
header in all 6 locales × {Message + favorite off, Message + favorite on, guest} × 320-1200 px: always one 44 px row.

`canMessage` = signed in, not own, and `allowDirectMessages` or an accepted conversation (`HasExistingConversation`,
queried only when DMs are off). It moved from `PlayerProfileController` into the component, so Message works on every
page with the header.

### Progression (2026-10-10, docs/features/xp-levels/launch-2026-10.md draft A)

- **Level ring** around the avatar (`<twig:XpRing variant="header">`): a progress arc toward the next level drawn
  outside the avatar, a "Lv 12" tab on its bottom edge (gold at Level 50), the flag moves to the top corner. The whole
  avatar links to the owner's XP history (`xp_history`) or, for anybody else, to `xp_explainer`. Not shown while
  `XpFeatureGate` hides XP from the viewer, for a player who opted out of the experience system, or on a hidden private
  profile - the avatar then renders exactly as without the ring. The compact bar keeps the arc (`variant="bar"`), no
  tab, no chips. The profile's old XP block (a second 52 px avatar + bar) is gone.
- **One chip row, at most three, one per family**: skill tier (rank colours, rules below, links `methodology`), MSP
  Rating place "#14 MSP Rating" (coral, links `msp_rating_ladder`; only while on the ladder - not private, not opted
  out of rankings), karma (teal, only above 0 - a marked slot in the template, filled by workstream F). Each pill is
  28 px with a 44 px hit area (`::after`). Member and Private profile are words on the `#CODE` line.
- **Zero queries**: `xp_total`, `level`, `achievement_points` ride on both profile rows; `GetPlayerProfile::byId()` also
  carries the 500-piece skill tier and the MSP Rating place (`GetPlayerRatingRanking::sqlRankOf()`, the profile card's
  number; it counts the ladder's players by id against the few off it - partial index `custom_player_off_ladder`,
  docs/database-indexes.md - instead of joining every counted row to `player`). The header's own `GetPlayerSkill` call is gone. `PlayerFavoritePuzzlersController` now passes the `byId()`
  row (the viewer's own row has no tier/place).
- Free visitors see one lock at most: the skill-tier chip (the profile's "Player Insights" lock button is gone).
- Styles: `assets/styles/_progression-profile.scss`. Tests: `tests/Controller/ProfileProgressionTest.php`.

### Tier chip (`PlayerHeader::tierChip()`, 500 pieces)

| Case | Chip |
|---|---|
| hidden private profile, or the player opted out of rankings | none |
| viewer is not a member (or a guest) | grey lock + "Skill tier", opens `#membersExclusiveModal` - not for a private profile, which has no tiers |
| member viewer, the player has a tier | the tier icon in its colour on a tint of it + the tier's name |
| member viewer, no tier yet | grey "No tier yet" - not for a private profile |

The tier rides on the profile row (`GetPlayerProfile::byId()`) - no query (2026-10-10; before it was one query for a member viewer).

### Pages

| Template | `<twig:PlayerHeader …>` |
|---|---|
| `player_profile` | `tab="profile" :heading="true"` (the name is the page's H1) |
| `player_results` | `tab="results" :heading="true"` |
| `player_statistics` | `tab="statistics" :heading="true"` |
| `player_favorite_puzzlers`, `activity_calendar`, `player_achievements` | `tab="profile" :within="true"`: pages behind the profile without a tab of their own. The tab "Profile" is marked and leads back up |
| `puzzle_library` | `tab="library"` (its own H1, visually hidden) |
| list views: `collections/detail`, `wishlist/detail`, `unsolved_puzzles/detail`, `solved_puzzles/detail`, `sell-swap/detail`, `lend-borrow/detail`, `lend-borrow/private` | `tab="library"` (`aria-current="true"`, not `"page"`) |
| owner-only: `collections/{create,edit,edit_system,edit-item-comment}`, `wishlist/edit`, `unsolved_puzzles/edit`, `solved_puzzles/edit`, `sell-swap/{edit_settings,history}`, `lend-borrow/{edit_settings,history}` | `tab="library" :compact="true"` (strip) |
| `export-puzzler-data` | `:compact="true"` (strip without a section) |

`tab` is validated into `Value\PlayerHeaderTab` (`from()`: a typo fails the page), which owns each tab's route,
label key, owner-only flag and nofollow.

## Code

- `src/Component/PlayerHeader.php`, `src/Value/PlayerHeaderTab.php`
- `templates/components/PlayerHeader.html.twig` (header, bar, strip, block modal - rendered once),
  `templates/player/_header_actions_menu.html.twig` (⋯, in header and bar: no ids, `data-nosnippet`),
  `templates/player/_header_tabs.html.twig`, `templates/player/_share_profile_button.html.twig`
- `assets/controllers/share_link_controller.js`: the share sheet, otherwise copy + "Link copied" for 2 s (a menu stays
  open 1.2 s to show it). The shared title follows the player's own privacy setting, never the viewer.
- `assets/controllers/scroll_tabs_controller.js`, `assets/controllers/compact_bar_controller.js` (was
  `puzzle_bar_controller.js`)
- `assets/styles/_player-header.scss`, `assets/styles/_compact-bar.scss`, avatar `xl` in `_leaderboard.scss`
- Favorite/Remove links carry `?return=` (the current page): `ToggleFavoritePlayerController` goes back there
  (`ReturnUrl::tryFrom()`), otherwise to the profile as before.
- `PlayerProfileController` no longer runs `GetRanking::allForPlayer()`, `GetFavoritePlayers::forPlayerId()` and
  `GetTags::allGroupedPerPuzzle()` - the template had not used them.
- Tests: `tests/Controller/PlayerHeaderTest.php`; `PlayerBlocklistTest` counts the block action twice (header + bar).

## The page "People you follow" (personal since 2026-10-03)

Jan: whom you follow is yours alone, and the page also shows who has *you* in favorites.

- `PlayerFavoritePuzzlersController` (`player_favorite_puzzlers`, `/en/player-favorites/{playerId}`): only the owner
  gets a 200 (`noindex, nofollow`, personal title); guests and other players get a **302** to that player's profile
  (old links and search results still land somewhere; never a 301 - the answer depends on the viewer). The way in
  is a row on one's own profile (`player_profile/_ways_in.html.twig`).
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
