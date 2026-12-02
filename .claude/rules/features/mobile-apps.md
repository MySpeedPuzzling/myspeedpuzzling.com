---
paths:
  - "src/Controller/Native/**"
  - "src/Services/Native/**"
  - "src/Services/PlatformDetector.php"
  - "src/Twig/PlatformTwigExtension.php"
  - "src/Attribute/NotInNativeApp.php"
  - "src/EventSubscriber/NativeAppPurchaseGuardSubscriber.php"
  - "templates/native/**"
  - "templates/membership/native.html.twig"
  - "assets/native_bridge.js"
  - "assets/controllers/native_auth_gate_controller.js"
  - "src/EventSubscriber/NativeSignOutSubscriber.php"
  - "tests/NativeAppPurchaseCanaryTest.php"
  - "tests/Controller/Native/**"
  - "docs/features/mobile-apps/**"
---

# Native apps (iOS + Android, Hotwire Native)

Loaded when you touch the apps' server side. Design of record: `docs/features/mobile-apps/README.md` (decisions D1-D10),
progress: `STATUS.md` there.

- **Detection**: `PlatformDetector` (+ Twig `is_web()` / `is_native_app()` / `is_ios()` / `is_android()`, functions, never a
  global - worker mode) matches `Hotwire Native iOS|Android`, `Turbo Native iOS|Android` and our `MySpeedPuzzling iOS|Android`
  prefix; `assets/app.js` (`window.isNativeApp`, `html.native-app`), `assets/live_entry.js` and `live_results_controller.js`
  test the same markers - change them together. App HTML is never marked shared-cacheable.
- **No purchase in the apps (D5, permanent, never a flag)**: a controller that sells, unlocks or rewards membership carries
  `#[NotInNativeApp]` → `NativeAppPurchaseGuardSubscriber` answers 404 to app user agents before security runs; live
  components that only serve purchases go into `GUARDED_LIVE_COMPONENTS`. In templates every link to `membership` that
  invites to buy, every voucher / trial / referral piece sits behind `is_web()`; the membership page renders
  `membership/native.html.twig` (status only) in the apps. `NativeAppPurchaseCanaryTest` finds new purchase controllers by
  their imports and new template links by `path('membership'…)` - guard them or give a reason in its lists. Showing the
  apps a new business or members-only behaviour needs a new binary + Notes for Review (D7).
- **Endpoints** (all under `/native/`, robots.txt disallows it, `noindex`): path configuration
  `/native/path-configuration/{ios,android}_v1.json` (`NativePathConfiguration`, regexes built from the router, modal =
  sign-in funnel `MODAL_ROUTES`), tab start URLs `/native/tab/{home,puzzles,add,community,profile}` (one 302 to the final
  page; locale profile → Accept-Language → en), guest Home `native_welcome`. A locale-free route sets
  `UserLocaleListener::KEEPS_PLAYER_LOCALE`, or its fallback `en` overwrites the signed-in player's language.
- **Native features only through bridge components** advertised by the shell (`assets/native_bridge.js`): the barcode
  scanner uses the web scanner unless the shell advertises `barcode-scanner`.
- **The apps render a slimmed web header** until native chrome exists (phase 5; README "Web chrome in the apps"): no
  topbar (feedback, language and a member's Membership link live at the end of the site menu, `native/_menu_items`;
  moderators keep the topbar), no logo / sign-in / register / add icons / guest bell / My profile / Hub-Puzzles-Players
  items (the tab bar has them); no header at all on modal pages (`NativePathConfiguration::ALL_MODAL_ROUTES`); no
  footer. Web output must stay unchanged - every change sits behind `is_native_app()` / `is_web()`, server-side (never
  the JS `html.native-app` class, it flashes).
- **Native titles**: `<title>` in the apps = `native_title` block, default the part of `title` before the first " – ",
  without the site name; tab roots override it with `native_app.titles.*` (same words as the tab bar).
- **Auth in the tabs**: a tab root must be an ordinary page, never a modal - guest Add / Profile start on
  `native_sign_in_gate`. Sign-in / sign-up started there or on the welcome page carries `return=/native/after-sign-in`
  (`NativeHistoricalLocationController`), which sends the apps to `/refresh_historical_location` (modal closes, tab
  reloads; the gate redirects a signed-in player once). Never put `*_historical_location` itself into a link or query
  string - both shells match path rules against path + query. Guest-only pages carry `data-controller="native-auth-gate"`
  (revalidates on the `msp-native-auth` storage event / visibility); sign-out in the apps → `native_signed_out`
  (`NativeSignOutSubscriber`, `replace_root`). Tests: `NativeEndpointsTest`, `NativeWebChromeTest`.
