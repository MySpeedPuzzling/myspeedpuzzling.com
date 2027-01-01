# Windows, questions and sheets from the bottom

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rules: "The Window Rule", "The Question Rule". Why: [decisions](decisions/controls-and-forms.md#windows-and-the-page-around-them).

## Windows

One frame for all (`_window.scss`): white, no edge, no line under the title until something has scrolled under it, and then .5rem below the words (`$modal-title-room`); a window's own stylesheet sets no corners, shadow or
place of its own. The title is `window-title` in `ink`, the × 44px to hit (Android 48), its cross ends where the text ends. The
page behind is dimmed in our dark blue: once, a second window over the first makes it no darker, and in the iPhone app the strips
behind the glass bars dim and clear with it ([how](../features/mobile-apps/native-chrome.md#the-strips-and-the-dim-jan-2026-12-27-iphone-app-web-part-only)).
Until 28 February 2027 the pages of online events, the results desk and the participants sheet keep the dims before it, black for most and darker with a second window (`assets/native_window_dim.js`).

- **Phones,** in a browser and in the apps: from the bottom over the whole width, as high as its content, 20px corners at the top
  (28px in the apps). A tall one leaves a strip of the page. Behind the iPhone app's glass menu and Safari's bar it goes on in its own white, never
  the dimmed grey, and so does a full-screen window (`sheet-behind-the-menu`). Only a question stays dimmed there, and
  a photo over the whole screen goes on in its black. A handle only where a finger can pull the window down
  ([the sheet in the apps](#the-sheet-in-the-apps)); anywhere else it promises a drag that is not there.
- **From 576px:** a card in the middle, 16px corners, 1.5rem inside.
- **The buttons** are always in view, with one exception ([while somebody types into a list](#a-list-over-the-keyboard)): in a window that can be taller than the screen they stand in the `.modal-footer` and only
  the fields scroll. That is for windows; on a page the end of a form is never a bar that stays ([forms.md](forms.md#the-end-of-a-form)).
  On a phone on its side (`$window-low-screen`) only the title with × stays, the buttons come after the last line.
  A window with one list to choose from (`.window-list-room`) keeps them there too, and its list gets lower.
  A question keeps its buttons in view there too: it has no ×, so a text that ends at its lower edge would show no way out.
  A form folded away in a `<details data-holds-the-form>` takes the buttons with it until it is opened.
- **The window that crops a photo** (`image_editor_controller.js`, `_image-editor.scss`) has a picture of a fixed height. On a low upright
  phone, and with large letters everywhere, the picture gives way where the window does not fit, down to 120px; title and buttons
  stay. Lower than that the window scrolls and the buttons stay, on a phone on its side they come after the picture. A finger on
  the picture moves the frame and never the window: the title and the strip of buttons are there to pull. With large letters the
  turn signs do not grow and "Apply" stands under them over the whole width. A phone turned while it is open: the picture follows
  its box (a `ResizeObserver`).
- Where only the content scrolls, a line shows under the title as soon as something lies under it, and one above the buttons.
- **A list that goes on** below the edge of a window without buttons fades there, over 28px, and stands in full at its end (the mixin
  `fades-where-it-goes-on-below`: "Countries" on Events, "Add a player" on Compare). Not where a line stands above buttons, that says it already,
  and not over a form: nobody types into a pale field. A mask, never a colour painted over the end; no fade where nothing scrolls.
- Over one of the iPhone app's own sheets (sign-in, sign-up) a finger that moves down on the head or on the dimmed page stays in
  the window: a pull moves only what lies on top, never the sheet under it ([polish.md](../features/mobile-apps/polish.md#a-pull-on-a-window-over-the-apps-own-sheet-2026-12-28)).
- What does not work or was refused stands first, right under the head: above the buttons a tall window would hide it.
- **A sent form that comes back refused as a whole** stands at its top, and the focus is on the sentence: seen by who pressed Save far
  down, read out by a screen reader. The shared window does it (`refusal()` in `dynamic_modal_controller.js`) for the error of a form and
  for whatever has `role="alert"` in its place. A sentence that stood in the window before the form was sent is not meant.
- **What cannot be sent now but later can** (too many requests in the last hour, too many people at once) keeps the window open with all
  that was typed and chosen, never a message over the page the window left behind: `form/_refused.html.twig` as the first thing in the
  form, 422. A window a script has changed since it was opened (who is asked for what, what is offered) is not drawn anew, only the
  sentence comes into its empty first element: `form/_refused_stream.html.twig`. The same in a form inside a row's frame (the partner
  finder), where a message of the page would not be seen at all. In a window the sentence is the first thing, so the window goes to its very
  top: its name and × stay in sight. Only what can never be sent again closes the window. In a row's form it takes the button away
  instead, the typed words stay to be copied.
- **A window with a wrong field** shows its topmost mistake by itself, like every refused form ([forms.md](forms.md), `refused_form.js`): the
  field, or the sentence about the whole form when that stands higher. The shared window then leaves the scroll and the focus alone.

## A window that stands still

From the tap that opens it to the message at the end, only what is touched moves. "Move to…" and "Copy to…" of a collection work
like this since 2026-12-29; another window can join in by itself, nothing changes for one that does not.

- **It opens with the tap, at its height.** The button names a `<template>` in its page (`data-window-waiting="<id>"`,
  `dynamic_modal_controller.js`): the window's own boxes. What the page knows already stands in it ("Move 2 puzzles", put in with
  every tick: `data-count-words`), the rest is a grey bar. The content takes its place in one frame. What changes the height of the one changes it in the other: `collections/selected_move_modal.html.twig` and
  `_selected_move_waiting.html.twig` stand side by side for that. A window without a template waits 300 ms as before.
  "The same puzzle twice" goes one step further: its page knows all of it, so one template draws both (`puzzle-report/_same_puzzle_window`, `waiting`).
- **After ten seconds** the sentence stands in the empty room and "Try again" in the place of the coral button; Cancel stays. It
  sends the bar's form once more.
- **A list to choose from has its room from the start** (`.window-list-room`): it opens inside the part that scrolls, never over
  the buttons, and the window does not grow for it.
- **The window comes with its list open** (`data-puzzle-collection-form-open-list-value`). On a touch screen without the focus in
  the field, because the keyboard comes with a tap and not before; the title has the focus, so a screen reader starts there. With
  a mouse the field has the focus, ready to type.
- **Behind the window nothing moves.** The Android keyboard makes the whole page lower; the player's header keeps the place it had
  when the window opened (`is-kept`, `slim_header_controller.js`).
- **The page changes when the window has gone:** `_after_window_stream.html.twig` around the rest of the answer (`assets/after_window.js`).
  All rows leave in one go (`_leave_together_stream.html.twig`), the bar goes once, the message comes.
- **Bar and message have one place** at the end of the screen. The first tick after a message takes the message away; one with Undo
  stays and stands above the bar.

`WindowStandsStillTest` holds the order of things. The places are measured in a browser, frame by frame: the window's top and
height, its field and button, the header and the rows behind it. No browser test runs on CI at present, so by hand after a change
here, on a test database (it moves two puzzles; Playwright is not part of the repository):

```bash
PLAYWRIGHT=/path/to/node_modules/playwright LOGIN=… PASSWORD=… node tests/window-stands-still-frames.mjs \
  http://127.0.0.1:18000 /en/collection/<id> "<name of another collection>" 6
```

It fails with the name of what moved. 6 = six times slower than this computer.

## A list over the keyboard

On a phone the keyboard leaves a window with a list to choose from little room. So that nobody makes a second "Mini shelf":

- **What exists comes first, "Add as a new …" last,** in every picker that can add something new. A field gets it by naming the row
  (`data-create-label` in the form type); one that builds its own Tom Select calls `realMatchesFirst()` (`assets/tom_select_create_option.js`).
- **While somebody types into the list the buttons step aside** and come back as soon as something is chosen or the keyboard goes.
  Only on a touch screen, only where the keyboard leaves the window at most 26rem and only while the list is open (`_window.scss`,
  `low-window`). The exception to "the buttons are always in view", because there they hid the very rows somebody was looking for,
  and before something is chosen there is nothing to press them for. The × stays.
- **A search whose rows stand in the window itself** ("Who is solving with you?") follows the same rule: the template puts
  `window-list-search` around the search field and its script says `is-typed-in` while it has the focus, then the buttons step aside.
  Where the keyboard leaves no room for four rows under the field, also in a window that keeps its buttons, the script puts the field at
  the top of the fields as soon as the keyboard is there and gives the form free room at its end: the field stays where it is from the
  first letter on, however few are found (`liftField()` in `stopwatch_people_controller.js`). Both end together with the keyboard, so the
  window moves once. Three rows are whole, two and a half on the smallest phones. A tap on a row keeps the keyboard until it is done:
  otherwise the buttons came back first and the row moved away under the finger. Once somebody is chosen the keyboard goes.
- **The field goes to the top, the list takes the rest,** down to the end of the fields and never behind the buttons
  (`fit()` in `native_keyboard_fields_controller.js`, in the apps).
- **A row that exists is whole:** 44px on a touch screen, its words in the middle. "Add as a new …" begins under it. Only a list
  longer than its box goes under that card, and a single match never does (`_tom-select.scss`, `ts-create-last`).
- **At most 18.75rem left** (the smallest phones, a phone on its side): "Add as a new …" is lower and comes after the last row instead
  of staying in view. A small phone's window takes most of the strip above it too; on its side the title goes up with the page.
- **What follows looks out from below:** where "Add as a new …" is not in view, such a list ends in the middle of a row, never at its
  edge (`listEnd()` in `native_keyboard_keep.js`, in the apps). A list that fits is whole.
- **The way out** on its side, where the × went up with the title: the keyboard goes (Back on Android), and the × and the buttons are there.

At 320 px with the keyboard up two and a half lines are seen, on its side one and a half.

**With a mouse** there is no keyboard to make room for: the list takes the room under its field, from 200 px to 24rem, down to the end of
the page's window or of the fields, in the scanner's sheet too (`fitToRoom()` in `tom_select_create_option.js`, one look when it opens and one at the first rows found). Without 200 px of room it keeps its 200.
When there are more rows than fit, it ends in the middle of one (`endInsideRow()`); with one or two matches it is as low as they are.
The picture of a puzzle has 60 x 48 px from the start, whole in it: no row grows when the picture arrives.

## The sheet in the apps

On a phone in the apps, never on the website or a wide screen (Jan, 2026-12-27; being built: the player card and the result have
it, the other windows follow). `data-sheet="look"` beside `data-modal-size`, or on a `.modal` written into its page; the player
card has it by itself. `assets/sheet_pull.js`, `assets/native_sheets.js`, `_sheet.scss`.

- **On top** a strip of 28px with the handle (36 × 5px, 10px from the edge, `$quiet`): a real button named "Close", the first
  stop of VoiceOver and TalkBack. It stays while the content scrolls. Under it a result keeps one line (48px) with the
  puzzle's name and ⋯, a player's card nothing.
- **No ×** where there is nothing to send: the handle, a pull, a tap beside it and Back close it. The × is still in the
  page: `$sheets-have-a-cross` in `_sheet.scss` brings it back on all of them.
- **One tool** at most stands right of the name, 44px (Android 48): the star on the card, ⋯ on the result.
- **The pull:** from the strip, and from whatever stays on top (`data-sheet-grip`), at any time; from the content only at its top.
  96px or a flick closes, less springs back. A flick is measured over its last 100ms until the finger lifts, so one that rests
  first is none; the filters' and the achievement's own pull ask the same `isFlick()` (`sheet_pull.js`). The limits are those the player card has always had: do not change them.
  The sheet goes to the finger with its first move, 8px behind the place where it came down, and the 96px and the flick's 24px count from
  there: what is seen is what counts. Where the finger lifts takes the place of its last move (a busy page misses the last ones, Android
  tells a fast one some pixels ahead of the finger); the sheet itself does not go there. On the pages of online events it waits for the second move, as before.
- **At most 85 %** of what is to be seen (a card), or all but 3.5rem (a window): `--native-viewport-height` or per cent, never
  `vh`. In the iPhone app that counts the part behind the glass bars too, and the handle of a tall sheet stood up there. A sheet
  that is no `.modal` says `@include app-sheet-height(.85)` (`_window.scss`; `BottomSheetEdgeTest`).
- **Never moved by a finger on** something that scrolls sideways or is dragged itself: a chart, a row of photos, tiles to sort, a
  range, the field someone types in, the list behind ⋯. What the script cannot see says `data-sheet-still`.
- **Coming and going** are one movement for all, 0.22s up and 0.18s down, however it is closed, and the dim goes with it. With
  reduced motion nothing slides. The time down runs from the first frame the phone draws
  (`assets/after_closing.js`): counted from the tap, a busy phone showed no slide at all.
- **While a finger pulls** the dim gets lighter with it, a third down a third lighter, and then goes or comes back in the time of its
  sheet; in a phone's browser too (`SheetDim`, `sheet_pull.js`: the player card, the windows, the filters, an achievement). Under a
  window or a card that stays it stays, and in the iPhone app for now: the strips behind its glass bars would stay dark.
- **Back** in the apps, the one in the bar, the swipe and Android's own, closes what lies on top before it leaves the page. That
  holds for every window, list, menu and photo; a new kind goes into `assets/open_overlays.js`. Not yet on the pages of online events.
  The iPhone's swipe also begins on the handle: a finger from the first 30px of the left edge that goes sideways is iOS's
  (`isSwipeBack()` in `sheet_pull.js`); one that goes down still pulls the sheet.
- **Grey shapes first**, so the tap is answered at once. Those of a result are as high as a sheet can be, those of a card as high as
  a card with one line (the MSP Rating card: with its chart); the content takes their place in one frame (`dynamic_modal_controller.js` `handleBeforeRender()`). A
  result or a card of another height goes there in one movement of 0.18s (`settleHeight()`).
- **On the pages of online events**, until 28 February 2027: a window's content comes as before, and the player card is gone at once
  when it is closed; only a pull slides (`isPageAsBefore()` in `sheet_pull.js`).

## A sheet from the bottom

A Bootstrap window comes from the bottom on a phone by itself (`_window.scss`). A sheet of another kind (the filters, the list
behind ⋯, a player's card, the scanner's sheets) says in its own file when it is open:

```scss
@include sheet-behind-the-menu('.players-card-layer.is-sheet:not([hidden])');
```

Then the strip behind the iPhone app's glass menu and Safari's bar is white with it. `BottomSheetEdgeTest` fails for a new sheet without it. How it
works: `docs/features/mobile-apps/native-chrome.md` "Glass tab bar". It reaches no `<dialog>`: the browser puts that above
everything, so a sheet from the bottom is better no `<dialog>`. Where it has to be one (a window over a form or over another
window: the add form's "My fields"), `<dialog class="modal">` with `.modal-dialog` > `.modal-content` inside is the same window as
the others, and the strip stands in it: `{% if not is_android() %}<div class="bottom-edge" aria-hidden="true"></div>{% endif %}` as its
last child. A script that builds one takes the title, the end and that strip from `assets/window_html.js`. `long: true`
is for a long list or text: wide on a computer, almost the whole height of a phone, the whole screen in the Android app.

## Questions before something is gone

The question as the title, what happens as the text, the button says what it does ("Delete", "Block", never "OK"). The apps ask with the
system's box. Whether to ask at all or to offer Undo: [undo.md](../features/undo.md).

- 420 px wide with 16px corners; on a phone 20px from both sides with 20px corners, the buttons under each other, Cancel last. No
  ×. Escape and a tap beside it are Cancel. Where "Cancel" could be read as the thing itself, it says what stays: "Keep it"
  (`data-question-no-words`, "Take your suggestion back?"). The focus starts on Cancel where something is gone, else on the verb.
- Organiser pages (`organizer/_confirm_dialog.html.twig`) and "Replace a saved result?" (`replace_results_dialog.js`) look the same,
  but the focus always starts on Cancel / "Go back": hosts press Enter fast. "Go back" stands above "Replace", outlined;
  "Replace" always has red words: a saved time is overwritten.
- While it is sent the window stays: the button's ring after .4 s ([buttons.md](buttons.md#while-it-works)), "Close" after 10 s. A lost connection is said in it.
- A question with a count, a small choice or a third answer stays a window of the page and looks the same, in the apps too (28px
  corners there): `_question_window.html.twig`. Three answers stand under each other everywhere: the main one, the other one
  outlined, Cancel. An answer that loses something is never the quiet Cancel ("Discard" is outlined).
- **Never the browser's grey box** (`confirm()`, `alert()`) in a script: a question is `ask()`, a message `say()`
  ([notices-and-messages.md](notices-and-messages.md)). `BrowserBoxGuardTest` knows the ones left, each with its reason. A link while an
  event's photos upload: the visit is stopped, asked about (`ask()` with
  `leaving`: "Stay here" coral, "Leave" with red words, as below), and goes on after "Leave". Is the last photo up
  meanwhile, there is nothing left to ask: the window closes (`until`) and the tapped page opens; did one fail, the page stays. Only a reload or a closed tab gets the browser's box: it allows no other there.

### Leaving with something not saved

A form that starts empty keeps its words quietly (`assets/kept_words.js`) and asks nothing. A form that changes something already
saved asks "Leave without saving?" (`_leave_question.html.twig`, `leave_question_controller.js`): editing a result, a hidden result,
an offer, the offers' settings, an artist's page, the rounds of a registration (with and without an account; the first choice asks
nothing), the answers to an organiser's own questions, a question, answer or tip about a puzzle, a feature request, the sheet of one
result in My data, the own fields' values of a result, an own field, a partner finder listing, a collection, a gallery, "Your copy", a
comment edited in its place. Edit profile asks the same with its own script. A form that sends instead of saving gives the window its own words,
`window({title, text, stay, leave})`: "Leave without sending?" in "Suggest a change" of a puzzle and of a box.

- "Keep editing" is the coral one, "Discard" white with red words. Back and a tap beside it keep editing. The same window in the
  apps, not the system's box. One exception, on purpose: leaving while an event's photos upload keeps the phone's own box there, a short
  question with two answers over a page that stays under it and goes on uploading.
- **The organisers' pages ask with the system's box** (`organizer_leave_guard.js`), for a link, Back and, since 31 December, the apps' own
  Back: one page never asks in two ways.
- **Leaving with changes asks, only a button that says Discard does not.** So Cancel asks too, and in a window its ×, Escape and
  a tap beside it. Nothing changed (or changed back): nobody is asked.
- Never at Save, nor after Delete, which has a question of its own. A form that came back refused is not saved: it asks.
- **A page whose parts have a Save each** (the personal link of a guest: rounds, answers, name; "Choose your rounds": rounds, phone number): the Save of one part loads the page
  anew, so it asks "Another part is not saved yet" before it loses what is typed in another (`data-saves-part` on the forms,
  `window(part: …)`). The way out of a registration has a question of its own and does not ask that. Leaving asks once for all parts.
- **The guard goes around its own form alone** where other forms stand beside it: one of them sent in place ("Take it back", the report
  in the next tab) says nothing about what is typed in this one. Where they stand inside it ("Your copy": its photos save at once) the
  guard says which form it is for, `guard(form: …)`; a text typed in one of the others counts by `data-leave-question-saved`.
- **A photo of "Your copy" on its way asks nothing**: it goes on and is attached after the window closed and on every other page of the
  site. Only closing the tab or a reload would lose it, and there the browser asks (`copy_photos_controller.js`).
- **A link that only puts something else into the form's place asks too** (Cancel that brings the result back into the window): no page is
  left, so Turbo itself asks nobody.
- **A window that is a `<dialog>`** (the add form's own fields) asks as well. Its × sends `msp:close-dialog` first and closes only when
  nobody answers with `preventDefault()`; the apps' Back does the same (`open_overlays.js`). Escape is taken before the browser hears it: a
  browser closes a `<dialog>` at the second Escape in a row, whatever `cancel` says.
- **Short forms that start empty keep nothing and ask nothing**, on purpose: a duplicate report, a puzzle for the catalogue, "Only a
  puzzle", the name of a teammate, a note for lending. A few short fields are typed again sooner than a question is read.
- It stands over the form's window, which stays as it is under it. Closing the tab and a reload ask in the browser's own words.
- What it does not catch: a second tap on the same tab of the apps, a push message, the app closed by the phone.
