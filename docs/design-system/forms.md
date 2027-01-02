# Form fields

One look for every field, picked by Jan on 2026-12-23. The boxes, edges, errors and ticks reach the whole site through
`assets/styles/_variables.scss` ("Forms"), `components/_field.scss` and `_tom-select.scss`. Names, stars, switches and the end of
a form come from `templates/form/` and are switched on form by form. Organisers' forms have them too, except displays, the online
settings of a season and the participants' import: those keep their " * Required" until their turn.

The rule in short is in [`DESIGN.md`](../../DESIGN.md#components). A hint stands only where people really go wrong; the error takes its place
and says what to do. Rare fields fold behind "More details".

## A Symfony form

```twig
{% form_theme form 'form/fields.html.twig' %}
{{ form_start(form) }}
{{ include('form/_fill_in.html.twig') }}
{{ form_row(form.name) }}
{{ include('form/_end.html.twig', {main: 'forms.save'|trans, cancel: {href: back}, form: form}, with_context: false) }}
{{ form_end(form) }}
```

The apps have the same theme. Where they draw a field in their own way (Edit profile: the name before the field on the iPhone, on its
border on Android), the styles do it (`.ns-ios` / `.ns-android` in `_settings.scss`), never a second theme.

A Live Component draws its form again by itself, so the `form_theme` line stands in the component's own template. Ids, names and
the classes `is-invalid`, `invalid-feedback`, `form-text` are those of Symfony's Bootstrap theme; the name has the class
`field-label` instead of `form-label` (the old " * Required" hangs on that one).

## How wide

From 576 px a search or writing field is at most 640 px wide (`_field-width.scss`), on a computer too. It is a maximum: a field beside others
keeps its column, and a field's own smaller `max-width` wins. Left out: the form of a result, the chat's writing bar (as wide as its conversation),
and until 28 February 2027 the pages of online events, the Results desk and the participants sheet.

The button stands where the fields end, not at the far edge of the page: a form with one column of fields and nothing else gets
`form-one-column` around it, with `form-one-column-group` where the fields stand in the white card of `_section.html.twig` and
`form-one-column-card` on a page's column with a card in it. A form with wider things in it (cards to choose from, a table) ends with those.
Words above a form that is the whole page stand inside that wrapper too and end with it.

## Star or "optional"

Marks show only where a form has both kinds. All needed (sign in) or one field: nothing. All optional: no marks, the one line "You
can leave anything empty". A field that starts with an answer has no mark. **Adding and editing look the same**: a needed field keeps its star when it is already filled in.
`FieldMarkExtension` works it out:

| Field | Mark |
|---|---|
| `required` | star |
| not `required` | "optional" |
| a list without an empty line, a switch, a tick that may stay off, several choices, locked, hidden | none |
| a tick that must be on, one of a few that must be chosen | star |

| Option | |
|---|---|
| `field_mark: FieldMark::Needed` | the server refuses it empty, the type says `required: false` (adds `aria-required`) |
| `field_mark: FieldMark::Optional` | the other way round |
| `field_mark: FieldMark::Changes` | both are in the label, a script picks one with the label's class `required` |
| `field_mark: FieldMark::None` | it starts with an answer |
| `field_marks: true` (of the form) | marks always: the page has more fields, written by hand, or the fields beside the needed one are ticks, or its only field may stay empty |
| `help_stays: true` | the help says how to write the value, so it stays beside an error |

`{{ form_row(form.password, {password_toggle: true}) }}` adds the eye that shows a password.
`label_aside: {words, href, attributes}` puts a link at the end of the line of the name.

**A mark that lies is worse than none, and a mark never changes what a form accepts**: `required` also decides what the browser
stops and whether a list has an empty line, so it is never changed for the look. `FieldMarkTellsTheTruthTest` finds a field that says
"optional" and is refused by `NotBlank`, `NotNull` or `IsTrue`. A refusal in a callback, a controller or an entity it cannot see.
Two fields of which one is needed: no marks, a grey sentence above both. Two ways to one answer of which only one is on the screen:
the star stands at what is visible (a round's puzzle in "An online evening": the search alone, else brand and puzzle).

## The search of a list

`filters/_search.html.twig`, its look `_search-field.scss`. Its height is `--search-field`: 44 px, more only with large letters. What stands
in the field or beside it takes its height from there, never 44 px by hand.

## By hand

| Partial | |
|---|---|
| `form/_label.html.twig` | the name: `words`, `for`, `mark`, `aside` (a link at the end of the line, outside the label), `note` (a quiet word after the star: "· next day"), `script_words` (a script writes the words) |
| `form/_help.html.twig`, `form/_error.html.twig` | the sentence below; the field points at its id with `aria-describedby`. What a refused field says stands in `validators.*.yml` (`FormErrorWordsGuardTest`) |
| `form/_choice.html.twig` | a switch (`kind: 'switch'`), a tick or a circle (`kind: 'circle'`: one answer of several, together in a `<fieldset>` named by its question, a `<legend>` as a rule), the control left, the whole line is the target. The apps get their own switch. Its knob slides, the middle of the first line of words is its middle: a line is 24 px and grows with large letters (`--choice-line`), the control goes down with it (`--choice-down`); where the line is centred by itself set `--choice-down: 0px` |
| `form/_fill_in.html.twig` | "* Please fill in": `show: 'mixed'` |
| `form/_section.html.twig` | fields that belong together (`{% embed %}`; `title_id` for aria-labelledby, `mark` = the `field_mark` of a question the heading itself asks, so it gets the star): a thin line between groups on a phone and in a window, the white card on a computer |
| `form/_player_or_name.html.twig` | "a player code or a name" (lend, borrow, pass on, reserve, sell): the box, below it the player's favourites and the people of their conversations |
| `form/_end.html.twig` | the end of the form |

Three shared parts also stand on pages without our fields: `puzzle/_code_inputs.html.twig` (barcodes, brand codes) and
`puzzle/_names_editor.html.twig` (moderators) look like the rest of the form when the page gives them a `mark`, and
`event_wizard/_puzzle_search.html.twig` ("Find the puzzle") with `own: true`: both wizards give it.

A typed text says how long it may be: `#[Assert\Length(max: …, maxMessage: 'organizer_form.too_long')]`, never more than its column
takes (`#[Column]` without a length: 255). Without it a longer text is an error page and everything typed is gone.
`FormTextLengthTest` finds a new field without one.

Several short fields in one row (a round: who competes, start, limit, team size): their errors stand together right under the row,
before any message, and each field points at its own with `aria-describedby`.

A group (ticks, circles, option cards) has its error below the group, like a field has it below its box, never between the question
and its answers. A list of rows: every wrong row says what is missing in it, also when it is the same in all of them.

A field stands in `<div class="field">`. What belongs to a switch: `<div class="field-inside">` right after it; to one answer of
several: `field-inside field-inside--chosen` right after its circle, shown while it is chosen (no script). A text to copy:
`form-control field-readonly` and `readonly`; one of several lines (`<textarea>`) also `is-whole-text`, as tall as its words. A page that uses these parts uses them for all its fields (`FormFieldMarkupTest`, which also looks
that every step of the two wizards has them).

A switch that gives a result a pill (1st try, Unboxed) shows that pill before its words: `result_pill: 'first_try'` in `form_row`,
`pill` in `form/_choice.html.twig`. It is the shared `_result_pill.html.twig` in full colour, on or off alike, and a part of the label:
no link and no tooltip in it, a tap on it turns the switch.

A list whose rows are ticked has the same tick at the start of a row: embed `form/_choice.html.twig`, the block `words` holds the
row's name (and its pill), `more` its facts. The row's button stands beside the line (`results_import/_event_list.html.twig`).

A question nobody has answered yet is no mistake: no red, the select or a dark line says "Choose a round…". Red only comes back with
a refused form.

A setting that saves at once is not a form: it stays a row with its switch on the right (`settings/_rows.html.twig`).

## Choices

1. **Big marks one under another** are the normal look: round for one answer, square for several, the whole line can be tapped, a
   short sentence may stand under an answer. A Symfony field: `'big_marks' => true` beside `'expanded' => true` (`BigMarksExtension`,
   drawn by the theme; it changes the look only, never what is sent). By hand: `form/_choice.html.twig`.
   Below a group is the same room as below any field, whatever follows it (`_field.scss`); by hand: `<fieldset class="field">`.
2. **A box around each answer** is for choosing a way, with an icon and an explanation, up to about six, on a page.
3. Never boxes in a window or inside another box. One exception: the kinds of a collection stay boxes also in its window, because
   it is the same question as on the page.
4. Two or three short words: the switch (`_seg_switch.html.twig`). More than about eight answers: the field that opens a list.

**The same question has one look, everywhere.** "Who can see it" is always big marks, also where it has only two short answers. It
beats the rules above. One exception: "Who can see this puzzle?" of a new puzzle on the add form is one quiet line with the switch.
"Only me" is rare there, and everybody who adds a puzzle passes it (Jan, 30 December 2026).

Players' forms only, named one by one: the organisers' pages, the wizards and the moderators' tools keep their looks. `BigMarksTest`
names the forms without big marks, so a new one is a decision.

## The list under a field

What is found under a field while somebody types (brand, puzzle, artist, event, player) is one row everywhere: `Value\PickRow`
where the server builds it, `assets/pick_row.js` where a script does (`PickRowParityTest` holds them equal), the look in `_pick-row.scss`.

- The picture (44 px; a person round), then the name, then the facts under it in soft grey. Without a logo stands the sign of the kind, so all
  names begin at the same place; a kind that never has pictures (artists) has no place for one.
- Under the logo of a brand or an event lies `$logo-ground`: many are drawn for white paper and could not be read in the dark. It has 3 px of room
  round it and square corners: rounded ones cut the first and last letter of a wide logo. Puzzles and people have neither.
- The scanner's "Add as a new puzzle" has the same row for its brands (`multiscan_picker_controller.js`), built in the browser: its list is one for
  all languages. In its field a chosen brand has no number, and a name that was just typed has a plus in front.
- The marked row (chosen, under the mouse, reached by the arrows) has a grey ground and letters as dark as the others (2026-12-31; the pages of
  online events, the Results desk and the participants sheet follow after 28 February 2027).
- **A found player** is `playerRow()` (`assets/player_row.js`) wherever one is looked for: sharing, clubs, leagues, organisers, the partner finder,
  linking a guest, lending. Face, name, under it the code and, where the server sends it, the town. A private player the viewer may not see
  has the hat and glasses, no photo, no flag, no town. In the field stays name and code on one line.
- **A brand or an artist in a filter** is `filterOptionRow()` (`assets/filter_option_row.js`): the option brings `name`, `count` and `logo` beside
  its `text`, the select says `kind` and what is counted (puzzles, offers). A list that knows its brands only by name (somebody's solved puzzles,
  a player's own lists) takes the logo from `brand_logos()`: every logo stands in the page, from about
  500 brands with a logo on the list asks for its own brands only. A chosen brand stays plain text, in the field and in the pill.
- `FoundRowsScriptTest` fails on a script that draws a found player by hand and on a filter that does not say its kind. Rows of their own on
  purpose: "Add somebody" of Compare (level and "added") and "who is in your pair" of the registration (buttons in the page, no list).
- What was typed is **bold**, in every list of the site. No pink ground: that is the colour of something to tap or of trouble.
- Facts are lists of lines: `[['1000 pieces', '14872', 'EAN …'], …]`. The dots between them are drawn; a line that is too long breaks between two
  facts and never begins with a dot. No fact is cut off with "…".
- Everything passed in is HTML: escape what a player typed. A word that is not part of the search ("pieces") goes into `<span class="no-highlight">`.
- A row is at least 56 px high, with a thin line between two rows.
- What can be added new is a dashed card with the red plus, always the last row (`renderCreateOption()`, `realMatchesFirst()`): "Add as a new brand", "... puzzle",
  "... artist", "... collection", "Add as a guest". The first real match is marked, Enter takes it.
- Chosen, the same HTML stands in the field; a brand's is put on one line there.
- While the entries are on their way, and when they do not come: [loading.md](loading.md#an-open-list).
- The markup is cached by browsers: a change raises `PuzzleChoicesBuilder::FORMAT_VERSION` and `AddFormBrandsController::FORMAT_VERSION`.

### On a phone the list goes down to the keyboard

Behind `LISTS_TO_KEYBOARD` (admins, 30 December 2026). A tap into the field moves the page once, before the keyboard is there: the field stands under the
page's head with its words above it and an × beside them (`closeList()`: what was typed goes first, or leaving the field would add it). A link in that place
("Change default") steps aside while the list is open. When the
field is left the page is back where it was, unless somebody has scrolled or writes in another field already. From Brand the cursor
goes on to Puzzle, and that one comes up in the same way: only for this step the focus does not scroll (`focusNextField()`), as Safari would move
the page for it a second time and leave Puzzle too low.

Safari on an iPhone: a page moved while the keyboard is still leaving has its head drawn at the top, but the head takes the taps of a strip further
down, until the page is moved again (a tap on Brand opened Home). So once the keyboard has gone the page moves by one pixel and back
(`settle()` in `assets/list_over_keyboard.js`): nobody sees it, nothing is put into the page, and a page that somebody has scrolled since stays where it is.

- **It ends inside a row**, a third to a half of it showing, whatever the rows' height (`listHeight()` in `assets/list_end.js`). So the end of the
  list moves a little while somebody types.
- "Add as a new …" stays in view. With little room it gets lower (`is-low`), in the lowest list it comes after the last row
  (`is-lowest`). Where the card comes after the last row or stands alone it has only its dashed frame, no line around it.
- **The help line** at the foot of the list (`.ts-list-help`) is left out when fewer than two whole rows would stand above it
  (`roomBesideHelp()`): by the room, whatever the size of the letters. The card says the same as soon as somebody types. It does not scroll, so a
  swipe that starts on it does nothing (`touch-action`), or the page would move behind the list.
- **A swipe on the rows never moves the page behind them** (website and apps, a finger only): at its top or end a list that scrolls keeps the swipe by
  `overscroll-behavior`; where every row is in sight browsers do not ask that style and `assets/list_swipe.js` stops the finger, as on grey rows that are cut off. Taps,
  a held finger, two fingers and a swipe sideways are left alone.
- **The words over the field and the ×** stay as long as one row and a third of the next fit under it (7 rem). With less they make
  room; a field without a placeholder (Brand) then has its name inside until it is left (`nameInField()`). The list closes with a tap
  beside it or the keyboard's own key.
- **A turned phone** (the website; the apps are portrait only): once the page stands still the field is put under the head again, up or down
  (`bringUpAgain()`), with its words and × where they fit. After that the page stays there when the field is left.
- **The website** (`assets/list_over_keyboard.js`): asks `visualViewport`, as Safari and Chrome lay the keyboard over the page. Until it is there the
  list keeps clear of where the last one was. Less than 64 px of room: 200 px as before. The page moves with `bringUp()` of
  `assets/search_to_top.js`: phones only, never in a window, a sheet or a box that scrolls by itself; there only the list's end changes.
  The scanner's sheet grows to 12 px under the top of the screen, as in the apps, and its own part brings the field up
  (`bringUpInSheet()`); the page behind stays. No × beside the words there: a sheet with an × of its own has no second one under it, one of them
  closes everything (2026-12-30).
- **The apps** (`native_keyboard_fields_controller.js`): they moved the field already. New are the end inside a row, up to 480 px, the words on Android
  too, and the ×. After a choice the page stays where it is, as before. A search whose list waits for letters ("Somebody else?") comes up
  with the tap as well (`awaitsLetters()`), or the page would move under the typing. The × is there only while the words are in sight.
- With a mouse: `fitToRoom()` in `tom_select_create_option.js`, no switch.
- **A long list of its own** (Nationality, Time zone: `installLongList()` in `assets/long_list.js`): what is chosen is marked and
  stays in view while the list gets its height.
- **Rows for a finger**: in every list that opens at the tap a row is at least 44 px high on a touch screen, 48 px in the Android app
  (`_tom-select.scss`, one rule for all pickers; a picker may have higher rows, never lower ones). With a mouse they stay as they are.
  Lists with "Add as a new …" are the one exception and keep 44 px in the Android app: with 48 px less of the third row shows above it.
  The list itself is up to 236 px high on a touch screen, 256 px in the Android app, so that four rows are seen whole; with "Add as a new
  …" 200 px as before. Where a script knows the room, its height counts.

Tests: `ListOverKeyboardScriptTest`, `NativeKeyboardKeepScriptTest`, `ListsToKeyboardTest`, `ListRowsForAFingerTest`.

## The end of a form

`form/_end.html.twig`, on a page and in a window alike; it knows nothing about what is around it.

| Input | |
|---|---|
| `main`, `main_attributes` | the words of the main button; targets of `submit-prevention`, a name, `form`. `main_href`: it is a link. Without `main` a window can only be closed |
| `second` | another answer than the main button, `{words, attributes}`: a white outlined button that sends this form, or the one its `form` names; `{words, href}`: a link |
| `cancel` | the way out, it changes nothing: `{href}` a link, `{attributes: {'data-bs-dismiss': 'modal'}}` a button; `words` instead of "Cancel". On a page of the apps a link is left out by itself; `stays: true` keeps it |
| `delete` | `{words, form}`: sends the small `<form id="…">` that stands after this one and asks first (`data-turbo-confirm`). `{words, href, attributes}`: a link or a window that asks. `{markup}`: something ready |
| `form` or `wrong` | after a refused form: "2 things are missing. Go to the first one" above the button |
| `class`, `attributes` | of the block; `form-end-column` keeps three answers of a small window under each other on a computer too, and in a low window (a phone with the largest letters is one), where each has its own height and the whole width. A Cancel alone under something that stands in the middle (an offer of the membership) takes it as well: it stays in the middle, as plain words |

"Go to the first one" never leaves the page (`jump_link_controller.js` `field`, `showField()` in `assets/first_wrong_field.js`): the
name above the field is in sight, a fold opens, the focus goes into the field, no list and no calendar opens over the words. A field
that cannot be seen or is not there gives way to the first mistake that can. Without scripts it is the browser's own jump. A field a script
finds wrong by itself is shown the same way (`showThisField()`).

**A refused form shows its topmost mistake by itself**, everywhere, and no form has to ask for it (`assets/refused_form.js`, installed
once in `app.js`; what is shown and how: `assets/first_wrong_field.js`). After every refusal, on a page, in a window, in a frame or by a stream:

- Topmost as it is **seen**, not as it stands in the code. A sentence about the whole form (`.alert-danger`, `role="alert"`) counts too, one
  that stood there before the form was sent does not. A closed fold opens; what cannot be seen gives way to the next one.
- The field, its name and the sentence are in sight, at once: a glide ends where a phone's keyboard comes up. What is in sight already is not
  moved - it also stops the page on its glide to the top, which would take it away -, and a refused form without a mistake to see moves nothing. While the page is being finished (a picker is built, a picture comes in)
  the mistake keeps its place until they are there (three seconds at most). A touch, the wheel, a key, a page that scrolls,
  the focus going to another field or the keyboard opening ends it at once (`holdInPlace()` in `assets/keep_place.js`; while
  it holds, `holdStill()` next to it does not).
- With a mouse the focus goes into the field, with a finger around it: the keyboard would cover the other mistakes. It is given once; where a
  page has given it itself (`autofocus`), it stays there. Who tapped another field before the script's turn keeps it: neither the focus nor
  the page moves.
- Nothing happens while somebody types, on a page that is only opened, or on Back.
- A form the browser itself refuses (an empty `required` field) is not sent. The browser goes to its first field and says why, at once too:
  `refused_form.js` takes the site's glide away for that moment.
- A script that refuses by itself calls `showThisField()`, or `moveIntoSight()` for what is no field. Never a `scrollIntoView` of its own.
- A form with `data-turbo="false"` is heard of by the line at its end only (`form/_end.html.twig`), so it needs that line.

The windows of lending, borrowing, passing on and asking for a teammate take the marks off while somebody corrects them
(`refused_field_controller.js`): frame, sentence and the line at the end go together with the first letter in that field, never when
another one is changed. The add and edit form of a result do the same, once the field holds something else than what was sent (`compares`):
scripts fill fields there too. The line counts along ("3 fields" -> "2 fields"): it brings its sentences for fewer fields with it (`data-fewer`), the
plural forms stay with the translations. What was refused as a whole (too fast, a duplicate) belongs to no field and stays. The windows of lending are Live
Components that draw nothing anew on a change (`norender|*`): what a controller refused ("Player not found") is unknown to the component.

Its buttons are the family's (44px, 48 on Android, round ends).

On a phone the main button takes the whole width, Cancel stands below, Delete after a line. Anything wider has one row on the right,
Delete alone on the left: a page from 576 px (a small tablet, a phone on its side), a window from 768, and so do the pages of online
events until after 28 February. The place of Cancel only ever leads away and changes nothing: another answer that sends or saves ("I solved them
alone") is the `second`, under the main button or left of it.

**A page in the apps has no Cancel**, Back is always at its top. No page asks for it: the shared part leaves the link out (`page_shows_cancel()`,
`CancelOnPages`), and prints nothing at all when nothing else is left. It stays

- in a window, and in a form opened in its place on the page (a Turbo frame): there it closes the form,
- with `stays: true`: an answer ("Later", "Skip for now", "Keep it"), or a page where Back leads elsewhere: one that is the answer to a sent
  form (deleting a round), or a Cancel that brings something back (the ticks of a results import),
- on the pages of online events, the Results desk, the participants sheet, leagues and an event's own registration questions until after 28 February.

Something typed and not saved: Back asks the same "Leave without saving?" as Cancel did ([windows.md](windows.md#leaving-with-something-not-saved)).

On a page nothing stays: the end comes after the last field, never a bar over the page. Two exceptions: Back and Continue in "Add an
event", Save in "Choose your rounds". A window is the other case: its buttons are
always in view, so where the fields can be taller than the screen (an offer, "Your copy", a new gallery, lending and borrowing) the end stands in the
`.modal-footer`; outside the `<form>` the main button gets `main_attributes: {form: …}`. In a short window it is the last thing in the `.modal-body`.
While a keyboard leaves a window with such a foot at most 26rem, the buttons stand in one row there too (`low-window`, a container query on
the window: the iPhone app and browsers lower the window, not the page). On a phone on its side (`$window-low-screen`) the buttons
come after the last field there too and scroll with it; a question keeps its buttons in view.

**The sign-in pages** (`_auth_layout`, two-factor) are one narrow column: their one button is as wide as the column on a computer too, so
they keep `btn w-100` and the plain words under it. With a second answer ("Send it again") it is `form/_end` with `form-end-column`.

**Fields above, or a question?** A form with something to fill in ends with `form/_end`. A question with two answers and nothing to fill in
("Is this you?") has `.two-answers` ([buttons.md](buttons.md)). `HandMadeFormEndGuardTest` finds a pair of buttons made by hand; the places that
stay as they are stand there with the reason.

## The result form

Add, edit and the edit window share `_solving_time_form.html.twig` (`.result-form`, `_result-form.scss`). Four parts with a name: Puzzle,
Result, Who solved it?, More; in Collection mode the last three give way to the collection. A phone and the window have a line
between two parts, which belongs to the part below it (`.result-form-part`), so a hidden part takes its line along. A computer has
the shared white cards; "Who solved it?" is none.

On a computer (from 992 px) the add and the edit page are one column of 39rem in the middle, title and mode switch included
(`.result-form-page`), read from top to bottom as on a phone: puzzle, result, who, more. Only the edit window has two columns.

The scripts hold on to more than names and ids, so look here before something moves:

| What | Who needs it |
|---|---|
| `.field-group` blocks with `data-puzzle-add-form-target` | `puzzle-add-form` hides them with `d-none` per mode. The own fields stand right before `commonSection`: a sibling rule hides them |
| the label of the day | the same script toggles its class `required`: star in Speed, "optional" in Relax (`FieldMark::Changes`) |
| the words of "Time" | `unfinished-result` writes them with `textContent` and toggles `required` on them, so its target is a span inside the name (`script_words` of `form/_label`); the star stands beside it |
| the Save button | `submit-prevention` turns its ring and writes "not saved" and "still saving" right before it: a full row of `.form-end`; how far the photos are stands in `.save-progress` above |
| `.file-drop-area`, `.file-drop-input` | upload state after it, "cannot be read" before it |

A photo field says "Drag and drop a file here" only where there is a mouse; a phone's browser says what the apps say ("Take a photo or
pick one from your phone"). The words and the button come from `photo_stash/_drop_message.html.twig` and `_drop_button.html.twig`, both kinds are
in the page and the styles show one (`PhotoFieldWordsTest`). `as_before: true` keeps the old words in the forms of an online event's organiser.

A question that belongs to one field ("Did you mean Ravensburger?") is plain words right under it, the answers underlined and 44 px
high (`.field-question`), no box. Hours, minutes and seconds have no number arrows and little room at the sides (`.time-input`):
three digits stay whole in the edit window too. There the day stands under the time at every width, on the page beside it (from 500 px).

Saved without a brand or a puzzle: the message stands under the field, the cursor is in it, and its list stays shut until a tap or a
key, so the message can be read.

How to add a new brand or puzzle stands at the foot of the open list (`.ts-list-help`); under the field the same words are only for
screen readers.

"* Please fill in" hides with CSS while no star is on the page (a known puzzle in Relax or Collection). "A photo of the finished puzzle
is enough too." shows only in Speed and Relax, because the server says so there (`PuzzleAddFormType::applyDynamicRules()`,
`PuzzleAddControllerTest`). "When to show this result" is a page where everything is needed: the same fields without stars
(`standalone` of `hidden_results/_add_form_field`). "Edit hidden result" is a short form of its own, not this one: only the time of a
finished result, or the pieces of an unfinished one, has a star.

## Values

Edge `$field-edge` (3.25:1 on white), corners 10px, 48px high, text 16px (smaller and an iPhone zooms in). You are in it: edge and an
inner line in `$field-ink`. Wrong: the same in `$field-error`, and the sentence with a warning sign. Locked: grey ground, soft
words. A dark page sets `--field-ink` and `--field-error` (`compete.scss`). `-sm` fields in filters and tables stay small.
