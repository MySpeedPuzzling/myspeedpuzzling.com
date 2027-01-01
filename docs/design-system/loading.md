# While something loads

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rule: "The Loading Rule". Why: [decisions](decisions/messages-and-states.md#when-there-is-nothing-or-not-yet).

A part that comes after its page keeps its room and shows nothing for the first second. Then still grey shapes stand in the real rows'
places. After ten seconds the last row gives way to "This takes longer than usual. Try again". A failed load says "This did not load. Try
again" at once. In code: `_loading.html.twig` + `loading_place_controller.js`; the times are `$loading-wait` and `$loading-slow` in
`_loading.scss`. A button that works has its own ring, "Show more" too: [buttons.md](buttons.md#while-it-works).

- The shapes are the real rows' own boxes with `ls-bar`, `ls-block` and `ls-face` in them, so nothing jumps. Headings stay above them.
- A window somebody opened (the bell, a player's card, the line-up sheet) shows the shapes from the start: `ls-now` on the place.
- A window its button knows opens with the tap, in its own form ([a window that stands still](windows.md#a-window-that-stands-still)).
- Any other window of the page (`modal-frame`) opens with its content, or after 300 ms with shapes: a title, three lines, a button and a real
  ×. Until then what was tapped answers: it stays pressed (the whole row, or the button of a menu that closed) and a second tap does
  nothing. No wheel on it. "Try again" after ten seconds drops the first request.
- A screen reader hears one "Loading" and the words after a failure. "Try again" is a button, 44 px (48 px on Android).
- A page from the cache and Back show the content, not the shapes.
- A list somebody filters or sorts keeps its old rows; after the same second they fade to half until the answer is there. No wheel,
  and what is above the list stays as it is. In code: `ls-list` around the rows and their number.
- **A list that becomes another one** (a chip, a type, a part of a league, another search) and does not load: the words take the place of
  the rows, what was chosen stays chosen, and "Try again" asks for that. Rows of one choice never stand under another. Where the rows are
  right (one more look at the same list) they stay and a floating message says it. In code: `askForPart()` of `assets/ask_for_part.js`
  for a script's own request; a Turbo frame gets `data-says-lost` (`assets/frame_lost.js`), with a selector of the choice inside it that stays.
- A picture editor (result, month) shows the picture's own place in grey, in its format; a picture that is drawn already stays and fades while the
  next one comes. The little square of a photo somebody just added is grey at once: it answers their tap.
- The one wheel that stays is the scanner's while the camera opens: what is coming has no shape (`TurningWheelGuardTest`).

## An open list

The list under a field (brand, puzzle, event, artist, person) while its entries are on their way: `showWaitingRows()` of
`assets/waiting_rows.js`, called last before Tom Select starts; the look is `_waiting-rows.scss`. A new kind of row gets a line in `ROWS` there,
built from the real row's own box.

- **Nothing here yet:** no panel in the first second; a quick answer just opens the list. Then grey rows as high as the real ones: three for a
  search, as many as the list is high when all of it is coming (brands, the puzzles of a brand), so it does not grow when they are here.
- **Rows here already:** a search keeps the rows of its last answer, they fade after the second. In a list that is still coming the chosen
  entry stays as it is, with grey rows under it.
- The second counts from the first question without an answer, not from the last letter.
- **Grey rows are no rows:** no tap, no arrow key, no Enter stops at them. "Add as a new …" is not there while a list has nothing to show yet:
  whoever cannot see what there is adds it a second time. Where rows stand it stays last.
- **People offered before anything is typed** (`fetchFirstRows()`: partner finder, a guest's account): the picker is there at once, they come
  into it under the same rule. Searching works meanwhile, and without them.
- **After ten seconds** "This takes longer than usual. Try again" lies over the last grey row, or stands above the rows. The request goes on and its answer
  still counts; "Try again" asks once more, and an older answer never takes the place of a newer one. The brand and the event list of the
  result form have the words without the button: their request ends by itself.
- **A failure** says "This did not load. Try again" above everything else in the list, never "nothing found". After the tap the line says
  "Loading" and keeps its height, so "Add as a new …" does not move under the finger.
