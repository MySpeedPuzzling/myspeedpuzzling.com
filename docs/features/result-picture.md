# Create your picture (the result picture editor)

Approved by Jan on 2026-12-16 (design: "Result picture maker"). Players photograph their puzzle, paste our square over the
photo in another app and post it. The editor does that for them, better: their photo (or the puzzle's picture) with our
label on it, in the shape of a story, a post or a square.

Route `result_picture` (`/{_locale}/result/{timeId}/picture`), opened by "Create your picture" on the result page
(`templates/result_page/_hero.html.twig`). Without any picture (a secret puzzle without a photo) the button stays "Share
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
   means only its owner sees it - and the note beside "Keep with my result" says which it is.
6. Only whoever saved the result or took part in it opens the editor; everybody else gets a 404. The photos and "Keep with
   my result" are only for whoever may edit the result (`isEditableBy`).
7. A partner is named on the picture only as on the public share card (`GetResultStoryFacts`), else "Team of 2".

## Parts

| Part | Where |
|---|---|
| Page, styles | `templates/result_picture/editor.html.twig`, `assets/styles/_result-picture.scss` |
| Controls | `assets/controllers/result_picture_controller.js` |
| Drawing | `assets/result_picture/engine.js`: 8 whole pictures (`STYLES`) and 5 labels over a photo (`overlay`); colours from the puzzle's picture (`palette`); the label's calm place (`findPlace`); straightening by four corners |
| Texts and numbers | `src/Services/ResultPicture/ResultPictureFacts.php` |
| Pictures | `result_picture_source` - from this site's own address: a canvas with a picture of another host cannot be saved, and the image host's CDN answers without the header that would allow it |
| New photo | `result_picture_photo` → `AddPhotoToResult` (checks, stores, outside a transaction) → `AppendResultPhoto` (cover or the next of 5, never instead of another; sent twice = there once) |
| Picture for the apps | `result_picture_share` → `SharedPictures` → `shared_picture` |

The editor's page declares its own `"Rubik Picture"` with weights up to 900: the same files as the site's Rubik, which stops
at 700. Names of controller methods: `context`, `element`, `data`, `scope` belong to Stimulus.

## The ways out

| Where | Main button | Beside it |
|---|---|---|
| Computer | Save picture | Label only (PNG, see-through), Text |
| Phone's browser | Share (the file itself) | Save, Text |
| Our apps | Share (the shell's share window) | Save (into Photos), Text |

- Safari lets a page share only right after a tap, so the file is made half a second after the last change, not in the tap.
- The installed shells (1.0) take a picture only from a path of this site, without cookies. So the app's picture is sent to
  the server, drawn again with Imagick (nothing hidden in the file survives; exactly 1080 wide, at most 1920 high), stored
  under `tmp-uploads/shared-pictures/` and served for **30 minutes** from a signed address. The daily `PhotoStash` prune
  removes it. App 1.2.0 can take the picture straight from the page.
- `result_picture` limiter: 120 pictures and photos an hour per player.

## On each platform

- **Web**: over the whole screen, a cross leads back to the result. Wide screens have the controls beside the picture.
- **iOS / Android**: a full-screen modal with the shell's own way out (`NativePathConfiguration::FULL_SCREEN_STORY_ROUTES`):
  a sheet's drag down would close it while a finger moves the label.
- Announcement windows stay away (`ResolveAnnouncementModal::QUIET_ROUTES`).

Remembered on the device (local storage `msp-result-picture`): the shape and which facts are shown. Place, pace, prediction
and date start switched off, except in "All my numbers".

## Tests

`tests/Controller/ResultPicture/*` (who, facts, languages, prediction, uploads), `tests/ResultPictureScriptTest.php` (the real
scripts in jsdom: every start, every style, every way out), `NativeEndpointsTest::testThePictureEditorOpensAsAFullScreenModal`.
