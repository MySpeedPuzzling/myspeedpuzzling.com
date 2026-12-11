# Native menu and motion in the apps: research for Fredrik's feedback (2026-12-11)

Scope: the Android ☰ menu (and iOS for comparison), and every kind of motion in the apps: shell transitions,
sheets, and the web content inside the WebView. Research only. Nothing in the repo was changed.

Labels: **[src]** = read in primary source code or official docs during this research. **[k]** = from knowledge,
not re-checked live. **[verify]** = needs a device. There is no Android emulator or JDK on this Mac.

---

## 0. Fredrik's claims, checked

| Claim | Verdict |
|---|---|
| "A hamburger has its icon on the left" | **True.** Android's leading slot holds the navigation icon (☰ on top-level screens, ← on others). Material `MaterialToolbar` `navigationIcon` [src: [TopAppBar.md](https://github.com/material-components/material-components-android/blob/master/docs/components/TopAppBar.md)]; Navigation UI shows the drawer icon on top-level destinations and Up elsewhere [k: [developer.android.com/guide/navigation/integrations/ui](https://developer.android.com/guide/navigation/integrations/ui)]. |
| "A drawer slides in from the left and doesn't cover the whole screen" | **True.** A modal drawer comes in from the leading edge over a scrim (black 60 %). `NavigationView` max width defaults to 280dp [src: [NavigationDrawer.md](https://github.com/material-components/material-components-android/blob/master/docs/components/NavigationDrawer.md)]. Ours is a `BottomSheetDialog` forced to `STATE_EXPANDED` (`MspWebBottomSheetFragment.onStart`), so it rises from the bottom to full height. |
| "The close button is not standard in Android" | **Mostly true.** Drawers and bottom sheets close with the scrim, Back or a drag, never a ✕. A ✕ is standard only on *full-screen dialogs* (M3). Ours comes from Hotwire's modal toolbar. On iOS a ✕ in a sheet is standard, so keep it there (HIG, below). |
| "Gmail: ☰ drawer on the left, a menu like ours behind the avatar on the right" | **True for Gmail** [k]. Gmail's avatar menu is account-only (switch account, Manage account), not a site menu. |
| "Animations aren't standard; you bypass Android's system" | **Half true.** Screens *are* native fragments (Hotwire Native, Navigation component). But the transitions are Hotwire's own: 500 ms alpha + 80dp slide tweens (`res/anim/enter_slide_in_right.xml` etc.) [src: Hotwire 1.4.1 AAR + `HotwireDestinationAnimations.kt`]. Android's own feel is Material motion (shared axis / fade through, emphasized easing) and predictive back. |
| "The 'Remove animations' setting is ignored" | **Very likely true for screen transitions** [src + verify]. Hotwire uses legacy `android.view.animation.Animation` (tween) resources. AOSP `Animation` has no global duration scale; only the WindowManager calls `scaleCurrentDuration` [src: [Animation.java](https://android.googlesource.com/platform/frameworks/base/+/main/core/java/android/view/animation/Animation.java)]. The system scale applies to `Animator`s [src: [ValueAnimator docs](https://developer.android.com/reference/android/animation/ValueAnimator)]. Our own shell animations (`PageLoading.kt`, `TopBarLift.kt`) are `ValueAnimator` / `view.animate()`, so they already obey. **Web content partly obeys**; see §3.3. |

**Not to take from him at face value:** "a proper hamburger menu" is no longer Material's newest advice (see §1.1). It is still very familiar to Android users, because Gmail, Drive, Calendar and Keep all keep one.

---

## 1. Android menu

### 1.1 Material status of the navigation drawer [src]
- Google's own Material Components docs say: *"The navigation drawer is being deprecated in the Material 3 expressive update. For those who have updated, use an expanded navigation rail."* [NavigationDrawer.md](https://github.com/material-components/material-components-android/blob/master/docs/components/NavigationDrawer.md) (M3 page: [m3.material.io navigation drawer](https://m3.material.io/components/navigation-drawer/overview)).
- The expanded rail is for medium and wider windows. On compact phones the bottom navigation bar (3 to 5 destinations) is the primary navigation [src: [BottomNavigation.md](https://github.com/material-components/material-components-android/blob/master/docs/components/BottomNavigation.md)]. **M3 Expressive has no phone-sized replacement for a "more" drawer.**
- The drawer components are still shipped and maintained: `NavigationView` + `DrawerLayout`, and the modal `SideSheetDialog`, both with built-in predictive back [src: NavigationDrawer.md "Predictive back", [SideSheet.md](https://github.com/material-components/material-components-android/blob/master/docs/components/SideSheet.md) "Modal side sheets"].
- Modal bottom sheets *"are an alternative to inline menus and simple dialogs"* on mobile [src: [BottomSheet.md](https://github.com/material-components/material-components-android/blob/master/docs/components/BottomSheet.md)].

### 1.2 Swiping in from the edge vs gesture Back [src]
- Google's own write-up of gesture navigation says: *"~3-7% of users (depending on the Google app) swipe to open the App Navigation Drawer - the rest … push the hamburger menu … This drawer swipe gesture is now overloaded with back."* Every attempt to tell the two apart *"led to users pulling in the drawer when they were trying to go Back."* [Android Developers Blog, Gesture Navigation: a backstory](https://android-developers.googleblog.com/2019/08/gesture-navigation-backstory.html).
- `DrawerLayout` keeps a "peek" (press and hold near the edge, then drag) under gesture navigation. A plain edge swipe is Back [src: [Gesture navigation: handling gesture conflicts](https://medium.com/androiddevelopers/gesture-navigation-handling-gesture-conflicts-8ee9c2665c69)]. With 3-button navigation the edge swipe still opens the drawer.
- **Conclusion on Jan's "swipe gesture maybe":** don't build a custom edge-swipe-to-open. Native Android users open the drawer by tapping ☰, and close it with Back (predictive), a tap on the scrim, or by dragging it back to the edge. Those come free with `DrawerLayout` or `SideSheetDialog`. Only a real `DrawerLayout` adds the system's own peek gesture.

### 1.3 How Google's own apps with a bottom bar handle secondary places [k, 2025 versions, verify on a phone]
| App | Bottom bar | Secondary places |
|---|---|---|
| Gmail | Mail / (Chat, Meet) | ☰ drawer on the left (inside the search bar), avatar → account dialog |
| Drive | Home / Starred / Shared / Files | **☰ drawer on the left** (Recent, Offline, Bin, Settings, Help) **+** avatar. Bottom bar and drawer together. |
| Calendar | none | ☰ drawer on the left, avatar |
| Play Store | Games / Apps / Search / Books | avatar on the right → account menu (Library, Payments, Settings, Help). No drawer. |
| Maps | Explore / You / Contribute | avatar → account menu with Settings / Help. No drawer. |
| Photos | Photos / Collections / … | avatar → account dialog with Settings. No drawer. |
| YouTube | Home / Shorts / + / Subscriptions / You | the **You tab** holds everything else; ⚙ inside it. No drawer. |

So both patterns are familiar on Android: ☰ drawer on the left (Gmail, Drive, Calendar, Keep) and avatar or "You" for account and settings (Play, Maps, Photos, YouTube). A ☰ on the right is used by none of them. That is what Fredrik means.

### 1.4 Jan's lean (drawer from the left), honestly assessed
**For it:**
- It is exactly what the ☰ icon promises.
- Drive proves a drawer and a bottom bar together is a Google pattern.
- It closes with a drag to the edge, Back and the scrim, with no ✕.
- `SideSheetDialog` and `NavigationView` have predictive back built in.
- TalkBack treats it as a dialog or pane.

**Against it, as risks to manage rather than blockers:**
- M3 Expressive is retiring it. It is still familiar in 2026, but Google is moving away from it.
- On pushed screens the leading slot belongs to ← Back, so the drawer is only on tab roots. That breaks our v5 rule "the right side is the same on every page". On a pushed page the player taps the tab (re-tap goes to the root) or goes Back first. This is exactly how Gmail and Drive behave.
- The logo leaves the leading slot on tab roots. It can sit right after ☰ as `MaterialToolbar` logo/title, as Drive and Gmail do inside their search bar.
- iOS and Android diverge. That is fine per CLAUDE.md "never one look forced on all three".

**Alternatives:**
- (B) ⋮ or avatar on the right → M3 modal bottom sheet, half height, drag handle, no ✕. Honest icon, small change, the Play/Maps/Photos pattern if we use the avatar. Weaker match to "a ☰ means a drawer", but there would be no ☰ at all.
- (C) Fold the menu into the Me tab, YouTube-style.

**Recommendation:** go with Jan's lean (A), built as a *modal side sheet from the start edge* (below). Users who know Gmail and Drive get what ☰ promises. No custom swipe-to-open. Keep (B) as the fallback if the shell work hits trouble.

### 1.5 Implementation in our shell (Hotwire Native Android 1.4.1, Material 1.12.0)
Current state [src]: `MENU_SHEET_ROUTES = ['native_menu']` → Android `$modal` = `context: modal`, `uri: hotwire://fragment/web/modal/sheet` (`NativePathConfiguration.php:412-445`) → `MspWebBottomSheetFragment` (`MspWebFragments.kt:255`), forced expanded with Hotwire's app bar (the ✕). The button comes from `templates/native/_nav_buttons.html.twig:93` (`data-id="menu" data-side="right" data-android-image="menu"`); the leading slot is the logo (`NavButtonComponent.kt:169`, `toolbar.navigationIcon = bar_logo`) on the first screen of a tab.

**Option A1 (recommended): `MspWebSideSheetFragment`**, a Hotwire destination at `hotwire://fragment/web/modal/drawer`:
- A `DialogFragment` whose dialog is a Material `SideSheetDialog` with `setSheetEdge(Gravity.START)`: scrim, drag to dismiss, predictive back built in [src: SideSheet.md]. Same structure as `MspWebBottomSheetFragment`, which mirrors Hotwire's `HotwireWebBottomSheetFragment`. It is still a modal-context destination, so a tap on a menu link is a default-context visit: Hotwire dismisses the modal and pushes the page on the tab, exactly as the sheet does today.
- Width: phone width minus 56dp, at most 360dp (MDC `NavigationView` default 280dp; 360dp is the M3 drawer spec maximum [k]). No ✕ and no app bar: the page's own heading is the drawer's headline.
- Path configuration: `uri: hotwire://fragment/web/modal/drawer` + `fallback_uri: hotwire://fragment/web/modal/sheet` (the pattern search already uses), so older builds keep today's sheet.
- Button: the server sends ☰ as a *leading* button on tab-root pages for shells advertising a new capability (e.g. `nav-drawer` in the user agent's bridge components), and no right-side ☰ on any page for them. `NavButtonComponent` needs `data-side="left"` support for a button (today the left slot is the logo or ←). The logo moves to the toolbar logo after ☰, still tappable → Home. **Never a ☰ on pushed screens** (← there).
- Menu page on Android (`native_menu`, `is_android()` + capability): restyle Variant 1 as an M3 drawer list. One column, 56dp rows, 24dp icon + label, a rounded active-indicator pill for the current page, section headlines, the account block at the top. iOS keeps Variant 1.
- TalkBack: the ☰ content description "Open navigation menu" (6 locales), the pane title = the menu's title, focus moves into the sheet, Back closes it.
- Effort: about one day of shell work + the server template/capability + tests (`NativeContractTest` for the new uri/capability, the path config tests). A new Android binary is needed.

**Option A2: a real `DrawerLayout` in `MainActivity`** around the tab hosts, with a WebView (its own Hotwire navigator host) as the drawer:
- Gives the system "peek" gesture, and `NavigationView` gets predictive back for free.
- But it needs a second Hotwire session/navigator host that routes its visits into the active tab's navigator, plus web-in-NavigationView hacks.
- Several days of work and more fragile (Hotwire's navigator assumes one host per tab). **Not recommended** for v1.

**Option A3: a fully native `NavigationView`** fed by JSON from the server: the most native look and ripple. It duplicates the menu's data contract (account chips, admin and moderator items, `NativeMorePageTest` parity), so it is a bigger contract change. Possible later.

---

## 2. iOS

- HIG Sheets [src: [developer.apple.com/design/human-interface-guidelines/sheets](https://developer.apple.com/design/human-interface-guidelines/sheets)]:
  - Medium detent ≈ half height; "consider supporting the medium detent to allow progressive disclosure".
  - "Include a grabber in a resizable sheet".
  - "Support swiping to dismiss a sheet. People expect to swipe vertically to dismiss a sheet".
  - Cancel/Close buttons are standard in sheets.
  - Our iOS menu already matches: `modal_style: medium`, grabber, swipe down, ✕ (iOS 26's glass close button replaces "Done").
- Tab bars [src: [HIG Tab bars](https://developer.apple.com/design/human-interface-guidelines/tab-bars)]: iOS has no drawer convention. Overflow beyond the tabs is a "More" list. Apple's own apps reach account and settings from an avatar or toolbar button that opens a sheet (App Store, Music) [k].
- **Keep iOS as is.** One optional nuance for Jan: iOS's own glyph for "more actions" is `ellipsis.circle` (a pull-down menu), while `line.3.horizontal` reads as a list or menu. ☰ opening a sheet is acceptable on iOS. It is not a convention conflict the way it is on Android.
- iOS motion [src: repo]:
  - Hotwire Native iOS uses `UINavigationController` push/pop and UIKit sheets: system motion, honouring Reduce Motion automatically. The only custom piece is the search screen's `.crossDissolve` (`SearchScreen.swift:50`).
  - Our own fades (`LoadingState.swift`, `LaunchCover.swift`) already check `UIAccessibility.isReduceMotionEnabled`. Nothing to change.

---

## 3. Motion

### 3.1 Android screen transitions (Hotwire) [src]
- `HotwireDestinationAnimations.defaultNavOptions()` (Hotwire 1.4.1):
  - push = `enter_slide_in_right` / `exit_slide_out_left`
  - pop = `enter_slide_in_left` / `exit_slide_out_right`
  - modal = `enter_slide_in_bottom` / `exit_slide_out_bottom`
  - All are `res/anim` tweens: 500 ms (exit-bottom 250 ms), alpha 0↔1 + 80dp translate, decelerate(3) / accelerate(1.5).
  - `clear_all` even uses exit animations as enter.
  - This is a fade-heavy web-like slide, not Android's. Hotwire's choice, not the platform's.
- Hook: `HotwireDestination.customNavigationOptions(newLocation, newPathProperties, action): NavOptions?` (`Navigator.navOptions()` uses it before the defaults) [src]. We can override in `MspWebFragment` and the sheet fragment. App resources with the same names would also override the tweens, but they can't change their *type* (anim → animator).
- **Predictive back** [src]:
  - The manifest opts in (`enableOnBackInvokedCallback="true"`, targetSdk 36), and Fragment 1.8.6 / Navigation 2.8.9 support in-app predictive back.
  - androidx Fragment's `DefaultSpecialEffectsController` seeks only `AnimatorEffect` and seekable `TransitionEffect`. `AnimationEffect` (tweens, what Hotwire uses) can't be seeked [src: [DefaultSpecialEffectsController.kt](https://github.com/androidx/androidx/blob/androidx-main/fragment/fragment/src/main/java/androidx/fragment/app/DefaultSpecialEffectsController.kt)].
  - So today the in-app back swipe shows no preview of the previous screen: another non-native feel. Docs: predictive back for fragments needs Animator or AndroidX Transitions (Fragment ≥ 1.7, Transition ≥ 1.5) [src: [developer.android.com: support animations in Views](https://developer.android.com/guide/navigation/custom-back/support-animations-views)].
- **"Remove animations"**: tweens aren't scaled (above). Animators and AndroidX Transitions are (Animator duration scale = 0 → they end immediately) [src: ValueAnimator docs].
- **Native fix (new Android binary):**
  - `customNavigationOptions` returns NavOptions *without* anims.
  - The web fragments set Material `MaterialSharedAxis(X, forward)` / `(X, backward)` as `enterTransition` / `exitTransition` / `reenterTransition` / `returnTransition` (AndroidX, `com.google.android.material.transition`, theme durations + emphasized easing) [src: [Motion.md](https://github.com/material-components/material-components-android/blob/master/docs/theming/Motion.md) "Shared axis", "AndroidX (preferred)"].
  - Result: Material's forward/backward pattern, a predictive-back preview, and nothing to see when the system says "Remove animations".
  - Alternative with the same result: `res/animator` resources copying the platform's default activity open/close (as Animators). Shared axis X is what Android's Settings and Material document for forward/back navigation [k for Settings].
  - Modal context: Material's bottom sheet / side sheet dialogs animate themselves through window animations, which are scaled by the system. Keep them; no Hotwire tween there.
  - `clear_all` (sign-in/out start-overs): no animation, or fade through.
  - Tab switches stay instant, as in Google's own apps.

### 3.2 Our shell's own motion [src]
`PageLoading.kt` (`ValueAnimator`, `view.animate()`, `AnimatedImageDrawable` stopped when animations are off) and `TopBarLift.kt` (`ValueAnimator`) already follow the system scale. No change needed.

### 3.3 Web content in the WebView [src]
- **Android WebView does get `prefers-reduced-motion` from "Remove animations":**
  - Chromium's Android `AccessibilityState.prefersReducedMotion()` returns `getAnimatorDurationScale() == 0.0` [src: [AccessibilityState.java](https://chromium.googlesource.com/chromium/src/+/main/ui/accessibility/android/java/src/org/chromium/ui/accessibility/AccessibilityState.java)].
  - Since Oct 2024 a change applies immediately, without a restart [src: [Chromium commit 69675d5](https://chromium.googlesource.com/chromium/src/+/69675d55196161ae80b8c9ba4b399a6634929066)]. That lives in the shared `content/` layer, which WebView uses [verify on a phone, 2 minutes].
  - iOS WKWebView maps Reduce Motion the same way [k].
- What obeys:
  - Bootstrap 5.2's own transitions (`$enable-reduced-motion: true`, the `transition()` mixin).
  - 18 controllers that check `matchMedia('(prefers-reduced-motion…')`.
  - Guarded blocks in some of our SCSS files.
- What ignores it (rough count): 169 `transition:` + 90 `animation:` declarations and 75 `@keyframes` in `assets/styles`. About 30 files with motion have no guard at all, among them:
  - `_native-app.scss` (13: press fades, modal slide-in)
  - `_variables.scss` (theme transitions)
  - `components/_navbar|_buttons|_shop|_carousel|_dropdown|_widgets`
  - `_multiscan`, `_copuzzler-picker`, `_user`
  - Also 11 JS files using `.animate()` / smooth `scrollIntoView` (some already guarded).
- **Fix (server-side, live on deploy, both apps + web):** one global reduced-motion reset, e.g.
  ```css
  @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { animation-duration: .01ms !important; animation-iteration-count: 1 !important;
          transition-duration: .01ms !important; scroll-behavior: auto !important; }
  }
  ```
  - It uses .01ms, not `none`, so `transitionend` / `animationend` still fire. Bootstrap modals and our controllers wait for them.
  - Exempt the indeterminate loaders that only show "busy" (spinner, upload progress) if they must keep moving.
  - JS: one helper `prefersReducedMotion()` for `.animate()`, smooth scrolls and Chart.js `animation: false`.
  - The web changes only for visitors who asked their OS for reduced motion. That is an accessibility fix, not a behaviour change.
- Web motion that feels un-native in the apps, and what the native equivalent would be:
  - **Bootstrap site modal** (`modal-frame`): in the apps it already slides 2rem up and fades (`_native-app.scss:578`), close to a sheet. Native equivalent: the path-configured native sheets we already use for many routes. Long-term: move frequent modal-frame flows to native sheets (per route, like `MODAL_READING_ROUTES`).
  - **Page fade-in**: done by the shell's loading screen (Animator), which already follows the system.
  - **Toasts** (Bootstrap fade, top/bottom): Android's equivalent is a Snackbar (slides up from the bottom above the nav bar); iOS has no toast. Optional: on Android, show our toasts at the bottom with a slide-up (CSS only, `is_android()`).
  - **Dropdowns** (Bootstrap, no motion): Android popup menus scale/fade in from the anchor. Low value, leave.
  - **Collapse** (height 350 ms): an acceptable expand/collapse; covered by the reset.
  - **Press feedback**: we tint on press (`_native-app.scss`); Android's is a ripple. Optional polish, not required.

---

## 4. Plan by vehicle

**Server-side deploy (live without an app update, both platforms):**
1. Global `prefers-reduced-motion` reset + JS helper (§3.3). Web visitors who chose reduced motion also benefit.
2. Android menu page restyled as an M3 drawer list (`native_menu`, Android + new capability only, so older builds keep Variant 1 in today's sheet).
3. Path configuration: menu uri → `modal/drawer` with `fallback_uri` `modal/sheet`. Nav buttons: ☰ leading on tab roots, no right ☰, for the new capability only.

**New Android binary:**
1. `MspWebSideSheetFragment` (SideSheetDialog, start edge, scrim, drag to dismiss, predictive back, no ✕), registered at `hotwire://fragment/web/modal/drawer`, and the capability in the user agent.
2. `NavButtonComponent`: a leading ☰ button on tab roots, with the logo moved next to it.
3. Transitions: `customNavigationOptions` without tweens + `MaterialSharedAxis` X transitions on the web fragments → Material motion, predictive back preview, "Remove animations" obeyed.
4. Verify on a phone: "Remove animations" on/off (screens, menu, page CSS: `matchMedia('(prefers-reduced-motion: reduce)').matches` in `chrome://inspect`), predictive back on Android 14/15/16, TalkBack in the drawer, 3-button navigation, RTL.

**iOS:** no change needed. Optionally `ellipsis.circle` instead of ☰ (Jan's call; not a convention break).

**Risks:**
- The drawer only on tab roots changes reach from pushed pages. That is accepted Android behaviour, but say it in the docs.
- `fallback_uri` keeps old builds safe. Never send a leading ☰ to a build without the capability.
- `customNavigationOptions` affects every visit: test replace, `clear_all`, modal dismiss and tab start-over (`TabStartOver`, `AuthStateTracker`) for blank or white flashes.
- The reduced-motion reset could freeze a loader that signals progress: exempt those.
- `mobile-apps.md` is at its size budget, so as-built notes go to `docs/features/mobile-apps/native-chrome.md`.

**Open decisions for Jan:**
1. Drawer built as a SideSheetDialog (A1, recommended: about one day, native behaviour, predictive back) or a real DrawerLayout (A2: adds the system peek gesture, several days, fragile with Hotwire)?
2. A custom edge swipe to open? Recommendation **no**: Google found 3-7 % use it, and it fights gesture Back. A2 would bring the system's own peek anyway.
3. On pushed screens: no menu (Android convention, recommended), or keep a right-side ⋮ there too (familiar from the avatar pattern, but two menu entry points)?
4. Menu content on Android: M3 single-column drawer list (recommended) or keep Variant 1's two columns inside the drawer?
5. Screen transitions: Material shared axis X (recommended, Material's forward/back pattern) or the platform's default activity-style slide (Animator copy)?

## Checked on the emulator afterwards (2026-12-11)

- With the three animation scales at 0 (Settings → Accessibility → Remove animations), the app's WebView reports
  `prefers-reduced-motion: reduce` - **but only after the app's process is restarted**: a running app (also after a
  page reload) still answers `false`. A CSS reset therefore covers a fresh start; the shell can tell the page sooner
  (it sees the scale itself - `ValueAnimator.areAnimatorsEnabled()`) if that matters.
- The emulator's WebView answers `(hover: hover)` and `(any-hover: hover)` false.

## Jan's decisions (2026-12-11)

1. **Menu build: A1**, a Material `SideSheetDialog` from the left (scrim, Back with predictive animation, a tap outside, a
   drag; no ✕). iOS keeps its half-height sheet.
2. **No custom edge swipe** - the left edge is gesture Back; ☰ opens it, Back / scrim / drag close it.
3. **Deep pages (Jan's idea): ← Back on the left and ☰ right next to it**, on every pushed page; on tab roots ☰ takes the
   leading slot with the logo after it. ☰ is therefore always on the left, the side the drawer comes from. Our own
   second leading icon (Material's bar has one leading slot): each 48 dp, nothing conflicts with gesture Back. No ☰ on
   the right any more for shells with the capability.
4. **Menu content: two columns, native look** (Jan: many items, scrolling) - M3-styled tiles (icon + label, ripple, the
   current page marked) in two columns inside the drawer (≤ 360 dp); long de/fr labels wrap to two lines - check all
   locales.
5. **Transitions: Material shared axis X**; the system animation scale applies ("Remove animations"), predictive Back.
   Plus the global `prefers-reduced-motion` reset in the pages.
