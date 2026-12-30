# RC fixes (stream `rc-fixes`, 2026-12-03)

Fixes for the "Known issues (RC)" of the simulator/emulator walk (STATUS.md, rows #3-#16). Branch `rc-fixes`, PR #545.
Not touched here: #1 (the e-mailed sign-in link - stream `signin-link-fix`), the bottom tab bar (waiting for Jan's
pick).

## Camera refused in the scanner (#3)

The web scanner (`barcode_scanner_controller.js`) runs in the apps' WebView too. When `getUserMedia` fails it no longer
leaves an empty box: the viewfinder partial (`_barcode_scanner_viewfinder.html.twig`) holds a hidden message block
(target `cameraProblem`) shown where the picture would be.

- `NotAllowedError` / `PermissionDeniedError` / `SecurityError` = **refused**: "The camera is not allowed" + how to
  allow it (the phone's settings in the apps, the browser's settings on the web). Any other error = "The camera did not
  start" (in use by another app, no camera).
- Buttons: **Open settings** (only when the shell advertises the bridge component `app-settings`), **Try again**, and
  **Type the code instead** where the scanner fills a visible text field (the global search) or the host names its own
  way to type (`data-barcode-scanner-type-instead-selector-value`, multiscan's keyboard toggle). The add form's modal
  has no code field of its own - its close button returns to the form.
- Back from the app's settings after **Open settings** (`visibilitychange`), the camera is tried once more - only when
  that button armed it and the message is still on screen (closing the search bar or the modal clears it in
  `stopScanning`, so no camera ever starts behind a closed bar). Android keeps the app running when the camera is
  allowed in the settings (iOS restarts the app). Refused again = the same message, no loop. Browsers retry by hand
  (Try again) - their settings are not ours to watch.
- Bridge component `app-settings` (event `open`, no data): iOS opens `UIApplication.openSettingsURLString`, Android
  `Settings.ACTION_APPLICATION_DETAILS_SETTINGS` for the app's package. Never opens anything else.
- Texts `scan.camera_problem.*`, 6 locales. The block sits in the global search markup of every page, so the golden
  pages (`tests/Controller/golden/`) carry it (hidden).

## Android: system Back closes the open overlay first (#4)

Bridge component `overlay`, Android only (iOS has no system Back on a tab root). `native_overlay_controller.js`
(rendered at the end of `base.html.twig` for a shell that advertises it) sends `change {open}` whenever the search bar
(`body.global-search-shown`), a Bootstrap modal / offcanvas or a `<dialog>` opens or closes, or a dropdown Bootstrap
opened (`shown.bs.dropdown` / `hidden.bs.dropdown` - a menu a template renders with `show` is not an overlay).
A `<dialog>` a script takes out of the page while closing it is heard too: `close` is listened for at each open dialog itself.
`OverlayComponent.kt` (through `HeldBack.kt`) keeps an `OnBackPressedCallback` **enabled only while something is open on the page in front**;
otherwise Hotwire's own callback (pop) and the system (leave the app, predictive back-to-home on Android 13+) are in
charge, unchanged. On Back it replies to the last `change`; the page closes its topmost overlay (dropdown → dialog →
modal → player card → organisers' menu → scan tray's sheet → offcanvas → search bar; the list is `assets/open_overlays.js`) and answers at once with what is still open (`open: false` when it found nothing it
knows how to close).

- **Never a dead Back**: a new visit, a cold boot or an error screen on the page releases it (`MspWebFragment` →
  `HeldBack.releaseFor`), and when the page does not answer within 400 ms (replaced, loading, never loaded)
  Back is passed on as if nothing were open (`OverlayBack.unanswered`). Emulator: an error screen after a failed
  refresh with the search bar open - Back leaves; a search bar left open on a hidden tab never takes Back, also after
  switching back and forth (MainActivity's tab listener runs after Hotwire's visibility switch - no post needed).

- "In front": the destination is started and its view is visible up to the activity's content view - not
  `View.isShown`, which is still false in `onStart` (the window's decor stays invisible until resume; back from the
  settings the callback stayed off). A tab switch only hides the other tabs' views, so MainActivity refreshes every
  component on tab selection (`HeldBack.refreshAll`).
- The keyboard: the first Back on a phone hides the keyboard (system), the next one closes the search bar.
- The decision is `OverlayBack` (JVM tests `OverlayBackTest`, `HeldBackTest`).

### A window inside a sheet (from 1.4.0)

Found on a Pixel, Android 16, with the terms over the sign-up form: the window's text could not scroll, a pull closed the
whole sheet, and Back closed the sheet instead of the window - what was typed was gone. Two reasons:

- A sheet is a window of its own, so the system asks its dialog for Back, never the activity. `HeldBack` holds it there.
- A sheet's page is as tall as its content and the sheet scrolls it (`SheetScrollView`). A window over the page was as tall
  too. While one is open, the page is now as tall as what shows of it, as with the keyboard up, and scrolls by itself; the
  sheet takes no finger and cannot be pulled (`MspWebBottomSheetFragment.windowOver`). The page stays where it was read.

The page's `change` says `window: true` for a modal, an offcanvas, a `<dialog>`, the player card, the organisers' menu, the
scanner's sheets and the picture viewer (`assets/open_overlays.js`), never for a dropdown or the search bar. It comes the
moment a modal starts to open, `open` only once it is there. Older apps ignore it.
A shell that can do this has the name `sheet-windows` in its user agent; the site opens no window in a sheet of an older one
(`_registration_terms.html.twig`). `vh` is 0 in such a sheet, `%` of a fixed box is not: the dim behind a window has its height
in percent on Android (`_native-app.scss`), with Bootstrap's `100vh` nothing was dimmed.

## Android: Back goes to Home first (1.4.0)

System Back on the first page of another tab than Home shows Home, and only from there it leaves the app, as Android's own apps with a
bottom bar do. `BackToHome.kt` is the last one asked: before it come what is open over the page or unsaved (`HeldBack`) and Hotwire's
pushed pages. The callback asked first is the one added last, so it is added in `onCreate` **without a lifecycle owner**; with one it
would be added again at every start, after Hotwire's, and a pushed page would jump to Home. The tab left behind stays as it was.

## iOS: the page text follows Dynamic Type (#5)

`PageTextSize.swift`: every web view (`Hotwire.config.makeCustomWebView`) gets a document-start script that puts
`html body { -webkit-text-size-adjust: N% !important }` into the page (Bootstrap's reboot sets 100 % on `<body>`), again
on `turbo:render` / `turbo:load`; a change of the text size while the app runs updates every open web view
(`UIContentSizeCategory.didChangeNotification`). N = the body text style's own step (`UIFontMetrics`, 100 at the default
size, ~135 at XXXL), capped at **200 %** = Android's largest font scale. Text only, like Android's WebView, which
follows the system font scale by itself (`WebSettings.textZoom`, nothing to change there) - not `pageZoom`, which
shrinks the layout width and pushes phones below the site's breakpoints. Default size = nothing set.

Checked on the simulator at XXXL and AX5 (200 %): Home, Puzzles, a puzzle, the sign-in sheet, the menu sheet, the add
form, the stopwatch, and a size change while the app runs (the open page rescales, the next page too, bar buttons
intact). At 200 % the same spots clip as on Android at 200 % (the piece-size chips have a fixed height, "From" is cut).
`-webkit-text-size-adjust` scales text when it is drawn, not the computed font size - CSS units like `ch` / `em` do
not follow it (a `4ch` width for From / To did not help, so it was reverted).

**The stopwatch digits** (`vw`-sized, as large as the width allows) are kept out of both text sizes: iOS by
`-webkit-text-size-adjust: 100%` on `.stopwatch-digits`; Android scales every font, so `stopwatch_controller.js` measures
the scale with a 100px probe and sizes the digits back (`--stopwatch-text-zoom`). Before, at 200 % they ran past the
card on both platforms. The probe runs in browsers too: a browser's own text scaling (Chrome on Android follows the
system font size) gets the same fit; at the default size it measures 1 and changes nothing.

## Small ones

- **#7 iOS, a page from the menu sheet (Stopwatch)** replaced the tab's own first page, without Back or the logo. The
  page is pushed while the sheet is dismissed; `/stopwatch` redirects to the running stopwatch and Turbo proposes the
  final URL as a `replace` a few hundred ms later, which Hotwire applied to the stack from before the push.
  `RedirectAfterTransition.swift` (called from `SceneController.handle(proposal:)`) lets such a redirect wait until the
  transition ends. Pages without a redirect were already pushed.
- **#10 guest quick actions**: Stopwatch / Scan open the Add tab's gate with `?for=stopwatch|scan` - their own words
  (`native_app.gate.stopwatch|scan`) and, once signed in, the stopwatch / scanner page (`NativeShortcutTest`).
- **#12 stopwatch**: 3-4 digit hours shrink the digits in proportion (`--stopwatch-columns`) and never wrap.
- **#16**: the ☰ actions buttons of puzzle cards are named "Actions".
- **New, iOS: the scanner's camera picture played full screen.** WKWebView on an iPhone plays every `<video>` in the
  system's full-screen player unless `allowsInlineMediaPlayback` is on - the camera covered the whole screen without
  the Barcode reader sheet or its hint (also in the RC walk's screenshots). Now on for every web view
  (`AppDelegate.makeCustomWebView` - the same line arrived on main with #541 legal-code meanwhile; the merge keeps
  main's); on the iOS 26.1 simulator (it has a virtual camera) the picture sits in the sheet.

## Not changed (and why)

- **#6 iOS extra Back after sign-out** - not reproduced on this branch (iOS 26.1 simulator, local server, also with the
  #7 change switched off); the walk saw it on iOS 27.2. Kept open for a real phone.
- **#8, #9, #11** (Android Back after signing in from the gate, no retry on reconnect, "Browse puzzles" in the Home tab)
  - not taken: navigation-behaviour changes beyond a small fix.
- **#10, second half**: on iOS a guest's Add / Stopwatch quick action stacks a second gate over the Add tab's gate
  (Back) - the polish stream's "a quick action into a tab that shows the same kind of page stacks one more page", both
  platforms; a routing change, not a wording one.
- **#13** landscape height - part of the tab bar redesign. **#14 / #15** - upstream Hotwire.
- **#16 "From" cut at 200 %** - see above (text-size-adjust does not move CSS units); a layout change of the filter row.
- **#16 welcome counts** "12779+" vs "618 995+" - the site's number rule (`PlainNumber`, Jan 2026-10-11: grouping from
  100000), not a bug. **#16 Search quick action** focus - iOS opens the keyboard only from a tap; needs a native search
  field, not a small fix.
- iOS camera refusal could not be produced on the simulator (its camera ignores `simctl privacy revoke`): the iOS
  message and "Open settings" (opens Settings) were walked with a temporary, uncommitted change that made the camera
  answer `NotAllowedError`; the real "Don't Allow" prompt needs an iPhone.

## Verified (simulator iPhone 17 / iOS 26.1, emulator Pixel API 36, local server on fixtures)

- Android: camera refused in the add form's reader (message, Open settings → app info, allowed there → back → camera
  runs, Back closes the reader), the Scan quick action's multiscan (message, "Type the code instead" opens the typed
  row) and the global search (message, typing searches); Back closes the search bar, a dropdown, the reader, never a
  hidden tab's search; next Back leaves the app; the stopwatch at font scale 2.0; a time saved.
- iOS: forced refusal → message → Open settings; live camera inline in the sheet; Dynamic Type at XXXL / AX5 and a
  change while running; the stopwatch from the menu sheet with Back (1200 hours on one line, AX5 too); the guest
  Stopwatch quick action's gate; a time saved.
