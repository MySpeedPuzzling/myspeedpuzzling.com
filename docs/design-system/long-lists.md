# Long lists: show more, page numbers, "Show all"

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rules: "The Show More Rule", "The Page Numbers Rule". Why: [decisions](decisions/controls-and-forms.md#buttons-and-what-they-do).

A total nobody counted is not said, and never counted for this.

## Show more

A second button that says how many come ("Show 50 more"), under it "50 of 1891", and "Show all" while the whole list has at most 500 rows. When
everything is shown nothing stands there. In code: `_show_more.html.twig`, however the list grows.

- On a phone as wide as the page, 48 px high; on a computer as wide as its words, in the middle.
- A short list on a page, whose other rows are here already: a quiet line as wide as the list, "Show 17 more" with an arrow down
  (`_show_rest.html.twig`), no count under it. What is not the rest of that list (a whole table, a second group) is a fold.
- The library's lists have every row in the page: 50 show, "Show all" is offered at any length, and the search, filters, sorts and
  "Select all" take the rows that wait too (`_rows_in_steps.html.twig`). A full box is one row; the words count puzzles.
- After a tap the focus stands on the first new row and nothing scrolls.
- A link to another page that has the whole list: the words and › (`_show_all.html.twig`), at the right of the part's name or under its
  first rows. Words that may need two lines stand on a line of their own, the › right behind the last word (`is-sentence`). Never an
  arrow →, never a button.
- The one exception to "never a button": a row of photos that slides sideways on a phone ends with a tile as large as a photo,
  "Show all" and the number under it (`.rp-tile-all` in `result_photos/_strip.html.twig`), only when there are more photos than the
  row holds and always besides the link in the part's head, never instead of it; on a computer the last photo in the row says "+N".

### Nothing moves when the rows come

The row somebody looks at stays where it is on the screen, and the first new row under the last one takes the focus. Four things can move it:

- **The browser holds on to what stands below the button** (scroll anchoring; Chrome, and Safari since iOS 27). Safari on an iPhone took the
  page's footer when somebody had rested for about seven seconds before the tap, and "Show 34 more" went past every new row. A quick
  tap never shows it, so wait before you try it. `overflow-anchor: none` on the button's place does not help: something else below is
  taken. The whole page has to let go, before it is laid out with the new rows (`assets/scroll_anchoring.js`): `keepsPlaceUntilNow()` from
  the tap on where the wait can be long, `keepsPlaceOnce()` where the rows are put in at once. It ends with the rows, an error, "Try
  again", another list and the page.
- **"Show all" of a leaderboard fills the gap above too.** `show_more_controller.js` holds the last row above the button. Whoever
  scrolled on while the rows were on their way looks at something else: then it is the row nearest the middle of the screen.
- **At the very end of a page** (the apps, where no footer follows) Safari pushes the page back by the height of the button that goes,
  although the new rows are longer. The place is taken again before anything is drawn. The leaderboards' own button has the same controller
  without texts (`leaderboards/_show_more.html.twig`, `rows`): their announcer speaks and moves the focus.
- **A list redrawn in a frame** loses the place for a moment: there it goes back to where the page stood.

Rows that come **above** what somebody reads ("Show earlier comments") are the other way round: there the browser's hold keeps the
comment they scrolled on to, so nothing is said to it.

A new list gets all of it from `_show_more.html.twig` with `list`, `welcomeRow()` (`assets/new_rows.js`) or a link of `frame_more.js`. A script that puts
rows in by itself says `keepsPlaceOnce()` right before.

## Page numbers

"‹ Page 3 of 24 ›": two round arrows of 48 px and the words between them. In code: `_page_numbers.html.twig`.

- An arrow that leads nowhere is not there and its place stays, so nothing moves from page to page.
- Brand, piece-count and artist pages also have the quiet links "First" and "Last" from six pages on, never the one to where you are:
  in the same line, on a phone under the arrows.
- Real links with the page's filters. The first page has its plain address, never `?page=1`.

## What a collection's page can fetch

Two answers for a page that holds only some of a collection's rows (next part). They are made so that a row, a search and a filter say the same as on a page with every row:

- **The list as data** (`collection_list_data`, `main_collection_list_data`): what the search, the filters and the orders read of
  every puzzle, a column per value, brands and artists once - about 55 bytes per puzzle on the way. `Services\CollectionListData`
  packs it, `assets/list_rows_data.js` unpacks it into objects with the names and values of a card's `dataset`, which is what
  `list_rows.js` decides on.
- **The owner's search finds more:** their comments and the people a row names (lent to, borrowed from), because "Show all" and the
  browser's own search found them. `data-comment` and `data-people` on the owner's rows, `comments` and `people` in the data (only of
  the rows that have one; they come on top of the 55 bytes per puzzle, a comment has 500 characters at most) - for nobody else, also where their rows show the comment. A part of a row that is drawn anew brings its
  words along: `<turbo-stream action="set_data">` (`assets/row_data.js`).
- **Rows by their puzzles** (`collection_list_rows`, `main_collection_list_rows`, `?ids=` and `?boxes=`, at most 100 at once): the
  very rows of the page (`collections/_rows.html.twig` draws both) with the lines behind their ⋯. What is no longer on the list is
  left out.
- **Who may ask:** whoever may open the page - `Services\OpenCollection` is the one gate of all three. Anybody else gets an empty
  404, whatever the reason. Both answers are `private, no-store`, a refusal too.
- **What a row says that hangs on the whole list** (its box is complete, it can be ticked, "solved by the owner" is told at all) is
  decided on the whole list also when only some rows are asked for (`Services\ResolveCollectionRows::facts()`).
  A row an action answers with comes from there as well (`Services\ResolveReplacedRow`); it reads the whole list only for a Practice
  list and for a free player's Wishlist one, and leaves the complete box to the page's script.
- A new data attribute that a filter or an order reads goes into the card **and** into `CollectionListData`: `CollectionListAnswersTest`
  compares the two for every kind of viewer and fails when one is missing. A canary that opens a collection asks both answers too
  (`tests/CollectionListAnswers.php`).

## A collection with a part of its rows in the page

One's own collection from 300 puzzles on, behind `COLLECTION_WINDOW` ([feature_flags.md](../features/feature_flags.md)). The page comes
with 50 rows; `far_rows.js` gets the list as data and brings rows when they are to be seen. The search, the filters, the ticks and the
words above the list are the same code as on a page with every row (`collection_filter_controller.js`): it reads the rows of
`far_rows.js` instead of the cards. Rows that are not to be seen (another filter, a closed box) leave the page, marked `data-let-go`.

- **Before the data is there** the first rows can be used. No number is said and never "nothing found": nobody knows the list yet.
  A remembered order, or a filter in the address, is not shown wrong first: the rows' room stays empty, the grey shapes come after a
  second as everywhere (`_loading.html.twig`). The order is remembered in the browser as before, no cookie.
  On a full load a line in the page hides the first rows until the script knows (three seconds at most, should it never come).
- **A search, a filter, an order:** the old rows stay until all of the new ones are there, after a second the grey shapes take their
  room. Something asked for later drops the answer before it. Rows that were in the page a moment ago come back without a question.
- **What stands in the page** (`rows_window.js`): the rows of the screen and 40 ahead and behind, 150 at most, however long the list is
  and however far somebody scrolled. The rooms of the others are empty places of their height, so the scroll bar tells the truth. "Show
  50 more" and "Show all" only say how far the list goes. Rows that left come back without a question, the last 100 of them.
  - The height of a row that was here is known, the others count with the average. Where that was wrong the row at the upper edge stays
    where it is. While the page still moves the room above it takes the difference: a page that a script moves stops a fling on an iPhone.
  - While the list begins above the screen only this script holds the place, the browser's own scroll anchoring is off for the page
    (`scroll_anchoring.js`): at the end of the first 50 rows it held on to the button under them, and "Show all" went past every new
    row. So what changes above the list is made up for here as well. Whoever else keeps a place on the page asks there too, and leaves a
    list with `data-keeps-place` alone. At the end of the page the browser moves it back by itself when it gets shorter: that much is
    not moved again (`RowsWindow::movedBack`). `node tests/far-rows-browser.mjs` measures all of it in a real browser: run it after
    every change of these scripts.
  - The empty places and the room above the rows (`padding-top` on Back) never have a transition: with less motion asked for
    (`_reduced-motion.scss`) every change of a style is one, and a height measured right after it was set is still the old one.
    The page froze (`withLessMotion` in `tests/far-rows-browser.mjs`).
  - Rows go and come by whole lines: two stand beside each other from 744 px on (`$puzzle-rows-two`).
  - The row with the focus or an open menu stays, with its neighbours, so Tab goes on from there. A tick is an id; Shift and a tap tick
    the rows between also when they are not in the page.
  - A fling past hundreds of rows does not ask for them; what is asked for is what somebody stops at. The rows' room shows the grey
    shapes after a second, or "This did not load. Try again"; further on they are asked for again by themselves.
  - A phone turned: other heights, the same row at the upper edge - whether `resize` or the media query's `change` comes first.
  - Screen readers: the rows are a `list`, each with its place in the whole list (`aria-posinset`, `aria-setsize`).
- **One wait, not two:** a remembered order needs the list and then its first rows. Which rows stood first (or around the place Back
  returns to) is remembered on the device, for the last five lists, and they are asked for together with the list. Only a guess: the
  list decides, and what it wants besides is fetched. A word somebody typed is not remembered.
- **Printing:** a browser does not wait for rows that are still to come. "Print the list" behind the collection's ⋯ (web only, only
  where the page has not every row) opens `collection_print`: small rows with picture, name, brand, pieces and comment, some 45 to 50
  on a sheet, two beside each other. The page posts the puzzles its search and filters leave, in its order; nothing chosen = the
  whole list. A part of it says so under the name ("212 of 1593 puzzles"), else a sheet found later looks like all of them. For whoever
  may see the collection, the comments on the owner's paper alone; `private, no-store`, `noindex`. The page itself printed says where the whole list is.
- **When something does not come:**
  - no connection, or the server fails: "This did not load. Try again" under the rows that are there; what was typed or chosen stays;
  - the collection is closed or not theirs any more, or somebody signed out: "This page is out of date. Load it again";
  - the site is newer than the page (`CollectionListData::VERSION`): the same words. Never by itself: an old script kept by a phone
    would load for ever.

  In all three the search and the filters work on the rows that are there, no number is said, and "Show 50 more" is a plain link.
  The button names the order the rows stand in: the page's own while the list did not come. The remembered one is taken with "Try
  again", and choosing an order asks for the list once more.
- **Without the script** that link opens the next part of the list (`?part=2`, arrows as in "Page numbers"): rows only, no filters, no
  ticks. Any address with `part` is `noindex`, its canonical address is the collection's.
- **A change** (moved, lent, taken off, Undo) is read from the page or, for a row that is not in it, from the stream itself. An answer
  that was on its way meanwhile is asked for once more.
- **An answer that says only how a puzzle looks** (its mark, its switches, its ⋯ menu: `targets=".puzzle-…-<puzzle id>"`) does not say
  "lent" or "solved": a row that was put aside is thrown away and fetched anew, and the list is asked for once more in the background.
  Rows, ticks and open boxes stay; when it does not come nothing is said and the next change tries again.
- **Undo** exists for one row ("Remove from …"). Its card comes back at its place; without the card (a search was typed before the
  answer came) the page is loaded again. Moving ticked puzzles has no Undo; lending them or marking them as solved loads the page again.
- **"Display"** is part of the rows' address: rows that come later are drawn like those that are there, also when it was changed in
  another window since.
- **Back** has the page as high as it was before its rows are there, then the rows around the one that stood at the upper edge, not all
  before it, and that row stands there again. The row, not the pixel: rows above it still grow after they came (the "More" of a long comment),
  which Safari does not make up for. Whoever scrolls or types meanwhile is left where they are. The place is kept at every way out
  (`turbo:visit`, `popstate`, `pagehide`) under the list's own address: with the browser's Back the address is the next page's by then.
- **A reload** in a browser does the same: Turbo gives the entry a new identifier then, `entry_over_reload.js` gives it the old one back.
- **On Back the page itself brings the rows around the reader's place** (at most 50, 15 of them above), so there is no empty moment:
  the header Back uses already (`X-Kept-Rows`) names them, `CollectionWindow` draws those that are still on the list instead of the
  first 50, for the same statements, `private, no-store`. The order and the room above them stay on the device. Then the whole list
  comes as always and the row keeps its height.
  - A row that is gone is left out; when it was the reader's own, the next one after it takes its height. None is left, or the header is
    not a short list of ids: the first 50.
  - A filtered list too: its filters are in the address, so Back has the same list again. Nothing is asked for in a searched list (its
    rows come after the data, as before), when another order was chosen since, near the top of the page's own order (those rows come
    anyway), and after a save (`stay_in_place.js` keeps the place without it).
  - The list does not come: the rows stay, "Try again" asks once more (whoever scrolled to the button stays there), and "Show 50 more"
    opens the page from its start - the next rows of the page's order would not follow these.
  - Rows that reach the end of the list keep no room below them: the page ends where it will end, so nothing slides once the list is there.
  - Whoever scrolls while the list is on its way stays where they are, also with the scroll bar or on a page that still glides: both tell
    of nothing but the scroll. The row they see then holds for the one step in which the list comes, nothing pulls them back after it.
  - The late list does not move the page. The rows that came with it tell how high a row is, and the empty place above takes the rest;
    its own height it gets once the page stands. **Why:** laid out by a guess first, the page went there and back, and an iPhone did only
    the first of the two: a swipe right after Back ended dozens of rows further up (`swipedWhileTheListComes`).
- **When a list's page stands** (`rows_window.js`): only then a script may move it. No finger is on the screen, no scroll was heard for a
  moment, and two pictures later it is still at the same place - a resting finger scrolls nothing, and a busy phone hears nothing of a
  glide that goes on (`heldOrBusyWhileTheListComes`).
  - **Why ids and not a position:** another device may have changed the list; an id is the same puzzle, the 700th is not. In a header, never
    in the address: nobody shares it.
- **The grey shapes stand where somebody looks** (`.ls-far`): the room they wait in can be many screens high.
- **The lines behind ⋯** of every answer go into the page's `row-menu-lines` once each (`takeMenuLines()`).

Tests: `CollectionWindowTest` (who gets it, what the page says, Back), `FarRowsScriptTest` (the script), `tests/far-rows-browser.mjs` (what
stands still, Back picture by picture).

## Somebody else's collection the same way

A collection of 300 puzzles or more that somebody else looks at - a guest, a player, a chosen person, everybody on a club's collection
(it is nobody's own) - behind a switch of its own, `VISITOR_COLLECTION_WINDOW`. The same page, scripts and answers; the answers tell
each of them what their page tells (`OpenCollection`, `CollectionListAnswersTest`). What is different:

- **A guest's page may be kept for others for a minute** (`AnonymousCacheHeadersSubscriber`). It says nothing of a viewer; the data and
  the rows are `private, no-store`, and so is the page Back asks for with a reader's place
  (`CollectionWindowTest::testNothingOfAViewerIsKeptForTheNext`).
- **Search engines are guests.** The plain links to the other parts carry no `nofollow` here, so they lead to every puzzle; the parts are
  `noindex, follow`, the collection's page stays the one address. On one's own page the links are `nofollow`: nobody else gets there.
- **The search finds the people a row names** to whoever reads them there: "Added by …" for the people a collection is shared with, the
  borrower and the note for whoever lends for the club (`CollectionRowFacts::namesPeople`). It finds the owner's comments as well, for
  everybody: they stand on the rows. **Why:** with every row in the page the browser's own search found them, and nobody may lose that.
  The data says only what the row draws for the same viewer; one test compares the two for the owner, a visitor and a guest.
- **"Print the list"** stands behind a ⋯ that only such a page has. Without the comments: they are the owner's words beside a puzzle, the
  paper is somebody else's.
- **A club's loan** is written into the list as well as on the card (`_loan_changed_stream`: `set_data`), so "Free now" and the search are
  right for a row that is not in the page, and the list is asked for once more.

Tests: `CollectionWindowTest`, `PrintCollectionTest`; every canary that opens a collection reads the data, a row and the paper
(`CollectionListAnswers::everything()`).

## The solved puzzles the same way

One's own page "Solved puzzles" from 300 puzzles on, behind `SOLVED_WINDOW` ([feature_flags.md](../features/feature_flags.md)). Everything
above holds, by the same scripts; `Services\ListWindow` decides for every such list which rows its page comes with, `CollectionWindow`
and `SolvedWindow` say which list and for whom. What is different:

- **The answers** (`solved_list_data`, `solved_list_rows`) are there for whoever may open the page (`Services\OpenLibraryList`). The data has
  the format of a collection's; a solved puzzle has no comment, no box and no copies.
- **One statement in three shapes** (`GetPlayerSolvedPuzzles::solvedList()`): the ids, the data and the rows. **Why:** a hidden result, an
  unfinished one, a secret puzzle and a pair with somebody blocked are then left out of all of them or of none
  (`GetPlayerSolvedPuzzlesTest` compares the shapes).
- **The search finds the people** a row names ("Lent to …"), in a short list too: a person who looks for a name would find it with the
  browser's own search, so ours has to.
- **"Print the list"** (`solved_puzzles_print`) stands behind a ⋯ that only a big list has.
- A row is never taken off by an action: a puzzle stays solved when it is lent or sold. The action draws the row anew.

Tests: `SolvedWindowTest`, `FarRowsScriptTest`, the canaries of hidden results and of secret puzzles.

## The unsolved puzzles the same way

One's own page "Unsolved puzzles", behind `UNSOLVED_WINDOW`; `UnsolvedWindow` says which list and for whom, the answers
(`unsolved_list_data`, `unsolved_list_rows`) and the list on paper (`unsolved_puzzles_print`) are as those of the solved puzzles. What is
different:

- **A borrowed row is called by its loan** (`UnsolvedPuzzleItem::rowKey()`, `data-row-key`), one's own by its puzzle: in the page, in the
  data (`rowKeys`), in `?ids=`, for Back and for printing. **Why:** a puzzle that is borrowed and one's own as well has two rows. Under
  one name the second took the first one's place, and "Return" drew one of them only.
- **A tick is about the puzzle**: both rows are ticked together and count once, and what is posted stays the puzzles. The last of its rows
  that leaves takes the tick along.
- **An action draws every row the puzzle has now and takes the others away** (`unsolved_puzzles/_changed_rows_stream.html.twig`), the
  number above the list with it.
- **The borrowed ones are read whole, always**: they are few and stand first, and only they know which names are loans.

Tests: `UnsolvedWindowTest`, `UnsolvedBorrowedAndOwnedTest` (the actions), `FarRowsScriptTest`, the canary of secret puzzles.

## Somebody else's solved and unsolved puzzles

Both pages for a guest and a player, behind one switch, `VISITOR_LISTS_WINDOW`. What holds for somebody else's collection holds here: the
kept page of a guest, the links search engines follow, "Print the list" behind a ⋯ of its own (the address then has the owner in it).

- **One gate** (`Services\OpenLibraryList`): the page, the data, the rows and the paper ask it who may see the list, and what they say comes
  from `ResolveSolvedRows` / `ResolveUnsolvedRows` for this viewer. A hidden result, a secret puzzle and a pair with somebody the viewer
  blocked are left out by the statements themselves, which know who looks.
- **The data tells a visitor less than the owner** (`CollectionRowFacts::ofLibraryList()`): not which puzzles are lent out. The people are
  exactly those its rows name to this viewer ([loan-names.md](../features/collections/loan-names.md)), so the search finds "Lent to …" while
  the lending list is open to them; on somebody else's collection too.
- The ticks, the remembered filters and the actions stay the owner's.

Tests: `VisitorListsWindowTest`, the canaries of secret puzzles and hidden results.

## The wishlist the same way

One's own wishlist, behind `WISHLIST_WINDOW`; `WishlistWindow` says which list and for whom, the answers (`wishlist_data`,
`wishlist_rows`) and the list on paper (`wishlist_print`) are as those of the solved puzzles, one statement
(`GetWishListItems::wishedList()`) gives every shape. What is different:

- **Who could lend, the offers and "Ask to borrow" are worked out over the whole list**, also for the answer that brings a few rows
  (`ResolveWishlistRows`). **Why:** whom to ask for what is a plan over all the wishes, and whether the rows can be ticked without a
  membership hangs on there being somebody to ask at all. Worked out over the rows alone, a row fetched later could say something else
  than the button above it. "Ask to borrow" ticks its puzzles wherever they are in the list.
- **The search finds the people and organizations a row names** (`WishlistAvailability::namesOn()`), on a short wishlist and in a
  Wishlist collection too: the favorites and organizations who could lend, and once somebody is asked that person alone, as the row does.

Tests: `WishlistWindowTest`, `FarRowsScriptTest`, the canary of secret puzzles.

## Somebody else's wishlist

The wishlist for a guest and a player, behind `VISITOR_LISTS_WINDOW` with the solved and the unsolved puzzles, and everything there holds
here: one gate (`OpenLibraryList`), the kept page of a guest, links search engines follow, "Print the list" behind a ⋯ of its own. What
is different:

- **A visitor is told the offers and nothing else** (`CollectionRowFacts::ofWishesOfSomebodyElse()`): how many there are for them and how
  many ship to them. Not who could lend, whom the owner asked, or which organizations they follow - the number of favorites is a 0 in
  every row, of organizations there is not even a column. Nor the names on the owner's loans, also while the lending list is open: the
  rows do not say them on this page, so the search must not find them.
- **A wish still hidden is left out before anything is counted**, so it is in no number - above the list, beside a filter, on paper - and
  a list of 300 with one hidden is a short one to a visitor.
- **Rows alone need only themselves.** For the owner the whole list is worked out with them, because whom to ask is a plan over all
  wishes; a visitor's row says the offers of its own puzzle.
- **Closed is closed everywhere, in the same words:** a private list, a player the viewer blocked and one who does not exist give the same
  empty 404 to data and rows, also to a wrong question. Whom the owner blocked reads what anybody reads - nothing may tell them.

Tests: `VisitorsWishlistTest`, `VisitorListsWindowTest`, the canaries of secret puzzles and of organizations on a wishlist.

## The place in a list

- **Back** brings the rows that were opened, the filters and the old place, on the web and in the apps (`data-kept-rows`, `Value\KeptRows`, `kept_rows.js`; the rule is in
  `.claude/rules/frontend.md`). A board that fetches its rows from an address puts `data-kept-rows` into what every answer brings anew
  (`LadderTable::keptRowsOf()`, the end of a frame). A page that comes back more than a screen shorter starts at the top, Home's feed
  always (`data-back-at-top`). The filters in the apps: `native_back_address.js` ([native-chrome.md](../features/mobile-apps/native-chrome.md)).
  On Android a link to the page one just came from brings it back as it was left too. **Why:** it is the same page, and the filled
  search field or the marked filter at its top says at once why rows are missing - a list must always show that there.
  - In the apps a player's results come back from a copy with every row that was opened, and are then brought up to date. Each row is
    compared with the server's: what changed changes, a row that is gone goes, the others stay the same elements. The component asks for
    as many rows as were shown, so a new one on top pushes the last one out. The same when the list is drawn again in its place: the
    app is shown again after another tab, or the order changes (also the marketplace's offers, also on the web). **Why:** the rows that
    "Show more" had put in were taken out and built again - several seconds on a slow phone with hundreds of rows, for a list that was
    there already. With the rows gone for a moment the page was short, and the reader's place was lost
  - In the Android app a player's results of more than 200 rows leave the rows out of sight undrawn (`far_list_rows.js`, `data-far-rows`
    on the list): every row is in the page and keeps its height, so the place, the keyboard and a search in the page work as before. **Why:** the browser worked out the styles of every row several times while the list came back. Only there: a usual
    list has nothing to win, WebKit won a tenth of a second and moved the place by some pixels, and a wide screen shows a real table,
    which a browser cannot leave undrawn in part. A list that is not kept for Back has no use for it. The row with the focus in it is always a
    usual one: what opens out of a row (the list behind its dots, on a tablet) would be cut off at the row's edge.
    Only in an app that has told the page that no screen reader is on (`window.mspScreenReader`, from 1.6.0): over undrawn rows TalkBack
    fell silent for many swipes. What the app says stays in the page, it is about a person's health
- **After a save or a delete in a window over the list** the answer is `_refresh_in_place_stream.html.twig`: it closes the window and
  loads the page again in its place, with the opened rows, on the web and in the apps (`stay_in_place.js`; the rows are asked for with
  the header Back uses). The visit keeps its history entry, so a list opened in steps finds "Show all" and the reader's row again
  (`rows_in_steps.js`, `far_rows.js`). The page starts at the top when something stands there that must be read, and on Home.
- **In a library's list the row somebody acted on stays at its height, not the pixel** (`held_row.js`): lent or returned, one puzzle or
  a whole box. When the row is gone, the next one that was on the screen holds the place; when it is inside a closed box, the box's
  card does, never behind the head of the page. A box opened with "Show one by one" stays open (`data-open-boxes` on the list), also a
  filtered one; on Back boxes are closed as before. **Why:** what stands above the row can grow ("4 lent" on the card of its box,
  one more filter), and a box that closed itself hid the row one had just used.
- **When the list's filters leave the edited result out**, the message says so instead of "Edited information has been saved."
  (`EditedResultInList`). A new list of own results with filters calls it, as `PlayerSolvedPuzzles` and `MyDataController` do
  (`EditedResultInListTest`).

## What a change costs

A button that is disabled for a moment or a row that is put in should cost the same on a page of 5 rows and of 500. In Chrome and
the Android app it did not, because of how styles were written: the browser keeps **one** list of everything that is styled *behind*
a `:has()` - `.card:has(.open) > .foot` puts `.foot` on it. When something on the page changes and a `:has()` could be about it, all
elements on that list are styled again, wherever they stand. `:has(…) > *`, `> :last-child` or `> :not([open])` has no name to put
on the list, so it stands for every element, and `> span` for every `<span>`.

Measured with 500 invented rows of one puzzle's times (12,600 elements): disabling one button styled all of them again, on a
fast computer about 60 ms, with a processor four times slower over 200 ms. One such rule is enough, so the gain came only when
the last one had a name.

- **What is styled behind a `:has()` has a class from its template.** `:where(.name)` keeps the weight of a rule that had none.
- **Often no `:has()` is needed:** the template knows that a cell has two lines (`result-row-number--lines`) or a table a column
  (`result-table-place`) and prints it.
- **Or the element with the `:has()` sets a custom property** and the plain rule of its child reads it (`--mng-head-words`):
  the element itself is not on the list, only what stands behind it.
- **A name that every row carries is no help on the list itself:** `:has(…) > .times-people` still means each of 500 rows. So the
  rows of a round say themselves what stands in them (`times-row-no-facts`, `times-row-with-actions`, …): from 6,000 elements to 30.
- **A tag counts on every page, not only on its own:** one `> td` of the organisers' Results desk meant every cell of every list of
  results on a computer, 2,000 to 3,500 of them. Its rows hand down `--desk-cells` now.
- What does *not* help: `> span:where(.name)` and `> :where(.name) > span` still count as `span`.

`HasRulesGuardTest` finds a new one and holds the exceptions with their reasons. Safari and the iPhone app work another way: they pay
for each `:has()` rule when elements come in, so fewer of them helps there too (`.claude/rules/frontend.md`).
