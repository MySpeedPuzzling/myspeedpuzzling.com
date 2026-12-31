# API

## Overview

MySpeedPuzzling exposes a REST API (`/api/v1/`) for third-party integrations and personal use. The API supports two authentication methods:

- **Personal Access Tokens (PAT)** — self-service tokens for accessing your own data
- **OAuth2** — for third-party applications accessing user data with consent

The API is built with API Platform and documented via Swagger UI at `/api/docs`.

## Authentication

### Personal Access Tokens (PAT)

PATs are long-lived tokens for accessing your own data only. Any logged-in user can create multiple named PATs from their profile settings.

- **Format:** `msp_pat_` + 48 hex characters
- **Header:** `Authorization: Token msp_pat_...`
- **Access:** Own data only (`/api/v1/me/*` endpoints)
- **Cannot** access other players' data
- **No scopes** — full read/write access to own data
- **Fair Use Policy** must be accepted before generating
- **Management:** Create, revoke, and view usage in profile settings
- **Audit:** `last_used_at` tracked on every request

### OAuth2

Built on `league/oauth2-server-bundle`. Supports two flows:

**Authorization Code** (user-facing apps) — users authorize third-party apps to access their data with consent. Read and write access per granted scopes.

**Client Credentials** (service-to-service) — read-only access to any non-hidden player's public data. No user context.

### Scopes

| Scope | Description | Auth Code | Client Credentials |
|-------|-------------|-----------|-------------------|
| `profile:read` (default) | View profile info | Yes | Yes |
| `email:read` | View user email address | Yes | Yes |
| `results:read` | View puzzle solving results | Yes | Yes |
| `statistics:read` | View solving statistics | Yes | Yes |
| `collections:read` | Read the puzzle library - collections, wishlist, unsolved puzzles, lend/borrow list, sell/swap list, library summary | Yes | Yes |
| `solving-times:write` | Create and edit solving times | Yes | No |
| `collections:write` | Create, edit, delete collections and items | Yes | No |
| `competitions:write` | Manage the competitions the user organises: read their rounds with the secret puzzles, reveal a puzzle now, run the round stopwatch - see [Competition management](#competition-management-organisers-only) | Yes | No |

The list lives in the `OAuth2Scope` enum (`src/Value/OAuth2Scope.php`), which also feeds
`league_oauth2_server.scopes.available`. `OAuth2Scope::requiresUserContext()` marks the write
scopes (`solving-times:write`, `collections:write`, `competitions:write`) as auth-code-only, and `OAuth2ClientCredentialsScopeSubscriber` (`OAuth2Events::SCOPE_RESOLVE`)
**strips them from every `client_credentials` token** instead of failing the request — the bundle
grants *everything the client holds* when no `scope` parameter is sent, so a hard error would break
parameter-less machine-token calls from clients approved for write scopes (RFC 6749 §3.3 permits
narrowing). The token response says what was actually granted:

```json
{"token_type":"Bearer","expires_in":3600,"access_token":"…","refresh_token":"…","scope":"profile:read results:read"}
```

`scope` is added by `ScopeAwareBearerTokenResponse` (`authorization_server.response_type_class`) —
`league/oauth2-server` omits it by default. Roles are derived by the bundle as
`strtoupper('ROLE_OAUTH2_' . scope)` with no punctuation normalisation, so `solving-times:write`
grants `ROLE_OAUTH2_SOLVING-TIMES:WRITE` (hyphen kept) — `OAuth2Scope::role()` spells it right; a
hand-typed `SOLVING_TIMES` variant silently matched nothing until 2026-08 (PR #184).

### Token TTLs

- Access token: 1 hour (stateless JWT)
- Refresh token: 1 month, **rotated**: every refresh returns a new refresh token (1 month from then) and revokes the old one (league default `revokeRefreshTokens`), so a client that refreshes the same token twice - two processes, or a dev copy of its production tokens - gets `invalid_grant` "Token has been revoked" on the second try. Said on `/for-developers` (`for_developers.auth_code_note`) since 2026-12 (Puzzlepuff, 2026-12-04)
- Auth code: 10 minutes

## Endpoints

**Adding or removing an endpoint also changes the public endpoints table** on the "For developers" page (`templates/for-developers.html.twig`, `/en/for-developers`): one row per method + path in its `endpoint_sections` list, in the section whose PAT / authorization code / client credentials columns match the route's `access_control`. `ForDevelopersEndpointsTableTest` compares the list with every `/api/v1` route (parameter names ignored) and fails on any difference. A new section heading needs its `for_developers.table_section_*` key in all 6 locales.

### "Me" Endpoints (PAT + OAuth2 with user context)

| Method | Endpoint | Required |
|--------|----------|----------|
| GET | `/api/v1/me` | PAT or `profile:read` (the `email` field is populated only for PAT or tokens granted `email:read`, otherwise `null`). Also carries `has_active_membership`, `membership_ends_at` (ISO-8601, `null` without an active membership), the owner's opt-out flags `time_predictions_opted_out`, `ranking_opted_out`, `streak_opted_out`, and the profile insights `rating` (MSP Rating per piece count, `null` when opted out of rankings), `skill` (skill tiers, members only), `badges` - see Profile insights below - plus `favorites_count` and `followers_count` (the sizes of the two lists below) |
| GET | `/api/v1/me/favorites` | PAT or `profile:read` - the players you follow - see Favorites and followers below |
| GET | `/api/v1/me/followers` | PAT or `profile:read` - the players who have you in their favorites |
| GET | `/api/v1/me/results?type=solo\|duo\|team` | PAT or `results:read`. Each result also carries the puzzle's `statistics` (public) and `difficulty` (members, else `null`) - see Insights on lists below - and, for a duo/team result, `team_id` + `team_name` (the pair/team it belongs to: same people = same `team_id`; the name is optional; both `null` for solo). Added 2026-09-21, purely additive. Since 2026-11 every result also carries `date_precision` (`day`, or `month` / `year` for a result imported from a spreadsheet that knew no more - `finished_at` is then the first day of that period; additive, also on `/players/{id}/results` and in the answers of `POST` / `PUT /me/solving-times`). Since 2026-11 every result also carries `pieces_placed` and `finished_later_seconds`: an unfinished competition result (the round's time ran out) has the pieces placed and a `null` `time_seconds`, plus the total time when the puzzlers finished it afterwards (else `null`). **A `null` time is a relax solve only when `pieces_placed` is `null` too** (and `relay_total_seconds`, below). Both `null` on every other result; additive, same endpoints as `date_precision`; API v0 `/players/{id}/results` got `pieces_placed` + `finished_later_seconds` and an `is_relax_mode` that is false for an unfinished result (docs/features/competitions-management/unfinished-results-plan.md). Since 2026-11-17 every result also carries `relay_total_seconds`: a relay team's result (an imported event where each team solved two puzzles at the same time, docs/features/event-results-import/solo-and-relays.md §2) has a `null` `time_seconds` and the relay's total here - no relax solve; `null` on every other result (additive, `/me/results` and `/players/{id}/results`). Since 2026-12 every result also carries `time_limit_seconds`: an unfinished result's time limit (the round's limit the pieces were placed in - their pace is `pieces_placed` ÷ minutes), `null` on every other result and on an unfinished one whose limit is not known (additive, also in the answers of `POST` / `PUT /me/solving-times`). Since 2026-12 every result also carries `estimated_finish_low_seconds` + `estimated_finish_high_seconds`: an unfinished result's estimated finish time as a range rounded to the minute (the time limit + the pieces left at its own pace within the limit, scaled for the end phase - `UnfinishedFinishEstimate`), never a measured time; `null` on every other result, on one whose limit is not known and on one with `finished_later_seconds` (that one is real) - additive, same places as `time_limit_seconds`. Since 2026-12-25 every result also carries `kept_going_seconds`: an unfinished result that kept going into its online round's extra time - the seconds its pieces were placed in (its pace is `pieces_placed` ÷ minutes of this, and the estimated finish counts from it, not from `time_limit_seconds`); `null` on every other result (additive, same places as `time_limit_seconds`) |
| GET | `/api/v1/me/puzzles/{puzzleId}/predicted-time` | PAT or `results:read` |
| GET | `/api/v1/me/statistics` | PAT or `statistics:read` |
| POST | `/api/v1/me/solving-times` | PAT or `solving-times:write`. Optional `hidden_until` (ISO 8601 with an offset) or `hidden_until_round_id`: saved hidden until then, not a result yet - [hidden-results.md §16](../hidden-results.md) (since 2026-12). The response carries the parsed `time_seconds`, the event link as saved (`round_id`, `competition_id`, `series_id`) and `prediction` - the time prediction that applied *before* this solve (solo times, token owner a member who has not opted out, PAT or `results:read`; else `null`) - see the POST section below |
| GET | `/api/v1/me/hidden-results` | PAT, `results:read` or `solving-times:write` - results waiting to be shown (saved with `hidden_until` / `hidden_until_round_id`), the token owner's own plus co-puzzler rows read-only (`is_owner`) - [hidden-results.md §16](../hidden-results.md) |
| PATCH | `/api/v1/me/hidden-results/{hiddenResultId}` | PAT or `solving-times:write` - exactly one of `hidden_until`, `hidden_until_round_id`, `release_now: true`; tracker only (404 otherwise); `application/json` or `application/merge-patch+json` |
| DELETE | `/api/v1/me/hidden-results/{hiddenResultId}` | PAT or `solving-times:write` - tracker only (404 otherwise); never a result, so no tombstone |
| PUT | `/api/v1/me/solving-times/{timeId}` | PAT or `solving-times:write`. What is left out stays as it is, the event link (`competition_id` / `series_id`) too - see Linking a time to an event below |
| GET | `/api/v1/me/collections` | PAT or `collections:read` |
| GET | `/api/v1/me/collections/{id}/items` | PAT or `collections:read`. `added_by` (added 2026-12) = who put the puzzle on a shared collection, null = the owner: `player_id`, `player_code`, `player_name` (all null for a player hidden from the token's player) and `former_player`; on `/players/{id}/…` only while the collection is shared with the token's player. Each item has `copies` (how many of the puzzle the owner keeps in that collection, 1-99 - public like the comment, added 2026-12 for the home collection) and also carries `statistics` (public), `difficulty` (members), `prediction` (members, not opted out, PAT or `results:read`) and `solves` (own history, PAT or `results:read`) - see Insights on lists below |
| POST | `/api/v1/me/collections` | PAT or `collections:write` (members only) |
| PUT | `/api/v1/me/collections/{id}` | PAT or `collections:write` (members only). `name` is always sent, every other field left out stays as it is (`description` and `visibility` since 2026-12-28; before, leaving them out removed the description and made the collection private); `description: null` removes it |
| DELETE | `/api/v1/me/collections/{id}` | PAT or `collections:write` (members only) |
| POST | `/api/v1/me/collections/{id}/items` | PAT or `collections:write` (the created item is returned in the same shape as a `GET …/items` item, the four objects included). `{id}` may also be a collection somebody shared with the token's player with the right to add (`docs/features/collections/types-and-look.md` "Adding together", added 2026-12): no membership of theirs needed; 403 when they can only see it, 404 when it is not shared with them, 422 with a `comment` (only the owner writes it) |
| DELETE | `/api/v1/me/collections/{id}/items/{itemId}` | PAT or `collections:write`. On a collection shared with the token's player: what they added ("Can add") or any puzzle ("Can manage"), else 403; 409 when only the owner can remove it |
| GET | `/api/v1/me/library` | PAT or `collections:read` - the puzzle library summary: collections with item counts, and the count + visibility of the unsolved / wishlist / lend-borrow / sell-swap / solved sections - see Puzzle Library Endpoints below |
| GET | `/api/v1/me/wishlist` | PAT or `collections:read`. Items carry `statistics`, `difficulty`, `prediction`, `solves` with the collection-item gates |
| GET | `/api/v1/me/unsolved-puzzles` | PAT or `collections:read` (puzzles of your collections you have not solved + borrowed unsolved ones) |
| GET | `/api/v1/me/lend-borrow` | PAT or `collections:read` (lent out + borrowed, `direction` per item) |
| GET | `/api/v1/me/sell-swap` | PAT or `collections:read` |

### Player Endpoints (OAuth2 only)

| Method | Endpoint | Scope |
|--------|----------|-------|
| GET | `/api/v1/players/{id}` | `profile:read` (client_credentials allowed) - public profile + `rating` / `skill` / `badges`; a private profile is masked, see Profile insights |
| GET | `/api/v1/players/{id}/results?type=solo\|duo\|team` | `results:read`. Each result also carries the puzzle's `statistics` (public) and `difficulty` (**token owner** member, else `null`), plus `team_id` + `team_name` as on `/me/results` |
| GET | `/api/v1/players/{id}/statistics` | `statistics:read` |
| GET | `/api/v1/players/{id}/collections` | `collections:read` (public only) |
| GET | `/api/v1/players/{id}/collections/{cid}/items` | `collections:read`. Visibility as on the website: a private profile, a private custom collection and a private system collection (`default` - the player's puzzle-collection setting) are zeroed for everyone but the player behind the token. Each item also carries `statistics` (public), `difficulty` (**token owner** member), `solves` (the **collection owner's** history, only with `results:read` on the token) and `prediction` (the **token owner's own** forecast - what the website shows a visitor next to each item of somebody else's collection; member + not opted out + `results:read`) |
| GET | `/api/v1/players/{id}/library` | `collections:read` (client_credentials allowed) - the library summary as the website shows it to a visitor: public collections, private sections as `count: 0` + `"private"`, a private profile zeroed - see Puzzle Library Endpoints below |
| GET | `/api/v1/players/{id}/wishlist` | `collections:read` - when the player made the wishlist public (else zeroed). Items: `difficulty` (**token owner** member), `prediction` = the **token owner's own** forecast (member, `results:read`), `solves` = the **list owner's** (`results:read`) |
| GET | `/api/v1/players/{id}/unsolved-puzzles` | `collections:read` - when the player made the list public (else zeroed); same item gates |
| GET | `/api/v1/players/{id}/lend-borrow` | `collections:read` - when the player made the list public (else zeroed); same item gates |
| GET | `/api/v1/players/{id}/sell-swap` | `collections:read` - always public on the website, only a private profile is zeroed; same item gates |

### Competition Endpoints (any authenticated token)

| Method | Endpoint | Auth |
|--------|----------|------|
| GET | `/api/v1/competitions?status=all\|live\|upcoming\|past&online=true&country=cz` | Any valid PAT or OAuth2 token (no specific scope) |
| GET | `/api/v1/competitions/{id}` | Any valid PAT or OAuth2 token (no specific scope) |
| GET | `/api/v1/series` | Any valid PAT or OAuth2 token (no specific scope) |
| GET | `/api/v1/leagues?series=&organization=` | Any valid PAT or OAuth2 token (no specific scope) |
| GET | `/api/v1/leagues/{id}` | Any valid PAT or OAuth2 token (no specific scope) |

- **List** returns basic info for **approved, standalone** competitions only (mirrors the public website listing). Series editions are not listed, but they are reachable by id through the detail endpoint. Optional filters: `status` (default `all`), `online` (default `false`), `country` (ISO 3166-1 alpha-2). Response shape: `{ "count": N, "competitions": [ ... ] }`. Participants are never returned.
- **Detail** returns the competition metadata plus its `rounds` and a `series` object. Each round exposes `id`, `name`, `starts_at`, `minutes_limit`, `category`, and `puzzles`. `series` is `{ "id", "name", "slug" }` for an edition of a competition series and `null` for a standalone competition (an edition's own `slug` is only unique within its series — build links as `/series/{series.slug}/{slug}`). **Participants are never returned.**
- **Logos** (since 2026-12-19, additive): list and detail keep `logo` = the competition's own (null without one) and add `effective_logo` = what its pages show: its own, else its series', else its organization's - only a publicly visible organization's (`Value\EventLogo`, [organizations](../organizations/README.md) "Logos"). The series list adds `effective_logo` the same way (own, else its public organization's). Both are storage paths; `logo_url` / `effective_logo_url` are their absolute URLs ("Image URLs" below).
- **Unapproved or rejected competitions return `404`** — they must not leak through the API (the underlying `byId()` query does not filter on approval, so the provider gates on `IsCompetitionPubliclyVisible`). An **edition** is readable when its **series** is approved and not rejected; the edition's own `approved_at` is irrelevant (editions are never approved individually).
- **Puzzle-reveal privacy (critical):** a round puzzle flagged *hide until round starts* is governed by the same single-source-of-truth rule used on the website (`GetEditionRounds`, `RoundPuzzleReveal`). It applies until the round puzzle's reveal moment. That moment is:
  - for an automatic reveal, `round.startsAt` + the round's reveal delay (`competition_round.reveal_delay_minutes`, 10 minutes unless the organiser set another);
  - for a scheduled reveal, the organiser's own time (also what "Reveal now" sets);
  - for a manual reveal, never until "Reveal now".

  Until then:
  - `hideMode = Entirely` → the puzzle is **omitted entirely** from the round's `puzzles`.
  - `hideMode = ImageOnly` → the puzzle is returned but `image` and `image_url` are `null` (name, pieces count, manufacturer remain visible).
  - After reveal, everything is visible. This behavior is covered by dedicated tests in `CompetitionDetailEndpointTest`.
- **Series** (`GET /api/v1/series`, added 2026-10 with [high-frequency series](../events-page/high-frequency-series.md), P16): every **publicly visible** series of competitions - never a draft, one waiting for approval or a rejected one - by name, `{ "count": N, "series": [ ... ] }`. The competition list holds one-time events only, so this is where a client finds the `series_id` to link a solving time to. Each item: `id`, `name`, `shortcut`, `slug`, `logo`, `logo_url`, `is_online`, `location`, `country_code`, `link` (with `utm_source`, like the competition list), `organization_name` (only for a publicly visible organization), `editions_count` (its publicly visible editions, undated ones included - `0` is a valid series too), `next_date` / `last_date` (days, `YYYY-MM-DD`: the first day of the soonest edition starting after today / of the latest edition that is over; an edition held today is in neither; an edition without dates is dated by its first round). One statement (`GetApiSeriesList`, `SeriesEditionDays`) whatever the number of series - `SeriesListEndpointTest`. No `access_control` row: the operation's own `IS_AUTHENTICATED_FULLY` answers 401 without a token; any token (a `client_credentials` one too) may list.
- **Leagues** (`GET /api/v1/leagues`, `GET /api/v1/leagues/{id}`, added 2026-12 with [leagues](../leagues/README.md)): read-only. The **list** holds the published leagues whose home (a series or an organization) is publicly visible - exactly the gate of the league's public page, so a listed league never 404s - by name, `{ "count": N, "leagues": [{id, name, slug, category, description, home {kind, id, name, slug, organization_name}}] }`; `?series=` narrows it to the leagues of one series, `?organization=` to an organization's own leagues and those of its series (an id that is no uuid = 400); `organization_name` is null unless the series' organization is publicly visible. One statement (`GetApiLeagueList`). The **detail** is the league's public view as the token's player sees it (`LeagueReader::publicView(id, playerId)`), like the rest of v1: a team with a member the player blocked is left out of the tables, the others keep their places; a private profile shows its `player_code` only to a player on its allow list; a `client_credentials` token has no player = what a guest sees. `rules` (`{key, params}` per family - keys are open, new ones may appear; param names in snake_case, `params` always an object, `{}` without params; `points_from` = `whole_round` only when the points go by the place among all divisions), `weeks` (position, label, starts_on, counts), `tables` per division (`format`, `provisional`, rows with `rank`, `name`, `side`, `people` [{name, country, player_code}], `total` + `total_text`, `played`, `kept`, `cells` per week: `status`, `value` + `value_text`, `dropped`, `played_twice`, `with_substitute`, `make_up`), `side_tables`, `awards`. A league shown in parts ([side-tables.md](../leagues/side-tables.md)) adds `part` + `parts` [{key, kind, name}] and takes `?table=<key>` (left out = the first part) and, for `everybody`, `?round=<week position>` → `round_ranking`; other leagues have none of these keys. Every number comes raw in its table's `format` (`seconds`, `points`, `basis_points` = 97.50 % as 9750, `count`, `hundredths`) and as text formatted from the format alone (`LeagueValueText`) - never by a strategy key. Only nights whose results are published count. A whitelist: no id but the league's and its home's, no team, division, round, participant or puzzle id, no ticket; a private profile is a name without `player_code`. Unpublished league, hidden home, unknown id = 404; a draft organization of the home is never named. `LeaguesApiV1Test`, canaries in `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`.

### Competition management (organisers only)

Added 2026-12-12 ("automated via API"): an organiser who runs a competition with their own tooling (timer, stream
overlay) automates the reveal of the secret round puzzles and the round stopwatch instead of clicking "Reveal now" /
"Start" on the website. Every action dispatches **the very message the website's button dispatches**, with the same
checks and the same live pushes after the commit - nothing here reveals more than the website would for the same
action. Code: `src/Api/V1/Managed*`, `RevealRoundPuzzleNow*`, `*RoundStopwatchInput`, `ScheduleRoundStartInput`,
`CancelRoundStartInput`, `RoundStopwatchActionProcessor`, `src/Services/Api/ManagedCompetitionAccess.php`,
`ManagedRoundsReader.php`, `ApiRoundStopwatchActions.php`; tests `CompetitionManagementApiTest`.

| Method | Endpoint | Website equivalent |
|--------|----------|--------------------|
| GET | `/api/v1/competitions/{competitionId}/manage/rounds` | the round puzzles page + stopwatch control page (read) |
| POST | `/api/v1/competitions/{competitionId}/manage/round-puzzles/{roundPuzzleId}/reveal` | "Reveal now" (`RevealRoundPuzzleNow`) |
| POST | `/api/v1/competitions/{competitionId}/manage/rounds/{roundId}/stopwatch/start` | "Start" (`StartRoundStopwatch`) |
| POST | `/api/v1/competitions/{competitionId}/manage/rounds/{roundId}/stopwatch/schedule` | "Start in 10 s" / "Start at" (`ScheduleRoundStart`) |
| POST | `/api/v1/competitions/{competitionId}/manage/rounds/{roundId}/stopwatch/cancel` | "Cancel the start" (`CancelRoundStart`) |
| POST | `/api/v1/competitions/{competitionId}/manage/rounds/{roundId}/stopwatch/stop` | "Stop" (`StopRoundStopwatch`) |
| POST | `/api/v1/competitions/{competitionId}/manage/rounds/{roundId}/stopwatch/reset` | "Reset" (`ResetRoundStopwatch`) |

**Who:** a PAT, or an OAuth2 token issued to a user (authorization code) with `competitions:write`
(`ManagedCompetitionAccess::SECURITY`). A `client_credentials` token never: the `access_control` row
`^/api/v1/competitions/[^/]+/manage` asks for `ROLE_PAT` / `ROLE_OAUTH2_USER` (403 before any id is looked at) and the
scope is stripped from such tokens anyway. A token without the scope: 403, also for a competition that does not exist.
Then the token's player must be an organiser of the competition - exactly `GetCompetitionPermissions::canEditCompetition()`
of the website's organiser pages (creator, maintainers, the series' and the organization's team). **Admin rights are
not carried by a token**: an admin who does not organise the event gets the same 404 (the website's voter lets admins
in; the API fails closed). Unknown, malformed, not-managed ids and a round or round puzzle of another competition all
answer the same 404 - checked first, before any confirmation or state check, so nobody learns whether a competition,
a round or a secret puzzle exists. Drafts and events waiting for approval are managed too (no visibility gate - the
organiser manages them on the website as well).

**Read** (`GET …/manage/rounds`): `{ "competition_id", "rounds": [ … ] }`, rounds by
start, from the organiser pages' queries (`GetCompetitionRoundsForManagement`, `GetRoundPuzzlesForManagement`,
`GetRoundStopwatchState`). Each round: `id`, `name`, `starts_at`, `minutes_limit`, `category`, `stopwatch`
(`status` null / `scheduled` / `running` / `stopped`, `started_at`, `stopped_at`, `minutes_limit`, `as_of`),
`reveals_on_stopwatch_start` (the round puzzle ids a stopwatch start with `reveal_puzzles: true` would reveal right
now - secret, reveal mode `stopwatch`, still hidden) and `puzzles` in the organiser's order: `round_puzzle_id`,
`puzzle_id`, `name`, `pieces_count`, `image`, `image_url`, `manufacturer_name`, `position`, `label`, `secret`, `hide_mode`
(`entirely` / `image_only` / null), `reveal_mode` (`automatic` / `scheduled` / `manual` / `stopwatch`), `reveals_at`
(this round's moment, null = none yet), `hidden` (this round still keeps it secret), `waits_for_stopwatch_start`,
`status` + `status_until` (the effective visibility the page shows: `not_secret` / `revealed` / `hidden` /
`image_hidden`) and `held_by_another_round`. The secret puzzles are listed with name and picture - organisers see them
on the round puzzles page; nobody else ever reaches this answer.

**Actions** answer `200` `{ "outcome", "round" }` - the round read again from the database after the action (never
built from the request). Outcomes: `revealed`, `already_revealed`, `started`, `already_running`, `scheduled`,
`cancelled`, `stopped`, `reset`, `unchanged` - a stopwatch action's outcome is read from the stored stopwatch before and
after the dispatch (`RoundClock::stateHash()`): left exactly as it was = `already_running` for a start, `unchanged` for
the others (a stop of a stopwatch that never ran); a start with `reveal_puzzles` whose puzzles still wait afterwards
(somebody started it on the website while the request waited for the lock - the handler then reveals nothing) is
`already_running` too. Every answer of `…/manage/…` - actions and errors included - is `Cache-Control: private,
no-store` (`ManagedCompetitionApiNoStoreSubscriber`; API Platform's cache headers reach a successful GET only). Refusals change nothing: `409` `application/problem+json` whose `type` is
`/errors/<code>` and whose `detail` explains it; `422` for invalid input.

- **Reveal now** `{"confirm": true}` - the website always asks "Reveal this puzzle now?", so without `confirm: true` it
  is `409 /errors/confirmation_required`. Where the page asks the "held" question instead (another round keeps the
  puzzle secret for longer, so nobody sees it yet - `held_by_another_round`, `RoundPuzzleStatus` `heldByAnotherRound &&
  heldLonger`) it also needs `"confirm_held_by_another_round": true` (else `409 /errors/held_by_another_round`): it is
  then revealed in this round and still seen by nobody until the other round reveals it, like on the website. A puzzle already revealed: `200` `already_revealed`, nothing
  moves (the handler refuses to move a passed reveal moment). After a reveal the round's results pages get the reveal
  push (`OfficialResultsLiveUpdates::puzzlesRevealed()`), as from the website.
- **Start** `{}` or `{"reveal_puzzles": true, "expected_round_puzzle_ids": ["…"]}`. The website confirms "Reveal the
  puzzles" with the hash of the list its page showed (`SecretRevealPreview::stopwatchStartHash()`); a client cannot
  compute it, so it sends the round puzzle ids it expects to reveal. They must be **exactly** the rows waiting for the
  stopwatch start now (`CompetitionRoundPuzzle::waitsForStopwatchStart()` - the round's `reveals_on_stopwatch_start`),
  case ignored, else `409 /errors/reveal_changed_meanwhile` (the detail names the list now; nothing starts). Then the
  processor computes the hash of what it just checked and dispatches it; the handler checks it again under its locks, so
  a change in between refuses too (fail closed). `reveal_puzzles: true` without a list, a list without
  `reveal_puzzles: true`, an item that is not a string or an id twice = `422` (the property is typed loosely on purpose,
  so a malformed item is the validation's 422, never a serializer 500). Without `reveal_puzzles` nothing is revealed. **What the client
  confirms** is the set of puzzles - not the scope (how far each comes out on the rest of the site) nor the stopwatch
  state the website's hash also covers; the stopwatch's own refusals still apply (`start_scheduled` while a countdown
  runs, `ended_use_reset` for an online round that ended, …, the `RoundStopwatchRefusal` values as codes).
  **Idempotent**: a start of a running stopwatch changes and reveals nothing (`already_running`) - the website's double
  click. A delay of the stopwatch reveal (if the round has one) applies automatically - the handlers decide the moment.
  **Online rounds: use Schedule.** A start begins the round at once, so the participants' phones hear of it after GO and
  get no countdown (the website offers no such start for them -
  [start-precision.md](../online-competitions/start-precision.md)).
- **Schedule** exactly one of `countdown_seconds` (1-3600, the next whole second at least that far ahead;
  for an online round never less than 8 s ahead, the time its phones need to hear of it) or
  `starts_at` (ISO 8601 **with its offset** - a wall time without one is refused, never guessed - and never moved), plus the same
  `reveal_puzzles` / `expected_round_puzzle_ids`: the puzzles come out at the scheduled moment and stay hidden until
  then. With the tick, a start whose moment (+ the round's delay) comes after another round's hide of a listed puzzle
  has ended is refused - `409 /errors/reveal_wider_at_scheduled_start`, nothing scheduled: the puzzle would come out on
  the whole site while the round's list (judged for a start now) says otherwise. A countdown already scheduled is moved
  (as on the website; with the tick its reveal moves with it) - but `countdown_seconds` does not move an online round's
  countdown in its last 8 s: `409 /errors/start_scheduled`. A retried
  `countdown_seconds` moves the start again (later by the time between the calls) - a client that retries sends
  `starts_at`: the same moment again is `unchanged`.
- **Cancel** `{}` - a countdown called off before its moment; its reveal ahead is taken back. `409 too_late_to_cancel`
  once the round runs.
- **Stop** / **Reset** `{"confirm": true}` (the website asks first; else `409 /errors/confirmation_required`). Reset
  never hides a puzzle already revealed; it is refused for an online round with official results (`results_confirmed`).

Pushes after the commit, as from the website's controls (`ApiRoundStopwatchActions` mirrors
`AbstractRoundStopwatchController::act()`): the public stopwatch topic on every stopwatch action, the superseded time
proposals after a reset, the reveal push after a start with `reveal_puzzles`. Rate limits: none beyond the fair use
policy, like every write of v1. Counted in the usage statistics like every operation (by URI template).

### Puzzle Endpoints (any authenticated token)

| Method | Endpoint | Auth |
|--------|----------|------|
| GET | `/api/v1/puzzles?query=…&ean=…&brand=…&artist=…&pieces_min=…&pieces_max=…&sort=…&difficulty=…&page=…&limit=…` | Any valid PAT or OAuth2 token (no specific scope); `sort=easiest\|hardest` and `difficulty=` are members-only |
| GET | `/api/v1/puzzles/{puzzleId}` | Any valid PAT or OAuth2 token (no specific scope); `prediction` / `solves` only with PAT or `results:read`, `difficulty` / `prediction` members-only |
| GET | `/api/v1/brands` | Any valid PAT or OAuth2 token (no specific scope) |

### Brands

`GET /api/v1/brands` (added 2026-11): where a client finds the brand id `GET /api/v1/puzzles` filters by - before it, the only source was `manufacturer.id` on a puzzle card, and clients sent brand names (Sentry: 422 "manufacturer must be a UUID"). `{ "count": N, "brands": [ { "id", "name", "slug", "logo_url", "puzzles_count" } ] }`, every brand **approved or not** with at least one puzzle the search returns, by name (accents and case ignored). `query` (trimmed, ≤ 100 characters, empty = every brand) keeps the brands whose name contains it, accents and case ignored, `%`/`_` taken literally, the closest first: the whole name, a name starting with it, a word starting with it, the rest. `puzzles_count` is exactly the search's `total` for `brand=<id>` - the same visibility (`hide_until` over, like `SearchPuzzle`), so a brand whose every puzzle is still hidden (a secret competition puzzle, a placeholder) is not listed and its name cannot leak before the reveal. `logo_url` is absolute (`UploaderHelper::getPublicPath`), `slug` names the brand page `/en/puzzle/brand/{slug}` (null for a brand without one). A merged duplicate's id disappears from the list - the OpenAPI text tells clients to refresh stored ids. One statement (`GetApiBrandList`) whatever the number of brands, no pagination (~2,300 brands on production) - `BrandListEndpointTest`. The response keeps `manufacturer` on puzzle cards (no `brand` twin).

### Puzzles

`GET /api/v1/puzzles` is the catalog: the same search as the website's `/puzzle` page (`SearchPuzzle::byUserInput`, brand / sort / difficulty normalised through `PuzzleSearchCriteria` so the two can never drift on what is members-only), plus the barcode lookup of the web scanner (`SearchPuzzle::allByEan`). Provider: `PuzzleSearchResponseProvider`; the query parameters are declared once on `PuzzleListResponse` (API Platform `QueryParameter`) - the declaration validates the input and renders the Swagger documentation.

| Parameter | Type / constraints | Meaning |
|-----------|-------------------|---------|
| `query` | string, trimmed, 2-100 characters | every name of the puzzle (main title and the names of its other boxes, all languages), identification number, EAN - the same matching as the web search box, on the stored search keys (`PuzzleTextSearch`, `docs/features/puzzle-names/README.md` "Search"): accents, case and full-width forms ignored, typed `%` `_` `\` literal. A part of a code (identification number, EAN) matches from 5 letters/digits on; a shorter term matches a whole code only (since 2026-10: "1000" no longer matches every EAN containing it). Since 2026-12 also an **artist's name** (3+ characters, contains, folded - the lowest best-match tier; never a secret picture's artist) |
| `ean` | `^\d{8,14}$` | exact barcode lookup: puzzles that carry the code as one of their EANs, leading zeros tolerated - never a longer code that contains it (since 2026-10). **Mutually exclusive** with `query`, `brand`, `manufacturer`, `artist`, `pieces_min`, `pieces_max`, `sort`, `difficulty` (422 "ean cannot be combined with …"). `page` / `limit` still apply |
| `brand` | brand id, exact name or slug, trimmed, ≤ 100 characters | brand filter (added 2026-11, additive): the brand **id** from `GET /api/v1/brands` (= `manufacturer.id` on a card), or the brand's **exact name with letter case ignored** (`ravensburger`), or its slug (`GetApiBrandList::idsCalled()`, only brands the list shows - a secret brand is never found by its name). An unknown id yields an empty result, not 404; a text that is no brand's name is a 422 "No brand is called "…" - … GET /api/v1/brands?query=… finds it." Two brands of one name (a duplicate): the approved one wins, two approved ones are a 422 naming both ids |
| `manufacturer` | the same as `brand` | the older name of `brand`, kept for backward compatibility - the same filter (since 2026-11 it takes a name too; it was UUID only); both sent meaning different brands → 422 on `brand` |
| `artist` | artist id (8-4-4-4-12 hex) | artist filter (added 2026-12, additive): an artist's **id** (= `artists[].id` on a card) - only that artist's puzzles; a puzzle whose picture is kept secret is never found through its artist. Not an id = 422 on `artist`; an unknown id yields an empty result, not 404. There is no artist list endpoint (the cards carry the ids; the website's `/en/puzzle/artists` lists them) |
| `pieces_min`, `pieces_max` | int 1-50000, `pieces_min ≤ pieces_max` (422 otherwise) | inclusive piece-count range; exact count = both equal (`PiecesRange`) |
| `sort` | `best-match` `most-solved` (default) `least-solved` `a-z` `z-a` `easiest` `hardest` | `best-match` (added 2026-10, additive): how well `query` matched - exact barcode or identification number, a whole name, a name starting with it, a word starting with it, a name containing it, a part of a code - then most solved; without `query` it is `most-solved`. The default stays `most-solved` also with a `query` (the website defaults to best match while a term is typed). `easiest` / `hardest` are **members-only → 403** `sort=easiest requires an active membership` (the website silently falls back, the API is explicit) |
| `difficulty` | comma list of `very_easy` `easy` `average` `challenging` `hard` `very_hard` | tier filter, **members-only → 403**; each token must be valid (422) |
| `page` | int 1-500, default 1 | |
| `limit` | int 1-100, default 20 | |

No filter at all lists the whole catalog (most solved first) - the catalog is public, scraping is bounded by the caps (≤ 100 items per page, ≤ 500 pages) and the rate limit. Invalid input is a `422 application/problem+json` with `violations[].propertyPath`, never a 500.

**Rate limit:** 60 requests per minute per token owner (`api_puzzle_search` sliding window in `config/packages/rate_limiter.php`; key = player id for PAT / authorization-code tokens, client id for `client_credentials`). Over the limit → `429` with `Retry-After` (seconds). A 422 never consumes the budget (validation runs first).

**Response** `{ count, total, page, limit, has_more, puzzles: [ … ] }` - `count` is this page, `total` the whole result. Each card:

```json
{ "id": "018d0003-0000-0000-0000-000000000002", "name": "Puzzle 2", "alternative_name": "Hádanka 2",
  "alternative_names": [ { "name": "Hádanka 2", "language": "cs" }, { "name": "Rätsel 2", "language": "de" } ],
  "manufacturer": { "id": "018d0002-0000-0000-0000-000000000001", "name": "Ravensburger" },
  "pieces_count": 500, "image": "puzzles/…/box.jpg", "image_url": "https://img.myspeedpuzzling.com/…/box.jpg", "ean": "4005556123456", "identification_number": null,
  "is_available": true, "is_approved": true,
  "statistics": { "solved_times": 41,
                  "solo": { "count": 30, "fastest_seconds": 1500, "average_seconds": 2160, "slowest_seconds": 3900, "median_seconds": 2040 },
                  "duo":  { "count": 8,  "fastest_seconds": 1180, "average_seconds": 1320, "slowest_seconds": 1700, "median_seconds": 1290 },
                  "team": { "count": 3,  "fastest_seconds": null, "average_seconds": null, "slowest_seconds": null, "median_seconds": null } },
  "difficulty": { "score": 1.18, "level": "challenging", "confidence": "medium", "sample_size": 14 },
  "prediction": { "predicted_seconds": 1890, "range_low_seconds": 1790, "range_high_seconds": 2010,
                  "range80_low_seconds": 1690, "range80_high_seconds": 2140,
                  "is_personalized": true, "personal_solve_count": 3, "predicted_attempt_number": 4, "last_time_seconds": 2100 },
  "solves": { "solo": { "count": 3, "best_time_seconds": 1700, "last_time_seconds": 1700, "first_solved_at": "2026-07-30T10:12:45+00:00", "last_solved_at": "2026-08-09T14:30:00+00:00" },
              "duo":  { "count": 0, "best_time_seconds": null, "last_time_seconds": null, "first_solved_at": null, "last_solved_at": null },
              "team": { "count": 0, "best_time_seconds": null, "last_time_seconds": null, "first_solved_at": null, "last_solved_at": null } } }
```

- `ean` is every barcode of the puzzle, `", "`-separated (a puzzle may carry one per edition or region), each as printed under the barcode: since 2026-10 a UPC-A keeps its 12th digit (`"021081241953"`; the catalogue stores it without the leading zero, which is what `ean` showed before) - an EAN-13 or EAN-8 is unchanged. `identification_number` is every brand code, `", "`-separated, in upper case. Design: `docs/features/puzzle-names/README.md` (decision 6).
- `artists` (added 2026-12, additive, the last field of a card): the artists of the puzzle's picture in order, `[{ "id", "name" }]`, `[]` for none - **and for a puzzle whose picture is kept secret** (`hide_until` / `hide_image_until` in the future: its artists are masked like its codes). One batch statement per page (`GetArtists::ofPuzzles`); the detail reads them with its overview (`GetPuzzleOverview::byId()`, no statement more). Design: `docs/features/artists/README.md`.
- `alternative_names` (added 2026-10, additive) is every other name of the puzzle - the titles of its other boxes - in order, each with the BCP 47 language of that box (`cs`, `de`, `pt-BR`, `zh-Hant`) or `null` when it is not known; an empty list when there is none. `alternative_name` keeps its meaning for existing clients: one of those names, the first Czech one, else the first (`PuzzleNames::legacyAlternativeName()`), `null` when the list is empty. Design: `docs/features/puzzle-names/README.md`.
- `statistics` is public, from the precomputed `puzzle_statistics` row (`GetPuzzleStatistics::forPuzzleList`), **always split by discipline** - solo, duo and team are different disciplines and are never merged; a puzzle nobody has solved has zeros and nulls. `count` is the number of recorded solves; `average_seconds` and `median_seconds` are both over **each player's best time** in the discipline (one value per player, so a player who solved the puzzle ten times weighs the same as one who solved it once - the `player_best_per_type` population in `PuzzleStatisticsCalculator`), the median as `percentile_cont(0.5)` rounded to whole seconds (the puzzle page's runtime median is over all attempts of the shown category and differs on purpose). The row is recomputed by `RecalculatePuzzleStatisticsOnSolvingTimeChange` on every solve change; `median_seconds` is `null` for rows written before the medians existed. **Ops note (PR 5a, 2026-08-19): after deploying, run `php bin/console myspeedpuzzling:recalculate-puzzle-statistics` once on the box to backfill medians; until then `median_seconds` is null.**
- The three insight objects are **always present** and `null` means exactly "not available to this token" (never an error, so one client code path works for every kind of token). When present, the object is complete and carries `null` *inside* for "not enough data":
  - `difficulty` - token owner is a member (`ApiTokenOwner::isMember()`); a member looking at a puzzle without a difficulty row gets `{ score: null, level: null, confidence: "insufficient", sample_size: 0 }`
  - `prediction` - member **and** not opted out of time predictions **and** the token may read results (PAT or `results:read`); all fields `null` + `is_personalized: false` when there is nothing to predict from
  - `solves` - the token owner's **own** history (the same row set as `/me/results?type=`, unboxed and suspicious-flagged times included), for a token with a player behind it **and** PAT / `results:read`; always split by discipline like `/me/statistics`
  - a `client_credentials` token has no player ⇒ all three are `null`
- `hide_until` (secret competition puzzles) ⇒ never returned - not in the listing, not by `query`, not by `ean`; `hide_image_until` ⇒ `image: null` and `image_url: null` until the embargo ends.
- **Fixed query cost** (asserted by `PuzzleSearchEndpointTest::testQueryBudgets`): the card builder (`PuzzleResponseFactory`) collects the puzzle ids once and makes one batch call per object - `GetPuzzleStatistics::forPuzzleList`, `GetPuzzleDifficulty::forPuzzleList`, `GetPlayerPredictions::forPuzzles` (itself ≤ 4 queries), `GetPlayerPuzzleSolves::forPuzzles` - each only when the token is entitled; a page of 100 costs the same as a page of 5. Measured: authentication 1 query (PAT) / 3 (OAuth2: access token, player, consent usage) + count + search + statistics + owner profile + solves + [member: difficulty + predictions] - `client_credentials` 3-4, non-member 6 (PAT) / 8 (OAuth2), member 10-11 (PAT) / 12-13 (OAuth2); since 2026-12 + 1 for the cards' artists on `/v1/puzzles` (the detail: none).

#### GET `/api/v1/puzzles/{puzzleId}`

The puzzle detail **is the catalog card** of that one puzzle - exactly the fields above, same names, same order, same values for the same token (`PuzzleDetailEndpointTest::testDetailIsTheCatalogCard` asserts the detail JSON equals the search card JSON). Provider: `PuzzleDetailResponseProvider` → `GetPuzzleOverview::byId` → `PuzzleResponseFactory::card()`, so the gates and the three insight objects are the one code path shared with `GET /api/v1/puzzles`; DTO `PuzzleDetailResponse` (OpenAPI `Puzzle`), built only via `fromCard()`.

- `statistics` is always present (public); `difficulty`, `prediction`, `solves` are **always present** and `null` exactly when the token is not entitled (difficulty: member; prediction: member + not opted out + PAT / `results:read`; solves: a player behind the token + PAT / `results:read`; `client_credentials` ⇒ all three `null`). A member on an unscored, never-solved puzzle gets `difficulty: { …, confidence: "insufficient", sample_size: 0 }`, a `prediction` with `null` fields and `is_personalized: false`, and `solves` with zero counts - objects, not `null`.
- **404** for an unknown or malformed id (validated before any query) **and for a secret competition puzzle** (`hide_until` in the future) - stricter than the website's puzzle page, which shows it by id; `GetPuzzleOverview::byId` loads `hide_until` for this (it does not filter it, the web needs the row). `hide_image_until` ⇒ `image: null` and `image_url: null` until the embargo ends. No 301 to a merge survivor (follow-up).
- Query cost (asserted by `PuzzleDetailEndpointTest::testQueryBudgets`): authentication (0-1 `client_credentials`, 1 PAT, 3 OAuth2) + overview 1 + statistics 1 + [player token: owner profile 1 + solves 1 with PAT / `results:read`] + [member: difficulty 1 + prediction 3-4] - measured `client_credentials` 2-3, non-member 5 (PAT) / 7 (OAuth2), member 9-10 (PAT) / 11-12 (OAuth2); ceilings pinned one above.

### Collection Membership Gating

- **System collection** (`id=default`): All users can list/add/remove items
- **Custom collections**: Only members can create, edit, delete, and manage items
- API returns 403 when non-member attempts members-only collection operation

### Members-Exclusive Data

Puzzle difficulty and player skill tiers are included in responses only if the token owner has active membership. Non-members see `null` for these fields.

An app tells the reasons for a `null` members-only block apart from `GET /api/v1/me` alone: `has_active_membership` (false ⇒ upgrade) and the opt-out flags `time_predictions_opted_out`, `ranking_opted_out`, `streak_opted_out` (true ⇒ the player switched that feature off on the website) — there is deliberately no per-endpoint `unavailable_reason` field.

Puzzle Insights are gated **exactly as on the website** - the token owner (PAT, or the player behind an authorization-code token) must be a member; a `client_credentials` token has no player and therefore no membership. There is deliberately no `/api/v1/players/{id}/…` variant of members-only data: predictions are self-only on the website, and a single member's token must never become a proxy that serves a members-only feature to a third-party app's non-member users.

One service decides this for every provider: `ApiTokenOwner` (`src/Services/Api/`) - `profile()` (the player behind the token, `null` for a machine token, memoised per request), `isMember()`, `canReadResults()` (PAT or `results:read`), `canReadStatistics()`. Providers never `assert($user instanceof ApiUser)` outside `/me/*`; they ask `ApiTokenOwner` and return `null` objects for what the token is not entitled to. Members-only blocks are **nullable objects**: `null` ⇔ "not available to this token" (not a member / machine token / missing scope / opted out); when available, the object is always present and carries `null` inside for "not enough data" (the `GET /me` flags above tell the reasons apart). Design and progress: `docs/features/api/v1-expansion-plan.md`.

#### Insights on lists (collection items, result lists)

The per-puzzle objects of the puzzle card (`statistics`, `difficulty`, `prediction`, `solves` - shapes above, under Puzzles) are appended to every item of the list endpoints, **always present**, `null` when the token is not entitled. The motivating case is a collection of 500 puzzles where an app wants, per item, "how hard is it, how would I do, how often have I solved it" - at a fixed query cost.

| Endpoint | `statistics` | `difficulty` | `prediction` | `solves` |
|---|---|---|---|---|
| `GET /me/collections/{id}/items` (and the item `POST …/items` returns) | always | token owner member | member **and** not opted out **and** PAT / `results:read` | the token owner's own, PAT / `results:read` |
| `GET /players/{id}/collections/{cid}/items` | always | token owner member (a `client_credentials` token never) | the **token owner's own** forecast (member, not opted out, `results:read`) - never the collection owner's (predictions are self-only, N1); the website shows the visitor's predicted time on a friend's collection the same way | the **collection owner's** history, only with `results:read` on the token (the same data `/players/{id}/results` exposes) |
| `GET /me/results`, `GET /players/{id}/results` | always | token owner member | - (no field) | - (no field) |

Private profiles keep today's zeroed `/players/{id}/…` response (`count: 0`, no items) and run no batch query; an empty list runs none either. Puzzle images on these lists honour the `hide_image_until` embargo (`image` / `puzzle_image` and their `_url` are `null` until it ends).

**Fixed query cost** (asserted at two collection sizes by `MyCollectionItemsEndpointTest`, `PlayerCollectionItemsEndpointTest`, `MyResultsInsightsEndpointTest`, `PlayerResultsInsightsEndpointTest`): every provider collects the puzzle ids once and calls `PuzzleResponseFactory::insightsFor($puzzleIds, $solvesOfPlayerId, $includePrediction)` - the same batch method the puzzle cards use - which runs one query per object the token is entitled to (`GetPuzzleStatistics::forPuzzleList`, `GetPuzzleDifficulty::forPuzzleList`, `GetPlayerPredictions::forPuzzles` (≤ 4), `GetPlayerPuzzleSolves::forPuzzles`) and hands back a `PuzzleInsightsBatch` the provider maps onto its items. Measured 2026-08-19 (request only): collection items - `client_credentials` 4-5, non-member 5-6 (PAT) / 7-8 (OAuth2), member 9-11 (PAT) / 13 (OAuth2) on `/me`, 9 on `/players`; result lists - today + 2 (non-member: statistics, owner profile) or + 3 (member: + difficulty), `client_credentials` + 1.

### Puzzle Library Endpoints

The website's puzzle library (`PuzzleLibraryController` and the list pages behind its cards) as the API, read-only: a **library summary** and the four lists that are not collections - **wishlist**, **unsolved puzzles**, **lend/borrow list**, **sell/swap list** (the solved puzzles are `/results`, the collections `/collections`). The scope is `collections:read` - "read the puzzle library"; a PAT reads the owner's own. Write endpoints (add / remove / return) are a follow-up. Plan: `docs/features/api/v1-expansion-plan.md` §7b.

| Endpoint | Source (the page's own query) | Visibility |
|---|---|---|
| `GET /me/library`, `GET /players/{id}/library` | the count queries of `PuzzleLibraryController` (`GetPlayerCollectionsWithCounts`, `GetUnsolvedPuzzles::countByPlayerId` + `GetBorrowedPuzzles::countUnsolvedByHolderId`, `GetWishListItems::countByPlayerId`, `GetLentPuzzles::countByOwnerId` + `GetBorrowedPuzzles::countByHolderId`, `GetSellSwapListItems::countByPlayerId`, `GetPlayerSolvedPuzzles::countByPlayerId`) | per section, below |
| `GET /me/wishlist`, `GET /players/{id}/wishlist` | `GetWishListItems::byPlayerId` (newest first) | the owner's wish-list setting |
| `GET /me/unsolved-puzzles`, `GET /players/{id}/unsolved-puzzles` | `GetBorrowedPuzzles::unsolvedByHolderId` (borrowed, first) + `GetUnsolvedPuzzles::byPlayerId` (one entry per puzzle of any of the player's collections, newest first) | the owner's unsolved-puzzles setting |
| `GET /me/lend-borrow`, `GET /players/{id}/lend-borrow` | `GetLentPuzzles::byOwnerId` (direction `lent`, first) + `GetBorrowedPuzzles::byHolderId` (`borrowed`), each newest first | the owner's lend/borrow setting |
| `GET /me/sell-swap`, `GET /players/{id}/sell-swap` | `GetSellSwapListItems::byPlayerId` (newest first) | always public |

**Visibility** (`PuzzleLibraryVisibility`, `src/Services/Api/`) is the website's rule, in order: the player behind the token always sees their own - also through `/players/{their id}` (exactly as under `/me`); a **private profile hides everything** from anyone else (zeroed, never 403, like every `/players/{id}` endpoint - the website masks only the profile header on these pages, the API keeps its privacy rule); otherwise the section's own setting decides (`public` / `private`; the system collection follows the puzzle-collection setting; the sell/swap list has none and is public). A list the token may not see is `{ player_id, count: 0, items: [] }` and runs no batch query; the summary reports such a section as `count: 0` with its visibility (`"private"` throughout for a private profile - the setting would otherwise promise a public list the token cannot see). A machine token (`client_credentials`) is a stranger.

**Summary** (`GET /me/library`, `GET /players/{id}/library`):

```json
{ "player_id": "018d…",
  "collections": [ { "collection_id": "default", "name": "Default Collection", "description": null, "visibility": "public", "item_count": 5 },
                   { "collection_id": "018d0008-…", "name": "My Trefl Collection", "description": "All my Trefl puzzles", "visibility": "public", "item_count": 3 } ],
  "unsolved":    { "count": 7, "visibility": "private" },
  "wishlist":    { "count": 3, "visibility": "private" },
  "lend_borrow": { "lent_count": 4, "borrowed_count": 2, "visibility": "private" },
  "sell_swap":   { "count": 7 },
  "solved":      { "count": 10, "visibility": "private" } }
```

`collections` are the cards of the library page: the system collection (`default`, the owner's puzzle-collection visibility, listed when public or own) and the custom collections the token may see (all of them for the owner, public ones for others), in the player's own order (never ordered: `default` first, then the newest), each with its `item_count` - the same four fields as `GET /me/collections` plus the count (`LibraryCollectionResponse`). `unsolved` = puzzles of the player's collections not solved yet + borrowed unsolved ones; `solved` = distinct puzzles with a solving time (what `/results` lists).

**List items** follow the collection item (flat puzzle fields `puzzle_id, puzzle_name, manufacturer_name, pieces_count, image, image_url`, then the four insight objects `statistics, difficulty, prediction, solves` - shapes under Puzzles, gates under Insights on lists) plus the list's own fields:

| List | Item fields before the insight objects |
|---|---|
| wishlist | `wishlist_item_id`, puzzle fields, `added_at` |
| unsolved-puzzles | puzzle fields, `added_at` (when it first entered a collection / was lent to the player), `is_borrowed` |
| lend-borrow | `lent_puzzle_id`, `direction` (`lent` / `borrowed`), puzzle fields, `counterparty { player_id: ?string, name }` (the holder of a lent puzzle, the owner of a borrowed one - a registered player's id + display name, or the free-text name; `name: ""` and no id for a returned puzzle, and on another player's list also for a typed name and for somebody the token's player may not see), `lent_at`, `notes` (on another player's list only of a loan the token's player is the other side of, else `null`) |
| sell-swap | `item_id`, puzzle fields, `listing_type` (`sell` / `swap` / `both` / `free`), `price` (number or null), `currency` (the seller's list-wide currency - custom name or ISO code - `null` when not set or the listing has no price), `condition` (`new` / `like_new` / `normal` / `not_so_good` / `missing_pieces`), `comment`, `is_reserved`, `is_published_on_marketplace`, `added_at`, `photos` (absolute URLs through the images host, like a brand's `logo_url`, of the photos of the seller's own copy they chose to show on the listing, in order - empty for none; additive, docs/features/collections/home-collection/README.md "On a listing"), `box` (null, or `name` + `puzzles`: the whole box the offer is for; each puzzle has `puzzle_id`, `puzzle_name`, `manufacturer_name`, `pieces_count`, `image_url`; additive 2026-12-30. When `box` is set, `price` is for the whole box, not for this puzzle: the puzzle fields describe the first puzzle of the box. Only puzzles the website shows, nothing says when there are more). **Who an offer is reserved for is not exposed** (the website shows it to the seller only) |

The four objects are gated exactly as on `/players/{id}/collections/{cid}/items`: `statistics` always; `difficulty` when the **token owner** is a member; `prediction` is always the **token owner's own** forecast (member, not opted out, PAT or `results:read`) - on another player's list as well, because the website shows the visitor their own predicted time next to each puzzle, never the owner's (plan §0 N1); `solves` are the **list owner's** own history (PAT or `results:read` - on `/players` that is the same data `/players/{id}/results` exposes). Puzzle images honour `hide_image_until` (`image: null`, `image_url: null` until the embargo ends; every list query applies it). `hide_until` is not filtered on these lists - like collection items and results, it is the player's own library and a puzzle gets there only through the player's own action.

**Fixed query cost** (asserted at two list sizes by `WishlistEndpointTest`, `UnsolvedPuzzlesEndpointTest`, `LendBorrowEndpointTest`, `SellSwapEndpointTest`; the summary by `LibraryEndpointTest`): `PuzzleLibraryItemsFactory` builds every list from the page's query and one `PuzzleResponseFactory::insightsFor()` batch; `PuzzleLibrarySummaryFactory` runs one count query per visible section. Measured 2026-08-19 (request only; authentication 1 PAT / 3 OAuth2 / 1-2 `client_credentials`): wishlist `/me` 5 (non-member PAT) · 10 (member PAT) · 12 (member OAuth2 with `results:read`), `/players` 4-5 (`client_credentials`) · 8 (non-member) · 13 (member); unsolved-puzzles and lend-borrow (two item queries each) one more: 6 · 11 · 13 / 5-6 · 9 · 14; sell-swap 3 (empty list, no batch) · 10 · 12 / 4-5 · 8 · 13; library summary 11 (PAT) · 13 (OAuth2) own, 11 (`client_credentials`) · 14 (OAuth2) for a complete public library, 8 for a stranger with the default (private) settings; a private profile 5 (OAuth2) / 2 (`client_credentials`) on every path.

### GET `/api/v1/me/puzzles/{puzzleId}/predicted-time`

The API twin of the puzzle page's estimate card and its Puzzle Insights block, same gates. The flat shape predates the insight objects of `GET /api/v1/puzzles` and `GET /api/v1/puzzles/{puzzleId}` and stays as it is (no BC breaks); since PR 2 it is a projection of the very same objects - `MyPredictedTimeResponseProvider` gates through `ApiTokenOwner` and flattens `TimePredictionResponse` / `PuzzleDifficultyResponse` via `PredictedTimeResponse::fromInsights()` (a puzzle without a difficulty row is still `null` here, not `"insufficient"`):

- **Not a member** → every field except `puzzle_id` is `null` (`is_personalized: false`), 200.
- **Member** → `difficulty_score` / `difficulty_level` (`very_easy|easy|average|challenging|hard|very_hard`) / `difficulty_confidence` (`insufficient|low|medium|high`) whenever the puzzle has a difficulty row (`null` otherwise). The prediction (`predicted_seconds`, `range_low_seconds`, `range_high_seconds`, `range80_low_seconds`, `range80_high_seconds`, `is_personalized`, `personal_solve_count`, `last_time_seconds`) comes from `GetPlayerPrediction` — personalized when the owner has solo solves of the puzzle, otherwise the statistical baseline × difficulty estimate, `null` when there is nothing to predict from. Since prediction model v3 (2026-10) `range_low_seconds` / `range_high_seconds` are the calibrated 50 % "likely" window (half of solves land inside it), not the p25-p75 of the difficulty indices any more; puzzles with 1-4 solves get a prediction too. `range80_low_seconds` / `range80_high_seconds` (added 2026-10, additive) are the 80 % range around it - `null` on a prediction stored before model v3 (the `prediction` of `POST /me/solving-times` reads the stored one). Every range is raw seconds; the website rounds windows for display ("53–58 min", `docs/features/puzzle-intelligence/prediction-history.md` "How windows are shown"), the API never does. The same two fields are in every `prediction` object (puzzle list/detail, the puzzle library endpoints, `POST /me/solving-times`).
- **Member who opted out of time predictions** → prediction fields `null`, difficulty still returned (same split as the puzzle page).
- Unknown or malformed puzzle id → 404. Fixed number of queries per call (no per-item fan-out).

### Profile insights (`GET /api/v1/me`, `GET /api/v1/players/{id}`)

The three blocks the profile page shows, under the page's own gates (`templates/player_profile.html.twig`). Built by `ProfileInsightsResponseFactory` (`src/Services/Api/`), one query each; the providers (`CurrentUserResponseProvider`, `PlayerProfileResponseProvider`) decide who sees what.

```json
"rating": [ { "pieces_count": 500, "points": 1532, "rank": 87, "total_players": 1204 },
            { "pieces_count": 1000, "points": 1498, "rank": 120, "total_players": 863 } ],
"skill":  [ { "pieces_count": 500, "tier": "proficient", "percentile": 62.5, "confidence": "medium", "qualifying_puzzles_count": 14 } ],
"badges": [ "supporter" ]
```

- `rating` - the MSP Rating per piece count from `GetPlayerRatingRanking::allForPlayer` (ascending by piece count). **`points = round(elo_rating × 1000)`** - exactly the number the website prints (`PlayerRatingEntry::displayRating()`, `PlayerRatingProfile.html.twig`), never the raw elo; `rank` / `total_players` count the ranked public players of that piece count (plus the player themself). `null` when the player **opted out of rankings** (`ranking_opted_out` on `/me` says so) or the profile is masked; an empty list when the player is not ranked yet.
- `skill` - the skill tier per piece count from `GetPlayerSkill::byPlayerId`: `tier` is one of `enthusiast`, `apprentice`, `proficient`, `advanced`, `expert`, `master`, `legend` (`SkillTier::toApiValue()`), `confidence` one of `insufficient`, `low`, `medium`, `high`. Puzzle Insights, so **members-only for the token owner** (`ApiTokenOwner::isMember()`) - on `/players/{id}` it is the *viewer's* membership that counts, whoever the profile belongs to, exactly as the profile page checks the logged-in visitor; a `client_credentials` token is never a member. Also `null` when the player opted out of rankings or the profile is masked; an empty list when there is no tier yet.
- `badges` - `BadgeType` values from `GetBadges::forPlayer`; always a list (empty for a masked profile).

`GET /api/v1/players/{id}` is the `GET /me` shape without `email`, `membership_ends_at` and the opt-out flags: `id, name, code, avatar, avatar_url, country, city, bio, facebook, instagram, is_private, has_active_membership, rating, skill, badges`. Any OAuth2 token with `profile:read` (machine tokens included - it is public profile data); PAT is `/me/*` only, so 403. **Masked private profile** - the target is private and the token does not belong to that player (a machine token never does): `name, avatar, avatar_url, country, city, bio, facebook, instagram` are `null`, `is_private: true`, `id`, `code` and `has_active_membership` stay, `rating: null`, `skill: null`, `badges: []` - and no insight query runs. The website's "Secret puzzler #CODE" label is presentation; clients render it from `is_private` + `code`. The player behind the token asking for their own private profile gets the full response - and so does a user token (PAT / authorization code) of a player **the private player put on their allow list** (`docs/features/private-profile-allow-list.md`): every `/players/{id}/*` resource then answers as for a public profile, exactly like the website does for that player. **`is_private` always reports the player's own setting**, so it stays `true` in those full responses - clients must not read `is_private: true` as "the fields are masked", check the fields. A machine token has no player and is never on anybody's list. Unknown or malformed id → 404.

**Fixed query cost** (asserted in `PlayerProfileEndpointTest::testQueryBudgets`, `CurrentUserEndpointTest::testRequestQueryBudget*`): `/me` = authentication (OAuth2 3: access token, player, consent usage; PAT 1) + profile + rating + badges + skill (member) + the favorites/followers counts (one query) → 7 / 6 (measured 2026-09-18); `/players/{id}` = authentication + target profile + owner profile (`ApiTokenOwner`, not for a machine token) + the same blocks → member viewer 8, non-member 7, `client_credentials` 4, masked private 5 (auth-code) / 2 (machine token).

### Favorites and followers (`GET /api/v1/me/favorites`, `GET /api/v1/me/followers`)

The favorites link (`player.favorite_players`, a JSON array of player ids - no join table, so no "followed since") in both directions, **`/me` only**: `favorites` is the website's favorite-puzzlers page, `followers` is the reverse lookup the website only uses to notify followers of a new solve - the API is the first place a player can see who follows them. PAT or `profile:read`; a machine token has no "me" (403).

```json
{
  "player_id": "018d…",
  "count": 2,
  "items": [
    { "id": "018d…", "name": "Michael Johnson", "code": "player3", "avatar": null, "avatar_url": null, "country": "de", "is_private": false, "is_mutual": true },
    { "id": "018d…", "name": null, "code": "player2", "avatar": null, "avatar_url": null, "country": null, "is_private": true, "is_mutual": false }
  ]
}
```

- `is_mutual`: on `favorites` the player follows you back, on `followers` you follow them back - so a "follow back" UI needs one call.
- **Private players are counted and listed, but masked** (`name`, `avatar`, `avatar_url`, `country` `null`, `is_private: true`) in both lists, like `GET /players/{id}`. A private player who put the token's player on their allow list is listed unmasked, still with `is_private: true`. For followers this is the point: a private player's favorites list is hidden on the website, so naming them as your follower would leak an entry of it.
- Order: by name (case-insensitive), players without a name then by code; private players last, by code - the order never hints at a masked name.
- One query per list whatever its size (`GetPlayerConnections`, asserted by `PlayerConnectionsEndpointTest`). The reverse lookup is a sequential scan over `player` with a `jsonb @>` containment test - the same cost `NotifyWhenPuzzleSolved` pays on every solve. If it ever shows up, add `custom_player_favorite_players_gin` on `(favorite_players::jsonb)`; the queries already use `@>`.
- Deliberately not there (follow-ups): `/players/{id}/favorites|followers` (followers of someone else are shown nowhere on the website), write endpoints (the `AddPlayerToFavorites` / `RemovePlayerFromFavorites` handlers exist; needs a write scope stripped from `client_credentials`), `followed_at` (needs a `player_favorite` table).

### POST `/api/v1/me/solving-times`

```json
{
    "puzzle_id": "uuid",
    "time": "1:23:45",
    "comment": "Optional comment",
    "finished_at": "2025-12-01T14:30:00+00:00",
    "first_attempt": true,
    "unboxed": false,
    "round_id": "uuid",
    "competition_id": "uuid",
    "series_id": "uuid",
    "group_players": ["#PLAYER_CODE", "Guest Name"]
}
```

- `time` format: `HH:MM:SS` or `MM:SS`
- `group_players`: player codes prefixed with `#`, or plain names for unregistered players - at most 200 characters each, a longer one
  is a 422 on `group_players`
- `finished_at` (optional): the calendar day of the solve. Without it a **new** result gets today's day in the owner's time zone (`timezone` of `GET /me`, else UTC) and the answer names it (since 2026-12-28; before, it stayed without a day); a result with `round_id`, `competition_id` or `series_id` stays without one. A retry with the same `Idempotency-Key` keeps the first request's day, also after midnight.
- **What a `PUT` leaves out stays as it is** (since 2026-12-28; before, leaving out `time`, `comment`, `finished_at`, `first_attempt`, `unboxed` or `group_players` removed what was stored - a pair's result became a solo one). Only what is sent changes: `null` removes the `time`, the `comment` and the day; `first_attempt: false` and `unboxed: false` take the mark off (`null` is refused); `group_players: []` makes it a solo result (`null` is refused). `Api\V1\TellsWhatWasSent`. One consequence on purpose: a result whose time is removed is no first try any more, unless the request sends `first_attempt: true`.
- `round_id`, `competition_id`, `series_id`: optional, nullable - the event the time belongs to, see **Linking a time to an event** below.
- Photo uploads not supported via API (use the website)
- **`pieces_placed`** (optional, since 2026-11, additive - `docs/features/competitions-management/unfinished-results-plan.md`): the competition round's time ran out with this many pieces placed - an **unfinished result**, never ranked, no solve. It needs a round with a time limit for the puzzle and solo/duo/team: `round_id`, `competition_id`, or a `series_id` whose edition is found by the puzzle. `1 ≤ pieces_placed < the puzzle's pieces`. With `pieces_placed`, `time` is optional and is the **total time** when the puzzlers finished afterwards - it must be over the limit; the response's `time_seconds` is `null`, `pieces_placed` / `finished_later_seconds` carry it. Without `pieces_placed` `time` is required exactly as before (the same `This value should not be blank.` violation on `time`). Refused (no such round, pieces out of range, a total within the limit): `422` with a violation on `pieces_placed` or `time` (`UnfinishedResultViolation`), nothing saved - the same rule as the website (`Value\UnfinishedResult`).
- **`PUT` and unfinished results**: `pieces_placed` saves the result as unfinished (from a finished or relax one too), `time` = the optional total: left out, a stored total stays (`null` removes it), but the time of a finished result is never taken as one. An unfinished result sent **without** `pieces_placed` **and without** `time` stays unfinished with its stored pieces and total - an older client that reads a `null` time and sends it back never turns it into a relax solve; with a `time` and no `pieces_placed` it becomes a finished result. (Until step 4 the `PUT` of an unfinished result answered 422 `unfinished_result_not_editable`; that refusal is gone.) Turning an unfinished result into a relax solve is possible on the website only.
- **`Idempotency-Key` header** (optional, any string, e.g. a UUID the app generates once per result and reuses on every retry): the result id is derived from it - UUIDv5 of `<playerId>|<key>` in a fixed namespace (`CreateSolvingTimeProcessor::IDEMPOTENCY_NAMESPACE`) - so a retry of a request whose answer got lost creates nothing and is answered with the saved result: same status (201), same body, built from the stored result. A retry is recognised by its content: the same `puzzle_id`, `time` and finish day as the stored result (other fields may differ - the stored result wins). A key reused for a **different** result is refused: `422 application/problem+json`, `"type": "/errors/idempotency_key_reused"`, nothing saved (`IdempotencyKeyReused`). Keys are per player and never expire; two requests with the same key in flight at once are serialised by a transaction-scoped advisory lock, so the second one gets the replay, never an error. Without the key, an identical request (every field) sent again within 10 s gets the same answer (the add handler's safety net, `GetRecentIdenticalSolvingTime`). Both are logged as `resend_caught` in `result_duplicate_prevention` - see `docs/features/duplicate-results.md`. Results created through the API carry `created_via = api`.

Response (`SolvingTimeResponse`, shared with `PUT …/solving-times/{timeId}`):

```json
{
    "time_id": "uuid", "puzzle_id": "uuid", "time_seconds": 5025, "finished_at": "2025-12-01T14:30:00+00:00",
    "first_attempt": true, "unboxed": false, "comment": "Optional comment",
    "round_id": null, "competition_id": null, "series_id": null,
    "prediction": { "predicted_seconds": 1890, "range_low_seconds": 1790, "range_high_seconds": 2010,
                    "range80_low_seconds": 1690, "range80_high_seconds": 2140,
                    "is_personalized": true, "personal_solve_count": 1, "predicted_attempt_number": 2, "last_time_seconds": 2100 }
}
```

- `round_id`, `competition_id`, `series_id` - the event link **as saved**, read from the stored time after the save (also on `PUT` and on the `Idempotency-Key` replay): the round the time is in, the one-time event or edition it is linked to (picked, or the edition MySpeedPuzzling found for a series), and the series picked - else the series of the linked edition. Until 2026-10 a `PUT` always answered `round_id: null` and neither carried the other two.
- `time_seconds` - the submitted `time` parsed with the same parser the handler stores from (`SolvingTime::fromUserInput`), so it is the number that lands in the database (`"1:23:45"` ⇒ `5025`, `"25:10"` ⇒ `1510`). Filled on `POST` since PR 4 of the expansion plan (it used to be `null`); still `null` on `PUT`.
- `prediction` - the time prediction that applied **before** this solve, the one the website shows on the added-time recap page (`AddedTimeRecapController`): the new time is excluded from the prediction query, so `personal_solve_count` is the count before it, `predicted_attempt_number` the attempt this time was, and `last_time_seconds` the previous solve - an app can show "12% faster than predicted" right after submitting. Same shape as the `prediction` object on puzzle cards (Puzzles above). Gates, exactly as on the recap page plus the API's own read rule: **solo** time (`group_players` empty), a time present, the token owner a **member** who has **not opted out** of time predictions, and PAT or `results:read` on the token (`solving-times:write` alone writes, it does not read insights) - `null` otherwise; a `client_credentials` token never reaches `/me/*` at all. When present, the object is always complete: the statistical (baseline × difficulty) estimate comes with `is_personalized: false` and the three `personal_*`/`last_*` fields `null`; every field `null` when there is nothing to predict from. Always `null` on `PUT` (the "before" prediction is a property of creating a time).
- **Query cost** (asserted in `CreateSolvingTimePredictionEndpointTest`, request only, PAT): the create itself already runs the `PuzzleSolved` event's synchronous recalculations (statistics, intelligence, wishlist removal, notifications), so its count depends on the data - measured 2026-08-19 with the prediction switched off: 28-35 for a solo time, 21 for a duo time. On top of that the feature adds the owner profile (1, `ApiTokenOwner`, only when the time is solo and the token may read results) and `GetPlayerPrediction::forPuzzle` (≤ 5: personal - solves, pieces, player ratio, global ratio(s); statistical - solves + 1) only for an eligible request; a group time adds nothing.

### Deleting, and keeping a local copy in sync

`DELETE /api/v1/me/solving-times/{timeId}` (tracker only, 204 / 403 / 404), `POST /api/v1/me/solving-times/lookup`
(which of ≤ 500 `time_ids` still exist: `found` / `deleted` / `missing`) and `GET /api/v1/me/solving-times/deleted`
(tombstones since a moment, cursor pages of 1000) - design of record [solving-time-sync.md](solving-time-sync.md)
(2026-10-27), together with the graveyard every deleted time goes to. Compare by `time_id` only: a time keeps its id
when its puzzle is merged into another one (`puzzle_id` changes) and when a group edit moves it between the solo / duo /
team lists of `GET /me/results` (that list is complete in one response - every attempt, no pagination).

### Linking a time to an event

Design of record: [high-frequency-series.md](../events-page/high-frequency-series.md) "API v1" (2026-10). Three optional fields on `POST /api/v1/me/solving-times`; `competition_id` and `series_id` on `PUT …/{timeId}` too (`round_id` is POST only - on an edit the round always follows the competition):

| Field | Links the time to | Kind of link |
|---|---|---|
| `round_id` | that competition round and its competition | explicit |
| `competition_id` | a one-time event or an **edition** of a series (ids: `GET /api/v1/competitions`, a competition detail) | explicit |
| `series_id` | a **series** (ids: `GET /api/v1/series`) - MySpeedPuzzling finds the edition | a *series pick*: matched to an edition, or a result of the series without one |

- **A series pick**: MySpeedPuzzling finds the edition by the website's one matching rule (`SeriesEditionMatch`): (1) by the puzzle - an edition with a round of the time's category (solo / pair / team, from `group_players`) holding the puzzle, the one nearest to the finish day; (2) else by the date - exactly one edition whose days ±1 day hold the finish day (`finished_at`, else when it was saved) and whose rounds, if any, accept the category; (3) else **no edition** - `competition_id: null`, `series_id` set. That is a valid, permanent answer, never an error: the result counts for the series and is matched later, as soon as a fitting edition appears (the series reconcile). The API never asks to choose. The round follows the edition found.
- **Precedence** `round_id` > `competition_id` > `series_id`: the most specific one links the time, **explicitly** (never a series pick). Sent together they must agree - `competition_id` = the round's competition, `series_id` = the series the round's competition / `competition_id` is an edition of - else **`422`** `application/problem+json` with one violation whose `propertyPath` is `competition_id` (not the round's competition) or `series_id`; nothing is saved.
- **`404`** before anything is saved for an unknown, malformed or **not publicly visible** id (a draft, waiting for approval, rejected, an edition of such a series): `CompetitionRoundNotFound`, `CompetitionNotFound`, `CompetitionSeriesNotFound`. A `404` wins over a disagreement.
- **`PUT`**: both fields omitted (or `null`) keep the link **exactly** - an explicit link stays explicit, a series pick stays a series pick (passed on as the series, so its edition is found again for the edited time like on every web edit; passing the edition found would turn it into an explicit link). To keep a time automatic, send only `series_id` (or echo both `competition_id` and `series_id` of the answer unchanged) - `competition_id` alone makes it an explicit link to that edition. Either field changes the link by the rules above; the time's **current** competition or series (its series pick, or the series of its linked edition) is accepted even when it is no longer publicly visible - the edit form's include-current rule. A link cannot be removed through the API (P17). Before 2026-08-19 a `PUT` silently detached the time from its competition.
- Checked in the processors before dispatching (`SolvingTimeEventLinkResolver`): the handlers save a time without a link they cannot use (the web form's fallback), and their exceptions would reach the client wrapped. No membership gate - events are public.
- **Query cost** (asserted in `CreateSolvingTimeEndpointTest` / `UpdateSolvingTimeEndpointTest`): `competition_id` adds the competition and its visibility (2) plus the round derived from it (2) - what linking a competition costs anyway; `series_id` adds the series, the matching rule and the edition found (3) plus the same round derivation (2). Keeping a series pick on `PUT` costs 2 more than keeping an explicit link to the same edition (the series, the rule). The response reads the saved time from memory.

```http
POST /api/v1/me/solving-times
{"puzzle_id": "01999d3c-0000-7000-8000-00000000a001", "time": "1:12:09", "finished_at": "2026-10-07T21:40:00+02:00",
 "group_players": ["Guest Puzzler"], "series_id": "01999d3c-0000-7000-8000-00000000b001"}

201
{"time_id": "01999d3c-0000-7000-8000-00000000c001", "puzzle_id": "01999d3c-0000-7000-8000-00000000a001",
 "time_seconds": 4329, "finished_at": "2026-10-07T21:40:00+02:00", "first_attempt": false, "unboxed": false,
 "comment": null, "round_id": "01999d3c-0000-7000-8000-00000000d001",
 "competition_id": "01999d3c-0000-7000-8000-00000000e001", "series_id": "01999d3c-0000-7000-8000-00000000b001",
 "prediction": null}
```

The pair's time of the series "Lantern Weekly Jam" (`…b001`) was matched to its edition "Jam No. 154" (`…e001`), whose pairs round (`…d001`) holds the puzzle. Not identified: `"round_id": null, "competition_id": null, "series_id": "…b001"`. `{"competition_id": "…e001", "series_id": "…f001"}` with another series: `422`, `"violations": [{"propertyPath": "series_id", "message": "series_id must be the series the competition is an edition of."}]`.

### Image URLs

Since 2026-12-22 (additive) every field that holds a picture's **storage path** has a sibling with its **absolute URL**:

| Path (deprecated) | URL | Where |
|---|---|---|
| `avatar` | `avatar_url` | `/me`, `/players/{id}`, `/me/favorites`, `/me/followers` |
| `image` | `image_url` | puzzle cards and detail, collection items (`POST …/items` too), wishlist, unsolved puzzles, lend/borrow, sell/swap, round puzzles of a competition, every `…/manage/…` answer |
| `puzzle_image` | `puzzle_image_url` | `/me/results`, `/players/{id}/results` |
| `logo`, `effective_logo` | `logo_url`, `effective_logo_url` | competitions (list + detail), series |

- **Clients use the `_url` field and treat it as opaque**: do not parse it and do not build one from a path - the host, the format and the size may change.
- The URL is null exactly when there is no picture to show: none was uploaded, or it is masked - a private player, `hide_image_until`, a round puzzle with `image_only` (with `entirely` the whole puzzle is left out). It is built from the already masked path (`ApiImageUrl`), so it can never show more than the path field does. On `…/manage/…` organisers see their secret puzzles' pictures, path and URL.
- The path fields keep their name, value and nullability. They are deprecated in the documentation only (`deprecated: true` in the OpenAPI schema): no response header, no removal date.
- One size per kind: puzzle pictures (`image_url`, `puzzle_image_url`) fit 400×400 px (`puzzle_medium`, `ApiImageUrl::ofPuzzle()`), avatars and logos 200×200 px (`puzzle_small`, `ApiImageUrl::of()`).
- `logo_url` of `/brands` and `photos` of a sell/swap item were URLs from the start (the original file) and have no path field.
- A new response with a picture carries the URL field too, right after the path - `ImageUrlFieldsTest` checks the whole OpenAPI document.

### Privacy

- `/api/v1/me/*` always returns full data for the token owner
- `/api/v1/players/{id}/*` returns empty/zeroed data for private profiles (not 403); `/api/v1/players/{id}` itself returns the masked shape (`is_private: true`, `id` + `code` + `has_active_membership`, everything else `null` / `[]`)
- the puzzle-library lists also follow the owner's per-list visibility settings (zeroed, not 403), the library summary reports a hidden section as `count: 0` + its visibility
- `/api/v1/me/favorites` and `/api/v1/me/followers` list private players masked (code only) - the one place `/me` data is not "full", because it is about *other* players
- Hidden players are never returned in service-to-service queries

### Error Handling

- Missing/invalid/expired token: 401
- Missing scope: 403
- `client_credentials` token on any `/api/v1/me/*` endpoint: 403 (no user context)
- Non-existent player UUID: 404
- Unknown, malformed or not publicly visible `round_id` / `competition_id` / `series_id` on a solving-time write: 404, nothing saved
- Membership required: 403 with message
- Validation error: 422 (event ids that disagree: a violation on `competition_id` / `series_id`)
- Error format: `application/json` and `application/problem+json` (RFC 7807)

## OAuth2 Client Registration

### Self-Service Flow

1. User accepts the Fair Use Policy at `/en/fair-use-policy` (required before accessing the form)
2. User navigates to `/en/request-api-access` (linked from `/en/for-developers` and profile settings)
3. Fills in Symfony form: app name, description, purpose, application type (confidential/public), scopes, redirect URIs
4. Admin receives email notification about the new request
5. Admin reviews at `/admin/oauth2-requests` — approve or reject with reason
6. **On approval:** User receives email with a one-time credential claim link (valid 7 days)
7. User clicks link → sees client ID + secret once → saves them securely
8. Credentials are never shown again after claiming - the client stores only a hash of the secret (see "Client secrets are stored hashed")

### Credential Management

- Users can view their applications in profile settings ("My Applications" section)
- Approved apps can reset credentials (generates new secret, revokes all tokens, new claim link) - the `ResetOAuth2ClientCredentials` handler exists, but no page dispatches it yet

### CLI Client Management

```bash
php bin/console myspeedpuzzling:oauth2:create-client "App Name" app-identifier \
    --redirect-uri=https://example.com/callback \
    --grant-type=authorization_code \
    --grant-type=refresh_token \
    --scope=profile:read
```

Add `--public` for public clients (PKCE required, no secret).

```bash
php bin/console myspeedpuzzling:oauth2:list-clients
```

## Audit Trail and usage statistics

- Every authenticated `/api/v1` request is counted per caller (PAT, OAuth2 app for a player, OAuth2
  `client_credentials`), request type and UTC day - `docs/features/api/usage-statistics.md`. Redis
  counters on `kernel.terminate`, copied into `api_usage_day` / `api_caller_day` every 5 minutes.
- **`last_used_at`** of PATs and of `oauth2_user_consent` is stamped by that copy (up to 5 minutes
  late). Before 2026-10-07 the PAT one was set in `PatAuthenticator` but never saved on a read, so
  no PAT had one.
- Players see their usage at `/en/account/api-usage` (linked from every token and app on edit
  profile), admins at `/admin/api-usage`.

## Security Architecture

Two authenticators on the `api` firewall (`^/api/v1/`):
- `PatAuthenticator` — handles `Token msp_pat_*` header (custom scheme, not Bearer), creates `PatUser` with `ROLE_PAT`
- OAuth2 authenticator (from bundle) — handles `Bearer` JWT tokens, creates `OAuth2User` with scope-based roles

PAT uses `Authorization: Token ...` (not `Bearer`) to avoid collision with the OAuth2 authenticator which intercepts all `Bearer` tokens.

Both `PatUser` and `OAuth2User` implement the `ApiUser` interface (`getPlayer(): Player`).

Access control:
- `^/api/v1/me` → `ROLE_PAT` or `ROLE_OAUTH2_USER` (`PatUser::ROLE` / `OAuth2User::ROLE`) — i.e. a token with a
  player behind it. A `client_credentials` token is authenticated too (as the bundle's `ClientCredentialsUser`, no
  roles), and under `IS_AUTHENTICATED_FULLY` it used to reach the providers, fail `assert($user instanceof ApiUser)`
  and return 500; now it gets 403
- `^/api/v1/players/[^/]+/?$` → `ROLE_OAUTH2_PROFILE:READ` (the public profile; the regex ends at the id segment so it cannot shadow the per-scope rules below)
- `^/api/v1/players/.*/results` → `ROLE_OAUTH2_RESULTS:READ`
- `^/api/v1/players/.*/statistics` → `ROLE_OAUTH2_STATISTICS:READ`
- `^/api/v1/players/.*/collections` → `ROLE_OAUTH2_COLLECTIONS:READ`
- `^/api/v1/players/.*/(library|wishlist|unsolved-puzzles|lend-borrow|sell-swap)` → `ROLE_OAUTH2_COLLECTIONS:READ` (the puzzle library)
- `^/api/v1/competitions/[^/]+/manage` → `ROLE_PAT` or `ROLE_OAUTH2_USER` (competition management - a user behind the token; the operations add `competitions:write` and the organiser check). Above the next row - the first match wins
- `^/api/v1/competitions` → `IS_AUTHENTICATED_FULLY` (PAT or any OAuth2 token, no specific scope)
- `^/api/v1/puzzles` → `IS_AUTHENTICATED_FULLY` (PAT or any OAuth2 token, no specific scope; members-only parts of the response are gated per token owner inside the providers)
- `/api/v1/series` has no `access_control` row - its operation's own `security: IS_AUTHENTICATED_FULLY` (PAT or any OAuth2 token, no specific scope; 401 without a token - `SeriesListEndpointTest`)
- `/api/v1/leagues` and `/api/v1/leagues/{id}` likewise (`LeaguesApiV1Test`)

## Fair Use Policy

Full policy page at `/en/fair-use-policy` with 10 sections: welcome, rate limits, permitted use, data ownership, API keys, monitoring, attribution, community, policy updates, and contact.

**Acceptance flow:** Users must read the full policy and click "I Accept the API Usage Policy" at the bottom. Acceptance is stored as `fairUsePolicyAcceptedAt` on the `Player` entity. Until accepted, PAT generation and OAuth2 client request forms are locked with a CTA to read and accept the policy.

**Enforced limits:** `GET /api/v1/puzzles` - 60 requests per minute per token owner (`429` + `Retry-After`, see Puzzles above); `POST /api/v1/me/solving-times/lookup` + `GET /api/v1/me/solving-times/deleted` - 60 per minute per token owner together (`api_solving_time_sync`, same 429). Other endpoints are not rate-limited beyond the policy (yet).

- Controller: `FairUsePolicyController` (GET), `AcceptFairUsePolicyController` (POST)
- Message: `AcceptFairUsePolicy` → `AcceptFairUsePolicyHandler`

## CORS

Configured in `config/packages/nelmio_cors.php` with `allow_origin: ['*']` globally.

## Conventions: camelCase PHP, snake_case JSON

The wire format of the API is snake_case (`puzzle_id`, `is_private`, `predicted_seconds`, ...) and is a contract. The PHP DTOs in `src/Api/V1` use the project's camelCase standard (`$puzzleId`) — the mapping is automatic in both directions:

- `config/packages/api_platform.php` sets `name_converter: serializer.name_converter.camel_case_to_snake_case`, which API Platform applies to the resources it serializes, to request inputs (`puzzle_id` → `$puzzleId`), to the OpenAPI schema and to the `propertyPath` of validation violations;
- `src/Services/Api/ApiDtoNormalizer.php` applies the same converter to the **nested** DTOs (statistics groups, cards inside a list, rating entries, ...), which the framework serializer would otherwise emit camelCase — scoped to `SpeedPuzzling\Web\Api\*` non-resource classes so nothing else in the application changes;
- `phpcs.xml` enforces camelCase in `src/Api/` (`Squiz.NamingConventions.ValidVariableName`), so a snake_case property cannot come back.

Adding a field therefore means writing it in camelCase; the JSON key follows. The 2026-08-19 migration was verified by a byte-identical OpenAPI export before/after and the full API test suite (which asserts JSON keys).

## Deprecated: V0 Legacy API

> **Deprecated** — Do not develop further. Kept for backward compatibility only.

`GET /api/v0/players/{playerId}/results?token=...` — effectively unauthenticated. Lives in `src/Controller/Api/V0/`.

## Internal APIs (not for public use)

### Internal admin API (`/internal-api/`)

Admin-only operations for Claude Code and curl - catalogue moderation, feature requests, and creating/editing
competitions, their rounds and puzzles. Static bearer token `INTERNAL_API_TOKEN`, its own firewall, not in `/api/docs`,
not reachable with a PAT or an OAuth2 token: [`docs/features/internal-api.md`](../internal-api.md) (+ OpenAPI spec
[`internal-api.openapi.yaml`](../internal-api.openapi.yaml)).

### Stopwatch API (`/api/stopwatch/`)

Session-authenticated timer management for the web app's Stimulus controller.

## Environment Variables

| Variable | Description |
|----------|-------------|
| `OAUTH2_PRIVATE_KEY` | RSA private key for signing tokens |
| `OAUTH2_PUBLIC_KEY` | RSA public key for verifying tokens |
| `OAUTH2_PASSPHRASE` | Private key passphrase (empty in dev) |
| `OAUTH2_ENCRYPTION_KEY` | Encryption key for refresh tokens |

## Database Tables

| Table | Description |
|-------|-------------|
| `personal_access_token` | PAT storage (hashed tokens, audit trail) |
| `oauth2_client` | Registered OAuth2 clients |
| `oauth2_client_request` | OAuth2 client registration requests (pending/approved/rejected) |
| `oauth2_access_token` | Issued access tokens |
| `oauth2_authorization_code` | Short-lived auth codes (10 min) |
| `oauth2_refresh_token` | Refresh tokens (1 month) |
| `oauth2_user_consent` | User consent per client/scope with `last_used_at` tracking |
| `api_usage_day` | Requests per caller, request type, status class and UTC day (usage statistics, 24 months) |
| `api_caller_day` | Busiest minute and last request per caller and UTC day (usage statistics, 24 months) |

## Key Files

| File | Purpose |
|------|---------|
| `src/Security/ApiUser.php` | Shared interface for PAT and OAuth2 users |
| `src/Security/PatUser.php` | PAT user with `ROLE_PAT` |
| `src/Security/PatAuthenticator.php` | PAT token authenticator |
| `src/Security/OAuth2User.php` | OAuth2 user (implements `ApiUser`) |
| `src/Security/OAuth2UserProvider.php` | Loads Player by UUID from JWT |
| `src/Entity/PersonalAccessToken.php` | PAT entity (hashed token, audit fields) |
| `src/Entity/OAuth2/OAuth2ClientRequest.php` | Client registration request entity |
| `src/Entity/OAuth2/OAuth2UserConsent.php` | Consent entity with `lastUsedAt` |
| `src/Api/V1/` | All API Platform resources, providers, and processors |
| `src/Api/V1/PuzzleListResponse.php` | `GET /api/v1/puzzles` resource: the single declaration of its query parameters (validation + OpenAPI) |
| `src/Api/V1/PuzzleDetailResponse.php` | `GET /api/v1/puzzles/{puzzleId}` resource - the card of one puzzle, built only via `fromCard()` (provider `PuzzleDetailResponseProvider`) |
| `src/Api/V1/LibraryResponse.php`, `WishlistResponse.php`, `UnsolvedPuzzlesResponse.php`, `LendBorrowResponse.php`, `SellSwapResponse.php` | The puzzle-library resources, each with its `/me/…` and `/players/{playerId}/…` operation (providers `My*ResponseProvider` / `Player*ResponseProvider`) |
| `src/Api/V1/PlayerConnectionsResponse.php`, `PlayerConnectionResponse.php`, `src/Query/GetPlayerConnections.php` | `/me/favorites` + `/me/followers` (providers `MyFavoritesResponseProvider` / `MyFollowersResponseProvider`); `countsOf()` feeds `favorites_count` / `followers_count` on `/me` |
| `src/Services/Api/PuzzleLibraryVisibility.php`, `PuzzleLibraryItemsFactory.php`, `PuzzleLibrarySummaryFactory.php` | The website's library visibility rule; the list items (one insights batch per list); the summary counts |
| `src/Api/V1/SeriesListResponse.php`, `SeriesListItemResponse.php`, `src/Query/GetApiSeriesList.php` | `GET /api/v1/series` (provider `SeriesListResponseProvider`) - the publicly visible series, one statement |
| `src/Api/V1/League*Response.php`, `LeagueListResponseProvider.php`, `LeagueDetailResponseProvider.php`, `src/Query/GetApiLeagueList.php`, `src/Services/Api/LeagueValueText.php` | `GET /api/v1/leagues` + `/{id}` - published leagues of public homes, the public view for the token's player |
| `src/Services/Api/SolvingTimeEventLinkResolver.php` | The event link of the solving-time writes: `round_id` / `competition_id` / `series_id` checked (404 / 422) before dispatching, the precedence, `PUT` keeping the link |
| `src/Api/V1/PuzzleResponse.php` | The puzzle card (+ `PuzzleNameResponse`, `PuzzleStatisticsResponse`, `PuzzleDifficultyResponse`, `TimePredictionResponse`, `PlayerSolvesResponse`) |
| `src/Services/Api/ApiTokenOwner.php` | The single membership / scope gate behind every provider |
| `src/Services/Api/PuzzleResponseFactory.php` | Builds puzzle cards for the calling token at a fixed query cost (one batch call per object); `insightsFor()` + `PuzzleInsightsBatch` serve the collection-item and result lists with the same batch |
| `src/Api/V1/PlayerProfileResponse.php` | `GET /api/v1/players/{id}` resource (+ `PlayerRatingResponse`, `PlayerSkillResponse`, shared with `CurrentUserResponse`) |
| `src/Services/Api/ProfileInsightsResponseFactory.php` | Builds the profile insight blocks (MSP Rating, skill tiers, badges), one query each |
| `tests/ProfileInsightsSeeding.php` | Test trait seeding `player_elo` / `player_skill` / `badge` rows (the fixtures carry none) |
| `src/Query/GetPuzzleStatistics.php`, `GetPlayerPuzzleSolves.php` | Batch queries behind the cards' `statistics` and `solves` objects |
| `tests/QueryCountAssertions.php`, `tests/OpenApiAssertions.php` | Test traits: query budgets via the profiler, parameter documentation via `/api/docs.jsonopenapi` |
| `src/Controller/FairUsePolicyController.php` | Fair use policy page |
| `src/Controller/AcceptFairUsePolicyController.php` | Accept FUP action |
| `src/Controller/CreatePersonalAccessTokenController.php` | PAT generation |
| `src/Controller/RevokePersonalAccessTokenController.php` | PAT revocation |
| `src/Controller/OAuth2/RequestApiAccessController.php` | OAuth2 client registration form. Its typed words stay on the device until they are sent (`kept-words`); no secret is typed here, and a field with one must never be kept |
| `src/Controller/OAuth2/ClaimOAuth2CredentialsController.php` | One-time credential display |
| `src/Controller/Admin/OAuth2ClientRequests*.php` | Admin review pages |
| `src/FormType/RequestApiAccessFormType.php` | OAuth2 request Symfony form type |
| `src/FormData/RequestApiAccessFormData.php` | OAuth2 request form data with validation |
| `src/EventSubscriber/ApiUsageSubscriber.php` | Counts every authenticated request (usage statistics) |
| `src/EventSubscriber/OAuth2ClientCredentialsScopeSubscriber.php` | Strips write scopes from `client_credentials` tokens |
| `src/Security/OAuth2/ScopeAwareBearerTokenResponse.php` | Adds granted `scope` to the token response |
| `src/Value/OAuth2Scope.php` | Scope enum: available list, auth-code-only flag, role name derivation |
| `config/packages/security.php` | Firewalls and access control |
| `config/packages/league_oauth2_server.php` | OAuth2 config (scopes, grants, TTLs) |
| `config/packages/api_platform.php` | API Platform config and Swagger |
| `templates/oauth2/request-api-access.html.twig` | Client registration form |
| `templates/oauth2/claim-credentials.html.twig` | One-time credential display |

## Client secrets are stored hashed (since 2026-11-16, bundle 2.0)

`league/oauth2-server-bundle` 2.0 verifies a confidential client's secret **only as a hash**
(`league.oauth2_server.password_hasher` = `NativePasswordHasher`: bcrypt, cost 13); a plaintext secret in
`oauth2_client.secret` would refuse its client. `ClientManager::save()` does not hash, so every place that
creates or changes a secret hashes it first, with that same service
(`#[Autowire(service: 'league.oauth2_server.password_hasher')]`):

- `src/MessageHandler/ApproveOAuth2ClientRequestHandler.php` - new client
- `src/MessageHandler/ResetOAuth2ClientCredentialsHandler.php` - new secret on the same client (`setSecret()`; no UI
  dispatches the reset yet)
- `src/ConsoleCommands/OAuth2CreateClientConsoleCommand.php` - prints the plain secret once
- `tests/DataFixtures/OAuth2ClientFixture.php` (the test env runs the hasher at cost 4, `config/services_test.php`)

**A secret is shown once.** The plain secret lives only on `oauth2_client_request.client_secret` until the claim
page shows it (`markCredentialsClaimed()` nulls it), or on the console output of `create-client`. Nothing can show
it again: a lost secret means a reset (new secret, existing tokens revoked).

**Existing secrets** were hashed by the hand-written data migration `Version20261116140000` (same logic as
`league:oauth2-server:rehash-client-secrets`: public clients skipped, already-hashed secrets left alone). Every
client kept its plain secret - only the stored form changed, so no integrator had to do anything. The new container
runs it before it serves, and the old one (bundle 1.2 with its plaintext-migrating hasher) verifies hashes too, so the
blue-green deploy never refused a client. Should a plaintext secret ever appear again (hand-edited row), run
`php bin/console league:oauth2-server:rehash-client-secrets`.

Cost: every confidential token request (`client_credentials`, code exchange, refresh) verifies one bcrypt hash,
~0.2-0.3 s of CPU on `POST /oauth2/token`. The `secret` column stays `VARCHAR(128)` (bcrypt is 60 chars).

Other 2.0 changes that did not touch this repo: inactive clients (`active = false`) are refused, `getName()`/`setSecret()`
are on `ClientInterface` (the stock `Client` has them), password and implicit grants default to off (we set both
explicitly), `GrantConfigurator`/`GrantTypeInterface` removed (we have no custom grants), `allow_plaintext_secrets` is
ignored (never set here).
