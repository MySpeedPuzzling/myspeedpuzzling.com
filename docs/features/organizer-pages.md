# Organiser pages - the shared look

Every page that sets up or runs an event or a league looks and works the same. The organiser is not technical and often
holds a phone: within three seconds they know what the page is for, what state it is in and what to do next.

Markup `templates/organizer/`, styles `assets/styles/_organizer.scss` (every class is `mng-`), a few small controllers.
The page is wrapped in `<div class="mng" data-controller="organizer-confirm organizer-landing">` with one
`organizer/_confirm_dialog.html.twig` at its end (leagues: `league_manage/_layout.html.twig`). The page to copy from:
`league_manage/weeks.html.twig`.

## Rules

1. **Read first, edit on demand.** A row says what is set; its fields stand behind "Edit". Never a row of open selects.
2. **One solid coral button on the page as it opens** - the next thing to do (leagues: today's night, else the oldest that
   waits for times or for publishing, `LeagueNightsNow::$main`). Others that wait: `btn-outline-primary`, white with a coral
   icon - without an icon it looks like `btn-outline-secondary` until the mouse is on it. Nothing to do there now: quiet text (`mng-quiet`). Everything else is
   `btn-outline-secondary`, quiet or in the ⋯ menu. (The Save of an opened panel is solid too.)
3. **The site's white card** (`.mng-card` takes `white-card`, the notice too): its shadow is its edge, no grey line, 1.5 rem
   apart, the head is white too, a thin line under it. Title and one line of help stand above the card. A card you choose (an option, the
   wizard's kinds and ways) keeps its `$gray-400` line.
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
12. **A card holds content, never only a button** (Jan, 2026-12-17). A button at the end of a form stands plain on the page, its
    right edge in line with the cards above. A bar has a ground of its own (white, border, shadow) only while it floats over the
    content: the save bar with something unsaved.

## Parts

| Part | Use it for |
|---|---|
| `_header.html.twig` (embed, block `actions`) | name, state pill, one line of facts, at most one button + ⋯ menu |
| `_tabs.html.twig` | the page's tabs in the site's one row (`templates/_tabs.html.twig`); `count` and `waiting` (a coral number) per tab |
| `_section_head.html.twig` (embed, block `actions`) | title + one line of help above a card |
| `mng-card`, `mng-card--list` | a card; `--list` when rows run from edge to edge |
| `mng-card-head`, `-title`, `-sub`, `-foot` | a card that has its own name, and "+ Add …" under its rows |
| `mng-list` > `mng-row` | a row: `mng-day` (`_day.html.twig`; `year` says the year of a day in another one), `mng-row-main` (title, pills, `mng-facts`), `mng-row-work` (state, then `mng-row-actions`; `--quiet` = nothing to do there now) |
| `mng-edit` + `_edit_summary.html.twig` | "Edit" of a row or card head (add `mng-row--editable` / `mng-card-head--editable`) |
| `_edit_row.html.twig` (embed, block `panel`) | one setting of a card: its name, the choice in words (`value`, `text`), "Edit"; `open` after a refusal, `locked` = no Edit and `text` says why. Page: `league_manage/settings.html.twig` |
| `mng-add` | "+ Add …" that opens its form where it stands |
| `mng-adds` | several ways to add, side by side above a list (add one, upload a list); an opened one takes the whole width |
| `_fold.html.twig` with `mng-card-fold mng-card-fold--list` in a `mng-list` (embed) | a row that is one line and opens whole: title, `note`, `count`, the block `state` for its labels (in `mng-state-column` they stand at the same place in every line). For lists to look things up in (teams, the season's weeks) |
| `_label.html.twig`, several of them in `mng-pills` | a state or a kind, one or two words: grey, coral only for what waits for the organiser (`docs/design-system/labels.md`). `mng-pill` is left on the pages of an online event and the Results desk |
| `_progress.html.twig` | "6 of 11 entered" with its bar |
| `_notice.html.twig` (embed, blocks `body`, `actions`) | one thing to know: `info`, `attention`, `success`, `error` |
| `_empty.html.twig` (embed, block `actions`) | nothing here yet: what will be here and the button that starts it |
| `_option.html.twig` in `mng-options` | a choice of a few as cards with a title and one line (`more` = its own fields) |
| `mng-ticks` > `mng-tick` | several of a few (divisions) |
| `_fold.html.twig` with `fold--ends-card` (embed) | "More options" as the last thing in a card, with the choice made now in `note`; open by itself when one of its fields was refused. `mng-more` with `mng-more-now` is left on the pages of online events, seating and displays |
| `_menu.html.twig` (embed, block `items`) | the ⋯ menu; `mng-menu--button` with a button of words. The look of the shared list (DESIGN.md "The List Rule"), what deletes after a line; beside its button on a phone too. It opens upwards where there is no room under it |
| `mng-pop` | a fact that opens over the page ("6 puzzles" with pictures) |
| `_save_bar.html.twig` | the bar of a long form: a plain button at its end until something differs (rule 12; also without JavaScript), then in view as a floating bar of the same height (on a phone the words stand above the buttons where a language does not fit beside them: 20 px more); on a phone its words are short - "Not saved", "Save"; `on_change` = it comes when a panel's own Save is not enough |
| `mng-field-country` | the width of a country select (30rem); the chosen value of every searchable select in `.mng` is plain text |
| `mng-from-md`, `mng-from-lg`, `mng-below-lg` | only on a wide / a small screen |
| `mng-fold` in a card's head | everything below the head folded to one line (what is done) |
| `small-table mng-table--season` or `mng-table--standing` in `mng-table-scroll` | the site's small table with numbers in columns from 992 px (`is-rank`, `is-name`, `is-week` with `data-label`, `is-total`), below it a name with its numbers in an even grid; rows after the tenth `is-more`, `organizer-switch#all` shows them. `mng-table` without `small-table` is left on the accuracy page of an online round |
| `mng-row--open` with `mng-row-link` and `mng-row-open` | a row that opens what it names and has a ⋯ menu: the whole row is the target, its "Manage" button stands only from 992 px (`mng-row-work--open` = nothing but that button there) |
| `_fold.html.twig` with `mng-card-fold` (its line as far in as the card's rows), `mng-card-fold--list` (rows to the edges) | what is over: the last line of a list, or a card of its own (`card: true`), opened on demand; a row of a list that opens (a week of a season, a team), with its labels in the block `state`. `mng-fold-card` is left on the results overview and an online season |
| `mng-switch-line` in a form `mng-switched` | a switch first; `mng-switched-on` shows while it is on, `mng-switched-off` while it is off (`is-open` = after a refusal, always). Registration |
| `mng-kind-cards` > `mng-kind-card` | kinds of something to add, each a link to its form (Page content) |
| `grey-tile` (shared) | one of several things in a form's card (a question, a photo, a sponsor, a link), its "Remove" last |
| `mng-share` | something to hand over: its picture (`mng-qr`), its address, the buttons (Referees) |
| `_state_notice.html.twig` (`head`, `kind`: series or organization) | rejected with the reason and what to do, a draft, waiting for approval |
| `_publish.html.twig`, `_unpublish.html.twig` (`head`, `return`) | publishing a draft (event, date, series, organization) and back, asked first with who sees it then - or why it cannot go back |
| `event_manage/_delete_form`, `series_manage/_delete_form`, `_delete_organization` (over `_delete.html.twig`) | deleting one of them: the same question with what goes, wherever it stands |
| `_save_bar.html.twig` with `cancel` | a long form that adds something: the button on the left with Cancel, the bar only on a phone and only unsaved |
| `mng-people` | the people of a team, above the field that adds one |
| `mng-links` | inside a panel: a few people or things, each with what can be done about it at the right |
| `mng-narrow` | a page of one form or one thing: no wider than 44 rem |
| `mng-row--link` with `mng-row-link` on its title's `<a>` | a row that is a link to a page of its own (Your leagues); the whole row is the target |
| `mng-row-tick` as the class of `form/_choice.html.twig` | a row whose name and facts tick it (nights to add, a roster's teams); its "Edit" or its selects stand beside the line |
| `organizer/_panel_end.html.twig` | the end of a panel's or an "Add …" form: `form/_end` with Save, Cancel, the arrows, "Remove" and where there is one a `second` answer ("Reveal now"). Another small form's button names it (`form`), the form itself stands after. Displays and the settings of online timing still have `mng-edit-actions` by hand |
| `mng-row-choices` | two or three short selects of a row, each a `.field` with `form/_label`; on a phone one line each |
| `mng-bulk` in a `mng-card-foot` | one change for the ticked rows (`mng-row-tick`); in sight at the bottom while one is ticked, `organizer-selected` on the form counts them |
| `mng-options--short` beside `mng-options` | option cards of a word or two side by side from sm ("Who plays") |
| `mng-sum` > `mng-sum-lines` | what will happen, line by line (`is-ok`, `is-warn`), beside the button that does it (a preview before an import) |
| `form/_end.html.twig` | the end of a page's one form, as on every page (`docs/design-system/forms.md`); a line about what comes next stands above it as `form/_help`. `mng-form-end` is left on the season of online evenings alone |
| `mng-choices` > `mng-choice` with `mng-toggle` | a choice switched in its row: the switch over its `<select>`, which stays the field (without JavaScript it is what one sees). `league_manage/puzzles.html.twig`, `league_puzzles_controller.js` |
| `mng-option--only` | an option that is the only one of its kind: its fields without a card and a radio |
| `mng-together` | the choices of a card in sentences, told new while they are changed (`league_manage/settings.html.twig`) |
| `mng-now` | one line on top: the next thing and how much waits, each a jump to its row |

```twig
<li class="mng-row mng-row--editable">
    <div class="mng-row-main"><div class="mng-row-title">{{ division.name }}</div></div>
    <details class="mng-edit" data-organizer-edit-form-panel>
        {{ include('organizer/_edit_summary.html.twig', {of: division.name}, with_context: false) }}
        <div class="mng-edit-panel">
            … fields …
            {{ include('organizer/_panel_end.html.twig', {move: true, remove: {…}}, with_context: false) }}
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
- **A field the browser refuses** (a wrong number in a closed panel or under "More options") opens the parts it stands in, and
  the browser says what is wrong beside it (`assets/invalid_field_opener.js`). A field hidden with CSS cannot be opened: it
  must have no rule the browser checks (`required`, `min`, `max`, `type="number"`).
- **A refused save** (422) sets `refused-value="true"`, renders what was typed, the panel it is about `open` with the error in
  it, and `landing` = that panel's id. What is not in the league yet wears "Not saved" and offers nothing to do. Cancel and
  Undo then load the saved page: the typed values came with it as its own.
  A form inside its panel, whose address only takes a save, names that page: `data-organizer-edit-form-page-value` ("Decide" of
  an entry on the Teams page).
- **Leaving** with something unsaved asks (`organizer_leave_guard.js`: links, Back, another form of the page, closing the
  tab) - never after a save, never when nothing changed. Back needs `back_question.js`, imported before Turbo. Turbo prevents
  every submit it sends itself: `defaultPrevented` read after it has run says nothing about a refusal. A guard whose question is
  answered "no" says so on the document (`organizer:stays`) and every form of the page is guarded again; so is every form after
  a save that failed. The real Turbo runs it in `tests/organizer-leave-guard-harness.mjs`.
  **The apps' own Back asks too** (2026-12-31; the arrow, the iPhone's swipe, Android's Back): it left at once, and what was typed was
  gone, while a link and the wizard's own Back asked. The guard sets `held` on the element every page of the apps has for its open
  windows ([native-chrome.md](mobile-apps/native-chrome.md) "Back over unsaved text"); several forms ask one question. A page or a form
  adds nothing. The pages of online events have no such element until March 2027 and stay as they are (docs/TODO.md).
- **After a save** the page lands on what changed (`organizer-landing`; the flash `ManageLeagueWeeksController::LANDING_FLASH`
  holds its id): opened, lit up for a moment (of a whole `mng-section` its card), focused - and the message says what happened ("Tue, 15 Dec is now in Week 4.",
  `LeagueWeeksChange`), which floats; one that must be read stands above the content and floats too when that is off the screen. Its `show` action does the same for a link to "#id".
- **A link to a row of another page** is "#id": `organizer-landing` opens the fold it stands in and lights it up.
- **A link that leads out of a panel and back** (create what is missing in a list): `organizer-edit-form#carry` on the link
  takes what was typed in the panel's fields with `data-organizer-edit-form-carry="name"` along in its `return` address; the
  page fills them in from the query. With nothing else unsaved nobody is asked.
- **Not a change**: fields inside `data-organizer-edit-form-ignore` (ticks that only select rows for a button) bring no bar and no
  question.
- **A button that acts on what is saved** (the ticket preview's "Add 6 teams") waits: `data-organizer-waits-for="<form id>"` disables it
  while the form holds something unsaved, `data-organizer-waits-hint="<form id>"` beside it says "Save your choices first".
- `organizer-edit-form:restored` is told after Cancel and Undo: fields put back fire no `change`, so what is drawn from them
  listens to it.
- `data-organizer-edit-form-order-value` names a new order in the bar once ("New order of the weeks") - one move shifts the
  neighbours too.
- **`organizer-filter`** on a list of more than eight: the shared search field (`filters/_search.html.twig`, target `input`, action `filter`) and the shared pills (`filter-pills`, target `chip`,
  action `choose`, `data-organizer-filter-tag`) over its items (target `item`, `data-organizer-filter-text` and `-tags`); `league_manage/teams.html.twig` uses it.
  A chip with an `id` can be linked to from another page ("…/teams#no-division") and, with `organizer-landing:shown->organizer-filter#choose`, from a link of the page.
- **`organizer-switch`**: one of several panels at a time (the table of a division); without JavaScript all stand below
  each other.
- (`organizer-form` is another, older controller: it shows a part of a form for another field's value - the wizards.)
- **`organizer-confirm`**: `data-mng-confirm` (the question), `-text` (what goes, what stays), `-yes` (the button's word,
  else the pressed one's) and `data-mng-confirm-danger` on a form or on the submit button that removes something;
  `-when` = a selector the form has to match at that moment (asks only for the choice that takes something away). Cancel has
  the focus. What must never go at one press without JavaScript (deleting a league) is a `<details>` with its form in it: its
  `<summary>` carries the attributes and `click->organizer-confirm#instead` - the question instead of the opened form.
  Events, editions, series and organizations: `organizer/_delete.html.twig`.
- A moment in a sentence (a puzzle's reveal) is `organizer_moment(moment, timezone, assumed)`: day, 24-hour time and zone as the
  round's head writes them. `zoned_datetime()` is for players' pages and e-mails.
- **A round of which only the day is known** (`competition_round.start_time_known = false`, its start is noon of the day) shows no
  time: `EventRound::$time` is null, `organizer_moment(…, timeKnown)` writes the day. In its form a time typed makes it known;
  another name, day or zone alone does not. Where the field holds day and time together, 12:00 stays "not known".
- **A round without a time limit** (a past or imported event, or a copy of one) may be saved without one; a new round, a round that has one
  and a round with online timing need it. Online timing cannot be turned on without it (`OnlineTimingAvailability::NoTimeLimit`).
- **`organizer-menu`**: closes ⋯ menus and `mng-pop` (tap outside, Escape) and keeps them inside the window: on the side with more room,
  scrolling on their own where they are longer than that.
- **A logo** (event, edition, series, organization - `_competition_logo_field.html.twig`) says under the field which files
  work ("JPG, PNG, GIF or WebP, up to 5 MB.", in the drop area under "Drag and drop" - read before choosing; left out
  while the field shows an error, which says the same) and refuses others in the same words; the rule, the help and the file
  picker's `accept` are one class, `Value\LogoUpload` (texts `logo_upload.*` in messages and validators).
- A form with removing submit buttons starts with a hidden plain submit - Enter in a field presses the first one.
- All inputs of a form saved whole stay in the page, closed panels included. Never build them in JavaScript.

## An event

Every page that sets up or runs one event (an edition too) extends `event_manage/_layout.html.twig`: crumbs, the event's head
(name, state by the clock, dates, place, series, organization, "View page"/"Preview page", Publish of a draft, the ⋯ menu)
and the tabs **Overview · Rounds · Participants · Results · Details · More**. The page gives `competition_id`, `page_title`
and `active` and fills the block `event_content`; the frame reads the rest itself (`event_head()`, one statement).

```twig
{% extends 'event_manage/_layout.html.twig' %}
{% set competition_id = competition.id %}
{% set active = 'rounds' %}                          {# the tab it belongs to; null = none #}
{% set page_title = round.name %}
{% set crumbs = [{label: 'competition.rounds'|trans, url: path('manage_competition_rounds', {competitionId: competition.id})}] %}
{% block event_content %} … {% endblock %}
```

- **Time zones of a list of rounds** (Overview, Rounds, Results, Online timing): said once above the list, the zone most rounds
  are in (`rounds_zone()`, `event_manage/_zone_help.html.twig`); only a round in another zone names its own.
- **A day outside the event** (a round moved or added): said under the field (`round-day-outside`) and once on Rounds and Overview
  (`event_manage/_rounds_outside.html.twig`). The event's days never move by themselves.
- **Waiting for approval is not private**: whoever has the link can open the event; approval adds it to our lists. Only a draft is
  hidden. The texts say exactly that.
- What a field asks for is said in plain words (`organizer_form.*` in the validators' catalogue), never in Symfony's.
- `landing` = the id a refused save lands at; `publish_next` = publishing is the page's one solid button.
- Tabs and actions show only to whoever may use them (`COMPETITION_EDIT`; series and organization their own right) - a
  referee gets the head alone. A draft organization is named to its team only.
- A valid `?return=` adds the "Back to …" link (`web-back`); without one the crumbs are the way back.
- **Every way that means "the event" goes to its Overview** (`manage_competition`) with the event's name; `edit_competition`
  only for what really is a field of the form.
- A rejected event: the notice has the solid button ("Change the details") and "Write to us"; no checklist. Deleting names what
  goes (`event_deletion()`, `_delete_text.html.twig`); publishing names rounds without a puzzle (`publish_missing`).
- **Overview** (`manage_competition`, `/en/manage-event/<id>`): the round to work on now (`LeagueNightsNow` over `EventRound`,
  the same rule as a league's nights - both are a `RoundToWorkOn`), the checklist "Get ready" (folded once the first round has
  begun), then how it is set up - an online event's without the Referees row while it has no referee, as on More
  (demo rehearsal, 2026-12-21). The wizard ends here.
- **The way to the league** (2026-12-30): an event whose rounds are in a league has "League table" as the last fact of its head,
  above every tab, to the section `#table-now` of the league's Overview; on the Overview two rows per league stand right after the
  rounds to work on (`event_manage/_leagues.html.twig`: the league, its table). Several leagues: "League tables" leads to those
  rows. The notice of an event per place has the button to the table itself, so its league gets no rows. `event_leagues()`
  (`GetLeaguesOfEvent`, one statement, not asked for an event without rounds) returns only leagues the viewer may open, by the
  right the league's page asks (`LEAGUE_MANAGE`): anybody else sees and learns nothing. Not on the pages of an online event nor
  a round's Results desk until March 2027. The league's own head has "The table now" the same way. `EventLeagueWaysTest`.
- **A fact of the head** may be a link with a small icon (`icon`, `link_attr`); `stays` keeps it on a phone on a `compact` page
  (the Results tab's league table).
- **The host's two cards** (2026-12-29, `OnlineEventHostCards` → `OnlineHostCards`, `event_manage/_online_host.html.twig`):
  an online event with a round that uses online timing has them under the tabs until it is over and nothing waits; every
  other event's Overview is as it was. No statement of their own: the page's rounds, the setup facts and `OnlineRoundTools`'
  one statement (only an online venue is read for the door's note).
  - **Control room:** the round to run big ("Today, 19:30"), its facts, the other rounds of that day as links to their control
    rooms. Which round: the one whose clock runs (its extra time too; of several the one started last - an open result of an
    earlier round never takes the card in the middle of an evening), else today's whose start is set (its countdown
    runs; of several the one that starts first), else today's first whose results are not all in, else today's that waits to be published, else the next
    to come, else the one that waits longest, else the last one played - one class, `OnlineRoundToRun`, which More and the
    event's ⋯ menu ask too, so "Control room" leads to the same round from everywhere. Those rounds have no button for the control room in their
    rows below (`on_cards` of `_round.html.twig`; the Rounds tab keeps it).
  - **Join link** (`online_rounds/_join_link.html.twig` + `OnlineJoinLinks`, a component of its own, also on Online timing): joined, address, Copy, Share, the QR code - in the page
    as an `<svg>`, open from 768 px and behind one tap on a phone - and ⋯ with the settings, New link and Turn off. Off = "Turn on".
  - **One solid button:** the control room's, also days before; an outline while the wizard goes on, on a draft before its day and
    while results wait to be published.
  - **What waits goes first** (`workFirst`): when results wait and no round of today is still to come or running, "To do now"
    stands above the cards. With nothing to do in the rows of today's rounds its title is "Today's rounds".
- **Rounds**: one row a round (`event_manage/_round.html.twig`) with the one thing to do there by phase; every other tool in
  its ⋯ menu (`official_results/_round_tool_links.html.twig`, `layout: 'menu'`). A past round nobody is in asks for nothing.
- **Details** (`edit_competition`, its old address): the event's form. **More**: registration, referees, names in results,
  page content, photos, the toolkit, divisions - each line with what is set now (`event_manage/_link_row.html.twig`). "Claim
  slips" stands beside "Name tags" while somebody on the list has no profile (`COMPETITION_TOOLKIT_MANAGE`, no online timing, not
  online), and as "Print claim slips" in the participants sheet's Tools menu. An online
  event's More starts with "On the day" (Control room and Join link where a round uses online timing, Online timing,
  Check-ins, Giveaways, Lounge moderation, Stage, the toolkit) and has no Referees row while it has no referee
  (2026-12-21). Control room = the round the Overview's card leads to, with its name and time; Join link = on or off and who
  joined, to the card on Online timing. The event's ⋯ menu (event page, events page) has "Control room" as well; it is
  fetched for one event when opened, so the lists pay nothing - and the rows of "Manage events", drawn with the page, do
  not have it.
- **A round's name** is `event_manage/_round_name.html.twig`: the dot of the event's page and dark words, as big as the row or
  heading around it (the public page's name is bigger). On the pages of online events and the Results desk the same file
  prints the small square they had, until March 2027. A page about one round starts with `event_manage/_round_head.html.twig`
  (`competition`, `round_id`, `current`: edit|puzzles|null): its day, name, facts, the way to its other pages and its ⋯ menu.
- `form_landing(form, {cardId: [fields]})` = the card a refused save lands at; `event_manage/_refused.html.twig` says it on top
  ("This is not saved yet" + "Show me"), on every form of an organiser but those with a single row of fields (the table
  plan's three numbers, the file of a league's players or of a ranking's results): those only carry
  `data-organizer-refused` on the `<form>`. Where that marker is, `organizer-landing` goes on to the first wrong field, which
  takes the focus (`assets/first_wrong_field.js`, the wizards use it too): the notice stays on the screen with it where both
  fit, a date gives the focus to its place and a picker's list stays closed, so nothing covers the message. The league pages
  with a list in one form (weeks, puzzles, divisions) land at the panel instead ("Behaviour" above).
- `mng-form-section`: one topic of a long form, its title beside the card from 992 px (`mng-form-card` = fields one under
  another, `mng-fields` = side by side); `_address_fold.html.twig` = its last card, the page's address and the short name (`_fold.html.twig` as a card, `mng-form-fold`; what is set
  now stands in the line while it is closed); a fold with fields opens by itself when one of them was refused, also when the page lands
  at another card; it has no button of its own, the form's Save is the only one; `mng-danger-card` = what
  deletes the thing, last, `mng-form-aside` keeps it under the cards.
- The forms of an event, a series, an organization and a round have the shared fields (`docs/design-system/forms.md`): an event's place
  and days have a star, an online event's days are "optional" (`competition-form` turns the class `required` of their names). What is a
  fact there ("The time limit isn't known", a round's day, a start outside the event's days, "The end date moved with it") is a line with an icon, `organizer/_form_fact.html.twig`, never the small grey help. The question
  before an earlier reveal is the shared notice, its tick and `confirm_reveal_hash` inside.

## A series, an organization, Manage events

- **A series** extends `series_manage/_layout.html.twig` (`series_id`, `active`: dates|page|details|null, `page_title`, the block
  `event_content`): head, Publish, ⋯ menu and the tabs **Dates · Page content · Details** (`series_head()`). One of its dates is an
  event and has the event's frame. A page that serves both (page content) picks the layout by its owner. `sub_page` = the last crumb
  of a page under a tab.
- **Dates** (`manage_competition_series`): what is coming first, "Add the next dates", past ones folded when there are more
  than five; a round in a row leads to its form and back. A series with one league that has weeks shows its two rows above "More" and
  "League table" in its head on every tab (`series_leagues()`); with several the row "Leagues" says how many. An online series is as it was until March 2027.
- **An organization** has one page, its form (`edit_organization`); deleting is offered only while it is empty.
- **Online check-in on the organisation page** (2026-12-23): once the organisation's online venue is turned on
  (`online_venue` exists, open or closed alike - the public page never tells which), its header has one more action
  button "Online check-in" (`organization_page.header.online_check_in`, `bi-door-open`, `data-org-online-check-in`) after
  Share, to the lasting address `/play/{slug}` (`online_venue_link`, `rel="nofollow"`, no `target` - the apps open it in
  the app). The slug rides on `GetOrganization::bySlug()`'s statement (`OrganizationDetail::$onlineVenueSlug`, no extra
  statement); the passcode is never read for the page, for its team neither. The "Your event is live" pill stays the
  way in for people going on the day. Test: `OrganizationOnlineCheckInLinkTest`.
- **Manage events** (`organized_events`): a card for each organization, then one for the rest. In a card: what is on now, what
  was rejected, then by day (a draft says so with its pill), then what is over, folded. The ⋯ menu is the events page's
  (`events/_manage_items.html.twig`): same icons, words and questions as in the event's own head. What deleting takes with it
  is read for all rows in one statement (`GetEventDeletionFacts::ofEvents()`). An event that has begun says "Next: Tue, 22 Dec"
  between its days (`OrganizerBadge::UnderWay`), not "Upcoming". Above it all "You referee"
  (`competitions-management/live-results.md`).
- **Pages that move things** (`templates/restructure/`): the choice, "What happens" (`_facts.html.twig`), the button.

## The toolkit

- **Competition toolkit** (`competition_toolkit`, `templates/competition_toolkit/hub.html.twig`): a list of tools in three groups
  (people · screens and rankings · rounds and helpers). Each tool is a `_tool.html.twig` row: icon, name, one line what it is for,
  its state now ("Off", "On - One code per table", "None yet", a number). A setting opens on its own under its row (one at a time,
  `<details name>`) with **its own form and one Save** (`organizer/_panel_end.html.twig`); a tool with a page of its own is a link. A refused
  save answers 422 with its tool open, a saved one lands at it.
- What a switch needs is asked only when it is on (CSS `:has()`), never removed from the form: what an open older page posts is the
  same. Something new (a display, a standing) opens from a button.
- A switch that does nothing without another one turns that one on visibly (`needed_switch_controller.js`: time proposals and
  live results switch the public competitor pages on, pages off switches both off); a post without it (no script, an old page)
  is refused at the field (`Assert\Expression` in `CompetitorPageSettingsFormData`), never saved as nothing.
- Saving one tool while another has unsaved changes names it: `organizer-edit-form`'s `other` value is the question when the
  form submitted is another `organizer-edit-form` ("“Competitor pages & QR codes” has changes that are not saved. Save this and
  lose them?"); a delete or a link keeps the usual leave question.
- Page names (since 2026-12): "Screens & stream" (displays and overlays), "Who advances" (advancement steps) - texts only, routes
  and keys keep `display`/`advancement_step`. A single one stays "a step".
- A phone shows one line back to the page before ("‹ Standings") instead of the trail: `short_crumbs` of
  `event_manage/_layout.html.twig` (the breadcrumb's `compact`).
- **Displays** stand in the toolkit and on their own page from the same parts (`_displays_table`, `_display_add_form`): a row has
  its two buttons, the rest is in ⋯ (on a phone beside the name). With displays there, Live control comes first, then New display;
  "For commentators" (analytics studio) is folded at the end. A display's settings: name and language, then the round it shows as
  two option cards (the rounds of one hall as ticks inside "The current round", the one round inside "One round").
- **Live control** (`competition_display_control`, hall tool, `compact`): "On the screens now" first - the message and the spotlight,
  each with a one-tap "Take off" (outline, no question) - then a new message ("Show" is solid only while something is typed; the
  last messages as chips), then "Who goes into the spotlight": the last finishers as 44 px chips with the table beside the name
  that keep their places when somebody new finishes (`steadyFinishers()` in `assets/displays/control_picker.js`; untouched for 3 s
  after a tap), everybody else only by the search (table number, name, a member). The picker is shared with the Round Stopwatch's
  card. Without displays the page is its empty state. Today's waiting round on the Overview links to it ("Message on the screens").
- **Display editor**: a head of one line (back, name, "Not saved", undo/redo, snap, Settings, Open display, Save - solid only with
  something to save, `.is-dirty`), "Preview as…" folded above the canvas, panels 200/240 px beside it from 1200 px and two folds
  under it below; a phone shows the preview with one sentence about the computer, Settings and Open display. The script is untouched.
- **Divisions**: ONE form, as the league's Divisions - each division a row (name, short label, "2 rounds use it") opening for
  changing, moving, removing (an empty name removes; entries that lose it are asked about by the answer); "Add a division" shows one
  line, the next appears once it is typed (CSS `:placeholder-shown`); each round its divisions as ticks in a line.
- **Who advances**: the path as a drawing per category (`_advancement_drawing.html.twig`, not the public bracket's partial): stages,
  between two stages once "8 go on" ("At least 8 go on" when the best of each country come on top), each round a box (name with
  state, when - today in red - "4 come here" when it is known before the results, then "Results 12 / 12 · qualified 4") leading
  to its Results desk; side by side from 992 px for up to three stages, else one column with a round a line. Then the steps as rows with
  their sentence and ⋯ (Change, Delete with a question). The step form reads as one sentence: 1 from which rounds · 2 how many ·
  3 where to, then how they are spread (the map inside "By the round they come from", asked only while that is chosen and only for the
  ticked rounds, CSS), the country rule and the name folded.
- **Standings** (`competition_standings_manage`): a card for each with its state, Publish (solid only on the first one that has
  results to show) or its public page, ⋯ for changing, taking it off and deleting. The table shows five places (ten when it is the
  only one) until "Show all"; without JavaScript it shows everybody. Below 992 px a row is a person, the total beside the name and
  only the rounds that have something to say (`.mng-table--standing`): the name gets the line the total in the corner leaves, the
  breakdown ("01:22:51 + 00:00:10 penalty · 2 pieces missing") under it, each challenge on its own line. A long season keeps place
  and name sticky with a shadow at the total (`is-wide`, from 992 px); the scroll box is a named region you can scroll by keys.
  A standing by stages has its own organiser table (`_stages_preview.html.twig`: heading rows per stage, place - name - result on
  a phone); the public one (`standing/_stages_table.html.twig`) is the public page's alone. What people see is said once when it
  differs: "People see 1 of the 2 rounds with results. Results not published: Group B" with the round's Results desk linked
  (`_standing_seen.html.twig`).
- **A standing's form**: what it ranks · how it is counted · the rare rules folded with what they say now. Only the rounds of the
  chosen category show, but one already ticked stays in sight with its category, so a refusal explains itself.
- Styles of these pages: `assets/styles/_organizer-toolkit.scss`.

## The event day

- `compact` (a variable of `event_manage/_layout.html.twig`) for a tool used in the hall: on a phone the event's head is its
  name and the tabs, so the tool starts on the first screen.
- A page of one round starts with `event_manage/_round_head.html.twig`, `current` = the page; embed it to fill `ways` (the Results
  desk's round switch). A select with `data-round-switch` there is the heading on a phone: the round's whole name in its colour,
  wrapped, the select over it unseen. `switch` = a route with `roundId`: "Also today:" with the same page of the day's other rounds (two
  divisions play at once). The rounds come from `event_rounds(competition_id)`.
- **Stopwatch** (`manage_round_stopwatch.html.twig`, `.round-clock-*`): state and time, then one solid button - "Start", and from
  then on "Enter times" until nobody is missing. Stop stands apart and asks; it says how many have no time yet. Reset is in ⋯.
  Started here, the page stays (`stay=1`); the projector page's own start stays on the projector page.
- **Check-in** (`.checkin-*`): how many are here, the search, "Not here yet", a ring per person that fills once they are here,
  Undo beside it. The search finds a person by the name of their pair or team too (`GetParticipantTeamNames`). "Not paid" is said only where the event has an entry fee.
- **Printed pages** (name tags, seating lists, table plan, the competitor tags) have no site frame: their bar is
  `organizer/_print_bar_style.html.twig` (`.print-bar`, `.print-help`), never printed.
- Results and Results desk: `competitions-management/results-desk.md`.

## The online pages

Online timing, Online timing settings, the control room, the review and Timing accuracy (`templates/online_rounds/`, styles
`online_rounds.scss`) stand in the event's frame with the tab More: the event is the h1, the page's name its second line, the
crumbs lead up to the event's Online timing, "Back to …" shows only with `?return`. The studio keeps its own head (h1
"Public broadcast", its tab's name since 2026-12-22 - "Studio" before) - the venue design (`docs/features/online-competitions/venue.md`) will build that page again.

- **Online timing** (`links.html.twig`): the rounds first (`_timing_round.html.twig`), each with the one thing to do now by
  its phase (`OnlineRoundPhase`): Set up, Start timer, Control room, Review, Results. `OnlineTimingRounds` gives the solid
  button to one row of the page: a round whose clock counts or runs, else the next to start, else the oldest with something
  to confirm, and without online timing the next round that could still use it, today's included (rounds starting
  together share it). With nobody going, getting people in is the solid button and the start an outline. People not
  entered in the next round, nobody in a round of today (every one, not only the next), and on the day people without a
  link are a line of the row. "Start timer" opens the control room (`OnlineRoundStartPage`). Then the event's join link, the Overview's card (its
  "Online timing settings" in ⋯ leads where the old row's "Edit" did), and
  Personal links: a row per person with Copy, the rest in ⋯. The page says who sends them: the organiser. We send a link
  only to somebody who joined through the join link and left an e-mail address; whoever joined by "I'm going" finds it on the
  event's page; somebody claimed from the organiser's list does not until they have opened it once (`GetEventAttendance`).
- **Online timing settings** (`settings.html.twig`): off = what it does and "Use our timer". On = a line per setting with
  what is chosen (`_settings_form.html.twig`, one form, `organizer-edit-form`); the camera's lines show only with the
  camera, and choosing a way of taking part suggests its way of recording results (`online_round_settings_controller.js`;
  Cancel takes both back). A locked line says so and opens nothing; a change from a page opened before the start is refused
  as a whole, with the reason above the lines - the page then shows what is stored, the suggested way of recording
  included, so the next save stores nothing nobody chose. The join link is the event's: on or off, the link, its QR code, and whether
  this round is offered on it (a form of its own); once joining has closed the line says so. A round that is over asks for
  nobody. A save lands on the line it changed.
- **Online timing for all dates** (`season.html.twig`, in the **series'** frame, its tab Dates): the settings once and the
  coming dates with a tick per round; reached from the series' ⋯ menu, the end of its Dates page and the Online timing page
  of each of its events (venue-parts.md "As built: season").
- **Timing accuracy** (`accuracy.html.twig`): the typical correction and the spread in one sentence, how to read it folded,
  then everybody (`mng-table online-accuracy-table`: below 992 px a row per person, each value under its name, the
  official result first).
- **Control room** (`control.html.twig`, short head on a phone): the round's head with ⋯ (Online timing settings, Round
  Stopwatch - Reset lives there -, Displays, Analytics studio, Accuracy, the studio with video; `data-online-control-tools`
  wraps it). The clock's bar - its state as a word, the time, "Ready: 22 of 24" before the start / "Finished: 9 of 24"
  from it, "Offline: 2" (still to come and gone - not who finished or never opened the page, none once ended; the "Offline"
  filter lists exactly these, `offlineToCome()`), "Updated … ago" - stays at the top while the list scrolls (sticky, thinner then; the same elements).
  Under it the one thing to do now: before the start **Start in 10 s** (solid coral) and "Start at" (outline), counting down
  **Cancel the start** (large, solid dark, no question) with "Starts at 12:11:44 (Central European Time)" in the head's
  time format and zone name and "146 of 150 phones reporting back have the start" and who not yet, while it runs
  "Review · 4" (outline; finished and not confirmed) and "End now" apart (red outline, asks in the page), once ended
  **Publish results** (solid, to the Results desk; "Results desk" once published) with Review an outline while no finish
  waits for a review, else **Review · N** (solid) - `endedLeadsTo()`; with live video the way to
  the Stage ("Go live") is an outline always (venue-parts.md §3 "As built: one live sign"). "Reveal <puzzle> at GO" is the
  start row's first part, directly left of Start in 10 s (amber "Test run" while unticked; away while a start is
  scheduled, back unticked and usable after a cancel). Quiet ways under it: Messages (jumps to the box,
  which stands below the people), Stopwatch screen, Personal links
  (the links section of Online timing), "Message on the screens" (the toolkit's Live control, as before), and **Stage**
  (`online_stage` of the round's day, a new tab - the same hosts as the control room, with or without video). The ⋯ item to the
  same page with video is called "Stage" too (was "Studio"). Without live video a row per person (`assets/online/control_rows.js`): name, one word of
  state, a time; the chips on a tap; who needs help first and the most urgent first among them (offline, late, camera off
  ... then "Not started - time runs", then never opened - `urgencyOf()`), the finished folded behind one line ("Finished or sent their
  pieces: 9") in the whole list; nothing moves while a row is open or 3 s after a touch. With live video the console keeps
  its cards and its own order. **The organiser's own lost connection** never turns everybody "Offline": while no answer
  came for 10 s (`freshness()` in `control_rows.js`) the people are drawn as the last answer saw them (no row turns
  Offline, nothing re-sorts), "Offline: ?" is grey, the clock greys and the line beside the state turns into an amber
  warning "Not updated for 45 s - check your connection". "End now" has a line of its own on a phone. Drawing only: the
  requests, polls and state are what they were.
- **Review** (`review.html.twig`): the round's head with Control room (outline) and ⋯ (Results desk, Accuracy). A line of
  what is left ("To check: 1 · to confirm: 8"); whoever has something to check (a flag, a late result) comes first, then
  the others still to confirm ("Needs a look", "Unfinished"), then the rest - after `reviewOrder()` (`checkFirst()` in
  `review_logic.js`). It opens on the "Needs a look" filter while there is any (`initialFilter()`; back to everybody once
  none is left, unless the reviewer picked a filter). "3 of 12" with Previous / Next over the person. The solid confirm is
  the one that fits the person (`mainConfirmation()`: pieces when time was up, else the finish), coral - the only coral
  on the screen; the other a neutral outline (red is only for End now and Off air); the chosen tap a pressed choice in
  dark.
  Below 992 px one person per screen: the list lies over the page, opened from "To look at: 12", closed by a name; the
  finish's Confirm is one whole bar fixed at the bottom (the chosen time and Confirm in one line; the page ends with room
  for it). The filter rows scroll sideways in one line, never a lone chip below. Everything confirmed: **Results desk** is the one solid button. The keys are one quiet line at
  992 px and up with a mouse, gone on touch (kept in the page). No frames: one line, not a black box.
- **Studio** (`studio.html.twig`): only classes and places - **Go on air** solid coral, "Off air" red outline at the end of
  the row.
- **Round Stopwatch** of a round with online timing: "146 of 150 ready" and "Who is missing?" before the start, asked
  every 10 s while the page is shown. The line keeps its height and always says something (it is being checked, it cannot be
  seen right now - never an old number), so "Start in 10 s" below it never moves. Nobody in the round: said from the first
  paint, with the way to the participants sheet; starting stays possible.

## Wizards

The event wizard and the league wizard are one wizard to the organiser: one frame, `event_wizard/_page.html.twig` (both
`_layout.html.twig`s extend it), styles `assets/styles/_organizer-wizard.scss` (`wz-`) on top of the parts above.

| Part | Use it for |
|---|---|
| `_steps.html.twig` | the steps in the shared look (`docs/design-system/progress.md` "Steps"): a column from 992 px, below it the row of circles with "Step 2 of 6". A step that can be opened is a link in the column; the circles are not links, a tap beside a field would throw away what was typed |
| `wz-main--form` (block `wizard_main_class`) | the steps that add a past event (`past_event`, `past_puzzles`, `link_results`, `past_done`) and Basics, Puzzle & format, Structure (beside `wz-main--column`, for its tables), Puzzles, Extras and Review of an event, Basics, Dates and rounds (beside `wz-main--column`, for its list) and Review of a series, "Add the next dates": as wide as every form (39rem), the shared fields (`form/_section.html.twig`, a star instead of "* Required", `docs/design-system/forms.md`), lists from edge to edge on a phone, one thing without a box; a round on Puzzles is a card on a phone too (`wz-round`: it repeats and holds several puzzles). What Review sums up keeps its cards with a grey head |
| `wz-main--column` (the same block, the default of `_layout.html.twig` and of `_series_page_layout.html.twig`) | the same 39rem, so Back and Continue stay at their place from step to step. A table alone may be wider (`table-wider-than-column`): the rounds, the stages (`wz-q--table`) and the challenges of Structure from 1200 px, the series' list of dates from 992 px. The league wizard and the online evening keep their width |
| `wz-main--lists` (the same block) | "What do you want to add?" and "All set": their lists run from edge to edge on a phone. The kinds, the online evenings and the own series are cards; what was left half way and the events to copy are lists with lines. The rest of the unfinished ones waits behind `_show_rest.html.twig`, the other series with their search (`filters/_search.html.twig`) in a fold. On "All set" the event has no box, what is missing is the list |
| `wz-q` (the league wizard, the online evening; `wz-q-head` > `wz-q-title`, `wz-q-help`; `wz-q-body`) | one question group per card; `wz-q--wide` = its choices need the whole width |
| `_choices.html.twig` | a radio field as option cards (names, ids and values stay the form's); two stand side by side, three and more one under another by itself; `wz-choices--wide` for two with long texts, `wz-choices--short` for three of a word each in one line from md. With `icons` the icon stands beside the title, the text starts at the card's edge and a tick in the corner stands for the circle (the radio lies over the card unseen); an answer without an icon keeps its circle |
| marks in a table or in lines | none (`field_marks: false` on the form): a line that is used is filled in whole. Where a step has needed and optional fields they say so (Puzzle & format; "Rounds on each date": a star at the start, "optional" at the team size, "* Please fill in" above the rounds) |
| `wz-part` + `data-organizer-form-target="part"` | a field that belongs to one answer only |
| `_fold.html.twig` + `wizard-fold` | what is rarely needed, the choice made now in words: `card` + `wz-more-details` = one more group of fields that opens (Basics, Structure), `wide` = a line in a card (a standing's rules, a puzzle's label), `more` = "Edit" after the words (`_secret.html.twig`). On Extras, `wide` = "More options" of an online event |
| `_extra.html.twig` | one extra: its switch (`checkbox-switch`), its fields in `.field-inside` while it is on |
| `_way.html.twig` | a card that leads straight on: the whole card is a link, icon beside the title, sentence and example from the card's edge, a quiet arrow at the title's line. Its name for a screen reader is the title, the rest its description. For a page that only asks which way to go; an answer that is saved stays a choice (`_choices.html.twig`) |
| `_bar.html.twig` | Back at the left, the one coral button at the right (`quiet` = a white one while another answer on the page leads on: "Is it one of these?"); stays at the bottom edge (in the apps above the tab bar). A card holds content, never only buttons: the bar has its white ground, border and shadow only while it floats over the content and is plain at its place at the end of the step, with the same height and place (`wizard_bar_controller.js`; without JavaScript it keeps the ground). `entry` = Back of a first step leads to "What do you want to add?" at the same place: a browser goes back to it (`page-back`), the apps close the step's screen (same address as the one under it). `review` = Review's address: opened by Review's "Edit" the button says "Save and back to review" |
| `_finish_later.html.twig` | what is kept and the way out; not before there is a draft |
| `_review…`, `wz-facts--edit` | the last step: every answer with its "Edit" |
| `_publish.html.twig` | the bar of the last step: what publishing does in one line above Publish and Keep as draft |
| `done.html.twig` | "All set": who sees it now, then at most two things that are missing (`WizardNextThing`) |

- **No cards inside cards:** choices inside a question card are flat (a border only). Only where the choices are the page
  itself ("What do you want to add?", the ways to bring teams) does each carry the card's shadow.
- A required answer is marked "* Required" at its label (with the shared fields: a star) and refused in our words at the field (`novalidate` on the form),
  all missing ones at once. A step left out on the way says "later" and has no tick.
- `wizard-step` on a step's `<form>`: a refused answer is scrolled to, its field focused, the fold around it opened; leaving
  with changed answers asks first (the same guard as everywhere). A refusal stands at the field and keeps what was typed;
  `data-wizard-step-refused-value` also tells `assets/unsaved_typing.js` that nothing is saved yet, when no field is marked.
- Back of a step is a link and no `web-back`: in the apps it goes to the step before, not to the page before.
- Fields stand in the order of the guides the organisers get by e-mail: league, "Where and when": sides, places, country,
  first week, weeks, weeks without puzzling, awards night and its date, time limit, groups. Never move or rename one.

## Left for the next package

- The studio ("Public broadcast") still has its own head until the venue design builds it again.
- The control room's counts as filters with a search (P2) - the filter row is still the four buttons.
