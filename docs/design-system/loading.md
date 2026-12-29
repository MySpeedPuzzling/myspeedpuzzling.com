# While something loads

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rule: "The Loading Rule". Why: [decisions](decisions/messages-and-states.md#when-there-is-nothing-or-not-yet).

A part that comes after its page keeps its room and shows nothing for the first second. Then still grey shapes stand in the real rows'
places. After ten seconds the last row gives way to "This takes longer than usual. Try again". A failed load says "This did not load. Try
again" at once. In code: `_loading.html.twig` + `loading_place_controller.js`; the times are `$loading-wait` and `$loading-slow` in
`_loading.scss`. A button that works has its own ring: [buttons.md](buttons.md#while-it-works).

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
