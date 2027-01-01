---
paths:
  - "templates/**"
  - "assets/**"
  - "src/Component/**"
  - "src/Twig/**"
  - ".claude/symfony-ux-hotwire-architecture-guide.md"
---

# Frontend: the shared components

Turbo, design work, lists, forms and everything else of the frontend: `frontend.md` beside this file, loaded in the same moments.

## Messages (DESIGN.md "The Message Rule")

- **The one floating message**: `templates/_floating_message.html.twig` + `assets/styles/_floating-message.scss` +
  `toast_controller.js` on `<body>`. From a stream `_toast_stream.html.twig`, from a script `say(text, type)` of
  `assets/floating_message.js` (clones the `<template>` in `base.html.twig`), from a Live Component the browser event
  `toast:show`. Never build another one, never pass a duration: 6 s, 10 s with an action or more than 60 characters, longer
  while touched, hovered or focused. It always has a × (`toast#close`), without an action a tap closes it too.
- **After a redirect: `addFlash()`**, `base.html.twig` decides (`flash_floats()`): `success` and `info` up to 120 characters on one
  line float, everything else is the notice above the content (`_flash_notice.html.twig`, `data-flash="<type>"` on both).
  `danger` / `warning` = it did not work, never something that is done. Short, but to be read: `stays` (money, the account,
  something to do) or `waiting` (somebody else's turn). A page answered to a POST (422) floats nothing.
  With a link: a named flash and a line of its own in `base.html.twig` (`AddComparisonSubjectController::ADDED_FLASH`).
- One at a time: a newer one replaces it; two within 500 ms are one answer and follow each other, but one with
  a form (Undo) never waits. It stays until its Undo is answered. It measures what bar lies
  at the bottom (any `fixed` / `sticky` element lower than 40 % of the screen) and stands above it, so a new bar needs
  nothing. **What opens after it lies over it** and stops its clock (`LAYERS` in `toast_controller.js`: a new kind of menu, sheet or
  window goes in there); a message that comes while something is open stands above it and over its buttons (`FEET`: `.modal-footer`, `.form-end`, `.filter-sheet-foot`;
  the stream closes the window first, then says it), an open `<dialog>` takes it in (outside it is inert). `body:has(.rpe)` keeps it at the top.

## Windows (`assets/styles/_window.scss`, DESIGN.md "The Window Rule")
- A Bootstrap window may open over the shared one: closing it (button, Escape, a tap outside) leaves the lower one open with
  everything typed. A listener for `…bs.modal` on a window checks `event.target`, the events of an inner one bubble
  (`WindowOverWindowScriptTest`).
- One frame for every Bootstrap window, the shared `modal-frame` included: corners, shadow, title, × and "from the bottom" on
  phones, for the web and the apps. Values: `$window-*`, `$shadow-window`, `$shadow-sheet`. It is imported before the pages' own
  styles; only the iPhone app's keyboard rules live elsewhere (`_native-app.scss`). A page adds no corners, shadow or place.
- A phone browser's keyboard lies over the window's end: `assets/window_keyboard.js` gives it that much room (`docs/features/mobile-apps/keyboard.md`).
- One that has to be a `<dialog>` (over a form, over another window): `<dialog class="modal">` around the same inside, `showModal()`.
  It never has `.show`: a script asks for `dialog[open]` too. Its `.bottom-edge` for the iPhone app and Safari stands inside it.
- `modal-dialog-scrollable` = only the body scrolls; without it the `.modal` scrolls and nothing inside is clipped (pickers' lists).

## The list behind ⋯ (`templates/action_list/`, `assets/action_list.js`, DESIGN.md "The List Rule")
- A Bootstrap dropdown whose `<ul>` has the class `action-list` and prints `action_list/_attributes.html.twig` (title, second line,
  picture). Each `.dropdown-item` holds `action_list/_line.html.twig`; what deletes also has `action-list-danger` and stands last
  after a divider. A shared button in a list: `in_list: true`.
- On a phone the same `<ul>` is a `popover` while it is open: it stays in its row, form or Live Component and is painted above
  everything. Never move it, never give it an id (a header and its compact bar print the same list).
- In the apps it is Apple's menu / Google's sheet (`native_action_list.js`, bridge `action-list`): words, icon, note, lock, "New", heading only. Anything
  else in a list: `data-native-list="page"` + its reason in `ActionListsInTheAppsTest`. A list of one row among others passes `row` too.
- Clicks that hit no line stop in the list, so `row-link` around it hears nothing.
- A puzzle's list: `puzzle/_dropdown_actions.html.twig`, what removes in `puzzle/_dropdown_removals.html.twig`; a seller's offer:
  `sell-swap/_own_offer_lines.html.twig`; behind a page title's ⋯: the `menu` of `_page_head.html.twig`, `<li>`s with these lines.
- A dropdown's button with an id inside a Live component: give its wrapper an id too (`filters/_sort.html.twig`), or an answer that puts
  something before it makes a new wrapper and a new list around the old button. Bootstrap would go on opening the old list;
  `assets/dropdown_after_redraw.js` lets go of it, at the next press and at once while it is open (`DropdownAfterRedrawScriptTest`).
- One of many is chosen (an order, a country): each line is `action_list/_choice.html.twig` (tick, `aria-current`), no icons.
  A long list opens with that line in sight: the list's own `scrollTop`, never `scrollIntoView()` or `scrollBy()`; by a key at its first line.
- A list a script of the participants sheet builds: `listLineHtml()` (`assets/participants_sheet/sheet_grid.js`) prints the same line; the menu at a cell (`.sheet-cell-menu`) has the look without the class.
- A stream that draws a list again passes the same title, second line and picture as the page (`ActionListTest`).

## Asking first (`assets/question.js`, `templates/_question.html.twig`)
- "Delete this?" on a page for players: `data-turbo-confirm` (the question, then what happens) + `data-native-confirm-button`
  (the verb, max. 40 characters) + `data-native-confirm-style="destructive"` where something is gone, on the form or its button.
  The web opens our own question, the apps the system's box (iOS reads the same attributes and needs the unchanged text). Never a
  bare `confirm()`. Without the verb the browser's box asks: admin pages and the few places that `DestructiveActionsAskFirstTest`
  lists. Organiser pages ask with `organizer/_confirm_dialog.html.twig` (same look, the focus always on Cancel) or as here; leaving with unsaved changes asks there with
  the browser's box, players' edit forms with `_leave_question.html.twig` (docs/design-system/windows.md).
- A form with `data-turbo="false"` also needs `onsubmit="return window.askFirst ? askFirst(event) : confirm(this.dataset.turboConfirm)"`.
- A button a script listens to (a Live Component's action): the same attributes + the `onclick` of
  `RoundTableManager.html.twig` (`askFirstOnClick`, with the browser's box for a cached older script).
- A window with the class `question` that a script opens itself: `markTapped(dialog)` (`assets/tapped.js`) before `showModal()`.
- A script: `await ask(question, { yes, danger: true, opener })`. The answer comes later: read again what it acts on.
- The question sits in the browser's top layer, above every Bootstrap window, and keeps Escape for itself.
- Only a question that needs a count from the server, a small choice, a third answer or a script's words is a Bootstrap window:
  `_question_window.html.twig` in a `.modal-dialog.modal-question`; in `modal-frame` its wrapper and the button that opens it both
  carry `data-modal-size="modal-question"` (the bar of ticked puzzles: `danger` or `asks` on the action).

## A player's face, a flag, a level of difficulty

- **A face** is `_player_avatar.html.twig`, in a script `playerFace()` / `playerFaceHtml()` (`assets/player_face.js`): photo, else flag, else
  letter. A private player hidden from the viewer: `hidden: true`, and no name, code or country goes into it.
- **A flag** is `<span class="fi fi-cz">`: its thin line comes by itself, never `shadow-custom` (`FlagLineGuardTest`).
- **A level** in words is `_difficulty_level.html.twig`, a guessed one with `estimated: true`; on a picture `_difficulty_corner.html.twig`.

## Notices (DESIGN.md "The One Notice Rule")

- **A box that stays on a page** is `templates/_notice.html.twig` (`problem`, `waiting`, `info`, `done`, `tip`), never `class="alert"`:
  `NoticeTest` holds the list of pages that still have one, and it only gets shorter. Always `with_context = false` / `only`.
- In a card or a form `inside: true`. Rich words and forms go into the blocks `body` / `actions` of an embed. A tip gets × from
  its `hint` (a `HintType`), only for somebody signed in.
- In a window a refusal or an error is the first thing in `.modal-body`; a hint about one field stays at the field. With something
  under it, it stands in a `<div class="mb-3">`, an answer to a sent form also with `role="alert"`.

## The computer's top bar
From 576 px on the web only (on the pages of `OnlineEventPages::staysLight()` from 992 px until 28 February 2027); words without room move into More; **a new menu line goes into two lists**, or `DeskBarTest` fails: `docs/design-system/top-bar.md`.

## The website's bar on a phone
Below 576 px, behind `PHONE_BAR_WEB`: `docs/design-system/phone-bar.md`. A new page belongs to one of its five places (`PhoneBarPlace`), a link taken out of
the phone's header has another place (`PhoneBarTest`). Its ☰ opens the apps' menu, one list for both (`native/_side_menu_lines.html.twig`). Never on the pages of `OnlineEventPages::staysLight()`.
