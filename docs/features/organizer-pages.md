# Organiser pages - the shared look

Every page that sets up or runs an event or a league looks and works the same. The organiser is not technical and often
holds a phone: within three seconds they know what the page is for, what state it is in and what to do next.

Markup `templates/organizer/`, styles `assets/styles/_organizer.scss` (every class is `mng-`), three small controllers.
The page is wrapped in `<div class="mng" data-controller="organizer-confirm">` with one
`organizer/_confirm_dialog.html.twig` at its end (leagues: `league_manage/_layout.html.twig`). The page to copy from:
`league_manage/weeks.html.twig`.

## Rules

1. **Read first, edit on demand.** A row says what is set; its fields stand behind "Edit". Never a row of open selects.
2. **One coral button per card**, and only where something waits to be done. The rest is outlined, quiet or in the ⋯ menu.
3. **White cards with border and shadow** on the white page. Title and one line of help stand above the card.
4. **Say a thing once.** A problem of ten rows is one notice with a count and one button; a row gets a small pill at most.
5. **Dates in words** (`events_date`), the event's name only where several events mix, names wrap and are never cut.
6. **What goes is named** before it goes, with what stays. Destructive actions stand last.
7. **What is done folds away** (`mng-fold`), so the page starts near the work.
8. Dark text; colour only on pills, icons, bars and the one button. Nothing below 44 px on a phone.
9. Everything works without JavaScript: panels are `<details>`, every Save submits the form.

## Parts

| Part | Use it for |
|---|---|
| `_header.html.twig` (embed, block `actions`) | name, state pill, one line of facts, at most one button + ⋯ menu |
| `_tabs.html.twig` | the page's tabs; `count` and `attention` (a dot with its text) per tab |
| `_section_head.html.twig` (embed, block `actions`) | title + one line of help above a card |
| `mng-card`, `mng-card--list` | a card; `--list` when rows run from edge to edge |
| `mng-card-head`, `-title`, `-sub`, `-foot` | a card that has its own name, and "+ Add …" under its rows |
| `mng-list` > `mng-row` | a row: `mng-day` (`_day.html.twig`), `mng-row-main` (title, pills, `mng-facts`), `mng-row-work` (state + button) |
| `mng-edit` + `_edit_summary.html.twig` | "Edit" of a row or card head (add `mng-row--editable` / `mng-card-head--editable`) |
| `mng-add` | "+ Add …" that opens its form where it stands |
| `mng-pill` (`--ok`, `--warn`, `--info`, `--danger`) | a state or a kind, one or two words |
| `_progress.html.twig` | "6 of 11 entered" with its bar |
| `_notice.html.twig` (embed, blocks `body`, `actions`) | one thing to know: `info`, `attention`, `success`, `error` |
| `_empty.html.twig` (embed, block `actions`) | nothing here yet: what will be here and the button that starts it |
| `_option.html.twig` in `mng-options` | a choice of a few as cards with a title and one line (`more` = its own fields) |
| `mng-ticks` > `mng-tick` | several of a few (divisions) |
| `mng-more` | "More options", with the choice made now in `mng-more-now` |
| `_menu.html.twig` (embed, block `items`) | the ⋯ menu; `mng-menu--button` with a button of words |
| `mng-pop` | a fact that opens over the page ("6 puzzles" with pictures) |
| `_save_bar.html.twig` | the bar of a long form; `on_change` = it comes with the first change |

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

- **`organizer-edit-form`** on the `<form>`: `is-dirty` while something differs from what the page came with (save bar, Undo),
  `cancel` puts a panel's fields back, `move` reorders `[data-organizer-edit-form-item]` and rewrites their
  `[data-organizer-edit-form-position]`, `keep-place-value` brings a saved page back where it was with the message as a toast.
  A refused save (422) sets `dirty-value="true"` and renders the panels it is about `open`.
- (`organizer-form` is another, older controller: it shows a part of a form for another field's value - the wizards.)
- **`organizer-confirm`**: `data-mng-confirm` (the question), `-text` (what goes, what stays), `-yes` (the button's word,
  else the pressed one's) and `data-mng-confirm-danger` on a form or on the submit button that removes something.
- **`organizer-menu`**: closes ⋯ menus and `mng-pop` (tap outside, Escape) and keeps them inside the window.
- A form with removing submit buttons starts with a hidden plain submit - Enter in a field presses the first one.
- All inputs of a form saved whole stay in the page, closed panels included. Never build them in JavaScript.
