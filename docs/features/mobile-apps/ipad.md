# The iPad app (apps 1.6.0) - plan

Until 1.5.0 the iPhone app was iPhone only on purpose; an iPad shows it in a phone-sized window. From 1.6.0 it is an iPad app: every window
size, both ways up. Same shell, same website, same five places. Walked on simulators on 2027-01-01 ("Walked" below); nobody held one with the
app in the hand yet. A sentence marked **(walk)** is what Apple's documentation says, not what we saw.

**One-way door.** Apple takes no update that runs on fewer devices than the version in the store
([QA1623](https://developer.apple.com/library/archive/qa/qa1623/_index.html), an old note, but the only source). So the door closes when the first
version with the iPad is **released**. A TestFlight build is not that: builds up to 1337 claimed the iPad by mistake, and 1.0 went out iPhone only.

## What stays

- **The width of the window decides, never the device** ([Layout](https://developer.apple.com/design/human-interface-guidelines/layout)). Two things ask for
  the device, because the system does: the orientations, and Cancel in a search bar.
- **The website is not told.** Hotwire asks WebKit for the mobile page everywhere, so the user agent says `iPad` at every window size (without
  that, WebKit's own choice is the computer's page on every iPad but the mini: `WKWebpagePreferences.h`). `is_native_app()`, `is_ios()` stay as they
  are; what changes with the room is CSS by width. A server that knows "iPad" would be wrong as soon as the window is made narrow.
- The iPhone: portrait only (Jan, 2026-12-04), and no pixel different.

## What changes, one choice each

| Question | Choice | Why | Turned down |
|---|---|---|---|
| **Where the tabs stand** | Mini and 11": at the bottom held upright, at the top on their side. 13": always at the top (Jan, 2026-12-31). By one width of the window, `TabsPlace.topFrom`, the same in every language; a narrower window of any iPad has them at the bottom. iPadOS 17: always at the bottom | [Tab bars](https://developer.apple.com/design/human-interface-guidelines/tab-bars): "near the top of the screen"; [toolbars](https://developer.apple.com/design/human-interface-guidelines/toolbars): both may share the strip. The website's bar on a tablet stands at the top too. At the bottom where not everything fits, because Messages and Notifications with their dots have to stay in sight: that is what people look at | A sidebar (`sidebarAdaptable`): Jan wants no column at the side. Tabs held at the bottom at every width: a stretched phone. The system's own way: Messages and Notifications behind "…", the last tab behind ">" |
| **What is in the top bar** | The phone's: ☰ and the logo left, Search, Messages, Notifications right, the tabs between them. Only this bar, never the website's tablet bar as well | One bar, the same functions at every size | Leaderboards, Events and Marketplace as further tabs: they would vanish when the window gets narrow |
| **The page's name in the bar** | As on the phone while the tabs are at the bottom. With the tabs at the top the middle is theirs, and the heading of a page stays on the screen longer anyway | The middle holds one thing | The name beside Back: it would push the tabs. A row of its own under the tabs, as the system makes it: 54 points of every page, empty most of the time |
| **The menu (☰)** | The phone's: the page moves aside, the menu is 340 pt wide and never more | One menu to learn, and the page beside it stays readable | A popover at ☰: a second look of the same list |
| **Sheets** | The system's page sheet in the middle; from the bottom when narrow | [Sheets](https://developer.apple.com/design/human-interface-guidelines/sheets): page or form sheet on an iPad | Full screen |
| **Share** | A small window at the finger that asked for it | On an iPad the share sheet must be a popover ([UIActivityViewController](https://developer.apple.com/documentation/uikit/uiactivityviewcontroller)), and one without a source ends the app | In the middle of the page, as before: safe, but the arrow points at nothing. It stays the fallback, without an arrow |
| **Search** | The phone's full screen with the field in the bar, and a ✕ of our own | `showsCancelButton` is ignored on an iPad ([Apple](https://developer.apple.com/documentation/uikit/uisearchbar/showscancelbutton)): without the ✕ nobody would get out | A field in the bar of every page: another navigation than the phone's |
| **Keyboard on search** | Comes up at once | Whoever taps Search wants to type | Apple's advice to wait on an iPad without a keyboard: it is about search areas one passes through |
| **Turning, resizing** | Every orientation, every size, live. The page stays and only gets another width: no reload, a form keeps its words | [TN3192](https://developer.apple.com/documentation/technotes/tn3192-migrating-your-app-from-the-deprecated-uirequiresfullscreen-key): `UIRequiresFullScreen` no longer opts out with the iOS 27 SDK; all orientations are asked for | `UIRequiresFullScreen` and `UIRequiresFullScreenIgnoredStartingWithVersion`: the second only matters beside the first, we have neither |
| **The edge under the top bar** | Apple's firm one where the tabs stand at the top: the page is a pale, blurred trace behind it (a word right above the line can still be made out), and a thin line ends the bar (Jan, 2027-01-01) | The page's words ("Puzzle", "When") stood between our buttons and the tabs, readable, like more tabs | The system's soft one, as on the phone. It stays wherever the tabs are at the bottom: nothing but our round buttons stands in the bar there |
| **The list behind ⋯** | Apple's own menu at the button, at every width, as on the iPhone (Jan, 2027-01-01) | The page's list is longer than the room below its button: upright its last lines lay under the tabs, on the side below the edge. Apple's finds its place | The page's list beside the button. An Android tablet and 1.5.0 on an iPad keep it in a wide window |
| **Words for the device** | "This device" in every text of the app, in six languages | One text, right on both | The iPad's name put in by the app: a word changed in a finished sentence. A second text for the iPad: twelve more to keep |
| **Several windows** | One for now | The menu, the look, pushes, purchases and the lock screen card each know one window (`SideMenu.shared`, `Appearance.shared`, ...). Not free, and nobody asked | Two windows: a version of its own |
| **Keyboard shortcuts, pointer, Pencil** | What the system gives: hover on bars and links, ⌘C in fields, Scribble | "Only where free" | A set of our own: later, if people ask |
| **Widgets** | The sizes of the phone. iPadOS draws them large and scales them down ([Widgets](https://developer.apple.com/design/human-interface-guidelines/widgets)) | They read their own size | The extra large one: iPad only, a drawing of its own |
| **Lock screen card** | As built. An iPad shows it on the lock screen, never in an island ([Live Activities](https://developer.apple.com/design/human-interface-guidelines/live-activities)) | Nothing to build **(walk)** | - |

## What the shell needs for it

- **Never a popover without a source.** `SharePopover` is the only place that makes a share sheet and it cannot be made without a place;
  `ios/check-popovers.sh` fails the build when another file makes one, an action sheet or a popover. The rest is safe by kind: alerts, page sheets
  (Hotwire, the Verify page, Safari), the list behind ⋯ (a menu of our own button, which has its place), WebKit's own file and photo picker, the system's sign-in,
  purchase, "manage subscription" and rating windows (each gets our window or scene).
- **The bars' room** (`GlassTabBar`, `TabBarContrast`): nothing is kept free at the bottom while the tabs stand at the top (`TabsPlace`).
- **The strip at the top**: ☰ and the logo left, the five tabs in the middle (about 415 points in English, 465 in German), Search, Messages
  and Notifications right. What does not fit the system puts behind "…" (our buttons, their dots with them) and ">" (the last tab). So
  under `TabsPlace.topFrom` the tabs stand at the bottom; the screen in front stays, only the bar moves. The width is the one from which all
  fits in the longest of the six languages, with both badges and with a guest's "Sign in", never under 840 (an upright 11" is up to 834 wide). Measured
  2026-12-31 on iPadOS 26, in steps of 8: en 808, cs 800, de 856, es 856, fr 912, ja 864 - so 912.
  Not by the language: the same iPad would look different to two people, and a new word would move the tabs. `IPadTests` looks
  at every language at that width on the 13" and fails when a word gets too long.
- **No row under the tabs**: the page's name and Hotwire's title step aside while the tabs are at the top (`BarMiddlePlace`).
- **The menu while the window changes**: it takes its new width where it is, open or closed, and a finger lets go of it.
- **The window's three dots** lay over the menu's heading: the menu starts below them (iPadOS 26, `cornerAdaptation`).
- **The firm edge** (`GlassTopBar.settleEdge`, iPadOS 26 and newer; an older one has a solid bar): `topEdgeEffect.style = .hard` on the web view's
  scroll view. One web view serves a whole stack and the tabs move with the window, so every screen says it again, and takes it back.
- **The list behind ⋯ in a wide window**: the page decides who draws it, by the width of the window (under 576 px: the app). The iPad's app says
  one word more in its user agent, the bridge component `action-list-wide`, a name without a message (`WideActionListCapability`), and the page
  then gives it every list. Not by "this is an iPad": 1.5.0 in an iPad's window and Android tablets do not say the word and stay as they are, and either half can go
  out first. Lists a menu cannot show (a field, faces) stay the page's own.
- **The menu goes when the window gets another size** (`ActionListButton.windowChanged`): the page lays itself out anew and the button is
  somewhere else. The page hears "nothing chosen", so its button works again at once.
- **Back's picture**: Hotwire shows a picture of the page while it loads again. One of another width is taken away before, else a narrow page
  flashes in a wide window.
- **What every build is checked for** (`ios/check-devices.sh`): app and widget say iPhone and iPad, all four orientations, a launch screen, no
  `UIRequiresFullScreen`. On an upload also: **no iPad before 1.6.0**, so a repair of 1.5.0 never goes through the one-way door by accident. The
  price: once this is on `main`, nothing from `main` gets to TestFlight until the version there is 1.6.0, and a repair of 1.5.x is built from its own
  commit.
- **The strip at the top dims with the page** (`TopStrip.swift`): on an iPad WebKit gives it a colour only until a finger touches the page, so the
  page tells the app and the app paints it (native-chrome.md "The strips and the dim"). A script's click hides the fault: always look with a finger.
- **The clock goes by that strip** (`RootController.fitClock`, 2027-01-02): black or white, whichever is easier to read on the colour the page said.
  The app used to leave it to the system, which chose black above an open photo on a mini on its side, and white held upright. Without a
  colour of the page's it is the system's as before.
- Not touched: push, quick actions, links from other apps, the scanner (the page's own camera), the icon (one picture of 1024 for all), crash
  reports (Sentry sends the model, so "iPad" is there; the size of the window is added as `app.window` = `narrow` / `wide`).

## The website at iPad width

Walked on 2026-12-31 in Chrome with the app's user agent, about 30 pages at 744 and 1180 points (some at 1376), signed in and as a guest: nothing
is wider than the window, and pages take the layout the website has for tablets (two columns of puzzles from 744, forms at a readable width,
windows, the filters and a result's detail in the middle). Repaired apart from this, on the branch `ipad-pages`: the guests' welcome sentence, the buttons of "Sign in to continue",
and the strip behind the bar under a sheet that is narrower than the window.

Changes of the look, **not made, for Jan**:
- Sign in and Create an account at 744 points: the form stands at the left with an empty third beside it. Better in the middle.
- Two wide buttons: "Add a time" on a puzzle's page at 744 (515 points), "Competition result" in the form of a result (712 at 744, 663 at 1180).
- The small print under the MSP Rating runs over the whole page (about 165 letters a line at 1180). The website has the same.

## Walked

On 2027-01-01 with iPadOS 27.2 on simulators, in English, test data: mini and 13" both ways up, light and dark, signed in and as a guest; the 11" Air
signed out both ways up. With letters at 165 and 200 % the mini and the Air upright: a puzzle's times and forecast, Records, Notifications.

- Repaired on the website: a page left while it was still loading could come up as another page (#2549), and with large letters medals, lines and the forecast's bubble were cut, because **an iPad enlarges only line heights
  without a unit** (native-chrome.md "Large letters"): look at an iPad, Chrome and the iPhone do not show it.
- **Back after turning**: no flash of the old page; the page is empty for 0.3 to 0.4 s, because the picture of the other width is taken away.
- Notifications open where they were left, as on the phone. In a second walk of the same page the picture "top" is not its top.

A second walk the same day, with the firm edge, Apple's menu for ⋯ and the website's repairs, on the mini, in English, both ways up: the tabs, pages and scrolled
pages, the menu, the filters and the ⋯ list (also in the bar that stays and closed by a turn) in the light and the dark look; in the light one also
Share, Search, a half-filled form turned, the strips under the dim, opened by a finger, and ⋯ and the stopwatch at 165 and 200 %, the stopwatch in German too.

- **The puzzle page's own small bar** (`.compact-bar`) on an upright mini: the page shows sharply between the clock and that bar, where the iPhone has a plain
  strip. The same cause as under "The strips and the dim": the bar comes after the first touch, and WebKit looks no more. Tried with a script: told the bar's
  colour (solid, `rgb(…)`), the app closes the strip. The website has to say it (#2626); the app needs no change.
- **The simulator can stay light** although `simctl ui … appearance` says dark: look at Apple's Settings on it first, a restart of the simulator helps.

A third walk in the night to 2027-01-02, with the website's half (#2619): the mini in German (light; a shorter round dark) with sign-in and Search in
English too, and the 13" in English and German, light and dark, both ways up, with the stopwatch at 165 and 200 %. Nothing to repair in the app.

- **A fresh start of the app hides the fault of the strip**: WebKit looks at the page's upper edge until a finger has touched *any* page, so the first
  page after a start is right where people see rows above a header that stays. Look at the second page. `IPadWalkTests` goes from page to page in one
  start for this reason (and because every start is heavy for the Mac). Found this way: the player's header, which the page did not report (#2626).
- With the tabs at the top the firm edge leaves only a faint trace there; it is strong where the tabs are at the bottom (an upright mini).

Still open: everything marked **by hand** below, the strip of #2626 in the app, iPadOS 26 and 17, VoiceOver.

## To walk

`ios/ci/ipad_walk.sh` does the first part in one go (its head says how): it starts the site with test data, builds, and lets
`IPadWalkTests` open the pages both ways up on the mini and the 13", tap, turn and take a picture of each. Looking at the pictures, and
what is marked **by hand**, is left to a person.

On an iPad with iPadOS 26 and with 27, in the light and the dark look, English and German. Sizes: mini upright (744, the tightest) and on its side,
13" both ways, a window of half and of a third of the screen, dragged slowly from wide to narrow and back.

1. The bars (at the bottom on an upright mini, else at the top), with the dots of Messages and Notifications and the player's picture. At the top the tabs are words only: is "Add"
   still found?
2. **By hand.** Tabs between top and bottom while the window is dragged, on Home, a puzzle and a half-filled result: the words stay, nothing loads again, no
   empty strip where the bar was
3. The menu open while the window is turned and dragged; its heading below the three dots; the page beside it
4. Share a result, a puzzle and a picture: the small window at the finger, from a button of the top bar too (the app knows touches of the page
   only, there it may point at an older one); turn the iPad while it is open. Long press on a link and on a photo
5. Search: open, type, ✕, with a keyboard attached and without. The barcode scanner upright and on the side
6. **By hand.** A photo for a result from the camera, the library and Files. Sign in with Apple, Google, Microsoft and Facebook
7. The strips above and below while a window is open, opened **by a finger**. The membership page, the purchase window (sandbox), Manage subscription. The filters, a question, the ⋯ list, a photo full size
   The firm edge: scrolled pages, its line under the dim of a window, the tabs moving between top and bottom
   Apple's menu for ⋯: in a row, in a page's title and in the bar that stays; at the lower edge; at 165 and 200 %; the iPad turned while it is
   open. **By hand:** with a keyboard (Enter on ⋯, arrows, Return, Escape, and the focus is at ⋯ again) - a menu of Apple's own apps does not take the
   test tool's keys on a simulator either
8. Back after the window got another width: no flash of the old page
9. **By hand.** A push and its tap, a quick action on the icon, a link from Mail, the widgets on the home and the lock screen, the running stopwatch's card
10. A page of an online event (personal link, camera): only looked at, those pages stay as they are until 28 February 2027

## What the store needs

- **Pictures**: at least one for the 13" iPad
  ([sizes](https://developer.apple.com/help/app-store-connect/reference/app-information/screenshot-specifications/)). Five are prepared in the
  scripts, none is taken: `tools/store-assets/README.md` "The iPad's five". They need the walk done, a release build and the hero account signed in on
  the iPad's simulator.
- **Apple's next one** (the same page): from April 2027 an app built with the iOS 27.1 SDK or later needs pictures for the iPhone Duo too.
- **Texts**: the descriptions name no device. "What's new" of 1.6.0 has to tell about the iPad (1.5.0's says "your iPhone").
- **Website, once the iPad is out**: "the MySpeedPuzzling app for iPhone and Android" in the notification settings (`messages.en.yml`, six
  languages), the privacy page's "the iPhone app". An iPad's Safari says it is a Mac, so `ClientDevice` offers it no app.
