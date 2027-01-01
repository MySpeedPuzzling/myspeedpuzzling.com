# The list behind ⋯, and lists to pick from

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rule: "The List Rule". Why: [decisions](decisions/controls-and-forms.md#buttons-and-what-they-do).

`templates/action_list/`, `assets/styles/_action-list.scss`. Every line has its icon and is tall enough for a finger, in `ink`
with a `text` icon.

- On a phone from the bottom like a window: the thing's picture, name and second line on top (under a page's title its name, over
  ticked rows how many), × beside them, lines 48px (Android 52), the page dimmed. A tap beside it only closes it. A long list
  scrolls, its top stays.
- **One dim.** A line that opens a window keeps the page dimmed: the list goes down, and in the frame the window opens in its own dim
  takes over, as dark (`list_dim.js`). An answer without a window, or a second without any, lets it fade. A line that asks a question or
  does something on the page itself lets it go at once, over an open window as well.
- **In the apps a line that opens a page closes the list at once**, without going down: the app takes its picture of the page in that
  moment and shows it on the way back ([native-chrome.md](../features/mobile-apps/native-chrome.md#back-over-unsaved-text-2026-12-17-from-121)).
- From 576px beside its button, up to 320px wide: 14px corners, `$shadow-action-list`, lines 38px (44 under a finger), `ground`
  under the mouse, the page not dimmed.
- What deletes or removes comes last, after a divider, in `coral-ink`, and asks first - unless one tap brings it back (off the
  Wish List). No other line has a colour of its own, no icon either: one that is on is filled in the same grey.
- *One of many* (the order of a list, the country): no icons, a coral tick before the chosen line, its words in
  medium; a flag stands at the end. A field ("Another country…") is the last line, on a phone the list stands on the keyboard.
- A long list where one thing is chosen opens with that line in sight; the page does not move. On a computer it is never longer than the
  window. Opened by a key it starts at its first line. The pages of online events follow after February 2027 (`docs/TODO.md`).
- *Whose times* ("Estimates for", "Who's solving?"): one row for both lists (`insights/line_up/_choice_row.html.twig`): faces, the name, how
  often together, a thin line between rows, the coral tick at the end (Android a radio in front). Rows at least 52px; beside its
  button up to 380px wide and 25rem high, then it scrolls.
- *Several can be on* (the columns of a table): the same tick before each one, the words stay normal. The same action for several
  rounds: words only, never a mix.
- Until March 2027 the lists of the organiser pages (`.mng-menu-list`) have this look but open beside the button on a phone too
  (`docs/TODO.md`). The events page's ⋯ comes from the bottom.
- The button for what can be done with a thing is ⋯, in the Android app ⋮ (`_more_icon.html.twig`, `more_icon.js`), in grey, over
  a photo white on a dark round. Where one thing is chosen it says in words what is chosen, with a small arrow.
- For members only: a lock at the end. A second line under the words and "New" at the end are the only other things in a line. One
  exception: the live event pill has the live dot in the icon's place and the event's time at the end.

## In the apps

From 1.5.0 the list is the phone's own (Jan's pick of 2026-12-23, the pictures seen on 2026-12-29): Apple's menu at the button, Google's sheet
from the bottom. The web and older app versions keep the page's list. `assets/native_action_list.js`, bridge component `action-list`,
`ActionListComponent.swift` / `.kt`.

**On an iPad too, from 1.6.0:** its app names a second component, `action-list-wide`, and gets the list in a window of every width. Without that
name the list is the app's only under 576 px: an Android tablet and 1.5.0 on an iPad keep the page's list beside its button.

- The page sends the words of its lines and clicks its own line for the answer: links, forms, questions and scripts work as ever.
- Our icons on both. What deletes is last, in red, and groups stay parted; a small heading over a group stays.
- **iPhone:** a grey title only where the list belongs to one row of many, because the menu covers the row: `row` of
  `_attributes.html.twig`, the name, for a result also its time. None on a thing's own page and for the order. No "New" and no second
  line under "Suggest a change" (`data-list-note-spare`): the menu is low. The lock stands on the icon, said in words to VoiceOver.
- **Android:** picture, name and second line on top, a handle, no ×. Everything the page's list has.
- **A list with more than words in it stays the page's own** and says `data-native-list="page"`: a field, faces, a clock, and the
  organiser pages until March 2027. `ActionListsInTheAppsTest` holds them with the reason. Pages with `links-as-before` too.
- Suggestions under a search field are no list of this kind and stay as they are.

## In a long list

A page that shows a whole library holds its lines once, not once per row. For own collections, unsolved, solved, wished for, lent and
borrowed puzzles (`_puzzle_library_item.html.twig`).

- A row has the numbers of its lines (`data-lines="0 1 4|7 8"`) and only the ids those lines need. Every different line stands once in
  `<template id="row-menu-lines">` after the rows, with placeholders for ids and names. `assets/row_menu.js` puts the list together when
  it opens for the first time: no request, no wait. What a person typed goes in as text, never as HTML.
- **Which lines a row has the server decides**, with the same templates as everywhere: `Services\PuzzleRowMenus` renders
  `puzzle/_row_menu_lines.html.twig` once per different state of a row. A new line goes in there and needs nothing else, unless it says
  something of its own about the row: then it needs a placeholder (`PuzzleRowMenus`, `row_menu.js`, `tests/RowMenus.php`).
- A new page of such rows: `{% set menus = puzzle_row_menus() %}` before the rows, `menus` handed to each one, `_row_menus.html.twig` after
  them and outside the element an answer replaces. A row in a Turbo stream comes without `menus` and has its whole list.
- ⋯ is a link to the puzzle's page, so it leads somewhere without JavaScript too. With it, it is a button: Enter, Space, no long press.
- A row holds no Twig indentation (`{%-`), it is most of what is left of its size.
- Tests: `PuzzleRowMenusTest` compares the browser's lists with the server's in every state and holds the size. A test that looks for a
  line on such a page asks `RowMenus::opened($page)`: on the page itself "this line is not there" is always true.
