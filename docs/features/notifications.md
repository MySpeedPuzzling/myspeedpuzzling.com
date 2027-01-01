# Notifications

The bell in the top bar, its dropdown and the notifications page (`/en/notifications`, all 6 locales).

## What the reader sees

- **Bell**: a number = news about the reader, a small dot = only new finishes of puzzlers they follow, nothing =
  nothing new ("The bell's count"), live over Mercure ("Live badge" below). The count element stays `hidden` when there
  is nothing, so the stream can fill it. Guests get no bell at all (2026-12-12 - a bell with a grey "0" for somebody who
  cannot have notifications).
- **Two lists** (below): news about the reader is the bell's list; the times of the puzzlers they follow are **one line** in
  it, which leads to a list of their own.
- **Dropdown**: a click on the bell opens 8 rows of news (`NotificationsDropdownController::SIZE`) and the line, with
  **Show all** under them, see "The dropdown" below. A middle click on the bell still
  opens the page.
- **Page**: 30 at a time (`NotificationsPage::PAGE_SIZE`, both pages). **Show more** loads the next 30 into
  `<turbo-frame id="notifications-from-<offset>">` (`?offset=`), which carries the next "Show more" - no JavaScript of
  its own. The frames have `target="_top"`, so the rows' links open their pages; only the "Show more" link names its
  frame. The first page marks everything read; the later pages read only and keep the marks of the visit (`?since=`).
  Back and the bell on another tab find it as it was left ("One sitting at the page" below).
- The page and the dropdown show the same list, `notifications/_sections.html.twig` ("The headings", "The rows").
- **"A puzzler you follow added a time"** (`NotifyWhenPuzzleSolved`) goes to the followers of every member of the result,
  once each, but never to whoever saved it (2026-12-16, a player who follows their pair partner was told about their
  own pair result).
- **"X added your shared result for Y"** (`TimeAddedWithYou`, 2026-12-28) goes to **everybody else with an account in the
  pair or team, whether they follow anybody or not** (since 2026-12-31; before, only to who follows somebody in it), instead of
  the row above: news about them, counted in the bell's number, in the bell's list. Nothing to a member who blocks somebody in
  the group; nothing for an import, a backlog marked as solved or official times saved together; a result not shown yet when
  it is shown. "New times from people you follow" does not switch it off. Its push is a kind of its own, on by
  default (`added_with_you`, push-notifications.md "A result added with you"). Somebody added by a later edit is told by
  "X edited your shared result for Y" (group-time-editing.md). Rows written before 2026-12-28 stay times of followed puzzlers.
- **"X wants to puzzle with you"** (`StopwatchTogether`, 2027-01-01): somebody put the reader on their shared stopwatch. Once per
  person and stopwatch, in the bell's list and number, in the page and the dropdown alike; there only as long as the page it
  opens is, so it goes with the stopwatch. Joining marks it read. Its push is of the category `together`
  ([stopwatch.md](stopwatch.md#the-invitation)).
- **The page is for the notifications** (2026-12-12, an Android tester: "a banner saying I denied these … takes up
  screen estate and seems impossible to hide"): the title, ⚙ (→ Notification settings, below) and the list. No status
  banner about the phone ever: granted and denied show nothing here - the state and the way to the phone's settings
  live on Notification settings. The one exception is a **one-time offer** in the apps that can push
  ("Get notified on this device", Turn on / Not now - push-notifications.md "The offer on the notifications page").
  The empty state is the same calm one on every platform (bell, "No notifications yet", Find puzzlers).

## Two lists (2026-12-28)

Jan chose: comments, applause, loans and answers on top, also a time a pair partner added for both; below them one line,
"7 new times", which opens the list. Nothing is taken away. Followed puzzlers' times are 99.7 % of the table - an answer to
the reader sank among them.

- **`Value\NotificationList`**: `AboutYou` = every type but `SubscribedPlayerAddedTime` (the rule of the bell's number and of
  its index), `FollowedTimes` = that one type. `forPlayer()`, `countUnreadForPlayer()`, `countNewSince()` and
  `MarkNotificationsAsRead` take one of them or both.
- **The times' page** (`FollowedTimesController`, `/en/notifications/times`): the same rows, headings, folding, applause,
  "Show more" and place in one sitting. Both pages are read by `Services\NotificationsPage`. Its "‹ Back" is `web-back`.
- **What is marked read:** opening the bell (page or dropdown) marks **both** lists, as always - so the bell is clear -, and
  the times are still new behind the line: the sitting knows it, a link from the dropdown carries `?since=`. The times' page
  opened on its own marks only the times.
- **The line** (`_times_line.html.twig`, `FollowedTimesLineReader`): how many finishes are new in this look - each one, not
  the folded rows, "99+" from `BADGE_CAP` -, up to three faces, the newest first. A Hidden Puzzler is counted and has no face;
  a blocked player's finish is not counted. It stands under "New for you", without such news above the first heading.
  Its dot goes once its list was opened in this sitting and comes back with the next finish.
- **Nothing new:** the line stays in its place, without a number or a dot: "Times from people you follow". No such times at
  all: no line. Times only: "Nothing about you yet…" above it, and no "Show all" in the dropdown (it would open the same
  single line).
- **Cost** (production, 2026-12-28, the reader with the most rows): the number and "any at all" under 1 ms, the faces 19 ms,
  only when something is new. The bell's list 17 ms, as before.
- **A push** of a followed time opens the times' page, one of a time added with the reader the bell
  (`mobile-apps/push-notifications.md`).
- The page's filter "All / About you" went with it; an old link with `?filter=you` opens the page.

## The rows (2026-12-17)

Proposal with the research and the reasons: approved by Jan 2026-12-17. One `<li class="ntf-row">` per notification in
`<ul class="ntf-list">`, three places: **who** (40 px avatar, the flag on its corner or the round flag itself -
`_player_avatar.html.twig` size `ntf`; a pair = both, a bigger team = the first and "+N"; a masked person or a row about
nobody = an icon), **what**, and the **puzzle's picture** at the right (at most 56 px in its own shape, no grey box).

- **A finish** (`_finish.html.twig`, `isFollowedFinish()`), three lines: name + when · the puzzle's name (never cut) +
  pieces · time (or Relax, or "Didn't finish: 430 / 500 pcs" - never called a solve) + pills + applause and comments.
  No "solved puzzle", no brand: the puzzle's name says more.
- **Everything else** (`_event.html.twig`) stays one sentence. Each type fills `who`, `text` and, where it has them,
  `quote`, `actions`, `image`. A filled button only where an answer is needed, the rest is a quiet link.
- **A click anywhere opens what the row is about** (`row_link_controller.js`): a finish its result detail, comments the
  thread, a lending row the puzzle… An avatar or a name is the profile.
- **Applause and comments in place**: the site's one control (`_compact_social.html.twig`, surface `bell`) with its own
  rules. `result_social_for()` reads both for the whole list: two statements more, however many rows
  (`NotificationRowsTest`). With a mouse the bubble puts the cursor in the comment field.
- **Privacy**: a Hidden Puzzler's row opens and offers nothing and carries no id. Where a private person is named on
  purpose (a loan, a request, a chat) it is the name alone - no link, picture, flag or id (`target_who`). **A secret puzzle is not named nor
  pictured** ("A puzzle kept secret for now"; a result added with the reader has a whole sentence of its own, `notifications.time_added_with_you_secret`, in its push too) - `puzzle_is_secret` = `PuzzleSecrecy` or any future `hide_until` (an
  approved puzzle hidden by hand too: the old row printed only the brand). Names and texts are escaped by hand where a
  translation prints with `raw` (`HtmlEscapingCanaryTest`).
- **Width**: the rows look at their list's own width (container query), not the screen's: under 380 px a pill keeps only
  its icon, two pills already under 520 px. The page's list is at most 720 px wide. Android: full width dividers.
- **The answer to a "Same box" suggestion** (2026-12-30, `PuzzleBoxSuggestionConfirmed`, `…Separate`, `…SamePuzzle`, `…Closed`): a
  line per answered card, the box or the first puzzle and "and 2 more" under the sentence. The row keeps only the card
  (`target_box_suggestion_id`); what it names is worked out when it is read, so a puzzle that is secret by then is not
  named (`BoxSuggestionNews`, multi-box/README.md "What whoever suggested it hears").
- A type this release does not know (a newer release writing during a deploy) is left out.
- **Cost** (production, 2026-12-17): the list's query as before (heaviest reader 17-21 ms, a typical one 2 ms).

## The headings (2026-12-17)

What is new is said by its place, never by coloured rows. `Value\NotificationLook::sectionOf()` puts every row under one
of `Value\NotificationSection`, in this order:

1. **New for you** - news about the reader (every type but a followed puzzler's finish) that is new **or of today**: it
   does not sink once it was seen. Nothing new in it = **For you**. Only in the bell's list.
2. **New finishes**. Only in the times' list.
3. **Today**, **This week** (the last 7 days), **Earlier** - the rest. The reader's own days (`HomeFeedReader::zoneOf()`).

- **The page is picked in that order in SQL** (`GetNotifications::places()`, the same rules; `ApplauseFoldsTest` compares the
  two). Under a heading comments stand first - somebody wrote words -, under "Earlier", which has no end, first in their month.
  A reminder (a round, an event, a stopwatch still running) stands above them while it is new and its round or event has not
  started (`EventRemindersTest`); once read or started it stands by its time like any other row.
- "Show more" reads one row before its offset: a section that goes on gets no second heading (`is-continued`). It is cut
  from the order of the page before, **however late it is asked** (an app's tab stays open for hours): for a further page
  `NotificationsSeen::since()` takes the look of any age, and "today" is the look's day, not the request's.
- Sticky while its rows scroll: in the dropdown and on the page from `lg` up - not on phones (iOS Safari moves a sticky
  line every frame). The list closed = "New for you" turns into "For you" and the line into the one without anything new
  (`data-new-heading`, `data-only-new`).

## Folding (2026-12-17, applause 2026-12-30)

### A followed puzzler's day

One puzzler's finishes of one day in one section are **one row from three on** (`NotificationListBuilder::FOLD_FROM`; on
production 39 % fewer rows, and two finishes keep their own applause in sight): how many, the puzzles' names, two
pictures (a puzzle solved twice = "Rolling Hills ×2"). A click on the row or its round button opens the list under it (`_fold.html.twig`,
`notification_fold_controller.js`), each finish with its time, pills, applause and comments. **Never folded**: pairs and
teams, a Hidden Puzzler's (a folded row would say that the three are one person), a secret puzzle. Everything is in the
answer already - opening asks for nothing.

### Applause, and "was faster than you"

A puzzler whose finishes many people applaud saw nothing but applause. From two finishes on, the applause under one heading is one
row: "Anna, Petr and 5 others applauded 4 of your finishes", the puzzles' names, two faces, two pictures. "Was faster than you"
folds the same way in a row of its own (`_fold_about.html.twig`, `NotificationFold`). One finish alone keeps its sentence.

- **A place, not a row.** The limit and the offset of a look count places: a fold is one, however many finishes it has. So the
  bell's eight places are eight different things, "Show more" never cuts a fold in two, and nothing comes twice. Folding after
  the picking would have turned eight rows into one or two.
- **Under "For you" and "Earlier" one per month** (the reader's months): "Earlier" has no end, and a fold that grew for ever would
  say nothing. Its name (`applause-earlier-2026-11`, `data-fold`) stays the same however much comes in, so an open one is found
  again after Back (`notifications_place_controller.js`). The dates at the bell's rows are of the reader's days too (`look.zone`), so a
  row of November never says "1 Dec".
- **The newest 20 finishes come with it** (`GetNotifications::FOLD_ROWS`), the next ones when the reader has scrolled to their end
  (`notifications_fold`, a lazy frame that knows the look of its list; one that fails says so, `docs/design-system/loading.md`).
- **Everybody is counted once**, however many finishes they applauded (`peopleOfFolds()`, one statement for all folds of the
  answer). The two newest have their name and face. Whom the reader blocks is left out, of the count too, and applause of theirs alone
  makes no row. Whoever is private to the reader, or blocks them, is a number.
- "Faster than you on 2 puzzles" counts each puzzle once, whoever was faster on it, and writes no "×2" after a name: that means
  "solved twice".
- **New** = one new finish in it is enough. "Show all, 3 more new" counts the finishes inside as shown.
- The bell's number is unchanged: it counts finishes with news, not folds.
- **The phone** has one note for all applause, at most every three hours, with the same words (`docs/features/home-feed/phase-3-reactions-share.md`).
- The followed puzzlers' times and the counts read the same rows as before: `forPlayer()` without a look and
  `oneForPlayer()` pick by time.

## New and seen (2026-12-17)

Jan, 2026-12-17: "reopening on the same page does not clear the bell and notifications stay unread". Opening the list
(dropdown or page) marks **everything** read at once (Jan, 2026-10-26); what was new still looks new while the reader
looks at it:

- **A row is new** when it is unread or was read at this look - `read_at >= new_since` (`Value\NotificationsSeen`). The
  answer carries the moment as `data-looked-at`; every further load of the same look sends it back as `?since=` ("Show
  new", "Show more"). Older than an hour = the look is over. New rows carry
  `data-new`, a small dot at the edge and a hidden "New" - never a coloured row.
- **Marked first, listed after** (both controllers): a row that arrives in between is in the list and still unread, so
  nothing is ever read without having been in a list.
- **Closing is having seen it** (the dropdown): the marks go with the closing, so the next opening marks only what is new
  then. A dropdown closed before its list arrived was not seen - the next opening sends that look's `since`.

### One sitting at the page (2026-12-28)

Somebody opens the bell, follows a line to a real page and comes Back for the next one: the list was loaded anew, everything
counted as seen, and what was open was closed. Looks at the page close together are now one sitting:

- **`NotificationsSitting`** in the session (`RememberedNotificationsSitting`): when its first look began, the last look and how
  many rows each list ("you", "times") was opened to. It is over after 30 minutes without a look and two hours after the first.
  Back and the bell on another tab of the app need no `?since=`: the page takes the earlier of the two. Everything is still
  marked read at once, so the bell's number is right; what came in meanwhile is new too and stands on top of its group.
- **As long as it was opened:** the first answer has the rows "Show more" had brought (at most `KeptRows::UP_TO` = 200) plus as
  many as came in on top of them. In the session and not in the header of `kept_rows.js`: that one knows Back only, and the
  bell on another tab is no Back.
- **The session is written** when the rows change, and for the time at most every five minutes. A request without a session
  starts none; a prefetch writes nothing.
- **The place and the open lines:** `notifications_place_controller.js` keeps the ids of the reader's own notifications and
  one number in localStorage (each tab of the app is its own web view), for this sitting only. Back leads to the same line,
  or to the next one when it is gone. The page opened anew does so only when nothing came in; else it starts at the top, or
  what is new would be out of sight. News the website's dropdown showed first counts too: its id is greater than any kept.
  Whether the offer "Get notified on this device" stood above the list is kept too, so the list has its height from the first
  picture on (`mobile-apps/push-notifications.md` "The offer").
- Another device and a private window have a sitting of their own. The dropdown takes no part in it.

## The dropdown (`notifications_dropdown_controller.js`)

- **Every opening loads the list** into `<turbo-frame id="notifications-dropdown">` (before 2026-12-17: the first
  opening of a page, kept until a push said something was new - after a missed push it showed the old list and marked
  nothing read). A page view that never opens it costs nothing. While it loads the rows of the
  opening before stay, without marks. Before the first list two grey shapes stand there from the start - two, because many
  bells hold only a few and the menu must not jump up -, after 10 s "This takes longer than usual. Try again"
  (`loading_place_controller.js` on the frame, DESIGN.md "The Loading Rule"). A failed load keeps the rows (before the
  first list: "This did not load. Try again") and is tried again at the next opening; a load sent
  elsewhere (signed out meanwhile) opens the notifications page, which leads to the sign-in.
- **A push over the open list** lights the bell and offers **Show new** in the title line (never over the rows, nothing
  moves by itself). A push while the list loads never touches the load - taking a frame's `src` away cancels its
  request, which would leave the grey shapes for good - but asks once more afterwards.
- **A missed push** (a sleeping laptop, a cut stream): a page hidden for 30 s or longer asks `native_unread_counts` for
  the count when it is shown again - on the web only, the apps' top bar asks for its own.
- **Show all** says how much more news about the reader is new while the list is open ("Show all, 14 more new") and takes the look to the page
  (`?since=`), where the same rows are still new. Closed = the plain link again. The number is the bell's own; only "Show new" asks `countNewSince()` (the look's read rows too).
- `notifications_dropdown` answers only its frame (anything else is redirected to the page), `private, no-store`.

## Settings (2026-12-12, topics first since 2026-12-31)

What a player is told about, and where. The reasons: `docs/design-system/decisions/controls-and-forms.md` "Notification settings".

**The first page** (`push_notification_settings`, `/en/notification-settings`, cs `/nastaveni-upozorneni`, …; the route name stays
from the time it held only the push switches) is reached from the ⚙ on the notifications page and from the Settings list
(docs/features/settings.md). It has no switch:

- in an app that can push, **this phone's permission** (push-notifications.md "The bridge component");
- in an app that has the cards of the lock screen, a sixth topic, **On the lock screen** (below);
- **five topics** (`NotificationTopic`): Your events, Other puzzlers, Your puzzling, Puzzles, News from us. Each line says what is in it
  and the ways something of it arrives now (`NotificationTopicOverview`): Bell, Phone, E-mail, or "Off". Phone is said only where a phone of
  the player receives notifications; in an app whose permission is not known yet it joins with the shell's answer
  (target `way` of `native_push_controller.js`);
- a footer: messages, requests and events always reach the bell;
- **the phones that receive notifications**, with Remove. Without one the web says where phone notifications come from (the apps), and an
  app built before push asks to update.

**A topic's page** (`notification_settings_topic`, the same address + `/events`, `/puzzlers`, `/puzzling`, `/puzzles`, `/news` - the
word is English in every language, the pages are `noindex`) has a card per kind, with every way of the kind together, so that applause, say,
is switched off in one place:

- **the bell**: a switch, or "Always on" where nothing can be switched off. The switches decide what reaches the bell - and so the phone: a
  push is a line of the bell on its way out;
- **the phone**: only once a phone of the player is registered (`GetPushTargets::hasDevice()`), on the web too. In an app the phone's permission
  stands on top of the topic until then, with "Turn on" (or "Open phone settings" after a no), so that nobody misses the switches without a way
  to them; once allowed the page is fetched again and has them. The switches are for all their phones. A kind with one bell switch that is off (followed, reactions, faster) has its phone line greyed and says why, the moment the bell's
  switch is flipped (`.ns-off-in-bell`, CSS `:has()`); its own value is kept. Under Reactions the phone's line says "At most once every 3 hours."
  (`NotificationKind::phoneHelpKey()`, the limiter `push_reactions_per_player`);
- **e-mail**: switches, for the unread messages also how often. The activity e-mail and the feature requests are a choice. The e-mail about
  a spreadsheet import stands in "Events and results": its line in the bell and its push are of that kind (`PushCategory::Events`).

**`NotificationKind` is the only place that says what stands where**: the topic of a kind, its push category, its fields of
`MessagingSettingsFormType`. The pages, the line of ways and what a form may save read it. Kinds that are off by default stand last in their
topic. A new `PushCategory` or a new field gets its place there, else `NotificationKindTest` fails. A kind that is not built yet is not shown.
`ShownNotificationKinds` leaves out what the player hides everywhere (applause, comments), questions and the activity e-mail while they are not
open for them; the topic's line then does not name applause and comments either.

**Quiet notices** ("A puzzle from your wishlist is offered") are off until the player says yes, also in the bell: `quiet-notices.md`.

**"New times from people you follow"** (`feed_settings.notify_followed_times`, 2026-12-19 - an organiser who follows many puzzlers lost "your
suggestion was accepted" among their times): off in the bell = `NotifyWhenPuzzleSolved` writes no row and asks for no push, from then on (older
rows stay). A result the reader is a member of still comes - nothing else says it was added to their profile. Home's Following is not touched. The
phone's switch (push category `followed`) is off by default, so the choices are: bell only, bell and phone, neither; each of the two lines says its own, the card has none for both. The soft ask after a saved
time is not shown to who switched them off (`followed_times_in_bell()`). An "off" that is stored for the phone is left as it is: whether it was
meant or came with an older form cannot be told, and guessing would send somebody a push for every time.

**"Results added with you"** (push category `added_with_you`, 2026-12-31) stands under "Puzzling together", always on in the bell. It is off for whoever
had "Puzzling together" off, until they touch one of the two (push-notifications.md "A result added with you").

**"On the lock screen"** (apps from 1.6.0, bridge component `live-card`, docs/features/mobile-apps/lock-screen.md "The website's side"; our pushes ask it too, `StopwatchCards::push()`): not a
notification, but this is where a player looks for it. `NotificationTopic::LockScreen` has no push category and no field of the bell: its
switches are `LockScreenSwitch` (Running stopwatch, Your competitions, Your best time beside the clock), all on by default, stored in
`push_settings.lock_screen` by `EditLockScreenSettings` with "only what was flipped" as everywhere (`PostedSwitches`). "Your competitions" is
shown while our server sends such cards (`LIVE_CARD_PUSHES`, `ShownNotificationKinds`), and only then the topic's line names them. On the web and in an older app the topic is not listed and its
address is a 404. The page says what the app told it when the phone itself forbids the cards; a switch turned off takes the card, or the best
time on it, away at once.

**Saving**: every switch saves as it is flipped (`settings_autosave_controller.js`: the whole form with header `X-Settings-Autosave: 1` and
`changed[]` = the names of what was flipped; the answer is `{"saved": true|false}` with 200/422 and no flash):

- **only what was flipped is saved.** The bell's and the e-mails' switches go through `MessagingSettingsForms` into one
  `EditMessagingSettings`, where null = keep, the phone's through `PushSettingsForm` into `EditPushSettings`, where a missing kind = keep. So a
  page left open does not undo what was changed on the phone meanwhile;
- **one request at a time on the whole page**; a change made while its form waits rides with that request;
- **saved = the server said so**: 2xx, not redirected (signed out → /login answers 200) and `{"saved": true}`;
- **a failure puts the form back** to what was last stored (switches, selects, radios; a `change` keeps the digest's frequency in step, not
  saved again) and "Couldn't save - it's back as it was" stays until a save succeeds.

Without the script a topic posts as a form (303 back at the topic with "Saved.", an expired token = 422 with the error on top, `<noscript>`
Save) and is compared with what is stored. `phone_shown` in the form says that it had the phone's switches: without it a missing one would read as
"off" when the player's first phone was registered after the page was opened.

**Addresses that keep working**: `#in-app-notifications`, `#email-notifications` (the whole list, so nothing is marked: `data-unmarked`),
`#push-notifications` on the first page,
`#feature-request-emails` leads on to the topic News (`settings_page_controller.js`, `moved`); `/en/push-notifications` and its translations answer
301 with the query string, a POST 307 (`PushNotificationSettingsRedirectController`). **The three forms of the page before** (until 2026-12-31: in
the app, on this phone, e-mail) are still saved when a page opened before posts them, as the apps keep a page for the whole session
(`FORMER_BELL_FORM`, `FORMER_EMAIL_FORM`). Links that mean one thing lead to its topic: the feature requests, "My activity"
(`#activity-email`), the newsletter's unsubscribe pages.

**Not here**: who may write to the player and what others may see is no notification: Settings → Privacy.

**Look per platform** (server-side `is_ios()` / `is_android()`, root `.ns-ios|android|web`, body `ns-body-*`,
`_notification-settings.scss`): iOS an inset grouped list on the grouped grey (#f2f2f7; hairlines inset to the text, 51 × 31 switches - HIG
"Lists and tables", the Settings app); Android a Material 3 settings list (full-width rows, dividers, M3 switches 52 × 32 whose handle grows
when on); the web white cards with the soft shadow and the titles outside (Jan 2026-12-09: white on white gets a shadow). Rows: label + help
leading, the control trailing (all three platforms' convention). A way's switch has the kind's name in its label for screen readers
("Someone was faster than you: In the bell").

Tests: `NotificationSettingsTest` (first page, topics, per platform, state row, autosave, no-script save, expired form, a topic never writes what
it does not show, the forms of the page before), `PushStateRowScriptTest` (jsdom: never without a way to turn them on), `NotificationKindTest` (nothing without a place), `NotificationTopicOverviewTest` (the ways),
`SettingsPagesTest` (every topic in six languages), `SettingsAutosaveScriptTest` (jsdom), `PushNotificationsTest` (the phone's switches, phones,
the offer, the old address).

## The query (`GetNotifications::forPlayer()`)

One UNION branch per kind of notification (solving time, lending, change/merge request, rating, conversation,
moderator role, official result, pair/team, guest link, partner finder ×2, borrow request). **The page is picked
first**: a `MATERIALIZED` CTE `page` takes the reader's notifications from `notification` alone - with the branches'
hidden-player rule for that table (`notHidden()`, also used by the badge) - ordered by `notified_at DESC, id DESC`,
`LIMIT`/`OFFSET`; every branch then joins only those rows, and the union is put back in the same order (`notified_at DESC, notification_id DESC` - `notified_at` alone ties within a second, and a tie must not push a row past the one extra row "Show more" asks for).

Why, measured on production on 2026-10-26 (4.55M notifications, a player holds up to 22k):

- Before, every branch read all of the reader's notifications and the outer `LIMIT` came last: the solving-time
  branch grouped all 22k rows of the heaviest readers before 200 were kept (296 ms on production, with statistics).
- A branch whose `target_*` column has **no statistics** - a new column, until the 4.5M-row table is analyzed again,
  which takes weeks of autoanalyze - was planned from the `actor_player_id` index and filtered all 4.55M rows: the
  partner finder branches (#286, 2026-10-22) and the borrow request branch (#288, 2026-10-26) cost ~0.8 s each, on
  every notifications page of every player (median player 2.3 s). `ANALYZE notification` (2026-10-26, by hand) fixed
  the plans; the page CTE makes them not depend on statistics again.
- With the page CTE, on production: heaviest reader 40 ms (page or dropdown), p90 reader (3.8k) 12 ms, median 4 ms.

A new branch reads `FROM page notification` like the others - never `FROM notification`.

A page can come back shorter than asked when a branch drops one of its rows (its target vanished between the two,
or a hidden player in a group). "Show more" is decided by asking one row more than the page.

## Reactions and "faster than you" (2026-12-09, for everybody since 2026-12-11)

Two types of the solving-time branch (docs/features/home-feed/phase-3-reactions-share.md "Notifications"):

- `ResultReactions` - one row per (receiver, result) ever, reopened (`Notification::happenedAgain()`: `notified_at`
  moves, `read_at` clears) by a new reaction. No actor is stored: the branch reads the counts now (`COUNT(rr.id)` - the
  badge guard counts `COUNT(*)` statements) and the newest applauder the reader may name (not private to the reader,
  no block either way). Left out once every reaction was withdrawn.
- `FasterThanYou` - written an hour after a live finish (`NotifyFasterThanYouHandler`), the finisher as actor; shown
  only while still true (finisher public, time not needing verification, still faster than the reader's best among the
  times logged before the finish). "vs your 41:12" while the reader's best now is still slower.

## Comments (2026-12-09, for everybody since 2026-12-11)

Two more types of the solving-time branch (docs/features/home-feed/phase-4-comments.md "Notifications"), written by
`CommentNotifications` - one row per (receiver, result) and type, ever, reopened by every new comment like
`ResultReactions`; no actor stored:

- `ResultComments` - other players' comments on the reader's result (every registered owner but the commenter).
- `ResultCommentReplies` - replies in a sub-thread the reader is part of (their top-level comment, or a reply of
  theirs under it), only for a reader who may still open the result (`PrivateProfileAccess::sqlResultOpenTo()`, at
  write time and in `socialRowsShown()`: a tracker gone private, an allow list changed or a block since ends them).
- Read now with the thread's rules for the reader (`GetNotifications::commentsForReader()`): how many other people
  wrote, and the newest comment **with its own author** (one LATERAL) - the author named only when not private to the
  reader and no block either way, so a quote never sits under somebody else's name ("3 people commented" + the text
  when its author is masked). A shadowed comment (its author blocked by any owner) notifies nobody.
- Left out of list and badge while the reader does not see comments (flag, "Hide comments"), with the switches
  `feed_settings.notify_comments` / `notify_comment_replies` off for new rows only.

## Puzzle Q&A (FEED_QA, 2026-12-10)

`PuzzleQuestionAsked` (a routed solver - one per question, never reopened; "You solved X. Can you help Kate?", "… has
answers" once the question no longer needs help), `PuzzleQuestionAnswered` (the asker - one per question, reopened per
answer, the newest answer with its own author) and `PuzzleAnswerHelpful` (in-app only) target
`notification.target_puzzle_qa_entry_id` (partial index `custom_notification_fk_target_puzzle_qa_entry_id`). One more
UNION branch (`FROM page notification`, reusing the comment columns for the named person, the count and the text) and
one more arm in `socialRowsShown()` (flag or admin, the puzzle open, the question live, no block either way) - list,
badge and oldest-unread alike. Push category `questions` (tab `home`); limiters `push_qa_per_question` (10 min) and
`push_qa_per_player` (20 a day). docs/features/home-feed/phase-5-puzzle-qa.md "Notifications".

## Somebody left your pair or team (2026-12-30)

`TeammateLeft` (in-app only, in the push category `events` like the other quiet kinds) rides on the participant's branch of the
query: `target_competition_participant_id` = who left, `target_competition_round_id` only when it is a single round (the
round's branch leaves the kind out), `actor_player_id` = their account. The name is the one the event's public pages show,
and none across a block, either way. Who writes it and when: `docs/features/competitions-management/registration.md`
"Somebody leaves a pair or team".

`NamedAsTeammate` ("Kim named you as a teammate", in-app only, category `events`) rides on the same branch with the same three targets: who
named the reader, the round when it is a single one, their account. Across a block, either way and whenever it was made, the row is no row at all:
an arm in `socialRowsShown()`, so list, badge and oldest unread agree. A second arm, for `TeammateLeft` too: no row while the event is not public (a draft again, rejected), because "Your registration" is not found then; it is back once the event is. Written and taken back by `TellNamedTeammates`, registration.md "Named as a teammate".

## The bell's count

Since 2026-12-17 (Jan) `bellForPlayer()` → `Value\BellCount`: **the number counts only news about the reader**, new
finishes (99.7 % of the table) are `EXISTS` - a small dot without a number, "Notifications, new finishes" for a screen
reader. It runs on every page a signed-in player opens. The number is counted up to `GetNotifications::BADGE_CAP` (100)
only, "99+" from there. The apps' top bar shows the same since 2026-12-19 (app 1.3.0): the number, else a small coral
dot for new finishes only (`dot` / `dotLabel` of the Notifications button, mobile-apps/native-chrome.md "Top bar");
older app builds draw the number alone.

`countUnreadForPlayer()` counts one list or both, up to the cap: how many new times the line says.

The conditions of the quiet notices are asked by a second statement, only for a reader with such a line unread (docs/features/quiet-notices.md).

- **Until 2026-12-17** the bell was that count: an index-only scan of `custom_notification_unread`, 0.08 ms however many
  (2026-10-26), as long as the table's visibility map is current. So `notification` is vacuumed and analyzed every ~1 % of
  changed rows (`Version20261026235000`) instead of the server's 20 % / 10 %.
- **The new number must look at the type**, which that index does not hold. On production (2026-12-17) every unread row of
  the reader was read for it: 0.11 ms for a typical player, but p50 1 ms and up to 16 ms for the 54 (of 2,430 active)
  players with more than 1,000 unread. So it has an index of its own, `custom_notification_unread_about_you`
  (`Version20261217061748`, 4,616 rows; docs/database-indexes.md) - the query says the type with the literal, like the
  index.

## Live badge (2026-12-11)

The bell follows without a reload, like the Messages count (Jan 2026-12-11: a reply to a comment reached the
other player only after a refresh).

- **Topic** `/notifications-count/<playerId>` (`MercureNotifier::notificationsCountTopic()`), private. It is one of
  `MercureTopicCollector::getAllTopicsForPlayer()`'s base topics, so the chat's mechanism carries it: the subscribe
  cookie (`MercureSubscribeCookieListener`, JWT with the signed-in player's topics only) and the layout's
  `mercure-hub` controller (`match=` per topic). Guests have neither - no subscription. Costs no statement on a page.
- **Update** = `notifications/_unread_count_stream.html.twig`: a Turbo Stream replacing the hidden
  `<data id="notifications-unread-count" value="N" data-finishes>` beside the bell (`notifications/_unread_count.html.twig`) and the
  apps' `native-nav-badge-notifications` (its `data-dot` = new finishes, the apps' dot). Numbers and the dot only - it is
  rendered in somebody else's request or on a worker.
  `notifications_dropdown_controller.js` (`unreadTargetConnected`) redraws the badge - a number, a dot, hidden - and the bell's label
  (`data-notifications-dropdown-labels-value` = the three translated labels, rendered with the page). Over an
  open list anything new offers "Show new" ("The dropdown").
- **The apps**: the same stream replaces their top bar's hidden notifications badge; `native_nav_buttons_controller.js`
  sends a replaced badge to the shell (`badgeTargetConnected`), exactly as for Messages. The `native_unread_counts`
  poll stays for a WebView that comes back from the background.
- **One chokepoint, after the commit**: `PublishNotificationCountsMiddleware` (bus middleware outside the transaction
  and the locks). While a handler writes, `NotificationCountChanges` collects the readers: `NotificationCountListener`
  (Doctrine entity listener: every `Notification` persisted, updated - `happenedAgain()`, `readBy()`, the import's
  reopen - or removed) and `NotificationRepository`'s bulk statements (`addForSolvingTime()`, the mark-read UPDATEs -
  only when they changed a row). When the outermost message has committed (depth 0, no transaction open) each reader is
  published once, however many rows and nested messages changed; a message that throws publishes nothing.
- **The count** is `GetNotifications::bellForReader()` - the bell's statement with the hidden-player rule taken
  from the reader's own `user_block` rows in SQL (`HiddenPlayers::sqlExcludeBlockedBy()` / `sqlExcludeTeamBlockedBy()`),
  never from the request's viewer (the commenter) and also right on a worker (no viewer). One statement per reader per
  commit; "everything read" publishes "nothing new" without one.
- **On the worker**: a time's followers (`addForSolvingTime()`, written in the add-result request by the sync
  `NotifyWhenPuzzleSolved` - `NotificationCountChanges::changedOnWorker()`), however few, and any batch of more than
  `PublishNotificationCountsMiddleware::INLINE_LIMIT` (10) readers go out as `PublishNotificationCounts` (async, chunks
  of 100, outside a transaction): the add-result request never waits for a count or the hub. Everything else is
  published in the request that wrote the row - comment, applause, the seen beacon, the dropdown / page mark-read and
  any handler writing a bell row inline make one hub call per reader (3 s cap, `mercure.php`).
- **Fail-open**: a hub that is down (`MercureNotifier::publish()` logs a warning) or a failing count ends the batch and
  is logged; the write is committed already and the request answers as usual.
- **Not live** (the next page view or the apps' poll is right): changes with no bell-row write - a withdrawn applause,
  a deleted comment, a new block, a row removed by a database cascade.
- Guards: `LiveBellTest` (comment, applause, dropdown, seen beacon each publish once to the right topic with the
  reader's count; the reader's blocks, never the requester's; rolled back = nothing; the followers' fan-out queued; hub
  down; guest / own-topic subscription), `NotificationsLiveBadgeScriptTest` (the controller in jsdom: no redraw on
  connect, a pushed count redraws badge + label; every opening loads, marks of one look, "Show new", a push while
  loading, a failed load, signed out, a missed push, headings and "Show all"), `LiveUpdatesSubscriptionTest` (the base
  topics), `NotificationSectionsTest` (headings, the line, the times' page, folding, "more new").

## Retention (`myspeedpuzzling:prune-read-notifications`)

Daily cron. It deletes **read** "a puzzler you follow added a time" (`SubscribedPlayerAddedTime`) notifications older
than 90 days. That type is 99.7 % of the table: on 2026-10-26, 4,528,267 of 4,543,477 rows, 2.95M of them read and
older than 90 days. A feed item seen once is not looked for again, and the results stay on the puzzler's profile.

The cron keeps:

- **unread** notifications;
- **every other type**: lending, moderation, requests, results - about 18k rows in all.

It deletes in batches of 50k rows, each in its own transaction (`PruneReadNotifications`, one message per batch;
the command repeats until a batch comes back short). On a local copy with 4.55M rows a batch takes 0.3–2.5 s.
The first production run is ~60 batches, about 1–3 minutes. After that a day brings ~13k new rows (max 47k).

Numbers to come back to (2026-10-26):

- **Unread rows of inactive players**: 488k unread rows belong to 1,097 players not seen in 90 days. One active
  player has 18,201 unread and last read in 2024. Pruning old unread rows was left out on purpose.
- **Read delay**: half of all notifications get read within 7 days, 90 % within 27 days, and 33 % never.
