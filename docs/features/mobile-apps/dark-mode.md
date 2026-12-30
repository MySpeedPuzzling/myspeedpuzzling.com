# Dark mode in the apps (1.4.0) - every fixed light colour

Written 2026-12-27 from main after 1.3.1. **No dark look is built yet.** Jan picked the dark blue look the same
day; the exact values can still move by a shade. The colours below move into one place per app with #1914 (`Palette.swift`,
`res/values/palette.xml`), so the line numbers are those of the day this was written. This file says what the apps paint themselves today, so that nothing stays bright by accident. The
website's colours are not in it.

Read from the code, not walked on a phone. Lines marked **check** are how the platform is documented to behave and have to
be seen in the first test build.

## Three things that decide how it is built

1. **Both apps are fixed to light in one place each**, and everything the system draws follows from there: iOS
   `UIUserInterfaceStyle = Light` (`Info.plist:104`), Android `MspTheme` = `Theme.Material3.Light` (`themes.xml:11`).
   Taking these away without the rest gives dark dialogs and keyboards around white bars.
2. **Android does not redraw by itself.** `uiMode` is in `configChanges` (`AndroidManifest.xml:72`), because recreating the
   activity would lose every WebView and a sign-in under way. A switch while the app runs therefore changes nothing until
   our code repaints the bars. iOS sends the change through its views, but colours stored as pictures (`UIImage`,
   `CGColor`) stay as they were.
3. **The look is not the phone's look alone.** A switch in Settings (Automatic / Light / Dark, Jan 2026-12-27)
   and the online event pages, which stay light until after 28 Feb 2027, both differ from it. So the page has to tell the
   shell which look it has, on every visit, Back and a kept copy included.

Before a page has said anything the shell must already paint the right ground: the launch screen, the blank screen of a new
page, the error screen. It needs the last known look, stored in the app.

## iPhone

| Where | What it paints | Today | iOS |
|---|---|---|---|
| `Info.plist:104` | the whole app | light only | all |
| `Info.plist:94`, `LaunchBackground.colorset` | launch screen | #FFFFFF, one value | all |
| `LaunchCover.swift:23` | cover until the first page | the same colour | all |
| `TopBar.swift:36` | top bar's ground, stored as a picture | white | 17-18; from 26 only the search screen |
| `TopBar.swift:64`, `:88` | sheet behind its bar, backdrop at its top edge | white | all |
| `TopBar.swift:249`, `:253` | initials on the Me tab, a picture | coral, white text | all |
| `GlassTopBar.swift` | tab pages' top bar | no colour of its own, the system's glass | 26+ |
| `NavButtonComponent.swift:281`, `:285` | initials in the top bar, a picture | coral, white text | all |
| `NavBadges.swift:19` | unread counts | white on coral | all |
| `NavBarPrefill.swift:151` | words in the bar | `.label`, follows the look | all |
| `BarLogo.imageset` | logo in the top bar | one picture for both looks | all |
| `AppDelegate.swift:16` | bar buttons | coral | all |
| `TabBar.swift:14`, `:19`, `:24` | tab icons and names: idle, selected, selected name | #4B566B, #E5484D, #C22B2F, coloured pictures | all |
| `TabBarContrast.swift:18`, `:19` | selected tab: ground and line | #FFEDED, #F2A19E | 26+ |
| `TabBarContrast.swift:73` | plate behind the glass | white, 65 % (85 % with Increase Contrast) | 26+ |
| `TabBarContrast.swift:76` | line around the marker, a `cgColor` | does not follow a change by itself | 26+ |
| `TabBarContrast.swift:96`, `:101` | buttons and marker held light on purpose | `overrideUserInterfaceStyle = .light` | 26+ |
| `SearchScreen.swift:25` | native search screen | white | all |
| `SearchScreen.swift:190`, `:193` | its icons, stored as pictures | `.secondaryLabel` | all |
| `ErrorScreen.swift:72` | error and offline screen | `.systemBackground`, follows | all |
| `ErrorScreen.swift:105-292`, `:407` | its coral icon, links and button | #FE696A, white on it | all |
| `VerifyScreen.swift:39` | "Your network is temporarily limited" page | `.systemBackground`, follows; the page inside is not ours | all |
| `LoadingState.swift` | blank screen and the moving logo | the page's white; the logo picture has a transparent ground | all |

Follow the look as soon as the app is no longer fixed to light: alerts (`UIController.swift:24`, `:38`), the long-press
menus, share sheet, photo picker, date and time pickers, keyboard, pull to refresh. The **status bar** follows the bar under
it: today dark signs on white. **check:** the web view tells the page `prefers-color-scheme` by the look of its own view, so
overriding the window's look overrides the page's answer too.

Not ours to colour: Apple's sign-in window, the store's purchase and subscription sheets. They follow the phone.

## Android

| Where | What it paints | Today |
|---|---|---|
| `themes.xml:11` | the whole app | `Theme.Material3.Light` |
| `themes.xml:19-27` | window, bars, sheets, dialogs, menus | nine surfaces, all white (Material's own are lilac) |
| `themes.xml:31`, `:32` | signs in the status and navigation bar | dark signs |
| `MainActivity.kt:50-52` | both system bars | `SystemBarStyle.light`, whatever the phone says |
| `MspWebFragments.kt:579` | status bar over the menu drawer | dark signs, typed in |
| `splash_colors.xml:4` | launch screen | #FFFFFF |
| `themes.xml:4-8` | coral, its pale ground, grey words | #FE696A, #FFE1E1, #7D879C |
| `themes.xml:52-55` | "Your network is temporarily limited" window | white |
| `TopBarLift.kt:32`, `:33` | top bar when scrolled / at rest | #F3F5F9 / white, numbers in the code |
| `tab_bar.xml:7-15` | tab bar: idle, selected, name, tile, line, ripple | #4B566B, #E5484D, #2B3445, #FFE1E1, #E3E9EF, #2B3445 at 12 % |
| `drawable/tab_bar_background.xml`, `top_bar_hairline.xml` | the bars' ground and line | white typed in, line #E3E9EF |
| `drawable/ic_tab_*.xml` (9 files) | tab icons | the colour is typed into each file |
| `drawable/ic_nav_*.xml` (10), `ic_link_menu_*.xml` (5), `ic_image_menu_save.xml` | top bar and long-press icons | #4B566B typed into each file |
| `drawable/ic_search_*.xml` (3), `bg_search_field.xml` | search screen | #2B3445, #4B566B, #7D879C, field #F0F2F5 |
| `MspSearchFragment.kt:89`, `:281` | words in the search field | #7D879C, #2B3445 typed in |
| `drawable/ic_error_*.xml` (4), `ic_verify_close.xml` | error screen, close button | black, the error icons are tinted coral |
| `layout/msp_error.xml:10`, `msp_progress.xml:7` | error and loading screen | `?android:colorBackground`, follows the theme |
| `NavButtonComponent.kt:297`, `:345`, `:347` | words and round initials in the top bar | #7D879C, coral with white |
| `NavBadges.kt:86`, `:87` | unread counts | coral with white |
| `TabTileDrawable.kt:97-100`, `TabBarStyle.kt:44` | tile, ripple, ring on Me | read once when the bar is built |
| `drawable-*/bar_logo.png`, `splash_icon.png` | logo in the bar and at launch | one picture for both looks |
| `drawable/ic_shortcut_*.xml` (4) | long-press menu on the app icon | coral; the launcher draws the ground |

Follow the theme: dialogs, the long-press sheets, the widget's settings page (`StatsWidgetConfigActivity`, an activity of its
own), pull to refresh, short messages at the bottom. **check:** from Android 13 a web view tells the page
`prefers-color-scheme` by whether the activity's theme is light, not by the phone; and the system must never darken our
pages by itself (`isAlgorithmicDarkeningAllowed` stays off). **check:** the launch screen is drawn before our code runs, so
a choice in Settings that differs from the phone needs the system told in advance (Android 12+).

The design session also reports that the system bars stay bright behind an open window of the page (a dimmed page under a
bright bar). That belongs to the same work.

## Already dark today: the home-screen widgets

All widgets of both apps follow the **phone** and have a dark look: iPhone `CommunityWidget.swift:64-84`,
`MyPuzzlingWidget.swift:796-801`, `QuickAddWidget.swift:203`; Android `values-night/widget_colors.xml`, `drawable-night/`
(4 files), `CommunityWidget.kt:107-110`. They sit on the phone's own screen, so a switch inside the app should not change
them. To look at once the colours are chosen: do their dark blue grounds still fit the new look.

On Android `values-night` and `drawable-night` serve only the widgets today, and it must stay so: such a value takes effect on every
phone set to dark, whatever the app's theme is, and paints a dark bar around a light page. The app's look is the setting plus the
page, not the phone. So its colours are names the theme fills in (`?attr/msp…`, `res/values/palette.xml`), and dark is a second
list of values the app puts over its theme itself.

## The main colour is purple in the dark

The light look keeps our coral. In the dark the site's main colour is purple ([why](../../design-system/decisions/icons-colours-words.md)), and
the bars go with it from the version that names `appearance-purple`.

| Role | iPhone `Palette.swift` | Android `palette.xml` | Dark |
|---|---|---|---|
| under white words: buttons, round initials, Add, a chosen day | `coral` | `mspCoral` | `#7457E0` |
| as a word or a sign: Cancel, "Try again", a dialog's buttons, the cursor, the tick and "New" in Android's list behind ⋯ | `barTint` | `mspBarTint`, `mspCoralWords` | `#BCAEFF` |
| the iPhone's own windows: the calendar of a date field, the tick above the keyboard | `AccentColor` | - | `#8A74F0`, between the two: the calendar paints it under white numbers and also draws a small arrow with it |
| the chosen tab: ground, icon, name | `tabMarker`, `tabSelected`, `tabSelectedName` | `mspTabTile`, `mspTabSelected`, `mspTabSelectedName` | `#43388A`, `#DDD5FF`, white |
| the line round the chosen tab | `tabMarkerLine` | none, Android's tile has no line | `#9D8BFF` |
| an unread count | `badge` | `mspBadge` | `#D23C40`, coral: something waits |
| "Delete" and what else a question asks to do, also as a line behind ⋯ | the system's red | `mspDanger` | `#FF8A8B`, red: `#C7393B` in the light |

- **One purple cannot do both jobs.** The one under white words is 3:1 as a word on a dark window. So a word never takes `coral` / `mspCoral`, nor
  what Material makes of it by itself (`colorPrimary`: a text button, a dialog's button): those get their colour from us.
- **What is not chosen stays grey-white in the bars.** Navigation is not a page's quiet icon, which is light blue.
- **Coral on purpose, in both looks:** the widgets, the icon's shortcuts and the notifications. They lie on the phone's own ground beside our
  coral icon, and they follow the phone, not the app. So nothing in `values-night` and `drawable-night` turned purple: all of it
  is the widgets', and the start picture's ground and logo.
- **The page and the bars change together.** The app says `appearance-purple` beside `appearance`. 1.4.0 says only `appearance` and gets the
  coral page for its coral bars ([dark.md](../../design-system/dark.md#two-dark-sheets)).
- **The round initial on Me** is a picture for each look too (`ProfileTabAvatar.states(initials:)`). Drawn once, it kept the colour of the
  look it was drawn in when the phone turned.
- **The iPhone's Add** is a picture for each look (`TabAdd`, `TabAddDark`, `build_tab_icons.py`): the glass bar shows a picture that holds both
  looks always in its light one.

## Traps

- Contrast has to be measured again on the picked colours, in both bars.
- The iPhone's coral bar was measured on white only: 65 % plate, 3:1 for the idle icons over a black page.
- Tab icons and drawings kept as finished pictures have to be drawn again on a change, or they keep the old colours.
- A page that stays light (online events) between dark pages: bars, blank screen and Back's picture change with it, without
  a dark or white flash.
- An older app has none of this. The site stays light there and shows no switch, because the app never said it can.

## The contract between page and shell (agreed 2026-12-28, not built)

Agreed between the app side and the website side. Names become final when the first 1.4.0 build goes to testers; then `NativeContractTest` pins them.

| Who says it | How | What |
|---|---|---|
| The shell: "I can do this" | bridge component `appearance` in its user agent, as with every other native feature | the site turns dark and shows the switch only then (`native_bridge_component('appearance')`), never by the version number |
| The page: its look | event `connect` of that component, on every visit, also Back and a kept copy | `setting`: `auto`, `light` or `dark` (the choice on this phone, `auto` without one) and `page`: `light` on a page that stays light, else empty. Both always there, always strings; no answer expected |
| The address: "light on purpose" | path configuration property `look: "light"` | known before the page is asked for; versions without the component ignore it |

**Which look a screen has**, first match wins:

1. The address has `look: "light"`, or its page said `page: light` → light.
2. The page has loaded and has no word on the look in it → light.
3. Otherwise the setting: `light`, `dark`, or with `auto` the phone's own.

While a page is still loading, rule 2 does not count yet: the shell keeps the ground of the look it expects, from the setting it
stored last. A dark app then never blinks white between two dark pages, and an online event page starts light at once.
When the look changes meanwhile, Android paints the loading screen (`PageLoading.repaint`) and the bar's buttons from the page before
(`NavBarPrefill`) again; until 1.5.0 they stayed in the old look until the page was there.

**A page that says nothing is asked** (1.5.0). `connect` can come late (a slow line, a deploy) or get lost: Hotwire drops a message whose
address is not the web view's any more, and some pages rewrite theirs right after loading. So 1.5 s after the page has rendered without
a word the shell reads the page's own HTML, once: the element of `native/_appearance.html.twig` and the cookie `msp_look`
(`Look.QUESTION` / `Look.question`, the same text in both, `NativeLookQuestionTest`).

| The answer | Then |
|---|---|
| `none`: no such element | rule 2: light, and the setting is forgotten |
| `auto`, `light` or `dark`, with ` light` behind it on a page that stays light | as if the page had sent it |
| anything else, or none at all | nothing turns: the look stays as it was expected |

- Only a page of ours is asked, by the address the web view has at that moment.
- The page's message wins, also over an answer on its way, and an answer to an earlier load counts no more: nothing turns twice.
- Versions before 1.5.0 take a silent page for light without asking. The website says its word with the main script because of them.

**What the shell remembers** is the `setting` of the last page that sent `connect`; never told anything = light.

- A page without a word in its HTML makes it forget the setting. Else closing dark mode on the server (`DARK_MODE`) would leave a dark
  start picture before light pages. Before 1.5.0 the price was a light start after every page that could not send in time.
- A page whose address has `look: "light"` never makes it forget, also when it sends nothing (the Puzzled story, printed
  labels and league plan, the organisers' guide).
- `page: light` changes the look of that page only.

So every page the apps open sends `connect` or has `look: "light"`; a test on the website's side guards it. The site's offline page
is never shown in the apps (they register no service worker), our own error screen is.

**Each phone remembers its own choice** (Jan, 2026-12-27), never the player's account: it is known before the first page loads, and
a guest has it too. On the website the same per browser.

The shell stores the setting, not the look, so `auto` follows the phone also at the next launch. It tells the web view the same
look, so the page's own `prefers-color-scheme` and the bars cannot disagree. Tried 2026-12-27, see "What
the trial showed".

**An app already out never gets a dark page.** The server decides it on the first request: `PlatformDetector::hasBridgeComponent('appearance')`
(Twig `native_bridge_component()`) reads the list in the user agent. Both shells register their components at launch, before any web
view exists, and give every web view the same user agent: tabs, sheets, the native requests and the "temporarily limited" page. No
version number and no answer from the page's JavaScript is needed.

**Switched off means not advertised.** A registered component is in the user agent, and the site would turn dark for it. So it is
registered only in a build with its own flag (as `store-subscription`), and no tester build has the flag before the walk is done.

Open points:

- **Pages already loaded in the other tabs** when the setting changes: the website turns them (as it does for a sign-in), the
  shell repaints the bars once.
- **The start picture** is drawn before our code runs. On the iPhone it follows the phone and never the choice in the app: a light phone
  with Dark chosen shows a short light start picture. Android 12+ can be told in advance, older ones have to be tried. With `auto` it
  is always right.
- **A tab bar shared by all tabs** takes the look of the page in front. A light event page over a dark tab changes it for as long
  as it is in front.
- **Which addresses get `look: "light"`:** the routes of `Services\OnlineEventPages` (#1906), the one place that also sets the body
  class `links-as-before`, there also the Results desk, the participants sheet and the editor of a display (`routesStayingLight()`: light, without that
  class), and the small layouts named above. As whole-path patterns (`NativePathConfiguration::exactPatternsFor()`):
  `patternsFor()` matches by the fixed beginning, and `series_online_timing` begins with `/en/series`, so every series page
  would stay light. The website's pull request brings it with both bundled copies. Not in it yet, decided later: the analytics
  studio, start and stop of the organisers' round stopwatch, `competitor_pages_live_results`

## As built on the iPhone

In every build from 1.4.0; `MSP_DARK_LOOK = NO` builds without it (`ios/Config/*.xcconfig`; `UIUserInterfaceStyle` follows from it: `Light` without the
flag, `Automatic` with it). Without it the app does not name `appearance` and stays light everywhere, on a dark phone too. Walked on
the simulators with iOS 26.1 and 27.2 (`DarkLookWalkTests`): launch, the first tap on every tab, a sheet, the menu, the phone changing under
the open app, a choice on the page Appearance and a new start after it. No light frame. Not below iOS 26 or on a real phone yet.

- **The website decides.** Both names are in the app from 1.4.0 on, but a page only turns dark with the site's switch `DARK_MODE` (open for everybody since 1.4.0 came out). Closed,
  every page is silent and the app stays light, on a dark phone too. The start picture is the one exception: an iPhone draws
  it in the look of the phone, dark on a dark phone, before our code runs.
- **Which look:** `Look.swift` holds the rules above without any UIKit, tested on their own. `Appearance.swift` keeps one
  `PageLook` for each screen with a page and puts the look on that screen (`overrideUserInterfaceStyle`: the page, its web view, the
  ground around it).
- **A screen hears about a new choice from the moment it exists** (`PageLook.init`), not from `viewDidLoad`: a tab loaded in the
  background has no view before it is shown, and missed a choice made meanwhile.
- **The bars, alerts, menus and the keyboard** follow the window, and the window wears the look of the page in front of the tab in front.
  A sheet's stack gets the look of its own page, because it would otherwise take the window's.
- **The wait** before a silent page is asked is 1.5 s after it has rendered (`PageLook.wait`, `PageLook.ask`).
- **Nothing painted before the change is shown after it** (1.5.0; filmed on 27.2: Back showed the old look for 1.8 s, a tab for 0.2 s):
  - Hotwire keeps a picture of every page further down a stack and shows it on Back. `PageLook.wear` throws it away when the look of its
    screen changes, and only then: without it Back waits on the empty ground, 0.2 to 0.4 s in the walk.
  - A tab in no window keeps its old painting until WebKit has painted it anew. The ground covers it that long (`coverOldPicture`).
  - The phone may turn while the app is away. Changes in the background are passed over, because iOS turns the scene for its two
    pictures of the app, so the look is asked again when the app comes back. While it opens, iOS shows its own picture for about half a
    second, still in the old look: not ours to change without telling those turns apart.
- **The ground a page is awaited on** is the palette's page colour instead of the system's white or black (`paintGround`).
- **The web view is clear only until its page is there** (`pageCoversGround`), and its scroll view never gets a colour of ours: with one,
  a grey page such as Settings had white strips above and below, under the glass bars.
- **Pictures drawn in code** from the palette are drawn once for each look (`LookPicture`), registered with their scale: without it
  they come back three times as big and always light.
- **The tab bar's icons** are one image for each look, exchanged through the tab's `UITabBarItem` when the bars change
  (`refreshImages`): the glass bar shows an image that holds both looks always in its light one.
- **Never load a screen's view early** (`paintGround`): a sheet's page gets its web view before it is presented, and `viewDidLoad`
  decides whether it is a sheet and gets the close button.
- **The marker and the plate of the tab bar get plain colours**, set anew when the bars change (`TabBarContrast.wear`). With a colour that
  follows the look by itself the glass laid the system's grey over the marker: a greyer one, on 27.2 always, on
  26.1 from the launch to the first tap; in the light the same.
- **The app's icon** has a dark version since 1.5.0 (`AppIcon-dark.png`, `build_icons.py --dark navy`): the logo over its pale edge on our dark
  blue. Jan picked it on 2026-12-29 over today's ground made darker and over a dark frame, which did not look dark. The phone shows it when
  its home screen shows dark icons: hold the home screen, Edit, Customize, "Dark", then "Always" or "Auto" (iOS 27.2). The start value is
  "Default", light also on a dark phone, and an app can neither set nor read it.
- **The logo** has a second picture, `public/img/speedpuzzling-logo-dark.svg`: the same drawing over one pale edge `#dfe5f2`. The bar, the
  start picture and the moving loading logo come from it (`tools/store-assets/icon/build_dark_logo.py`). In the bar the picture keeps
  its outer size, so nothing moves when the look changes; the start picture's drawing is as large as the light one.

## What the trial showed

Two throwaway apps with one web view and a page that reports `prefers-color-scheme`, 2026-12-27: iOS 26.1 and 27.2 (simulators), Android 16
with WebView 133 (emulator), each on a light and on a dark phone. Not tried: our own shells, older Androids, real phones.

- **One web view changes its answer without a new load, on both.** Same page, same JavaScript, and `matchMedia` fires `change`. The phone's own
  setting does not matter.
- **iPhone:** `overrideUserInterfaceStyle` on the web view, or on the window above it. It works with `UIUserInterfaceStyle=Light` still in
  Info.plist, so that line can stay until the switch-on.
- **iPhone, a page loaded while its web view is in no window answers light,** even when the web view was told dark; it turns dark when it is
  shown. Tabs loaded ahead are to be checked for this: a page must not fix its look from JavaScript at the start, only in CSS or with the
  `change` event, and the first test build has to show whether a light frame is seen at the first tap. A web view that is hidden but
  inside the window answers right from the start.
- **iPhone, a sheet takes the window's look,** not the look of the page it was opened from. So a sheet from a light event page is dark unless
  it is told light itself.
- **Android:** the web view follows the *theme* of its context (light or dark), not the configuration, and only looks again when a
  configuration is handed to it: change the theme, then `webView.dispatchConfigurationChanged(…)`. With a theme of its own (a `ContextWrapper`)
  one web view can be light while the activity is dark.
- **Android:** `UiModeManager.setApplicationNightMode` (12+) changes the app's configuration, not the page, as long as the theme stays light.
  That is the way to tell the start picture in advance; the picture itself was not looked at.

## As built on Android

In every build from 1.4.0; `-Pmsp.darkLook=false` builds without it. Without it the app does not name `appearance` and stays light, on a dark phone too. Walked on
an emulator with Android 16: launch, all tabs, sheets, search, menu, a question, the phone changing under the open app, a choice on the page Appearance and a new start right after it; no light frame
in a recording of the cold start and the first tap on every tab. Not on an older Android or a real phone yet.

- **The website decides.** Both names are in the app from 1.4.0 on, but a page only turns dark with the site's switch `DARK_MODE` (open for everybody since 1.4.0 came out). Closed,
  every page is silent and the app stays light, on a dark phone too. The start picture is the one exception: the
  phone draws it before our code runs. Android 12+ is told to draw it light (`AppLook.start`), except at the very first start; older ones
  follow the phone.
- **Which look:** `Look.kt` holds the rules above, tested on their own; the same cases as the iPhone's. `AppLook.kt` keeps one `PageLook`
  for each screen with a page, and the whole app wears the look of the page in front of the tab in front.
- **How it is worn:** the activity is never made anew, so the dark values (`MspDarkLook`) are laid over its theme, and what is already on
  the screen is painted again: the signs of the system bars, the tab bar, the top bar, the menu. A screen, sheet, dialog or menu made
  later takes the theme as it is then. Colours are read from the activity's theme (`Palette.host`): Material wraps some views
  in a copy of the theme that stays as it was.
  What Material and Hotwire draw black by themselves is coloured by us in the dark: ← and ✕ (`AppLook.paintWayOut`), a word in the top
  bar such as "Sign in" (`Palette.barWords`).
- **Android's own windows** - a page's date, date with time and choice list - and our long-press menu do not know Material's or our
  names; they take Android's (`android:textColorPrimary`, `android:colorBackgroundFloating`, `android:alertDialogTheme`…), so `MspDarkLook`
  sets those too. The "Inverse" ones stay: they are the words on coral, always white. The windows of a date and of a time are laid over with
  themes of Android's own, so each has its line (`android:datePickerDialogTheme`, `android:timePickerDialogTheme`), and the clock's face
  is a fixed light grey in Android's light style (`android:timePickerStyle`): in 1.4.0 its numbers were light on light. `PaletteTest` lists every
  window of Android's a page can open, with its words and its ground. A new kind of window: look at it in both looks once, then add its line there.
- **The same windows in the light look** (1.5.0): `MspTheme` names their themes too. Without them the chosen line of a list had
  Android's green dot, and the buttons "Clear", "Cancel", "Set" were written in the brand coral, 2.8:1 on white. Now the dot is the
  main colour as in the dark, the buttons are `mspCoralWords` (5.1:1). The chosen day's circle, the head of the window and the clock's hand
  stay brand coral with white on them. Android has one colour for the circle and for today's number, so today stays brand coral too.
- **The choice is the phone's, not the page's** (`Look.newest`): a page heard before the newest choice, in another tab or below in a
  stack, goes by the newest. The site keeps it in a cookie, which Android writes to the disk only now and then, so the app asks for it
  at once (`AppLook.remember`): without that, an app closed within seconds of the choice started with the old one.
- **While a question is open** (`confirm()`), the page stands still: when the phone changes then, the bars turn at once and the page
  after the answer.
- **The page** is told by `webView.dispatchConfigurationChanged` after the theme changed (`AppLook.tell`).
- **The wait** before a silent page is asked is 1.5 s after it has rendered (`PageLook.WAIT_MS`, `LookWord`).
- **The logo** has a second picture, `public/img/speedpuzzling-logo-dark.svg`: the same drawing over one pale edge `#dfe5f2`
  (`tools/store-assets/icon/build_dark_logo.py`). The bar and the loading logo pick theirs by the app's look (`bar_logo_dark`,
  `loading_sweep_dark`).
- **The start picture** is drawn before our code runs. Its dark ground and logo lie in `src/darkLook/res` with the `-night` ending and are
  only in a build with the flag. Android 12+ is told the choice in advance (`setApplicationNightMode`), older ones follow the phone.
- **An empty page** (EmptyPage) counts the dark ground as empty too, but not black: that is a video before its first picture.

## Checklist for 1.4.0

- [ ] Online event pages: light bars and no dark flash, also on the way in and on Back
- [ ] Studio walks compete and Stage in a test build with the dark look, before the review
- [ ] iPhone, dark: the plate behind the tab bar's glass at 75 % instead of 65 %. Computed only (at 65 % the idle icons over a white
      picture fall under 3:1), so measure it in the first test build
- [ ] The logo's second picture for dark (top bar, launch, loading): the same logo with one clean pale edge (Jan, 2026-12-27)
- [ ] An app without the component, 1.3.0 and 1.3.1 included, gets the light site and no switch

## Order

1. ~~Jan's pick~~ dark blue (Jan, 2026-12-27). Colours as names with a light and a dark value come from the design session.
2. ~~The contract~~ agreed 2026-12-28, see above.
3. Both shells take their colours from the named pairs. Light looks exactly as before, dark stays switched off.
4. Test builds, then the walk: every row above on both platforms, both looks, a change while the app runs, launch in each
   look, Back, an online event page. iOS 17-18 and 26+, Android 9 and newest.
