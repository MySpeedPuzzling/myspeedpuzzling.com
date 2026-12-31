# Quiet notices

Notifications that are nice to have. Every new kind of notification is one more source of noise, so these are **off until the player
says yes**, and that is **asked once**. (Jan, December 2026, for the apps 1.6.0; `docs/features/mobile-apps/lock-screen.md` "The switches".)

Shipped: *a puzzle from your wishlist*, *your month is ready*, *a year ago today*.

## What they share

- **One answer per player and kind**: `quiet_notice_answer` (`QuietNoticeAnswer`, kind = `Value\QuietNotice`): yes or no, and since when.
  No row = never asked. The bell's switch in Settings → Notifications (`MessagingSettingsFormType`, `notifyWishlistOffers`) and the
  answer to the offer are this same row, so whoever ever switched it anywhere is never offered it again.
  Off in the settings while there is no row writes none: without the script a page saves all of its switches, also those nobody touched.
- **The offer** (`notifications/_quiet_notice_offer.html.twig`, only while `quiet_notice_to_offer()`): one quiet status line where the notice
  fits, "Tell me next time" and "No, thanks". A Turbo Frame of its own: `AnswerQuietNoticeController` answers with "Done, you will hear
  from us" or with nothing. It is no notice in a box, so it may stand beside one (DESIGN.md "The One Notice Rule").
- **A yes** switches on the bell and the phone (`AnswerQuietNoticeHandler`). A phone switch the player turned off themselves stays off.
  In an app that may not notify yet the line says so and leads to the topic's page, where "Turn on" stands on top.
- **Only what happens after the yes** is told (`answered_at`). The same answer again does not move it.
- **From 8 to 22** by the player's own clock (`Value\DayHours`, `TimezoneIdentifier::daysOf()`: their time zone, else their country's main
  one, else UTC). The push ends at 22:00 of that day too: a phone switched on at night stays quiet (`DeliverPushHandler`).
- Sent by `myspeedpuzzling:send-reminders` (every five minutes, lily). A message that fails there keeps no other back.
- **The bell's number does not pay for them**: it is counted on every page of everybody, and planning what a quiet notice asks takes longer than
  the count itself. So the count only sees whether such a line is among the unread ones, and asks again with their conditions
  (`GetNotifications::quietRowsShown()`) once there is one. The list always asks.
- **Many yeses**: a job that asks about each person reads outside a transaction, 200 people at a time (`GetUntoldReaders::PORTION`), and writes each
  portion in a short one of its own, under a lock and asked again who was not told yet - no deploy waits behind the reading, a run that stops
  midway keeps what it told, and two runs side by side tell nobody twice (`TellMonthReady` → `TellPortionOfMonthReady`).
- The apps in use have no Android channel for them: they borrow one (`PushCategory::androidChannel()`).

A new one: a case of `QuietNotice`, `NotificationKind`, `PushCategory` and `NotificationType`, its switch, `quiet_notice.<kind>.*` in six
languages, the place of its offer, and when its line is still there (`GetNotifications::quietRowsShown()`).

## A puzzle from your wishlist

"Harbour lights from your wishlist is for sale", or "3 new offers of puzzles from your wishlist". It names no seller.

**Told** (`GetWishlistOffersToTell`, `TellWishlistOffersHandler`): a new offer - sale, swap, either, free, one puzzle or a whole box - of a puzzle
the player wishes for (`WishedPuzzle`: the wishlist or a Wishlist collection), ten minutes after it was offered.

**There for the reader** (`Services\WishlistOfferRules`, the one place): on the marketplace, not reserved, not their own, no block either way, the
seller not banned there, no secret puzzle, still wished for, and within reach - the seller ships to their country or lives in it. A reader
without a country is told of all. The rule names the reader, never the viewer: jobs and workers ask it too. It is asked when they are told,
when the push goes out, and when the line is listed or counted (`GetToldWishlistOffers::sqlAnyIsThere()` in `GetNotifications`): once
nothing of a line is there, the line and its number are gone.

**No news**: an offer older than the wish or the yes, or than a week; an edit; an offer put back (Home's feed has one row per listing ever, and
`occurred_at` of that row is when it was offered); the same seller offering the same puzzle again within 90 days (`told_wishlist_offer`
outlives the offer).

**One line and one push a day at most**, by the reader's calendar:

| The last line is | A new offer |
|---|---|
| of today, unread | joins it, without a push |
| of today, read | waits for tomorrow |
| older, unread | the same line comes again, on top, with a push and everything still on it |
| older, read, or there is none | a new line, with a push |

One offer opens the offers of that puzzle, several the marketplace with "On my wishlist".

**Where else it is said**: Home's feed shows wishlist offers, a page one opens by oneself. No e-mail does.

With nobody switched on the job asks one short question (`GetWishlistOffersToTell`).

**Offered** on one's own wishlist that has something on it, under the line that says how many are on the marketplace. These two are the
quiet lines there are above the search, never a third.

## Your month is ready

"Your December is ready", the words of the card on Home; it opens the month's page ([month-recap.md](month-recap.md)).

- **Told** (`GetMonthReadyToTell`, `TellMonthReadyHandler`) once a month, on its days 1-3 (`MonthRecapCalendar::noticeMonth()`: the card's own calendar,
  so never before it is the 1st for them) from 9 in the morning, to whoever has a finished month with a solve in it.
- **No news** once the month was hidden or shared: not told, and a line told before is gone with its number. Being left in peace by the
  card (three hidden in a row) is no answer to this: whoever switches the notice on has asked for it.
- **Next time is the next month**: a yes said on the 1st is for the month that has just begun.
- The line keeps no month: when it was told says which one (`MonthRecapCalendar::monthToldAt()`, in SQL `sqlMonthToldAt()`).
- **Where else it is said**: the card on Home, days 1-10 (its × and Share end the notice too), and the activity e-mail of whoever gets it monthly
  ("Your October in puzzles", the first Monday) - so they are not offered the notice; the switch is there for them all the same.

**Offered** under the card on Home. It goes with the card (`month_card_controller.js` `leave()`).

## A year ago today

On the phone "A year ago today you finished Harbour lights. A nice one to remember.", of an older one "On this day in 2023 you finished ...". In the bell,
where a line is read days later, by its date: "On 10 June 2025 you finished ...". It opens the result.

**Never** a time, a place or a comparison, and nobody else's name: a warm word about something finished, not a measure of today.

**A nice memory** (`Services\YearAgoRules`, the one place): the player's own result - tracked by them, or as one of its pair or team, also when nobody
tracked it (an event's imported result they claimed) - that is finished, knows its day, does not wait for verification, is no share of a
relay, of no secret puzzle, and with nobody blocked either way: the page it opens names them all. A result hidden until later is none yet.
Asked when they are told, when the push goes out, and when the line is listed or counted.

**Its day** is the one the player typed (`finished_at`, as on their calendar), never when it was tracked: an imported spreadsheet would come back
on the anniversary of its import. 29 February comes every four years.

**Told** (`GetYearAgoToTell`, `TellYearAgoHandler`) from ten to eleven in the morning of the player, only when there is something nice about it. In this order: the first
puzzle ever, a result at an event, a photo, 1000 pieces or more, a first try.

**Once a week at most, and of the nicest day of the seven that begin today**: somebody with a result for every day of the year is not told of the
first one that comes. As nice as a later one: today. Several on one day: the nicest, then the latest year. Each result once, so next year it
is another one's turn.

**With thousands of yeses** the results are read in portions of 200 people, outside a transaction (`TellYearAgo`), and each portion is written in
a short one of its own (`TellPortionOfYearAgo`): no deploy waits behind the reading, and a run that stops midway keeps what it told. The
portions take one lock and ask again who is still to be told, so a second run beside the first one tells nobody twice.

**Where else it is said**: nowhere.

**Offered** on one's own activity calendar, once there is a result older than a year.
