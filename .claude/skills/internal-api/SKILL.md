---
name: internal-api
description: Call the MySpeedPuzzling internal admin API (mark feature requests in-progress/completed/declined, future admin endpoints). Use when the user asks to hit `/internal-api/*` directly, transition a feature request status without the full feature-request workflow, or talk about the internal API in general.
argument-hint: "<free-form description of the call, e.g. 'mark feature request <uuid> as declined'>"
allowed-tools: Bash, Read
---

# Internal API

Thin reference for calling the MySpeedPuzzling admin-only internal API. Higher-level skills (`/feature-request`, `/feature-request-complete`) already wrap the common cases — only use this skill directly for ad-hoc calls, one-offs (`mark-declined`), or new endpoints not yet wrapped.

Full spec: `docs/features/internal-api.md` and `docs/features/internal-api.openapi.yaml`. The current endpoint list with its
rules (reviewer player, merges, image analysis…) is `.claude/rules/internal-api.md`; competitions/events through the API:
`.claude/rules/features/events.md` ("Events through the internal API").

## Config

| Env | Base URL | Token in `.env.local` |
|---|---|---|
| **Production** (default) | `https://myspeedpuzzling.com` | `INTERNAL_API_TOKEN` |
| **Sandbox** | `https://sandbox.myspeedpuzzling.com` | `SANDBOX_INTERNAL_API_TOKEN` |
| Local dev | `http://localhost:8080` | `INTERNAL_API_TOKEN` |

**Default to production** unless the user explicitly says "sandbox" (→ sandbox) or "local" / "dev" / "against my
laptop" (→ local). The sandbox (docs/features/sandbox/README.md) is a separate installation with made-up data, its
own database and its own token: production's token gets 401 there and the other way round. Never send a sandbox
request to production or a production request to the sandbox - pick the base URL and the token as one pair, and say
which installation you called.

Load the token from the repo's `.env.local` (never print it):

```sh
TOKEN=$(grep '^INTERNAL_API_TOKEN=' .env.local | cut -d= -f2)            # production / local
TOKEN=$(grep '^SANDBOX_INTERNAL_API_TOKEN=' .env.local | cut -d= -f2)    # sandbox
```

If `$TOKEN` is empty, stop and tell the user — the API is closed-by-default and will return 401.

## Endpoints

The feature-request endpoints are `POST`, return `204 No Content` on success, accept optional JSON body with `{ "githubUrl": "...", "adminComment": "..." }` — both fields optional, both strings.

| Path | Purpose |
|---|---|
| `/internal-api/feature-requests/{id}/mark-in-progress` | Transition feature request → `in_progress` |
| `/internal-api/feature-requests/{id}/mark-completed` | Transition feature request → `completed` |
| `/internal-api/feature-requests/{id}/mark-declined` | Transition feature request → `declined` |
| `/internal-api/puzzle-change-requests` | File a change proposal - see the `puzzle-change-proposal` skill |
| `/internal-api/puzzle-change-requests/{id}/reject` | Reject a "suggest a change" proposal - body `{"rejectionReason": "..."}` (required, shown to the player) |
| `/internal-api/puzzle-change-requests/{id}/approve` | Approve a proposal - body `{"selectedFields": [...]}` (required; `[]` = apply nothing), optional `decisionNote` and `recordVersion` (the puzzle as you read it); `409` once reviewed or when the puzzle changed since `recordVersion` |

Time verification, by **solving time id** (the id in `/en/result/{timeId}`); each answers the time's verification
state as JSON (`200`), credited to `INTERNAL_API_REVIEWER_PLAYER_ID`:

| Path | Purpose |
|---|---|
| `GET /internal-api/solving-times/{id}/verification` | Flag, case, reasons shown, who was told |
| `POST /internal-api/solving-times/{id}/mark-suspicious` | "Needs verification" - optional `note` (**the player reads it**), `reasonCodes`, `toldByHand: true` when we e-mail the player ourselves (the app then never tells them); `409` when already marked |
| `POST /internal-api/solving-times/{id}/unmark-suspicious` | "Looks fine" - unmark (counts again, their reply answered) or trust a pending case; optional `note` (the player reads it); `409` when nothing to unmark |

Use these instead of SQL on `puzzle_solving_time.suspicious` - SQL skips the decision log and the player's answer.

Official round results (an organiser's results sent by e-mail / spreadsheet), credited to `INTERNAL_API_REVIEWER_PLAYER_ID`
- docs `internal-api.md` §"Round results":

| Path | Purpose |
|---|---|
| `GET /internal-api/rounds/{id}/results` | Entries of the round (`entry`, `participantIds` - a pair/team is one entry), status, seconds, pieces, `puzzleId`, `published` |
| `PUT /internal-api/rounds/{id}/results` | `{"results": [{participantId \| entry, puzzleId?, finished, seconds?, missingPieces? \| piecesPlaced?, absent?, clear?}]}` - idempotent, all or nothing (422 `results_refused` + `problems`, 409 `changed_meanwhile`); `puzzleId` required on a pick-one round |
| `POST /internal-api/rounds/{id}/publish-results` / `…/unpublish-results` | The results desk's Publish / Unpublish |
| `POST /internal-api/rounds/{id}/copy-people` | `{"roundIds": [...], "dryRun": true}` (both required) - the round's partners into the same pairs/teams of other rounds, only adds; dry run first, show it, then `false` |

Vouchers: `POST /internal-api/vouchers` `{"type": "percentage_discount", "percentage": 10, "validUntil": "2027-12-31", "maxUses": 1, "count": 1, "note": "…"}`
(or `"type": "free_months", "months": 3`) - `201` with the codes, shown only this once. Give them to the user, never
write them into a file, issue or commit.

Somebody asks us to take their name off (a formal request, Incogni and the like) - docs `internal-api.md` §"A person's
name", which action and the reply's words: `competitions-management/hidden-names.md` "Answering a request":

| Path | Purpose |
|---|---|
| `POST /internal-api/person-names/find` `{"name"}` | Every place of the name, `canBeHidden` per place, accounts of that name, `fingerprint`; changes nothing |
| `POST /internal-api/person-names/hide` `{"name", "places": [ref]}` | The public reads "Hidden Puzzler", the organiser keeps the name - the first choice |
| `POST /internal-api/person-names/delete` `{"name", "places": [ref], "fingerprint"}` | Gone for good, for the organiser too, **no undo**; `409` when the list changed |

Production: `find`, show the user the list, and hide or delete only after their yes to those exact places. Never the name in
an address, a file of the repo or a commit.

Brand logos: find the brand with `GET /internal-api/manufacturers?q=…` (or `?logo=missing`), then
`PUT /internal-api/manufacturers/{id}/logo` `{"logoBase64": "…", "decisionNote": "where it comes from"}` - crop the image to
its edges first, a transparent PNG is best (shown at most 200 px large). Never by SQL and a file copy.

Puzzle merge-request and brand endpoints: see `docs/features/internal-api.md`. A merge approve sends every candidate's
`recordVersion` from `GET /internal-api/puzzle-merge-requests` (read right before) as `recordVersions` - a puzzle saved
in between answers `409` and nothing is merged.

## Invocation pattern

```sh
TOKEN=$(grep '^INTERNAL_API_TOKEN=' .env.local | cut -d= -f2)
BASE_URL="https://myspeedpuzzling.com"
UUID="019d222c-adb5-72ac-9eac-c327e95ad1ba"
ACTION="mark-declined"   # or mark-in-progress / mark-completed

STATUS=$(curl -sS -o /tmp/internal-api-resp.txt -w '%{http_code}' \
  -X POST "$BASE_URL/internal-api/feature-requests/$UUID/$ACTION" \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"adminComment": "Duplicate of #42"}')

echo "HTTP $STATUS"
cat /tmp/internal-api-resp.txt
```

Body fields are **all optional** — send `-d '{}'` or drop the body+header entirely for a bare status change.

## Response codes

| Status | Meaning | What to do |
|---|---|---|
| `204` / `200` | Success | Stop, confirm to user. `204` has no body; `200` answers JSON. |
| `409` | Refused (already done / nothing to do) | Read the `error`, nothing changed. |
| `400` | Body present but not valid JSON | Check your `-d '...'` payload. |
| `401` | Token missing / wrong / `INTERNAL_API_TOKEN` unset on server | Stop. Don't retry. Tell user to check the env var on the target server. |
| `404` | Unknown UUID | Stop. Verify the UUID on the feature request page. |

## Rules

- **Never** hardcode the token into a file or commit message — always read from `.env.local` at call time.
- **Never** log the token or print it back to the user. `echo $TOKEN` is off-limits.
- **Default to production.** Local is only for testing the internal-api feature itself.
- **Don't** retry on 401/404 — those are permanent.
- The auth header is `Authorization: Bearer $TOKEN` (not `Token`, not `ApiKey`).

## Adding a new endpoint

When a new `/internal-api/*` endpoint ships, update this skill's **Endpoints** table and adjust the `ACTION` in the invocation pattern. No auth changes — the firewall covers the whole prefix.
