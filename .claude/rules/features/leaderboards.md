---
paths:
  - "templates/records/**"
  - "templates/_leaderboards_nav.html.twig"
  - "templates/msp_rating_ladder/**"
  - "templates/xp_leaderboard.html.twig"
  - "templates/leaderboards/**"
  - "templates/times/**"
  - "templates/round_results/**"
  - "assets/styles/_times.scss"
  - "docs/features/list-of-times.md"
  - "templates/components/PuzzleTimes.html.twig"
  - "src/**/*Records*"
  - "src/**/*TimesBoard*"
  - "src/**/*Ladder*"
  - "assets/controllers/leaderboards_nav_controller.js"
  - "assets/styles/_records.scss"
  - "docs/features/leaderboards.md"
  - "tests/**/*Records*"
  - "tests/**/*Ladder*"
---

# Leaderboards: tabs, MSP Rating page, Records

Loaded automatically when you read or edit the leaderboards' pages. Read on purpose before planning work there. The
times boards' statements and snapshot are in `results.md` ("Times boards"); the rating's history and formula are in
`insights.md`. The design of record is `docs/features/leaderboards.md`.

- **The list of times** (`templates/times/`, `_times.scss`, doc `list-of-times.md`; a puzzle's times, Records; MSP Rating / Level / AP / Karma = `.board-row` in it): one row markup, three
  looks by the width of the list (container queries). The cells give up their table boxes: every cell and head carries its `role`,
  an empty or repeated one is `visually-hidden`, never `display: none`. Crown = behind the fastest, arrow up = behind the one above
  (`times/_gap_sign`). A new fact goes into `times/_facts` by how telling it is; what does not fit
  a narrow line goes on the next one, nothing is left out. The date is in every row (`TimesListDateGuardTest`), applause and comments
  have one place in every row (`.social-fixed`).
- **A round's results** (`round_results/_list_row.html.twig`, doc "Results of a round"): the same list, but a row opens nothing, so
  nothing is cut or left out. Cup only for place 1 of an official ranking; gaps (`TimeGap`) only between finishes within the limit
  and only from the rows this viewer sees; the order is the query's. Changes the four `golden/round-results-*.html` pages.
- **Leaderboards + Records** (2026-12): `docs/features/leaderboards.md` — tabs MSP Rating · Records (· Level / AP / Karma) like the profile header, sticky; `/ladder` 301 → rating, `/ladder/country/{cc}` 301 → that country's 500 solo board. Records = the Times boards with filters (short h1 on one line of a phone, the long words only in `<title>`; the explaining sentence under the board), rows of `templates/times/` with the puzzle in them (`docs/features/list-of-times.md`; `RecordsController`, `RecordsFilter`, `TimesBoardFilter` into `GetFastest*::window(filter:)`): presets keep their indexed paths (+ solo 300 / 2000), anything else `/records?…` noindex + nofollow links + canonical without filters; period presets for everybody, country / first tries / unboxed / custom dates members-only (dropped with a note for others; a preset's country path stays public); a filtered board reads live (no snapshot), `LadderRowsController` reads the same filters back (`LadderTable::$filterParams`). Phones: no card, piece counts one sideways-scrolling line, period + members' filters as pills with the shared sheet (`RecordsFilterPills`, `docs/design-system/filters.md`; Level / Achievements / Karma: country + favorites the same way); query values read leniently (empty/odd = default, never 400). Rating page: no season line, the qualification card folds (remembered, `HintType::MspRatingQualification`). Rank model / seasons deferred Level board: period select All time / This month (`XpBoardPeriod`, `?period=month` = XP since the 1st UTC from the `in_weekly_delta` ledger lines, `GetXpLeaderboard::board(xpSince:)`; a filter, never a tab - the weekly tab was removed as noise). Progress boards (`xp_leaderboard.html.twig`, doc "Progress boards"): own heading, period as a segmented switch (`leaderboards/_segmented.html.twig`, radios in the GET form), tabs Level · Achievements · Karma; top-3 medals (`lb-rank-podium`) on every board incl. rating + Records; Achievements rows show the rarest tiered achievement (`GetRarestAchievements`, one statement for the shown rows + cached `AchievementRarityProvider`).
