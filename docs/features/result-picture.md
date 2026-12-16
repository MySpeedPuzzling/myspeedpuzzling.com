# The result picture editor ("Share your result")

Approved by Jan on 2026-12-16 (design: "Result picture maker"). Players photograph their puzzle, paste our square over the
photo in another app and post it. The editor does that for them, better: their photo (or the puzzle's picture) with our
label on it, in the shape of a story, a post or a square.

Route `result_picture` (`/{_locale}/result/{timeId}/picture`), opened by "Share your result" on the result page
(`templates/result_page/_hero.html.twig`). Without any picture, or while the puzzle's picture is a secret, the button stays "Share
your result" and opens the share sheet.

## Rules

1. **Free for everybody.** The only thing for members is the prediction, as on the rest of the site: a free player sees
   its name with a lock and a way to the membership. The numbers are not in their page's source. An app that cannot sell a
   membership does not mention it.
2. **The browser draws, the server never waits for it.** No image is generated on the server. The page brings the texts and
   numbers ready in the player's language (`ResultPictureFacts`, texts `result_picture.draw.*`), so the script contains no
   words of its own.
3. **Whatever breaks leads on.** A picture that fails is left out; with none at all, a browser without a canvas or a drawing
   that throws, the editor offers today's share sheet. A picture that does not answer is waited for 12 s, once.
4. **A photo that joins the result never stands in the way of sharing.** It is sent after the picture is out; when it fails
   the player is told, the picture is fine.
5. **Nobody is told, nothing becomes public.** A photo added here follows the result's "Show to others" - not decided yet
   means only the people of the result see it - and the note beside "Keep with my result" says which it is.
6. Only whoever saved the result or took part in it opens the editor; everybody else gets a 404. The photos and "Keep with
   my result" are only for whoever may edit the result (`isEditableBy`).
7. The picture goes to the world, so it says what the world may know: a teammate is named only without a private profile (also
   the one who saved the result), else "Team of 2"; the place is the public one of the share card, imported event results
   included; a private player's own name starts switched off and is never in the team line; while a puzzle's picture is kept secret there is no editor.

## Parts

| Part | Where |
|---|---|
| Page, styles | `templates/result_picture/editor.html.twig`, `assets/styles/_result-picture.scss` |
| Controls | `assets/controllers/result_picture_controller.js` |
| Drawing | `assets/result_picture/engine.js`: the first 8 whole pictures (`STYLES`) and 5 labels over a photo (`overlay`); `assets/result_picture/styles.js`: 4 whole pictures and 2 labels more, see "Styles" (only the picture editor loads it, the month recap does not); colours from the puzzle's picture (`palette`); the label's calm place (`calm`); straightening by four corners. "Big time" (`digits`) keeps the time in one line, hours too, the picture going on under it, on a ground chosen by what is behind the digits |
| Texts and numbers | `src/Services/ResultPicture/ResultPictureFacts.php` |
| Pictures | `result_picture_source` - from this site's own address: a canvas with a picture of another host cannot be saved, and the image host's CDN answers without the header that would allow it |
| New photo | `result_picture_photo` → `AddPhotoToResult` (checks, stores, outside a transaction) → `AppendResultPhoto` (cover or the next of 5, never instead of another; sent twice = there once) |
| Picture for the apps | branch `share-maker-apps`: `result_picture_share` → `SharedPictures` → `shared_picture` |

The editor's page declares its own `"Rubik Picture"` with weights up to 900: the same files as the site's Rubik, which stops
at 700. Names of controller methods: `context`, `element`, `data`, `scope` belong to Stimulus.

## Styles

Order in the strip: `LABELS` and `POSTERS` in the controller. On an own photo the labels come first, on the box the whole
pictures. One tap gives a finished picture; letters and colour are one row under it, filters are under "Photo".

| Added 2026-12-16 | What it is |
|---|---|
| Race number `on_bib` | a label like a runner's start number; the competition is its band, else "solved in" |
| Sticker `on_sticker` | big letters with one white edge, also a good "Label only" |
| Front page `news` | a newspaper: the time is the headline, the facts are its columns (texts `draw.news.*`; an unfinished puzzle is never called solved) |
| Postage stamp `letter` | the picture as a stamp on an air-mail letter, the pieces in the postmark |
| Stopwatch `timer` | the time on a seven-bar display drawn as paths, no font. Only with a time |
| All my photos `mosaic` | every photo of the result whole, the box only when it is the one in hand. Offered from two photos; the others come after the first picture, at most 1000 px |

- **The picture is drawn whole in every one of them**: the frame takes the picture's shape, text stands beside it. In a square
  an upright picture gets the text at its side. The two labels start with the whole photo (`whole: true`) and the photo moves
  up or aside as far as it can (`room`); on an upright photo in Post and Square they still lie on a corner of the puzzle.
- **Letters** (`TYPES`): Rubik, high (Bebas Neue, the file the competition displays use), classic (the device's own serif),
  handwriting. Only styles with `types: true`; `font()` without a family takes the letters in hand. The site's address is
  always written in Rubik. Letters and colour belong to the style in hand, a new style starts with its own.
- **Colours**: "another colour from the puzzle" (`second`) and paper (`sand`) beside the first ones.
- **Filters** (`LOOKS`): no `ctx.filter` (Safari), only pixel arithmetic; `tint` mixes in colours of the dark, middle and light
  parts (Film, Retro, Coral). The buttons show the player's own photo with the filter on.
- Bebas Neue (14 kB) and the other photos are fetched after the first picture is drawn.

## The ways out

| Where | Main button | Beside it |
|---|---|---|
| Computer | Save picture | Label only (PNG, see-through), Text |
| Phone's browser | Share (the file itself) | Save, Text |
| Our apps | Share (the shell's share window) | Save (into Photos), Text |

- Safari lets a page share only right after a tap, so the file is made half a second after the last change, not in the tap.
- For the apps (not live yet): the installed shells (1.0) take a picture only from a path of this site, without cookies. So the app's picture is sent to
  the server, drawn again with Imagick (nothing hidden in the file survives; exactly 1080 wide, at most 1920 high), stored
  under `tmp-uploads/shared-pictures/` and served for **30 minutes** from a signed address. The daily `PhotoStash` prune
  removes it. App 1.2.0 can take the picture straight from the page.
- `result_picture` limiter: 120 uploads an hour per player.

## On each platform

- **Web**: over the whole screen, a cross leads back to the result. Wide screens have the controls beside the picture.
- **iOS / Android**: not linked yet, the apps keep "Share your result". The editor needs a full-screen modal there
  (`NativePathConfiguration::FULL_SCREEN_STORY_ROUTES`): a pushed screen goes back, a sheet closes, while a finger moves the
  label. That changes the bundled `path-configuration.json` of both shells, and nothing under `ios/` changes while 1.1.0 is in
  Apple's review. Ready on branch `share-maker-apps`; the bridge side is here and tested.
- Announcement windows stay away (`ResolveAnnouncementModal::QUIET_ROUTES`).

**The competition and its round** (Jan 2026-12-16) are two facts of their own, on from the start, only while everybody may see
the event (`GetResultEventName`: no draft, nothing waiting for approval). An edition is named with its series.

Remembered on the device (local storage `msp-result-picture`): the shape and which facts are shown. Place, pace, prediction
and date start switched off, except in "All my numbers".

## Tests

`tests/Controller/ResultPicture/*` (who, facts, languages, prediction, uploads), `tests/ResultPictureScriptTest.php` (the real
scripts in jsdom: every start, every style, every way out).

## Nothing waits for ever

- A picture gets 12 s, a font 4 s (then another font draws), an upload 90 s. After 15 s of nothing, CSS alone shows the link
  to the share sheet - also when the script never came.
- A change that cannot be drawn is taken back with a message; only an editor that never drew anything gives up.
- Android: "Take photo" is a tile of its own (`result-photos.md` "Camera on Android").
- iPhone browsers show no Save: a download would end in Files, and "Save Image" is in the share window.
- There is no switch: turning the editor off means going back to `result_social_share` in `_hero.html.twig`.
