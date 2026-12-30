# Puzzle names, EANs and brand codes

One puzzle is sold under several names: an English (international) title plus Czech, German, Japanese… boxes, and
newer boxes of the same puzzle bring a new EAN and a new brand code. This document is the design of record for
storing, searching and showing all of them. The step-by-step build is in [implementation-plan.md](implementation-plan.md).
The interactive proposal with demos and the full review lives at https://claude.ai/artifact/2Jw17VQ8xrEPYa6cZ9mdNG
(private to Jan).

Status: **shipped** - phase 0, 1a and 1b on 2026-10-04; 1c-1 (old column unmapped, 5 trigram indexes dropped),
1c-2 + phase 2 (column dropped; names on pages, in search and SEO), phase 3 (names editor, change and merge requests
with names) and phase 5 (one input per code, canonical lists) on 2026-10-05, each checked on production before the
next. Data: the format-only codes cleanup ran on 2026-10-05 (1,175 EAN + 157 brand-code fields, undo file kept) and its
report went to moderators as 304 change proposals (12 more wait for a pending request); phase 4 is filed (45 merges,
54 splits, 3 main-title swaps, 529 language tags). The technical, certain proposals were approved at once (98 codes,
397 tags), the rest waits for moderators (`docs/TODO.md`). Decisions taken during delivery are listed at the end under
"Delivery decisions".

## Decisions (Jan, 2026-10-04)

1. **The main title is always the English title** when the box has one, otherwise the title printed on the box. It is
   the first line everywhere: lists, puzzle page, pickers, `<title>`, e-mails, share images, exports.
2. **A name in the viewer's language is a smaller second line** under the main title, only in lists, on the puzzle
   page, in pickers and in search results. Language = the page language; on English pages, a signed-in player's
   country language (a Czech player on `/en/` sees the Czech name). Guests get the page language.
3. **New names are moderated.** Moderators and admins apply their own at once (with an audit row). Every admin
   editor (change-request review, approval queue, moderator edit, merge review) is the full names editor: the main
   title in its own slot, "Make main title" on every other name, a language per name, edit and remove, and a warning
   when the main title does not look English. Players can add a name in another language through a change request or
   a merge request; the moderator can edit all of it before approving.
4. **Migration tagging:** existing alternative names with Czech letters get `cs`; the rest stay without a language
   until a change proposal tags them.
5. **SEO follows multilingual best practice** (locale copies are "crawled/discovered - not indexed" because only the
   interface differs, see `docs/features/seo/research-2026-09.md` §4.1).
6. **Codes:** one input per code in every form (the add form: one of each - see "Delivery decisions"); canonical lists in
   their columns; a search key for lookups.
7. **The add form stays compact and non-disturbing.** Extras are quiet links on label lines; nothing opens until tapped.
8. **No database triggers, functions or generated columns.** Everything that derives data lives in the app.
9. **Best match first** when a search term is typed; global search gets "Show all N results".
10. **Unapproved puzzles are first-class:** listable everywhere, including the add-form picker. "Waiting for approval"
    only says the puzzle is fresh.

## Data model

| Column | Type | Meaning |
|---|---|---|
| `puzzle.name` | varchar(255) | Main title. **Private-write**: changed only by `Puzzle::changeNames()` |
| `puzzle.name_language` | varchar(16), null | BCP 47 language of the main title when it is not English (a Czech-only brand). Null = English or not known |
| `puzzle.alternative_names` | jsonb, default `[]` | Ordered list `[{"name": "…", "language": "cs" \| null}]`. Within one language the first entry is the one shown |
| `puzzle.names_changed_at` | timestamp, null | Last change of any name: feeds the sitemap `lastmod` |
| `puzzle.search_names` | text, null | Folded search key of every name, built by the entity (below) |
| `puzzle.search_codes` | text, null | Folded search key of every EAN and brand code, built by the entity |
| `puzzle.ean` | varchar, null | List `"4005556147090, 4005555001997"`, `", "` separator: barcodes (a GTIN with a right check digit) as digits, leading zeros stripped; any other value exactly as typed (`EanList`) |
| `puzzle.identification_number` | varchar, null | Canonical list of brand codes: trimmed, upper case, each once, `", "` separator (`BrandCodeList`) |

`alternative_names` is a plain `Types::JSONB` array on the entity (no custom Doctrine type): arrays are compared by
value, so an unchanged list never causes an UPDATE. The entity exposes it as a value object:

```php
final readonly class PuzzleName { public function __construct(public string $name, public null|string $language) {} }

final readonly class PuzzleNames // ordered list
{
    public static function fromJson(null|string $json): self;   // raw SQL reads
    public function shownFor(string $language): null|PuzzleName; // base-language match, never a name without language
    public function union(self $other): self;                   // merges: keeps tagged + accented variants, survivor first
    public function diff(self $before): PuzzleNamesDiff;        // change requests apply as diffs
    public function matching(SearchQuery $query): null|PuzzleName; // "Matched: …" line
    public function legacyAlternativeName(): null|string;      // API v1 alternative_name: first cs name, else first
}
```

`Puzzle::changeNames(string $name, null|string $nameLanguage, PuzzleNames $alternatives, DateTimeImmutable $now)`
is the only way names change: trims, collapses whitespace, strips control characters, drops anything that folds equal
to the main title or to another name (keeping the accented and the language-tagged variant), caps form input at 20
names of 255 characters (a merge never throws on the cap), sets `names_changed_at`, rebuilds `search_names`.
`updateProductIdentifiers(EanList, BrandCodeList)` writes the canonical code lists and rebuilds `search_codes`.

## Search

**One fold, in PHP.** `SearchText::fold()` = apostrophes removed (`` ' ’ ‘ ´ ` ʼ ʹ ′ ‛ ＇ ``, before and after NFKC:
"Where's", "Where´s", "Wheres" are one name) + ICU `NFKC; [:Latin:] Latin-ASCII; Lower(); NFC` + control characters
removed + a combining mark with no letter before it removed (NFKC makes `˘ ¨ ¸` a space and a mark) + whitespace
collapsed. NFKC turns full-width `％＿＼４` into ASCII *before* escaping, Latin-ASCII handles
`Łódź → lodz`, `Straße → strasse`, `Ørsted → orsted`, non-Latin scripts stay as they are (half-width katakana are
normalised by NFKC). Postgres never folds puzzle text for search, so stored keys and queries cannot disagree.
`SearchText::VERSION` is bumped whenever the fold or the key format changes (it is informational - printed, never
stored; it also rebuilds the cached test database); then `myspeedpuzzling:rebuild-puzzle-search-keys` runs.
The command writes only the keys that changed (batches of 500, rows locked, safe to interrupt and re-run);
`--dry-run [--report=<csv>]` counts and lists what a run would change without writing (`GetPuzzleSearchKeyDrift`),
and lily runs it nightly with `--alert-on-drift` - a changed key logs a warning: a write went around the entity, or a
release that changes the keys was not followed by a run (`codes-help-and-check-digit.md`, "Rollout and safety").

**Keys** (stored with a leading and trailing newline so every whole-line match is a plain `LIKE`):

```
search_names = "\n" + fold(name) + "\n" + fold(alt1) + "\n" + … + "\n"
search_codes = "\ne:4005556147090\ne:4005555001997\nc:14709\nc:12000199\nc:147090\nc:120001997\n"
```

**Apostrophe key** (`search_names_apostrophes`, since `SearchText::VERSION` 4, feedback 2026-12-06): the fold makes
"Cat's" and "Cats" one name, so for a typed "Cat's" the many puzzles named just "Cats" (whole name, tier 5) buried
"Cat's Got Mail" (tier 4). The names holding an apostrophe are stored once more, folded with every apostrophe kept as
one plain `'` (`SearchText::foldKeepingApostrophes()`, `PuzzleSearchKeys::apostropheNames()`; null for most puzzles,
no index). It **only ranks**: when the typed text holds an apostrophe (`PuzzleSearchQuery::$apostrophe`), `score()`
puts the names holding it above every other match with the same tiers on top (11 whole name, 10 whole word, 9 starts
with it, 8 contains it); what matches and the counts stay the fold's, and without an apostrophe typed nothing changes.
Kept apart from `search_names` on purpose - its lines would make "cat" a whole word of "cat's" and reach the batch
lookups (`sqlNameLines()`, `nameSimilarity()`). A null key (before the rebuild) is the old order.

**Punctuation key** (`search_names_loose`, since `SearchText::VERSION` 5, feedback 2026-12-06): the fold keeps
punctuation, so it had to be typed as the name writes it - `spiderman` / `spider man` found nothing for "Spider-Man",
`mr bean` nothing for "Mr. Bean: Holiday", `rock roll` nothing for "Rock & Roll". The fold stays as it is
(`changeNames()` drops names that fold equal, and the events search, site-search tiers, the import's pairing and the
literal `%` `_` `\` searches depend on it); instead every name holding punctuation (anything but a letter, number,
mark or space) is stored once more without it, two ways - each run a space and dropped
(`SearchText::punctuationVariants()`, `PuzzleSearchKeys::looseNames()`: "Spider-Man" → `\nspider man\nspiderman\n`;
null for names without punctuation, 8,771 of 41,282 puzzles on the dev copy). Trigram index
`custom_puzzle_search_names_loose_trgm` (the condition's extra OR branch stays one BitmapOr, ~0.1 ms). The typed text
(3+ characters, `PuzzleSearchQuery::MIN_VARIANT_LENGTH`) is tried against it as typed when it has no punctuation,
else its own variants against it and against `search_names` ("mr. bean" finds "Mr Bean", "spider–man" finds
"Spider-Man"). These matches rank 5 / 3 / 2 (whole / starts / contains) after every tier of the typed text itself, so
a row that matched before keeps its rank. A text of punctuation only gives no variant (never `'%%'`). The marks
(`SearchHighlighter`), the "Matched: …" line (`SearchText::foldedContains()`), the add-form picker (Tom Select field
`loose`, `PuzzleChoicesBuilder::FORMAT_VERSION` 2) and the browser filters of the library / sell-swap lists and the
event-offers picker (`search_fold.js` `holdsLoosely()`, pinned to PHP by `SearchFoldParityTest`) follow the same rule.
The add-form picker and the three other puzzle pickers built like it (edit, a round's puzzles, report a duplicate) also find
punctuation typed that the name lacks ("mr." finds "Mr Bean"): `tom_select_punctuation.js`, Tom Select's `score`, below every
match of the text as typed. Tom Select looks for each word on its own, so words of one letter are not tried ("u.s.a" finds "USA",
never every name with a u, an s and an a).
The brand pickers do the same since 2026-12-28 (`BrandChoicesBuilder::SEARCH_FIELDS`, docs/features/brand-duplicates.md).
Not covered: words (`rock and roll` for "Rock & Roll").

EAN lines (`e:`) hold digits without leading zeros; brand-code lines (`c:`) hold letters and digits only. The tags
matter: 167 brand codes equal some stored EAN. A code that is not an EAN ("X002ROECA7") is a `c:` line, never folded
to digits.

**Check digit aliases** (since `SearchText::VERSION` 3, `codes-help-and-check-digit.md`): brands build their EAN from
their code and some print the EAN's check digit right after the code (Ravensburger "12 002 028 8" ↔ `4005555020288`),
so the code gets typed and stored both ways. `BrandCodeCheckDigit::aliases()` adds the other form of each 5-10-digit
numeric code as one more `c:` line - only when a valid barcode of the puzzle ends with the code's last 5 digits
(and, for a code stored with the digit, that digit is its check digit). The last two lines of the example above are
such aliases. Typed with or without the digit, the code is an exact (rank 6) match; the picker
(`PuzzleChoicesBuilder`) searches the same aliases. 8,734 of 41,282 keys gained one on the production copy.

**Query.** `PuzzleSearchQuery::fromUserInput()` folds, then escapes `\ % _`, then builds the patterns. An empty query after
folding means no text filter at all (browsing). Indexes: `custom_puzzle_search_names_trgm` and
`custom_puzzle_search_codes_trgm` (GIN `gin_trgm_ops`), created in the migration, mirrored in
`tests/bootstrap.php`, registered in `docs/database-indexes.md`.

| Rank | Match | Pattern |
|---|---|---|
| 6 | exact EAN or brand code | `search_codes LIKE '%e:4005556147090\n%'` (or `c:…\n`; a tag always starts a line) |
| 5 | a whole name | `search_names LIKE '%\nq\n%'` |
| 4 | a name holds it as a whole word, anywhere ("Puzzle Moment: Parrot" for "parrot") | a name or word starts with it (the two `LIKE`s of rank 3) **and** `search_names ~ '(^\|[^[:alnum:]])q($\|[^[:alnum:]])'` (the boundary only on a letter/digit edge of `q`) |
| 3 | a name or a word of it only starts with it ("Parrots") | `search_names LIKE '%\nq%'` or `LIKE '% q%'` |
| 2 | a name contains it | `search_names LIKE '%q%'` |
| 1 | part of a code (5+ letters/digits only) | `search_codes LIKE '%q%'` |
| 0 | an artist's or a box's name contains it | `artistTest()` / `boxTest()` |
| below 0 | word by word (next section) | `PuzzleTextSearch::wordsTest()` |

**Word by word** (Jan, 2026-12-23): "summer time" found the puzzle, "summer time 500", "summer time trefl" and "summer
time 37533" found nothing - on production 8,664 of 34,473 searches of several words in 90 days had no result, about
2,200 different ones held a brand's name. `PuzzleSearchWords` splits a text of 2-8 words (`PuzzleSearchWord` = the
patterns of one), one more OR branch of `condition()` finds a puzzle when

- **every word** is in a name (also the punctuation key), the brand, the piece count, a code (whole, or a part from 5
  letters/digits) or an artist's name, **and**
- **at least one word** is the brand, the piece count or a code. Words of a name alone, in another order, are no match
  here ("rome (italy)" is no search for "Romeo (Italy)"); they are tried only when nothing was found at all ("time summer" →
  "Summer Time"), and after them typing mistakes: `docs/features/site-search.md` "Nothing found as typed".

Rules of a word: 1-2 letters match the start of a word of a name and a whole word of a brand ("of" is not in "sofa");
the brand by the start of any of its words or of its name written as one word ("cobblehill"), never by a part inside
("sand" is not in "Bits and Pieces"); a number with its unit ("500 pieces", "500pcs", "500 dílků", "500ピース",
`PIECES_UNITS`, the last word may be the start of one: "500 pie") is the piece count only, also alone; "1,000" = 1000.
**A number is a piece count only as a whole, a brand starts from 3 letters**: guessing "1" → 1000 while somebody types
made "wasgij 1" and "puzzle 1" list every 1000-piece one, and the API sorts by the most solved. For the same reason the
generic words of brand names ("the", "puzzle", `GENERIC_BRAND_WORDS`) and 1-2 letters do not count as the brand of the
second rule, they only go along. Codes and artists keep the secrecy rule (`codesPublic()`).

These rows rank after everything the whole text matches, by the longest run of neighbouring typed words a name holds
(`PuzzleSearchStretch`): whole name, whole words, part - "Summer Time", "Summer Times: The Stone Bridge", "Timeless
Summer" for "summer time 500". No new key or index: brands are folded by Postgres in the query. Folding all ~2,650 of them takes 10 ms on production, so a
statement first asks which names hold the letters of the word in their order (`mayHoldLetters()`, 1.4 ms; a name that is not
plain ASCII is always folded). Measured on the dev copy (49,482 puzzles, page query of searches of several words): median
7 ms, p95 15 ms (14 / 27 ms before `mayHoldLetters()`).

**A brand alone** (Jan, 2026-12-23): "ravensburger" found 6 puzzles - two named so and four with "RAVENSBURGER" typed into
their brand code field - while "ravensburger 500" found two thousand. In 90 days about 1,300 searches were nothing but the
whole name of a brand. A text of one word (3+ characters, no number) that is the **whole name** of a brand now finds the
brand's puzzles too:

- The whole name is compared as one word of letters and digits, with or without a generic ending or "the"
  (`PuzzleSearchWord::wholeBrandNames()`): "trefl", "cobblehill", "m.i.c.", "buffalo" = Buffalo Games, "villager" =
  Villager Puzzles. **Never the start of a name**: "rave", "colo" and "happ" are words of names, half typed - they would
  list thousands of puzzles nobody asked for. The site search's Brands group offers the brand while its name is typed.
- Of several brands named so (Arrow Puzzles and Arrow Games, an unapproved double) the one with the most puzzles. One brand
  and not a list: for a list the planner expects ten brands' puzzles behind every word and reads all of `puzzle_statistics`.
- They rank last (-1), after names, codes, artists and boxes - "king", "disney", "sunset" are words of many names, those lead.
  A sort by anything else (API v1's default is the most solved) mixes them, as it does every match.
- The brand's own name is **no code** of its puzzles (`isNamedLikeItsBrand()`, `SiteSearch::isCodeOfAny()`): it no longer lifts a
  puzzle to rank 6 or 1.

Cost (dev copy, page query): a word that is no brand +1-2 ms, all 6,543 puzzles of Ravensburger 25 ms. No row lost.

One SQL fragment class next to `HiddenPlayers` (`PuzzleTextSearch::condition('p')` / `::score('p')` + params) is used
by `SearchPuzzle` (page, count, EAN lookup), `GetMarketplaceListings`, `FindPuzzlesByExactEan` and
`GetMultiscanCandidates`. Ordering: `best-match` (rank, then most solved) is the default whenever a term is typed;
other sorts stay selectable. Global search shows the best 15 and links "Show all N results" to `/puzzle?search=…`.
API v1 gets `sort=best-match` as an addition; its default is unchanged.

Ranks 4 and 3 were "a name starts with it" / "a word starts with it" until 2026-11-11: "Parrots" and "Parrot Tropics"
(0-1 solves) then came before "Puzzle Moment: Parrot" (900+ solves) - a player's feedback. Since then a whole word anywhere
is one rank, ordered by the most solved. The regex runs only on rows the `LIKE` already matched (the index serves the
condition only, as before); measured on the dev copy (41,282 puzzles, page query): "a" 14 → 15 ms, "pu" 6 → 9 ms,
"parrot" 0.5 → 0.6 ms.

Barcode scans are exact (`e:` whole line): today's loose substring hits (192 codes on dev, mostly wrong puzzles) end.

Benchmarks (dev copy of production, 62,501 names incl. 20,000 synthetic, median of 5, full catalogue page query):
"a" 333 → 49 ms, "cat" 33 → 12 ms, browsing 201 → 45 ms, "van haasteren" 15 → 8 ms, selective terms ≤ 1 ms.
Barcode exact 0.3 ms, brand code 0.16 ms, partial EAN 3.8 ms.

## Display

- First line: `puzzle.name`, always.
- Second line: `PuzzleNames::shownFor($language)` where `$language` comes from `PuzzleNameLanguage` (page language;
  on English pages a signed-in player's country language from a small country → language map). English pages for
  guests have no second line. Rendered by one partial `puzzle/_name.html.twig` (with `lang` attribute).
- Surfaces with the second line: catalogue/search cards, library-like lists (`_puzzle_library_item`, sell/swap), global
  search, multiscan rows, pickers, the add recap, the puzzle page header. Everything else (≈50 queries, 83 templates)
  shows the main title, which is correct under decision 1.
- Search results add "Matched: …" when the match came from a name that is not shown (`PuzzleNames::matching()`).
- On the list cards (puzzle database, library lists) the second line is one line cut with an ellipsis (2026-12-07,
  `docs/features/puzzle-search-filters.md` "The card").
- Puzzle page: "Also known as" (every name, language named by Symfony Intl in the page language) in the **Details block
  that signed-in players see** and in the guests' "About this puzzle". Players add names through the names editor of "Suggest a change".
- E-mails, share images, data export: main title only (e-mails render async without a page language; the share image
  font has no CJK glyphs).

## SEO

Hreflang and canonical are already right and stay: self-canonical per locale, reciprocal alternates, English
x-default, never noindex a locale copy. Localized names are the local content these copies lack.

| Where | Czech page of a puzzle with a Czech name |
|---|---|
| `<title>` | `Ravensburger Circle of Colors: Seashells (Kruh barev: Mušle) – puzzle 500 dílků`; the ` – MySpeedPuzzling` suffix is dropped on puzzle pages (Google shows the site name separately) |
| H1 + second line | main title, then `<span lang="cs">Kruh barev: Mušle</span>` |
| Meta description | Czech sentence naming both titles |
| "Also known as" | every name on every language version |
| Product JSON-LD | `alternateName` = other names; valid EANs only, padded (block renders only with marketplace offers today) |
| Sitemap | `lastmod` = latest of added, approved, last solve, `names_changed_at` |

Unapproved puzzles are treated like any other (decision 10). This only differentiates puzzles that have a name in
that language (1,229 today, growing); the "locale experiment" in the SEO research remains the lever for the rest.
Measure index coverage per language in Search Console for 6–8 weeks after the display phase.

## Writing names and codes

Every writer goes through the entity methods (nine paths): `AddPuzzleHandler` (add form, multiscan quick-add),
`Puzzle::correctNewlyAdded()`, `AddPuzzleToCompetitionRoundHandler`, `ApprovePuzzleHandler` (approval queue),
`PuzzleRecordUpdater` (change-request approval + moderator edit page), `ApprovePuzzleMergeRequestHandler`,
`LinkEanToPuzzleHandler`. Raw SQL never writes names or codes (the Ravensburger Puzzle Month runbook `INSERT` leaves
keys empty on purpose - a hidden placeholder must not be searchable; the reveal goes through a change request).

- **Merge requests** ("Report duplicate", the approval queue's "merge into duplicate", internal API): the reporter
  may say which language each reported puzzle's name is in ("this record is the Czech box"). Optional, one language
  per reported puzzle, stored on the merge request as `reported_name_languages` (jsonb map puzzle id → language).
- **Merge review** (admin page and internal API approve): the full names editor, prefilled with the union: the
  survivor's main title, then every other name of all puzzles, with each merged puzzle's main title as an other name
  in the language the reporter gave. The moderator picks the main title, sets or corrects languages, edits or removes
  names, then approves. Without edits the automatic union applies (tagged and accented variants win). Codes union as
  today. The audit snapshot holds the list. Internal API approve accepts `mergedName`, `mergedNameLanguage` and
  `mergedAlternativeNames` (optional; default = the automatic union with the reporter's languages).
- **Change requests**: a player can add a name in any language, re-tag, edit or remove names, or propose a different
  main title. Stored as `proposed_alternative_names` / `original_alternative_names` (+ `proposed_name_language`);
  the moderator edits any of it in the review, and approval applies the result as a **diff** against the original,
  never as a replacement.
- **Stale forms:** every full-record form (moderator edit, change-request review, approval detail, merge detail)
  carries a record version (hash of names, codes, pieces, brand, image) and refuses a stale save. Messages that change
  a puzzle implement `SerializedByLock` keyed by puzzle id.
- **History and audit logs** (`puzzle_moderation_decision`, `puzzle_merge_audit`) keep old `alternativeName` strings
  forever; readers handle both shapes.
- **Adding a name** goes through "Suggest a change" (its names editor; touching nothing else = a names-only change
  request). The separate "Suggest another name" entry, its rate limit and kill switch `PUZZLE_NAME_SUGGESTIONS_PUBLIC`
  were removed 2026-10-06 (Jan: one place for changes); moderators add names through "Edit puzzle".

## Considered and rejected

- **`puzzle_name` table:** slow on short and broad searches (GROUP BY over many hits; "a" 592 ms), needs a join or a
  second query in every list.
- **Trigram expression index over the JSON / generated columns / triggers:** expression recheck is slow on broad
  searches; generated columns freeze the types of the columns they read and rewrite the table under lock; triggers and
  SQL functions are non-app surfaces (decision 8).
- **JSON or array columns for codes:** would change every read query for no search gain.
- **Editions** (pairing a name, EAN and brand code per box): players rarely know the pairing and nothing needs it yet;
  the JSON shape leaves room for an `edition` key.

## Delivery decisions

Taken by the delivering agent where the plan left room (2026-10-04 onwards).

- **Phase 0 - picker option HTML is escaped in PHP** (`PuzzleChoicesBuilder`, `htmlspecialchars` like
  `BrandChoicesBuilder`), not by a Twig partial per option: one render per option cost ~25 ms on Ravensburger's 6,000
  puzzles. The picker's Tom Select renderer escapes every option that does not come from the server (typed new
  brands/puzzles, also when a refused form comes back). Organisers adding puzzles to a round get their own
  competition's secret puzzles (`?competition=`, `COMPETITION_EDIT`); nobody else does. Code matching: a part of a
  code only from 5 letters/digits, shorter terms match a whole code only (`PuzzleCodeSearch`).
- **Phase 0 - two stored XSS sinks outside the plan fixed with it:** stopwatch milestone labels (player names) and the
  toast body (multiscan puts a puzzle name into it) are rendered as text.
- **Phase 1b - the puzzle query object is `PuzzleSearchQuery`** (`SearchQuery` already exists for the players search).
- **Phase 1b - code patterns without the newline before the tag** (`%e:…\n%`, `%c:…\n%`): a line holds no colon after
  its tag, so the tag always starts a line and the patterns match the same rows - but the trigram index no longer reads
  the posting lists of the tag letter, which is in nearly every key (exact EAN 67 → 43 index pages).
- **Phase 1b - the barcode lookups** (`allByEan`, `FindPuzzlesByExactEan`, so multiscan) ask the index for a code line
  ending with the number (`search_codes LIKE '%4005556147090\n%'`) and check the whole `\ne:…\n` line on the rows it
  finds (`strpos`): the same rows as `LIKE '%e:…\n%'`, 34 index pages instead of 43 - as cheap as the old substring
  lookup on `ean`, which was not exact.
- **Phase 1b - only the tests a query has**: `PuzzleTextSearch` leaves out the test of a pattern the query has none of
  (instead of binding NULL), and a part of a code (5+) covers the whole-code tests in the WHERE condition, so those are
  left out there (one bitmap index scan less; the score keeps them for tier 6).
- **Phase 1b - sort state**: the catalogue's `sortBy` URL/live prop is what the visitor picked (null = nothing). Without
  a pick the best match applies while a term is typed, the most solved otherwise; a pick stays until another one (also
  when the term is cleared); "Best match" is offered only while a term is typed and is no pick without one. The shared
  first-page cache still serves only the term-less most-solved view (unchanged key).
- **Phase 1b - "Show all N results"** in the header search is shown whenever it found a puzzle (also when all of them
  are among the 15): it leads to the catalogue with its filters.
- **Phase 1b - the browser fold** (`assets/search_fold.js`) carries ICU Latin-ASCII as a table of the Latin letters it
  does not reduce by dropping accents (Ł, ß, ø, æ, đ, þ... 351 letters, generated against PHP's ICU 72: all 286,719
  defined code points fold alike); `tests/SearchFoldParityTest.php` pins every Latin letter and a corpus. A typed
  text also matches a code without its separators ("RB-1000" finds `c:rb1000001`, only on code lines) besides the
  barcode without leading zeros. Dead `puzzle_filter_controller.js` and `wjpc_filter_controller.js` went with the
  attributes they read.
- **Phase 1b - fold version 2** (production data: `´` in 25 names became a space and a stray accent, curly
  apostrophes kept "peggy’s" apart from a typed "peggy's"): apostrophe look-alikes are removed before and after NFKC,
  and a combining mark at the start or after a space goes. Names differing only by an apostrophe now fold equal and
  `PuzzleNames` keeps one of them - intended, they are one name. The browser fold mirrors it (all 286,719 code points
  alone, between two letters and after a space fold alike; PCRE still counts U+180E as a space, so the browser does).
  `myspeedpuzzling:rebuild-puzzle-search-keys` runs after the deploy.
- **Phase 1b - picker fields:** options carry `name` (main title), `names` (the other names), `codes` (EANs + brand
  codes as stored) and `piecesCount`, searched with weights 3 / 2 / 1 / 1 (`PuzzleChoicesBuilder::SEARCH_FIELDS`).
  Tom Select's scoring (@orchidjs/sifter) divides a typed word's length by the field's length, so one field of every
  name ranked a five-name puzzle below a one-name puzzle of the same title; separate fields rank them alike
  (`PuzzlePickerRankingTest` runs the real library). `name` marks a server-built option for the escaping renderer,
  as it already did for brands. Blue-green: options keep the old joined `search` text for one more release (not in
  `SEARCH_FIELDS`) and the renderer trusts `search` too, so a page of either release works with options of the
  other; phase 1c drops both.
- **Revalidated by ETag (2026-11):** `puzzle_by_brand_autocomplete` answers the public list (no `competition`, or not
  granted) with an `ETag` and `Cache-Control: private, no-cache`; a browser asking again with `If-None-Match` gets a 304
  without the list being read or built (Ravensburger: ~7 MB of JSON, ~100 ms). The ETag = `PuzzleChoicesBuilder::FORMAT_VERSION`
  + release (`SENTRY_RELEASE`) + `SearchPuzzle::brandFingerprint()` (content hash of every column the list reads of
  every puzzle of the brand + how many are hidden / hide their picture at `:now`, so a reveal changes it) + locale +
  `PuzzleNameLanguage::forViewer()`. Never `max-age`: a puzzle just added must be in the next form. The organisers'
  variant (secret puzzles, round membership) gets no ETag. **Bump `FORMAT_VERSION` whenever `build()` answers
  differently for the same puzzles.** Caddy's `encode` makes it `"…-gzip"` and strips that from `If-None-Match` again.
- **Phase 1b - approval queue duplicates** compare barcodes through the search keys (leading zeros aside; junk in the
  EAN column no longer matches junk) and every name against every name; the statement got faster (28-48 → ~19 ms).
- **Phase 1b - library lists** select `search_names` + `search_codes` in place of `ean` + `identification_number`
  (nothing else read those two there); lend/borrow lists have no filter and render no `data-search`. Since 2026-12-29 the
  brand is a line of the key too, here and in the statistics' own search. A brand and a name typed together ("trefl lake")
  are looked for only when no row holds the typed text as it is (`brandAndRest`, `PlayerSolvedPuzzles::searchMatcher()`).
- **Phase 1b - the wishlist list query** reads the two key columns and is ~4 % slower on the heaviest wishlist
  (655 items, 9.7 → 10.1 ms, same plan); accepted - folding the names per item in PHP would cost far more.
- **Phase 4 - filing in waves, high confidence only:** the research (2026-10-05, production read-only) found 407
  high-confidence language tags of the 554 untagged names, 3 main-title swaps (the English title is the other name),
  54 jammed-name splits and 45 language-duplicate merges. They are filed through the internal API in waves of about
  100 (merges, splits and swaps first, then tags) so the moderation queue (120-250 items a month normally) is not
  flooded; medium/low-confidence rows (111 names spelled the same in Czech and Slovak, 22 without a clear language) are
  not filed in the first round. Every filing re-reads the puzzle first; puzzles with a pending request are skipped and
  listed. Nothing is approved by the delivering agent.
- **Phase 1c-1 - the old column is unmapped, not kept mapped:** `doctrine:schema:validate` (CI's migrations job) fails
  on a column the mapping does not know, and the contract's fallback (keep it mapped, never written) would have made
  the 1c-2 drop break the 1c-1 containers still serving (every puzzle SELECT and INSERT lists mapped columns). So
  `CustomIndexFilteringPostgreSQLSchemaManager` leaves `puzzle.alternative_name` out of the introspected columns
  (`UNMAPPED_COLUMNS_AWAITING_DROP`), like it leaves out `custom_` indexes: validate passes, `migrations:diff` does
  not want the column gone, and 1c-2 writes its `DROP` by hand and removes the entry.
- **Phase 1c-1 - overlap copy:** appended at the end of the list (the list's order and what it shows stay as they
  are), compared like the 1a backfill; a copied row keeps its old search key until
  `myspeedpuzzling:rebuild-puzzle-search-keys` runs (Postgres never folds). `GetPuzzleOverview::byEan()` (only tests
  called it, `ean LIKE`) was removed. The picker options lost the transitional `search` key, the picker trusts `name`
  only.

- **Phase 2 - two languages, one service** (`PuzzleNameLanguage`): `forViewer()` = the page language, on `/en/` the
  signed-in player's country language (`Value\CountryLanguage`, only countries with one clear language; English and
  multilingual countries have none); `forPage()` = the page language only, for `<title>`, meta description and
  JSON-LD, so every guest of one URL gets the same HTML. The profile is the one `UserLocaleListener` loaded already.
- **Phase 2 - Norwegian:** `LanguageTag::base()` reads `no` as `nb` (Norway maps to `nb`), the stored tag stays as
  given (`normalize('no')` = `no`), so "Also known as" still names what the moderator picked.
- **Phase 2 - the partial `puzzle/_name.html.twig` renders only the lines under the main title** (second line,
  "Matched: …"); every surface keeps its own markup for the main title. Second line = `PuzzleNames::shownUnder()`
  (shownFor, unless it folds equal to the main title). Lines are `span` by default (valid inside links and buttons);
  multiscan rows truncate them like the title. "Matched" highlights the typed words like the main title does.
- **Phase 2 - puzzle page:** the second line sits inside the H1, right under the main title span (the H1 stays
  inline with "500 pieces · Brand" after it), so a Czech page's H1 holds the Czech name too. "Also known as" lists
  every name as "name · language" (`LanguageTag::displayName()`: Symfony Intl, a tag Intl has no locale for = base
  language + region/script/variant in brackets; untagged = "language not set" with `lang=""`) in the Details block
  for signed-in players and in the guests' "About this puzzle" - once per page. The ` – MySpeedPuzzling` suffix is a
  `title_suffix` block in `base.html.twig` (`og:title` / `twitter:title` reuse it); only the puzzle page empties it.
- **Phase 2 - meta description:** no new variants - `%name%` becomes
  `puzzle_detail.meta.name_with_local_name_description` ("Main / Local", Japanese "Main／Local"), so both description
  sentences and the Product description get it. Not "Main (Local)" like the title: the description puts
  "(500 pieces)" right after the name.
- **Phase 2 - structured data escaping:** every JSON-LD value in every template goes through the `json_ld` filter
  (`JsonLdTwigExtension`: `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`). Names are player-typed, and
  `json_encode` left `<!--<script>` alone - the HTML parser then swallowed the rest of the page into the script element.
  Ordinary data comes out the same, `& ' "` as `\u` escapes.
- **Phase 2 - GTINs** (`EanList::gtins()`): every stored code with a right check digit, EAN-13 / UPC-A as `gtin13`
  (13 digits, a UPC-A with its preceding zero as schema.org's `gtin13` says), EAN-8 as `gtin8`; one value as a string,
  several as an array. Only 8 and 11-13 significant digits: the field also holds ISBN-like and catalogue numbers
  (171 ten-digit values on production), and padding those would pass every tenth by chance; an EAN-8 starting with 0
  (7 digits stored) is GS1's restricted circulation range, never a GTIN.
- **Phase 2 - cache:** `initial_puzzles_v5` (`PuzzleSearch`) - `PuzzleOverview` gained `nameLanguage`, and an old
  container reading a new entry (Redis is shared across blue-green) fails on the unknown property.
- **Phase 2 - picker label:** `main <small lang="xx">(local)</small>` in every locale from the viewer language
  (replaces the Czech pages' rule that put the other name first). Puzzles without a name in that language cost no
  fold, so Ravensburger's 6,000 options stay as cheap as before.
- **Phase 1c-2 - the column drop** (`Version20261005001318`, hand-written: the column was hidden from the schema
  tools, so `migrations:diff` could not see it) rides with the phase 2 release; the transitional column filter in
  `CustomIndexFilteringPostgreSQLSchemaManager` went with it. The same two-release pattern (unmap + hide, then drop)
  is the way to remove any column under blue-green deploys.

- **Phase 3A - the names editor** (`templates/puzzle/_names_editor.html.twig`, `names_editor_controller.js`,
  `PuzzleNamesType`): rows are renumbered 0, 1, 2... after every add / remove / swap / split, so the list is saved in the
  order shown (Symfony's collection would otherwise keep the old keys' order). The "does not look English" warning
  (a letter outside ASCII) shows only while the main title has no language - choosing "The box has no English title"
  answers it. "Make main title": the old main title takes the row's place in the main title's language (a "Set its
  language" note when it has none), the promoted name's language becomes the main title's unless it is English. A
  language tag outside the curated list (`pt-BR`) is offered on the name that has it and moves with "Make main title".
- **Phase 3A - stale forms:** `PuzzleRecordVersion` = the first 16 hex of sha256 over the whole record (names with
  languages and order, brand id, pieces, codes, stored image); `null` = not checked (internal API, a form rendered by
  the release before). The change-request read model computes it from the stored image, not the embargo-masked one.
  `PuzzleChangedMeanwhile` extends `UnprocessableEntityHttpException` instead of `#[WithHttpStatus]`:
  `UnwrapHttpExceptionMiddleware` hands only HTTP exceptions to the caller as themselves.
- **Phase 3A - locks:** `EditPuzzle`, `ApprovePuzzle`, `ApprovePuzzleChangeRequest` (gains `puzzleId`, checked by the
  handler, looked up by the internal API), `ApprovePuzzleMergeRequest` (the survivor only - the middleware takes one
  key; the merged puzzles are deleted by the merge), `LinkEanToPuzzle` and `AddPuzzle` (corrects the puzzle it added).
- **Phase 3A - transition:** `PuzzleRecordFormType` option `names_editor` (moderator edit on, change-request review
  still on the single fields until 3B switches it); `PuzzleNames::withLegacyAlternativeName()` goes with the last
  single-field form.
- **Phase 3B - a change request proposes the names as one part:** `proposed_alternative_names` (the whole list, cleaned
  like the puzzle stores it next to the proposed main title) and `proposed_name_language` are proposed together; null
  list = the names are no part of the proposal (then the language is not either). `original_*` are snapshotted on every
  new request (also EAN links). A list differing only in order is no change.
- **Phase 3B - the review applies the reviewer's list as a diff** against the puzzle's names read in the same request as
  the form (`ApprovePuzzleChangeRequest::$reviewedFrom`); the record version the form carries refuses the save when they
  changed since the page was rendered, so the base equals the rendered list whenever a save goes through - no extra
  hidden field. The internal API approve corrects a proposal with `alternativeNames` / `nameLanguage` (selected fields
  only), applied as a diff against the list when filed, like the proposal itself.
- **Phase 3B - "Suggest another name"** (removed 2026-10-06, merged into "Suggest a change"): a fold-equal name the puzzle has without a language is tagged instead of added;
  a fold-equal main title or tagged name is refused ("already has this name"). A moderator's or an admin's name is their
  direct edit (`puzzle_edited` decision, history shows it) and the page refreshes; the rate limit (10 a day) counts
  players only and every valid submit (also a refused known name). Allowed while other proposals are pending - names
  apply as diffs. The modal lists the names the puzzle has, so nobody suggests one again.
- **Phase 3B - the legacy single name fields of the record form are gone** (`PuzzleRecordFormType` always has the names
  editor; option `names_editor` removed). `PuzzleNames::withLegacyAlternativeName()` went with the approval queue's single
  field (release R3) - every moderator form, the approval detail included, saves the whole list from the names editor.
  `PuzzleNames::legacyAlternativeName()` stays only for the reads of the one name of old: API v1 `alternative_name` and
  the internal API merge queue's `alternativeName`.
- **Phase 3C - the merge review is a Symfony form** (`PuzzleMergeReviewFormType`) posting back to the detail page, so a
  refused one (record version, invalid names) comes back with what was typed; the raw-field admin `/approve` route is
  gone. Its names start from `PuzzleMergeNames::forReview()`, the same rules as the automatic union. The editor's list
  is final: a main title typed over is gone unless moved to the other names first; the internal API without
  `mergedAlternativeNames` keeps the union.
- **Phase 3C - reported languages** are stored as base languages keyed by the lower-case puzzle id. The reporter's
  language of the survivor's own title prefills its `nameLanguage`; a language the merge derives for the main title is
  never `en` (null = English).
- **Phase 3C - where the reporter says it**: "Report duplicate" has both selects behind a quiet "Are they boxes in
  different languages?" link (the duplicate's language only when the report names one duplicate); the approval
  queue's merge asks for the new puzzle's language next to each merge button (Twig `puzzle_name_language_choices()`).
- **Phase 3C - add form**: "+ name in another language" and its rows show only while a new puzzle is typed
  (`newPuzzleExtra` targets of `time_form_autocomplete_controller.js`); rows left under an existing puzzle are ignored
  and never block a save. The stopwatch's save page is the same form, so it has the link too; the competition-round form
  and multiscan keep one name.
- **Add form - the main title's language (2026-12-15, a moderator's request):** a new puzzle whose box has no English
  title took a second step ("Suggest a change") to say its name is German. Under the puzzle field the form now has the
  names editor's quiet link "No English title on the box? Set its language" with the same select (`nameLanguage`, empty =
  English or not known), shown only while a new puzzle is typed, open again after a refused submit; `AddPuzzle` carries it
  with a null default, so multiscan and the others stay as they were.
- **Language pickers keep the language readable while focused (2026-12-15):** Tom Select's search input has a 7rem
  minimum, which cut "Italian" to "I." on a phone. In `.language-select` it is only a caret until something is typed; then
  the typed text takes the line (`:placeholder-shown`, so the picker's placeholder is blank and never removed).
- **Phase 3 review - names never hold anybody up**: a pending change request holds the fields it changes for the internal
  API only (409 - there a pending merge request holds every field too), players suggest any field at any time; the names
  (main title, its language, other names) hold nobody, so several names proposals may wait at once next to full ones (`GetPendingPuzzleProposals::locks()`,
  docs/features/puzzle-approvals.md "Several proposals at once"; the puzzle page's "pending" badge still shows every
  one). A "Suggest a change" opened before another proposal was filed still files names.
- **Phase 4 - no free-text note on filings:** neither change requests nor merge requests have a reporter comment, so
  the filings carry none; moderators judge from what the review screens show (the names diff with languages, the
  merge review's names editor with the reported languages and its "not English" warning, the shared codes). The
  research notes stay in the filing log. A merge's main title and survivor are chosen at approval, as for any merge.


- **Phase 5 - only barcodes are normalised:** `EanList::fromStored()` / `fromInputs()` (one parser for the stored
  value and the forms' inputs) write a number in its canonical form (digits, leading zeros stripped) only when its
  digits as typed are a GTIN - EAN-8, UPC-A, EAN-13, GTIN-14, or 11 digits (a UPC-A as the catalogue stores it) - with
  a right check digit, and `display()` can show it as printed again (`isBarcode()`); a dash, a dot or another mark
  inside it counts as print only from 12 digits on (`isBarcodeAsTyped()` - Eurographics' "6000-5533" has a fitting check
  digit and is a catalogue number). Every other number stays exactly as typed ("6000-5468", "12 556 2", "04512",
  "4795/4", "№ 14114", a 13-digit typo): its digits may be a catalogue number, a misread or a typo, and only a person can
  tell. Parts with a letter ("X002ROECA7", "N/A") are `junk()`, kept verbatim - no NFKC, no case folding ("None" and
  "NONE" are two values). Only whitespace, control and format characters at either end of a part go (5 production brand
  codes start with U+200E, which Symfony's form trim strips - without it a no-change save rewrote them), and full-width
  digits are read as digits. Everything keeps its place in the list (not the junk at the end, as first planned - keeping
  the order is what makes a rewrite lossless), each code once - barcodes by their digits, anything else by its text.
- **Phase 5 - display** pads a stored barcode of 7 digits (an EAN-8 whose leading zero was stripped) to 8 and one of
  11 (UPC-A) to 12 when the check digit is right; anything else as stored. Not every length the review suggested: a
  padded 10-digit or 5-digit number would turn ISBN-like and catalogue numbers whose check digit happens to fit (one in
  ten) into fake barcodes on the page - and the cleanup never strips zeros a display could not show again
  ("007346037677" stays).
- **Phase 5 - writers never rewrite in passing:** `Puzzle::updateProductIdentifiers()` keeps the stored string of a list
  when the new list has the same codes in the same order (`equals()`), so a name suggestion, a field not approved or an
  EAN link leaves the other list as it is - no incidental upper-casing, no phantom change in the history. Only the
  cleanup writes canonical forms of unchanged lists (`canonicalizeProductIdentifiers()`).
- **Phase 5 - brand codes:** stored in upper case, each once by the whole code ("12-345" and "123-45" are two codes -
  search may ignore the dash, storage never), shown as typed (`display()`; a cleaned list is upper case anyway).
- **Phase 5 - the cleanup** (`myspeedpuzzling:canonicalize-puzzle-codes`, `PuzzleCodesCleanup`) writes a field only when
  `isFormatOnlyChangeOf()` holds (every stored part stays one code in its place - a barcode's spaces, dashes and leading
  zeros, separators, whitespace around parts, a duplicate, a lone "-"; for brand codes also case and inner whitespace)
  and the code search key stays byte for byte. A comma right between two digits ("15,427", "482,239") is no separator for
  sure - a thousands separator or two codes - so such a field is reported as it is (`comma_between_digits`) and never
  written; between two barcodes ("4005556147090,4005555001997") it is the separator. Words in the brand codes ("Clementoni", "N/A") and codes with words in
  them ("Article 30226", "UPC is 0045622965214" - a letter word of 3+ with a lower-case letter, or a lower-case word
  between spaces; "rb-500-001", "1183pz" are no words) are reported and their field is never written. `--write` needs
  `--undo=<path>` of a new file (an existing one is refused - a re-run would otherwise wipe what an interrupted run
  saved; use a new path per run): every written field with its value before and after (`\N` = NULL), appended by each
  batch before it commits.
- **Phase 5 - the report proposes, it never deletes a code:** all rows of a puzzle carry one proposal (EAN and brand
  codes). A part of the EAN field with a letter, a catalogue number or a number that is no barcode moves into the brand
  codes (after the existing ones, once); only words and placeholders without a digit ("None", "N/A", "Vintage") are
  dropped. Ravensburger's misread (`45555…`) and its code typed without the first 4 (`005556195145`) get the full code;
  a barcode length with a wrong check digit and a brand code with words in it stay as they are - a person with the box
  rewrites them (their `proposed` is no fix). Cells starting like a formula get a `'` (names are typed by players).
- **Phase 5 - a change request stores the code lists canonical** and only when they differ from the puzzle's
  (`proposed_ean` null = not proposed, `''` = every code removed - an empty list in the form or `[]` in the internal
  API). Requests filed before keep whatever the form had. The puzzle messages carry `EanList` / `BrandCodeList`
  objects: none of them is routed to the async transport.
- **Phase 5 - caps:** at most 10 inputs per list (`FORM_MAX_CODES`, the most any puzzle has is 3), each list within the
  column's 255 characters. The merge review is not capped - its inputs start from the union of every reported puzzle's
  codes, and the merge adds every code of the merged puzzles either way.
- **One rule for a new code (2026-10-06):** `EanList::invalidCodes()` is the only check, used by every place a code
  comes in - the add form (new puzzle), "Suggest a change", the moderators' edit, approval and change-request forms, a
  round's new puzzle, the merge review (codes the reviewer adds; the reported puzzles' own pass), the internal API and
  multiscan's link / quick add (`isAcceptedNewCode()`). A new code is accepted only when the storage parser would store
  it as a barcode (`isBarcodeAsTyped()` - "6000-5533" is a catalogue number, refused) and `Ean` takes it (no GTIN-14
  with another indicator), never the Ravensburger misread (its full code suggested). The value is split like a stored
  one (`,` `;` `|`, then `/`), so several codes pasted into one input are fine. Codes a puzzle already carries pass.
  The merge review also refuses a merged list longer than the column (the approval would fail in the database).
- **Phase 5 - internal API:** `ean` / `identificationNumber` (change requests) and `mergedEan` /
  `mergedIdentificationNumber` (merge approve) take a list of codes as well as the comma-separated string - same keys,
  additive. A list of blank entries only is a `400` (only an explicit `[]` removes every code), so is a value or a list
  longer than the column. API v1 `ean` shows every barcode as printed (`display()`), `", "`-separated.
- **Phase 5 - blue-green:** a form rendered by the release before posts one text field per list (`ean`,
  `puzzleEan`...); `CodeListType::acceptLegacyFields()` reads it as the inputs of the list for one release, so a page
  opened before the deploy keeps its codes (without it the form fails on the unknown field and comes back with the
  codes emptied - a moderator re-saving it would remove them). Removed on 2026-10-05, once a release had passed.
- **Phase 5 - display:** the puzzle page's Details and "About this puzzle" list each code on its own line; the meta
  description names the first EAN as printed; Product JSON-LD `sku` / `mpn` are the first brand code (schema.org takes
  one value per property; the first is the earliest edition's, a merge keeps the survivor's first); picker options show
  and search the codes as printed (a typed UPC with its leading zero finds it).
- **Phase 5 - the cleanup on a production copy** (fresh clone, migrations, keys rebuilt; 41,282 puzzles, warm cache):
  dry run 0.4 s / 33 MiB, `--write` 1.1 s / 42.5 MiB in batches of 500 locked for update - 1,162 EAN fields (by part:
  723 UPC-A and 338 EAN-13 typed with leading zeros, 58 + 9 + 4 + 2 barcodes typed with spaces, 9 GTIN-14, 7 dashes in a
  valid EAN-13 / UPC-A, 4 EAN-8 with their zero, 2 `>`, 5 lone dashes, 4 separators) and 150 brand-code fields (case,
  whitespace, separators, a duplicate, 5 stray U+200E). An independent check of the undo file: every touched number is
  a GTIN with a right check digit and the same 14-digit form, every other part kept verbatim; applied back, it restores
  every code of the snapshot; the code search key of every puzzle is byte for byte the same; a second run writes
  nothing, a re-run with the same undo path is refused. Report: 460 rows on 448 puzzles - 168 EAN parts with a letter,
  48 catalogue numbers, 127 numbers that are no barcode, 11 Ravensburger misreads, 47 words and 58 codes with words in
  the brand codes, 1 comma between digits.

- **Release - four releases on 2026-10-05, each checked on production before the next** (rollout, migrations, Sentry,
  logs, failed messages, query timings against the window before, 6-locale smoke): 1c-1 (`20a0a579`, migration 50 ms,
  0 names copied), 1c-2 + phase 2 (`3ca1e681`, column dropped in 2 ms), phase 3 (`f3859b77`, two column additions in
  11 ms) and phase 5 (`818b864f`). The catalogue search page's mean went from 16.3 to 12.5 ms with phase 2 and
  stayed there.
- **Phase 5 - the cleanup on production** (2026-10-05 08:45 UTC, inside a container of the new release, right after
  its check): 1,175 EAN and 157 brand-code fields written in 2.1 s; the code search key of all 42,088 puzzles byte for
  byte the same (md5 per puzzle before and after); every changed field is in the undo file, a second run writes
  nothing. The undo file and both reports are kept on the box (`/root/codes-20261005T084536Z/`) and with the delivery
  files on Jan's Mac.
- **Phase 5 - the report as proposals:** one change proposal per puzzle carrying the report's whole proposal (the EAN
  list and the brand codes, as lists; `[]` where every code leaves the EAN field), from the report of a run after the
  write (its "stored" values are the puzzle's values now) and only after re-reading every puzzle on production. A puzzle
  whose proposal is no fix is not filed: a barcode length with a wrong check digit (65), brand codes with words in them
  (60, upper case is no fix) and the comma between digits (1) - they wait for a person with the box. 304 filed; 12
  puzzles had a pending merge or change request (the API's 409) and are filed again once it is decided.
- **Phase 4 - wave 1 filed right after phase 3 shipped** (the API takes names only from that release): 102 requests,
  each re-checked against a production snapshot taken minutes before. Jan then chose to file everything at once:
  401 high-confidence tags and 128 medium/low ones for moderators.
- **The add form takes one EAN and one brand code (Jan, 2026-10-05):** a box carries one of each, so whoever adds a
  puzzle has exactly those; the codes of other editions come through suggestions and moderators, which keep one input
  per code. The fields stay code lists (`puzzleEans[0]`), so a page opened before still saves; it shows every code it
  posted. Other names stay on the add form - a box can carry several. The add forms no longer promise approval
  "within 24 hours"; the puzzle page's waiting note says it may take a while.
- **Approving our own proposals (Jan, 2026-10-05): only what is technical and certain**, the rest waits for
  moderators. Approved through the internal API with the record version read at filing (a puzzle changed since is
  refused) and a decision note saying why, credited to Jan's player. Codes: a duplicate of an existing brand code, a
  placeholder or the brand's own name in a code field, words that are part of the puzzle's name, a catalogue number
  moved out of the EAN field when at least 3 other puzzles of the brand carry codes of that exact format, and
  Ravensburger barcodes typed without "40" whose check digit is right and whose article number is the brand code
  (98; Amazon codes, plain numbers and unknown formats stay with moderators). Tags: every name read by hand - a form
  that differs in the other candidate language ("Duha" / "dúha", "Zámek" / "Zámok") is certain, a name spelled alike
  in two languages ("Tramvaj v San Franciscu", "Impossible: Marvel") is not (397 of 401). Merges and main-title
  changes are never approved this way. A moderator approving the same request a second earlier answers 409 and is
  logged at info.
