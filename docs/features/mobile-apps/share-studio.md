# Sharing pictures from the page (app 1.2.0)

The picture editor ([result-picture.md](../result-picture.md)) and the month recap ([month-recap.md](../month-recap.md)) hand
their finished pictures straight to the app: no upload, no temporary address, several at once, with real answers back.
Asked for by Jan on 2026-12-16, target version 1.2.0.

## What each shell gets

| Shell | Picture editor | Month recap | Instagram story |
|---|---|---|---|
| Web | as before | as before | - |
| 1.0 / 1.1.x (no `picture-share`) | as before: upload, signed 30-minute address, `share` / `image-actions` | nothing of it, its address leads to Statistics | - |
| 1.2.0 (`picture-share`) | straight from the page | card, link in Statistics, carousel editor | when Instagram is installed and the App ID is set |

A 1.2.0 shell on an older page works too: `share` and `image-actions` stay in it, unchanged.

## How the ability is found out

The component name **`picture-share`** in the user agent (`bridge-components: [...]`), like every other native feature:
`native_bridge_component('picture-share')` on the server, `hasNativeBridgeComponent('picture-share')` in scripts. Never by the
version number. A new name, not new events on `share`: an old shell drops an event it does not know without a word.

What may change while the app is installed (is Instagram there, can this phone save) is not in the user agent. The page asks
when the editor opens: `connect`.

## Messages

All on `picture-share`. Every message is answered **by its own id** - both libraries keep only the last message per event, so
`reply(to: event)` would answer the wrong one.

| Event | Data | Answer |
|---|---|---|
| `connect` | - | `{saves: bool, stories: bool}` - Android 9 cannot save; `stories` = Instagram can be opened |
| `picture` | `{batch, index, count, type, part, parts, data}` - base64, one part of one picture | `{result: received}` or `{result: refused}` |
| `share` | `{batch}` | `{result: opened, tells: bool}` at once; with `tells` (**iOS only**) `{result: completed}` or `{result: cancelled}` follows; `failed` |
| `save` | `{batch}` | `{result: saved}`, `denied` (iOS), `unsupported` (Android 9) or `failed` |
| `story` | `{batch, appId}` - the first picture is the background, the second (if any) the sticker | `{result: opened}`, `unavailable` or `failed` |

- The page sends the next part only after `received`, so there is one part in memory at a time, on both sides.
- **One way out after another** (`inTurn()`): the app holds one batch, two at once would both be refused. Save tapped right after Share
  waits for the app's first word to Share (or 10 s of its silence), then goes on by itself. It is one queue for both editors, and it
  moves on after a failure, a silence and a page that was left. Share and "Story" both open a window, so while one is on its way
  a tap on the other does nothing.
- Android never says whether something was shared: the system does not tell. It answers `opened` and nothing more.
- Waiting: 10 s for `received` and `opened`; saving has 30 s, as before; a share window may stay open as long as the player
  likes. No answer to a picture = the picture editor takes the old way (upload and address), the recap says it did not work.

## Why this transport

The Hotwire bridge takes JSON, so the bytes go as base64 (a third more). It is the channel both shells already guard: only the
page itself, only our own origin. Looked at and left:

- **An address inside the app** (iOS URL scheme handler, Android `shouldInterceptRequest`): Android does not give the body of
  a POST to the app at all.
- **`ArrayBuffer` messages** (Android `WebMessageListener`): nothing like it on iOS; two channels to guard instead of one.
- **The whole carousel in one message**: iOS copies a message several times on its way (dictionary, JSON text, data).

Measured in both shells (debug builds, the bridge's own logging off), by a script in the page that sent made-up JPEGs of these sizes in the
same messages, so without the drawing:

| | iOS simulator | Android emulator |
|---|---|---|
| One picture, 420 KB (a result as a story) | 26-33 ms | 34-59 ms |
| 5 pages of 330 KB (a month) | 125 ms | 134 ms |
| 10 pages of 1 MB | 0.6 s | 1.0 s |
| - the same in parts of 96 KB / 1.5 MB | 0.9 s / 0.5 s | 1.0 s / 0.7 s |
| 10 pages of 4 MB (the limit) | 2.6 s | 2.9 s |
| One picture over the limit (9 MB) | refused | refused |
| Memory of the app's own process (not the WebView's), during the whole test | 419 → 441 MB | 161 → 211 MB |

Parts of 384 KB stay: bigger ones win tenths of a second nobody sees and hold the page up for longer (a 131 ms frame on iOS instead of
70 ms), smaller ones are no faster. A computer is faster than a phone - real phones are still to be timed (docs/TODO.md).

## What the shell accepts

Only image bytes, whatever the page says. A batch is dropped as a whole when anything does not fit:

- JPEG or PNG by its first bytes **and** readable as that type, at most 8000 px a side;
- at most 10 pictures, 8 MB each, 40 MB together; a part at most 2 MB of text;
- `batch` is only compared, never used as a name. Files are called `MySpeedPuzzling-<n>.jpg`, in a folder of their own under
  the app's cache (`shared-pictures/<the app's own id>`);
- folders older than an hour go when the next batch begins and when the app starts - never right after a share window
  closed: the app that took the picture may still be reading it.

## Instagram stories

From Meta's documentation "Sharing to stories" (read 2026-12-16,
<https://developers.facebook.com/documentation/instagram-platform/sharing-to-stories>):

- **A Facebook App ID is required** since January 2023; without it Instagram shows "The app you shared from doesn't currently
  support sharing to Stories".
- iOS: `instagram-stories` in `LSApplicationQueriesSchemes`; the pictures on the pasteboard
  (`com.instagram.sharedSticker.backgroundImage`, `.stickerImage`, gone after 5 minutes), then
  `instagram-stories://share?source_application=<App ID>`.
- Android: intent `com.instagram.share.ADD_TO_STORY`, the background as data and type, the sticker as
  `interactive_asset_uri`, `source_application` = the App ID, read access granted to `com.instagram.android`. The page says nothing
  of Android 11's package visibility: our manifest names the package in `<queries>`.
- JPG or PNG; background at least 720 × 1280.

The App ID comes from the page, from the setting `INSTAGRAM_STORIES_APP_ID`
([feature_flags.md](../feature_flags.md)), empty = no button anywhere. So it can be switched on without a new app version.
**Its value is the ID of our Facebook sign-in app** (Jan, 2026-12-17). It stays a setting of its own, empty by default, and is never
filled from `FACEBOOK_APP_ID` by the code: it is set by hand, on production only, after the test builds of 1.2.0 are out.

**We never publish anything on Instagram, not even as a test** (Jan, 2026-12-17). Whoever tests this uses a small app of their own that
answers in Instagram's place, never the real one with an account.

The button is there only for a picture in the shape of a story: what lands in Instagram is what is on the screen. A label on a photo
goes as two layers, a whole picture as the background alone.

## Design

- The same buttons in the same place as before; the share window, the question for Photos and Instagram are the system's own.
- The recap opens like the picture editor: over the whole screen, with the shell's way out (`FULL_SCREEN_STORY_ROUTES`), no
  second Back. Its Save puts all the pages into Photos, in their order.
- After a month is shared the card is gone from the page under the editor too, without a reload. On Android only after Save (or the
  ×): an open share window may have been closed again, so it counts as nothing. Photos added in the result editor do join there once
  the picture is handed over, as before - a photo is never lost.

## Walked (2026-12-16, iPhone simulator with iOS 27, Android 16 emulator, made-up data)

- New apps: one picture and several shared and saved, the order kept in Photos; the share window closed again; both with the server
  switched off; the card, the editor and the link in Statistics. iOS also: Photos refused and allowed. On Android a receiver app of
  our own got all the pages in their order. Android 9, which cannot save, was not walked.
- 1.1.1 on the new pages, both platforms: shares and saves through the temporary address as before, no card, a month's address
  leads to Statistics. 1.0 and 1.1.0 were not walked: they have the same `share` and `image-actions`.
- A new Android app on a page without `picture-share` (taken out by hand): shares and saves through the address. Not walked on iOS,
  where those components did not change.
- Instagram cannot be installed there. With a small app of our own in its place the button shows; on Android that app got the
  photo and the transparent label, on iOS both were on the pasteboard under Meta's names. **The real Instagram is not tried.**
- 2026-12-17, both platforms, both editors: Share with Save 30 ms later - the window opens and all the pictures are saved. iOS: the app
  left and opened again with the share window open - nothing is sent when it is then closed, the added photo once when it is used.
- Found and fixed on the way: the Puzzled card that takes the month card's place after a share came in the month card's colours
  (the apps' page refresh keeps `class` and `style` of an element it matches) - both cards have an id of their own.

## Release notes - for whoever merges

1. Apple approved iOS 1.1.1 (build 1425), so `ios/` and `android/` may change in main again. The website part and the shell part are
   still separate commits, in this order: website, shells, version. The website part alone does nothing in any installed app:
   no shell announces `picture-share` yet.
2. The rule that opens the recap full screen is in the **shell** part: `BundledPathConfigurationTest` wants the server's rules
   and both bundled files to be the same, so they cannot be merged apart. So are the pins in `NativeContractTest`.
3. **The version bump is one commit of its own, the last one**, for both platforms. Whoever publishes on Google Play agreed to 1.2.0
   for Android (2026-12-17). It can be left out, or taken for one platform - then `AppVersionTest` has to
   be changed with it: it wants one number in both apps and in the changelog. In the changelog 1.2.0 stands above 1.1.1.
4. Store billing is untouched, and so is the icon.
