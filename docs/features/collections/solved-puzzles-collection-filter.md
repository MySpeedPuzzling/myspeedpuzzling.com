# Collection filter on the owner's Solved puzzles

Asked for by a player three times (June, October and December 2026): "show me only the solved puzzles in my collection,
sorted by my time" and "which puzzles did I solve but never add to a collection?". Built 2026-12-22.

## What it does

The **Filters** panel of the Solved puzzles list (a player's page Results since 2026-12-26, `Component\PlayerSolvedPuzzles`) gets a
**Collection** filter, for the profile's owner only:

- **the main collection** (`main`) - for everybody,
- **each custom collection** (its id) - members, as the puzzle search's "My list" offers them,
- **Not in any collection** (`none`) - the solved puzzles in none of the owner's collections at all (custom ones and
  lists of every type count, also for an owner without a membership).

It works on every tab (solo, pairs, teams) and with every sort, so "Sort by: Fastest" + a collection is the list the
player asked for. Only the collections that hold at least one solved puzzle are offered, each with how many solved
puzzles it holds; "Not in any collection" only while there is such a puzzle.

## Decisions

| | Decision | Why |
|---|---|---|
| C1 | **The owner alone** sees, offers and applies it. The prop is writable: for anybody else it is dropped in `loadOwnCollections()`, like the owner's own fields. | Collections can be private and their names are the owner's. |
| C2 | **Every item counts**, a finished one too (a solved puzzle of a To do list is "Done" there). | That puzzle is exactly what the owner looks for; the Done section is the owner's anyway (`OpenCollectionItem` keeps finished items from *others*). |
| C3 | An **organization's collection** the player holds is not offered and does not count for "none". | Its puzzles are the club's, never the holder's (organization-collections.md O2). |
| C4 | **Chips with the collection's tile** (the 20 px `collection-tile-xs`: white icon on its colour), like the difficulty chips next to them; **one select** above `COLLECTION_CHIPS_UP_TO` (10) options. "Not in any collection" = an outlined empty tile. | Production 2026-12-22 (read-only): 191 players have custom collections, median 1, 90 % have 5 or fewer, 7 have more than 8 (max 53). One tap and the tile's colour + icon for most; a select that scales for the few. The chips look the same on the web and in both apps (the panel is web markup there too), no dropdown inside a dropdown. TomSelect was considered and dropped: a few options need no search, and on phones a plain select opens the phone's own picker. |
| C5 | The order is the owner's (`CollectionOrder::withMain()`). | Every picker of collections follows it (`CollectionOrderOnPagesTest`). |

## As built

- `Query\GetCollectionPuzzleIds::ofOwner()` - one statement: the owner's collections holding a puzzle, their look and
  puzzle ids (`array_agg`), the main one placed by `CollectionOrder::withMain()`. Run only for the signed-in owner:
  the owner's Results pay one statement more (`PlayerProfileQueryBudgetTest`), nobody else any.
- The filter itself runs in memory over the already loaded results (`applyFilters()`), like the other free filters;
  it is a pill like the others (docs/design-system/filters.md), goes with "Clear all" and pages back to the first rows when
  it changes. Unlike them it is not in the page's address: it is private. Back brings it again all the same, on the web and
  in the apps, with a list made anew: a puzzle just put into a collection is gone from "Not in any collection"
  (`KeptRows::$collection`, docs/design-system/filters.md "Back brings them again"). A fresh visit starts without it.
- Tests: `PlayerSolvedPuzzlesCollectionFilterTest` (each value, "none", a visitor, an owner without membership),
  `KeptRowsTest` (Back, for the owner alone), `CollectionOrderOnPagesTest` ("Solved puzzles"), `CollectionItemReadersAreClassifiedTest` (finished items on purpose).
- Membership benefits: the "Your own collections" text says the solved puzzles filter by them.

## Also in this change: the Library's "Easiest / Hardest first"

The collection pages sort by the exact difficulty score (4 decimals on each card), so within a tier the easiest comes
first. Puzzles with an equal score and the ones not rated yet (always last) used to keep the page's own order (most
recently added) and looked random to a player; they are now ordered by name (`collection_filter_controller.js`,
`CollectionFilterScriptTest`). A card without its name (re-rendered by a stream) goes after the named ones in every sort
that breaks ties by name.
