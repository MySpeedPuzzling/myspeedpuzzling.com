# The list behind ⋯, and lists to pick from

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rule: "The List Rule". Why: [decisions](decisions/controls-and-forms.md#buttons-and-what-they-do).

`templates/action_list/`, `assets/styles/_action-list.scss`. Every line has its icon and is tall enough for a finger, in `ink`
with a `text` icon.

- On a phone from the bottom like a window: the thing's picture, name and second line on top (under a page's title its name, over
  ticked rows how many), × beside them, lines 48px (Android 52), the page dimmed. A tap beside it only closes it. A long list
  scrolls, its top stays.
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
