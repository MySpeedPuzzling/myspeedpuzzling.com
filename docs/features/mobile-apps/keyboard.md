# Android: the keyboard over focused fields (and the density-change crash)

Stream `android-keyboard` (2026-12-03, branch `android-keyboard`). Progress: [STATUS.md](STATUS.md) "Stream: android-keyboard".
Open item from [polish.md](polish.md) / [android-quality.md](android-quality.md): in landscape the keyboard covered the focused
field of the sign-in sheet.

## 1. The keyboard covered the focused field

**Root cause** (two parts, both in edge-to-edge Android 15+, walked on Android 16):

- **Sheets** (`hotwire://fragment/web/modal/sheet`, the sign-in funnel): Hotwire Native 1.4.1 puts the sheet's WebView
  into a `NestedScrollView` at the page's full content height (`HotwireView.attachWebView`: `WRAP_CONTENT` in a
  scrolling container). That is how the sheet sizes itself to the page and is dragged down by its content. The keyboard
  does shrink the sheet (Material's `BottomSheetBehavior` pads it by the keyboard), but only the scroll view gets
  smaller; the WebView keeps its height and is just clipped. Chromium sees no resize, so it does not scroll, and the scroll
  view does not know where in the WebView the field is. In landscape on a phone the keyboard leaves about 150 dp. The
  status bar padding and the sheet's top bar took all but **34 dp** of that, which is less than one field.
  Portrait only worked because the sign-in and sign-up fields sit above the keyboard line once the sheet is
  expanded.
- **Every WebView, tab pages too**: Chromium is supposed to scroll the focused field into view when the keyboard
  shrinks the WebView. In this edge-to-edge app it does not do that reliably. In portrait it did: a field pushed low on
  the Puzzles tab was scrolled into view by Chromium alone, with our script switched off. In landscape it did not: on
  the Puzzles tab (Pixel 8 emulator) the WebView shrank to 58 CSS px, and the search field it had focused stayed at
  69-101 px, under the keyboard, with `scrollY` 0. A likely reason, not proven: Chromium's `ImeAdapter` scrolls only
  when the window's visible frame keeps its width, and in landscape the keyboard and the cutout change that width.

`adjustResize`, `decorFitsSystemWindows` and IME padding on the sheet (what the polish stream tried) cannot help.
The sheet already resizes. The problem is the WebView inside it.

**Fix** (Android shell only, no server change):

| Where | What |
|---|---|
| `SheetScrollView` + `res/layout/msp_fragment_web_bottom_sheet.xml` | `MspWebBottomSheetFragment` inflates Hotwire's sheet layout with the same ids. Its scroll container is our `NestedScrollView` subclass, which measures the WebView at exactly the visible height **while the keyboard is up**. With the keyboard down, nothing changes: the sheet still sizes to the page and is dragged down by its content. When the keyboard goes down, the WebView's scroll position moves back to the scroll view, so the reader stays where they were. **On a Hotwire upgrade, compare this layout with the library's `hotwire_fragment_web_bottom_sheet.xml` + `hotwire_view_bottom_sheet.xml`.** |
| `KeyboardFocus` (both fragments, `onWebViewAttached`) | When a WebView changes its height while the keyboard is up, the page is asked to move a focused text field that is not fully visible into the middle of the page, or of the scrolling box it sits in (a web modal). This runs now, on the page's resize event and 300 ms later, because the page learns its new size after the view does. It uses `scrollIntoView({block: 'center', behavior: 'instant'})` with the field's `scroll-margin-top` set aside for that moment. The auth pages give their fields `scroll-margin-top: 6rem` for the web's sticky header (`_auth.scss`), and in landscape keeping that space free pushed the field half under the keyboard. It never uses `window.scrollBy`: for a field inside a fixed web modal, that would move the page behind the modal. On Android 11+ the keyboard animates in, so the WebView changes its height on every frame. The script therefore runs once, 120 ms after the last change (`KeyboardFocus.Settled`, JVM-tested), and keeps a single resize listener and timer per page. A field taller than the room left (a long textarea) is left alone while any part of it shows. If it is out of view, its top is brought in. |
| `SheetKeyboard.topBarVisible` | When the keyboard is up and less than 160 dp is left for the page (a phone in landscape), the sheet's top bar (✕ + title) steps aside. It comes back when the keyboard goes down, and never while it is up (hiding it grows the room, so letting it come back would make it flicker). Back closes the keyboard first, so ✕ is one Back away. Portrait phones and tablets keep the bar (462 dp and 388 dp left). |

Pure decisions are JVM-tested (`SheetKeyboardTest`): when the WebView is fitted, when the bar shows or hides, when the
field is asked for, and that the script scrolls by hand.

Not changed: the tab pages' top bar in landscape (168 px of 394 px left above the keyboard; the field is visible in the
58 CSS px left). If that turns out too tight on real phones, the same step-aside could apply there, but the bar holds the
native buttons, so it was left alone for 1.0.

A Material quirk noticed, not changed: when the phone is rotated while a sheet is open, the sheet keeps the top padding
of the old orientation (136 px from portrait instead of 74 px in landscape) until it moves again. When the sheet is opened
fresh in landscape, the padding is right.

## 2. The crash when the display density changes during a load

Reported by the polish stream (STATUS.md, polish): the activity is recreated when the density changes (`wm density`, or
Display size in the settings), because `density` is not in `configChanges`. When that happened while a page loaded, the
R8 release build (1.0.0, emulator) crashed. The trace, as logged by that session (R8 renamed only the
AndroidX frame; `l2.t.h` = `NavController.getGraph`):

```
java.lang.IllegalStateException: You must call setGraph() before calling getGraph()
    at l2.t.h(Unknown Source:14)
    at dev.hotwire.navigation.navigator.NavigatorRule.destinationFor(Unknown Source:4)
    at dev.hotwire.navigation.navigator.NavigatorRule.<init>(Unknown Source:174)
    at dev.hotwire.navigation.navigator.Navigator.route(Unknown Source:54)
    at dev.hotwire.navigation.navigator.Navigator.route$default(Unknown Source:26)
    at dev.hotwire.navigation.fragments.HotwireWebFragmentDelegate.visitProposedToLocation(Unknown Source:21)
    at dev.hotwire.core.turbo.session.Session.visitProposedToLocation$lambda$0(Unknown Source:5)
    ...
    at dev.hotwire.core.turbo.session.Session.callback(Unknown Source:8)
    at dev.hotwire.core.turbo.session.Session.visitProposedToLocation$core_release(Unknown Source:35)
    at dev.hotwire.core.turbo.session.Session$TurboWebViewClient.shouldOverrideUrlLoading(Unknown Source:142)
    at ... (Chromium WebView)
```

**Upstream, not ours**: every frame is Hotwire Native Android 1.4.1 or the WebView, and none of the app's classes are in
the trace. The WebView's `shouldOverrideUrlLoading` proposes a visit. In 1.4.1 that happens for any navigation once Turbo
is ready, and for a cold-boot redirect (our tab start URLs `/native/tab/*` are 302s). The visit goes to the fragment's
delegate and on to `Navigator.route()`, which builds a `NavigatorRule` that reads `NavController.graph` without checking
`Navigator.isReady()`. A navigator whose host has no graph (yet, or anymore) during an activity recreation throws. Which
of the two it was, a new host or the old one, the trace does not tell. A fix belongs in Hotwire: `route()` should wait
for `isReady()` (as `navigateWhenReady` does for `pop` / `clearAll`), or the session should not call into a navigator
without a graph.

**Not reproduced** on the debug build (emulator `msp_pixel`, Android 16) in about 20 tries:
- tab taps right before and after `wm density 360` / `reset`
- a puzzle link tapped 0-500 ms before the change
- `Turbo.visit()` scheduled over DevTools 50-800 ms after the change, meant to land inside the recreation (whether a
  proposal actually fired in that window was not confirmed)

Each time the process survived, and `logcat -b crash` stayed empty.

No upstream issue matches (hotwired/hotwire-native-android, searched for graph / setGraph / recreation / configuration
on 2026-12-03). 1.4.1 is the latest release, and nothing on `main` after it touches this path.

**Decision (2026-12-03)**: no change in our code and no fork (V1-PLAN rules). `density` stays out of `configChanges`, because handling
it ourselves would leave the native bars at the old scale.

**Revised 2026-12-09 (#707)**: Play vitals showed the same crash on two Samsung phones (Galaxy A52s / Android 14,
Galaxy S24 / Android 17), so it is not rare. **The cause, reproduced on `msp_pixel`**: when Android ends the app in the
background and the player opens it again, the activity restores every tab's pages and each session cold-boots its page,
but Hotwire builds a navigation graph only for the tab in front (lazy hosts). The hidden tabs then have live pages and no
graph, and any visit their page proposes - a link, a redirect, a script's `Turbo.visit()` (a reload, a stream) - throws
in `Navigator.route()`. Reproduced: open Puzzles, Community, Home; Home key; `am kill`; open again; `Turbo.visit('/en/puzzle')`
in the hidden Community page over DevTools → the exception of the Play trace (through the bridge Hotwire catches and
logs it as `javascriptMessageFailed`; through `shouldOverrideUrlLoading` - the Play trace - it ends the app).

Reported upstream 2026-12-10: hotwired/hotwire-native-android#230. Still no fork: `RouteWhenReady.kt` is the one route decision handler Hotwire asks (it wraps all of ours, MspApplication),
and Hotwire asks it in `Navigator.route()` before it builds the `NavigatorRule`. When the activity's host for that
navigator is gone or its `NavController` has no graph, the visit is dropped (CANCEL, `Log.w` "Visit dropped");
otherwise the first of our handlers that matches decides, as Hotwire's own Router does. The same steps with the guard:
"Visit dropped: navigator 'community' has no navigation graph", the app keeps running, and the hidden page stays where it
was (the tab still starts from its start URL when it is selected - Hotwire builds its graph then). Tests:
`RouteWhenReadyTest`. Walked on `msp_pixel` (debug build) besides: cold start through `/native/tab/*`, a pushed page and
Back, tab switches, the guest Home's tab link, 6 density changes during loads, process death twice - nothing dropped in
normal use.

**Related: the blank restored tab (fixed in the same change)**. After several density changes and then a process death,
selecting a restored hidden tab showed a blank screen that never loaded - the same on a build without the guard. Hotwire
builds the tab's graph on selection and adds its start screen, but the restored page screen still holds the tab's
shared WebView, so the new screen's `attachWebView` fails (`webView.parent != null`) and it never visits.
`WebViewHandOver.kt` (called first in `MspWebFragment.onStart`): when the WebView's parent belongs to another screen that
is no longer started, the new screen takes it over (`Log.w` "WebView taken over from a stopped screen") and Hotwire's
own onStart attaches it and visits. A started screen keeps it, and so does a sheet or dialog: back from the background
the page under an open sheet starts before the sheet, so "not started yet" says nothing there (found in review; walked:
the sign-in sheet open, Home key, back - the sheet keeps its form). Hotwire
detaches the WebView before every navigation itself, so in normal use it never fires (walked: push + Back, the sign-in
sheet, tab switches - 0 handovers). Walked on `msp_pixel`: the blank-tab steps → Puzzles and Community load. Test:
`WebViewHandOverTest`.

## Verified (emulator `msp_pixel`, Pixel 8, Android 16 / API 36, debug build against a local server, 2026-12-03)

The screenshots are in the stream session's scratchpad `android-keyboard/` (not committed). The Symfony debug toolbar was
hidden over DevTools for the shots. It shortens a sheet by its 36 CSS px spacer: with the toolbar showing, the sheets open
at the same height as before the change (sign-in 928 px, sign-up 398 px from the top).
- Before: the sign-in sheet in landscape, with the password focused, showed only the heading above the keyboard.
  Portrait was fine.
- After, sign-in sheet in landscape: the top bar steps aside, and the password field with its label is centred in the
  122 CSS px left. Its `scroll-margin-top` is back to 6rem afterwards. Typing works. With the keyboard down the bar is back
  and the field is still in view.
- After, sign-in sheet in portrait: same bounds as before, with and without the keyboard (password at 839-970 px).
- After, sign-up sheet: the lowest field (name) in portrait is visible with the bar kept. When rotated to landscape with
  the keyboard up, the field is still visible.
- After, a tablet-size display (`wm size 1600x2560`, 320 dpi) in landscape: the sign-in sheet keeps its bar, and the
  focused password is visible.
- After, Puzzles tab in landscape: the focused search field is scrolled into view (before: under the keyboard).
- Puzzles tab in portrait, a field pushed under the keyboard line: Chromium alone and with the fix give the same
  result, so the script leaves a visible field alone.
- A web modal (fixed, with its own scrolling box, injected over DevTools) with its field under the keyboard: the modal
  scrolls to the field, and the page behind it does not move.
- Portrait sheet without the keyboard looks as before. Dragging the content down still dismisses the sheet.
- Not walked: the add-result form (it needs a signed-in player, and signing in writes to the dev database). The change
  does not touch its handlers. It only scrolls a hidden focused field when the keyboard resizes the WebView, but the form
  needs a pass on a phone before 1.0 (feedback: the add form must never break).
- Review follow-up (debounce, tall fields): the landscape sign-in sheet behaves the same as above. An injected 400 px textarea was not moved while partly in view; when out of view, its top was brought to the top of the room left.
- `testDebugUnitTest` and `lintDebug` as in `android.yml`. CI is green, including the R8 release build.

**Needs a real phone**: other keyboards (Samsung, SwiftKey: heights, floating/split modes), Android 9-14 (the other
`enableEdgeToEdge()` branches; there the dialog window may resize itself, which the fit handles the same way, but it
was not walked), a foldable, and the feel of the top bar stepping aside in landscape. Also the release (R8) build: the
layout class is kept by AAPT's rules, and the CI release build checks that it builds.

## Night 2026-12-04: the chat composer (iOS) and pickers' lists over the keyboard

Stream `night-app-flows` ([polish.md](polish.md) "Night 2026-12-04", UX walk findings R4-1 and R4-3). Server side only.

**R4-1, iOS chat.** Tapping the composer moved it up under the top bar; the space down to the keyboard stayed blank and
no message showed. Measured in the app's WKWebView (iPhone 17 simulator, iOS 27.2): with the keyboard up the visual
viewport is 362 px, iOS pans it to `offsetTop` 313 to show the field, and `chat_viewport_controller.js` shrinks the
page to 362 px - so the page's bottom (the composer) sat at the top of the screen and everything under it was empty.
The controller's pan back required `document.documentElement.scrollHeight <= visualViewport.height`; on iOS the
document keeps the keyboard-less height (675 px), so it never ran. It now measures `document.body.scrollHeight` (the
chat itself; a body taller than the room - landscape, the card's minimum height - keeps the pan on purpose). The pan back
is `scrollTo({behavior: 'instant'})`: the site's smooth scrolling fired the viewport's scroll event on every frame,
each one started the scroll over, and the page crawled back for five seconds. The same code runs in mobile Safari
(the web): it works there with the fix; the old behaviour was not reproduced in Safari (the old test reads the same
document height there, so it most likely failed the same way). Desktop and phone-width Chrome were checked too.

**R4-3, Android add form.** The Puzzle field sat right above the keyboard and Tom Select opened its list below it, so
only "Add as a new puzzle" peeked out. The shell's `KeyboardFocus` (above) only moves a field that is itself hidden.
`assets/controllers/native_keyboard_fields_controller.js` (rendered only in the apps, at the end of `base.html.twig`)
looks at a focused Tom Select whose list is open - on focus, on typing, on every viewport resize, and again 150 and
450 ms later (the keyboard animates in, the puzzle list comes from a fetch). When the list does not fit above the
keyboard, the picker is scrolled to the top of what is left (`scrollIntoView({block: 'start'})`, so a picker inside a
modal moves its modal, never the page behind it) and the list gets the room down to the keyboard (up to 480 px, 120 px at
least, else Tom Select's own height). It only scrolls and sizes - the add form's controllers and handlers are untouched.
It also publishes the visible part as `--native-viewport-height` / `--native-viewport-top` for the global search
(R4-8, `_native-flows.scss`).

Verified: iOS app (chat: composer on the keyboard, header and newest messages visible, typing keeps it; keyboard down:
full height), mobile Safari (same), Android app (add form: after choosing the brand, typing in Puzzle shows five
matches above the keyboard; saving a time with an existing puzzle works), iOS app (adding a time with a new puzzle and
a photo works). With an older shell's sticky web header the picker stops below it (`--header-height` in the scroll
margin). Needs a real phone: other keyboards and the iOS predictive bar's height, a long conversation.

## 2026-12-12: composers under the iOS accessory bar, autofocus, focus after posting

Found by the device walk of puzzle Q&A and result comments (iOS 27.2 simulator, Android 36 emulator, debug builds
against local dev).

### Composers under the accessory bar (iOS)

**What happened.** On a pushed result detail (from 💬 or a notification) the comment composer's typed line and Post sat
under the floating accessory bar above the keyboard (↑ ↓ ✓); the in-place comment edit the same with Save; on the pushed
question page the answer composer's Answer button was mostly covered. Inside the result detail's web modal the same
composer was fine. Android was fine.

**Root cause.** WebKit scrolls only the **caret's line** above the keyboard and its accessory bar - the screenshots show
the typed line just above the bar, the rest of the field and its button under it. Nothing brings the button up: the
pushed pages end with the composer (the page is about as tall as the screen), so the player could not scroll it up by
hand either, and no script of ours looked at a focused composer (the shell's `KeyboardFocus` is Android only; the
pickers' `native_keyboard_fields_controller.js` handles only Tom Select). The iOS shell sets no keyboard insets itself
(`obscuredContentInsets` / `contentInset` only for the glass bars - `GlassTopBar`, `insetUnderGlassTabBar`); the keyboard
is WebKit's own business. **Derived, not measured on these pages**: the chat fix (R4-1, iPhone 17) measured a 675 px
layout viewport and 362 px left with the keyboard up; the walk's screenshot (`ios_62`, the same screen size) puts the
accessory bar's top at 488 pt, and the visual viewport's bottom works out at 116 (the glass top bar) + 362 = 478 pt - so
the visual viewport most likely ends at the bar's top, not the keyboard's. If a device shows otherwise (Post still
under the bar after the fix), the visual viewport ends at the keyboard's top and `MARGIN` (`native_keyboard_keep.js`,
8 px) needs about the bar's height more (~ 58 pt).

**Fix** (website, no app build): `native_keyboard_fields_controller.js` with `keep` (rendered `true` only for
`is_ios()`, `base.html.twig`; `NativeWebChromeTest`) + `assets/native_keyboard_keep.js`. A focused text field inside
`.rc-composer` (the composer and the in-place edit), `.qa-composer` (the answer composer) or `.qa-form` (ask / tip /
edit), never inside a web `.modal`: on focus, on typing (the composer grows), on every visual viewport resize, after a
posted form (`turbo:submit-end`: the new comment lands above the composer and pushes it down) and 150 / 450 ms later, the field's top down to its form's submit button must end 8 px above what is left
(`visualViewport.offsetTop + height`); else the window scrolls down by the difference (`scrollBy`, instant), never so far
that the field's top leaves the top of what is left (a long field: its top wins). While the keyboard is up (the visual
viewport ≥ 80 px shorter than the layout viewport) and such a scroll is needed, a spacer of the keyboard's height
(`[data-native-keyboard-room]`, `aria-hidden`, after the page - under the keyboard, nobody sees it) gives a short page
room to scroll into; it goes when the keyboard goes down, before Turbo keeps a copy (`turbo:before-cache`) and on
disconnect. Selected by the classes the templates already carry: the web's HTML is unchanged. Android: not used
(`KeyboardFocus` + Chromium do it; the walk found its composers fine). Tests: `NativeKeyboardKeepScriptTest` (jsdom, a
fake visual viewport).

**Any other short form (2026-12-22):** the admin pages' two-factor field and button stayed under the keyboard in the iOS
app, with nothing to scroll (Jan, on his phone) - the same cause. A form that ends a page of its own gets the class
`keyboard-keep`; `NativeKeyboardKeepScriptTest::testAMarkedFormComesUpWithItsButton`.

**Device re-check 2026-12-12** (iOS 27.2 simulator, Debug build, local dev at e7b46cd06): composer, edit, answer, ask and
tip all clear the bar (18-39 pt), no spacer left after the keyboard closes, the web modal unchanged - pass.

**After Post (device re-walk 2026-12-12):** the comment arrives by a Turbo stream rendered *after* `turbo:submit-end`,
so the check at submit-end saw nothing move and the composer ended 25 pt under the bar. The controller now also wraps
each stream action's `render` (`turbo:before-stream-render`) and looks again once it is in; `result_comments_controller.js`
no longer calls `scrollIntoView({block: 'nearest'})` in the iOS app (the layout viewport runs on under the keyboard,
so it scrolled the composer down against the keep). Pinned by `NativeKeyboardKeepScriptTest::testACommentStreamedInAfterSubmitEndIsFollowedAndNothingFightsIt`.
Android after Post: the composer sits right on the keyboard's edge (a few px of the field's border) - left as is.
**Re-walk with that fix: still failed** (the composer 31-61 pt under the bar after Post, typing did not bring it up), so
from 2026-12-12 the iOS app let the keyboard close on Post.

**Cause found and fixed 2026-12-19 (Web Inspector on the simulator, iOS 27.2):** once iOS has panned the page for the
keyboard, WKWebView measures `getBoundingClientRect()` from the window's scroll, and the window's scroll already *is*
the visual viewport's top (`scrollY === visualViewport.pageTop`) - while `visualViewport.offsetTop` still reports the pan
(246 px). `keep()` added `offsetTop` on top, so it believed the visible part was client 246-608 when it was 0-362: after
Post the composer sat at 388-433, 80 px under the bar, and `keep` saw "nothing to do". The visible top is now
`visualViewport.pageTop - window.scrollY` (`visibleClientTop()` in `assets/native_keyboard_keep.js`; it falls back to
`offsetTop`, and it *is* `offsetTop` where boxes are measured from the layout viewport). Pinned by
`NativeKeyboardKeepScriptTest::testAPannedPageIsMeasuredFromWhatIsReallyVisible` (fails with the old math). With that,
**the iOS app keeps the keyboard up on Post again** (`keepFieldFocus` no longer skips it,
`testTheIosAppKeepsTheKeyboardUpOnPostToo`): after each Post `keep` scrolls ~79 px and the composer and its Post button
sit right above the accessory bar. Walked with real key taps on iOS 27.2 (iPhone 17 Pro) and iOS 26.1 (iPhone 16 Pro):
three comments in a row on a 20-comment thread, a reply (the composer back above the bar, "Replying to" gone). No iOS 18
runtime on the walking Mac. Web only - every installed app version gets it with the deploy. The Q&A answer composer has
no keep-focus on any platform (its keyboard closes on Post as before); only the visible-top math reaches it, which is the
same as before until iOS has panned. `fit()` (the add form's pickers) had the same cause, repaired 2026-12-25 (below).

**The same composer in the web modal** (a result opened from a card; review of #1076): `keep()` leaves fields inside
`.modal` alone, and the sheet's `reveal()` ran only on a keyboard change or a focus - with the field kept focused on Post
nothing followed the new comment there. `afterPost()` (on `turbo:submit-end` and after each stream action's render) now
schedules `reveal()` for a focused field in a sheet: the sheet scrolls, never the page behind it. Pinned by
`testAPostedCommentInAWebModalIsFollowedInsideTheSheet`; walked on iOS 27.2 with real key taps, three posts in a row.

### Autofocus does not raise the keyboard (both apps) - a platform limit

The ask / tip form's textarea carries `autofocus`; in both apps the field is focused when the native modal opens, but
no keyboard comes up (iOS shows the caret without a keyboard). **Not fixed, by design of the platforms**: WKWebView shows
the keyboard only during a user gesture (phase-4-comments.md D-one-surface records the same for `?compose=1`); the
only switch is UIWebView's old `keyboardDisplayRequiresUserAction`, which WKWebView has only as a private API - not
used (App Review, V1-PLAN). Android's WebView did not raise the IME for it either (the walk; Chromium shows it for a
script's focus only in some cases - not relied on); the shell
could call `InputMethodManager.showSoftInput` on a bridge message (the native search field does that for its own
`EditText`, `MspSearchFragment`), but no bridge component exists for a web field and building one for this is not worth
a new native contract. The player taps the field (it is first on the form, the button right under it). The `autofocus`
stays: it puts the caret there for a keyboard user and a screen reader on the web.

### Focus after posting a comment

The spec (phase-4-comments.md) says focus stays in the composer after posting; on the phone the keyboard closed. The tap
on Post took the focus off the field. `result_comments_controller.js` now cancels the Post button's `mousedown` while
the field has the focus (the click still posts), and the stream answer's morph keeps that same field node, emptied and
focused (`NativeKeyboardKeepScriptTest`, real Turbo 8). Web and apps alike. The new comment pushes the composer down:
after a successful post with the field still focused the form is scrolled into view (`scrollIntoView({block:
'nearest'})` 50 and 300 ms later - enough where the viewport shrinks with the keyboard, Android; the iOS app's keyboard
controller looks again on `turbo:submit-end`). The iOS app skipped this from 2026-12-12 to 2026-12-19 (see "After Post" above:
`keep()` measured the visible part wrong once iOS had panned); since the fix all three keep the keyboard up after Post
with the composer visible.

### The web modal scrolled its ✕ away (iOS)

In the result detail's web modal inside the iOS app, typing in the composer panned the visual viewport, and the fixed
modal's header with its ✕ went off the top. Left open on 2026-12-12; fixed by "Sheets above the keyboard" below.

## 2026-12-15: sheets above the keyboard (iOS)

Reported by a player with a video (iPhone, App Store build, iOS 26): collection → select puzzles → "Move to…". The
keyboard covered the sheet's Collection field and the list of collections, so the only thing left to do was to type blind.

**Root cause.** iOS does not shrink the layout viewport for the keyboard. Measured in the app (iPhone 17 Pro simulator,
keyboard up): 675 px layout viewport, **362 px left on iOS 27.2, 345 px on 26.1**. A web modal is `position: fixed` and as
high as the layout viewport, and our bottom sheets align to its end - right under the keyboard (field at 446-469, its
list at 485-687). The picker helper (`fit()`) could not help: it scrolls, and the sheet had nothing left to scroll. Every
web modal with a field low enough was affected, not only this one.

**Fix** (website only - no app build, every installed version gets it):

| Where | What |
|---|---|
| `native_keyboard_fields_controller.js`, `keep` mode (iOS only) | While the keyboard is up (`overlap()` ≥ 80 px) `<html>` carries `native-keyboard-up`; off with the keyboard, on disconnect and before Turbo keeps a copy. Publishes `--native-viewport-page-bottom` besides the two variables it had. |
| `_native-app.scss` | With that class `.modal` is as high as what is left above the keyboard and its bar, the `data-modal-sheet` ones (sized in `dvh`, under an ID) too. White goes on behind the floating bar and the keyboard's round corners. |
| `reveal()` + `sheetDelta()` (`native_keyboard_keep.js`) | A plain field in the sheet (a description, a note) is scrolled into view inside the sheet's own scroller. iOS pans the page for it instead, and a sheet that follows the visible part never got its field up that way. |
| `fit()` | A picker in a sized sheet is measured against the sheet's own box: once iOS has panned, client coordinates no longer start at the layout viewport. |

iOS reports the new size as the keyboard starts to move, so sheet and keyboard rise together (video, frame by frame).

**Tried and dropped - do not add again:** scrolling the page back while the keyboard is up (the chat does that). Here it fights
iOS's own animated scroll: the sheet swung by up to 144 px instead of 17. With real key taps nothing pans at all;
XCUITest's `typeText` hides and shows the keyboard and so made the pan up.

**The page behind** (2026-12-28). iOS moves the page behind a sheet up when the field sits low, and leaves it there: after
"Pieces" in the scanner's "Puzzle not found" the page stood 127 to 208 px further down, the camera's picture mostly out of
view while people go on scanning (simulator, iOS 27.2; only when the page is long enough to scroll). The place is
remembered with the first cursor in the sheet (`rememberPageBehind()`) and put back when the keyboard is gone, never
before (the paragraph above). A page somebody else moved meanwhile stays: the scanner scrolls to the row of a new puzzle.

**WebKit paints nothing `position: fixed` below the layout viewport**, which is where the keyboard is after a full pan
(a field at the end of a long sheet, 313 px): the white strip is therefore placed on the page (`position: absolute`).

**What it costs (open, TODO):** in New gallery on iOS 26.1 the ↑ of the keyboard's bar no longer goes from the
description to the title. It did before the fix (same walk, checked): the taller sheet kept the title in its box, now it
is scrolled out of it and ↑ does nothing. Reached by scrolling the sheet with a finger. On 27.2 ↑ works. Accepted: a
field one drag away against a sheet that could not be used at all.

**Walked** (Debug build of main against a local server, XCUITest with key taps, iOS 26.1 and 27.2): Move with an existing
collection through to "2 puzzles moved", Move with a new collection and its description, Lend, Edit collection, the
result detail's composer (✕ stays in reach), New gallery. Outside sheets, where the same script works: the add form's
brand and puzzle pickers and the composer on a result's comments page. Android: not walked - nothing changes there (no class, no new
variable; its WebView shrinks with the keyboard). Tests: `NativeKeyboardKeepScriptTest` (`sheet`).

**Seen on the add form, repaired 2026-12-25:** once iOS had panned the page for the puzzle picker, its list was measured
too tall and ended under the keyboard (list 59-541, 345-362 px visible), "Add as a new puzzle" with it - `fit()` added
`viewport.offsetTop` to client coordinates that already start at the visible part; it asks `visibleClientTop()` now, like
`keep()`. In the iOS app the words over a picker ("Artist") also stay in view when it goes to the top (`labelAbove()`),
unless the list would be left with less than 160 px. With `LISTS_TO_KEYBOARD` (admins, 2026-12-30) also in the Android app, with an × beside
them, and the list ends inside a row (`docs/design-system/forms.md` "On a phone the list goes down to the keyboard"; the words need less room there, 7 rem for the list).

**A picker at the end of a short page (2026-12-28, a player's report about the add form's Collection).** In Collection mode the
page ends soon after the field, so `fit()` could not scroll it to the top: the list stayed under the keyboard, "Add as a new
collection" with it. In the iOS app such a page now gets the composers' spacer (`ensureRoom()`), only as long as the list is open.
Once it closes, the spacer shrinks to what holds the page where it is - a choice moves nothing - and the rest goes with the next
scroll up. When the keyboard goes, the page glides to its own end (a jump with "Reduce Motion"); the composers' page does the same
now. A page that is left does not glide, and a glide that runs already is stopped on `turbo:visit`: Turbo's jump to the top fell into it
and the next page slid up its last 37 px (iPhone, iOS 27.2). Never in a copy for Back, not in a sheet, not on Android (its WebView shrinks with the keyboard). When the page cannot be measured it scrolls
as far as it goes, as before. Measured in desktop Chrome with the app's user agent and a played keyboard at 402x700 (362 px seen)
and 375x603 (290): Collection was under the keyboard and ends above it now; event, pair, brand and "Move to" need no spacer. Walked in the app on an iPhone (393 pt wide, iOS 27.2): the list ended at
417 of 343 px before, at 192 now; a choice, a comment, an answer, saving and leaving with the keyboard up move nothing else. On an iPhone SE
(iOS 26.1): 272 of 265 before, 191 now. There the brand list ended under the keyboard too (344 of 265): 111 px were left beside its help
line, and `fit()` left a list its own height below 120. On iOS it now takes what is left from 64 px (two rows) on. Tests: `NativeKeyboardKeepScriptTest` (`end-of-page`).

**A tap into a field whose list is open (2026-12-25).** It was noted here as "right after picking a brand, a tap on the
puzzle field often brings no keyboard" - it is no fault of iOS: once a brand is chosen the form opens the puzzle list by
itself, caret in the field and keyboard up, and Tom Select closes an open list when its field is tapped, the keyboard goes
with it (the same with a mouse, in Safari and without this script). In both apps such a tap now does nothing
(`isOpenPickersField()`, the click is stopped before Tom Select hears of it), like Tom Select itself does once something
is typed. Only the text field: the ×, the arrow, a marked entry, a tap elsewhere and a picker without a text field work as
before. In phone browsers the tap still closes the list. iOS answers such a tap with its own menu at the caret ("Paste |
AutoFill"), as in every text field that has the caret already; it can lie over the first row, and the next tap may only close it.

**A list that is answered late (2026-12-25).** The artist picker asks for its artists with the first tap. `fit()` looked at 0,
150 and 450 ms; with an answer after that the list ended under the keyboard (264-364 of 345 px) until the first letter, which
then moved the field (210 to 34) - on a page's first opening only, later the list is there. `fit()` now also runs whenever
the open list gets other rows: the field moves once, with the answer.

**iOS' own "Paste | AutoFill"** over a list's first row is no fault of the pickers: iOS shows it on a tap into any field that
already has the caret (seen on a plain field too), and the next tap closes it.

**2026-12-25, the same window in a `<dialog class="modal">`** (My fields, the participants sheet's pickers): the browser
centres a `<dialog>` that is lower than the page, so the shortened window stood half behind the keyboard (165 px too low,
iPhone 17 Pro, iOS 26.1). `dialog.modal` has `margin: 0` now. The white behind the accessory bar is there twice for a dialog: in
the dialog, because it lies above the page, and on the page for the part iOS has panned below the layout viewport.

### Fields above the keyboard (2026-12-25)

**`scrollBy()` moves an element twice.** iOS 26.1, measured without a keyboard: from 300, `scrollBy(0, 100)` says 400 at once
and stands at 500 half a second later; `scrollTop += 100` and `scrollTo()` stay at 400. The smooth `scrollBy()` and
`window.scrollBy()` are right. `reveal()` overshot, corrected itself twice as far and could end with the field half under the
window's head ("My fields"). It sets `scrollTop` now. **Never `scrollBy()` an element without `behavior: 'smooth'`.**

**A text of several lines on a page** ("Additional info" of a result): WebKit brings up the caret's line only, the field's lower
edge stayed 14 px under the accessory bar. `keptFieldOf()` keeps every `<textarea>` of a page now, by itself, without the
form's button; what stands on the keyboard by itself (a docked bar, a conversation) is left alone.

**The last field of a page** (2026-12-30). WebKit brings a field of one line up by itself, but only as far as the page scrolls: where
the page ends soon after the field, it stayed under the keyboard and could not be scrolled up by hand. Measured in the app (iPhone 17 Pro
simulator): "Add to the puzzle database" ended its last field at 488 of the 343 px that are left, "Only a puzzle" its barcode at 568 of
369. Such a page gets the composers' spacer now (`ensureRoom()`), and the field ends 8 px above the bar (`onlyAtPageEnd` of `keptFieldOf()`,
`pageEnd()`). The sentence under the field, its help
or what is wrong with it, comes up in the same move (`boxWithWords()`, by the field's `aria-describedby`): the bar cut it in half.
Where the page is long enough nothing is moved: WebKit does it, and two scrolls would be two moves. Field and sentence come up,
its form's button with it only by the class `keyboard-keep`. Not in a window, a `<dialog>`, a fixed bar or a picker; not on Android.
Tests: `NativeKeyboardKeepScriptTest` (`last-field`).

**The participants sheet's person** (a full-screen `<dialog>` without `.modal`) was not in `OWN_SCROLLER`: its lower fields stayed
behind the keyboard. It is sized and filled like the windows now, and in this app only
the part under its head scrolls.

**A search whose results open under it** asks for their room with `scroll-margin-bottom` on the field; `reveal()` adds it.
**A field that is wrong** asks the same way for the sentence under it, up to two lines (`_window.scss`): it went under the buttons, which
get higher in that moment. In a phone's browser `window_keyboard.js` does the same (`boxWithRoom()`).

**The search above a list** goes to the top of the page at the tap, in the browsers and the apps
(`docs/design-system/filters.md` "The search goes to the top on a phone"). Measured: WebKit's own focus undoes a scroll of the same
tap 450 ms later and centres the field; with `focus({ preventScroll: true })` on `mousedown` the page stays and the keyboard comes.

Walked in the app (iPhone 17 Pro, iOS 26.1), typed with the keyboard's keys and saved: My fields and an own field while adding a
result, the edit window, Suggest a change (with ↑ and the artist picker), a result's comment, a person's note and profile search.

## 2026-12-19: the multiscan tray's bar above the keyboard (iOS)

Reported by a player with a screenshot (iPhone app, 2026-12-18): scanner → "Borrowed from…" → the "from" picker. The tray's
action bar (`.multiscan-action-bar`) is `position: fixed; bottom: 0` on phones, and iOS keeps the layout viewport as
high as without the keyboard. The field and its list stayed under the keyboard. `fit()` scrolls, and a fixed bar has
nothing to scroll.

**Fix** (website only, iOS app only, like the sheets above):

| Where | What |
|---|---|
| `MultiscanTray.html.twig` | The bar carries `data-native-keyboard-dock`. |
| `_native-app.scss` | With `native-keyboard-up`, a `[data-native-keyboard-dock]` with the focus inside sits on the keyboard: `top` = `--native-viewport-top` + `--native-viewport-height`, `translateY(-100%)`, no safe-area padding. A Tom Select list in it opens upwards. Phones only (below lg the bar is fixed, from lg sticky in the page). |
| `fit()` | In a docked bar the list gets the room up to the top of what is left (measured from the bar's end, which sits on the keyboard), never scrolled. |

The collection picker and the note of the same bar get it too. **Not walked on a simulator yet** (2026-12-19).

**Swept the same day for other fixed bars with fields** (every `position: fixed/sticky` + `bottom` in `assets/styles`):
only the two picture editors were affected - the result picture and the month recap (`.rpe`, fixed over the whole
screen, the caption field in the bottom panel, no keyboard handling). With `native-keyboard-up` the editor now takes
what is left above the keyboard and the picture gives up the height. The puzzle filters sheet has its own care
(`fitAboveKeyboard()`), the chat follows the visual viewport, the composers are in the page's flow; the other bars hold
buttons only. Organiser-only and unsure: the participants sheet's person editor on phones (a full-screen `<dialog>`,
its note textarea). Not walked on a simulator.

## 2026-12-22: the scanner's not-found sheet above the keyboard (iOS)

Reported by the same player with a video (iPhone app 1.3.0): scanner → a code the catalogue does not know → "Puzzle not
found" → "Find it in the puzzle database". The keyboard covered the search field and its results, so the name was typed blind;
only now and then did iOS pan the page far enough to show it.

**Why the two fixes above missed it.** The multiscan tray's sheets (`.multiscan-sheet` in `_multiscan.scss`: the
not-found sheet, the action sheet, the skip confirmation) are its own `position: fixed; bottom: 0` boxes, not Bootstrap
modals, so the `.modal` rule never reached them. And the 12-19 sweep looked for bars, not sheets, and passed this one.

**Fix** (website only, iOS app only, like the sheets above):

| Where | What |
|---|---|
| `_native-app.scss` | With `native-keyboard-up`, `.multiscan-sheet` sits on the keyboard (`top` = `--native-viewport-top` + `--native-viewport-height`, `translateY(-100%)`) and is at most as high as what is left, less 12 px (as the dvh sheets). Its body scrolls. The opening animation moves `translate` now (`_multiscan.scss`), so it never fights this `transform` and nothing replays when the keyboard goes. Skip / Remove (the footer) wait until the keyboard is down, so the room goes to the results; with the form of a new puzzle open the footer stays with "Add puzzle" alone (since 2026-12-25; on Android too since 2026-12-30, by `is-typing` of `assets/phone_bar.js`). The white strip behind the keyboard's bar applies to it as well. Tablets keep their centred card, 24 px above the keyboard. |
| `native_keyboard_keep.js` `OWN_SCROLLER` | `.modal, .multiscan-sheet`: a focused field in the sheet is scrolled into view in the sheet's body (`reveal()`), never the page, and the brand picker of the quick add is measured against the sheet (`fit()`). |

Tests: `NativeKeyboardKeepScriptTest` (`sheet` scenario, scanner part + the style rule).

**Walked** in simulator Safari (iPhone 17 Pro, iOS 26.1, XCUITest key taps), on a static copy of the sheet with
`html.native-app` and the keyboard controller in `keep` mode, main's build against this one. Safari pans the page for the
focused field, so main showed the field there too: Safari is no reproduction of the app, where real key taps pan nothing.
The branch: the sheet on the keyboard, the field and about three result rows in sight while typing (Safari's address pill
takes some 40 px the app does not have), the sheet back at the bottom with its footer once the keyboard is down, no
replayed opening animation. Not walked in the app itself.

**Checked for the same gap:** the boxes the 12-19 sweep would list (`position: fixed` with a `bottom` in
`assets/styles`) that are sheets - the insights line-up sheet, the Home feed sheet, the recap sheet - and the selection
bars hold no text fields. Not checked: boxes placed with `inset`, `<dialog>` elements (the participants sheet's person
editor stays open from 12-19).

### The from list behind the camera (2026-12-22, follow-up)

The same player, the same day, after the fix above (video, iPhone app): the not-found sheet works, but the tray bar's
"from" picker now opens its list into the camera. Docked on the keyboard (12-19), the bar sits high on the screen and its
list opens upwards over the camera card. The camera's layers carry their own `z-index` (`app.scss`: video 20, read
overlay 30; `_multiscan.scss`: flash 35, buttons 40), and the viewfinder makes no stacking context, so they stacked with
the page above the fixed bar (9) and its list: only the options below the camera could be read. Before the dock the bar
stayed at the screen's bottom and the list seldom reached the camera.

**Fix:** `.multiscan-scanner { isolation: isolate; }` (`_multiscan.scss`). The camera card keeps its layers in their
order among themselves and sits under the bar as a whole, on the web too, where a page scrolled under the fixed bar no
longer shows the camera over it. Test: `NativeKeyboardKeepScriptTest::testTheTrayBarsListsOpenOverTheCamera` (the rule;
jsdom has no layout). Checked in headless Chrome on a static copy of the card and the bar with its list open over the
camera (`elementFromPoint` on every option): main's CSS - the first five options under the video, the sixth under the
zoom pill, as in the video; with the rule - none. Stacking is plain CSS, the same in WebKit; not walked in the app.

Every other camera (`_barcode_scanner_viewfinder.html.twig`: the add form, the scanner panel, the site and global
search, the puzzle search, the improvement list, adding to an event or shared collection) has the same layers in the
page's stacking. Not checked whether one of those pages has a fixed bar or list that can meet the camera; none was
reported.

## 2026-12-23: windows in a phone's browser

Since that day every window comes from the bottom in a phone's browser too, where the keyboard comes. Walked before it went
out: Safari on the iPhone simulator (iOS 27.2) with key taps, new and old look, and Chrome 133 on the Android emulator (new look):
Lend, Edit time (note, puzzle list), New message, a comment, New gallery - field and button above the keyboard, the window back in
its place after it.

- **What was wrong:** Safari lays the keyboard over the page (695 px of layout viewport, 365 px left).
  A short window is fine: Safari moves its view up to the field, the button comes with it. In a tall one (Edit time) Save ended
  under the bar and could not be scrolled up, with the old look as well; in New gallery the buttons were out of reach until the
  keyboard went (seen with the new look, the old one was not walked): `.modal` and `.modal-body` keep their scrolling to themselves (`overscroll-behavior-y: contain`, against pull-to-refresh), so Safari never
  moves its view further.
- **Fix:** `assets/window_keyboard.js` publishes what the keyboard still covers of the layout viewport as `--window-keyboard-room`
  on `<html>` (0 again with the keyboard or the window gone), `_window.scss` adds it: a window that scrolls as a whole can be
  scrolled that much further and nothing in it moves by itself; where only the body scrolls, the body gets lower and the buttons
  stand on the keyboard. Not in the apps: `native-keyboard-up` (above) and Android's WebView do it there.
- **Chrome** keeps the layout viewport too (783 px, 471 left) and moves its view further by itself; there the room matters where
  only the body scrolls.
- **Safari's own, unchanged:** behind its glass bar the page shows below the window, and the page behind scrolls along when a
  finger drags a short window with the keyboard up.

Test: `WindowKeyboardScriptTest`.

## 2026-12-29: the list in "Move to…" ended behind the buttons

Seen in the iPhone app: with the keyboard up one and a half lines of the list, the rest behind the window's buttons. `fit()` measured
the free room down to the end of the window (`.modal`), and since the buttons stay in a foot of their own, the fields end earlier. It
now measures against `.modal-body` where only that scrolls, and no longer keeps the web header's height free above a field in a
window. The buttons step aside while somebody types (`docs/design-system/windows.md` "A list over the keyboard"). Website only, every
installed app gets it.

Walked in headless Chrome with the apps' user agents and a page (Android) or a visual viewport (iPhone) as low as the keyboard leaves
it: 390, 320, a phone on its side. Not walked: the simulator, the emulator, a real phone.
