# Filtering by own fields ("My fields" filters)

A player filters their own results and collection puzzles by what they wrote into their own fields
(`custom-fields.md`), and sees counts per value ("Bought 12 · Traded 4"). Asked for by a player who tracks how many
puzzles they bought vs traded across a year (2026-12-07, follow-up F266). Decided by Jan on 2026-12-11.

## Decisions (2026-12-11)

| # | Question | Decision |
|---|---|---|
| F1 | Where | **My data** (Results + Puzzles tabs), **the own profile's puzzle list** and **the own statistics page** - owner only. Never on a collection page (it never reads the values, `custom-fields.md`), never on a puzzle page (other players' results) |
| F2 | Counts per value | **Yes** - My data shows a line per countable field for the filtered rows, each count a link that filters |
| F3 | Text fields | **Filled / empty only** - search stays the catalogue's one search rule |
| F4 | Sorting | **Yes** - number, date and rating fields sort My data (empty values last) |
| F5 | Who | **My data and the profile list: free. Statistics: members** (like every statistics filter, D5 of `player-statistics.md`) |
| F6 | Statistics section | **Yes** - a "My fields" section on the owner's statistics: counts per value of the period, each a filter (members) |

Production when decided (read-only, 2026-12-11): 59 players with fields (2.3 on average, at most 7), 774 results
and 18 collection puzzles with values, the busiest player 296 results with values. Ratings, notes and "one of a
list" fields are what is filled.

## What filters how

| Type | Filter | Counted |
|---|---|---|
| one of a list | any of the chosen values (the field's choices + values still on rows from a removed choice) and/or "not filled" | yes |
| tags | any of the chosen tags (letter case folded) and/or "not filled" | yes, per tag (a row counts once per tag) |
| yes / no | yes / no / not filled | yes |
| rating | any of 1-5 / not rated | yes |
| number | from - to (either side open); the grammar also knows filled / empty | no |
| date | from - to (either side open); the grammar also knows filled / empty | no |
| text | filled / empty | no |

Within a field the chosen values are OR, between fields AND - like every other filter. Archived fields and fields
of the other place (a result field on the Puzzles tab) are not offered; their part of an address is dropped.

Where which kinds are offered:

| Place | Counted fields (chips) | number / date / text | Sort |
|---|---|---|---|
| My data, Results + Puzzles | a counts line per field above the table, each chip a link that filters | in the filters panel ("My fields": from - to, Any / Filled in / Empty) | the field's column header and the sort select |
| Own profile, puzzle list (free) | "My fields" in the filters' sheet and as a pill - read only when it opens; chips without counts, never in the address | no - a link to My data | no |
| Own statistics (members) | the "My fields" card after "How the puzzles were solved": counts over the period's solves in the scope with every other filter, each chip a filter; the chosen values as a pill | no | no |

The profile keeps no counts on purpose: it would cost a statement per render for a menu most owners never open. Its
filter is a LiveProp (not in the address), the statistics' is `?f[<id>]=<spec>` like My data's.

## The address carries no value text

`my-data.md`: "no cell text is ever put into an address" - Traefik logs every path and Sentry receives the query
string (`data_collection.url_query_params`, only its deny list of secrets filtered). So an address names a field by its id and a value by a **code**:

```
f[<field id>]=<spec>
spec = set | none                      filled / not filled
     | token(,token)*                  any of; tokens: y, n, 1-5, none, c<code>
     | <from>~<to>                     a range; numbers (12, 12.5) or days (2026-01-31); either side may be empty
```

`c<code>` = the first 10 characters of base64url(HMAC-SHA256(kernel secret, field id + "\0" + the value)) - a tag's
value is folded to lower case first. It is stable while the value is (a choice moved or renamed keeps or loses its
code with its text), a log reader can not turn it back into the text (the HMAC key is the app secret, so even a short
choice can not be guessed by hashing candidates), and a field id belongs to one player, so a copied link means nothing
to anybody else. A yes/no or rating token and a range's typed bounds are no cell text.

The server turns codes back into values from **the signed-in player's own values** (one statement: the distinct
choices and tags on their rows of the place) and binds the values as SQL parameters - never into the SQL text, never
into a log.

## Performance

Everything is narrowed to one player's rows first (My data's `mine` CTE / the player's collection items, at most a few
thousand), then the jsonb conditions run on those rows in memory - no index over the values is needed (a GIN index
would serve a search across players, which never happens by design). Statements on My data with a field filter:
the existing ones + 2 (the distinct values that resolve codes, the counts per value) - constant in rows, fields and
filters. Counts use one statement for every countable field: each row carries the list of the field filters it fails,
and a field's values are counted over the rows that fail no other field's filter (facet counts: choosing "Traded"
still shows how many were "Bought").

Measured on production (read-only EXPLAIN ANALYZE, 2026-12-11) for the player with the most values (901 results):
the matching-ids statement 6.2 ms, the counts statement 6.5 ms, both from cache (shared hit only, ~4-8k buffers).

## Privacy

- The values are still read only for the signed-in player: My data's queries join `solving_time_custom_values` on
  `player_id = :playerId` (the signed-in player) and read `collection_item.custom_values` of their own items; the
  profile and statistics get **a list of result ids** from a service that takes no player id
  (`OwnFieldMatches`) - their shared queries never join the values. For any other viewer the filter is neither shown
  nor applied.
- `CustomValuesCoverageTest` lists every new file, `CustomValuesPrivacyCanaryTest` checks that a visitor sees no
  option, count or effect.

## Statements

- **My data**: + 2 with a field filter or a countable field (the distinct values that resolve codes, the counts) -
  constant in rows, fields and filters (`MyDataOwnFieldFiltersTest`).
- **Profile list**: none until the owner opens "My fields" (`PlayerProfileQueryBudgetTest` unchanged); then
  the fields + their values (2), + 1 for the matching result ids while a value is chosen.
- **Statistics**: for the owner who is a member: the fields (1, also without any) + the values of choice/tag fields
  (1), + 1 matching ids while filtered, + 1 counts. Visitors and free owners pay nothing.
- A filter that leaves no solve is still a pill above "Nothing matches these filters": its × takes it away.

## As built (2026-12-11)

- Core: `Value\OwnFieldFilter` + `OwnFieldCondition` (grammar), `Services\OwnFieldFilter\OwnFieldCodes` (HMAC),
  `OwnFieldFilterOptions` (fields + distinct values → options with codes; no player id), `OwnFieldFilterSql`
  (conditions, order, counts - runs nothing), `OwnFieldMatches` + `Query\GetOwnFieldMatches` (result ids and counts
  for the pages that filter in PHP; no player id).
- My data: `MyDataCriteria` (`f`, `sort=<field id>`), `GetMyDataResults` / `GetMyDataPuzzles` (`page()`,
  `ownFieldCounts()`), templates `my_data/_own_filters.html.twig` ("My fields" in the
  sheet, every field) + `_own_counts.html.twig` (the counts above the table); one pill per field that filters (`MyDataFilterPills`).
- Profile: `PlayerSolvedPuzzles` (`own`, `ownFieldsOpen`, `openOwnFields()`, `toggleOwn()`; result ids filter in
  `applyFilters()`). `data-filter-loads` in the part: `filter_sheet_controller.js` presses the button that asks for the fields.
- Statistics: `PlayerStatistics` (`own` = `?f[…]`, `toggleOwn()`, `ownCounts`), `StatisticsFilters::$onlyResults`,
  `PlayerStatisticsReport::$resultIdsBeforeOwnFields` (what the counts count over), `player_statistics/_own_fields`.
- Sentry: a chosen choice or tag is a statement parameter (`ownf…`), so `OwnFieldsSentryScrubber` withholds the
  arguments of every frame holding such parameters and of the feature's own frames (`OwnField…`).
- Tests: `OwnFieldFilterTest`, `MyDataOwnFieldFiltersTest`, `OwnFieldFiltersOnProfileAndStatisticsTest`, the
  statistics pages in `CustomValuesPrivacyCanaryTest`.
