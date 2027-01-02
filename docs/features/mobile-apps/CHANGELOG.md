# Mobile apps - changelog

What changed **in the apps themselves** (`ios/`, `android/`), newest version first. Website changes reach the apps with the
normal deploy and do not belong here. How to release and how numbers work: [releasing.md](releasing.md) "Versions and
changelog".

One entry per change, in the same pull request, marked *(iOS)*, *(Android)* or *(both)*. The newest heading is the version
both apps are built with (`AppVersionTest` compares it with `ios/project.yml` and `android/app/build.gradle.kts`).

## Planned versions

What goes into which coming version, so every change to `ios/` or `android/` knows where it lands (Jan, 2026-12-19). A pull
request moves its item from here to the version's lines below when it merges; a new idea for the apps gets its line here first.

- **1.6.0 (the next one; Jan, 2026-12-30):** the running stopwatch and the competition one is in on the lock screen and in the Dynamic
  Island, start by voice or button, a switch for each *(both)* - [lock-screen.md](lock-screen.md)
- **To try, only if it is clean:** no bar with arrows and a tick over the keyboard for a search field alone *(iOS)*: it covers what stands
  there and takes its colour. `MspWebView` could leave it out (`inputAccessoryView`), but has to know the field before the keyboard comes,
  else the bar flashes; it stays in forms and for number pads, which close in no other way. Pictures to Jan first
- **To try first, then decided:** a window opens and the whole screen gets dark as one piece, the app's own bars too, in place of page and
  bars one after the other *(both)* (`onepiece`, Jan's pick)
- **Later:** a scanner that reads several codes in a row inside the apps; "Add" comes up from the bottom, over the page *(both)*

## 1.6.0 - planned for January 2027, both stores

Opened on 2027-01-01, the day 1.5.0 was out in both stores. What is meant to go in: "Planned versions" above.

- The app for the iPad: the whole screen, both ways up, a window of any size; the five tabs at the top where there is room for them,
  else at the bottom. The strip behind the top bar dims with the page under a sheet, and the share window opens at the finger and stays
  there. Beside tabs at the top the page is only a pale, blurred trace behind the bar, and the lists behind ⋯ are Apple's own menu at every width.
  Once released it can never be taken back *(iOS)* - [ipad.md](ipad.md)
- The app's own words say "this device" instead of "your iPhone" (a page that keeps stopping) *(iOS)* and, in Spanish, instead of "your phone"
  (no answer from the network) *(both)* - [ipad.md](ipad.md)
- On Android: the card as a quiet ongoing notification with a running clock, on Android 16 a Live Update with the clock in
  the status bar; back after a restart of the phone; "Start stopwatch" in the quick settings, and the icon's quick action "Start the
  stopwatch" really starts it *(Android)* - [lock-screen.md](lock-screen.md) "As built on Android"
- On iPhone *(iOS)*: the card on the lock screen, in the Dynamic Island, in StandBy, on a paired Apple
  Watch and in CarPlay; its clock runs by itself, a tap opens the page, "Continue" goes on from that moment
- "Start stopwatch" for Siri, Spotlight, the Action button and Shortcuts, from iOS 18 also in Control Center *(iOS)* -
  [lock-screen.md](lock-screen.md) "As built on the iPhone"
- The bundled path configuration knows the file of "Add to my calendar": it opens in the phone's browser, which hands it to the
  calendar. A copy of the server's, which reaches every installed version *(both)* - [event-calendar.md](../event-calendar.md)
- The QR code of a stopwatch for several people opens in the app, tab Add. Android needs this version (its list of links is part
  of the app); on the iPhone every installed version does it once the website is out *(both)* -
  [links-and-quick-actions.md](links-and-quick-actions.md)
- The website's words: "Add a solve" instead of "Add a time" (a relaxed solve has no time) on the icon's quick action and the quick-add
  widget, in six languages; where the name is too long for a small place, the verb alone *(both)* - [widget.md](widget.md)
- The small "Community today" widget says "500 pieces" beside the fastest time again; in 1.5.0 it showed the name of the text
  (`widget.fastest_piec…`) in every language. `IosWidgetTextsTest` now looks at every text of the widgets *(iOS)* - [widget.md](widget.md)
- The ✕ of a sheet and of a page over the whole screen asks before something is lost, as Back does, and so does pulling a sheet
  down; until now it closed the page at once *(iOS)* - [native-chrome.md](native-chrome.md) "Back over unsaved text"
- The bundled path configuration knows puzzle chess: it opens over the whole screen. A copy of the server's, which reaches every
  installed version; the page is still for admins only. Not on the iPhone: its ✕ would leave a running game without stopping the
  clocks *(Android)* - [puzzle-chess.md](../puzzle-chess.md) "The apps' whole screen"
- The bundled path configuration knows the windows of a pair or team that one person registered without an account
  (`/en/registration/…/team/…`): their address carries the secret of the personal link, so a long press offers no sharing. A copy of
  the server's, which reaches every installed version *(both)* -
  [registration.md](../competitions-management/registration.md) "One person registers the whole pair or team"
- The bundled path configuration no longer takes an add form opened for an event, a team, a box or a collection for the blank one: in the
  tab Add it opened empty. A copy of the server's, which reaches every installed version *(Android)* -
  [native-chrome.md](native-chrome.md) "The add flow"
- The bundled path configuration knows the form of a solve on a puzzle only the player sees: pulling down does not load it again, so
  nothing typed is lost. A copy of the server's, which reaches every installed version *(both)* -
  [unlisted-puzzles.md](../data-import/unlisted-puzzles.md) "A solve by hand"
- Back, or a tap on Me, after the app was away for long: the page below loads at once. When iOS had ended the tab's page meanwhile, it
  stood as a picture for a second and a half first *(iOS)* - [native-chrome.md](native-chrome.md) "Back after a deploy"
- A page our server is slow with says "This page didn't load" with Try again and Contact support, and is not loaded again by itself;
  1.5.0 and older show "Something went wrong" there *(both)* - [native-chrome.md](native-chrome.md) "The reason on the error screen"
- The report about a screen without a page says "request ended" instead of "request finished": it also meant a request that failed
  *(Android)* - [crash-reporting.md](crash-reporting.md) "Stuck screen watchdog"
- A page learns from the app whether a screen reader is on, before its first script and when it changes; nothing looks different yet
  *(Android)* - [native-chrome.md](native-chrome.md) "A screen reader is on"
- The clock and the battery can be read above a photo at full size on an iPad mini on its side; they were black on black *(iOS)* -
  [ipad.md](ipad.md) "What the shell needs for it"

## 1.5.0 - public 2026-12-31 on Google Play (build 2310), 2027-01-01 on the App Store (build 1936)

Opened on 2026-12-29 as 1.4.1, the day 1.4.0 came out; 1.5.0 since the phones' own lists joined.

- The lists behind ⋯ and the order of a list as each phone shows them: Apple's own menu at the button, Google's sheet from the
  bottom over the whole screen *(both)* - [action-lists.md](../../design-system/action-lists.md) "In the apps"
- Sheets from the bottom stand on the raised colour in the dark look, so their edge is seen *(Android)* - the same page
- A page still loading when the look changes changes too: the ground, the logo and the words of the loading screen and the buttons
  of the bar stayed in the old look until the page was there *(Android)* - [dark-mode.md](dark-mode.md)
- The normal icon again instead of the Santa hat *(both)*
- A dark icon for people whose home screen shows dark icons (iOS 18+; Customize, "Dark", which only the person can
  choose). Android has no dark icon of an app's own, only the one-colour one we have *(iOS)* - [dark-mode.md](dark-mode.md) "As built on the iPhone"
- App Store keywords: "organizer", "diary" (en), "zeiten", "tagebuch" (de), "journal" (fr) for words that brought nothing *(iOS)* -
  [D-store-marketing.md](research/D-store-marketing.md) §13
- Never a comma between the thousands in what the apps write themselves, as on the site: the widgets print "18380", from 100000 on
  "610 000" (`PlainNumber.swift`, `PlainNumber.kt`). The store texts too: "49000", "610 000+"; the store pictures get it when they are
  made anew *(both)* - [updating-listings.md](store/updating-listings.md)
- The website's words: "Add a time" on the icon's quick action and the quick-add widget (en; de "Zeit hinzufügen", es "Añadir un
  tiempo"), and "People you follow" instead of "Puzzlers you follow" for that widget and Android's notification channel, in six
  languages *(both)* - [widget.md](widget.md)
- The page beside the open menu is easier to tell from the menu: in the light it is dimmed 45 % instead of 30 %, in the dark 50 %, with a
  fine light line along its round side, and the menu's own ground is lighter there, behind the clock too (`#1c243a`). The site sends
  that ground only to this version and newer ones *(both)* - [side-menu.md](side-menu.md)
- Every page wears the look at once after Light / Dark was chosen or the phone changed by itself: Back no longer shows a page in
  the old look until it has loaded, a tab no longer flashes in it, and an app that was in the background while the phone turned
  turns too when it comes back; it stayed in the old look until the next page *(iOS)* - [dark-mode.md](dark-mode.md) "As built on the iPhone"
- The page a form leads to stays in the web view instead of going through the app as text, so saving into a very long
  collection no longer fills the app's memory and ends it (Sentry ANDROID-10). The website does the same for every installed
  version since 2026-12-29 *(Android)* - [native-chrome.md](native-chrome.md) "The answer stays in the page"
- The clock of a time field is readable in the dark: its face stayed light under light numbers in 1.4.0 (build 2158). The
  windows of a date and of a time stand on the same ground as Android's other ones *(Android)* - [dark-mode.md](dark-mode.md)
  "Android's own windows"
- The bundled path configuration knows the page a form leads to: Back after "Don't show this result yet" and after adding a
  puzzle to a collection no longer shows the sent form. A copy of the server's, which already reaches every installed version
  *(both)* - [native-chrome.md](native-chrome.md) "Back after a form that leads on"
- The bundled path configuration knows the two pages of confirming the e-mail address: pulling down does not load them again over
  a code or an address being typed. A copy of the server's, which already reaches every installed version *(both)* -
  [email-confirmation.md](../email-confirmation.md)
- The bundled path configuration knows the page that puts an account's old e-mail address back (`/undo-email-change/…`): its
  address carries a secret, so a long press offers no sharing. A copy of the server's as well *(both)* -
  [email-change-notice.md](../auth-hardening/email-change-notice.md)
- The bundled path configuration knows the window "The same puzzle twice" after a scanned barcode: it opens as a sheet. A copy of the
  server's as well *(both)* - [puzzles-needing-improvement.md](../puzzles-needing-improvement.md) "Is it the same puzzle?"
- The windows of a choice list, a date and a time in the light look: the chosen dot in our coral instead of Android's green, and
  the buttons "Clear", "Cancel" and "Set" in the darker coral of the website's words *(Android)* - [dark-mode.md](dark-mode.md)
  "Android's own windows"

- The bundled path configuration knows the form of "Only a puzzle": pulling down does not reload it and lose what was typed. A copy of the
  server's, which reaches every installed version *(both)*
- The bundled path configuration knows the window "Add a teammate" of a registration without an account (`/en/registration/…/teammate/…`): its
  address carries the secret of the personal link, so a long press offers no sharing. A copy of the server's as well *(both)* -
  [registration.md](../competitions-management/registration.md) "Own questions"
- The dark look's main colour is purple, as on the website: the chosen tab, the round Add, buttons, "Cancel", the initials. Unread
  counts and "Delete" stay red, the light look stays coral, and so do the widgets and the app's icon. The page and the bars turn
  together: an older app keeps the coral dark look in both *(both)* - [dark-mode.md](dark-mode.md) "The main colour is purple in the dark"
- In the dark, words without a ground (the buttons of a date's and a time's window, "Contact support" on the error screen), the
  cursor in the search field and the tick in a list behind ⋯ have their own light colour, not the one of the filled buttons *(Android)* - [dark-mode.md](dark-mode.md)
- In the dark, the chosen day in the iPhone's own calendar can be read: white on a purple of its own (`AccentColor`), and the round
  initial on "Me" changes colour together with the bar when the phone's look changes *(iOS)* - [dark-mode.md](dark-mode.md)
- The bundled path configuration knows the page "Suggest a change" of a box: pulling down does not reload it and lose what was
  typed, as on the same page of a puzzle. A copy of the server's, which reaches every installed version *(both)*
- The bundled path configuration knows "Your registration" of an event: pulling down does not reload it and lose what was typed. A
  copy of the server's as well *(both)* - [registration.md](../competitions-management/registration.md) "Own questions"
- The bundled path configuration knows the pages where an organiser writes a question of their own for the registration: pulling
  down does not reload them and lose what was typed *(both)*
- "Your registration" in the registration e-mails opens in the app, on the Home tab, in all six languages. Android needs this version
  (its list of links is part of the app); on the iPhone every installed version does it once the website is out *(both)* -
  [links-and-quick-actions.md](links-and-quick-actions.md)
- The bundled path configuration knows that the editor of a display stays light, as the other pages of the displays do: the bars
  around it are light too. A copy of the server's, which reaches every installed version *(both)* - [dark-mode.md](dark-mode.md)
- The bundled path configuration knows the page "Use at another event" of a display: light, as the other pages of the displays. A copy
  of the server's, which reaches every installed version *(both)*
- A dark page no longer turns white when its word on the look comes late or gets lost (a slow line, a page that changes its address
  right after loading): after 1.5 s without it the app looks into the page instead of taking it for a light one *(both)* -
  [dark-mode.md](dark-mode.md) "A page that says nothing is asked"
- Links to a player's Results and to a box with several puzzles open in the app, in all six languages. Android needs this version (its
  list of links is part of the app); on the iPhone every installed version does it once the website is out *(both)* -
  [links-and-quick-actions.md](links-and-quick-actions.md)
- A tap on the top bar or the clock while a card is open no longer scrolls the page behind it: the place in the list was lost *(iOS)* -
  [native-chrome.md](native-chrome.md) "Back closes what is open"
- "Puzzle database" instead of "Puzzle catalogue" for the notification channel, in six languages, as the website calls the place. Its id
  stays, so everybody keeps their own settings of the channel *(Android)* - [push-notifications.md](push-notifications.md)
- French says "vous" in the last texts that still said "tu": the widgets and the messages of a purchase that failed *(both)*

## 1.4.0 - public 2026-12-29 in both stores: App Store build 1842, Google Play build 2158

1.3.1 was a version for testers only (iPhone build 1755, Android 2012, both from `2b6572d257`, 2026-12-27): everything below
that merged up to that day was in it. The stores go from 1.3.0 to this one (Jan, 2026-12-27).

New for players: the page's name in the top bar, a number on the iPhone's icon, the referral program, the iPhone's tab bar in coral with more glass, and a fuller "Puzzlers I follow"
widget on Android. The lines about the bundled path configuration are copies of the server's, which already reaches every
installed version.

- The page's name in the top bar once its heading has gone under the bar, on every page that has a visible heading; the first
  page of a tab keeps the logo. It replaces "no title in the bar" of 2 December *(both)* - [native-chrome.md](native-chrome.md)
  "The page's name in the bar"
- A number on the app's icon: unread messages and news about you, the two counts of the top bar. It changes with every push
  message and whenever the app hears new counts, and goes when you log out *(iOS)* -
  [push-notifications.md](push-notifications.md) "The number on the iPhone's icon"
- The referral program in the apps: "Know someone who sent you here?" on the paywall, the Referral Program page and its menu
  item, the supporters on the own profile. The pages come from the server and appear from the test version 1.3.1 on
  (`PlatformDetector::REFERRAL_PROGRAM_APP_VERSION`); the Notes for
  Review describe it (`ios/fastlane/metadata/review_information/notes.txt`) *(both)* -
  [referral-program.md](../referral-program.md) "In the apps"
- The colours the apps draw themselves (bars, badges, error screens) are kept in one place per app, the groundwork for the
  dark theme: `Palette.swift` and `res/values/palette.xml`. Nothing looks different *(both)*
- The whole app lies on one card that can be moved aside, the groundwork for the new menu. Nothing looks different *(iOS)* -
  [native-chrome.md](native-chrome.md) "The card"
- A window inside a sheet, like the terms over the sign-up form: its text scrolls, a pull no longer closes the sheet, and Back
  closes the window first, so what was typed stays *(Android)* - [rc-fixes.md](rc-fixes.md) "A window inside a sheet"
- A question before something is removed or left has its own word on the button ("Remove", "Leave") instead of "OK", as on the
  iPhone, and both words are easier to read *(Android)* - [native-chrome.md](native-chrome.md) "The verb on Android's questions"
- "Delete - never happened!" on the page to edit a result asks with a red "Delete" instead of "OK", as every other question
  does: its button stands outside the form *(iOS)*
- The questions for the camera and the microphone name what online competitions use today: the camera for the live video
  of a solve and on the Stage, the microphone in the Lounge, on the Stage and in the microphone test. Both still named the live studio, which is
  retired; six languages, and the Notes for Review say the same (`ios/fastlane/metadata/review_information/notes.txt`).
  Before the Canadian online event's tests on 24 Feb *(iOS)* - [venue-parts.md](../online-competitions/venue-parts.md)
- The player's picture on the Me tab keeps its proportions: a wide or a tall one was pressed into a square, now it fills the
  circle from its middle as in the top bar *(iOS)*
- The tab bar in our coral instead of grey, with more glass: the selected tab lies on pale coral with a thin soft line; the
  picture on Me ends on the same line as the other icons and has a coral ring when selected. Whoever has Increase Contrast
  or Reduce Transparency on keeps the strong border and the whiter bar of 1.1.0; iOS 26 and newer *(iOS)* -
  [native-chrome.md](native-chrome.md) "Tab bar look"
- The "Puzzlers I follow" widget fills its height: as many results as fit, up to five, sharing the room; before, a tall one
  stayed empty under four rows and a low one cut the second row off *(Android)* - [widget.md](widget.md) "Personal widget"
- The app no longer ends when memory runs out while its own error reporting looks at one of Hotwire's log lines (Sentry
  ANDROID-Q) *(Android)* - [crash-reporting.md](crash-reporting.md) "Noise"
- Error reports without the noise: a page that does not load is reported after 30 s, not 15, as on the iPhone; a page Android
  ended while the app was away is no longer reported as ended in front of the player *(Android)*; no more app hang
  reports, nearly all of them an idle app *(iOS)*; one problem is one issue in Sentry, whatever the page or language
  *(both)* - [crash-reporting.md](crash-reporting.md) "Alerts", "Noise"
- "Screen lost its page" says how Hotwire held the screen as it appeared (`screen.hold`), to find the cause; what the player
  sees does not change *(iOS)* - [crash-reporting.md](crash-reporting.md)
- Opened again after Android had ended it in the background, the app loads the page in front first and the other tabs one by one after
  it, not all five at once *(Android)* - [native-chrome.md](native-chrome.md) "Tab preload"
- The "My puzzling" widget's Czech label for two to four puzzles is "složená puzzle", as on the iPhone *(Android)*
- The dark look of the app itself: both bars, sheets, the start picture, the loading logo and the error screen follow the page in
  front (Automatic, Light or Dark). The website decides who gets it (`DARK_MODE`) *(iOS)* -
  [dark-mode.md](dark-mode.md) "As built on the iPhone"
- The dark look of the app itself: both bars, sheets, dialogs, the start picture and the loading logo follow the page in front
  (Automatic, Light or Dark). The website decides who gets it (`DARK_MODE`) *(Android)* -
  [dark-mode.md](dark-mode.md) "As built on Android"
- In the dark look the phone's own calendar, "Set date and time" and the menu of a long press can be read: their words were nearly
  black on dark blue *(Android)* - [dark-mode.md](dark-mode.md) "As built on Android"
- The bundled path configuration says which addresses stay light in the dark look (`look: light`): online events, the Results
  desk, the participants sheet, the Puzzled story, printed sheets and the organisers' guide. Nothing reads it yet, and the dark look is closed on the website *(both)* -
  [dark-mode.md](../dark-mode.md) "What the apps are told"
- The bundled path configuration knows the Broadcast's director page - no pull to refresh while it is on air. Hosts run it
  on a computer; the server's rules bring it to every installed version already *(both)* -
  [venue-parts.md](../online-competitions/venue-parts.md) §3 "As built: B"
- The bundled path configuration knows the Broadcast's program page for OBS (`/program/…`): its address carries a secret, so
  no link menu. OBS opens it, not the apps; the server's rules bring it to every installed version already *(both)* -
  [venue-parts.md](../online-competitions/venue-parts.md) §3 "As built: B"
- The bundled path configuration knows a commentator seat's page (`/broadcast-seat/…` and a host's own seat): opened in
  the system browser, a link's address carries a secret, so no link menu; the server's rules bring it to every installed
  version already *(both)* - [venue-parts.md](../online-competitions/venue-parts.md) §3 "As built: B" B3
- The bundled path configuration knows the address of a puzzler's pairs and teams on
  the personal link. The server's rules bring it to every installed version; no page looks different *(both)* -
  [venue-parts.md](../online-competitions/venue-parts.md) §9
- The bundled path configuration knows the address of a puzzler's earlier rounds on the
  personal link. The page reads it itself, nobody opens it, so an installed version with the older copy does nothing
  different; the server's rules bring it anyway *(both)* - [README.md](../online-competitions/README.md) §5.4 "After a round"
- The bundled path configuration knows the pages of a solve recorded
  in advance - no pull to refresh while the camera films, on the typed name and on the host's check; never a kept copy of
  the recording page. No pull to refresh on "Online timing for all dates" either (§10). The server's rules bring both to
  every installed version already *(both)* - [venue-parts.md](../online-competitions/venue-parts.md) §7
- The bundled path configuration knows the address of "Same box", the third tab of
  "Suggest changes". It loads inside that sheet, nobody opens it, so an installed version with the older copy does nothing
  different; the server's rules bring it anyway *(both)* - [README.md](../multi-box/README.md)
- The bundled path configuration knows the page asking for the two-factor code after
  signing in - no pull to refresh. The server's rules bring it to every installed version already
  *(both)* - [two-factor.md](../auth-hardening/two-factor.md)
- The bundled path configuration knows "Choose your rounds" of an event's
  registration - no pull to refresh over ticked rounds. The server's rules bring it to every installed version *(both)* -
  [registration.md](../competitions-management/registration.md) "Per round"
- The bundled path configuration knows the form and the personal link of a registration
  without an account - no pull to refresh over what was typed. The server's rules bring it to every installed version *(both)* -
  [registration.md](../competitions-management/registration.md) "Without an account"
- The bundled path configuration knows "Who can see my profile" and reserving a listing in all six languages, not only in
  English - no pull to refresh over what is typed there. The server's rules bring it to every installed version *(both)* -
  [private-profile-allow-list.md](../private-profile-allow-list.md)
- The menu under the page: the ☰ on the left of a tab's first page, or a finger moving right, slides the whole app aside.
  On Android the ☰ opens it, a finger to the left and Back close it. The website decides who gets it (`SIDE_MENU_IOS`,
  `SIDE_MENU_ANDROID`) *(both)* -
  [native-chrome.md](native-chrome.md) "The menu under the card"
- System Back on the first page of Puzzles, Add, Community or Me goes to Home, and from Home out of the app. Until now it left the
  app from every tab. An open window, unsaved words and a pushed page still come first *(Android)* -
  [rc-fixes.md](rc-fixes.md) "Android: Back goes to Home first"
- The bundled path configuration knows sharing a collection, a league's settings, rating a transaction and a hidden result
  (its form and its new time) - no pull to refresh over what is typed there. The server's rules bring it to every installed
  version *(both)*
- The Spanish tab is called "Puzzles" instead of "Puzles", the spelling of the whole site; the iPhone's questions for the
  camera and the photos say it too *(both)*

## 1.3.0 - public 2026-12-19 on Google Play (build 1693), 2026-12-20 on the App Store (build 1587)

Merged after the 1.2.1 builds were made (both from `1b8918df0`, 2026-12-17 23:38 Prague). Opened as 1.2.2; 1.3.0 since the
iPhone gets a new widget (a new native feature = the middle number). Most lines are copies of the server's path
configuration, which already reaches every installed version.

- The iPhone gets the widget "Puzzlers you follow" (Android has it since 1.1.0): the newest times of the puzzlers the player
  follows - small 1, medium 2, large 5, the lock screen 1 - from the same answer as My puzzling; a tap opens Home's feed of
  the followed puzzlers *(iOS)* - [widget.md](widget.md) "Puzzlers I follow on iOS"
- A tap on "Puzzlers I follow" opens Home itself on its Following chip, without a second Home and a Back over it: a rule of
  the path configuration, so installed versions get it from the server *(both)* - [widget.md](widget.md) "Puzzlers I follow on iOS"
- The hosts' Stage page of an online event ("/online-competitions/…/stage") does not reload when pulled down (on air, a
  camera, a slide deck), and the bundled path configuration knows the address of the stage on the personal link. The
  server's rules bring both to every installed version; the copy inside the app is in this one *(both)* -
  [venue-parts.md](../online-competitions/venue-parts.md) §3
- The bundled path configuration knows the address of an online event's giveaways on the personal link (the winner's card).
  No page looks different *(both)* - [venue-parts.md](../online-competitions/venue-parts.md) §6
- The Notifications bell in the top bar shows a small coral dot without a number when the only new things are times of
  the puzzlers you follow (the website's bell has it since 2026-12-17); news about you still shows the number *(both)* -
  [native-chrome.md](native-chrome.md) "Top bar"
- The bundled path configuration knows the address of the community's "Puzzled 2026" share picture (what a guest and a
  player without a puzzle of the year share), so it downloads like a player's own card. No page looks different *(both)* -
  [puzzled-2026.md](../puzzled-2026.md) "The community's card"
- Android opens https://myspeedpuzzling.com/app/home in the app, on the Home tab (the App Store's in-app event "Puzzled 2026"
  links there; iPhone takes it from the server's apple-app-site-association, every installed version). The bundled path
  configuration names its tab *(both)* - [puzzled-2026.md](../puzzled-2026.md) "Who gets a story"
- The online venue's "Send your time" page ("/play/…/send-your-time") does not reload when pulled down, so a typed time and
  note stay. The server's rules bring it to every installed version; the copy inside the app is in this one *(both)* -
  [venue-parts.md](../online-competitions/venue-parts.md) §5
- The online venue's check-in page ("/play/…") does not reload when pulled down, so a typed passcode and name stay. The server's
  rules bring it to every installed version; the copy inside the app is in this one *(both)* -
  [venue.md](../online-competitions/venue.md)
- The bundled path configuration knows the addresses of an online event day's lounge (its voices and its chat). No page
  looks different *(both)* - [venue-parts.md](../online-competitions/venue-parts.md) §4
- The bundled path configuration knows the addresses of "Add my result to my profile" and of a person's card on an online
  round's compete page. No page looks different *(both)* - [venue-parts.md](../online-competitions/venue-parts.md) §1
- The bundled path configuration knows the address of an online round's messages between puzzlers and hosts. No page looks
  different *(both)* - [venue-parts.md](../online-competitions/venue-parts.md) §2
- The bundled path configuration knows the address of an online round's time-lapse video ("Your time-lapse is ready" on the
  compete page). No page looks different *(both)* - [venue.md](../online-competitions/venue.md) §5
- The bundled path configuration knows the address of an online round's live results. No page looks different *(both)* -
  [venue-parts.md](../online-competitions/venue-parts.md) §2
- The bundled path configuration knows the address the names on an online round's cameras come from. No page looks different
  *(both)* - [venue.md](../online-competitions/venue.md) §2.7
- Adding puzzles to a collection somebody shared with the player does not reload when pulled down. The server's rules bring it
  to every installed version; the copy inside the app is in this one *(both)* -
  [types-and-look.md](../collections/types-and-look.md)
- The look at a list of points before it is added to a ranking does not reload when pulled down. The server's rules bring it to every
  installed version; the copy inside the app is in this one *(both)* - [ranking.md](../leagues/ranking.md)
- The page where a team says which organization a collection belongs to does not reload when pulled down. The server's rules
  bring it to every installed version; the copy inside the app is in this one *(both)* -
  [organization-collections.md](../collections/organization-collections.md)

## 1.2.1 - sent 2026-12-18: App Store build 1493, Google Play build 1595 (both in review, released automatically when approved)

Both apps go out with it together (Jan, 2026-12-17). The iPhone skips 1.2.0: it gets the *(both)* lines of 1.2.0 with this
version, next to the lines here.

- The app icon keeps the Santa hat until Jan says otherwise. On Android it was only in build 1577, now it is in main like on the
  iPhone *(Android)* - [tools/store-assets/README.md](../../../tools/store-assets/README.md) "The Santa hat"
- Back asks "Leave without saving?" when something typed on Edit profile is not saved yet: the bar's Back, the swipe from
  the edge and Android's system Back *(both)* - [native-chrome.md](native-chrome.md) "Back over unsaved text"
- Coming back to the app after iOS ended its pages could crash it: Hotwire replaced the session of a page that was still loading
  *(iOS)* - [crash-reporting.md](crash-reporting.md) "A delegate that is gone"
- A page that iOS ends again right after it came back no longer loads in a loop: after the second time within 30 seconds the
  error screen says so, with Try again. Hidden tabs iOS ended load when they are opened, not all at once *(iOS)* -
  [native-chrome.md](native-chrome.md) "A page that keeps ending"
- "Screen stuck without a page" is reported after 30 seconds instead of 15: the reports were slow connections whose page
  came *(iOS)* - [crash-reporting.md](crash-reporting.md) "Stuck screen watchdog"
- Settings → For developers does not reload when pulled down, so a typed token name stays. The server's rules bring it to every
  installed version; the copy inside the app is in this one *(both)* - [settings.md](../settings.md)
- "It arrived" of a list of ordered puzzles opens as a sheet, as the other collection forms. The server's rules bring it to
  every installed version; the copy inside the app is in this one *(both)* -
  [types-and-look.md](../collections/types-and-look.md)
- Adding puzzles to an event and the organiser's settings of its list do not reload when pulled down. The server's rules bring it to every
  installed version; the copy inside the app is in this one *(both)* - [event-collections.md](../collections/event-collections.md)

## 1.2.0 - Google Play 2026-12-17 (build 1577)

Android only: the iPhone's 1.2.0 stayed in TestFlight (build 1476) and is never sent to Apple. Android skipped 1.1.1: its changes
marked *(Android)* or *(both)* come with this version. Build 1577 is `5686477de` with the Santa hat icon.

- A picture made in the editor ("Share your result") goes straight to the app: no upload, no waiting for an address, and it works on a
  slow line. On the iPhone the app knows whether it was really shared *(both)* - [share-studio.md](share-studio.md)
- The month recap ("Your December is ready") is in the app too: all its pages shared or saved at once *(both)* -
  [month-recap.md](../month-recap.md)
- "Story" puts the picture into Instagram's story editor, the photo and our label as two layers. Hidden until the website has the Meta
  App ID (`INSTAGRAM_STORIES_APP_ID`) *(both)* - [share-studio.md](share-studio.md) "Instagram stories"
- The picture editor ("Share your result") and the month recap open full screen. The server's rules bring it to every installed version; the copy
  inside the app is in this one *(both)* - [result-picture.md](../result-picture.md)

## 1.1.1 - App Store 2026-12-16 (build 1425)

iOS build 1425 was sent to Apple 2026-12-16 21:02 Prague, approved and released the same evening, together with the 8
discount products ([in-app-discounts.md](in-app-discounts.md)). Merged later = not in it.
iOS only: no Android build 1.1.1 was ever made, what is marked *(Android)* or *(both)* here reaches Android with 1.2.0.

- A player's short link (`myspeedpuzzling.com/@code`) opens in the app *(Android)*; iOS gets the link shape from the server -
  [profile-link.md](../profile-link.md)
- A tap on Me from another tab always opens the Me menu, not the page you left there; only a form with something not saved
  stays. The other tabs keep their place *(both)* - [native-chrome.md](native-chrome.md) "Me always opens the menu"
- For Christmas the app icon wears a Santa hat, on the phone and in the App Store; the normal icon comes back when Jan
  says so *(iOS)* - [tools/store-assets/README.md](../../../tools/store-assets/README.md) "The Santa hat"
- A tap on ☰, Search or another button of the top bar while the page loads again after iOS ended it is no longer lost: it
  opens once the page is there *(iOS)* - [native-chrome.md](native-chrome.md) "A page iOS ended"
- When the server does not answer, the error screen comes on iOS 27 as soon as on iOS 26: after about 20 seconds at the
  start instead of 40, about 40 seconds for a page opened from a link instead of up to 60 *(iOS)* -
  [native-chrome.md](native-chrome.md) "No endless loading"
- A filter changed on a page shows the loading logo while the list loads, not a plain white screen *(iOS)* -
  [native-chrome.md](native-chrome.md) "Loading state and instant scroll"
- At the largest text sizes every error screen scrolls, so its text is never cut off *(iOS)*
- A tap on ☰, Search or another button of the top bar before the page is there is kept also when the page comes with
  other buttons or its address leads to another one; nothing opens any more when you went elsewhere meanwhile, or after 30 seconds *(iOS)*
- The Add tab no longer gets stuck on one puzzle after "Add time" was opened from inside it. The website's path
  configuration fixes it in every installed version; this build only carries the same file *(iOS)* -
  [native-chrome.md](native-chrome.md) "The add flow"
- A loaded page with nothing in it is reported to us and loaded again by itself *(iOS)* -
  [crash-reporting.md](crash-reporting.md) "Page stays empty"
- "Search puzzles" (long press on the app icon) opens the puzzles with the tab bar again, not in a full-screen window without
  it. The server's rules fix it in every installed version; the copy inside the app follows with the next build *(both)* -
  [links-and-quick-actions.md](links-and-quick-actions.md) "Guard"

## 1.1.0 - App Store 2026-12-16 (build 1386)

Sent to Apple 2026-12-16 02:01 Prague, approved and live the same day. Build 1366 was sent 2026-12-15 20:23 and
taken back the same evening, before the review began, to get the fixes for blank tabs, endless loading, the error reasons and
the app's language in (Jan). It was 1.0.1 until the quick-add widget
came: 1.0.1 never goes out, everything below ships as 1.1.0, a new native feature (Jan, 2026-12-15).

iOS: build 1386 (2026-12-16, everything below). Android: the closed test builds after
1473 (from 2026-12-16 on, everything below).

- The tab labels, the native screens, the quick actions and the home-screen widgets follow the language chosen in the app's
  menu instead of the phone's *(both)* - [native-chrome.md](native-chrome.md) "Choosing the language"
- A home-screen widget with your own statistics, "My puzzling": puzzles solved, pieces and time of this month or this
  year, for members their streak and active days too, more of it the larger the widget is. Android's widget list now has
  Puzzlers I follow and Community today as widgets of their own, nothing is asked when they are placed; widgets already
  on the home screen stay as they are *(Android)* - [widget.md](widget.md) "My puzzling"
- A second home-screen widget, "Quick add": Add time in one tap (1×1 on Android, small and lock screen on iOS), wider /
  medium with Stopwatch and Scan too *(both)* - [widget.md](widget.md) "Quick-add widget"
- A personal widget, "My puzzling": the running month or year on the home screen and the lock screen, for members with the
  streak and the active days *(iOS)* - [widget.md](widget.md) "My puzzling on iOS"
- The tab bar is easier to see (a player asked, for people with impaired sight): a coral border around the selected tab and a
  whiter, less see-through bar, so the labels read better over pictures; iOS 26 and newer *(iOS)* -
  [native-chrome.md](native-chrome.md) "Tab bar look"
- The membership page can sell the cheaper versions of the membership to players with a percentage voucher; switched on by
  our server later *(both)* - [in-app-discounts.md](in-app-discounts.md)
- The store's own rating window after a saved result: rare, never from a button, only after four weeks with the app
  *(both)* - [review-prompt.md](review-prompt.md)
- No more blank white tabs: a tab not opened yet whose page iOS had ended to free memory stayed white until the app was
  left; it loads again when it is opened *(iOS)* - [native-chrome.md](native-chrome.md) "A page iOS ended"
- No more endless loading: when the server does not answer, the start of the app and a page opened in it end in the error
  screen with Try again, after about 20 and 40 seconds instead of one and more than three minutes
  (iOS 27 repeats the request itself: up to about 40 and 60 seconds) *(iOS)* - [native-chrome.md](native-chrome.md) "No endless loading"
- No more endless loading at the start: when the server does not answer, the loading logo ends in the error screen with Try
  again after about 17 seconds instead of more than three minutes *(Android)* - [native-chrome.md](native-chrome.md)
  "No endless loading"
- When a page does not load, the app says why as far as it can tell - the phone is offline, nothing gets through the
  connection, our server does not answer or has trouble, or the page itself got stuck - and what helps. It keeps checking and loads the
  page by itself once it can; a long wait says "This is taking longer than usual" *(both)* -
  [native-chrome.md](native-chrome.md) "The reason on the error screen"
- A loaded page that stays white is reported to us; when there is nothing in it at all, it is loaded again by itself
  *(Android)* - [crash-reporting.md](crash-reporting.md) "Page stays empty"
- "Try again" shows the loading logo while it tries; before, nothing on the screen changed *(Android)*
- Error reports only when the page the player was looking at was ended by iOS, not for hidden tabs *(iOS)* -
  [crash-reporting.md](crash-reporting.md)
- The bundled path configuration knows the "Add existing events" form of a series *(both)*
- Bars at the bottom of a page (filters, selection, the chat's field) sit right on the tab bar, no empty strip under them
  any more *(Android)* - [android-quality.md](android-quality.md)
- Back closes an open window of the page also after leaving the app and coming back; it left the page under the window
  *(Android)*
- The Back arrow and the ✕ of sheets have a name for screen readers *(Android)*
- The app icon on the phone shows the logo; it was an empty light square since the first build *(Android)*
- The logo on the launch screen is sharp, no longer blurry on Android 12 and newer *(Android)*
- Store page: the name "MySpeedPuzzling Puzzle Tracker" in every language but Japanese, new subtitles and keywords *(iOS;
  on Google Play since 2026-12-14)*

## 1.0.0 - App Store 2026-12-14 (build 1340), Google Play closed test since 2026-12-02

- The first version *(both)*
