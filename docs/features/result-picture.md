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
| Picture for the apps | `result_picture_share` → `SharedPictures` → `shared_picture` |

The editor's page declares its own `"Rubik Picture"` with weights up to 900: the same files as the site's Rubik, which stops
at 700. Names of controller methods: `context`, `element`, `data`, `scope` belong to Stimulus.

## Styles

Order in the strip: `LABELS` and `POSTERS` in the controller, in two groups with a heading each ("On my photo", "Whole
picture"). On an own photo the labels come first, on the box the whole pictures. "Getting faster" stands early because it is
there only for somebody who was faster than before. One tap gives a finished picture; letters and colour are one row under it,
filters are under "Photo".

| Added 2026-12-16 | What it is |
|---|---|
| Sticker `on_sticker` | big letters with one white edge, at most two lines of small facts, also a good "Label only" |
| Race number `on_bib` | a runner's start number: the competition in its band, else the player's name in large letters ("solved in" when the name is off). In Post and Square it starts small, in the corner with the most room, with only the time and the puzzle under the band |
| Front page `news` | a newspaper: the time is the headline, the facts are its columns (texts `draw.news.*`; an unfinished puzzle is never called solved). Beside an upright photo in a square three facts, no text under 24 px |
| Postage stamp `letter` | the picture as a stamp on an air-mail letter, the pieces in the postmark. No coral ground, its stripes are coral (`without`) |
| Stopwatch `timer` | the time on a seven-bar display drawn as paths, no font, always coral. Only with a time |
| All my photos `mosaic` | every photo of the result whole, all with the chosen filter, the photo in hand never the smallest; the box only when it is the one in hand. Offered from two photos. The others are fetched **only when this style is chosen**, at most 1000 px; the strip shows the puzzle's picture in their place until then, the saved file waits for them. When too few of them come, the style before returns with a word about it and nothing is saved or shared; the next tap on the style asks for them again |

- **The picture starts whole in every style**, the older ones too: the frame takes the picture's shape or the rest is the same
  picture blurred (plain on "Puzzle box", whose seal lies on the band); the player may still zoom, drag or switch "Whole
  photo" off. Text stands beside it; in a square an upright picture gets the text at its side (`column()`). The labels lie on
  the photo, which moves up or aside as far as it can (`room`). They are as large as in a story where the puzzle stays free
  and smaller where it would not; on an upright photo in Post and Square they still cover a corner. Never higher than half
  of the picture.
- **"Full picture" in a post**: an upright photo stands beside the writing, as in a square, when it is larger there than above
  it and the writing is not small (`column()` says how much it had to shrink, `k`).
- **The empty table** (`emptyFoot()`): how much of a photo's foot is only the table, a third at most. Snow, the sea and a night
  sky are as calm as a table, so it counts only when the table is seen on both sides of the puzzle too and the puzzle ends in
  one straight edge. **Wood** is the most common table: each column of the photo is compared with the table below it, as finely
  as the grain allows, and a thin line is passed over. What tells boards from a puzzle that fills the photo: the pieces are cut
  both ways, the grain goes one way (`cutBothWays()`). White and black, where no cuts can be seen, do not count, nor does wood
  as rough across as along. Measured on 54 photo-like pictures with free wood textures at a time (a drawn puzzle laid on them,
  turned a little, uneven light, shadow, noise): about 6 in 10 are large, about 2 in 10 were before. Known to go wrong: a puzzle
  that fills the photo and shows a straight-edged picture on smooth boards. "Full picture" is as wide as a story when only this part comes to lie under the
  writing - it melts into the ground there, no edge behind the words - else a smaller photo stands above the writing.
- **"Big time"**: the digits are filled with the upper part of the picture, large and mostly soft, with a light edge.
- **Long texts** (a team of four, an event of 45 characters) go on more lines, also inside a pill (`pills()`), then everything
  gets smaller (`textBlock()`), and the picture keeps its third of the height. Where a style has room for a few lines only,
  the last facts stay out (`within()`) and one that is too long ends with "…" (`shorten()`).
- **Letters** (`TYPES`): Rubik, high (Bebas Neue, the file the competition displays use), classic ("Picture Serif"),
  handwriting. Only styles with `types: true`. `font()` without a family takes the letters in hand, but high letters are only
  for what is written with the family `HEAD`: the time and the puzzle's name. The site's address is always in Rubik. Letters
  and colour belong to the style in hand, a new style starts with its own.
- **"Picture Serif"** (`public/fonts/display/picture-serif-*.woff2`, 29 + 13 kB, the second only for č, ř, ő…): Libre
  Baskerville under another name, because its licence (OFL, text beside the files) keeps the name for the unchanged font.
  Only this editor declares it (`_fonts.html.twig`, `serif`); Japanese takes the device's own serif.
- **Colours**: "another colour from the puzzle" (`second`) and paper (`sand`) beside the first ones. Of two navies that look
  the same one is offered (`looksSame`).
- **Filters** (`LOOKS`): no `ctx.filter` (Safari), only pixel arithmetic; `tint` mixes in colours of the dark, middle and light
  parts (Retro). The buttons show the player's own photo with the filter on.
- The high and the classic letters are fetched after the first picture is drawn.

## Several photos at once

"Add photo" takes more than one (`multiple`; "Take photo" stays one). As built:

- **One after another**: a photo is made smaller before the next one is opened, a phone has no memory for five. The first that
  is ready is the photo in hand, the others come behind it in the order they were picked, each with its place in the strip
  already there. Photos picked meanwhile wait for their turn.
- **As many as the result holds** (5 with those it has): of a larger pick the first ones that can be opened, the rest stays out
  and is said once. With no place left one photo still comes, only for the picture. A result whose photos are not the player's
  to change (an event's own) takes 5 for the picture alone.
- **The choice** stays with each photo: a tick on its tile says that it joins the result, "Keep with my result" switches it for
  the photo in hand. The tick is a button of its own (44 px, mostly outside the photo): it switches its photo and leaves the one
  in hand alone; an empty circle = only for the picture. What is in the result already carries a small green mark.
  **Every ticked photo joins**, also when another one or the box is in hand.
- **Told before it happens**: over the button, from every tab, one line says how many photos join and who sees them
  (`tellJoining()`, `result_picture.photo.joins*`, a whole sentence per number and kind of privacy; it wraps, it is never cut
  off). Photos still being made smaller count as picked. A tap opens the Photo tab. Nothing ticked = no line.
- **Undo** of an added photo takes the ticks of everything that came with it, also of photos still coming. The tiles stay. What
  the result has already stays in it.
- **In the apps** "Save" is answered by the shell: the photos join only when it says `saved`, not on `denied` or `failed` (they
  keep their ticks for the next try). The button stays busy until then. iOS takes the bridge away with the screen: an editor
  closed before the answer, or none for 30 s, counts as handed over (`answerFromApp()`). "Share" gets no answer before 1.2.0 and
  on Android, so there they join once the picture was handed over to the app.
- **iOS from 1.2.0 tells what came of the share window** (`{opened, tells: true}`). Once it has said so, only `completed` (the photos
  join) or `cancelled` (they keep their ticks) decides: a locked phone or a look at another app means nothing, the window is still
  open behind it. **When the answer never comes** - the app was closed, or the editor went with the window open - **they do not join**:
  nobody knows whether the picture was shared, and a photo must not appear in a result by a guess. It is still in the phone. Leaving
  before the window opened counts as handed over, as everywhere else.
- **Saved, then gone** to another page of the site: the rest is made smaller and sent all the same, the page that is gone is not
  touched. Not saved = the rest is dropped. The word at the end names the number that was really saved (`kept_many`).
- **After the picture is out** they are sent one by one, the first picked first (it may become the cover). One that fails stops no
  other, one word at the end says how it went, and the next saving sends only what is missing (one the
  server refused, 422, loses its tick instead). Saved twice = sent once. The
  server takes two requests at the same moment one after the other (`SerializedByLock`), so a sixth photo never comes in.
- Two or more added: the toast names "All my photos". The style never changes by itself.
- The shells: Hotwire Native Android 1.4.1 passes `multiple` on (`BrowseFilesDelegate`: `EXTRA_ALLOW_MULTIPLE`, answer from
  `ClipData`), iOS does it in WebKit. Where it is ignored, one photo comes. Read in the library, not walked on a phone.

## The ways out

| Where | Main button | Beside it |
|---|---|---|
| Computer | Save picture | Label only (PNG, see-through), Text |
| Phone's browser | Share (the file itself) | Save, Text |
| Our apps | Share (the shell's share window) | Save (into Photos), Instagram story (from 1.2.0), Text |

- The buttons are out of sight, their place kept, until the script (and an app from 1.2.0) has said which of them there are; then they
  have their words and their width at once (`tellActions()`), also while the picture is on its way. The page prints the row as near to
  that as the server can know. When the script takes longer than a second, a grey shape stands in the main button's place, together with
  the picture's grey place, which has the format used last time. The month's editor does the same.
- Safari lets a page share only right after a tap, so the file is made half a second after the last change, not in the tap.
- An app from 1.2.0 takes the picture itself, straight from the page ([share-studio.md](mobile-apps/share-studio.md)).
- The older shells take a picture only from a path of this site, without cookies. So their picture is sent to the
  server, drawn again with Imagick (nothing hidden in the file survives; exactly 1080 wide, at most 1920 high), stored
  under `tmp-uploads/shared-pictures/` and served for **30 minutes** from a signed address. The daily `PhotoStash` prune
  removes it. Also the way back for a new app that did not take the picture.
- `result_picture` limiter: 120 uploads an hour per player.

## On each platform

- **Web**: over the whole screen, a cross leads back to the result. Wide screens have the controls beside the picture.
- **iOS / Android**: a full-screen modal with the shell's own way out (`NativePathConfiguration::FULL_SCREEN_STORY_ROUTES`,
  also in both bundled `path-configuration.json`): a pushed screen goes back, a sheet closes, while a finger moves the label.
  Linked where the shell has the `share` bridge, else the share sheet stays.
- Found by walking both apps (2026-12-16): an editor closed right after the tap still sends the photos (`handOver()`); the
  same picture shared again first asks whether its address is still good (the shells give up without a word); `.rpe` keeps
  Android's pull-to-refresh away (an app started before the full-screen rule opens it as an ordinary page); an Android WebView
  that does not report the system's buttons gets 3rem of room for them (`keepClearOfSystemBar()`).
- That room is there in the first paint, in the month's editor too: `templates/result_picture/_room_for_the_bar.html.twig` asks before
  anything is drawn, the script came later and the lower row jumped up by 48 px. Only for a WebView before 144: from 144 on every
  WebView passes `env(safe-area-inset-bottom)` on, before that only one as large as the screen, and the editor stands under the app's bar.
  The editor's own window (`.rpe-sheet`) lies on the edge of the screen and has the room too (1 January 2027): its two buttons stood half under the phone's.
- The iPhone app tells the page of its strip at the bottom (34 px) and gives it the room for it in different frames, now the one
  first, now the other, and the lower row went up or down and back while an editor opened. The same file remembers the height before
  the first paint; for two seconds the room kept free is what the page has grown by, at most 3rem (`.rpe.is-growing`). Both editors.
- The result page under the editor fetches its top part again once a photo joined, without a visit: it stays scrolled where it
  is, what is open over it stays open (`assets/result_picture/joined.js`, told through the
  storage: on iOS the two pages live in two WebViews).
- Announcement windows stay away (`ResolveAnnouncementModal::QUIET_ROUTES`).

**The competition and its round** (Jan 2026-12-16) are two facts of their own, on from the start, only while everybody may see
the event (`GetResultEventName`: no draft, nothing waiting for approval). An edition is named with its series.

Remembered on the device (local storage `msp-result-picture`): the shape and which facts are shown. Place, pace, prediction
and date start switched off, except in "All my numbers".

## Tests

`tests/Controller/ResultPicture/*` (who, facts, languages, prediction, uploads), `tests/ResultPictureScriptTest.php` (the real
scripts in jsdom: every start, every style, every way out; every style with five shapes of a picture and the longest texts:
the picture whole, no text cut or over it, the stopwatch's bars lit, the chosen letters drawn and gone for the next picture,
every filter another picture), `NativeEndpointsTest::testThePictureEditorOpensAsAFullScreenModal`.

## Nothing waits for ever

- A picture gets 12 s, a font 4 s (then another font draws), an upload 90 s. After 15 s of nothing, CSS alone shows the link
  to the share sheet - also when the script never came.
- A change that cannot be drawn is taken back with a message; only an editor that never drew anything gives up.
- Android: "Take photo" is a tile of its own (`result-photos.md` "Camera on Android").
- iPhone browsers show no Save: a download would end in Files, and "Save Image" is in the share window.
- There is no switch: turning the editor off means going back to `result_social_share` in `_hero.html.twig`.
