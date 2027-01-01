# Filters above a list: each one a pill

Jan's pick of 2026-12-23. The same row on every page: the search first, on its own (`filters/_search.html.twig`), then the filters,
each a pill (`filters/_bar.html.twig`, `_pill.html.twig`, `Value\FilterPill`, `assets/styles/_filters.scss`). The sort is no filter
and stands apart. Pages move to it one by one; first the participants of an event, then the puzzle database, the marketplace
and "What should I solve next?" (2026-12-24), then the leaderboards and a puzzle's times, the library's lists, a
profile's results, a player's statistics, the insights and the comparison, last All puzzlers, the puzzles needing improvement
and My data.

## The rule

- A filter that is on is pale coral with its icon solid and a ×, and stands before the others. The word stays the same.
- A yes/no filter is the whole pill: one button with `aria-pressed`, the × is only drawn. Where the filters are the page's address it is a link with `aria-current="true"` while on - no `role="button"`, a link does not react to the space bar. Never a button in a button. Up to four yes/no filters and nothing else need no "Filters" pill: they are all in sight (a country's puzzlers).
- A phone shows one line that slides sideways, and the edge that hides more pills fades (`switches-and-tabs.md`); a computer wraps it. 36 px high, 44 px to the finger; in the Android app
  8 px corners and 48 px.
- A filter with a choice in it (`FilterPill::opens()`) is a button while nothing is chosen. Chosen
  (`FilterPill::chosen()`) it is two buttons side by side in one frame: the words open it again, the × takes the choice away.
- **One of a few that is always chosen and always in sight** is the same pill, pale coral with `aria-current` or `aria-pressed`, without
  a × because there is nothing to take away, and with the coral line of 2 px because no × or solid icon says it: the countries of the events page, the years of an archive, the piece counts of Records,
  what a page of achievements shows. The row is `_one_of_few.html.twig`: it wraps, or slides on a phone (`slides`). How many there
  are stands small behind the words (`.filter-pill-n`), and so it does on a yes/no pill of a player's lists while it is off
  (`FilterPill::$count`): how many puzzles it would leave. A long value of a player's own wraps inside its pill. Never a dark chip.
- **A setting that opens a list** ("Estimates for: You" on the lists, "Who's solving? You" in "What should I solve next?") is the
  plain pill with an arrow (`_setting.html.twig`), never coral: it always has a value and takes nothing out of the list. In a `.filter-pills` of its own.
  Where the list has a count it stands beside it (`setting` of `_row_end`, the marketplace), so the first row of the list starts higher;
  no room for it whole (a very small phone, a long name, "Clear all") and it has its own line under the count.
- **A few pills only** (what an organization has lent out), **or a list beside a side column** (the comparison, where the pills stood one
  under another on an iPad lying down): `filter-place--short` on `_place`. On a computer the count and the order stand at the end of the
  first line, after the search or the period, the pills under both over the whole width; on a phone nothing changes. `--short-lg` does it
  from 992 to 1279 px only: the comparison of somebody who is no member, whose two pills have room for one line from 1280 px on while nothing is chosen.
- "Filters" counts what is on. The search text is 16 px, or an iPhone zooms in.
- One filter alone that opens its part (the country above an achievement's holders) stands without "Filters" (`only_pills`).
- **The one pill with a field in it:** any other number of pieces, at the end of Records' piece counts (`.records-chip-form`). It is
  typed there and sent with its arrow or Enter; it is right as it is, no other row gets one.
- A row slid to the side goes back to its start when something is chosen, so the chosen pill is in sight
  (`filter_sheet_controller.js`; a row without a sheet: `filter_row_controller.js`).
- No loading sign in the row: a pill shows its new state, the list below says that it is loading.

## The parts

Nothing of a row or a sheet is written by hand on a page. Each part is a file in `templates/filters/` that says its inputs at its top;
the page renders them with `include()` and hands them on (`FilterPartsGuardTest` holds the few places that still have markup of their own).

| Part | File |
|---|---|
| The place: search, row, sheet in their order, the script | `_place` |
| The search | `_search` |
| The pills, each pill | `_bar`, `_pill` |
| The count, the phone's "Clear all" and the order | `_row_end`, `_clear`, `_sort` |
| The sheet and one filter in it | `_sheet`, `_part` |
| Choices, several of many, a switch that opens a field | `_choices`, `_many_choices`, `_switch_with_field` |
| Pieces, difficulty, the owner's own fields | `_pieces`, `_difficulty`, `_own_fields` |
| A list to pick from, one number to another, one day to another | `_select`, `_range`, `_dates` |
| A line under a field | `_hint` |
| A period or a jump to a month, before the pills | `_period` |
| A few choices always in sight (years, countries, piece counts), one of them | `_one_of_few`, `_row_pill` |
| A setting that opens a list | `_setting` |
| A list filtered in the browser, all of it | `_list`, `_list_nothing_found` |
| "Remember my filters", whether the list waits, the shapes before its rows | `_remember`, `_remembered_opens`, `_remembered_rows` |

## "Filters": every filter once

`filters/_sheet.html.twig` holds every filter of the list as a part (`_part.html.twig`), so a Live model is bound once.
"Filters" opens all of them, a pill only its own part. `filter_sheet_controller.js` drives both; the row and the sheet stand
together in one place (`_place.html.twig`, `data-controller="filter-sheet"`).

- **A phone, and the apps at every width:** a sheet from the bottom, at most 640 px wide and then in the middle, "Clear all" and "Show 25 puzzles" at its foot (with
  large letters one above the other where both do not fit, "Show" first). ×, Escape,
  the page behind it, a pull down and Android's Back close it. No keyboard comes up by itself.
- **A computer (from 992 px):** a small panel under the pill. The panel hangs under its pill, so the pills keep their
  places while it is open; what was chosen moves to the front once it is closed. The cursor stands in the field of a single opened filter. Escape or a click beside it closes it. So does a click on
  another pill, a × or "Clear all"; a pill with choices of its own moves it there. Escape closes an open list of names first. A panel that would end
  below the screen moves the page up. With more filters than fit, the lower edge goes
  through one of them and fades (`letTheNextPeek()`).
- **To the finger every choice, switch and tick in the sheet is 44 px high**, 48 px in the Android app. A choice stays 36 px to the eye
  and reaches over the gap between two lines, so on Android the lines stand 12 px apart instead of 8. A switch or a tick that
  opens a field has a line of that height of its own: reaching out would take it from the choices above and the field below.
- A short filter lies open, a long one (`line: true`) is a line with what is chosen; a tap opens its field under it.
  Where both do not fit, the name takes a second line before what is chosen ends in "…", never a third. With large letters what is chosen,
  or the tag "Members", stands whole under the line's name, and the arrow stays at the right end.
- A number or one word in a field of its own width: `filter-short-field` with `--short: 6rem`, never `max-width` in the markup. In the apps the
  words grow and a `rem` does not, so the field grows by `--letters`. In one line with words it stands in `filter-short-row` (`--two` for from
  and to): with large letters the words go above and below it. A `<select>` is never narrower than `--short` and as wide as its longest
  choice: "es menor de" and "est supérieur à" need more than "is under".
- One of a few choices (`_choices.html.twig`) lies open like the numbers of pieces; "Any" takes it away. Where
  one always holds (the comparison's "Puzzles to show"), there is no "Any" and the usual one has the empty value.
- A yes/no filter is a line with a switch (`switch: {id, model, on}`, in a form
  `{id, name, on}`), the same one that is a whole pill in the row.
- **A switch that opens a field** ("Custom range" and its from - to, "I have" and its minutes): `_switch_with_field.html.twig`, for a
  filter that needs more than one tap. While it is off its fields are hidden and disabled, so nothing of them is sent. Where one of a
  few choices needs a field (slower or faster than predicted, and by how many minutes), the choices open it (`opens_field`), "Any"
  closes it.
- A choice of difficulty has its small icon before the words (`levels`).
- **Filters that are the page's address without a Live component** ("What should I solve next?"): the sheet is a GET form
  (`form`), its button sends it and stays in sight in the panel on a computer too, because nothing counts before that. A chosen
  pill's × (`FilterPill::chosen(removeUrl:)`) and "Clear all" (`clear_url`) are links with `rel="nofollow"`,
  and so is a whole yes/no pill (`FilterPill::link()`). On a board (Records, Level) one tap is enough: `at_once` sends a choice
  made under one pill, only the sheet with all of them has "Show". Own dates always wait (`data-filter-waits`). In the apps all of them
  replace the screen, so Back leaves the list.
- **A search that is the page's address** (My data) stands in a GET form of its own before the row, with the filters as hidden
  fields. The × sends it once something was searched for.
- **The rows of an import** ("What will be added", "What this import added", `data_import/_list_filters.html.twig`) are both: the search is a
  form of its own, what a row makes are pills of the always-one kind, the file's sheets are a filter that a tap sends.
- A choice can say how many it has (`counts`) and several can be chosen (`multiple`, `_choices.html.twig`). The owner's own fields
  are `_own_fields.html.twig` (`form: true` where the sheet is a form).
- Several of many (brands): `_many_choices.html.twig`. Up to 20 lie open, of more the first 12 and the chosen ones, the rest behind
  "Show 9 more brands".
- **The period of a page of numbers (Insights, the comparison) is no filter:** a select (`_period.html.twig`) before the pills. Its own days
  stand right under it on a phone, before the pills, and under the row on a computer. "Clear all" leaves it.
- The same select jumps to a month in a long list (a series with many dates): no filter either, it takes nothing away.
- From one day to another is always `filters/_dates.html.twig`: each day under its small word, side by side where both fit (the panel of a computer is wider for them), our
  calendar icon while the field is empty. In a form with `name_from` / `name_to`.
- A part whose choices cost a question to the server ("My fields" on a profile) holds a button with `data-filter-loads`; the
  script presses it when the part opens.
- A chosen country has its flag instead of the icon (`FilterPill::chosen(flag:)`).
- A filter for members (`locked: true`) is a line with the small padlock that opens the members-only window. Its options and
  values are not in the page.
- "Clear all" empties the filters, never the typed search and never the sort. On a phone it stands beside the count, on a
  computer at the end of the row. While nothing is found it stands only in the empty place (`_nothing_found.html.twig`), so
  there are never two in view.
- "Clear all" in an empty place goes away with it: the focus then stands on the first link or button of the list that came back,
  nothing scrolls (`data-clears-filters`, `assets/cleared_filters.js`).

The count of the list and its sort (`_sort.html.twig`) share the line under the row. A line of the sort can be `locked` (for
members) or stand under a line (`line_above`). The sort's button shows the order's name
at every width and says "Sort by: ..." to a screen reader. Where it does not fit beside the count and "Clear all" (German at 320 px) it
stands under them, at the right: a name that only a wide screen shows is lost for everybody else. The search can have the barcode scanner (`scanner`).

## The search goes to the top on a phone

Jan's pick of 2026-12-25, for everybody since 2026-12-27 (`assets/search_to_top.js`, called by `search_to_top_controller.js`,
which `filters/_search.html.twig` brings along). A tap into the search moves the page once,
at once, so that the field stands 8 px under what is fixed at the top: the head, a compact bar, sticky tabs. The first results are in
sight above the keyboard.

- Only up to 767 px with a finger. The page stays when the field is less than 64 px from its place, when the page's content ends in
  the upper half of the screen, and for a field in a window, a sheet or a box that scrolls by itself.
- Nothing moves while somebody types or when the keyboard goes: a block at the page's end (`data-search-room`) keeps the page long
  enough, and `overflow-anchor` is off as long as it is there (Chrome moved the page after a row of the old list). It shrinks to what is
  needed with the first scroll after the field was left, not before: the answer to the last letter can still come. Never in the copy
  kept for Back.
- The script sets the focus itself, on the tap's `mousedown` and with `preventScroll`. With the browser's own focus an iPhone puts the
  page back half a second later and moves the field to the middle. The cursor stands behind what is typed; the next tap moves it.
- The focus by another way (the ×, a key, a script) moves nothing.
- Not in the add and edit form (`stays`): the search for a series' date is a part of a form. The page stayed up after a date was
  chosen, and the line that says which one stood under the head. Those fields come up in a way of their own, with the way back
  ([forms.md](forms.md#on-a-phone-the-list-goes-down-to-the-keyboard), admins).
- Not on the pages of online events (`links-as-before` on `<body>`): they stay as they are until 28 February 2027 (`docs/TODO.md`).

Test: `SearchToTopScriptTest`. The site's own search has a screen of its own and is not part of this.

## Back brings them again, a fresh visit starts empty

A filter is in the address (`url:` on the Live property, a short name in `UrlMapping`), so Back shows the list as it was left. Only
a private one is kept elsewhere, see below. On a list of one's own a fresh visit can bring them too: "Remember my filters".

- **An address can be typed or sent.** A filter for members is dropped in the component before the query, never only hidden in
  the template, and an id that the page does not have is dropped too (`CompetitionParticipants::populate()`,
  `CompetitionParticipantsFilterTest`).
- **Private filters of a page others open too** (a player's Results: the owner's collections and own fields) are never in the
  address: it gets copied and sent. The list says them in `data-kept-rows` (`KeptRows::$collection`, `$ownFields`), the browser
  keeps them for this entry of this tab (`kept_rows.js`, sessionStorage), and only Back's own request, and the one after a save in a
  window over the list, carries them, in a header. The first answer is therefore filtered already and always fresh. The component
  takes them before its checks (`openAsItWasLeft()`), so a header can do no more than a tap. No name or value goes along, only ids
  and codes, and Sentry never sees the header (`AuthorizationHeaderSentryScrubber`). Another list with such a filter does the same.
- My data, the statistics' own fields and "My list" of the puzzle search stand in the address, as ids and codes, never as text,
  and mean nothing to anybody else (`docs/features/own-field-filters.md` "The address carries no value text").
- A picker (TomSelect) needs `""` for "Any", never null: with null no option is chosen, the browser shows the first one and
  Live sends it back as a choice. A LiveProp that changes from null to `""` breaks the pages that are open during the
  deploy: a prop whose type must change takes both for one release.
- A pill can be there without the sheet (a render took it away): a tap on it then does nothing, or follows its link.
- Two lists with filters on one page (a profile: the average-time card and the results): the second passes its own `ids` to the
  row and to every part, so no id stands on the page twice.
- A choice that says nothing by itself has the filter's name in front (`FilterPill::$named`): "Difficulty: Unknown". A difficulty's
  pill is always `FilterPill::difficulty()`.

## Remember my filters

Jan's pick of 2026-12-29. The last line of the sheet of a list of one's own is a switch, off at first. Switched on, this list opens the way it
was left: the filters and, where the address has it, the order. One switch per list: every collection of one's own, the
wishlist, solved and unsolved puzzles, one's offers (`_remember.html.twig`, `assets/remembered_filters.js`), one's results, and for whoever is
signed in the marketplace, the puzzle database and Insights; for members, who have the filters there, a puzzle's times and the MSP Rating. For whoever is
signed in also Players, Records and the boards of Level, Achievement Points and Karma.

His pick was for every list with filters. A sheet without the switch has its reason in `FilterPartsGuardTest` (`REMEMBERS_NOTHING`):

- **Not somebody else's list, a club's or a shared collection**, nor the comparison: another thing is looked at each time.
- **Not one achievement's holders, the chart of average times or somebody's statistics**: they are looked at once, and the last two are of any player.
- **Not what belongs to one event** (its participants, the partner finder), and no page of an online event.
- **Not a list to work through** (a data import, My data, puzzles that need improving, the organisers' and moderators' lists): it opens whole.
- **Not feature requests, nor the players of one country:** they have no "Filters" sheet, only a few one-tap choices, so there is no
  place where the switch would stand.
- **Not the Puzzle Picker** (Jan, 19 August 2026, `docs/features/puzzle-picker/README.md`): the address alone holds its filters, the presets
  cover the common moods, and the plain address sets everything back.

- **Kept in this browser only** (localStorage, `msp-filters:<player>:<list>`). The server is told only where it filters the list (below), and stores nothing. Another player or a guest on the
  same device never reads it, so it stays after signing out. At most 50 lists, the oldest go. Blocked storage: the switch stays off.
- **Written when the person changes a filter or the order, never because a list was opened.** What was typed is never kept.
  "Clear all" keeps "no filters" and leaves the switch on. Two tabs: the last change wins.
- **Used on a fresh visit without a filter in the address.** A link with a filter wins; Back and a reload show the list as it was left:
  Back with the line about last time where it stood (`saidLastTime()`), or every row would stand higher by it, a reload without.
  **A pull to refresh in the apps is a reload too**, though the browser calls it a new page, and Android loads the address the page was opened with, without the
  filters. So in the apps a page notes on its way out which it was (`sayWhichPageGoes()`, `isPulled()`): the kept filters are used, the line stays away. The
  same for the refresh the apps start themselves after a pause (a `replace` visit).
  The kept filters go into the address first and are read from there, so a filter that is gone (a brand, a lapsed
  membership) drops out by itself and the others stay.
- **It is said:** "Opened with your filters from last time." under the count, until the first change. While filters are on the count
  of a list of one's own is "12 of 214 puzzles"; a computer shows "12 of 214" (the title says the word), so "Clear all" keeps its place beside
  the pills. If they hide everything, the empty place says so, with "Clear all".
- **After a puzzle was added the list opens whole once,** so the new puzzle is in sight, and filtered again the next time. The page tells the
  day of its newest row and the number of rows (`seen`); only a rise of one of them counts. So removing, Undo and editing are no adding, and
  a puzzle that keeps its old day when it moves in from another collection still is one. Solved puzzles have no such day, there the number alone counts. Known miss: puzzles
  removed and no more than that moved in later, with no filter changed in between.
- **Never all the rows first.** On a full load the rows, the pills and the count wait (`opens-later`, decided by `_remembered_opens.html.twig`): the room is kept, after a second there
  are grey rows (the Loading Rule), after three seconds without the script the whole list. Where the line about last time will come, its
  room is kept above them (`opens-told`): one line, also where German takes two; a list filtered in the browser has the line itself in the page, so there its own room. A big collection
  (`far_rows.js`) uses the same class. Without JavaScript the list is there at once.
  A list filtered in the browser decides it before its pills (`_list`), not at its rows: on a slow line the page is painted in between, and the pills
  stood there with nothing chosen. While a big list is still asked for, the line stands there already.
  The entry also keeps how high the row of pills was, with the screen's width, the language and the size of the letters: the first paint keeps that room
  while all of them and the filters are the same, until the right pills stand there.
- **One's results, the marketplace and the puzzle database are filtered on the server**, so it is handed what was kept (`Value\RememberedFilters`) and checks it like a tap:
  - A visit inside the site brings it with the page's request, in the header Back uses too (`X-Kept-Rows`, `remembered_lists.js`), only on the page it was kept on: the first
    answer is filtered already. The script then writes the public filters into the address.
  - A page the browser loads itself (a typed address, a reload, a pull to refresh) has no such header, so what is kept stands in a cookie too:
    "The cookie" below. Without one the rows wait, and the Live component is asked once more (`toOpen`, `remembered_list_controller.js`). A failed answer: the whole list at once; none after five seconds: the whole list.
  - The collection and the own fields are private: ids and codes only, in the entry and in that request, never in the address, withheld from
    Sentry. A page loaded again has the address but not them, so it asks for them, without the line about last time (`again`).
  - Solo, Pairs or Teams, the order and every filter are kept, the typed search is not. The line stands while the list is the one that was
    opened (`$openedList`); changed and changed back it is the person's own.
- **The cookie** `msp_kept_<list>` (`remembered_cookie.js`, `Value\RememberedFiltersCookie`) puts them into the first answer of every list the server filters:
  - The entry in localStorage is the truth, the cookie its copy: written and deleted in the same breath (a change, "Clear all", the switch, another language).
    It lives 180 days from the last visit, in Safari seven. Missing, old, too long or broken: the page asks once more, so it is never wrong, only later.
  - **Never what is private:** with a collection or an own field on there is no cookie, nor with "Only puzzles from my ..." in the puzzle database
    (`IN_NO_COOKIE`). What was searched for is in no entry at all.
  - Only for a request with `Sec-Fetch-Mode: navigate`. Turbo's own carry the cookie as well, but a link has the header, and Back shows a list as it was left.
    The service worker keeps the word, with navigation preload and without it.
  - A filter in the address wins. `again` = the page was open when the browser asked (it is taken back when the page goes or is hidden): then the address may
    have the kept filters already, and only a board says that they are from last time.
  - Its path is the list's address, so a request carries one. The times of all puzzles are at `/en/puzzle/`, below the puzzle database: a puzzle's page
    carries two. A new list must not lie below another one's address (`RememberedFiltersCookieTest`).
  - Only for the player whose id is in it. A guest's page is the same with it and without, so a shared cache stays right; and the first page without
    anybody signed in deletes every cookie an entry knows of (`forgetEverybody()`), the entries stay. Sentry gets it withheld.
  - A new list goes into `LISTS` (`remembered_lists.js`) and `Value\RememberedLists`; a test compares the two. The privacy policy names the cookie (section 14).
- **The marketplace and the puzzle database** (`Component\RemembersFilters`) are nobody's own, so some of it is different:
  - The address does not say whose they are, but the live updates every signed-in page listens to do (`/unread-count/<player>`). The entry goes
    along with that player's id, and the server takes it only for them. A guest's page has nothing of all this: a shared cache keeps it.
  - The count stays "12 puzzles", and nothing opens the list whole: nobody adds anything there that has to be in sight.
  - **An event chosen in the marketplace is not kept**, it is for one trip; nor is an order that only a search has ("Relevance", "Best match"). The offers of
    one puzzle (`marketplace_puzzle`) have no switch.
  - The puzzle database keeps the window of its starting view (`period`) like an order: without the line about last time, which is for filters. A typed search
    takes the window away, and that is not written (`typed` in the state).
  - An address with a filter brings the database's rows after the page (`loading="defer"`), one with the header at once.
  - Every parameter of such an address stands in `LISTS` (`remembered_lists.js`), also what is not kept: then the address is right. A new filter goes in there
    and into `filtersToRemember()`.
- **A puzzle's times, the MSP Rating and Insights** (`RemembersFilters` too, `alwaysSaid` in `LISTS`) would mislead if a filtered list looked like the whole:
  - **The line about last time is there whenever a kept filter is on**, before the first row and the numbers, also after a reload, a pull to refresh and the
    apps' own refresh. The address of a page loaded again has the filters but not the line: the cookie brings it, without one the list is asked once more. A link with the same
    filters has no line: they came with the link.
  - One switch is for the times of every puzzle: the entry knows the page as `/en/puzzle/*` (`placeOf`). Solo, Pair or Team is not kept: the page
    has its own rule for that. **Fewer than five times are always all there** (`MANY_TIMES`): that list has no filters.
  - Insights keeps the period too. A typed search on the MSP Rating is not kept.
  - The filters of a membership that ended drop out without a word: nobody asked for them just now.
- **Players, Records and the boards of Level, Achievement Points and Karma** have no Live component: every filter there is an address
  (`Services\RememberedPages`, `remembered_page_controller.js`, `_remembered_page.html.twig`). They say so like a puzzle's times, always.
  - A visit without a filter in its address hands over what was kept, and the server reads it as if the address had said it: same checks, same
    rows. Then the address says it too, as a link of the page would. A page the browser loads itself has the cookie, without one it is asked for once more.
  - **Only what the person taps in the page changes what is kept.** A link with a filter that somebody sent keeps nothing. "Clear all" leads to
    the plain address, and there nothing is added to it.
  - One switch per page, for Records one for every type and piece count: these two stand in the address and are not kept. A country's board has its country in
    the path, so it is a filter of the address.
  - The line goes along to Pairs or to 1000 pieces while the filters stay the same ones.
  - **The tabs between the boards carry only filters chosen now** (`leaderboards_nav_controller.js`). One from last time stays with its board: the
    next board opens with its own, or whole. Carried along in the address, a country would be on there and nothing would say why.
  - Guests and search engines get the page as its address says; what is indexed has not changed.
- Its shape has a version (`VERSION`): change the shape and the version goes up, older entries are then ignored.

Tests: `RememberedFiltersScriptTest`, `CollectionFilterScriptTest`, `FarRowsScriptTest`, `RememberMyFiltersTest`, `RememberedResultsTest`, `RememberedListsTest`, `RememberedBoardsTest`, `RememberedPagesTest`, `RememberedListsScriptTest`, `RememberedPagesScriptTest`.

## Members only

Where every filter of a list is for members (an event's participants), everybody else sees one "Filters" pill with the padlock
(`locked: true`). It opens the members-only window. A yes/no filter that everybody has stands beside the locked pill (`free`: "My pairs only" on a
puzzle's times, the rounds of an event).

A round of an event is a pill like any other, with the small dot of its colour in place of the icon (`FilterPill::round()`, Jan's pick
of 2026-12-25); one at a time. The colour never fills a pill: that would say "chosen".

## A list filtered in the browser

A collection, the wishlist, solved and unsolved puzzles and a sell/swap list are all in the page and filtered there
(`filters/_list.html.twig`, `collection_filter_controller.js`): the same row, sheet, count and order, `script` in place of the
Live actions.

- The fields in the sheet hold what is chosen, the pills only show it (`assets/list_filter_pills.js`). A pill that is off is in
  the page, each state of one that is on is a `<template>` with its words from the server. The script fills in names and numbers.
- **A filter that cannot take anything away is not there** (`Value\ListChoices`): one brand gives no brand, nothing lent out no
  "Lent out", and with none at all there is no "Filters" either. A profile's results keep the same rule, only a filter that is
  on is always there, with its ×. Lending one from its menu brings the filter. The search and
  the order stay. Up to three puzzles there is nothing above the list.
- The address keeps the filters and what was typed (`history.replaceState()` with Turbo's own state), so Back brings them. A
  value the page does not have is ignored. The order of a collection is remembered in the browser as before, elsewhere it is
  in the address.
- **People looking for a partner at an event** are such a list too (`partner_finder/_filters.html.twig`, `partner_finder_controller.js`): pair or team is
  a one-of-a-few switch above the pills, and "Clear all" sets it back to "All".
- `_list_nothing_found.html.twig` says why nothing is left: the filters, what was typed, or both.
