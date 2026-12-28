---
paths:
  - "src/Controller/Api/**"
  - "src/Controller/OAuth2/**"
  - "src/Services/Api/**"
  - "src/Services/ApiUsage/**"
  - "src/Api/**"
  - "src/**/*OAuth2*"
  - "src/**/*PersonalAccessToken*"
  - "src/**/*PatAuthenticator*"
  - "src/**/*PatUser*"
  - "src/**/*ApiUser*"
  - "src/**/*ApiUsage*"
  - "src/**/*ApiCaller*"
  - "src/**/*FairUse*"
  - "templates/oauth2/**"
  - "templates/for-developers.html.twig"
  - "templates/**/*api*"
  - "config/packages/league_oauth2_server.*"
  - "config/packages/api_platform.*"
  - "docs/features/api/**"
  - "tests/**/Api/**"
---

# Public API (v1) and OAuth2

Loaded automatically when you read or edit files of this area (personal access tokens, OAuth2, scopes, endpoints and API usage statistics). Read on purpose when planning work here before touching code. Each entry is the as-built summary; its doc under `docs/features/` is the design of record - read it before changing behaviour, and update both when behaviour changes.

- **API & OAuth2**: `docs/features/api/` — Public REST API (V1), OAuth2 server, Swagger docs, internal APIs, deprecated V0
- **Logos** (2026-12-19): competitions (list + detail) and `/series` keep `logo` = the item's own and add `effective_logo` = what its pages show (`Value\EventLogo`: own, else series', else a publicly visible organization's) - api README "Logos"
- **Image URLs** (2026-12-22): every storage path (`avatar`, `image`, `puzzle_image`, `logo`, `effective_logo`; deprecated in the docs only) has a `*_url` sibling right after it, built by `Services\Api\ApiImageUrl` (`ofPuzzle()` 400 px, `of()` 200 px for avatars and logos) from the very value of the path field, already masked - never from the entity. A new picture field gets the pair with its `ApiProperty` texts (`ImageUrlFieldsTest`) - api README "Image URLs"
- **API usage statistics**: `docs/features/api/usage-statistics.md` — every authenticated `/api/v1` request counted per caller (`Value\ApiCaller`: PAT / OAuth2 app for a player / `client_credentials`), request type (method + URI template, `ApiUsageOperation`) and status class (429 its own). Only Redis sees a request: `ApiUsageSubscriber` runs one Lua script on `kernel.terminate` (after the response in FrankenPHP worker mode - catch `\Throwable`, nothing but the Redis call, no state) into the dedicated **`redis-state`** instance (`REDIS_STATE_DSN`, noeviction + AOF - never the cache Redis); cron `myspeedpuzzling:flush-api-usage` (every 5 min) copies totals into `api_usage_day` / `api_caller_day` with `GREATEST` (idempotent, never lowers) and stamps PAT/consent `last_used_at`; `myspeedpuzzling:prune-api-usage` keeps 24 months. Players: `/en/account/api-usage` (own tokens, connected apps, own apps summed over users), admins `/admin/api-usage` (`GetAdminApiUsage`: last 7/30/90 UTC days, one row per app - its own calls + every player through it - or per token; errors = 4xx + 5xx, 429 apart). Tests use `InMemoryApiUsageCounter`; `RedisApiUsageCounterTest` needs `redis-state` (compose + CI service). Rate limiting later reuses `redis-state` + `ApiCaller` + the stored peak per minute (design in the doc)

## API & Authentication
- **Two auth methods:** Personal Access Tokens (PAT) for own data, OAuth2 for third-party apps
- **PAT:** `msp_pat_*` tokens, hashed in DB, `PatAuthenticator` on `api` firewall, `ROLE_PAT`, own data only (`/api/v1/me/*`)
- **OAuth2:** `league/oauth2-server-bundle` 2.x, JWT Bearer tokens, scope-based roles
- **Client secrets are hashed** (bundle 2.0 verifies hashes only): anything that creates or changes a confidential client hashes the secret with `league.oauth2_server.password_hasher` before `ClientManager::save()` / `setSecret()` - never store a plain secret. The plain secret is shown once (claim page from `oauth2_client_request.client_secret`, nulled on claim; console `create-client` output). Existing secrets were hashed by migration `Version20261116140000`; `league:oauth2-server:rehash-client-secrets` fixes a stray plaintext one (`docs/features/api/README.md` "Client secrets are stored hashed")
- **Scopes:** `profile:read` (default), `results:read`, `statistics:read`, `collections:read`, `solving-times:write`, `collections:write`, `competitions:write` — single source of truth is the `OAuth2Scope` enum (feeds the bundle config). Bundle role = `strtoupper('ROLE_OAUTH2_' . scope)` **with punctuation kept** (`ROLE_OAUTH2_SOLVING-TIMES:WRITE`) — use `OAuth2Scope::role()`, don't retype. Write scopes are stripped from `client_credentials` tokens (`OAuth2ClientCredentialsScopeSubscriber`); token responses carry the granted `scope` (`ScopeAwareBearerTokenResponse`); `^/api/v1/me` requires `ROLE_PAT`/`ROLE_OAUTH2_USER`, so a client-credentials token gets 403 there, not a 500
- **Grants:** `authorization_code` (read+write), `client_credentials` (read-only), `refresh_token`
- **"Me" endpoints:** `/api/v1/me/*` — PAT or OAuth2 with user context
- **Player endpoints:** `/api/v1/players/{id}/*` — OAuth2 only
- **Write endpoints:** `POST/PUT /api/v1/me/solving-times`, collection CRUD
- **A `PUT` changes only what is sent** (Jan, 2026-12-28; `/me/solving-times/{timeId}`, `/me/collections/{id}`): a field left out keeps the stored value, an explicit `null` removes it (trait `Api\V1\TellsWhatWasSent`, `wasSent()` - those fields have no default on purpose; a new field, a new `PUT` gets the same)
- **Finish day:** `finished_at` on `POST/PUT /me/solving-times` is the calendar day as the client wrote it (date part in the input's own offset, stored at midnight UTC like the form; a bare date accepted; unparsable = 422; left out of a `POST` without an event = the owner's today, `SolveDate::dayOf()`, a retry with the same key keeps the first day; left out of a `PUT` = the stored day stays) - `Value\ApiFinishDay`, time-and-clock STATUS answer 6. `GET /me` carries the owner's `timezone` (display only, never on other players)
- **Collections:** Membership gating — system collection (`default`) accessible to all, custom collections members-only
- **OAuth2 client registration:** Web form → admin approval → credential claim link (one-time display)
- **Audit:** `last_used_at` tracked for both PAT and OAuth2 tokens
- **`ApiUser` interface:** Shared by `PatUser` and `OAuth2User`, used by all providers
- **Fair Use Policy:** Required acceptance for PAT generation and OAuth2 client registration
- **Brands:** `GET /api/v1/brands[?query=]` lists (or searches by name) every brand with a searchable puzzle (`GetApiBrandList`, same `hide_until` visibility as `SearchPuzzle` so `puzzles_count` = the search's `total` and an all-secret brand never leaks); `/v1/puzzles` takes `brand` as the new name of `manufacturer` (both kept, differing brands = 422); either takes an id, or the exact name (case ignored) / slug of a listed brand - approved wins a duplicate, unknown or ambiguous text = 422 pointing to `?query=`. API 422s (`ValidationException`) log at info, never Sentry
- **Leagues:** `GET /api/v1/leagues[?series=&organization=]` (published, public home, org name only when public - one statement, `GetApiLeagueList`) + `GET /api/v1/leagues/{id}` = the public view for the token's player (`LeagueReader::publicView(id, playerId)` - blocklist + allow list like the rest of v1; client_credentials = guest) as typed DTOs, rule params snake_case and always an object - a whitelist (no team/round/participant/puzzle id, no ticket, private profile = name only), values raw in the table's `format` + `*_text` (`LeagueValueText`, never by strategy key); unpublished / hidden home = 404 (`docs/features/api/README.md` "Leagues")
- **Adding/removing an endpoint:** also update the endpoints table on the "For developers" page (`templates/for-developers.html.twig`, `endpoint_sections`, one row per method + path) - `ForDevelopersEndpointsTableTest` fails until every `/api/v1` route is listed there
- **Deleting + sync:** `DELETE /api/v1/me/solving-times/{id}`, `POST …/lookup` (≤ 500 ids), `GET …/deleted` (tombstones) - `docs/features/api/solving-time-sync.md`. **Every solving time is deleted through `PuzzleSolvingTimeRepository::delete($time, $via)`**: it buries the whole time in `solving_time_graveyard` (disaster recovery, never read, 24 months, wiped on account deletion - which deletes times without a grave) and writes a `solving_time_tombstone` per registered member; `SolvingTimeDeletionCoverageTest` guards it
- **Hidden results** (`docs/features/hidden-results.md` §16): `hidden_until` (ISO 8601 with an offset, never guessed) / `hidden_until_round_id` on `POST /me/solving-times` save a waiting row instead (every refusal of the shown save first, `ApiHiddenResultCheck`; 201 + `hidden_until`, left out of every other answer); `GET /me/hidden-results` (PAT, `results:read` or `solving-times:write`; co-puzzler rows read-only), `PATCH …/{id}` (`hidden_until` / `hidden_until_round_id` / `release_now`, the API's first PATCH - json or merge-patch) and `DELETE …/{id}` (tracker only, 404 otherwise, no tombstone). A waiting row is not in `/me/results`, the lookup or the tombstones until its moment
- **Competition management** (`docs/features/api/README.md` "Competition management", 2026-12-12): `GET /api/v1/competitions/{id}/manage/rounds` (organisers' view, secret puzzles included; every `…/manage/…` answer `private, no-store` - `ManagedCompetitionApiNoStoreSubscriber`) + `POST …/manage/round-puzzles/{id}/reveal` (`confirm`, `confirm_held_by_another_round` where the page asks the "held" question) + `POST …/manage/rounds/{id}/stopwatch/{start,schedule,cancel,stop,reset}` - the website's messages (`RevealRoundPuzzleNow`, `StartRoundStopwatch`, …) and pushes (`ApiRoundStopwatchActions` mirrors `AbstractRoundStopwatchController::act()` - change both together). PAT or user token with `competitions:write` (`ManagedCompetitionAccess::SECURITY`; access_control `^/api/v1/competitions/[^/]+/manage` = PAT/OAuth2 user), organiser = `canEditCompetition()` only (**no admin bypass**), every foreign/unknown id the same 404 before any 409. Stopwatch reveal: the client's `expected_round_puzzle_ids` must equal the rows `waitsForStopwatchStart()` now, then the processor computes `stopwatchStartHash()` and the handler re-checks under lock; a start of a running clock = `already_running`, nothing revealed. Tests `CompetitionManagementApiTest`
- **Full docs:** `docs/features/api/README.md`
