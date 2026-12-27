# Sharing a page (links)

What a player can send to somebody else, from which page, and how it works on each platform. Pictures of a result (the
square card, the story card, Copy / Save image) are a separate sheet: [result-share-image.md](result-share-image.md),
[home-feed/phase-3-reactions-share.md "The share sheet"](home-feed/phase-3-reactions-share.md#the-share-sheet),
Puzzled 2026 its own ([puzzled-2026.md](puzzled-2026.md)).

Trigger (2026-12-14): Ciara, an Android tester, wanted to send a puzzle to a friend from the app (e.g. into an
Instagram chat). On the web she copied the address bar; the apps have none, and the puzzle page had no Share.

## One mechanism

Every link share is `_share_link_button.html.twig` → `share_link_controller.js`:

| Where it runs | What a tap does |
|---|---|
| iOS / Android app (shell advertises `share`) | the system share sheet with the link (bridge `share`, `{url, title}` - no binary change: the component shipped with the first builds) |
| A browser with `navigator.share` (phones, Safari, Edge) | the browser's own share sheet |
| Any other browser (desktop Chrome, Firefox) | the link is copied, the label says "Link copied" for 2 s (beside a page's title, `_page_head.html.twig`, the floating message says it and the button keeps its width); inside a ⋯ menu the menu stays open for that moment |

The link is always the page's clean absolute address - never `?return=` / `?return_title=` or a filter of the viewer.
The icon is the platform's own share glyph: Android's three joined dots (`bi-share`) in the Android app, the box with an
arrow (`bi-box-arrow-up`, iOS's symbol) on iOS and the web.

## Which pages, and why there

A page gets Share when a guest can open its address and it is about one thing worth sending: a puzzle, a player, a
result, an event, a series, an organization, a gallery, a list a player made public.

| Page | Where Share sits | Gate | Since |
|---|---|---|---|
| Puzzle (`puzzle_detail`) | "⇪" in the corner of the picture (its name for screen readers and as the tooltip; beside the puzzle's name from 992 px; until 2026-12-23 a chip under the buttons), **and** the first item after Add solving / Stopwatch in ⋯ - so the compact bar that replaces the header while scrolling has it too. Not a fourth square beside Add / Start / ⋯: measured 2026-12-15, the row then needs 346-378 px in de, es, fr and pushed ⋯ off 360-390 px phones | not while a competition keeps the puzzle secret (`is_shareable`: `hide_until` in the future - only its organisers see the page) | 2026-12-15 |
| Event (`event_detail`), edition (`edition_detail`) | a labelled button at the end of the header's buttons, right before the ⋯; on a phone without room for its word a round one (`event_parts/_share_and_more.html.twig`) | `is_publicly_visible` - no drafts, unapproved events or organiser-only pages | 2026-12-15 |
| Series (`competition_series_detail`) | the same | `series_publicly_visible` | 2026-12-15 |
| Organization (`organization_detail`) | a labelled button after its follow star (`event_parts/_share_action.html.twig`) | `organization.isPublic` (no draft, no organization waiting for approval) | 2026-12-15 |
| A player's lists: collections, system collection, wishlist, solved, unsolved, sell & swap, lending | `_share_button.html.twig` in the list header (owner only, while the list is public - the callers' existing gates) | unchanged | 2026-12-15 (before: a dropdown with the address in a text field and a copy button + "Tag us @MySpeedPuzzling" - a web widget that could not hand the link to another app) |
| Player profile | own profile: Share button in the header; everybody's: "Share profile" in ⋯ | - | earlier |
| Result | "Share link" in a result's ⋯ (feed, result detail); the own result's share sheet for pictures | the result's own rules | earlier |
| Galleries, photo wall, event photos, a collection's "Share the solved ones", Compare | their own Share buttons | their own access rules | earlier |

**Long press**: in the apps any link to a page of the site (a puzzle row, a player's name) already has Open / Copy link /
Share (bridge `link-menu`, [mobile-apps/native-chrome.md "Link menu"](mobile-apps/native-chrome.md)) - the quiet way for
people who know it; the buttons above are the visible way.

## Decided against (for now)

- **A Share button in the apps' native top bar** on the puzzle page (iOS `square.and.arrow.up` / Android `share` - the
  bar can draw it without a binary, the old profile bar did). Jan's v5 decision keeps the same bar actions on every
  page (Search, Messages, Notifications, ☰); a per-page fourth icon would also crowd Android's bar past Material's three
  actions. The button sits in the page instead. Ask Jan if the bar should get it.
- **Brand and artist pages, a pair/team page**: lists of puzzles or results reached from a puzzle or a profile, rarely
  sent on their own - the long press covers them. Add the same button if players ask.
- **A league page** (`league_detail`): worth sending (a team's table), but its header has no actions row yet - it needs
  a small design of its own (where Share sits beside the facts box). Next candidate.
- **A puzzle's offers** (`marketplace_puzzle`): the puzzle page's Share carries the offers badge's way there.
- **Sharing the puzzle's picture** with the link: both shells share either a link or an image, not both; a link's preview
  (og:image = the puzzle's own picture) shows it in chats anyway. The picture itself on Android: tap it, long press -
  Share image / Save image / Copy image (`image-menu`).

## Tests

`tests/Controller/SharingButtonsTest.php` - each surface with the web and both app user agents: Share present, the
clean URL (no `return`), the platform's icon, and the gates (secret puzzle, draft event).
