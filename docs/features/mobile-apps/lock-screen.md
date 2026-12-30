# Stopwatch and competitions on the lock screen (apps 1.6.0) - plan

Decided on 2026-12-30: something the installed app can offer and the website cannot.
**Nothing is built yet.** The look is drawn and waits for Jan's yes; the parts and the switches below are decided.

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
defaults are proposed.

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
