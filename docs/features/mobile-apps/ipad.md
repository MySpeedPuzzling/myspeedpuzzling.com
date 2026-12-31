# The iPad app (apps 1.6.0) - plan

Until 1.5.0 the iPhone app was iPhone only on purpose; an iPad shows it in a phone-sized window. From 1.6.0 it is an iPad app: every window
size, both ways up. Same shell, same website, same five places. Nothing here was seen on an iPad yet: what has to be looked at stands under
"To walk", and until then a sentence marked **(walk)** is what Apple's documentation says, not what we saw.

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
| **Where the tabs stand** | Where iPadOS puts them: at the top when the window is wide, in the same strip as our buttons; at the bottom, as on the phone, when it is narrow. iPadOS 17: always at the bottom **(walk)** | [Tab bars](https://developer.apple.com/design/human-interface-guidelines/tab-bars): "near the top of the screen"; [toolbars](https://developer.apple.com/design/human-interface-guidelines/toolbars): both may share the strip. The website's bar on a tablet stands at the top too | A sidebar (`sidebarAdaptable`): Jan wants no column at the side. Tabs held at the bottom at every width: a stretched phone; kept as the way back if the top strip gets too full (one line, `traitOverrides`) |
| **What is in the top bar** | The phone's: ☰ and the logo left, Search, Messages, Notifications right, the tabs between them. Only this bar, never the website's tablet bar as well | One bar, the same functions at every size | Leaderboards, Events and Marketplace as further tabs: they would vanish when the window gets narrow |
| **The page's name in the bar** | As on the phone while the tabs are at the bottom. With the tabs at the top the middle is theirs, and the heading of a page stays on the screen longer anyway | The middle holds one thing | The name beside Back: it would push the tabs |
| **The menu (☰)** | The phone's: the page moves aside, the menu is 340 pt wide and never more | One menu to learn; a strip of 340 pt is Apple's own size for a side list | A popover at ☰: a second look of the same list |
| **Sheets** | The system's page sheet in the middle; from the bottom when narrow | [Sheets](https://developer.apple.com/design/human-interface-guidelines/sheets): page or form sheet on an iPad | Full screen |
| **Share** | A small window at the finger that asked for it | On an iPad the share sheet must be a popover ([UIActivityViewController](https://developer.apple.com/documentation/uikit/uiactivityviewcontroller)), and one without a source ends the app | In the middle of the page, as before: safe, but the arrow points at nothing. It stays the fallback, without an arrow |
| **Search** | The phone's full screen with the field in the bar, and a ✕ of our own | `showsCancelButton` is ignored on an iPad ([Apple](https://developer.apple.com/documentation/uikit/uisearchbar/showscancelbutton)): without the ✕ nobody would get out | A field in the bar of every page: another navigation than the phone's |
| **Keyboard on search** | Comes up at once | Whoever taps Search wants to type | Apple's advice to wait on an iPad without a keyboard: it is about search areas one passes through |
| **Turning, resizing** | Every orientation, every size, live. The page stays and only gets another width: no reload, a form keeps its words | [TN3192](https://developer.apple.com/documentation/technotes/tn3192-migrating-your-app-from-the-deprecated-uirequiresfullscreen-key): `UIRequiresFullScreen` no longer opts out with the iOS 27 SDK; all orientations are asked for | `UIRequiresFullScreen` and `UIRequiresFullScreenIgnoredStartingWithVersion`: the second only matters beside the first, we have neither |
| **Several windows** | One for now | The menu, the look, pushes, purchases and the lock screen card each know one window (`SideMenu.shared`, `Appearance.shared`, ...). Not free, and nobody asked | Two windows: a version of its own |
| **Keyboard shortcuts, pointer, Pencil** | What the system gives: hover on bars and links, ⌘C in fields, Scribble | "Only where free" | A set of our own: later, if people ask |
| **Widgets** | The sizes of the phone. iPadOS draws them large and scales them down ([Widgets](https://developer.apple.com/design/human-interface-guidelines/widgets)) | They read their own size | The extra large one: iPad only, a drawing of its own |
| **Lock screen card** | As built. An iPad shows it on the lock screen, never in an island ([Live Activities](https://developer.apple.com/design/human-interface-guidelines/live-activities)) | Nothing to build **(walk)** | - |

## What the shell needs for it

- **Never a popover without a source.** `SharePopover` is the only place that makes a share sheet and it cannot be made without a place;
  `ios/check-popovers.sh` fails the build when another file makes one, an action sheet or a popover. The rest is safe by kind: alerts, page sheets
  (Hotwire, the Verify page, Safari), the menu behind ⋯ (it grows from its button), WebKit's own file and photo picker, the system's sign-in,
  purchase, "manage subscription" and rating windows (each gets our window or scene).
- **The bars' room** (`GlassTabBar`, `TabBarContrast`): nothing is kept free at the bottom while the tabs stand at the top (`TabsPlace`).
- **The menu while the window changes**: it takes its new width where it is, open or closed, and a finger lets go of it.
- **The window's three dots** lay over the menu's heading: the menu starts below them (iPadOS 26, `cornerAdaptation`).
- **Back's picture**: Hotwire shows a picture of the page while it loads again. One of another width is taken away before, else a narrow page
  flashes in a wide window.
- **What every build is checked for** (`ios/check-devices.sh`): app and widget say iPhone and iPad, all four orientations, a launch screen, no
  `UIRequiresFullScreen`. On an upload also: **no iPad before 1.6.0**, so a repair of 1.5.0 never goes through the one-way door by accident.
- Not touched: push, quick actions, links from other apps, the scanner (the page's own camera), the icon (one picture of 1024 for all), crash
  reports (Sentry sends the model, so "iPad" is there; the size of the window is added as `app.window` = `narrow` / `wide`).
