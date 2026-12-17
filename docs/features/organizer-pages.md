# Organiser pages - the shared look

Every page that sets up or runs an event or a league looks and works the same. The organiser is not technical and often
holds a phone: within three seconds they know what the page is for, what state it is in and what to do next.

Markup `templates/organizer/`, styles `assets/styles/_organizer.scss` (every class is `mng-`), four small controllers.
The page is wrapped in `<div class="mng" data-controller="organizer-confirm organizer-landing">` with one
`organizer/_confirm_dialog.html.twig` at its end (leagues: `league_manage/_layout.html.twig`). The page to copy from:
`league_manage/weeks.html.twig`.

## Rules

1. **Read first, edit on demand.** A row says what is set; its fields stand behind "Edit". Never a row of open selects.
2. **One solid coral button on the page as it opens** - the next thing to do (leagues: today's night, else the oldest that
   waits for times or for publishing, `LeagueNightsNow::$main`). Others that wait: the coral outline
   (`btn-outline-primary`). Nothing to do there now: quiet text (`mng-quiet`). Everything else is `btn-outline-secondary`,
   quiet or in the ⋯ menu. (The Save of an opened panel is solid too.)
3. **White cards whose edge is seen at arm's length**: a `$gray-400` border, the shadow below, 1.5 rem apart, the head on
   `$gray-100`. Title and one line of help stand above the card.
4. **Say a thing once.** A problem of ten rows is one notice with a count and one button; a row gets a small pill at most.
5. **Dates in words** (`events_date`), the event's name only where several events mix, names wrap and are never cut.
6. **What goes is named** before it goes, with what stays. Destructive actions stand last.
7. **What is done folds away** (`mng-fold`), so the page starts near the work.
8. Dark text; colour only on pills, icons, bars and the one button. Nothing below 44 px on a phone.
9. **Below 992 px** a row's state and buttons are a line of their own (state left, buttons right); a row with nothing to do
   says its state in the facts and keeps its button inside "Edit". **From 992 px** they are columns at the same place in
   every row, the main button last, a second action as quiet text before it.
10. Sizes: page title 1.5/1.875 rem, section 1.25, card 1.125 (600), row 1 rem on phones / .9375 (500).
11. Everything works without JavaScript: panels are `<details>`, every Save submits the form.

## Parts

| Part | Use it for |
|---|---|
| `_header.html.twig` (embed, block `actions`) | name, state pill, one line of facts, at most one button + ⋯ menu |
| `_tabs.html.twig` | the page's tabs; `count` and `attention` (a dot with its text) per tab |
| `_section_head.html.twig` (embed, block `actions`) | title + one line of help above a card |
| `mng-card`, `mng-card--list` | a card; `--list` when rows run from edge to edge |
| `mng-card-head`, `-title`, `-sub`, `-foot` | a card that has its own name, and "+ Add …" under its rows |
| `mng-list` > `mng-row` | a row: `mng-day` (`_day.html.twig`), `mng-row-main` (title, pills, `mng-facts`), `mng-row-work` (state, then `mng-row-actions`; `--quiet` = nothing to do there now) |
| `mng-edit` + `_edit_summary.html.twig` | "Edit" of a row or card head (add `mng-row--editable` / `mng-card-head--editable`) |
| `mng-add` | "+ Add …" that opens its form where it stands |
| `mng-pill` (`--ok`, `--warn`, `--info`, `--danger`, `--draft`, `--today`) | a state or a kind, one or two words |
| `_progress.html.twig` | "6 of 11 entered" with its bar |
| `_notice.html.twig` (embed, blocks `body`, `actions`) | one thing to know: `info`, `attention`, `success`, `error` |
| `_empty.html.twig` (embed, block `actions`) | nothing here yet: what will be here and the button that starts it |
| `_option.html.twig` in `mng-options` | a choice of a few as cards with a title and one line (`more` = its own fields) |
| `mng-ticks` > `mng-tick` | several of a few (divisions) |
| `mng-more` | "More options", with the choice made now in `mng-more-now` |
| `_menu.html.twig` (embed, block `items`) | the ⋯ menu; `mng-menu--button` with a button of words |
| `mng-pop` | a fact that opens over the page ("6 puzzles" with pictures) |
| `_save_bar.html.twig` | the bar of a long form; `on_change` = it comes when a panel's own Save is not enough |
| `mng-fold` in a card's head | everything below the head folded to one line (what is done) |
| `mng-now` | one line on top: the next thing and how much waits, each a jump to its row |

```twig
<li class="mng-row mng-row--editable">
    <div class="mng-row-main"><div class="mng-row-title">{{ division.name }}</div></div>
    <details class="mng-edit" data-organizer-edit-form-panel>
        {{ include('organizer/_edit_summary.html.twig', {of: division.name}, with_context: false) }}
        <div class="mng-edit-panel">
            … fields …
            <div class="mng-edit-actions">
                <button type="submit" class="btn btn-primary">{{ 'organizer.save'|trans }}</button>
                <button type="button" class="mng-quiet" data-action="organizer-edit-form#cancel">{{ 'organizer.cancel'|trans }}</button>
                <div class="mng-edit-rare">… move, remove …</div>
            </div>
        </div>
    </details>
</li>
```

## Behaviour

- **One Save at a time** (`organizer-edit-form` on the `<form>`). Changes inside one open panel are that panel's own: its
  Save and Cancel, no bar. Something moved, or changes in several places: the bar (`has-bar`), which names them
  ("Week 4, Week 5": `data-organizer-edit-form-title` of the item, `-name` of a panel outside one) - and the panels keep
  only their Cancel. `move` reorders `[data-organizer-edit-form-item]` (off at the ends, "Now Week 2" told, the pressed
  button stays in place), Undo puts everything back, Escape closes a panel nothing was changed in.
- **A refused save** (422) sets `refused-value="true"`, renders what was typed, the panel it is about `open` with the error in
  it, and `landing` = that panel's id. What is not in the league yet wears "Not saved" and offers nothing to do. Cancel and
  Undo then load the saved page: the typed values came with it as its own.
- **Leaving** with something unsaved asks (`organizer_leave_guard.js`: links, Back, another form of the page, closing the
  tab) - never after a save, never when nothing changed. Back needs `back_question.js`, imported before Turbo.
- **After a save** the page lands on what changed (`organizer-landing`; the flash `ManageLeagueWeeksController::LANDING_FLASH`
  holds its id): opened, lit up for a moment, focused - and the message says what happened ("Tue, 15 Dec is now in Week 4.",
  `LeagueWeeksChange`), also as a toast when it is off the screen. Its `show` action does the same for a link to "#id".
- (`organizer-form` is another, older controller: it shows a part of a form for another field's value - the wizards.)
- **`organizer-confirm`**: `data-mng-confirm` (the question), `-text` (what goes, what stays), `-yes` (the button's word,
  else the pressed one's) and `data-mng-confirm-danger` on a form or on the submit button that removes something.
- **`organizer-menu`**: closes ⋯ menus and `mng-pop` (tap outside, Escape) and keeps them inside the window.
- A form with removing submit buttons starts with a hidden plain submit - Enter in a field presses the first one.
- All inputs of a form saved whole stay in the page, closed panels included. Never build them in JavaScript.
