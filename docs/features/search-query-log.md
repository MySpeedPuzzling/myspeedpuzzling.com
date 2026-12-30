# Search-query log

What people type into the site search and the puzzle search, kept 90 days, so a later "search by meaning" (AI-12 in
[insights/ai-opportunities](./insights/ai-opportunities/README.md)) can learn what people look for and do not find.
Decision D10 of the myspeedpuzzling/ai repository, approved by Jan on 2026-12-11. Nothing players see changes.

## What is stored (`search_query_log`)

| Column | |
|---|---|
| `id` | uuid7 (also the export's keyset cursor - never exported) |
| `searched_at` | UTC, like every stored time |
| `query` | the text as the search normalised it, trimmed, cut to 200 characters (`SearchQueryLog::MAX_QUERY_LENGTH`) |
| `locale` | the page's locale (`en`, `cs`, `de`, `es`, `fr`, `ja`) |
| `surface` | `site_search` or `puzzle_search` (`Value\SearchSurface`) |
| `result_count` | site search: the sum of every result group's total (0 = "No matches"); puzzle search: matching puzzles. **0 too when a typing mistake was repaired** (the typed text found nothing); the same words found in another order count as found (`site-search.md` "Nothing found as typed") |
| `signed_in` | whether somebody was signed in - not who |
| `platform` | `web` / `ios` / `android` (`PlatformDetector`) |

**Never stored:** a player or account id, a session id, an IP address, a user agent, a referrer, what the person was
shown or picked (declined by Jan). `LogSearchQueryHandlerTest` pins the table's columns and the message's properties,
so adding one is a decision, not an accident.

The text itself can still be anything a person typed - a puzzle name mostly, sometimes a person's name typed into the
site search (it searches puzzlers too). That is why searches for people are left out where we can tell (below) and why
the rows are deleted after 90 days.

## When a search is logged

| Where | Hook | Logged when |
|---|---|---|
| Site search, typing (web overlay, `/search` page, the apps' native search screen) | `SiteSearchResultsController` | the normalised text is not empty |
| Site search page rendered with `?q=` (no JavaScript, a shared link) | `SiteSearchController` | the same |
| Apps' native search screen opened with `?q=` | `NativeSearchController` | the same |
| Puzzle database (`/puzzle`) | `PuzzleSearch::loadPuzzles()` | the visitor changed the text in that request (`onSearchUpdated`) and it is a real term (`hasSearchTerm()`) |

The apps' native search screen asks the same `site_search_results` endpoint as the web overlay, so its searches are
`site_search` rows with platform `ios` / `android`.

**Never logged:**
- nothing typed (the empty state, only spaces);
- searches for people: the site search's Players type (asked for or answered - the Community page's "Search puzzlers"),
  a player code (`#ABC123`), the player pickers and the compare page's player search (they never call the recorder);
- in the puzzle search: a sort or filter change while a text stays, filters without a text, the starting view, a deep
  link's `?search=` (the site search's "Show all N puzzles" leads there - its text was logged on the site search),
  "Show more" (`PuzzleSearchItemsController`);
- the old header search (`GlobalSearch`) of app builds before the native search screen - a mixed puzzle + player
  search on its way out.

Type-ahead logs what was on screen at each pause (the site search's debounce, the puzzle search's 250 ms), so a word
typed slowly leaves its prefixes too. A chip click in the site search asks again for the same text and logs it again.
A consumer groups rows by text and time.

## Write path

`SearchQueryRecorder` builds a `LogSearchQuery` message from the request (locale, platform, signed in) and defers the
dispatch to `AfterResponse` - the search never waits for the write. `LogSearchQueryHandler` trims, cuts and persists
(the `doctrine_transaction` middleware flushes). Any failure is caught and logged: the first one in a worker process is
a warning (→ Sentry), every later one info, so a missing table during a deploy cannot send one Sentry event per search.

## Retention

`myspeedpuzzling:prune-search-query-log [days=90] [--batch-size=50000]` dispatches `PruneSearchQueryLog` per batch;
`PruneSearchQueryLogHandler` deletes rows older than 90 days with one native `DELETE … LIMIT` per batch (a genuine bulk
delete of rows nobody loads). Production cron on lily (to add by hand):

```
47 3 * * * docker compose exec web php bin/console myspeedpuzzling:prune-search-query-log
```

## Volume

Measured before building: under 8,000 searches a day - a few MB in 90 days, one small insert after the response.

## Export

`GET /internal-api/ai/exports/searches` ([internal-api.md "AI exports"](./internal-api.md#ai-exports)): `at`, `query`,
`locale`, `surface`, `resultCount`, `signedIn`, `platform` - the one export with free text, guarded by
`AiExportsInternalApiTest`.
