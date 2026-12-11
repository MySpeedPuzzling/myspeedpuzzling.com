# Share with more options - proposal (draft for Jan)

Trigger: Feifei (Android tester, 2026-12-11) copies the square result card into her Notion page; "Share to story"
did nothing and its meaning was unclear. Jan: "it should allow more options - bigger feature".
Already being fixed in the main session (not part of this proposal): the bridge path bug (absolute URL → the shells
dropped it; also Puzzled), the rename "Share to story" → "Share", the Android long-press image menu.

## 1. What exists today (as built)

| Surface | Control | What it shares | Code |
|---|---|---|---|
| Recap after saving a time | corner "Share" on the square card | square 800×800 card (`result_image`, `?e=` editor key) | `added_time_recap.html.twig`, `share_image_controller.js` - **dead everywhere**: `display:none` from md up, and below md painted over by `.result-card-frame` (#338) |
| Recap | link under the card ("Share to story" → "Share") | 9:16 story card (`result_social_story_card`, signed) | `result_social/_share_button.html.twig`, `story_share_controller.js` |
| Result detail ⋯ + feed post ⋯ | "Share link" + "Story image" | link to result detail / story card | `_share_menu_items.html.twig` |
| Profile results + Recent activity ☰ on the puzzle picture | "Share" | square card (editor key) | `_time_actions_menu.html.twig` → `share_image_controller.js` |
| Web share page (modal / page) | Share / Save image / Copy link | story card only | `result_social/share*.html.twig` (`SHARE_SHEET_ROUTES` modal in the apps, but the apps skip it: one tap → bridge) |
| Puzzled 2026 (prior art) | style chips + preview, ONE primary Share, Copy image + Copy link | story card in 4 styles | `puzzled/_share_buttons.html.twig`, `puzzled_share_controller.js` |

Shell bridge `share` (both platforms, shipped): `{imageUrl: site path}` → downloads it (no cookies - signed or
editor-keyed URLs only) → system sheet with ONE image; `{url}` → link. No copy, no save, no several items, no
custom actions. iOS's UIActivityViewController adds Copy / Save Image / Print by itself for an image; Android's
Sharesheet has no Copy or Save for an image (Copy only for text, Android 13+).

## 2. What "Share" should offer (all options agree on this)

1. **Format**: Square card (1:1 - feed posts, chats, Notion, Facebook) and Story (9:16 - Instagram/Facebook/WhatsApp
   Stories). Story only where it is allowed today (the tracker's own public, finished, non-secret result).
2. **Share** = the system sheet with the chosen image (platform's own; Instagram Stories shows up there).
3. **Copy image** (Feifei's case) and **Save image**.
4. **Copy link** to the result detail (and "Share link" stays in ⋯ for people who only want the link).
5. Later, not now: pick which of the result's photos (up to 5) the card is drawn over; card styles like Puzzled.

## 3. Options

### A. One share sheet with format chips (Recommended)
"Share" opens the existing share page, extended to Puzzled's proven layout: preview of the chosen card, chips
**Square · Story**, ONE primary Share, then Copy image + Copy link (+ Save image on the web).

```
 ┌───────────────────────────────┐   iOS: sheet, medium→large detent, grabber, ✕ (HIG sheet)
 │  Share your result        ✕   │   Android: Material modal bottom sheet, drag handle, scrim,
 │  ┌─────────┐                  │            Back / swipe down closes, no ✕ (M3 bottom sheet)
 │  │ preview │  (1:1 or 9:16,   │   Web: the site modal (phone = bottom sheet look), desktop dialog
 │  │  card   │   box keeps size)│
 │  └─────────┘                  │
 │  ( Square )  ( Story )        │   chips = radio group, last choice remembered
 │  [        Share         ]     │   apps → share bridge; web → Web Share L2 (file prefetched
 │  [Copy image] [Copy link]     │          before the tap - Safari); else Save image
 └───────────────────────────────┘
```
- Per platform: the sheet chooses WHAT, the system sheet does WHERE - the pattern Strava, Spotify and Instagram use
  and what HIG asks (never rebuild the share sheet's targets ourselves); Android sheet = M3 "modal bottom sheet as
  the mobile alternative to a menu".
- One sheet for every surface: recap (the button under the card), result detail ⋯ and feed ⋯ ("Share" replaces
  "Story image"; "Share link" stays), the profile's ☰ "Share". The dead corner button is removed.
- Vehicle: **server-side only** for the sheet, the chips, Share (bridge already takes any site image path) and Copy
  link. Copy image: iOS WKWebView writes `ClipboardItem` (Safari 13.1+) - expected to work, verify; Android WebView
  image clipboard - unverified, likely not → needs the shell (see below), the button hidden until then. Save image
  on the web = download link; in the apps iOS has "Save Image" in its sheet, Android needs the shell.
- Shell additions (next binaries, optional, behind a new advertised component e.g. `image-actions` so old builds
  hide the buttons): `copy` (Android: FileProvider content URI → `ClipData.newUri`, the system's copy confirmation on
  13+; iOS: `UIPasteboard.general.image`) and `save` (Android: MediaStore Pictures/MySpeedPuzzling, no permission on
  10+; iOS: not needed - the sheet's Save Image). Reuse the code the main session writes for the long-press image menu.
- Effort: ~1.5-2 days server (template + controller param `format`, square card through the same signed/editor-key
  rule, chips JS reusing Puzzled's prefetch/cross-fade, 6 locales, tests) + ~0.5 day per shell for copy/save.
- Risks: in the apps Share becomes two taps (today one tap straight to the system sheet); the square card for a
  result with private photos shows the cover (same as today's ☰ Share - the owner's choice, say so under the
  preview?); share page already is a canary surface - the square variant must keep the same gates.

### B. One tap, choices inside the system sheet
Share goes straight to the system sheet with the story card; the other formats are actions inside it: iOS custom
`UIActivity` rows ("Square image", "Copy link"); Android 14+ `EXTRA_CHOOSER_CUSTOM_ACTIONS` ("Square image",
"Copy image", "Save image"), Android ≤ 13 none.
- Fastest for the story case, fully native look. But the format is invisible until the sheet is open, Android 13 and
  older (a big share of testers) get nothing, every change is a binary, and both shells diverge. Not recommended.

### C. Minimal: two buttons, no sheet
Under the card: "Share" (square, what the player sees) and "Share to story" renamed "Story"; Copy/Save only via the
long-press menu. Server-side only, ~0.5 day. Cheap, but two share buttons next to each other is what confused
Feifei, and Copy image stays hidden behind a long press nobody discovers.

## 4. Recommendation
A. It matches Puzzled 2026 (players learn one share UI), keeps the platforms' own sheets for the targets, ships
server-side first (works in today's builds once the bridge path fix is live), and adds Copy/Save natively later.

## 5. Questions for Jan (answer each with a reason)
1. **Default format** when the sheet opens: Square (what the recap shows, chats/Notion) or Story (Instagram, the
   campaign behind the story card)? Remember the player's last choice, yes/no?
2. **Apps: one tap or two?** OK that Share opens our sheet first (A), or must the apps keep one tap to the system
   sheet (B-like) and put the chooser elsewhere?
3. **Square card for whom**: only the result's editors (as today's ☰ Share, editor key - photo shown even when photos
   are private) or also others for any public result (people sharing a friend's finish)?
4. **Feed/result detail ⋯**: replace "Story image" with "Share…" (opens the sheet) and keep "Share link" - agreed?
5. **Copy image / Save image in the apps**: worth a shell change now (new component, next Android + iOS builds), or
   first ship without them in the apps (long-press menu covers Android copy/save, iOS has its own)?
6. **Photo choice** (which of up to 5 photos the card is drawn over) and Puzzled-like styles: later phase, or part
   of this?
7. **Corner button**: remove it (dead since #338 on every screen size) - confirm.

## Jan's decisions (2026-12-11)

1. **Format**: Square first, the sheet remembers the player's last choice.
2. **Apps**: Share opens our sheet first (card preview, Square/Story, Share, Copy image, Copy link, Save image).
3. **Square card**: only the result's own people (tracker, pair/team members), as today.
4. **⋯ menu (feed, result detail)**: on the player's own result (tracker or member) the same share sheet (images + link);
   for everybody else only the link to the result.
5. **Copy image / Save image in the apps: built now** (new bridge component, next Android + iOS builds), reusing the image
   menu's downloads (Android `SiteImages`).
6. **Photo choice and Puzzled-like styles**: a later phase.
7. **The corner Share button** (dead behind the card since #338): removed.

**Built 2026-12-11** (branch `app-share-sheet`): [phase-3-reactions-share.md "The share sheet"](../../home-feed/phase-3-reactions-share.md#the-share-sheet),
the bridge [native-chrome.md "Image actions"](../native-chrome.md#image-actions). Point 6 stays for later (docs/TODO.md).
