# Stopwatch and competitions on the lock screen (apps 1.6.0) - plan

Decided on 2026-12-30: something the installed app can offer and the website cannot.
The look, the parts and the switches below are decided (2026-12-30). Being built since 2026-12-31 against "The contract" below.

## What Jan decided (2026-12-30)

- Its own version, **1.6.0**; 1.5.0 does not wait for it.
- **In a hall the table's name** (the organiser's own label) is the most useful thing on the card. **Online a tap takes people to
  their round and table to join.**
- **Everything can be turned off and on.** A part that shows or sends something by itself never ships without its switch.
- All six new notifications: the round starts soon, the event is tomorrow or something changed, a place from the waiting list, a
  puzzle from the wishlist on offer, a stopwatch still running after 12 hours, the monthly recap.
- Picked from the ideas: my rounds in my calendar, cheer for a friend, swap at the event, works without signal, start by voice or
  button, racing yourself, one stopwatch for the whole team, a year ago today.
- Not picked: Wallet ticket, a buzz at the start and near the end, an NFC sticker in the box, a widget counting down to an event.

## Order (proposed)

| When | What |
|---|---|
| Before 1.6.0, server only | the six notifications, calendar, a year ago today |
| 1.6.0 | stopwatch card, competition card (hall and online), the best time next to the clock, start by voice or button, the lock screen switches |
| After, one at a time | works without signal, team stopwatch, swap at the event, cheer; pausing from the lock screen |

## The switches

On Notification settings (`push_notification_settings`, [notifications.md](../notifications.md) "Settings"), saved as they are flipped. The
defaults are decided.

| Group | Switch | Default |
|---|---|---|
| On the lock screen (apps only) | Running stopwatch / My competitions / My best time next to the clock | on |
| Notifications people would miss | My round starts soon (15 minutes) / My event is tomorrow, or something changed / I got a place from the waiting list / Stopwatch still running after 12 hours | on |
| Notifications that are nice to have | A puzzle from my wishlist is on offer (one a day at most) / My monthly recap / A year ago today (one a week at most) | **off**, offered once where they fit: every new kind is one more source of noise |
| With other people | Others can start a stopwatch with me (never somebody I blocked) | on |
| With other people | Friends can see me at a competition and cheer / Show what I offer at events I go to | **off**: others learn something about the person |

When the phone's own settings forbid it, the page says so.

## What the phones allow (checked 2026-12-30)

**iPhone, Live Activities** ([Apple](https://developer.apple.com/documentation/activitykit/displaying-live-data-with-live-activities)): our own
design on the lock screen, in the Dynamic Island, on a paired Apple Watch. Ends by itself after 8 hours (gone from the island, up to 4
more on the lock screen). Started while the app is open, by an app intent, or by a push (iOS 17.2+); one push channel for a whole event from
iOS 18. At most 4 KB of data. The clock counts by itself, without a push.

**Android 16, Live Updates** ([Google](https://developer.android.com/develop/ui/views/notifications/live-update)): an ongoing notification of a
standard style with a chip at the top, which can show a chronometer; no layout of our own. Only for something in progress that the person
started, or that is about to begin. Older Android: the ordinary ongoing notification with a running clock.

Most stopwatches end well within 8 hours.

## To keep in mind when building

- **The clock's precision comes first** ([stopwatch.md](../stopwatch.md)): the card only shows the time. A button that pauses goes through the
  same outbox as a tap on the page - that is why it comes later.
- A stopwatch stopped on another device must not go on counting on the phone.
- A secret or not yet revealed puzzle is never named or pictured on the card or in a push (`SecretPuzzleAccess`, the round's reveal).
- The lock screen is read by whoever holds the phone: hidden results stay hidden, and a masked person is not named.
- New pushes follow [push-notifications.md](push-notifications.md): the bell row first, quiet about blocked people, never promotional.

## The contract (v1)

One card format for the page, the server's pushes, the iPhone and Android. **The words come ready made** from the page or the server
(6 languages, secret puzzles, reveal and masked people already applied); the apps only draw. So a new kind of card, a new word or a
corrected rule needs no new app. Native code decides nothing about privacy and never calls the stopwatch's addresses.

### Who may change what

- **The page is the only one that starts, stops or continues a stopwatch** (`stopwatch_sync.js`, its outbox). The card only shows.
- The page tells the app after every tap, after the clock was read and the outbox has it; nothing waits for the app.
- The server tells phones about changes made **elsewhere**: stopped or finished on another device, a round that starts or ends.
- Voice, tile, control and the card's "Continue" only note their moment and open the page; the page does it, with that moment.

### The card

```json
{
  "v": 1,
  "id": "stopwatch-<uuid>",
  "kind": "stopwatch",
  "rev": 2,
  "title": "Autumn Market, 1000 pieces",
  "left": {"label": "Running", "clock": {"mode": "up", "atMs": 1798700000000}},
  "right": {"label": "Your best", "text": "1:21:05"},
  "progress": {"fromMs": 1798700000000, "toMs": 1798704865000},
  "note": null,
  "button": "Open",
  "action": "open",
  "path": "/en/stopwatch/<uuid>",
  "line": {"title": "Autumn Market", "text": "Your best: 1:21:05"},
  "goneAtMs": null
}
```

- `kind`: `stopwatch` or `round`. One card of each kind at a time; a new one of the same kind replaces it.
- `left` / `right`: a label and **either** `text` **or** `clock`. `right`, `progress`, `note` may be null.
- `clock`: `up` counts from `atMs`, `down` counts to `atMs` and stops at 0:00. For a stopwatch with breaks `atMs` is the moment it would
  have started without them. The phone counts by itself. Every moment is whole milliseconds since 1970 - never a date string or a
  Swift `Date` (ActivityKit decodes a push with the default strategies only, and those count from 2001).
- `rev` only grows, and **to the apps it is just a number**: a lower one is ignored, the same or a higher one is taken (a new name or
  puzzle keeps it). How it is counted is the website's business and may change without a new app. Today a stopwatch's is `laps * 2`,
  plus 1 when stopped (so a running one is even, as in the example); a round's, and later a shared stopwatch's, is the server's own counter.
- `line`: the two lines of Android's notification. `action`: `open` or `continue`. `path`: on our site only, checked like a push's.
- `goneAtMs`: the card goes away then by itself (null = when told).
- **Whose clock**: the page takes the phone's own clock error out of `atMs`, a push cannot - it carries the server's moments. So a clock started or
  changed by a push is off by as much as the phone's clock is. Accepted: phones set their clocks by the network, and the page puts it
  right when it is opened. The time that counts is never the card's.
- All of it together with the ids stays under 3 KB (Apple allows 4 KB). Unknown fields are ignored, a missing optional one is null.

### The bridge component `live-card`

| Direction | Event | Data |
|---|---|---|
| page to app | `connect` | `{}`; the app answers with `{"allowed": bool, "tap": null or {"action": "start" or "continue", "id": null or card id, "atMs": n}}`. A `tap` is given **once**, and not when it is older than 10 minutes |
| page to app | `show` | `{"card": …, "tapped": bool}` - also for a change; `tapped` = this follows a start or continue on this phone |
| page to app | `secret` | `{"secret": "…" or null}` - for the app's own calls ("Tokens"), after the push-to-start token was registered |
| page to app | `end` | `{"id": …}` - finished, reset, deleted, switched off |
| app to page | `tap` | the tap itself, `{action, id, atMs}` - not wrapped as in the answer of `connect`; for a page that is already open. A start is never given to the page in between of a redirect (`/native/…`): it would start it and be gone |
| app to page | `token` | `{"installationId", "environment", "cardId": null or id, "token"}`; `cardId` null = the iPhone's push-to-start token. The page registers it like a push device |

**How the app reaches an open page**: a shell can only answer a message of the page. So the page also sends `tap` `{}` and `token` `{}`; the
app keeps each and answers it whenever it has something, as often as needed. No answer = nothing happens.

- Only a page that acts on it sends `connect` and `tap`: the stopwatch's, and Settings (for `allowed`). The answer to `connect` hands the tap out.
- Every other signed-in page sends `token`, `end` when it knows that a stopwatch is over, and `show` (without `tapped`) for a round of today.
  The app takes all three on a page that never sent `connect`.
- The app answers `token` only with a token the server does not have yet (new, changed, or another player signed in), not on every page.
- A tap given out once is gone: never both in the answer of `connect` and in one of `tap`.
- The app gives a tap only to the page in front, and a `continue` only to the page the card's `path` leads to.
- `show` with `tapped` always shows the card: it replaces another of its kind and brings back one that was swiped away. Without `tapped`
  (a page that was opened, a new name) it changes the card with the same id, or shows it when there is none of that kind and this one was
  not swiped away. It never replaces another stopwatch's card.

The page knows from the user agent whether the app has `live-card`; older apps and the website notice nothing.

### Rules for the cases nobody asks about

- **Several stopwatches run**: the card shows the one started or continued last on this phone. It ends: the card goes, no other one jumps in.
- **Stopped**: the card says so for 2 hours, then it goes (Android `setTimeoutAfter`; iPhone: a delayed message on our server).
- **Locked while the start counts down** (a stopwatch with others begins four seconds after the tap): a page behind a locked screen cannot
  bring a card, Android drops what it says and the iPhone refuses a new one. The page says `started` once when it is seen again, not at
  every look: a card swiped away stays away. Who joined and slept through the start gets it the same way, from the page that waited
  (`carryStart()` in `stopwatch_sync.js`). `opened` would not do: it never replaces another stopwatch's card.
  The limit that stays: who locks within the four seconds and looks at the lock screen alone sees no card until the app is in front again.
- **Started on another device**: no card until its page is opened in the app. Our server starts no stopwatch's card by a push, but the
  iPhone app takes such a push for either kind.
- **Android's chip** (the promoted Live Update): a stopwatch, running or stopped, and a round with a clock. A round that is over is an
  ordinary quiet notification: Google keeps the chip for what is still going on.
- **Swiped away**: stays away until the person starts or continues again. Google asks for it, and it is what a person means.
- **Signed out, or somebody else signs in**: every card goes at once.
- **One clock on several phones** has no card on any of them, the owner's included, until our server pushes changes (next section).
- **The best time** is the player's own best solo time of that puzzle: their own number, so free for everybody. The rank and other
  people's times stay for members and never stand on the card.
- **The phone that made the tap gets no push about it**: a push carries the server's clock, the tap the phone's.
- **A round's card** comes 15 minutes before the start, with the push "Your round starts soon" and never as a second alert beside it.
  Same people, same table rule, same reveal, and the same first day for online events as in [event-reminders.md](../event-reminders.md).
- **Counts** ("12 of 60 finished") reach the phones at most once a minute, without sound and light.

### Tokens

An update token of a card is as sensitive as a push token: never in a log, in Sentry or in a failed message
(`PushTokensNeverLoggedTest`, `PushTokenSentryScrubber`). A card started by a push gets its token while no page is open: the app then sends
it itself to `/native/live-card/token` with the installation id and a secret the server gave it when the push-to-start token was
registered (stored hashed, one per installation, gone with sign-out).
That call: `POST`, JSON `{"installationId", "environment", "cardId", "token"}`, `Authorization: Bearer <secret>`, no cookies, the app's own user
agent. Any 2xx = taken; 401 or 403 = the app forgets the secret; anything else = tried again later.

A push that starts an iPhone card: `"attributes-type": "LiveCardAttributes"`, `"attributes": {"id": "<card id>", "kind": "<kind>"}`,
`"content-state"` = the whole card, and an `"alert"` with `title` and `body`: **Apple starts no card without one**. **These names are fixed
from the first release on**: an installed app knows no others.

APNs: `apns-push-type: liveactivity`, topic `<bundle id>.push-type.liveactivity`, `event` start / update / end, `timestamp` in seconds,
priority 5 for counts and 10 for a start, stop or end. Android: an FCM message with
`data` only, never a `notification` part (that one would be drawn by the system), priority high, for a count normal (Google
lowers an app's high ones that show nothing new). One key, `live_card`, whose value is JSON
text: `{"event": "start" or "update", "card": {…}}` or `{"event": "end", "id": "…", "rev": n}`. The app draws and compares `rev`. An
`update` changes only a card this phone has; `start` is for a round, and sent again when the round itself
starts: a phone that missed the first one gets its card then, one that has the card takes it as an update. **These names are fixed from the first release on, too.**

### The website's side, as built: the page tells the app

- **`assets/live_card.js`** puts the card together and knows nothing of the page: state to card, `atMs` with the breaks taken out, `rev` (the one
  place of the formula, `revisionOf()`), `goneAtMs`, best time, progress, and what was shown last on this phone (`localStorage`, per player) - so a page that
  opens after a stopwatch was saved, reset or stopped elsewhere can put the card right.
- **`native_live_card_controller.js`** is the bridge component. Two elements (`templates/native/_live_card.html.twig`), printed only for an app that
  names `live-card`: a quiet one on every page of a signed-in player (`base.html.twig`), the stopwatch's own one with the facts. The settings page has the third.
- **The stopwatch page says what happened in an event** (`stopwatch:changed`, after the tap is in the outbox) and hears `live-card:tap`. It never
  waits for the app: the card is composed and sent in a later turn, every error is swallowed. A page without the element behaves the same.
- **A tap the app noted** goes the way of a finger (`_doNotedTap()`): the same anchors, outbox and question. Read once, at most 10 minutes old, a moment
  ahead of the page's clock counts as now, a Continue noted before the last Stop is dropped. When it belongs to another page of the stopwatch it goes along in
  `sessionStorage`; offline that page cannot come, and the page says it needs the connection. Somebody else's stopwatch never opens, so its tap has nowhere to go.
- **What the card may say** is decided on the server (`Services\LiveCard\StopwatchCards`): own name, else the puzzle with its pieces, else "Stopwatch". A puzzle a
  competition keeps secret is not named and has no best time, not even for its organisers who see it on the page. The best time is the one of
  `GetPlayerBestSoloTimes`; a result hidden until later is not in it.
- **Saved** (any form that finishes a stopwatch): `SavedStopwatchLiveCardSubscriber` leaves the card's id in the session, the next page sends `end`.
- Pins: `LiveCardScriptTest` (the real page, bridge and library with an app that answers, throws, never answers; offline), `LiveCardPageTest`, `NotificationSettingsTest`.

### The website's side, as built: the server tells the other phones

Which phones hear of a change, tokens, the secret and what an operator can switch off:
`push-notifications.md` "Lock screen cards: which phones hear of a change". What this contract left open and how it was decided:

- **A push that starts a card carries an `alert`** (title and body): Apple starts none without. `LiveCardPush` refuses to be built without
  one. It also asks for `input-push-token`, without which iOS 18 gives the started card no token of its own.
- **An `end` carries a whole card** on the iPhone (Apple wants a last state) and `dismissal-date` = now, or the card would stay for up to four hours.
- **Which phone made the change** is read from the installation's cookie of the request, not from the session: it is there for Android as well (set
  by the registration of `push`) and outlives a renewed session.

### A round, as built

`Services\LiveCard\RoundCards` writes every word, for the page and for the pushes. How the phones hear of it, and what a full hall costs:
`push-notifications.md` "The card of a round".

| The round | Left | Right | Title, and Android's lines |
|---|---|---|---|
| waits for its start | Your table | Round 2 starts in (counts down) | the event; "Round 2: table A 14" / "Pairs, 90 minutes" |
| the same without a table | Round 2 starts in | - | the event; "Round 2 starts soon" |
| runs, in a hall | Time left (counts down) | Finished: 12 of 60 | "Round 2, table A 14"; "12 of 60 pairs have finished" |
| runs, online | Running (counts up) | Limit | event and round; "Round 1 is running" |
| stopped in a hall | Paused: "1:10:00 left", without a limit the time so far ("30:00") - both stand | Finished | as running; "Paused, 1:10:00 left" |
| time is up in a hall, own time not known | Time left: 0:00 | Finished: 48 of 60 | as running |
| the same online | Limit | - | event and round; "Round 1" / "Limit 1:30:00" |
| over, own time known | Your time | Place, once published | the event; "58:12, 7th of 60" |

- **When it goes** (`RoundCardClock`): 30 minutes after a start nobody pressed, 2 hours after the end, a stop or the published results,
  8 hours after the start of a round without a time limit. A round set back before its start takes the card away, started again brings it back.
- **Who has one** (`GetRoundCard::people()`, the one gate, asked at every look, every delivery and every registration of a card's token): in the
  round and going, the event public, "Your competitions" on, an online event not before `GetDueEventReminders::ONLINE_EVENTS_FROM`.
- **The table** only where players see it on the site (`PersonsTableSql`).
- **The own time**: official (published), or in a hall with competitor pages, where they see it anyway, once the clock stands. The place only
  when published. Published without a time of theirs (pieces left, not there) = the card goes: nothing for a lock screen.
- **The count** before the results are published only where the site shows everybody that number at that moment: its own rule,
  `LiveResultsBeforePublishing` (competitor pages and their "Show results before publishing"). Kept back there = no number here, and Android says the
  format instead. A display behind its own secret link does not count as "the site". From the first who finished on: at an event that writes its
  results down afterwards a zero would be wrong. Never online.
- **A stopped clock says that it stands** ("Paused"), or the card looks broken; never whose decision it was.
- **Android's two lines before the start** are decided in one method, `RoundCards::linesBeforeTheStart()`: its title is the one large line there.
- **It names nobody and no puzzle**, revealed or not: `GetRoundCard` reads neither. Not the partner either.
- **The button**: in a hall the person's competitor page (else the event's page at the round), later the results. Online `own_round`, an address
  without anything personal, which leads whoever is signed in to their own competition page (`GetOwnCompeteToken`, the rule of "Your
  event is live"): the personal link never stands in a push.
- **A page** hands its app the card too (`round_card()` in the quiet element, the moments moved to the phone's clock) for a phone the push did not
  reach. Asked only for somebody with an event today (`LiveEventShortcuts`, cached), never on the pages of online events.
- Pins: `RoundCardsTest` (reminder to result, through the queue), `RoundCardClockTest`, `RoundCardPageTest`, `LiveCardScriptTest`, `DraftCanaryTest`,
  `SecretPuzzleListsCanaryTest`, and with every state of a card (`SaysRoundCards`) `BlocklistCanaryTest`, `PrivateProfileCanaryTest`,
  `HiddenResultCanaryTest`.

### One clock on several phones: no card without our pushes

`StopwatchKind::Together` ([stopwatch.md](../stopwatch.md) "The same clock"). Somebody else's Stop reaches a locked phone only by a push. Without
one the card would count on for hours after the table has stopped, and that is worse than no card: nothing stale in the apps.

- **One question in one place**: `StopwatchCardAccess::mayHaveCard()`. The page asks it (`StopwatchCards::forPage()` hands the script the ids that may have none,
  `withoutCard`), and so do a phone's token and a push (`openStopwatch()`). It reads `LIVE_CARD_PUSHES`, so the card comes back together with the pushes.
- **Before that switch goes on** the pushes have to reach everybody in it: an Android phone is found through its player, and today only the
  owner's are asked (`SendStopwatchCardsHandler`).
- **The card from before**: the owner's own stopwatch had one until the first person joined. It ends when the page is drawn as the shared one, or
  any page of their stopwatches is. The cards of their other stopwatches stay.
- **Stays open**: an owner whose phone is locked while the first one joins keeps that card until they look at a page of their stopwatches, and it counts on after
  somebody else's Stop. Nothing but a push could end it.

With the pushes the card already fits: it changes without a tap on this phone (pushes, `rev`), and who takes part or who
stopped it are words in `note`. A phone whose owner did not start it hears of it by an ordinary push; its card comes when they open the
stopwatch: Google does not allow a Live Update that somebody else set off.

## As built on Android

Code: `android/app/src/main/kotlin/com/myspeedpuzzling/app/live/`. `LiveCard` (the format), `LiveCardFace` (what shows at one moment),
`LiveCards` (the rules, over `LiveCardStore` on disk), `LiveCardNotifications` (drawing), `LiveCardComponent` (bridge), `LiveCardPush` (FCM),
`LiveCardTaps` (start and continue), `LiveCardReceiver`, `StopwatchTileService`. Walked on an Android 16.0 emulator (2026-12-31); the chip not
yet: Live Updates came with the 36.1 image.

**The notification.** Google's layout with `line.title` and `line.text`; `title`, `right` and `note` are not drawn. The chip and the top line
show the first clock of `left`, then `right`, else the text of `left`. `androidx.core` 1.17.0 (1.18.0 wants compileSdk 36.1): it asks for a
Live Update with `setRequestPromotedOngoing` and `POST_PROMOTED_NOTIFICATIONS` (no prompt). Older phones show the same notification without
the chip. Google's metric style is not in 1.17.0 and is not used. A round without a clock on either side is over: it does
not ask for the chip and is not `ongoing`, so every Android lets it be swiped away.

**The clock runs in the system**: no foreground service, no wake lock, nothing to keep alive. Two things need the app for a moment:

- *A countdown at zero.* Android's clock would go on to "-0:01". So the notification gets a timeout at that moment; the system takes it
  away and tells the app, which draws it again with "0:00" standing still. No permission for exact alarms is needed.
- *The bar.* Android does not move it by itself. It is drawn again in fifty steps, at most once a minute, by an alarm that never wakes a
  sleeping phone: the bar may be some minutes behind, the clock never is. Without a running clock no bar is drawn.

**Channels** `live-stopwatch` and `live-round`: importance DEFAULT without sound, vibration or light. LOW would be the "Silent" section, which
some phones keep off the lock screen. They exist also in a build without Firebase, and are never a category of the pushes.

**Gone, and back again**

| What happens | The card |
|---|---|
| The app is closed, or ended by the system | stays, the clock runs |
| The phone is restarted, the app is updated | comes back by itself (`BOOT_COMPLETED`, `MY_PACKAGE_REPLACED`), without those whose time is over |
| Force-stopped by the person or by a maker's battery saver | gone, and the app hears nothing, no push either. Back when the app is opened |
| Swiped away | gone until `tapped`. On Android 9-13 an ongoing one (all but a round that is over) cannot be swiped away |
| Swiped away on a phone whose maker keeps closed apps from starting | the app may not hear of it: the card can come back when the app is opened |
| Notifications are off | nothing is shown or kept; `allowed` is false, and the app never asks by itself |

The system tells a swipe and a timeout the same way (`setDeleteIntent`); the stored end of the card tells them apart. Signed out or another
account: compared with the account on disk at every page's auth-state, so also after the app was closed.

**FCM.** As the contract has it (above, "Tokens"). An `end` may also carry the whole `card` instead of `id` and `rev`; one with a lower
`rev` than the card's is ignored. After an end or a swipe no push brings that id back, only a page does. Without `goneAtMs` a card whose
`end` is lost stays until it is swiped away or the page changes it: Android has no longest time of its own, the iPhone has 8 hours.

**Taps.** The card, its button, the tile and the icon's quick action go through the pushes' non-exported alias, so no other app can start a
stopwatch. The path is checked like a push's; without a tab in the path configuration a stopwatch opens in Add, a round in Home. A page
already in front is not loaded again. The moment of "Continue" and of the quick action is noted as the app opens, the tile's at the tap,
before the phone is unlocked. A `start` is handed out only after the app has sent the Add tab to `/native/shortcut/stopwatch`, so an open page
(Settings) never takes it - and only to a page outside `/native/`: that address redirects, and Turbo shows the answer under it first and then
visits the real one; the page in between started the stopwatch and was gone, the one that stayed showed 0:00. The answer to `connect` wraps the
tap (`{"allowed", "tap"}`), the answer to `tap` is the tap itself (`{"action", "id", "atMs"}`), as on the iPhone. It waits in memory: an app the system ends meanwhile forgets it.

**Both cards at once** (a stopwatch while a round is on): Android 16.0 folds them into one group in spite of their own group keys, and the
folded group has no running clock until it is opened. To look at again on 36.1.

**Start by button.** The quick settings tile "Start stopwatch" (the person puts it there; on Android 14+ `startActivityAndCollapse` asks for the
PIN itself, inside `unlockAndRun` the app never opened), and the icon's quick action "Start the stopwatch",
which only opened the page before: most launchers show four, so a fifth would not be seen. The quick-add widget still only opens the page.

**Start by voice: not built** (checked 2026-12-31). "Open MySpeedPuzzling" works without us. More is not possible without a review:
[App Actions](https://developer.android.com/develop/devices/assistant/get-started) work for people only after Google approved them, there is no
intent for a stopwatch, and Assistant is being replaced by Gemini. [AppFunctions](https://developer.android.com/ai/appfunctions), Gemini's way,
is experimental, from Android 16, and needs the Connected Apps developer preview.

## As built on the iPhone

Apps 1.6.0. A Live Activity in the widget extension; no capability in Apple's developer portal, no App Group, no broadcast channel.

| File in `ios/` | What it does |
|---|---|
| `Shared/LiveCard.swift` | The card (`ContentState`) and `LiveCardAttributes`. Default decoding for the page and a push alike; `kind`, `action` and `mode` are plain strings, so an unknown word breaks nothing; no range can run backwards (that would end the process) |
| `Shared/LiveCardViews.swift` | Lock screen, StandBy, Apple Watch and CarPlay. In `Shared` so the unit tests can measure it |
| `MySpeedPuzzlingWidget/LiveCardWidget.swift` | `ActivityConfiguration` and the Dynamic Island |
| `MySpeedPuzzling/LiveCards.swift` | Shows, changes and ends; the rules without ActivityKit are `LiveCardRules` |
| `MySpeedPuzzling/LiveCardTokens.swift` | Push tokens: to a page, else by the app's own call; the secret is in the Keychain |
| `MySpeedPuzzling/LiveCardTaps.swift`, `Shared/LiveCardLink.swift` | A tap on the card, and the one waiting tap for a page |
| `MySpeedPuzzling/LiveCardComponent.swift` | The bridge component |
| `Shared/StartStopwatchIntent.swift`, `MySpeedPuzzling/StopwatchShortcuts.swift`, `MySpeedPuzzlingWidget/StopwatchControl.swift` | "Start stopwatch": Siri, Spotlight, Action button, Shortcuts; Control Center from iOS 18 |

- **160 points is all iOS gives a card.** `LiveCardLockScreen` takes the first layout that fits: the approved one with the wide button; the
  button beside the title (a bar **and** a note, or large letters); then without the bar, without the note, with a smaller clock.
- **One look, navy with light words, on every phone.** iOS keeps the ground (`activityBackgroundTint`) of the look a card was made in and draws
  its words in the lock screen's: on a light phone a new card was white on white until its first change (iOS 27.2). So the colours are fixed,
  the ground is drawn with the words, and nothing in the card asks for the look (`testACardIsTheSameInBothLooks`).
- **Table, time and button are never cut** (`WholeValue`, `LiveCardSides`). "Grande salle B14" pushed the time to the round off the card: where both
  sides do not fit, the small side's label shrinks a little, then the big letters, then the label is shortened. Beside the button it is the title.
  In the Dynamic Island a long table takes two lines. Where everything fits nothing changes (`testShortNamesAreDrawnAsTheyWere`).
- **Clocks** are the system's timer text. It takes all the width it is offered, so a hidden widest time holds its place.
- **The smallest places** (Dynamic Island, Apple Watch, StandBy) show the side with a clock, wherever it stands on the card.
- **Swiped away** is only seen by the card not being there: `LiveCardMemory` keeps which cards were up, for the 8 hours iOS keeps one.
- **`goneAtMs`**: iOS has no "end then" for a card that is still up. The app gives it as the stale date (the card turns pale) and takes the card
  away when it gets to run; in time it goes only by the server's delayed `end` push. Without that push a stopped card stays up to 8 hours.
- **Whose cards**: the player's id of `auth-state` is kept over launches, so a sign-out or another player found at the next launch ends
  them as well. A card that a push starts while nobody is signed in ends at once.
- **Tokens** are told once per launch and player; the app cannot know whether the page's request got through. With the app in the background and no
  page to take one it calls `/native/live-card/token` itself: three tries, then the next page that sends `token`. Never logged: the crash
  trail has a bridge message's component and event only, the address of the call has no token. Hotwire prints whole messages in Debug builds alone.
- **The card's buttons are links** (`com.myspeedpuzzling.app:/live-card/…`, not registered, the path checked like a push's), not intents. The
  moment of "Continue" is noted when iOS hands the link over, so after Face ID on a locked phone.
- **A start** is noted in the Keychain group the app and the extension share, so it does not matter which process runs the intent. From iOS 26 it is
  noted before the app comes up (from Spotlight after it), on 17 and 18 after. The app then opens `/native/shortcut/stopwatch`.
  The moment is the one iOS runs the intent at, not the tap: nothing is lost after that, but with the app closed iOS starts it first
  (3 to 8 seconds on a busy simulator, under one with the app open in front; not measured on a phone yet).
- **Languages**: the control's label follows the app's language. The names in Shortcuts, Spotlight and the control gallery are looked up by iOS.
  Siri knows no Czech; the Czech phrases help in Spotlight and Shortcuts only.
- The narrow Dynamic Island of iOS 27 gets a ring instead of the clock; that part is compiled by Xcode 27 and later only.
