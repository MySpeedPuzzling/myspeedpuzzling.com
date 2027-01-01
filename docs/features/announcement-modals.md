# Announcement modals

Modals the site opens by itself - "try membership for free", a future "this is new". Every player gets
each of them **at most once, ever**, never two of them close together, and never in the middle of
something. Built 2026-09-21 together with the [free trial](free-trial/README.md), its first user.

Replaces the single `player.modal_displayed` boolean (one modal at a time, no memory of who saw the
previous one, no targeting, marked as "displayed" by any HTML response - even with the modal disabled).

## How it works

| Piece | Role |
|-------|------|
| `Value/AnnouncementModal` | enum, one case per modal; case order = priority; `template()` → `templates/modals/announcements/_{value}.html.twig`. The template **stays in the code for good** - rules decide when it shows, never an edit of `base.html.twig` |
| `Services/AnnouncementModals/AnnouncementModalRule` | one tagged service per modal: "is this viewer the audience right now?" - answered from the `PlayerProfile` it is handed, **without querying** (it runs on every full page view of every signed-in player) |
| `Services/AnnouncementModals/ResolveAnnouncementModal` | picks at most one modal per page view (`forCurrentRequest()`, uses nothing up); `isOffered()` + `claim()` when the page asks for it. `ResetInterface` (worker mode) |
| `announcement_modal_controller.js` | the marker in the page: waits until the page settled, asks, puts the answer into the page |
| `ClaimAnnouncementModalController` | `POST /-/announcement-modal/{_locale}/{modal}`: the modal's HTML for the one request that won the claim, 204 for everybody else |
| `player_modal_impression` | `player_id`, `modal`, `displayed_at`, `seen_at`; **unique (player_id, modal)**, cascades with the player |
| Twig `announcement_modal()` | called once, in `base.html.twig`, which renders only a hidden marker with the claim address |

### Order of checks (cheapest first)

1. main request, not an error sub-request; `GET`; no `Turbo-Frame` header, not XHR (a fragment has no place for it); no page the browser loads ahead (`Sec-Purpose: prefetch`)
2. no `?return=` (a step of a flow), route not on `QUIET_ROUTES` (membership, checkout, voucher, sign-in/registration/password/account, edit profile, add/edit time), not admin / API.
   Every page of a stopwatch and of puzzle chess is on it, and a test reads the routes so that none is forgotten: a clock runs or is about to
3. in the apps only a modal whose `AnnouncementModal::showsInApps()` says so (the Christmas greeting; never one that
   offers a membership - the apps sell it through their stores), and never on a page the apps open as a sheet
   (`NativePathConfiguration::ALL_MODAL_ROUTES`); nor a page an app's own HTTP client fetched
   (`PlatformDetector::isAppHttpClient()`): nobody sees it
4. signed in
5. no announcement modal shown to this player in the last `COOLDOWN_DAYS` (14) - except a modal whose
   `AnnouncementModal::ignoresCooldown()` says so (the XP launch reveal: the first thing a player sees after the
   launch; the next modal's pause then counts from it; the Christmas greeting: it lives for three days)
6. first enum case with no impression yet whose rule says yes
7. the page carries the marker; nothing is used up yet
8. in the browser: the page stayed **visible for 2 seconds** (`SETTLED_MS`), no Turbo visit under way, no preview, no other
   window or menu open, nobody typing, no message of ours still there ("Thank you!") - looked at again every second
9. **claim** - the server checks 4-6 once more, renders the modal, then claims it

A page that fails 1-3 or never gets through 8 does not use the modal up - it waits for the next page that can take it.

Ordinary page views cost **no query**: impressions ride on the viewer's own profile
(`GetPlayerProfile::byUserId()` → `PlayerProfile::$modalImpressions`, one correlated subselect, index-only).

### Never twice, and not lost either

The claim happens **right before the modal opens**, not when a page is rendered (`ClaimAnnouncementModalImpressionHandler`):

```sql
INSERT INTO player_modal_impression (...) VALUES (...) ON CONFLICT (player_id, modal) DO NOTHING
```

Only the request whose insert wrote a row gets the modal's HTML. Two tabs at once, a retried request - they meet on the
unique index and one wins. No answer, an error, a 404 of the previous build during a deploy: no modal, never a second one.
Turbo's copy of the page (Back) holds neither the modal nor the marker.

Until 2026-12-24 the claim was made while the page was rendered. A page nobody got to see used the one time up: the iPhone
app loads a page up to three times within 1.5 s while it starts, each load wiping the one before. 10-14 % of all
impressions (web-only modals too) were never confirmed as opened. Hence the 2 seconds: asking as soon as a page is there
would open the modal on the second load and lose it to the third. What is left: a page left in the split second between the
claim and the opening. Never "offer it again when `seen_at` is missing": a blocked report would mean a second display
(Jan 2026-12-24: rather not at all than twice).

### Counting

`seen_at` is filled by the browser (`autoshow-modal` Stimulus controller → `POST /-/announcement-modal-seen`
on `shown.bs.modal`). It can only confirm a claimed impression and decides nothing - with one exception:
**`xp_launch_reveal`** reports no `seen_at` when it opens; its `seen_at` is set when the player revealed the level
(the level puzzle's first tap, `POST /-/xp-launch-level-revealed`, `XpLaunchLevelRevealedController`), and the reveal
page reads it (`GetAnnouncementModalSeen`): level already revealed = the achievement deck starts without the level card,
otherwise the level card comes first (docs/features/xp-levels/README.md §The launch reveal). For that modal "really
opened" in the admin numbers therefore means "the level was revealed".

- **Admin → "Free trial & modals"** (`/admin/free-trial`): per modal - players it was shown to, how many
  really opened (%), last 7 days, last shown (first shown in its tooltip).
- SQL: `SELECT modal, count(*) AS displayed, count(seen_at) AS seen FROM player_modal_impression GROUP BY 1;`

`displayed` is a number of *players*, since nobody gets a modal twice.

## The modals

| Case (priority order) | Rule | Audience |
|---|---|---|
| `xp_launch_reveal` | `XpLaunchRevealRule` | every player with a counted solving time (`PlayerProfile::$hasSolvingTime`), not opted out of XP, once the XP launch switch is on; ignores the pause. Its template is the reveal's first step (`XpLaunchRevealModal` component - its queries run on that one page view only). Opening `/my/xp-reveal` claims the same impression (docs/features/xp-levels/README.md "The launch reveal") |
| `christmas_2026` | `Christmas2026AnnouncementRule` | every signed-in player (members too) registered at least 3 days ago, on the web and in both apps, 24-26 December 2026 only (absolute dates: the text is about the redesign of that month); ignores the pause, most active players saw `gift_voucher` just before. No link, only "Back to puzzling". Picture `_christmas_2026_scene.html.twig`, styles `_christmas-window.scss` (coral sky, Jan's pick of two): the last piece of a jigsaw tree glides in, then the lights come on |
| `gift_voucher` | `GiftVoucherAnnouncementRule` | every signed-in player (members too) registered at least 3 days ago, only 15 Nov - 20 Dec. "Gift a voucher" opens the gift page (`gift_membership`); docs/features/gift-vouchers.md "Announcement modal" |
| `free_trial_offer` | `FreeTrialOfferRule` | players who can start the free trial right now (since 2026-12-02 brand-new accounts too) |

Tests: every fixture player has seen `xp_launch_reveal` long ago (`XpLaunchRevealSeenFixture`), otherwise it would open
on the first page view of nearly every test; the modal's own tests delete that row first.

## Adding a modal

1. Case in `AnnouncementModal` (position = priority).
2. `templates/modals/announcements/_{value}.html.twig` - copy `_free_trial_offer.html.twig`: keep
   `id="announcement-modal"`, `data-controller="autoshow-modal"` and the two `data-autoshow-modal-*` values. It is
   rendered for the claim request, not the page: the page's address is `page` (null when it is not ours), never
   `app.request`.
3. A class implementing `AnnouncementModalRule` (autoconfigured). If it needs data that is not on
   `PlayerProfile`, add it to `GetPlayerProfile::byUserId()` - do not query from the rule.
4. Texts in all six locales.
5. Tests: the rule, and a case in `tests/Controller/AnnouncementModalTest.php` (`OpensAnnouncementModal::announcementOn()`
   = open the page and ask). When a page asks: `tests/announcement-modal-harness.mjs`.

Panther note: fixture players are registered "now". Since 2026-12-02 the free trial offer has no age gate
(`FreeTrial::MINIMUM_ACCOUNT_AGE_DAYS = 0`), so it opens on the first ordinary page a fixture player stays on and would intercept
clicks - `AbstractPantherTestCase::loginUser()` asks for it once right after signing in. A new modal that
reaches fixture players needs the same: give its rule a way to stay out of browser tests.

## Leftover

`player.modal_displayed` is still mapped (deprecated, unused). The blue-green deploy keeps the previous
build - which selects it - serving while the new one migrates, so the column is dropped one release later.
