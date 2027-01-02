# Result detail

One player's - or one exact pair's / team's - results on one puzzle, opened from one of its times (a leaderboard
row, a profile row). Opens in the global modal (`modal-frame`), or as a full page without JavaScript / when shared.

## Route

`puzzle_result_detail` - `PuzzleResultDetailController`, GET only:

| Locale | Path |
|---|---|
| cs | `/vysledek/{timeId}` |
| en | `/en/result/{timeId}` |
| es | `/es/resultado/{timeId}` |
| ja | `/ja/結果/{timeId}` |
| fr | `/fr/resultat/{timeId}` |
| de | `/de/ergebnis/{timeId}` |

`timeId` must be uuid-shaped (`Requirement::UID_RFC4122`). Not `Requirement::UUID`: that one also checks the
version/variant digits, which the test fixture ids do not have - and the leaderboard links every row here, so a
stricter requirement would make URL generation throw on fixture data.

- Request header `Turbo-Frame: modal-frame` → `puzzle_result/_modal.html.twig`, otherwise the full page
  `puzzle_result/detail.html.twig`: `noindex, follow`, canonical = the puzzle detail page, no hreflang, back button
  (`?return=` validated by `safe_return_url`, falls back to the puzzle). Both include `puzzle_result/_view.html.twig`.
- The response carries `Vary: Turbo-Frame` (same URL, two bodies).
- Inside the modal every link that leaves the result carries `data-turbo-frame="_top"` - a plain link inside the
  modal frame would load the target page into the frame, find an empty `modal-frame` and just close the modal.
  `_leaderboard_player.html.twig` and `_competition_badge.html.twig` read an optional `links_turbo_frame` variable for
  that (the body sets it to `_top`; it flows into the includes through the context). The edit button keeps
  `modal-frame`: editing replaces the modal content with the edit form.

## Subject

Derived from the time, never from the URL:

- solo time → that player's solo times on the puzzle,
- pair/team time → that exact pair's/team's times on the puzzle: same `puzzle_solving_time.puzzling_team_id` and
  same `puzzling_type` (see [pairs-and-teams](pairs-and-teams/README.md) - a team is the exact set of people).

Attempts are newest first (`COALESCE(finished_at, tracked_at) DESC, tracked_at DESC`), relax solves included (relax
badge, no comparisons). Each timed attempt is compared with the timed one before it. **A time that waits for
verification is compared with nothing and nothing is compared with it**: the next one looks past it
(`GetPuzzleResultDetail::compareAttempts()`). What whoever may edit it (`PuzzleResultAttempt::isEditableBy()` - the
tracker or any registered member) sees more: [Layout](#layout-time-and-place-first-2026-12-24).

## Privacy

All in `GetPuzzleResultDetail::byTimeId()`, every case answers `PuzzleResultNotFound` (404):

- unknown time id,
- a time the viewer may not see because of the blocklist (`HiddenPlayers::sqlExclude()` / `sqlExcludeTeam()`, the
  same fragments as `GetPlayerSolvedPuzzles::byTimeId()` - a group time stays for its own members),
- a solo time of a private player (`PrivateProfileAccess::sqlIsPrivate()`, so the allow list works) unless the viewer
  is that player,
- a pair/team where every registered member is private to the viewer and the viewer is not a member. Otherwise
  private members are rendered masked (`_leaderboard_player.html.twig`).

Suspicious times (`suspicious = true`) are listed for everybody who may see the subject, with the "Verification
needed" badge - like the row on the player's profile they open from, and so a link mailed about one opens signed out
too. They are never part of the standing and never the best attempt, unless every timed attempt waits: then the fastest of
them stands large with the badge beside it, without a place, gaps or a sentence (a single attempt says it only there). Guards: `BlocklistCanaryTest::testResultDetailOfABlockedPlayerDoesNotExistForTheBlocker`,
`PrivateProfileCanaryTest::testResultDetailOf*`.

## Standing

Free for everyone; what is shown of it: [The time and the place](#the-time-and-the-place). It must equal what the puzzle leaderboard (`PuzzleTimes` + `PuzzlesSorter`, unfiltered) shows for the
subject's row - `GetPuzzleResultDetailTest::testStandingEqualsTheLeaderboard` compares every row of the fixture boards.

`GetPuzzleResultDetail::standing()` is one aggregate statement, the leaderboard is never loaded:

- per subject (solo: `player_id`, pair/team: `puzzling_team_id`) the best time over
  `seconds_to_solve IS NOT NULL AND suspicious = false` for the puzzle + `puzzling_type`,
- hidden players left out inside the aggregate (`HiddenPlayers`),
- private subjects left out like `PuzzlesSorter::filterOutPrivateProfiles()`: solo = private and not the viewer;
  pair/team = no member visible to the viewer (a guest counts as visible, via `puzzling_team_member`) and the viewer is
  not a member,
- rank = 1 + number of subjects strictly faster (ties share the rank), total, leader time, closest faster time and its
  rank (with a tie above it is not simply one less).

It is skipped when the subject has no timed, non-suspicious result (relax only).

### Measured (dev DB = production copy, 2026-10-01, London Postcard `262f0052-…`, warm cache)

| Statement | Rows behind it | Execution |
|---|---|---|
| Standing, solo | 5,044 solo times → 1,718 players | ~9 ms (25 ms cold) |
| Standing, pairs | 360 pairs | ~6 ms |
| Attempts (puzzle + subject + attempts) | solo / pair subject | 0.3–1.2 ms |

The solo standing is a bitmap heap scan of the puzzle's times - fine at this size, no index added. The attempts
statement picks the subject's times through a `UNION` per kind (`custom_pst_player_puzzle_type` for solo,
`puzzling_team_id` for pairs/teams): the first version's `OR` join walked every time of the puzzle (5 ms).

Query budget of the modal for a guest: 4 statements since 2026-12-11 - the attempts and the standing + the applause counts and the comment summaries (`testModalCostsFourQueries`).

### Query shape (2026-11-09)

The attempts statement executes in ~0.1 ms but took 2.3-2.4 ms to **plan** (warm; ~5 ms on a fresh connection):
puzzle, brand, player, skill tier, team name and members were joined into every attempt row, so the planner searched
an 11-relation join (`join_collapse_limit` 8) for lookups that are all 1:1 by key. Since then everything about the
opened time lives in the `focus` CTE (`MATERIALIZED`, joining only `puzzle_solving_time`, `puzzle`, `player`; brand,
skill tier and team name are scalar subqueries, the members' JSON too) and the outer query joins only the attempts and
their event (`competition`, `competition_series`). Planning 2.5 → ~0.6 ms, the same rows - pinned by
`GetPuzzleResultDetailParityTest`, which keeps the previous statement verbatim and compares every field for every time
of the test database and five kinds of viewer. Keep new per-subject columns inside `focus`, not as joins outside.

- The brand used to be an inner join and `puzzle.manufacturer_id` is nullable: `focus` keeps "no brand = not found"
  with `manufacturer_id IS NOT NULL`.
- The skill tier is the one at `PlayerHeader::TIER_PIECES_COUNT` pieces (player + members). `player_skill` is unique
  per player *and* pieces count; the unpinned join listed every attempt once per computed pieces count
  (`testAnotherPiecesCountSkillDoesNotDuplicateAttempts`).

## Reactions and Share (2026-12-09, for everybody since 2026-12-11)

Applause per attempt, "who applauded" inline under it, the tracker's **Share** for a public result, and og tags for a
public result (`noindex` stays). One extra statement for the counts of every attempt
(`ResultSocialQueryBudgetTest`). The page is refreshed when shown again in the apps (`NativeSnapshotPolicy`). Rules:
docs/features/home-feed/phase-3-reactions-share.md.

## Members

The progress chart (`Chart:PlayerPuzzleTimesChart`, from 3 timed attempts) is members-only. Non-members get the locked
placeholder as a link to the membership page (`data-turbo-frame="_top"`) - not the `#membersExclusiveModal` button,
which would stack a second Bootstrap modal on top of this one. "Fastest …" and "Median …" are written by
`assets/chart_reference_captions.js` where no line of the chart runs through the words (`ChartReferenceCaptionsScriptTest`).

## Layout: time and place first (2026-12-24)

`_view.html.twig` = ⋯ and ×, `_puzzle` (picture, name = the title of the window and the h1 of the page, pieces · brand,
whose results, the team, an imported result's claim links), then `_body`: `_head` (the time and the place), the chart,
the attempts, the opened attempt's comments. Styles: `_puzzle-result.scss`.

### The time and the place

`PuzzleResultHeadline` decides what stands there, `PuzzleResultHeadlineTest` holds every case:

- **The time**, big: "Time" for one attempt, else "Best time · 16.13 PPM". Right of it the place, "#98 of 1,891" - or, when
  every time waits for verification, the badge "Verification needed" (`.pr-best-waits`).
- **The share** ("top 5.2 %", "top 86.6 %") above the place and the line with the dot: for every place from 10 places on
  (`RankShare::MIN_TOTAL`), below that the word "Place". The first one reads "fastest". From 24 to 28 December 2026 only the
  faster half had it; that went against Jan's decision of 20 October (feature request #281: "shown in the bottom half too").
- **Two gaps**: to the place above, and to the fastest - that one when the one above is not the fastest. The signs are those of the list of times (`times/_gap_sign.html.twig`).
- **One sentence**: with several times how much faster than the first one, with one how much faster than the median
  (from 10 places on), else "The first time is in." - with "Next time there is one to beat!" only on the viewer's own.
  It only encourages: nothing reads "slower" there, then there is no sentence.
- The viewer's own result stands on a coral tint.

### One attempt, several attempts

- **One** has no list: its day, pills and pace on one line, photo and words, "Applaud" as a button with who applauded.
- **Several**: "7 attempts", "compared with the one before" (only when something is compared), a line each: day, pills,
  number of comments (a link that opens that attempt), time, "8:20 faster" / "1:56 slower", the hands. The opened one has
  "Applauded by …" under it, on the others a tap on the number says who. Every attempt
  says its pace and how far it is behind the best one, "1:23 slower than the best one", in the words of "1:56 slower" beside it
  (`PuzzleResultAttempt::$behindBest`; not where the difference to the one before is the same number). On a computer the pace
  stands before the time and the difference on a line of its own under "faster" or "slower"; a phone has no such column, one grey
  line under the attempt says both: "15.79 PPM · 3:20 slower than the best one" (`.pr-attempt-facts`). On a computer a time that
  waits for verification has its label in the place of the pace, the grey line then says both there too.
- **PPM has two decimals** everywhere, as in the lists of results and on the page after a saved result: `|plain_number(2)`, so "16.10" and a comma where the
  language writes one. A round's results still have one (`decimals: 1`, docs/TODO.md "Result window").
- **Your own**: under the opened attempt Share, Edit and Photo as buttons (Photo adds it right there,
  `result_photo_controller.js`), on every other one ⋯. Its applause and comments stand under the line.
- **⋯ in the corner** (`_menu.html.twig`): somebody else's Share link and Report, your own Add to gallery, and for a
  moderator "Needs verification" (English) on somebody else's counted time (`suspicious-time-review.md` "On the result itself"). No ⋯ when it
  would be empty. Words on another attempt keep a small Report of their own.
- Days are short ("8 Dec"), with the year in another year, and "Mar 2021" / "2021" when no more is known.
- The chart (132 px) has two dashed lines, the puzzle's **fastest** (`standing.leaderTime`) and **median**
  (`standing.medianTime`, equal to the leaderboard's - the parity test). `time_chart_controller.js` writes their captions
  where the times' own line does not run through the words. Non-members get the locked chart, a link to the membership page.

### The window

- As high as its content, 460 px wide with one attempt, 560 px with several, from `lg` 860 px in two columns: time and
  comments left, chart and attempts right, ⋯ and × in a column of their own.
- Everything scrolls (`.modal-body`), so a long name costs no height for long. What stays on a phone is one line: the
  puzzle's name (cut there, and only there), ⋯ and ×. It lies behind the end of the puzzle and sticks, no script. In the apps the window is a sheet with a handle
  and no ×, ⋯ stands in its place (`docs/design-system/windows.md` "The sheet in the apps").
- **Back closes it** (`data-modal-history`) without reloading or losing the scroll position - see the hotwire guide
  "Layout and back button".
- The full page is the same without the window: edge to edge on a phone, a card from 576 px.
- Large letters (`native-chrome.md`): the place goes on a line of its own under the time; of an attempt the day and the pills have
  the whole width, the time and the applause the line under them; Share, Edit and Photo stand under each other, Photo with its word.

## Why it replaced PR #92

PR #92 built a similar page keyed by player + puzzle + category. A pair/team is not identified by one player and a
category: since pairs & teams it is the `puzzling_team` (the exact set of people), so the detail is keyed by a time id
and derives its subject from that time. Ideas kept from #92: relax/suspicious badges, per-person PPM for groups, the
members-only chart.
