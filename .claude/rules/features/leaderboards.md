---
paths:
  - "templates/records/**"
  - "templates/_leaderboards_nav.html.twig"
  - "templates/msp_rating_ladder/**"
  - "templates/xp_leaderboard.html.twig"
  - "templates/leaderboards/**"
  - "src/**/*Records*"
  - "src/**/*TimesBoard*"
  - "src/**/*Ladder*"
  - "assets/controllers/leaderboards_nav_controller.js"
  - "assets/styles/_records.scss"
  - "assets/controllers/open_when_wide_controller.js"
  - "docs/features/leaderboards.md"
  - "tests/**/*Records*"
  - "tests/**/*Ladder*"
---

# Leaderboards: tabs, MSP Rating page, Records

Loaded automatically when you read or edit the leaderboards' pages. Read on purpose before planning work there. The
times boards' statements and snapshot are in `results.md` ("Times boards"); the rating's history and formula are in
`insights.md`. The design of record is `docs/features/leaderboards.md`.

- **Leaderboards + Records** (2026-12): `docs/features/leaderboards.md` — tabs MSP Rating · Records (· Level / AP / Karma) like the profile header, sticky; `/ladder` 301 → rating, `/ladder/country/{cc}` 301 → that country's 500 solo board. Records = the Times boards with filters (`RecordsController`, `RecordsFilter`, `TimesBoardFilter` into `GetFastest*::window(filter:)`): presets keep their indexed paths (+ solo 300 / 2000), anything else `/records?…` noindex + nofollow links + canonical without filters; period presets for everybody, country / first tries / unboxed / custom dates members-only (dropped with a note for others; a preset's country path stays public); a filtered board reads live (no snapshot), `LadderRowsController` reads the same filters back (`LadderTable::$filterParams`). Phones: no card, piece counts one sideways-scrolling line, period + members' filters folded into one "Filters · …" line (`.records-more`, open from md up via `::details-content` / `open_when_wide_controller.js`); query values read leniently (empty/odd = default, never 400). Rating page: no season line, the qualification card folds (remembered, `HintType::MspRatingQualification`). Rank model / seasons deferred Level board: period select All time / This month (`XpBoardPeriod`, `?period=month` = XP since the 1st UTC from the `in_weekly_delta` ledger lines, `GetXpLeaderboard::board(xpSince:)`; a filter, never a tab - the weekly tab was removed as noise). Progress boards (`xp_leaderboard.html.twig`, doc "Progress boards"): own heading, period as a segmented switch (`leaderboards/_segmented.html.twig`, radios in the GET form), tabs Level · Achievements · Karma; top-3 medals (`lb-rank-podium`) on every board incl. rating + Records; Achievements rows show the rarest tiered achievement (`GetRarestAchievements`, one statement for the shown rows + cached `AchievementRarityProvider`).
