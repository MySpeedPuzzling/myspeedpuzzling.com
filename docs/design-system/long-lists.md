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

## Page numbers

"‹ Page 3 of 24 ›": two round arrows of 48 px and the words between them. In code: `_page_numbers.html.twig`.

- An arrow that leads nowhere is not there and its place stays, so nothing moves from page to page.
- Brand, piece-count and artist pages also have the quiet links "First" and "Last" from six pages on, never the one to where you are:
  in the same line, on a phone under the arrows.
- Real links with the page's filters. The first page has its plain address, never `?page=1`.

## What a collection's page can fetch

Two answers for a page that holds only some of a collection's rows (the page itself still holds them all; the window that lets rows
go is the next step). They are made so that a row, a search and a filter say the same as on a page with every row:

- **The list as data** (`collection_list_data`, `main_collection_list_data`): what the search, the filters and the orders read of
  every puzzle, a column per value, brands and artists once - about 55 bytes per puzzle on the way. `Services\CollectionListData`
  packs it, `assets/list_rows_data.js` unpacks it into objects with the names and values of a card's `dataset`, which is what
  `list_rows.js` decides on. A comment, and who has a puzzle, are not in it.
- **Rows by their puzzles** (`collection_list_rows`, `main_collection_list_rows`, `?ids=` and `?boxes=`, at most 100 at once): the
  very rows of the page (`collections/_rows.html.twig` draws both) with the lines behind their ⋯. What is no longer on the list is
  left out.
- **Who may ask:** whoever may open the page - `Services\OpenCollection` is the one gate of all three. Anybody else gets an empty
  404, whatever the reason. Both answers are `private, no-store`, a refusal too.
- **What a row says that hangs on the whole list** (its box is complete, it can be ticked, "solved by the owner" is told at all) is
  decided on the whole list also when only some rows are asked for (`Services\ResolveCollectionRows::facts()`).
- A new data attribute that a filter or an order reads goes into the card **and** into `CollectionListData`: `CollectionListAnswersTest`
  compares the two for every kind of viewer and fails when one is missing. A canary that opens a collection asks both answers too
  (`tests/CollectionListAnswers.php`).

## The place in a list

- **Back** brings the rows that were opened, the filters and the old place, on the web and in the apps (`data-kept-rows`, `Value\KeptRows`, `kept_rows.js`; the rule is in
  `.claude/rules/frontend.md`). A board that fetches its rows from an address puts `data-kept-rows` into what every answer brings anew
  (`LadderTable::keptRowsOf()`, the end of a frame). A page that comes back more than a screen shorter starts at the top, Home's feed
  always (`data-back-at-top`). The filters in the apps: `native_back_address.js` ([native-chrome.md](../features/mobile-apps/native-chrome.md)).
  On Android a link to the page one just came from brings it back as it was left too. **Why:** it is the same page, and the filled
  search field or the marked filter at its top says at once why rows are missing - a list must always show that there.
- **After a save or a delete in a window over the list** the answer is `_refresh_in_place_stream.html.twig`: it closes the window and
  loads the page again in its place, with the opened rows, on the web and in the apps (`stay_in_place.js`; the rows are asked for with
  the header Back uses). The page starts at the top when something stands there that must be read, and on Home.
- **When the list's filters leave the edited result out**, the message says so instead of "Edited information has been saved."
  (`EditedResultInList`). A new list of own results with filters calls it, as `PlayerSolvedPuzzles` and `MyDataController` do
  (`EditedResultInListTest`).
