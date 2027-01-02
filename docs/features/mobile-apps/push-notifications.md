# Push notifications (APNs + FCM)

V1-PLAN.md WP20 / D11, pulled into 1.0 by Jan on 2026-12-02 (ships in 1.0 only if device-verified by ~2027-01-05,
else 1.1). Never needed for the app to work, never marketing.

## What is pushed

Every **in-app notification** (`Notification` entity, `NotificationType`) and every **chat message** - nothing else.
A push says what the bell row says, in the player's language, and a tap opens the same page the row links to.
A chat message's push is titled with the sender the way the conversation page shows them - their name, else their
code `#LXTXPK` (never "a puzzler": the chat never masks a private player, so the push shows no more than the page) -
and its body is the message text, like any messenger (no "says:").

| Category (`PushCategory`) | Types | Default |
|---|---|---|
| `messages` | chat messages of accepted conversations, `NewConversationRequest` | on |
| `marketplace` | lending (`Puzzle*`), `RateYourTransaction`, borrow and listing requests | on |
| `together` | partner finder, guest links, pair/team renamed, group time edited, "Eva wants to puzzle with you" (`StopwatchTogether`, `docs/features/stopwatch.md` "The invitation"; opens in the tab Add) | on |
| `added_with_you` | "X added your shared result for Y" (`TimeAddedWithYou`, "A result added with you" below; opens the result) - Android: in the channel of `together` | on |
| `events` | official results, event result claims, participant linking, spreadsheet imports, unlisted puzzles found, "Your time-lapse is ready" (`OnlineTimelapseReady`) | on |
| `waitlist` | "You have a spot at …" (`SpotGiven`, registration.md "A spot from the waitlist") - Android: in the channel of `events` | on |
| `round_soon` | "Your round starts soon" (`RoundStartsSoon`, `docs/features/event-reminders.md`) - Android: `events`; worth delivering for 15 minutes | on |
| `stopwatch_running` | "Your stopwatch is still running" (`StopwatchStillRunning`, `docs/features/stopwatch.md` "Still running") - Android: `events` | on |
| `wishlist_offers` | an offer of a puzzle on the player's wishlist (`WishlistOffers`, `docs/features/quiet-notices.md`) - Android: `marketplace`; worth delivering for 6 hours, never past 22:00 of the reader | **off** |
| `month_ready` | the player's finished month (`MonthReady`, `docs/features/quiet-notices.md`) - Android: `events`; worth delivering for 6 hours, never past 22:00 of the reader | **off** |
| `year_ago` | a result of the player's own from the same day of an earlier year (`YearAgo`, `docs/features/quiet-notices.md`) - Android: `events`; worth delivering for 6 hours, never past 22:00 of the reader | **off** |
| `event_tomorrow` | "Your event is tomorrow" (`EventTomorrow`, same doc) and "Something changed at your event" (`EventChanged`, `docs/features/event-changed.md`) - Android: `events`; worth delivering for 6 hours | on |
| `catalogue` | change/merge request decided, change of a box decided, "Same box" answered, moderator role / invitation | on |
| `followed` | "a puzzler you follow added a time" (`SubscribedPlayerAddedTime`, 99.7 % of all notifications; opens the list of times), never to somebody who is in the result | **off** |

The switches live in **Settings → Notifications** (`push_notification_settings`, `/en/notification-settings` since 2026-12-12 - the old
`/en/push-notifications` answers 301), on the page of the kind's topic since 2026-12-31, together with the kind's switches of the bell and the
e-mails, on the web too - they are the player's, for all their phones, and shown once one of them is registered. Which kind stands where:
`NotificationKind`, see `docs/features/notifications.md` "Settings".
**Jan decided 2026-12-02**: own switches, not the e-mail settings (WP20's wording); chat pushes show sender + message
text; bridge name `push`; the prompt on the notifications page; the shared `async` queue. They are separate from the e-mail switches on purpose: turning e-mails
off is often *because* the phone tells you. No row = the defaults above (`PushSettings`, one row per player once they
change anything).

Not pushed: feature-request and collection comments (they have no notification type), team chat of competitions,
newsletters, anything promotional.

### A result added with you (2026-12-31)

Jan: somebody saved a pair or team result, and everybody else in it hears of it on the phone, not only who follows somebody in the group. It
was part of `followed` before, which is off by default.

- **Who:** everybody who gets the bell row (`NotifyWhenPuzzleSolved`), so never who saved it and never who blocks somebody in the group. One
  push for one result: a member is never asked as a follower too.
- **The bell only:** imports, several marked as solved and official times saved together (they have no such row at all), a later edit (its own
  row, `GroupSolvingTimeEdited`, kind `together`), an online round's result that goes to the profiles by itself (the phone may still be
  the camera; until after 28 February 2027, docs/TODO.md), and a result solved more than 7 days ago. Without a day it is told; known to its month or year
  only, it is old once that month or year ended more than 7 days ago.
- **A hidden result** is told when it is shown, whatever its own day (`PushTimeAddedWithYou::$wasHidden`): nobody could hear of it before.
- **Several in a row:** one push in 10 minutes per receiver and saver (`push_added_with_you`), the bell has them all. Asked after
  everything below, so a result nobody is told about takes nobody's place (only the player's burst limit comes later). Hidden results shown together are one push that way.
- **Asked when it is sent** (`PushTimeAddedWithYouHandler`): the result is still there and they are still in it, the row is not read, no block in
  either direction. A private player is "A puzzler", a puzzle kept secret has no name and no link, as on the bell row.
- **The switch follows "Puzzling together" until one of them is touched** (`PushCategory::isOnIn()`): that one said "results others add with you" before.
  Whoever had it off keeps the new one off. The first tap on "Puzzling together" stores the new one as it stood on the page
  (`PushSettings::change()`), so from then on each is on its own.

## How it flows

1. `Notification` records `NotificationCreated` (an `EntityWithEvents`, so it reaches Messenger after the flush, `async`
   like every `Events\*`). The rows about an added time are inserted in bulk with SQL, so `NotifyWhenPuzzleSolved`
   dispatches `PushTimeAddedWithYou` (who is in it) and `PushFollowedPlayerTime` (the followers) itself. Chat: a second handler of `ChatMessageSent` (`PushOnChatMessageSent`).
2. `PushOnNotificationCreated` / `PushOnChatMessageSent` / `PushTimeAddedWithYouHandler` / `PushFollowedPlayerTimeHandler` (async, read only): the
   device lookup comes first (`GetPushTargets::devicesFor()` - most players have no app, that lookup is all they cost);
   then skip when the category is off, the notification was read in the meantime, anyone the row names is blocked
   either way (`GetUserBlocks::blockedEitherWay()` - the worker has no viewer, `HiddenPlayers` hides nobody there), or
   the player's burst limit is used up (`PushFanOut`). The text comes from **the same read model and translation keys
   as the bell row** (`GetNotifications::oneForPlayer()` - the page query with a one-row page; private players come
   back without a name and are "a puzzler"; a public player without a name is shown by their code, as on the bell row),
   composed by `PushComposer` in the player's locale (exhaustive `match` on
   `NotificationType` - a new type fails phpstan until it has a text, a path and a category). One `DeliverPush` per
   device.
3. `DeliverPush` (async, `HandledOutsideTransaction`): one HTTP/2 request to APNs or FCM. Transient errors (network, 429,
   5xx) are retried by the `async` transport (30 s, 2 m, 8 m, 30 m); a push older than 1 h is dropped instead of sent
   late. A dead token (APNs 410 / `BadDeviceToken` / `Unregistered`; FCM `UNREGISTERED` / 404 / `INVALID_ARGUMENT` whose
   message names the registration token) removes the device (`RemovePushDevice`, its own transaction). Never on
   `DeviceTokenNotForTopic` or another `INVALID_ARGUMENT`: a wrong `APNS_TOPIC` or a bad message field would answer that
   for every phone - those are `Refused` (warning, a person looks).

**Bursts**: a per-player limiter (`push_per_player`, 20 per 10 min, sliding window) drops the rest - the bell still has
them. Several notifications of one kind for one player in one save (somebody lends them a hundred puzzles) are one job, which stops
once the limit is used up: the same first twenty pushes, without a hundred jobs in front of the sign-in e-mails. The job writes its
`sent_push` rows and its `DeliverPush` messages in one transaction, so a worker that dies in the middle has sent nothing; one that
dies after the commit leaves the job to come again, and rows of it pushed already (`SentPushRepository::isAnyPushed()`) end it. Pushes collapse per thread: a conversation's messages replace each other on the lock screen (APNs
`apns-collapse-id` + `thread-id`, FCM `tag`), followed-player times share one slot.

**Decisions come together** (Jan, 2026-12-30: "for many to be just grouped notification"): a moderator goes through many
suggestions in a row, each its own save, and every one buzzed the phone (30 days before: 57 times 10 or more within an hour for
one player, 293 the most). For the types of `NotificationType::isCatalogueDecision()` (a change, a duplicate report or a box
approved or declined, "Same box" answered) `PushOnNotificationCreated` pushes nothing itself: it queues `PushCatalogueDecisions`, delayed by 10
minutes. When it comes and something was decided for the player since, it ends - the later one tells of both. The last one pushes
for all unread ones since the player's previous push about decisions (24 hours at most): one = the text and the page of its bell
row, several = "12 of your suggestions were approved" ("… were reviewed" once one was declined), opening the notifications. So a
single decision comes 10 minutes later than before - nobody waits for it. The bell keeps a row for each. Turned down: a limiter
that drops the rest - the player would hear of the first one only.

A decision on one's own suggestion creates no notification at all: the internal API files and approves in the reviewer's name.

**Logging**: never a token. Logs carry the device id (our uuid), platform and the provider's reason. Failed deliveries
are `info` (routine: uninstalled apps); a configuration error (403 from APNs, 401/403 from FCM, missing key) is
`warning` - a person must look. A token is a long-lived address of one phone, so it is kept out of every route
(review B1, 2026-12-02):

- **HttpClient's own log lines**: APNs and FCM use `push.http_client` (config/services.php) - a client of their own
  *without* the framework logger. The framework client logs `Request: "POST …/3/device/<token>"` at info on
  `http_client`, which reaches Sentry breadcrumbs and, flushed by any warning, Loki.
- **Exception messages**: the clients log the exception class and a message with the token replaced, never the object.
- **Messenger serialization**: `GenericObjectSerializer` redacts `token` of `RegisterPushDevice` / `RemovePushDevice`, and `token` + `secretHash` of the lock screen cards' messages.
- **Sentry**: `PushTokenSentryScrubber` (in `SentryBeforeSend` and `before_breadcrumb`) withholds the `token` in a body of
  `/native/push/` and `/native/live-card/` and replaces anything shaped like a token (`/3/device/<hex>`, 64 hex or more, `…:APA91…`) in exception values,
  the message and breadcrumbs.
- Guarded by `PushTokensNeverLoggedTest`: a real HttpClient against a real local server (`php -S`) with a real
  Monolog logger - and a control case showing a client with the framework logger *does* log the token.

## The number on the icon (iPhone, Jan 2026-12-28)

Every push to an iPhone says how much is waiting: `aps.badge` = unread messages + news about the player, the same two
counts as in the app's bar (`GetConversations::countUnreadForPlayer()`, the bell's `aboutYou`; `/native/unread-counts`).
Never the times of people one follows: they are the bell's dot.

- **Counted when the push goes out** (`IconNumber`, called by `DeliverPushHandler`): after the message is saved, so it is in the
  number, and again on every retry. Nothing rides in the queued `DeliverPush`. A worker has no viewer, so the bell is
  asked with the reader's own blocks (`bellForReader()`). 0 is sent too: it takes the number away.
- **Only to an app that can take the number away again**: the phone's stored `appVersion` is 1.4.0 or higher
  (`IconNumber::FIRST_APP_VERSION`, `version_compare`, so 1.10 is newer than 1.4). An older app would keep the number for
  ever, and nobody could clear it but the next push. A version that is not plain numbers is unknown and gets none. After an
  update the phone registers again on its first page (the version is part of what the page remembers of the registration), so
  the number starts there.
- The app sets it as well whenever it learns new counts, and to 0 on sign-out (its component `icon-number`, a name without
  messages).
- **Known and accepted**: who reads on the computer keeps the old number on the phone until the next push or until the app is
  opened.
- **Android gets nothing**: the phone puts its own dot on the icon.
- Tests: `IconNumberTest`; `PushNotificationsHandlersTest` pins the payload of an older app byte by byte.

## Opens (AI-93, 2026-12-12)

Which pushes get opened, per kind - so a later model (myspeedpuzzling/ai) can send fewer, better ones. Server-side
only, **no app build**:

- **Sent**: `PushFanOut`, once the burst limit let a push through, writes one `sent_push` row (one per push, not per
  phone, in the calling handler's transaction): player (FK, `ON DELETE CASCADE`), `category`, `notification_type`
  (null = a chat message), `notification_id` (the bell row, no FK - a notification whose target is gone is deleted, its
  push stays; null for a chat message and for a followed player's time, whose rows are written in bulk), `devices`
  (phones it went to), `sent_at`, `opened_at`. A push the settings or a limiter dropped has no row; one APNs / FCM
  refused later (or dropped an hour late) has one. No text, no path, no device.
- **Marker**: the row's id rides in the push's path - `PushMessage::withOpenMarker()` adds `?pushed=<id>` (`&` after a
  query the path has, before a `#fragment`). The shells route it like the bare path: they compare paths without the
  query (iOS `PushPresentation.conversationId`, Android `PushNotifications.isOnScreen`) and every path-configuration
  pattern allows a query.
- **Open**: `PushOpenedSubscriber` at `kernel.terminate` (after the page went out, like `PlayerActivitySubscriber` - no
  latency, everything in try/catch: recording never breaks opening a push) dispatches `RecordPushOpened` for a GET with
  a valid uuid marker by a signed-in player on the main firewall; `RecordPushOpenedHandler` sets `opened_at` only for
  the push's own player and only the first time (a reload, Back or a return URL carry the marker again). Unknown,
  foreign or malformed ids are ignored. A session that ended: the sign-in's return URL keeps the marker, so the open is
  recorded on the way back. This is the one GET a push changes state with - one timestamp, nothing a player sees.
- **No redirect** on purpose: in the apps a server redirect replaces the top screen (`RedirectAfterTransition`) - a
  second load for nothing. Instead the address drops the marker once the page loaded (`assets/push_open_marker.js`,
  `turbo:load` → `history.replaceState` keeping Turbo's state) and the language-switcher links leave it out
  (`cleanQuery` in `base.html.twig`), so a copied or shared link never carries it. A form's hidden `return` may keep it
  - harmless, the first open stays.
- **Export**: `GET /internal-api/ai/exports/pushes` (internal-api.md "AI exports"). Not two fields on the
  `notifications` export: a chat push has no notification row, and a reactions / comments / Q&A row pushes again on
  every reopen - a row per push is the honest unit; `notificationId` joins the two.
- Tests: `PushNotificationsHandlersTest` (row per push, chat row, marker before the fragment), `PushOpenedTest` (first
  open by the owner only, guest / other player / bad marker ignored, no marker in the page's links),
  `PushOpenMarkerScriptTest` (the address clean-up), `AiExportsInternalApiTest` (the export).

## Devices

`push_device`: id, player (FK, `ON DELETE CASCADE` - account deletion removes them), `installation_id` (a uuid the app
makes once per install, unique), platform (`ios`/`android`), token (indexed, not unique - a moved token's new row is
written before the old one is deleted in the same flush), APNs environment (`sandbox`/`production`, Debug builds are
sandbox), app version, created / last registered (`last_seen_at` moves only on a registration).

- **Register**: `POST /native/push/register` (signed-in, CSRF token from the page, JSON from the bridge reply) →
  `RegisterPushDevice`: upsert by installation id; a token that moves to another installation or another player moves
  with it (one player per phone - the one signed in). Sets the HttpOnly cookie `msp_push_installation`. Serialized per
  installation (`SerializedByLock`): two pages registering at once never insert twice; and only one controller per page
  registers (the layout's sync stands down where the card is). At most 10 phones per player - the oldest goes. An FCM
  token is at most 1024 characters (the btree index refuses rows past ~2.7 kB).
- **Sign-out**: `PushDeviceSignOutSubscriber` (LogoutEvent) reads the cookie and removes that installation's device.
- **New password** (change or reset): every phone of the player is removed (`PushDeviceRevocation`) - a lost or sold
  phone, or one of somebody who knew the old password, ends its session without a LogoutEvent. The player's own app
  registers again on its next page. (There is no "sign out everywhere" on the site yet; it would call the same.)
- **Devices receiving notifications**: Notification settings lists the player's phones (platform, app version,
  last registered, "This phone") with **Remove** (`RemoveOwnPushDevice`, own phones only).
- **Account deletion**: the foreign key.
- **Dead tokens**: see above - the provider's answer is the only clean-up; FCM expires tokens inactive for 270 days and
  then answers `UNREGISTERED`, which removes the row.

## Lock screen cards: which phones hear of a change

A stopwatch that is started, stopped, continued, saved, reset, renamed or gets another puzzle on one device changes the card
(`lock-screen.md`) on the player's other phones. The two platforms are found in two ways, because only Apple gives a card an address of
its own:

| | iPhone | Android |
|---|---|---|
| Where we can reach a card | `LiveCardToken`: installation, player, environment, card id, token. One row per installation and card | nowhere: no card tokens exist. The phone's own push token, `PushDevice` |
| How a change finds the phones | **by the card's id** (`LiveCardTokenRepository::findAllOfCard()`), whoever the phones belong to | **by the player of the stopwatch** (`PushDeviceRepository::findAllOfPlayer()`), platform Android, app 1.6.0 or newer (`PushDevice::drawsLiveCards()`) |
| Does the phone show the card? | yes, otherwise it had told no token | not known; the app ignores an `update` of a card it does not have |
| Needs notifications allowed | no | yes: without them there is no `PushDevice` |
| Sent by | `ApnsClient::sendLiveCard()`: `liveactivity`, `event` update / end, `content-state` = the whole card | `FcmClient::sendLiveCard()`: `data` only, key `live_card`, JSON text |
| The card of a stopped stopwatch | our `end` two hours after the Stop (`EndStoppedStopwatchCard`), **to the phone that stopped it too** | goes by itself (`goneAtMs`) |
| After the end | the token's row is removed | the device stays |

So the day a stopwatch belongs to several people, the iPhones of all of them are found as they are; Android needs the players of
the stopwatch in `SendStopwatchCardsHandler` instead of its one owner.

**The way of a change**: `Stopwatch` records `StopwatchChanged` / `StopwatchDeleted` (one per change, no handler of the stopwatch knows about
cards) → `TellPhonesOfStopwatchChange`, in the same request, reads the installation from the cookie `msp_push_installation`: that phone's
page told its app already, with the moment of the tap → `SendStopwatchCards` (queued) finds the phones → one `DeliverLiveCard` per
phone (`HandledOutsideTransaction`, the retries of `DeliverPush`).

- **The words are made when it is sent**, for the player signed in on that phone (`StopwatchCards::push()`): their language, best time and
  switches, a puzzle that is secret at that moment. A change queued before a newer one is not sent any more (`rev`), nor one older than 8 hours.
- **"May this player open this stopwatch?"** is asked in one place, `StopwatchCardAccess`, by the rule of the stopwatch itself
  (`GetStopwatch::byId()` with the player's id, the read side of `Stopwatch::isUsedBy()`): when a token is told and again when a push goes.
  No longer theirs, saved or deleted = the card gets an `end` that names nothing.
- **`timestamp` is the server's now**, never the tap's moment: an iPhone drops a push older than the card's last change.
- **Tokens** come through the page (`POST /native/live-card/register`, `RegisterLiveCardTokenController`) or, while no page is open, from the app
  itself (`POST /native/live-card/token`, `TakeLiveCardTokenController`: no session, `Authorization: Bearer <secret>`). The secret is new with every
  registration of the token that starts cards and only its SHA-256 is kept, beside that token (card id `start`). A card its player may not
  have, or one that is over, is answered as taken and not kept: 401 would cost the app its secret, anything else would be asked again.
- **The page tries again** (`assets/live_card_tokens.js`): the app hands a token out once per launch and cannot tell whether it got
  through, so it waits in `localStorage`, for this player only, until the server took it.
- **Tokens go** with a sign-out, a new password, "Remove" of the phone, another player signing in on it, the account (foreign key), the
  end of the card, and when Apple says they are dead. What nobody ended is pruned by the next registration: a card after 2 days, a phone after a year.
- **Off until switched on**: `LIVE_CARD_PUSHES` (`docs/features/feature_flags.md`). While it is off a stopped card can stay on an iPhone for up
  to 8 hours, and a change made elsewhere shows once the app is opened.
- Never in a log, in Sentry or in a failed message: tokens, the secret and its hash (`PushTokensNeverLoggedTest`).
- Pins: `LiveCardPushesTest`, `LiveCardTokenTest`, `StopwatchCardComposerTest` (the page's card and the server's card are the same,
  `tests/fixtures/live-card-cases.json`).

## The card of a round

`lock-screen.md` "A round" says what is on it. One row per round, `round_card`: what the phones were told last, the counter (`rev`, never back)
and when the round is looked at again.

**One look, one chain** (`LookAtRoundCard`): the reminder job (`SendEventReminders`, 15 minutes before) and every change of the round's
stopwatch (`RoundStopwatchChanged`) queue one message, whatever the size of the hall. The look compares the round with what was said:

- the clock moved, stopped or set back, or the results are out: told at once;
- anything else (a count, a table, a name): at most once a minute, and nothing when nothing changed;
- then it plans the next look, in a minute or right at the next start or end. So a scheduled start and a new table need no hook of their own.
  A look that is not the planned one does nothing: there is never a second chain. A lost one is taken up by the reminder job after 3 minutes.

**The phones**: iPhones by the token of this round's card, else by the one that starts cards; Androids from 1.6.0 on by the player's device.
Up to 100 of them share one `DeliverRoundCards`, which asks again who may have the card, writes each in the language of its player
and sends them side by side. A busy provider is asked again after 30 seconds, 2 and 8 minutes, only for the phones that failed.

**One alert, never two**: an iPhone that can start cards hears "Your round starts soon" with the card itself (Apple starts none without an
alert), with a sound only when that reminder is on, and gets no ordinary push. When Apple does not take the card it gets the ordinary push after all
(`RemindOfRoundWithoutCard`). Android gets the ordinary push and the card without a sound.

**Again at the start** (`start`): whoever has the card takes it as an update, whoever missed it gets it now. **An end** goes to
iPhones; an Android card carries its own `goneAtMs` and is told only when the round lost its clock - as an `update` whose time is over, because
an `end` would keep the card of a round that is started again away for good.

**What a round costs**: about one request per phone and minute in which the count changed. 300 phones and 90 minutes: at most 28,000
(16,000 with a hall that finishes in the second half), in groups of 100. Counts go with Apple's priority 5, outside the app's budget. Where the
site keeps the results back (`LiveResultsBeforePublishing`) there is no count to tell: about 1,200, and once the time is up 300 a minute while
times are being entered. Measured with 300 phones, Apple and Google answered by a double: a look 20-50 ms and 11 statements, a hundred phones
25-60 ms and 4 statements, the organiser's press one queued message.

Behind `LIVE_CARD_PUSHES`; off, the reminders are what they were. Pins: `RoundCardsTest`.

## The bridge component `push`

Shells that can push advertise `push` in the user agent (old builds don't - no card, nothing breaks; Android advertises
it only when the build has a Firebase config). V1-PLAN.md WP20 called it `notification-token`; it is `push`. Web side:
Stimulus `native-push` (`assets/controllers/native_push_controller.js`, lazy), in three places only:

- the **"Get notified on this device" offer** (`push/_card.html.twig`, mode `card`) on the notifications page only, and
  only while the phone is not registered (`push_device_registered()` - a registered phone gets no element at all). It
  stays `hidden` until the shell answers `status` (no flash) and shows **only while the permission is `undetermined`
  and "Not now" was never tapped on this installation** (localStorage `msp-push-offer-dismissed`, `offerAllowed()` in
  `assets/push_soft_ask.js`; Not now also stamps the soft ask's 30-day snooze). Granted, denied or dismissed = nothing
  on the page (Android tester 2026-12-12: the old card was a permanent status banner in every state, could not be
  hidden, and took the list's space). A failed "Turn on" shows one line under the buttons, only right after that tap.
  Why localStorage, not the server: the choice belongs to the phone (another phone of the same player may want the
  offer), it needs no endpoint, the soft ask works the same way, and the element is hidden until the shell answers, so
  reading it costs no blip. Nothing is asked at first launch.
  Coming back within a sitting it stands there from the first picture on, as the page was left (2026-12-28,
  `notifications_place_controller.js`; the copy for Back keeps it too): coming with the answer, it pushed the list by its
  182 px, on a slow line seconds later. An answer that comes when the reader is further down changes nothing before the next visit.
- the **state row on Settings → Notifications** (mode `settings`; also on its topics while the player has no phone): "Phone notifications" with Allowed / Turn on (the
  system prompt) / Open phone settings (the `push` component's existing `settings` message - the app's page in the system settings), the
  denied line "Phone notifications are off. You'll still see everything in the bell, with the count on it.". With the permission "Phone" joins the
  ways of the topics below. A registered phone renders Allowed at once; otherwise the row keeps its room invisible (`is-pending`) until the answer.
  It asks `status` again when the page is shown again (`visibilitychange`, the Android shell's `msp:shown-again`) - the
  player comes back from the phone's settings.
- the **soft ask** (`push/_soft_ask.html.twig`, mode `ask`) at a few meaningful moments - see "Asking for permission".
- a **silent re-sync** in the app layout for signed-in players (`push/_sync.html.twig`): `status` → if permission is
  granted, register - skipped only when the server knows this installation as the player's phone
  (`push_device_registered()`, the installation cookie + one indexed lookup) *and* the token is what this player last
  sent from it (localStorage). Tokens rotate, and a sign-out, a dead token or another player on the phone removes the
  row; this brings it back without a native HTTP client.

**One sender per page**: both shells answer `status` / `request` by event name (`reply(to:)` / `replyTo(event, …)` answer
the last message of that event), so two web controllers asking at once would cross their replies. The layout's sync
stands down wherever another `native-push` element (card or soft ask) is on the page, and that one does the sync's job
(register when granted).

Messages (web → native): `status` → `{permission: granted|denied|undetermined, token?, environment?, installationId}`;
`request` → shows the OS prompt (Android 13+ `POST_NOTIFICATIONS`, iOS `UNUserNotificationCenter`), registers, same
reply; `settings` → opens the OS notification settings for the app (when denied).

**Tap**: payload carries `path` (a path on our site) and `tab` (`PushCategory::tab()`: messages, marketplace, together,
followed → community; events → home; catalogue → puzzles). The shell selects the tab and routes `baseURL + path`;
anything not starting with a single `/` is ignored. iOS: `PushNotifications.swift` (`UNUserNotificationCenterDelegate`,
set before launch ends, so a cold-start tap waits until `SceneController` hands over the tab bar; foreground pushes
show as banners). Android: FCM shows background pushes itself with `click_action` `com.myspeedpuzzling.app.OPEN_PUSH`
→ `MainActivity` (`singleTask`; `onCreate` for a cold start, `onNewIntent` otherwise); foreground pushes are shown by
`MspMessagingService`. A relaunch from Recents (`FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY`) does not open the old push
again. The intent filter sits on an exported activity, so any app on the phone could ask the app to open a path of our
site - like a deep link: the path check keeps it on our host and GETs change no state (except recording a push's open
- "Opens" - for its own signed-in player only). **Both shells wait for a tab's
first visit** before opening the page in a tab that was never opened (Android: the same conditions and timing as #525's
`routeWhenTabSettled` - session ready, progress 100, current visit no longer `/native/tab/`, every 100 ms, 20 s at most;
iOS: the top screen no longer at `/native/tab/`, same timing); the tab is found by its start URL, not a hard-coded
order: its start URL `/native/tab/<name>` redirects and Hotwire finishes the redirect by *replacing* the top screen -
a page routed earlier was replaced and the tab left blank (Android emulator, 2026-12-02). iOS uses the
completion-handler delegate methods: with the async ones UIKit aborted on a tap (simulator, 2026-12-02). Android channels = categories, created at
start (the player can silence one in the OS too). Importance since Night 2026-12-04 ([native-chrome.md](native-chrome.md)
"Night 2026-12-04"): `messages` + `together` high (heads-up), `marketplace` + `events` default (sound, no heads-up),
`catalogue` + `followed` low (silent); each with the settings page's help text as its description, coral accent. Two categories for phase 3 of the home feed
(docs/features/home-feed/phase-3-reactions-share.md): `reactions` (on by default) and `faster` (off
by default - never buzz a phone about being slower unless asked), both opening the Home tab, listed on the Push
notifications page always - `reactions` only while the player has not hidden applause (a hidden one keeps its
stored value). Their Android channels are low (silent). Phase 4
(docs/features/home-feed/phase-4-comments.md) adds `comments` (on by default, opening the Home tab) for
`ResultComments` and `ResultCommentReplies`: titled by the puzzle, the body quotes the newest comment ("Anna: Beautiful
colours…", "A puzzler: …" when its author is private to the receiver), listed only while comments are shown to the
player (flag, not opted out); its Android channel is default (sound, no heads-up). Phase 5
(docs/features/home-feed/phase-5-puzzle-qa.md) adds `questions` (on by default, opening the Home tab) for a question
routed to the player and answers to their own; its Android channel "Questions about puzzles" is default like
`comments` (someone wrote to the player). The `reactions`, `faster` and `comments` channels shipped 2026-12-10, the
`questions` channel 2026-12-12 - each takes effect with the next app build; an older build shows those pushes in the
manifest's default channel (`messages`, heads-up). `AndroidPushChannelsTest` fails when a `PushCategory` has no
channel, name or description in the app (6 locales), and pins that FcmClient's `channel_id` is the category. A tap
reaches MainActivity only through the non-exported alias `PushOpen` (FcmClient's `click_action` unchanged).

## Asking for permission (soft ask, 2026-12-03)

iOS shows the system dialog **once per install** and Jan never found the card (no push for a chat message, real iPhone
2026-12-03). So a sheet asks at moments where a notification obviously helps - in the site's style (a Bootstrap modal,
a bottom sheet in the apps), a title, one line, **Allow notifications** (= the bridge's `request`: the OS dialog, then
registration exactly like the card) and **Not now**.

- **Where**: only in an app advertising `push`, only for a signed-in player, never on the web (the markup is not even
  rendered there) - and only while `status` says `undetermined` (Android 13+ the same; below 13 and after a denial the
  shell says `granted`/`denied`, so nothing shows; a denied permission is never asked about again).
- **Moments** (the first that happens wins):
  1. **After the player's chat message was sent** (`chat_sent`, "Want to know when they reply?"): the conversation's
     composer (`conversation_detail.html.twig`, form marked `data-push-ask-after-submit`, `turbo:submit-end` with
     `success`) when the other side has not written yet, and the first message of a new conversation from a profile or
     a listing (`_start_conversation_stream.html.twig` appends the sheet to `body`; it waits until the closing modal is
     gone).
  2. **Opening a conversation with the other side's messages** (`conversation_opened`, accepted conversations only).
  3. **After saving a time** (`result_saved`, "We'll tell you when a friend adds a solve"): on the page shown after the
     save (`added_time_recap.html.twig`), only while the recap is fresh (`celebrate`), only for the solver, only when they
     follow someone (`favoritePlayers`); 3 s after the page so the XP celebration plays first. The add-result form and its
     handlers are untouched. **Allow there also switches on the `followed` category** (off by default - the sheet
     promised it): `POST /native/push/followed-on` (`SwitchOnFollowedPushController`, `#[OnlyInNativeApp('push')]`, the
     page's `push_device` CSRF token) → `SwitchOnPushCategory` → `PushSettings::switchOnUnlessTurnedOff()` (the other
     switches stay; a `followed` the player stored as off stays off; since 2026-12-30 a save stores only the
     switches that were flipped, before it stored all of them as shown.
     Whoever saved any of them before that has "off" stored for `followed`, and it is kept: nothing tells it from a choice). Jan confirmed the switch-on 2026-12-03.
- **"Not now"**: localStorage `msp-push-ask-snoozed-at` (per installation, every access in try/catch), stamped when the
  sheet is **shown** - every way out (Not now, backdrop, swipe, leaving the page) counts, and nothing shows again for 30
  days (`assets/push_soft_ask.js`, tests `PushSoftAskScriptTest`). Granted / denied is never stored - `status` says it.
  Nothing is stored on the server, no counting (no endpoint for it).
- **One `status` per page**, also when a stream adds the sheet later (the first message of a new conversation, after
  the layout's sync already asked): the controller instances share the page's exchange (module state keyed by the
  page's `<body>`) - a later asker joins the one in flight or reuses its answer, and only decides whether to offer
  itself (the sync already registered a granted phone).
- Turbo never caches the page with the sheet open (`turbo:before-cache` closes it at once).
- Texts: `native_app.push.ask.*`, 6 locales. Tests: `PushSoftAskTest` (markup only for push apps, only at the
  moments; the followed switch), `PushSoftAskScriptTest` (the 30-day rule). Server/web only - **no new app build**.

## The number on the iPhone's icon (Jan's pick, 2026-12-28, from 1.4.0)

Unread messages plus news about you, the two counts of the top bar - never the times of people you follow.

- The server adds `aps.badge` to every push for an iPhone whose stored app version is 1.4.0 or higher. Older versions cannot
  take a number away again, so they never get one.
- The app (`IconNumber.swift`) sets it at every report of the counts, also an unchanged one (a push may have changed the
  icon meanwhile), and to 0 as soon as a page says signed out. Component `icon-number`, only a name.
- Known: who reads on the computer keeps the old number on the phone until the next push or until the app is opened.
- Whoever said no to notifications gets no number and no new question. Android: the phone puts its own dot on the icon.

## Delivery providers (no SDK on the server, no bundle)

- **APNs**: token auth - ES256 JWT (`firebase/php-jwt`, already a dependency) with key id + team id, reused for 50 min
  (cache pool). `POST https://api(.sandbox).push.apple.com/3/device/<token>` over HTTP/2 (Symfony HttpClient / curl),
  `apns-topic: com.myspeedpuzzling.app`, `apns-push-type: alert`, `apns-expiration` +1 h. Sandbox vs production by the
  device's `environment`.
- **FCM HTTP v1**: OAuth2 access token from the service account (RS256 JWT → `oauth2.googleapis.com/token`, cached 50
  min), `POST https://fcm.googleapis.com/v1/projects/<project>/messages:send`, `android.priority: high`, `ttl: 3600s`,
  a notification + data message (`channel_id`, `tag`, `click_action` handled by the app).
- iOS uses **no Firebase SDK** (APNs directly). Android uses `firebase-messaging` only (no Analytics, no
  google-services Gradle plugin - see below), with **auto-init off** (`firebase_messaging_auto_init_enabled=false`):
  no Firebase installation id and no token before the player taps "Turn on notifications"; the component switches it on
  when it asks for the token and, when notifications are off for the app in the OS, switches it off and deletes the
  token.

## Secrets and config

| Env var | What | Where |
|---|---|---|
| `APNS_KEY_ID` | `443ZBSVD6P` (not secret) | `.env` default |
| `APNS_TEAM_ID` | `XBVR8YE2W6` (not secret) | `.env` default |
| `APNS_TOPIC` | `com.myspeedpuzzling.app` | `.env` default |
| `APNS_PRIVATE_KEY` | content of `AuthKey_443ZBSVD6P.p8` (PEM, newlines kept) | **secret** - Infisical (prod + sandbox) |
| `FCM_SERVICE_ACCOUNT_JSON` | content of the Firebase Admin SDK service account JSON | **secret** - Infisical (prod + sandbox) |

Empty secrets = push off for that platform (the device rows still register; delivery logs once and drops). Locally
they go only into the worktree's gitignored `.env.local`, read from `~/.config/myspeedpuzzling/`.

**`google-services.json`** (Android client config: API key, app id, sender id) is not a secret by Google's own docs, but
the repo is public and the key would be scraped. So it is **not in git**: `android/app/google-services.json` is
gitignored, CI writes it from the secret `GOOGLE_SERVICES_JSON`, locally it is copied from
`~/.config/myspeedpuzzling/`. `build.gradle.kts` reads it itself (no Google plugin) into the four string resources
Firebase's init provider expects; without the file the build still works and the app simply does not advertise
`push`. The Debug build (`com.myspeedpuzzling.app.debug`) uses the release client's ids - fine for FCM tokens.

## Privacy

Device tokens are "Device or other IDs" (Play Data safety) / "Device ID" (App Privacy), collected for app functionality
only, not shared, not used for tracking, deleted on sign-out / account deletion. `store/privacy-answers.md` says so;
the privacy policy draft (`*_v2`, behind `LEGAL_TEXTS_V2`) gets a paragraph. The texts in force are not touched.

## Verified (2026-12-02, local stack, scratch DB)

- **iOS simulator** (iOS 26.1, Debug = APNs sandbox): sign-in → notifications page card → OS prompt → registered (real
  160-hex sandbox token) → a real bell notification created on the server reached the simulator **through APNs
  sandbox** (banner "Puzzle catalogue - You are now a community moderator…"); `simctl push` taps: from another tab to
  Home + notifications page, and into the never-opened Puzzles tab (page over the tab root, Back works). XCUITest walk,
  not committed.
- **Android emulator** (`msp_pixel`, API 36, Google Play image, `.debug` package): Firebase init from the Gradle-read
  config, FCM token issued for the debug package with the release client's ids, Android 13+ prompt from the card,
  registered; real **FCM** deliveries shown in channel `catalogue` with the bell text; tap from a killed process
  (cold start) → Puzzles tab, page over the root. A force-stopped app gets no FCM (Android rule).
- Not verified: real phones, TestFlight / Play builds (production APNs), the Release `aps-environment` signing.

## Tests

`tests/Controller/Native/PushNotificationsTest.php` (register, take-over, moved token, refusals, sign-out, switches,
the offer, no offer for a registered phone, the old address's 301), `tests/Controller/NotificationSettingsTest.php`
(the settings page per platform, the state row, autosave), `tests/Controller/Native/PushSoftAskTest.php` + `tests/PushSoftAskScriptTest.php` (soft ask), `tests/MessageHandler/PushNotificationsHandlersTest.php` (no device, text + locale, category off, read, chat,
blocked, burst limit, APNs JWT + payload, dead tokens on both, busy provider, an hour late) - APNs / FCM / Google answer
from `PushHttpMock` with keys made for the run. Real delivery: iOS simulator through APNs sandbox (and `simctl push` for the tap route), Android
emulator `msp_play` through FCM.
