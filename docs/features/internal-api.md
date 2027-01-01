# Internal Admin API

Admin-only HTTP API for triggering privileged ops from anywhere — primarily Claude Code (automating ops in agent sessions), with curl as a fallback. Authenticated with a single static bearer token, completely separate from the public `/api/v1/*` OAuth2 API.

## Auth

Every request must carry:

```
Authorization: Bearer $INTERNAL_API_TOKEN
```

- The token comes from the `INTERNAL_API_TOKEN` environment variable.
- Comparison uses `hash_equals()` (constant-time, no timing leak).
- **Closed-by-default**: if `INTERNAL_API_TOKEN` is empty/unset, the authenticator never matches and all `/internal-api/*` requests return 401. A forgotten env var cannot accidentally open the API.

Generate a token:

```sh
openssl rand -hex 32
```

Set in production env. For local dev, drop it in `.env.local`:

```
INTERNAL_API_TOKEN=dev-secret-just-for-local
```

### The AI token (`INTERNAL_API_AI_TOKEN`)

A second, scoped token for the [myspeedpuzzling/ai](https://github.com/myspeedpuzzling/ai) repository's jobs (its D8):

- `INTERNAL_API_AI_TOKEN` - accepted **only** under `/internal-api/ai/*` (the path decoded like the firewall decodes it).
  Anywhere else the API answers `401 {"error": "This token is valid for /internal-api/ai/* only."}`. Empty = disabled
  (closed-by-default; an empty token never matches an empty `Bearer ` header). Rotatable alone, without touching
  `INTERNAL_API_TOKEN`.
- `INTERNAL_API_AI_NETWORK_CIDR` - optional, comma-separated CIDRs (e.g. the private `msp-ai` Docker network). When set,
  the AI token is accepted only from a TCP peer inside them, else `401 {"error": "This token is not accepted from this
  address."}`. Checked against the raw peer (`REMOTE_ADDR`), **never** `getClientIp()`: production trusts private
  subnets as proxies (`TRUSTED_PROXIES=PRIVATE_SUBNETS`), so `X-Forwarded-For` would let a client name its own address.
  Empty (dev, test) = no address check. The precedent is lily's D87 (peer address + bearer token).
- `INTERNAL_API_TOKEN` is unaffected: it opens everything, `/internal-api/ai/*` included, from any address.
- Same comparison (`hash_equals()`), same firewall and role; the user is `internal-api-ai` instead of `internal-api`.

### Reviewer identity

Endpoints that perform *moderation* (the puzzle merge queue and the brand endpoints) record a reviewer on the domain object and notify the affected player. The internal API has no logged-in user, so the player to credit comes from:

```
INTERNAL_API_REVIEWER_PLAYER_ID=<player uuid>
```

Also closed-by-default: while it is empty, the moderation endpoints return `400` and dispatch nothing. The feature-request endpoints do not need it. The competition endpoints need it to create a competition (its creator), approve one and create a puzzle (who added and approved it) - see [Competitions and events](#competitions-and-events). The organization and series endpoints need it to create an organization or a series, approve an organization, assign an organization (the `organization` PUTs and a `PATCH` changing `organizationId`), move an edition or a round and turn a series into an organization (the acting player - see [Organizations, series and drafts](#organizations-series-and-drafts)); publishing, unpublishing and a `PATCH` of only `draft` do not. The [time verification](#time-verification) endpoints credit their decisions to it. A [tag correction](#puzzle-tags) (`PUT`) is credited to it; removing one does not need it. It is also the player the [audit log](#audit-log-of-every-write) names.

## Endpoints

Base path: `/internal-api/`. Write endpoints take `POST` with an optional JSON body and return `204 No Content`; read endpoints take `GET` and return JSON. The competition endpoints are resource-shaped instead (`PATCH`/`PUT`/`DELETE`) and answer with the changed competition or round. Field names are camelCase everywhere.

| Method | Path | Purpose | Body fields (all optional) |
|---|---|---|---|
| `POST` | `/internal-api/feature-requests/{id}/mark-in-progress` | Transition feature request to `in_progress` | `githubUrl`, `adminComment` |
| `POST` | `/internal-api/feature-requests/{id}/mark-completed` | Transition feature request to `completed` | `githubUrl`, `adminComment` |
| `POST` | `/internal-api/feature-requests/{id}/mark-declined` | Transition feature request to `declined` | `githubUrl`, `adminComment` |

### Puzzle merge requests

Players report duplicate puzzles; approving a report merges them. **A merge is destructive** — the merged puzzles are deleted, and their solving times, collection items, wish-list/sell-swap entries and lendings move onto the survivor. Every approval therefore writes a `puzzle_merge_audit` row holding the full before/after state (see [Audit trail](#audit-trail)).

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/internal-api/puzzle-merge-requests` | Review queue: pending requests with every reported puzzle |
| `POST` | `/internal-api/puzzle-merge-requests` | File a duplicate report yourself (`201` + `{"mergeRequestId"}`) |
| `POST` | `/internal-api/puzzle-merge-requests/{id}/approve` | Merge the puzzles |
| `POST` | `/internal-api/puzzle-merge-requests/{id}/reject` | Decline the report |
| `POST` | `/internal-api/puzzle-merge-requests/{id}/revert` | Undo an approved merge (the merged puzzle comes back) |

`GET` takes `limit` (1-100, default 25) and `offset`. It returns `totalPending` plus, per request, `reportedNameLanguages` (what the reporter said each puzzle's name is in: an object puzzle id → base language, `{}` when nothing was said) and every candidate puzzle with its name, `nameLanguage` (the main title's language, null = English or not known), its other names (`alternativeNames`: `[{"name", "language"}]` in order, language a BCP 47 tag or null; `alternativeName` keeps the one other name of old - the first Czech one, else the first), piece count, EAN, catalogue number, manufacturer, **a ready-to-fetch `imageUrl`**, the weight of its history (`solvedTimesCount`, `collectionItemsCount`, …) and its `recordVersion` (a fingerprint of the record - names, brand, pieces, codes, image - to send back on approve). Whether two puzzles are the same product is usually settled by comparing the artwork, so the image URL is the point of the endpoint. The candidates are the reported puzzles **as they are now**: one merged into another puzzle since the report is that puzzle (`mergedMeanwhile`: an object reported id → the puzzle it was merged into, `{}` when none), one deleted without a merge is listed in `missingPuzzleIds`. `actionable` is false when fewer than two puzzles are left — such a request cannot be merged; it is closed as already done by itself (docs/features/puzzle-approvals.md, "Outdated requests"), or can be rejected. `survivorPuzzleId` on approve is one of the candidates.

Approving or rejecting a request that is no longer pending (somebody decided it first, or it was closed as already done) answers `409` and changes nothing (docs/features/moderation-presence.md).

Approve body:

| Field | Required | Notes |
|---|---|---|
| `survivorPuzzleId` | yes | The puzzle that stays. Normally the one carrying the most history. Must be one of the request's reported puzzles (any letter case) - any other id is a `400` |
| `mergedName` | yes | Name the survivor ends up with - its main title, the English one when the box has one |
| `mergedNameLanguage` | no | BCP 47 tag of the main title when it is not English (`"cs"`); an explicit `null` = English or not known. **Left out**, the main title keeps the language the puzzles know for `mergedName` (the reporter's language of a main title, else the puzzle's own, else the language of the other name it is) - with or without `mergedAlternativeNames` |
| `mergedAlternativeNames` | no | Every other name of the survivor, `[{"name", "language"}]` in order - **replaces** the union below, so list every name to keep. More than 20 only when the union already holds more |
| `mergedPiecesCount` | yes | Positive integer |
| `mergedEan` | no | Leave out to keep the survivor's own. A list of codes (`["4005556147090", "4005555001997"]`) or one comma-separated string; the merged puzzle's codes are unioned in either way |
| `mergedIdentificationNumber` | no | As above (brand codes) |
| `mergedManufacturerId` | no | Leave out to keep the survivor's own |
| `selectedImagePuzzleId` | no | Take the cover image from this puzzle |
| `decisionConfidence` | no | `high`, `medium` or `low` |
| `decisionNote` | no | Why — stored on the audit row, not shown to players |
| `recordVersions` | no | `{"<puzzle id>": "<recordVersion>"}` - every candidate's `recordVersion` as the queue showed it. A puzzle changed since (a moderator's edit, an EAN link) answers `409` and nothing is merged; a puzzle left out is not checked. Always send them |

Blank strings count as absent, so a blank `mergedEan` never blanks a real one (a list of blank entries only is a `400`,
so is a list longer than 255 characters). Codes are stored in their canonical form (barcodes as digits without leading
zeros, any other value as typed, brand codes in upper case, `", "`-separated, each once - docs/features/puzzle-names/
README.md, decision 6).

**A puzzle may legitimately carry several EANs or catalogue numbers**, held as a comma-separated list, because the same puzzle gets its own code per edition or region. A merge therefore takes the *union* of both records' codes rather than choosing between them, and `mergedEan` may itself be such a list. Never reduce an existing list to a single value — the codes you drop identify real editions, and the record holding them is deleted moments later. The merge likewise carries over any cover image or manufacturer that **only** a deleted puzzle had, and - unless `mergedAlternativeNames` is given - keeps every name of every merged puzzle (main title and other names) as an other name of the survivor, the survivor's previous main title too when `mergedName` is another one; each main title in the language the reporter gave it (`reportedNameLanguages`), else in its own `nameLanguage` (docs/features/puzzle-names/). Re-read the queue right before approving and send every candidate's `recordVersion` as `recordVersions`: a puzzle saved in between answers `409` with `{"error": "…"}` - read the queue again and decide again.

Reject body: `rejectionReason` (required). **It is shown to the player who reported the duplicate**, as a notification, so write it for them.

Revert body: `survivorPuzzleId` (required - the puzzle the merge kept, checked against the request) and `note`
(optional, kept in both puzzles' history). The same as "Revert this merge" on the admin page
(docs/features/puzzle-approvals.md, "Reverting a merge"): the merged puzzle comes back under its id and everything the
merge moved goes back; `204`. A merge approved before the audit existed (2026-09-16), a merge of several puzzles at
once, or one already reverted answers `422` with the reason.

File body: `puzzleIds` (required, at least two distinct puzzle ids; the first is the request's source puzzle) and
`reportedNameLanguages` (optional: `{"<puzzle id>": "cs"}` - the language a reported puzzle's name is in, null = not
known; stored as the base language; a puzzle outside `puzzleIds` or no language tag is a `400`). The reviewer
player is the reporter - like a moderator merging from the approval queue - so nobody is notified about the request or
its approval. Answers `201` with `{"mergeRequestId": "…"}`; settle it with the approve/reject endpoints above. Use it for
duplicates no player reported, e.g. the same puzzle left twice under one brand after a brand merge. An unknown puzzle id
answers `404` and files nothing.

### Puzzle change requests

Players propose corrections to a puzzle ("Suggest a change": every name with its language, brand, pieces, EAN, catalogue
number, artists, photo).

| Method | Path | Purpose |
|---|---|---|
| `POST` | `/internal-api/puzzle-change-requests` | File a proposal yourself (`201` + `{"changeRequestId"}`, plus the names as filed) - the image pipeline's too |
| `GET` | `/internal-api/puzzle-change-requests` | List requests with their metadata, decision and picture URLs, a page at a time |
| `POST` | `/internal-api/puzzle-change-requests/{id}/reject` | Decline the proposal |
| `POST` | `/internal-api/puzzle-change-requests/{id}/approve` | Approve the proposal, applying only the fields you list |

File body: `puzzleId` (required) and any of `name`, `nameLanguage`, `alternativeNames`, `manufacturerId`, `piecesCount`,
`ean`, `identificationNumber`, `eanAbsent` (`true` = "the box has no barcode", for a puzzle that ends up without an
EAN - `400` together with an EAN, or for a puzzle with one unless `"ean": []`; docs/features/puzzle-approvals.md "No
barcode on the box"), `artists` (the puzzle's artists as they should end up, in order - each an artist's id or a name;
a name an artist has, folded, is that artist, a new name becomes an artist only when the proposal is approved; `[]`
removes every artist, at most 5, each name ≤ 120 characters, an id of no artist is a `400`;
docs/features/artists/README.md "Suggest a change"). **A field left out keeps the puzzle's current value**, so the review shows only what the
proposal changes. `ean` and `identificationNumber` are each the whole list of codes as it should end up: a JSON list,
one code per entry (`"ean": ["4005556147090", "4005555001997"]`, `[]` removes every code), or - as before the lists -
one string with the codes comma-separated (a blank string counts as left out; a list of blank entries only is a
`400` - only `[]` removes every code; so is a value or a list longer than 255 characters). Every EAN not already on the
puzzle must be a valid EAN/UPC. The proposal is stored in the canonical form (barcodes as digits without leading zeros,
any other value as typed, brand codes in upper case, each once); a list equal to the puzzle's in that form proposes
nothing for the field. The reviewer player is the reporter, unless `reporterId` names another player (an existing
player's id, else `400`): a proposal a person found - a moderator's report filed in bulk - is filed in their name, so the
approval's karma and notification go to them. Answers `400` for an invalid field or when nothing differs,
`404` for an unknown puzzle and `409` when the puzzle already has a pending merge request or a pending change request of
more than its names (the web form takes a suggestion while a merge request waits; this endpoint keeps answering `409`). A secret competition puzzle (hidden until a round reveals
it) is in no queue, and approving a change request of it answers `409` - unless the reviewer player
(`INTERNAL_API_REVIEWER_PLAYER_ID`) is an admin: then the API approves it like the admin UI does (a correction the
organiser asked for). Approving the puzzle itself and merges wait for the reveal for everybody. A proposal of the names only (`name`, `nameLanguage`,
`alternativeNames` - nothing else differs) is filed regardless and holds up nothing: names apply as a diff, so several
may wait at once. Use it for catalogue corrections found by an analysis, so they go through moderator review
instead of a database write - the `puzzle-change-proposal` skill wraps it.

The `201` answer also carries `recordVersion`: the puzzle's record the proposal was filed against (a fingerprint of
names, brand, pieces, codes and image) - send it back on approve to approve only while the puzzle is still so.

Names ([`puzzle-names/README.md`](./puzzle-names/README.md)): `name` is the main title (the English title of the box when
it has one). `nameLanguage` is the main title's BCP 47 language when the box has no English title (`"cs"`, `"pt-BR"`;
`null` = English or not known). `alternativeNames` is the **whole list of the other names as it should end up**, in
order: `[{"name": "Kruh barev: Mušle", "language": "cs"}, {"name": "Seashells", "language": null}]` - re-read the
puzzle's names first (API v1 `alternative_names`, or `puzzle.alternative_names`), then add, re-tag, edit or remove
entries. An entry holds `name` and `language` only (any other key - a typo like `lang` - is a `400`, in every names list
of this API). Names are cleaned like the puzzle stores them (spaces, a name equal to the main title or to another name
dropped); at most 20 when the list grows; an order of its own is no change. The two are proposed together: the `201`
answer then also holds `nameLanguage` and `alternativeNames` as filed. On approval the list is applied **as a diff**
against the names when it was filed (added, re-tagged/edited and removed names), never as a replacement - names
somebody else changed in between stay.

**A picture and the image pipeline** ([`insights/README.md`](./insights/README.md) "Artwork crops" - the pipeline
never changes a picture itself, it proposes one):

| Field | Notes |
|---|---|
| `image` | The proposed picture: base64 of a JPEG, PNG or WebP (a `data:image/…;base64,` prefix is allowed), at most 15 MB decoded. Checked by the web form's own rule for a proposed photo (the constraints of `ProposePuzzleChangesFormData::$photo`) and stored the same way - optimized, as `proposal-<changeRequestId>.<ext>` with its ratio (`ProposedPuzzleImageInput` → `SubmitPuzzleChangeRequestHandler`). Anything else is a `422` with `errors.image`. **A proposal of the picture only is valid** - every other field may be left out. |
| `source` | `"image_pipeline"` for the pipeline's proposals; left out = `internal_api`. Stored as `puzzle_change_request.source` (`PuzzleChangeRequestSource`: `player` = the web form and multiscan, `internal_api`, `image_pipeline`) |
| `tags` | A list of at most 10 short tags (1-50 characters of letters, digits, `_ - . :`), e.g. `["artwork_crop"]` - what kind of proposal it is. Required (at least one) for `image_pipeline` |
| `confidence` | The pipeline's confidence, a number 0..1 |
| `modelVersion` | The producing model and its version, ≤ 100 characters, e.g. `"artwork-crop 1.0.0"` |
| `sourceImageFingerprint` | The picture the proposal was made from: the `imageFingerprint` of the image list (16 hex of md5(`puzzle.image`), `PuzzleImageFingerprint`). Required for `image_pipeline` |

Rules (`ImagePipelineProposalRules`, checked again by the handler under the puzzle's lock - `SubmitPuzzleChangeRequest`
is `SerializedByLock` on the puzzle, so two at once never both pass):
- A puzzle whose picture is hidden (`hide_until` / `hide_image_until` in the future) answers `404` to an `image_pipeline`
  request and to any request with an `image`, like the image analysis API.
- `sourceImageFingerprint` other than the puzzle's picture now: `409` with `"code": "image_changed"` - list it again.
- **Never twice:** an `image_pipeline` request of the same puzzle, `sourceImageFingerprint` and tag already exists, in
  **any** status (a rejected one is remembered): `409` with `"code": "already_proposed"` (the error names that request).
  A new picture has a new fingerprint and may be proposed again.
- **One pending proposal per field** (`PendingProposalLocks::heldForAutomationAmong()`, puzzle-approvals.md
  "Several proposals at once"): a field another pending change request of the puzzle changes (its proposed value
  differs from its original; `image` = it proposes a picture), or any field while a merge request of the puzzle is
  pending, answers `409` with `"code": "pending_proposal"` and `"fields"` - the refused fields as `selectedFields` names
  (e.g. `["image"]`). The names never conflict. So the image pipeline's crop is refused only while another picture (or
  a merge request) waits, and a waiting crop never holds up an EAN or pieces proposal.
- Bad metadata (`source` other than the two, `tags`, `confidence`, `modelVersion`, `sourceImageFingerprint`, the two
  required ones missing for `image_pipeline`): `400` with `errors`.

The reviewer player is the reporter here too; the moderators' review queue shows the proposal like any other (filters
and a before/after grid for `artwork_crop` come with the web review, plan §1.3).

**List** `GET /internal-api/puzzle-change-requests?source=player|internal_api|image_pipeline&tag=&status=pending|approved|rejected|outdated|all&limit=1..500 (100)&after=<changeRequestId>`
(`status` defaults to `all`): every request in id order (= filing order, UUIDv7), keyset paged - `nextCursor` is the
next page's `after`, null on the last page; unknown parameters or bad values are a `400` with `errors`. **Requests of a
puzzle whose picture is hidden now are never listed.** Each item: `id`, `puzzleId`, `puzzleName`, `status`, `source`
(a row older than the column reads `player`), `tags` (`[]` when none), `confidence`, `modelVersion`,
`sourceImageFingerprint`, `originalImageUrl` (the puzzle's picture when filed - an image change never deletes it),
`proposedImageUrl` (the proposal's file while pending; once approved with the picture, the puzzle's new picture; null
once rejected - a rejection deletes the proposal's file - or when it proposes no picture), `proposedImagePlace` (which
picture it is meant to be: `main`, `box` = a player's picture of the box, null without one), `boxImageWrong` (true = a
player says that the puzzle's box picture is wrong; it proposes nothing else), `originalArchiveUrl` (below),
`proposedArtists` (`[{id, name}]` in order, `id` null for a new name; an artist renamed since by its name now, one
deleted since by its name then with `id` null; null when the request proposes no artists), `createdAt` and `decision`: null while pending, else `{outcome: approved|rejected|outdated, decidedAt, decidedBy:
{playerId, name} | null, source: admin_ui|internal_api|automatic, note, rejectionReason, image, boxPicture}` from the decision log
(`puzzle_moderation_decision`, its latest row of the request). `image` is an approval's picture choice: `proposed`
(the proposed picture was taken as the main one), `keep` or `upload` (approved without it, or as the picture of the box - for the pipeline's precision that is **not**
an accepted crop; `boxPicture` says what happened to the box picture, e.g. `from_proposal`, `from_main`, null = nothing); null for rejections, `outdated` closures and approvals without a logged decision. The URLs are full-size originals
(`{NGINX_PROXY_BASE_URL}/original/<path>`), downloadable from anywhere. One statement per page
(`GetChangeRequestsForInternalApi`).

Reject body: `rejectionReason` (required). **It is shown to the player who proposed the change**, as a notification, so
write it for them. Optional `decisionNote` (≤ 500 characters): an internal note that only the decision log keeps - its
`note` is the rejection reason, so the internal one goes to `details.decisionNote`; the list returns it as
`decision.note`. The decision is logged with `source = internal_api`. Only a pending request is rejected: one decided
already answers `409` and nothing changes (no second decision, no second notification). Approve and reject of one
request take the same per-puzzle lock (`SerializedByLock`), so they never both pass. An unknown id is a `404`.

Approve body: `selectedFields` (required) - the fields to apply, any of `name`, `nameLanguage`, `alternativeNames`,
`manufacturer`, `piecesCount`, `ean`, `identificationNumber`, `image`, `boxImage`, `boxImageWrong`, `eanAbsent`, `artists` (the values of
`PuzzleProposalField`), like ticking them in the admin review. **A picture goes where it was suggested for:** one of the box
(`proposedImagePlace: box`) becomes the box picture with `image` too, never the main one (only a puzzle without a main
picture gets it as that); `409` while the puzzle or its picture is hidden. `boxImage` without `image` for a proposed main
picture is a `422`. A request with `boxImageWrong: true` is approved only with the field `boxImageWrong`, which takes the box
picture away (`422` without it, and when the puzzle has another box picture by now). `eanAbsent` on a puzzle that has an EAN by now is a
`422`. `artists` creates a proposed new name as an artist (credited to the proposer) and applies the list in order;
an artist deleted since the proposal is created again by its name. A selected
field the request does not change (its proposed value equals its original - a request stores the whole record as it
was) keeps the puzzle's value now, so selecting every field never reverts what another proposal changed meanwhile; `[]`
approves without touching the puzzle (a proposal something else already satisfied, e.g. a brand fix a brand merge made).
Optional `decisionNote` (≤ 500 characters, `400` above): the decision log's `note`, returned by the list as
`decision.note` - e.g. `"auto: confidence 0.987, band ≥ 0.98, model artwork-crop 1.0.0"` when Claude Code approves an
automated proposal. Optional corrections of the proposal, each for a selected field only (`400` otherwise):
`alternativeNames` (the list as it should end up, same shape as when filing - applied as a diff against the names when
the request was filed, like the proposal) and `nameLanguage` (a tag or `null`); they are kept in the decision's
`details.overrides`. Optional `recordVersion`: the puzzle's record as you read it (the `201` answer of the filing) - a
puzzle changed since answers `409` with `{"error": "…"}` and nothing is applied; left out, nothing is checked. A
proposal of another main title ("make main title": the English title from the other names, the old main title into
them) needs `name`, `nameLanguage` and `alternativeNames` selected **together** - `name` alone drops the old main title. The player who proposed it is notified, the decision is logged with `source = internal_api`.
Answers `409` when the request was already approved or rejected - unlike reject, approve checks the status - or when
the puzzle changed since `recordVersion`, and `422` when the result breaks a rule of the record (e.g. more than 20 other
names).

**A crop of an older picture is never applied:** approving an `image_pipeline` request that changes the picture (the
proposed one, or an upload in the web review) while the puzzle has another picture than its `sourceImageFingerprint`
(or none) answers `409` with `"code": "image_changed"` - nothing changed, nothing archived; reject it, the pipeline
proposes the new picture. The web review shows it as a form error.

**Originals are always kept.** An approved image change never deletes the picture it replaces (the new one is written
under a new name - `PuzzleImageStorage`), whoever proposed it. On top of that, **approving an `image_pipeline` request
that changes the picture** (the proposed one, or an upload in the web review) first copies the puzzle's current picture
to `originals/<puzzleId>/<fingerprint>.<ext>` on the same storage (`PuzzleOriginalImageArchive`, a Flysystem copy) and
records the path on the request (`original_archive_path`, listed as `originalArchiveUrl`) and in the decision's
`details.originalArchivePath`. A failed copy refuses the approval - `409` with `"code": "original_not_archived"`,
nothing changed, a warning logged (Sentry): try again later. Same picture, same path - a second copy only rewrites the
same bytes. "Restore original picture" for moderators builds on this (web review, plan §1.4).

### Brands

Duplicate brands (the same brand created by several players, see [`brand-duplicates.md`](./brand-duplicates.md)) are
merged here. Every writing endpoint writes a `puzzle_moderation_decision` row (`source = internal_api`) and needs
`INTERNAL_API_REVIEWER_PLAYER_ID`.

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/internal-api/manufacturers?q=&logo=&limit=&offset=` | Find brands, approved or not, the ones with the most puzzles first |
| `PUT` | `/internal-api/manufacturers/{id}/logo` | Give a brand its logo, or a better one |
| `POST` | `/internal-api/manufacturers/{id}/merge` | Fold duplicate brands into the brand `{id}` |
| `POST` | `/internal-api/manufacturers/{id}/approve` | Approve a genuinely new brand |
| `POST` | `/internal-api/manufacturers/{id}/delete` | Delete a brand nothing uses any more |

Merge body:

| Field | Required | Notes |
|---|---|---|
| `mergedManufacturerIds` | yes | List of brand ids to fold in (approved or not); de-duplicated |
| `name` | no | The survivor's name as the brand itself writes it. Leave out to keep it. Its slug never changes |
| `decisionConfidence` | no | `high`, `medium` or `low` (stored in the decision's `details`) |
| `decisionNote` | no | Why - stored as the decision's `note` |

**A brand merge is destructive**: every merged brand is deleted after its puzzles and the change requests proposing it
move to the survivor. The survivor keeps the logo and EAN prefixes only a merged brand had, becomes approved if a merged
brand was, and every merged slug answers `301` to the survivor's brand pages from then on (`manufacturer_slug_redirect`).
One `brand_merged` decision per merged brand holds its id, name, slug, approval and what moved - the only trace of it
once it is deleted. Pick as survivor the brand whose slug has no `-2` suffix where you can: the survivor's slug is the
address that stays.

Refusals change nothing: `404` for an unknown brand id, `422` when the survivor is in its own merge list, `409` when an
approved brand outside the merge has the survivor's final name (merge that one in the same request too).

Approve body (both optional): `name` (fix the spelling on the way), `decisionNote`. Answers `409` when the brand is
already approved, or when an approved brand of that name (case-insensitive) exists - it is then a duplicate to merge, not
a new brand. Use it for new brands whose puzzles were approved without them: the approval queue only shows brands with a
pending puzzle, so those stay unreviewed until approved here.

Delete body (optional): `decisionNote`. For an empty brand, e.g. a copy whose only puzzle was moved or merged away.
Answers `409` while anything still points at it - a puzzle, a change request proposing it, or a merged brand's slug
redirecting to it (the database would quietly null the proposal and cascade the redirect away); merge it into the right
brand instead, which moves all of those. The deleted brand's slug gets no redirect (there is nothing to send it to) and
is free for a new brand again. One `brand_deleted` decision holds its name, slug, approval and `added_at` - the only
trace of it.

**Find**: `q` matches a part of the name or slug (accents and letter case ignored), `logo` is `all` (default), `missing`
or `present`, `limit` 1-100 (default 25). Answers `{"total", "limit", "offset", "manufacturers": [{"manufacturerId",
"name", "slug", "approved", "logo", "puzzlesCount"}]}`.

**Logo** body: `logoBase64` (required - the image itself, a `data:image/...;base64,` prefix is allowed: JPEG, PNG, GIF or
WebP, at most 5 MB; else a `400`) and an optional `decisionNote` (where it comes from). Answers the brand (`200`). This is
the only way to set a logo, the site has no form for it. Pages show it at most 200 px large: crop
it to its edges and prefer a transparent PNG, a larger file only costs storage. Each upload gets a path of its own
(`brand-logo/<slug>-<time>.<ext>`), so no old thumbnail stays cached; the previous file is kept, its path is in the
`brand_logo_changed` decision (`details.previousLogo`). The cached list of all brands is refreshed at once.

```bash
base64 -i logo.png | jq -Rs '{logoBase64: gsub("\\s"; ""), decisionNote: "From the maker'"'"'s website"}' \
  | curl -X PUT "$APP_URL/internal-api/manufacturers/019a0000-0000-7000-8000-000000000001/logo" \
    -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H "Content-Type: application/json" -d @-
```

### Time verification

Mark a solving time "needs verification" or unmark it without the queue's card at `/admin/time-verification`
([`suspicious-time-review.md`](./suspicious-time-review.md)) - for times a person looked at outside the queue (a
player's e-mail answer, an outreach round). Keyed by the **solving time id** (the id in `/en/result/{timeId}`), they
go through the same entity methods as the queue: the flag (statistics, insights and round results follow its event),
the case, the notices and one `suspicious_time_decision` row credited to `INTERNAL_API_REVIEWER_PLAYER_ID` (required).
Each answers the time's verification state (`200`, the same JSON as the `GET`).

| Method | Path | Purpose | Body fields (all optional) |
|---|---|---|---|
| `GET` | `/internal-api/solving-times/{timeId}/verification` | Flag, case (status, origin, reasons, reasons shown, note) and who was told about the current mark | - |
| `POST` | `/internal-api/solving-times/{timeId}/mark-suspicious` | "Needs verification" | `note`, `reasonCodes`, `toldByHand` |
| `POST` | `/internal-api/solving-times/{timeId}/unmark-suspicious` | "Looks fine" | `note` |

- **mark-suspicious** works on any time: a pending case is marked with the scan's reasons, any other case (trusted,
  gone, corrected) or none gets a mark of its own - a time the scan never raised gets a case with origin `moderator`
  ("Flagged by hand" on the card) and no reasons. `reasonCodes` picks which of the scan's reasons the player reads
  (default: every one a player may read; only reasons the case has, and only while they are about this very entry).
  `note` (≤ 1000 characters) is **read by the player**. The time stops counting at once; the player is told by the next
  notice run (end of the scan, 04:19 / 16:19 UTC) - **`toldByHand: true`** records the notices as already sent
  (`manual_email`) for every registered person of the time, so somebody you e-mail yourself is never told twice. `409`
  when the time is already marked.
- **unmark-suspicious**: a flagged time is unmarked - a flag set by SQL that the scan has not given a case yet too (it
  gets one, origin `manual`, first) - counts again, and the player's open reply ("The time is correct", an edit) is
  answered "Your time counts again" with the `note`; a pending case is trusted. Either way this entry is never raised
  again; an edit of the time lapses that. `409` when the time is neither flagged nor waiting in the queue.
- `404` for an unknown time, `400` for an unknown field or reason code (nothing changes).

```bash
# What is going on with this time?
curl -s -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  https://myspeedpuzzling.com/internal-api/solving-times/<timeId>/verification | jq

# The player answered our e-mail - it was the 500-piece edition, she moved the time: it counts again
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"note": "Thanks for the correction!"}' \
  https://myspeedpuzzling.com/internal-api/solving-times/<timeId>/unmark-suspicious

# Mark a time we e-mail the player about ourselves - the app does not tell them again
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"toldByHand": true}' \
  https://myspeedpuzzling.com/internal-api/solving-times/<timeId>/mark-suspicious
```

### Pairs and teams

A registered player added to somebody's pair/team result by mistake (the tracker meant a guest of the same name and
picked the account - [`pairs-and-teams/README.md`](./pairs-and-teams/README.md) "A player added by mistake"). Keyed by
the **solving time id** and the **player id**.

| Method | Path | Purpose | Body fields (all optional) |
|---|---|---|---|
| `POST` | `/internal-api/solving-times/{timeId}/members/{playerId}/replace-with-guest` | The player becomes a guest in this one result | `guestName` (≤ 100, default: the player's name) |

- Only this result changes: its group snapshot, and its pair/team (the exact set of people with the guest instead -
  found or created by `PuzzlingTeamResolver`). Other results of the old pair/team stay as they are; a pair/team left
  without results goes with `myspeedpuzzling:cleanup-empty-puzzling-teams`. The group keeps its size, so the
  prediction stays; statistics and insights follow `PuzzleSolvingTimeModified`, badges and XP are recalculated for
  everybody who was in the group. Nobody is notified.
- Answers `200` with `timeId`, `teamId` and `puzzlers` (`playerId` / `guestName` each, the tracker first).
- `409` when the player tracked the result (it is theirs) or is not a registered member of it, `404` for an unknown
  time or player, `400` for an unknown field or a player without a name and no `guestName`.

```bash
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  https://myspeedpuzzling.com/internal-api/solving-times/<timeId>/members/<playerId>/replace-with-guest | jq
```

### Online timing

Setting up an online round without a browser - demo, test-cup and load-run events on the sandbox and on production
([`online-competitions/`](./online-competitions/README.md)). Each endpoint goes through the same message and rules as
the web page it mirrors. Drafts work; no feature flag (the internal API is admin-only).

| Method | Path | Mirrors | Body |
|---|---|---|---|
| `PUT` | `/internal-api/rounds/{roundId}/online-timing` | the round's "Online timing" page | `detectionMode` (`off`/`shadow`/`on`), `unfinishedMeasure` (`left`/`placed`), `missingPieceRule` (`complete_required`/`penalty_5s`), `videoEnabled`, `participantsSeeEachOther` (what the participants' pages show - not a promise that nobody else in the video room sees a camera, online-competitions/venue.md §2.2) - all optional |
| `POST` | `/internal-api/competitions/{competitionId}/participants` | the participants sheet | `participants` (`[{"name", "country"}]`, ≤ 1000), `roundIds` (required, `[]` = none) |
| `GET` | `/internal-api/competitions/{competitionId}/online-links` | the links page / its CSV | - |

- **`PUT …/online-timing`**: turns online timing on when it is off (`EnableOnlineRound`, credited to the reviewer player -
  it also gives everybody going without a personal link one), then saves the settings (`UpdateOnlineRoundSettings`). A
  field left out keeps the round's value; a round just turned on has the page's defaults (`off`, `left`,
  `complete_required`, video off); the studio and recording are not on the page and are kept. Answers `200`
  `{"roundId", "competitionId", "turnedOn", "linksGiven", "detectionModeLocked", "videoAvailable", "onlineTiming": {…}}`.
  Refusals, all before anything is written: `409` for a round that cannot use online timing (an in-person event, not
  solo, a pick round - the reason in `error`), `409` for another finish detection from the round's start until a Reset
  (the same mode with other settings is saved), **`422 video_not_configured`** for a change of the video switches while
  no media server is configured (the page hides them then and keeps their values - sending the stored values is fine),
  `404` unknown round, `400` invalid field. `GET /internal-api/competitions/{idOrSlug}` shows the same object per round
  as `onlineTiming` (`null` = not used).
- **`POST …/participants`**: one change set of the participants sheet (`ApplyParticipantSheetChanges`, under
  `CompetitionParticipantsLock`, the reviewer player in its receipt): a new participant per new person and an entry per
  round somebody is not in yet - one group, all or nothing. **Idempotent by name**: a name is matched to the event's
  participants who are not removed by the import's name key (`ParticipantNameKey` - case, spaces, diacritics,
  apostrophes and dashes do not matter); a match is not added again, only entered into the rounds it is missing (its
  country is kept); the same name twice in the body is one person; a removed participant is never brought back. Two
  calls racing each other can still both create a person. Answers `201` `[{"participantId", "name", "roundIds",
  "created"}]` in the body's order (`roundIds` = every round the participant is in now). `409 ambiguous_name` (a name
  of several participants), `422 refused` (the sheet's rules, e.g. an unknown country - the reasons in `error`),
  `409 changed_meanwhile` (send it again), `404` unknown competition or a round of another event. On an event that
  manages registration a new person may land on the waitlist (and gets no link).
- **`GET …/online-links`**: reads only (since 2026-12 no GET writes a link - people added through `POST …/participants`
  get theirs in that write; the partners of a join-link pair/team have none, their team uses the captain's link). Answers
  `[{"participantId", "name", "roundIds", "url"}]` for everybody going (not removed, not waitlisted) with a link, by name; `url` is
  the language-free `/compete/{token}` (`OnlineLinkUrl::neutral()`, like the CSV). `409` when no round of the event uses
  online timing, `404` unknown competition. **The answer holds secrets**: `Cache-Control: private, no-store`, and it is
  never logged (`InternalApiAuditSubscriber` skips GETs and never logs a body).

```bash
# Turn on online timing for a round, with finish detection in shadow mode
curl -s -X PUT -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"detectionMode": "shadow"}' https://sandbox.myspeedpuzzling.com/internal-api/rounds/<roundId>/online-timing | jq
# → {"roundId": "…", "turnedOn": true, "linksGiven": 0, "detectionModeLocked": false, "videoAvailable": false,
#    "onlineTiming": {"enabledAt": "…", "detectionMode": "shadow", "unfinishedMeasure": "left", …}}

# Add made-up people and enter them into the round
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"participants": [{"name": "Load Tester 1", "country": "cz"}, {"name": "Load Tester 2", "country": null}], "roundIds": ["<roundId>"]}' \
  https://sandbox.myspeedpuzzling.com/internal-api/competitions/<competitionId>/participants | jq
# → [{"participantId": "…", "name": "Load Tester 1", "roundIds": ["<roundId>"], "created": true}, …]

# Their personal links (secrets - keep them out of logs and chats)
curl -s -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  https://sandbox.myspeedpuzzling.com/internal-api/competitions/<competitionId>/online-links | jq
# → [{"participantId": "…", "name": "Load Tester 1", "roundIds": ["<roundId>"], "url": "https://sandbox.myspeedpuzzling.com/compete/…"}]
```

### People to the other rounds

Partners entered into one round join the same pairs/teams of the event's other rounds - "Copy people to other rounds" of
the participants sheet (`participants-spreadsheet.md` "People to other rounds" has the matching rules).

| Method | Path | Mirrors | Body |
|---|---|---|---|
| `POST` | `/internal-api/rounds/{roundId}/copy-people` | the participants sheet | `roundIds` (the rounds to add the people in, ≥ 1), `dryRun` (both required) |

- `{roundId}` = the round the people are entered in. Only **adds** missing people: nobody is moved or removed, results,
  tables, divisions and names stay, no notification is sent. The same call again adds nobody.
- The answer names everybody: per round `added` (`participantId`, `name`, `teamId`, `team`, `wasInRound` = they were in
  the round without a pair/team, `teamHasResult` = the pair/team already has a result there, which now counts for them
  too) and `skipped` (`reason`, the reason in words, `team`, `sourceTeamId`, `teamId`, `people`, `other`). Reasons:
  `not_there`, `people_apart`, `same_name`, `two_match`, `in_another_team`, `full`, `not_enough_places`,
  `other_league_team`, `not_saved` (the sheet's own rules refused that pair/team - asked in the dry run too).
- `dryRun: true` answers the same without writing. **Always first, and on production show it to Jan.**
- `404` unknown round or a round of another event, `422` for another category, a solo round or the source round, `409`
  when the event changed meanwhile (send it again), `400` invalid body.

```bash
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"roundIds": ["<week 1>", "<week 2>"], "dryRun": true}' \
  https://sandbox.myspeedpuzzling.com/internal-api/rounds/<week 3>/copy-people | jq
# → {"dryRun": true, "competitionId": "…", "roundId": "…", "addedCount": 37, "skippedCount": 1, "rounds": [{"roundId": "…", "name": "Week 1",
#    "added": [{"participantId": "…", "name": "Robin Example", "teamId": "…", "team": "Corner Crew", "wasInRound": false, "teamHasResult": true}, …],
#    "skipped": []}, …]}
```

### Pairs and teams of a round

Backfilling an organiser's past event with official results: event → rounds → **pairs/teams** → `PUT
/internal-api/rounds/{id}/results` (by `"entry": "team:<teamId>"`) → publish. Through the participants sheet's write
message, like `POST …/participants` (`AddRoundTeamsController`).

| Method | Path | Mirrors | Body |
|---|---|---|---|
| `POST` | `/internal-api/rounds/{roundId}/teams` | the participants sheet (new pair/team + people put into it) | `teams` (1..500): `[{"name", "members": [{"name", "country"}]}]` - `name` required (≤ 255 after collapsing whitespace), `members` 0..20 (left out = `[]`), member `name` required, `country` optional (ISO alpha-2) |

- One change set of `ApplyParticipantSheetChanges` (one group, all or nothing, the reviewer player in its receipt): a
  new participant per new person, a new pair/team per new name, then each member's place in **this round** (`out`, or
  in the round without a pair/team → into the pair/team). Nothing else of theirs changes (other rounds, country, name).
- **`members: []` works** - a pair/team without named people (an organiser's sheet listing a team without its captain).
  The sheet keeps a named empty pair/team (made in advance), and its result goes on by `"entry": "team:<teamId>"`.
- **Idempotent for a script**: a name is matched to the round's pair/team of that name like the import matches it (case
  and repeated whitespace do not matter); a match is not created again, its missing members are added. The same name
  twice in the body is one pair/team. Members are matched to the event's participants who are not removed by
  `ParticipantNameKey`, exactly like `POST …/participants` (no match = a new participant; the same person twice = one).
  Two calls racing each other can still both create a person or a pair/team (then `409 ambiguous_team_name` until one
  is deleted on the participants sheet).
- Answers `201` `{"roundId", "teams": [{"teamId", "name", "created", "members": [{"participantId", "name",
  "created"}]}]}` in the body's order - `members` = the people the body named, names as stored.
- Refusals, nothing written: **`422 not_a_team_round`** (a solo round), **`422 pair_too_big`** (a pair of a `duo`
  round would hold more than 2 people - the members it has count; a `team` round's `teamSize` is a hint, never a limit),
  **`422 in_another_team`** (somebody already in another pair/team of the round, or named for two in the body - never
  moved silently; the message names the person and both pairs/teams; move them on the participants sheet if right),
  `409 ambiguous_name` (a member's name of several participants), `409 ambiguous_team_name` (two pairs/teams of the
  round have the name), `422 refused` (the sheet's rules, e.g. an unknown country - reasons in `error`),
  `409 changed_meanwhile` (send it again), `404` unknown round, `400` invalid body.

```bash
# A past teams event: the round without a time limit, the teams (one listed without anybody), their results
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"name": "Teams", "category": "team", "startsAt": "2025-10-04T14:00", "minutesLimit": null}' \
  https://myspeedpuzzling.com/internal-api/competitions/<competitionId>/rounds | jq .roundId
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"teams": [{"name": "Puzzle Pals", "members": [{"name": "Robin Example", "country": "us"}]}, {"name": "Corner Crew", "members": []}]}' \
  https://myspeedpuzzling.com/internal-api/rounds/<roundId>/teams | jq
# → {"roundId": "…", "teams": [{"teamId": "…", "name": "Puzzle Pals", "created": true,
#    "members": [{"participantId": "…", "name": "Robin Example", "created": true}]},
#    {"teamId": "…", "name": "Corner Crew", "created": true, "members": []}]}
curl -s -X PUT -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"results": [{"entry": "team:<Corner Crew teamId>", "finished": true, "seconds": 4321}]}' \
  https://myspeedpuzzling.com/internal-api/rounds/<roundId>/results | jq .changed
```

### Online-competition photos: withdrawn consent

The privacy policy lets a participant withdraw their consent to the online competition's evidence photos at any time
by writing to support; we then delete the photos. Claude does it on request, after showing the scope
([`online-competitions/media-consent-withdrawal.md`](./online-competitions/media-consent-withdrawal.md)):

| Method | Path | Does |
|---|---|---|
| `GET` | `/internal-api/competition-participants/{participantId}/online-media` | what is stored of one entry: totals, per round rows/bytes/kinds, `consentWithdrawnAt` |
| `DELETE` | `/internal-api/competition-participants/{participantId}/online-media` | `WithdrawOnlineMediaConsent` + `DeleteOnlineMediaOfParticipant`: recorded (the phone's next photo is refused, `409 media_consent_withdrawn`), every photo and burst deleted from storage and its row |
| `GET` | `/internal-api/players/{playerId}/online-media` | the same for every entry linked to the player's account that had an online entry, + `consentWouldBeRecordedOn` |
| `DELETE` | `/internal-api/players/{playerId}/online-media` | the withdrawal recorded on **every** entry of the player (also one whose online round has not started - its later uploads are refused; removed ones only with photos) and the photos deleted - `{consentRecorded, entries: [deletion counts], complete}` |

- **Find the entry**: by the player (signed-in account) or, for a person who competed through a personal link only,
  by the participant id from `GET /internal-api/competitions/{id}/online-links` (name → `participantId`).
- **Answer of a `DELETE`**: `found`, `deleted`, `failed` (the store refused or failed - the row stays), `skipped` (a
  second store not configured here), `leftoverObjectsDeleted` (objects under the entry's key prefix without a row),
  `complete`. `complete: false` → call again; idempotent, the withdrawal's first moment stays.
- The timing events, the review's decision and the official result stay - only the photos and bursts go. Account
  deletion does not delete these photos (`account-deletion.md`); this endpoint does.

```bash
# 1. Show the scope first (production: read-only, show it to Jan before the delete)
curl -s -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  https://myspeedpuzzling.com/internal-api/players/<playerId>/online-media | jq
# 2. Withdraw + delete
curl -s -X DELETE -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  https://myspeedpuzzling.com/internal-api/competition-participants/<participantId>/online-media | jq
# → {"participantId": "…", "found": 412, "deleted": 412, "failed": 0, "skipped": 0, "leftoverObjectsDeleted": 0, "complete": true}
```

### Divisions

An event's divisions and which round uses which (`docs/features/competitions-management/shared-puzzles-and-divisions.md`
D1, A10) - the same message and rules as the event's divisions page (`competition_divisions`); the entries' divisions in
bulk until the participants sheet has its Division column. Drafts work.

| Method | Path | Mirrors | Body |
|---|---|---|---|
| `GET` | `/internal-api/competitions/{competitionId}/divisions` | the divisions page | - |
| `PUT` | `/internal-api/competitions/{competitionId}/divisions` | the divisions page's Save | `divisions` (required, ≤ 12, in order): `[{"id"?, "name", "shortName"?, "roundIds"?}]`, `confirmClearing` |
| `PUT` | `/internal-api/rounds/{roundId}/entry-divisions` | - (D3: the sheet's Division column) | `entries` (required, 1-1000): `[{"participantId" \| "teamId", "division"}]` |

- **`GET …/divisions`**: `{"competitionId", "divisions": [{"id", "name", "shortName", "position", "roundIds",
  "entriesCount"}]}` in the event's order; `entriesCount` = round entries carrying it (removed participants left out).
- **`PUT …/divisions`** (`SetCompetitionDivisions`, under `CompetitionParticipantsLock`): **the whole list** - an `id` of
  the event's division keeps it (renamed / re-labelled / re-ordered as sent), no `id` - or an id that is not one of the
  event's divisions - = a new division with the server's own id, a division left
  out is deleted; `roundIds` = the rounds using it (left out = none, so every round's subset is replaced too). Answers
  like the GET. Refusals, all before anything changes: `422` with `code` = `too_many`, `invalid_name` (empty or > 60),
  `invalid_short_name` (> 12), `duplicate_name` (case does not matter), `duplicate_id`, `unknown_division` (an id of
  another event), `unknown_round` (not a round of the event); **`409 divisions_in_use`** when entries would lose their
  division (a division removed, or removed from their round) - send it again with `"confirmClearing": true` to clear
  them; `400` invalid fields, `404` unknown competition.
- **`PUT …/entry-divisions`** (`SetRoundEntryDivisions`, under the lock): a solo round's entry by `participantId`, a
  pair/team by `teamId` or by one of its members' `participantId` (the pair/team carries the division, never its
  members); `division` = the division's id, name or short label (case does not matter) - one the round uses - or `null`
  to clear. All or nothing: `422` `unknown_entry` (also a removed participant's) / `duplicate_entry` (one entry twice, e.g. a pair
  by its team and by a member) / `not_in_round` / `unknown_division` (the item in `error`). Entries
  left out keep theirs. Answers `{"roundId", "changed", "entries": [{"ref", "participantId", "teamId", "name",
  "division", "divisionRank"}]}` - every entry of the round after the change. The round's open desks are refreshed.

```bash
# St. Paul: three divisions, SOLO uses all, PAIRS two
curl -s -X PUT -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"divisions": [{"name": "Regular", "roundIds": ["<solo>", "<pairs>"]}, {"name": "Senior 55+", "shortName": "S", "roundIds": ["<solo>", "<pairs>"]}, {"name": "Junior U16", "shortName": "J", "roundIds": ["<solo>"]}]}' \
  https://sandbox.myspeedpuzzling.com/internal-api/competitions/<competitionId>/divisions | jq
# Put people into them
curl -s -X PUT -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"entries": [{"participantId": "<id>", "division": "Senior 55+"}, {"participantId": "<id>", "division": "J"}]}' \
  https://sandbox.myspeedpuzzling.com/internal-api/rounds/<solo>/entry-divisions | jq
```

### Standings

An event's standings (`docs/features/competitions-management/standings.md`) - the standings form's messages and rules
(`CreateCompetitionStanding`, `EditCompetitionStanding`, `DeleteCompetitionStanding`, `(Un)PublishCompetitionStanding`),
so organisers can be set up from a script, e.g. a weekly league as one standing per division with "count the best N".

| Method | Path | Mirrors | Body |
|---|---|---|---|
| `GET` | `/internal-api/competitions/{competitionId}/standings` | the standings page | - |
| `POST` | `/internal-api/competitions/{competitionId}/standings` | "New standing" | the standing (below) - `name`, `roundIds` (a `sum`) required |
| `PUT` | `/internal-api/standings/{standingId}` | "Edit" | the standing - a field left out keeps its value (also inside `rules`) |
| `DELETE` | `/internal-api/standings/{standingId}` | "Delete" | - |
| `POST` | `/internal-api/standings/{standingId}/publish`, `…/unpublish` | Publish / Unpublish | - |

- **The standing** (mirrors `CompetitionStandingFormData`): `name` (≤ 80), `category` (`solo`/`duo`/`team`, default
  solo), `mode` (`sum` default / `stages`), `roundIds` (the event's rounds of the category, in the standing's order,
  ≤ 50), `divisionId` (one of the event's divisions that every round uses; null = everybody), `numberedAcrossStages`
  (`stages`), `rules` {`penaltySecondsPerPiece` 0-600, `order` `finished_rounds_first`/`total_only`, `missing`
  `incomplete`/`as_zero_pieces`, `penaliseFinishedMissing`, `countBest` (1-50; null = every round - on `PUT` a left-out
  key keeps the stored value, an explicit `null` clears it), `dropTiming` (`at_end` default / `every_week` - when the
  rest is dropped, see standings.md "Count the best N"; an explicit `null` = `at_end`)}.
- **Answers** (list: `{"competitionId", "standings": [...]}`): `{"id", "name", "slug", "category", "mode", "published",
  "rules", "numberedAcrossStages"? (stages), "division"? {id, name, shortName}, "competitionId", "roundIds",
  "position"}`; create `201`, update / publish / unpublish `200`, delete `204`. The public standing JSON is
  `/api/competition-standings/{standingId}` once published (and the event public).
- **Refusals**: `400` field errors (`errors`: `rules.countBest`, …); `422` with `code` = the handler's reason, nothing
  changed - `no_rounds`, `too_many_rounds`, `unknown_round`, `wrong_category`, `limit_reached` (20 per event),
  `invalid_name`, `no_steps` (stages without a bracket), `unknown_division`, `division_not_in_round`,
  `count_best_with_stages`; `404` unknown event / standing. Every write is audit-logged (create names the new id); the
  public standings' guest snapshots start a new generation after each write.

```bash
# Best 4 of 5 weekly rounds, one standing per division
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"name": "League - 500 pieces", "category": "duo", "roundIds": ["<w1>", "<w2>", "<w3>", "<w4>", "<w5>"], "divisionId": "<division>", "rules": {"countBest": 4}}' \
  https://sandbox.myspeedpuzzling.com/internal-api/competitions/<competitionId>/standings | jq
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" https://sandbox.myspeedpuzzling.com/internal-api/standings/<standingId>/publish | jq
```

### Round results

A round's official results (`docs/features/competitions-management/official-results.md`) - the live entry / results
desk's one write path `RecordRoundResults` (under `CompetitionParticipantsLock`, three-way checked), as an organiser
(not the referees' results-only role), credited to `INTERNAL_API_REVIEWER_PLAYER_ID` (empty = the `PUT` is `400`), and
the desk's `PublishRoundResults` / `UnpublishRoundResults`. For entering a night's results an organiser sent in a
spreadsheet; a league reads them like the desk's (`GET /internal-api/leagues/{id}/standings`).

| Method | Path | Mirrors | Body |
|---|---|---|---|
| `GET` | `/internal-api/rounds/{roundId}/results` | the results desk | - |
| `PUT` | `/internal-api/rounds/{roundId}/results` | live entry's change sets | `{"results": [...]}` (below, ≤ 500) |
| `POST` | `/internal-api/rounds/{roundId}/publish-results`, `…/unpublish-results` | the desk's Publish / Unpublish | - |

- **Entries, not people:** a solo round's entry is the person (`participant_round:<id>`), a pairs/teams round's is the
  pair/team (`team:<CompetitionTeam id>`) - the result belongs to the entry. An item names it by `participantId` (the
  person, or ANY member of the pair/team - `competition_participant` ids) or by `entry` (the ref the `GET` lists).
  Only entries already in the round (people going to the event) - the API never adds people or teams (participants
  sheet, roster / participant import).
- **An item:** `{"participantId" | "entry", "puzzleId"?, "finished": true, "seconds": 1..86399, "missingPieces"?}` (a time;
  `missingPieces` = pieces missing from the box, T6 - left out = none), `{…, "finished": false, "missingPieces": n}` or
  `{…, "finished": false, "piecesPlaced": n}` (did not finish - the model stores pieces placed = the puzzle's pieces −
  `missingPieces`; the score takes the round's time limit, so give the round a `minutesLimit`), `{…, "absent": true}`
  (did not start - the desk's no-show) or `{…, "clear": true}` (no result again).
- **Who played** (official-results.md "Who played"): a pair/team time or unfinished result may carry `"lineUp":
  "everyone" | "one_missing" | "substitute"` - left out = kept as the entry has it (a time corrected keeps it), not with
  `absent`/`clear` (400), on a solo entry `422 line_up_not_team`. Every pair/team entry of an answer carries `lineUp`
  (null on a person).
- **Puzzles:** a `pick` round with `puzzlesToSolve` 1 (each entry picks one of the round's puzzles) needs `puzzleId`
  (one of the round's puzzles) on a time / unfinished - recorded as the entry's per-puzzle record like the live entry
  does (`[{roundPuzzleId, done, atSeconds = the time | piecesPlaced}]`); that is the `puzzleId` of the league cell. A
  `total` round takes no choice (`puzzleId` only when it is the round's one puzzle); `missingPieces` of an unfinished
  result needs one known puzzle (else send `piecesPlaced`). A pick round with K > 1 is not recorded here.
- **Idempotent:** `from` = what the entry holds now, a fresh change id per request; values the entry holds already are
  not sent - the same body again answers `"changed": []`.
- **All or nothing:** every item is checked first (`422 results_refused`, `problems` [{`index`, `code`, `message`}]:
  `not_in_round`, `entry_listed_twice`, `puzzle_required`, `unknown_puzzle`, `puzzle_choice_not_used`,
  `several_puzzles_to_solve`, `pieces_unknown`, `invalid_missing_pieces`, `invalid_pieces_placed`, `line_up_not_team`), then the set is
  dispatched as a dry run (any refusal of the write path = `422` with its reason, a value changed by somebody else =
  `409 changed_meanwhile`), then for real. A change made between the dry run and the write answers `409
  changed_meanwhile` with `changed` - read again and send what still differs. Shape problems are `400` (`errors`).
- **Answers:** `GET` / publish / unpublish = the round `{"roundId", "competitionId", "name", "category",
  "minutesLimit", "puzzleFormat", "puzzlesToSolve", "published", "publishedAt", "puzzles": [{puzzleId, roundPuzzleId,
  name, piecesCount}], "entries": [{entry, kind, name, participantIds, members [{participantId, name}], status
  (none | finished | unfinished | did_not_start), seconds, piecesPlaced, missingPieces, lineUp, puzzleId, result, puzzles,
  rank, enteredAt}]}`; `PUT` = `{"changed": [entry refs], "round": …}`. Publish tells the players with a finished
  result once per round (as the desk); the desk's "also reveal the puzzles the stopwatch missed" is not offered.
  Every write is audit-logged.

```bash
# A league night: pick one of two puzzles, three pairs
curl -s -X PUT -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' -d '{"results": [
  {"participantId": "<member of pair 1>", "puzzleId": "<puzzle A>", "finished": true, "seconds": 3000},
  {"participantId": "<member of pair 2>", "puzzleId": "<puzzle B>", "finished": false, "missingPieces": 12},
  {"participantId": "<member of pair 3>", "absent": true}]}' \
  https://sandbox.myspeedpuzzling.com/internal-api/rounds/<roundId>/results | jq
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" https://sandbox.myspeedpuzzling.com/internal-api/rounds/<roundId>/publish-results | jq
```

### Leagues

A league (`docs/features/leagues/README.md`) set up and run without a browser: everything the organiser pages
(`/manage-league/…`) do, through the same messages and refusals. Nothing is checked in the controllers beyond the
shape of the body; the league handlers decide. The API acts as a trusted admin (`actingPlayerId` null): it may use
any round of the league's home. Every write is audit-logged (a create names the new id) and pushes the league's live
update, like the pages.

| Method | Path | Mirrors (message) | Body / answer |
|---|---|---|---|
| `GET` | `/internal-api/leagues?series=&organization=` | - | `{"leagues": [{id, name, slug, category, published, home}]}` - every league, unpublished too |
| `POST` | `/internal-api/leagues` | "New league" (`CreateLeague`) | `name`, `category` (`solo`/`duo`/`team`), `seriesId` **or** `organizationId`, `slug`?, `description`?, `rules`? → `201` the league |
| `GET` | `/internal-api/leagues/{leagueId}` | the settings page | the league: settings, `home`, `rules`, `divisions`, `groups`, `weeksVersion`, `weeks` |
| `PATCH` | `/internal-api/leagues/{leagueId}` | Save settings (`EditLeague`) | `name`, `slug`, `description`, `category`, `rules` - a field left out keeps its value, so does a rule family left out of `rules`; last write wins (no version check - only the weeks have one) |
| `PUT` | `/internal-api/leagues/{leagueId}/home` | "Move" (`MoveLeagueHome`) | `seriesId` or `organizationId` |
| `DELETE` | `/internal-api/leagues/{leagueId}` | "Delete" (`DeleteLeague`) | `204` - the results stay on the events |
| `POST` | `/internal-api/leagues/{leagueId}/publish`, `…/unpublish` | Publish / Unpublish | the league |
| `GET` | `/internal-api/league-rules` | the rules form | `{"families": [{family, list, default, strategies: [{key, name, help, params: [{name, label, type, default, nullable, min?, max?, maxItems?, nonIncreasing?, choices?}]}]}]}` |
| `GET` | `/internal-api/leagues/{leagueId}/{divisions,groups,weeks,entrants,links,entry-links}` | the pages' lists | that list |
| `PUT` | `…/divisions` | the divisions page (`SetLeagueDivisions`) | `divisions` [{id?, name, shortName?}] - the whole list, an `id` keeps one; `shortName` (≤ 12) left out = kept, null/"" = none; `confirmClearing` → `{divisions, unlinkedParticipantIds}` |
| `GET` / `PUT` | `…/event-divisions` | the divisions page, "Divisions of your events" (`SetLeagueEventDivisions`, moving-divisions.md Part 1) | - / `divisions` {"<event division id>": "<league division id>" \| null} (the ones not named keep their mapping) → `{leagueId, eventDivisions: [{competitionId, competitionName, eventDivisionId, name, shortName, leagueDivisionId}]}`; `unknown` for an event division of no event of the league's nights. The settings `divisionsFrom` (`team` / `event`) and `divisionTables` (`played_here` / `now_here` / `now_all`) are plain fields of `rules` (PATCH; always in the answer); switching to `event` is 409 `teams_in_several_divisions` + `participantIds` while somebody is a team of two divisions (linked, by ticket or by the same MSP player). `divisionScoring` (moving-divisions.md Part 2) = `{"<league division id>": {<the scoring mode's params>}}`, in the answer only when set, sent whole on PATCH (another scoring mode clears it unless sent; an unknown param = 422 `unknown_rule_param` with `family: divisionScoring` + `division`, an unknown division = 422 on `divisionScoring.<id>`). A standings cell carries `divisionId` only when played in another division. `seasonWord` (moving-divisions.md Part 4) = `week` / `round`, a plain field of `rules` (PATCH; in the answer only when `round`, another value = 422 `invalid_rule` on `seasonWord`) |
| `PUT` | `…/groups` | the sides page (`SetLeagueGroups`) | `groups` [{id?, name}] - the whole list |
| `PUT` | `…/weeks` | the weeks page (`SetLeagueWeeks`) | `weeks` [{id?, name?, startsOn?, counts?, rounds: [{roundId, divisionId?, makeUp?, place?, sideId?}]}], `expectedVersion` (`weeksVersion` of the last read); a night leaving out `place` / `sideId` keeps them (matched by round + division - a night moved to another division without them loses them), `null` clears; a place never holds `|` or a line break (`invalid_characters`) |
| `POST` | `…/rounds` | "Add rounds" (`AddRoundsToLeague`) | `rounds` [{roundId, divisionId?, makeUp?, weekId?, place?, sideId?}] - no week = by puzzle (an earlier week's = its make-up; the same puzzles in three or more weeks = no make-ups), then by date → the weeks |
| `PUT` | `…/entrants` | teams by ticket (`UpsertLeagueEntrants`, source `api`) | `entrants` [{tickets: [...], name, divisionId?, groupId?}] → `{created, updated, skippedRemoved, skippedConflicting, entrants}` - idempotent |
| `POST` | `…/entrants` | "Add a team" (`AddLeagueEntrant`) | `name`, `divisionId`, `groupId`, `tickets` → `201` the team |
| `PATCH` / `DELETE` | `…/entrants/{entrantId}` | "Edit" / "Remove" | `name`, `divisionId`, `groupId`, `tickets` (the whole list) / - (with a ticket: kept `removed`, else `deleted`) |
| `POST` | `…/entrants/{entrantId}/restore` | "Restore" | the team |
| `POST` | `…/entrants/merge` | "Same team as …" (`MergeLeagueEntrants`) | `fromEntrantId`, `intoEntrantId` → the team merged into |
| `POST` | `…/entrants/from-entries` | "Add as a new team" (`AddLeagueEntrantsFromEntries`) | `teams` [{entry, name, divisionId?, groupId?}] → `201 {entrantIds}` |
| `POST` / `DELETE` | `…/links` | "Link to …" / "Not this team" | `participantId`, `entrantId`, `substitute` (POST) → the stored links |
| `POST` | `…/links/partners` | "Link N partners to their teams" (`LinkLeaguePartners`) | `dryRun` (required) → `{dryRun, linkedCount, leftOutCount, linked: [{participantIds, name, entrantId, team}], leftOut: [… + reason, otherTeams]}` - everybody who plays with one team without being linked to it; left out: `refused`, `two_teams`, `pair_full` (a third person in a pair - link one by one with `…/links`). The same call again links nobody. **On production show the dry run first** |
| `PUT` / `DELETE` | `…/entry-links` | "Counts for team …" (`LinkLeagueEntry`) | `entry`, `entrantId` (null = not in this league), `substitute`, `weekId` / `entry` → the overrides |
| `POST` | `…/roster` | the roster upload | multipart `files[]` (1-3 exports) → `201` the preview with `token`, `fingerprint` |
| `GET` / `DELETE` | `…/roster/{token}` | the preview / "Discard" | the preview / `204` |
| `PUT` | `…/roster/{token}/choices` | the preview's choices | `tickets` {"<ticket type>": {division, event, side}}, `teams` {"<ticket>": {…}}, `orders` ["<order number>"] → the preview; `event` = an event id, or `"<event id>\|<place>"` for a place of an event holding several (a team's `eventId` + `place` in the preview) |
| `POST` | `…/roster/{token}/confirm` | "Import" (`ImportLeagueRoster`) | `fingerprint` (the preview's) → `{created, updated, peopleAdded, skippedRemoved}` |
| `GET` | `…/leagues/{leagueId}/standings` | the organiser preview (`LeagueReader::organiserView`) | `?table=` (a key of `parts` - only a league shown in parts, `leagues/side-tables.md`; left out = the whole league) → the whole view (below), `Cache-Control: private, no-store` |
| `GET` / `PUT` | `…/leagues/{leagueId}/puzzles` | the "Puzzles" tab (`SetLeagueDivisionPuzzles`) | - / `choices` [{`divisionId`, `puzzleId`, `shown`: true\|false\|null}] (only the pairs listed change, null = back to automatic), `showTopTimes`? → `{leagueId, showTopTimes, divisions: [{divisionId, name, puzzles: [{puzzleId, name, piecesCount, brand, source}]}], notAssignedYet, choices}`; `source` = `night` / `results` / `choice`; `unknown` (`choices[i].divisionId` / `.puzzleId`), `duplicate` |
| `GET` | `…/leagues/{leagueId}/puzzle-plan` | the "Puzzle plan" tab (`leagues/puzzle-plan.md`) | the plan: `wholeLeague`, `setsSaved` (false = only proposed), `sets` [{divisionId, puzzles: [{puzzleId, letter, copies, secret, name, piecesCount, brand}], others}], `weeks`, `nights` [{roundId, weekId, …, recorded, lacksPuzzles, used: [{divisionId, puzzleId, teams, copies}]}], `teams` [{entrantId, name, divisionId, places: [{weekId, roundId, state, puzzleId, letter, byHand, madeUp, conflicts}], nightUnknownWeekIds}], `openPlaces`, `fillablePlaces` (what "Fill" can place now), `teamsWithoutDivision`, `conflictPlaces`, `issues` [{kind, weekIds, roundIds, divisionId, entrantId, puzzleId, needed, available, without}]; `state` = `upcoming` / `waiting` / `played` / `missed`. A puzzle still secret has `name` null and the id of its place on a night as `puzzleId` - send that back as it is. Every call below answers the plan |
| `PUT` | `…/puzzle-plan/sets` | "Puzzles and copies" (`SetLeaguePuzzleSets`) | `entries` [{`divisionId`?, `puzzleId`, `copies` 1-99}] - the whole list in letter order, every entry with a division or none; 422 `unknown`, `duplicate`, `division_required`, `out_of_range`, `too_many` |
| `POST` | `…/puzzle-plan/make` | "Make the plan" / "Shuffle" (`PlanLeaguePuzzles`) | `seed`?, `shuffle`?, `alsoByHand`? - fills the empty places; `shuffle` plans the nights to come anew. What does not fit is in `issues`, never an error |
| `PUT` | `…/puzzle-plan/places` | a place picked by hand (`SetLeaguePlannedPuzzles`) | `choices` [{`entrantId`, `roundId`, `puzzleId` (null empties)}]; a conflict is saved and told in `issues`; 422 `unknown`, `duplicate`, `already_played` |
| `POST` | `…/puzzle-plan/nights` | "Add the puzzles to the nights" (`AddLeaguePlanPuzzlesToNights`) | - ; every night with `lacksPuzzles`, all or none; 409 for a puzzle still secret (on the whole site, or on another night of the event, series or league) or a round that cannot change its format |

- **Rules** (`rules`): `scoring`, `count`, `missedWeek`, `sides` = `{"key", "params"}`; `tieBreaks`, `awards` = lists of
  them; `penaltySecondsPerPiece`, `penaliseFinishedMissing`, `order`. A key is a strategy of its family's registry and
  its params are that strategy's `paramsSchema()` - `GET /internal-api/league-rules` lists both, so a client builds its
  own form. Refused `422` with `code`: `unknown_rule` (+ `family`, `key`), `unknown_rule_param` (+ `family`, `key`,
  `param`), `unknown_rule_field` (+ `field`), `invalid_rule` (+ `field` - a value out of range, a wrong type).
  Told and stored only when set: `sideTables` = `own` (each side ranked on its own; `together` takes it away) and `everybody`
  = `{"key": "own_points" | "league_scoring", "params"}` (a table of everybody; `none` takes it away). `pointsFrom` =
  `whole_round` (points by the place among all divisions; `division` takes it away) and `divisionScoring` (a list per
  division) answer one question: sending one takes the stored other away, both at once = 422 `invalid_rule`, `pointsFrom`.
- **The organiser view** (`…/standings`): `league` (+ `home.publiclyVisible`), `divisions`, `groups`, `weeks` with
  their rounds (published, recorded, make-up), `teams` with tickets and people (`playerCode` only of a public
  profile), `tables` (per division: `format`, rows with `rank`, `total`, `totalText` and `cells` per week - `status`,
  `value` raw in the table's `format`, `valueText`, `dropped`, `playedTwice`, `withSubstitute`, `roundId`,
  `puzzleId`, `makeUpForWeekId`), `sideTables`, `awards`, `warnings`, `unlinked` (entries not in the league yet - their
  `entry` is what `…/entrants/from-entries` and `…/entry-links` take), `removedTeams`. `format` is one of `seconds`,
  `points`, `basis_points` (97.50 % = 9750), `count`, `hundredths`; texts are formatted from it, never by a strategy.
- **Rules** are `{key, params}` per family as stored (param names camelCase, like every internal answer); `params` is
  always an object, `{}` without params.
- **Refusals**: `400` field errors (`errors`, items named by their place: `weeks[2].rounds[0].roundId`,
  `teams[1].name`) - a blank value is refused here, before any handler; `404` unknown
  league / team / participant; `422` with `code`: the handler's reason (`too_long`, `duplicate`, `too_many`,
  `unknown`, `division_required`, `division_not_allowed`, `invalid_slug`, `invalid_characters` (a place with `|` or a line break) + `field`; a blank value never gets this far), `home_invalid`, `round_unknown` /
  `round_category` / `round_duplicate` (+ `roundId`), `not_in_league` / `team_removed`,
  `roster_not_usable` (+ `errors`), `roster_not_applicable`; `409` with `code`: `slug_taken`, `category_locked`,
  `divisions_in_use` / `divisions_unmapped_rounds` (send `confirmClearing`), `weeks_changed` (+ `currentVersion` -
  read and send again), `ticket_taken` (+ `ticket`), `two_teams_in_division` (+ `participantIds`), `roster_stale` (+ `fingerprint` - read
  the preview again); `404 roster_gone` (imported, discarded or older than 24 h). Conflicts stay `409`, like the other
  internal endpoints.
- **Roster**: the same services as the page (`RosterUpload`, `ParticipantImportStash`, `LeagueRosterPlanner`): only
  the whitelisted columns are kept, nothing is imported before the confirm, the upload is kept 24 h credited to
  `INTERNAL_API_REVIEWER_PLAYER_ID` (empty = `400`). The upload gets the page form's checks (`ExcelImportFormData`:
  1-3 files, 5 MB each, CSV / XLSX types, not empty, upload not failed) - any of them is `422 roster_not_usable` with
  the reasons in `errors`. Choices share the page's format (`LeagueRosterChoices`); the API refuses (`400`) a key not
  in the files or a value that is no id, where the page ignores it; `null` clears like `""`. Texts in the preview are
  English.

```bash
API=https://sandbox.myspeedpuzzling.com/internal-api; AUTH="Authorization: Bearer $SANDBOX_INTERNAL_API_TOKEN"
# The rule families and their strategies
curl -s -H "$AUTH" $API/league-rules | jq '.families[] | {family, keys: [.strategies[].key]}'
# A pairs league of a series, best 4 weeks, points by place
curl -s -X POST -H "$AUTH" -H 'Content-Type: application/json' \
  -d '{"name": "Winter Pairs League", "category": "duo", "seriesId": "<seriesId>", "rules": {"scoring": {"key": "points_table", "params": {}}, "count": {"key": "best_n", "params": {"n": 4}}}}' \
  $API/leagues | jq '{id, slug}'
curl -s -X PUT -H "$AUTH" -H 'Content-Type: application/json' -d '{"divisions": [{"name": "Competitive"}, {"name": "Relaxed"}]}' $API/leagues/<id>/divisions | jq
curl -s -X POST -H "$AUTH" -H 'Content-Type: application/json' -d '{"rounds": [{"roundId": "<round>", "divisionId": "<division>"}]}' $API/leagues/<id>/rounds | jq
# The roster: upload, choose, confirm
curl -s -X POST -H "$AUTH" -F 'files[]=@tickets.csv' -F 'files[]=@questionnaire.csv' $API/leagues/<id>/roster | jq '{token, fingerprint, counts}'
curl -s -X POST -H "$AUTH" -H 'Content-Type: application/json' -d '{"fingerprint": "<fingerprint>"}' $API/leagues/<id>/roster/<token>/confirm | jq
curl -s -X POST -H "$AUTH" $API/leagues/<id>/publish | jq .published
curl -s -H "$AUTH" $API/leagues/<id>/standings | jq '.tables[] | {divisionId, format, rows: [.rows[] | {entrantId, rank, totalText}]}'
```

### Round format, labels, Unboxed and table names

Setting up a real event's rounds without a browser - the Speed Puzzle World Series' back-to-back blocks, per-puzzle
Unboxed and hall table names (`docs/features/competitions-management/spws-wizard.md` package D,
`table-labels-and-plates.md`, `spws-unboxed-per-puzzle.md`). The web pages' messages, one per call, every check before
anything is written.

| Method | Path | The page / message | Body |
|---|---|---|---|
| `PATCH` | `/internal-api/rounds/{roundId}` | the round form's format field - `EditCompetitionRound` | `puzzleFormat` (`total` / `pick`), `puzzlesToSolve` (K of `pick`) - with any other round field |
| `PUT` | `/internal-api/rounds/{roundId}/arrangement` | the round puzzles page's order + labels - `ArrangeRoundPuzzles` | `puzzleIds` (order), `labels` (`{"<puzzleId>": "Challenge 3" \| null}`) - at least one |
| `PUT` | `/internal-api/rounds/{roundId}/unboxed` | the round puzzles page's Unboxed - `ChangeRoundUnboxed` | `unboxed` (required), `unboxedPuzzleIds`, `confirmReveal` |
| `GET` / `PUT` | `/internal-api/rounds/{roundId}/table-labels` | the seating page's "Table names" - `SetRoundTableLabels` | `labels` (list or null) or `generate` (`{letters, numbers, seats, seatStyle, order, skip}`), `alsoRounds` |

- **Format**: `pick` + `puzzlesToSolve` = each entrant solves K of the round's puzzles; K = all of them is "Solve all"
  (a back-to-back block, the order recorded). Left out = kept; either field alone keeps the other as the round has it;
  `puzzlesToSolve` with `total` is a `400`. Refused `409` (`RoundPuzzleFormatRefused`: K outside 1..N - add the
  puzzles first -, a round using online timing, recorded per-puzzle results that would break). "Solve all" is stored as
  K = N: a puzzle added later makes it "pick K of N+1" - send the format again. Open judge pages are refreshed.
- **Arrangement**: puzzles named by their puzzle id; a puzzle left out of `puzzleIds` keeps its place after them, one
  left out of `labels` its label; `null` / `""` = the letter of its place; a label is at most 40 characters; a puzzle
  that is not the round's, or one named twice, is a `400`. Answers the round (`position`, `label`, `effectiveLabel`).
- **Unboxed**: `true` = every puzzle of the round (the per-puzzle marks are cleared, like the page); `false` +
  `unboxedPuzzleIds` = exactly these puzzles, the others not; `false` without the list = the per-puzzle marks stay as
  they are (`ChangeRoundUnboxed` with `null`). A list with `true` is a `400`. A change that lets a box picture out
  before the round's results are first published (a puzzle unboxed now would not be - secret puzzles not revealed yet
  included, to be safe) is refused `409 pictures_would_show` with `puzzles` unless `"confirmReveal": true` (the page's
  confirm). Answers the round (`unboxed` on it and on each puzzle).
- **Table names**: the whole list of names (`["A1 L", "A1 R", …]`, item *i* names table number *i + 1*) or the hall
  generator; `alsoRounds` gives more rounds of the event the same list; all or nothing (`422 invalid_labels` /
  `labels_refused` - `too_few` when somebody sits at a number the list does not name). `GET` answers the list. Round
  answers carry `tableLabels: {"count", "first", "last"}` only on a named round.
- **Reads**: every round answer (`GET …/competitions/{idOrSlug}`, the round writes) carries `puzzleFormat`,
  `puzzlesToSolve`, `unboxed`, `tableLabels` (when set) and per puzzle `position`, `label`, `effectiveLabel`, `unboxed`.
- **Order for a script** (SPWS block "Challenges 3 + 4" of the Teams): `POST …/rounds` (or `PUT …/puzzles`) with both
  puzzles → `PUT …/arrangement` (labels "Challenge 3", "Challenge 4") → `PUT …/unboxed`
  `{"unboxed": false, "unboxedPuzzleIds": ["<Buffalo>"]}` → `PATCH` `{"puzzleFormat": "pick", "puzzlesToSolve": 2}`;
  then `PUT …/table-labels` `{"generate": {"letters": "A-H", "numbers": "1-22", "skip": "H22", "seats": 1}, "alsoRounds":
  [<the other Teams round>]}`.

```bash
curl -s -X PUT -H "Authorization: Bearer $SANDBOX_INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"labels": {"<puzzleA>": "Challenge 3", "<puzzleB>": "Challenge 4"}, "puzzleIds": ["<puzzleA>", "<puzzleB>"]}' \
  https://sandbox.myspeedpuzzling.com/internal-api/rounds/<roundId>/arrangement | jq '.puzzles[] | {name, label}'
curl -s -X PUT -H "Authorization: Bearer $SANDBOX_INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"unboxed": false, "unboxedPuzzleIds": ["<puzzleB>"]}' \
  https://sandbox.myspeedpuzzling.com/internal-api/rounds/<roundId>/unboxed | jq '.puzzles[] | {name, unboxed}'
curl -s -X PATCH -H "Authorization: Bearer $SANDBOX_INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"puzzleFormat": "pick", "puzzlesToSolve": 2}' \
  https://sandbox.myspeedpuzzling.com/internal-api/rounds/<roundId> | jq '{puzzleFormat, puzzlesToSolve}'
```

### A person's name

For a person (or a service that writes for them) who asks us to take their name off: find it, then **hide** it or
**delete** it. What each of the two means and which one to choose: `competitions-management/hidden-names.md`
("Answering a request"). All three are a `POST`, so the name is in no address and no access log; it is never in an
error message, the audit log or a Sentry event either.

| Method | Path | Purpose | Body |
|---|---|---|---|
| `POST` | `/internal-api/person-names/find` | Where the name stands. Changes nothing | `name` |
| `POST` | `/internal-api/person-names/hide` | The public reads "Hidden Puzzler", the organiser keeps the name and can show it again | `name`, `places` (the `ref`s) |
| `POST` | `/internal-api/person-names/delete` | The name is gone for good, for the organiser too. **Cannot be undone** | `name`, `places`, `fingerprint` (of the list that was agreed to) |

- **`find`** answers `places` (`ref`, `kind`, `name` as written there, `where`, `competitionId`, `leagueId`, `tiedById`,
  `canBeHidden`, `hidden`, `removed`), `accounts` (players of that name: never touched, their owner changes them),
  `inPageText` (an event's own text has the name, for a person to rewrite), `deletedBefore` (events where it was deleted
  already - their rows are not among the places), `oneWord` ("Anna": many people's name - look at every place) and the
  `fingerprint` of the list. The name is compared folded and in any order of its words.
- **Nobody knows from a name who it is.** Two people can share it: look at the places (events, dates, partners) before choosing.
- **`hide`** works where `canBeHidden` is true: a participant of an event. Any other place among `places` = `400`, nothing
  hidden. It is the sheet's own change (`ApplyParticipantSheetChanges`, one per event, so the organiser can undo it
  there), event by event - after a `409` send it again. Answers `hidden` and `notHidden`: the places that still have
  the name. A pair or team called after the person is among them although the public does not read it
  ("The rule" in `hidden-names.md`).
- **`delete`** deletes exactly `places`, all or nothing (`DeletePersonName::ofName()`). `409 changed_meanwhile` when any place of the name
  was added, changed or is gone since `find`: show the new list. Answers `deleted` and `left`.
- Both writes need `INTERNAL_API_REVIEWER_PLAYER_ID`.

```bash
# 1. Where is it? (show the list to Jan, production is never changed without his yes)
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"name": "Jane Doe"}' https://myspeedpuzzling.com/internal-api/person-names/find | jq
# 2a. Hide it
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"name": "Jane Doe", "places": ["participant:<id>"]}' https://myspeedpuzzling.com/internal-api/person-names/hide | jq
# 2b. Or delete it for good
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"name": "Jane Doe", "places": ["participant:<id>", "partner:<id>"], "fingerprint": "<from find>"}' \
  https://myspeedpuzzling.com/internal-api/person-names/delete | jq
```

### E-mail blocks and messages to players

For a player whose e-mail does not arrive (a mistyped domain like `googlemail.mail.com`): stop every e-mail to the
address, tell them in the app, and reach them in their messages. Keyed by the **player id**.

| Method | Path | Purpose | Body |
|---|---|---|---|
| `GET` | `/internal-api/players/{playerId}/email-block` | Is the player's current address suppressed, why, since when (`404` = nothing holds mail back) | - |
| `PUT` | `/internal-api/players/{playerId}/email-block` | Block the address by hand | `reason` (required, ≤ 500) |
| `DELETE` | `/internal-api/players/{playerId}/email-block` | Lift a block by hand (`204`; `404` when not blocked by hand) | - |
| `POST` | `/internal-api/players/{playerId}/messages` | A chat message from the team (`204`) | `text` (required, ≤ 2000, plain text) |

- **A block by hand** is an `email_suppression` row with `source = manual` (mass-mailing README "Suppressed
  addresses"): `MailStreamRouting` drops **every** e-mail to the address - sign-in links and codes, password resets,
  notifications, digests (the newsletter is Listmonk's: it only goes to verified addresses and blocklists bounces on its
  own). The player sees a notice on every page: "We have stopped sending any e-mails to {email}." + `reason` as
  written (one language - write it in the player's) + "Please check your address and change it if it is wrong." + the
  link to change it. Kept on the address, so a changed address is free at once (the player does not need us); changing
  back to the blocked one is blocked again. `PUT` again with another reason = the new reason; on an address that already
  bounced it turns that row into a block by hand; a later bounce never turns it back. `DELETE` removes the whole row.
  `409` when the player has no e-mail address.
- **A message** comes from `INTERNAL_API_REVIEWER_PLAYER_ID` (required): their direct conversation with the player
  continues (a pending or ignored request is accepted), otherwise an accepted one starts - no request step, the
  player's "direct messages off" does not apply, and they can answer. It shows in `/messages` with the unread badge
  (the unread e-mail digest is dropped by the block, as it should be).

```bash
# Susanne typed googlemail.mail.com - stop the mail, tell her why, write to her
curl -s -X PUT -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"reason": "Your address ends with googlemail.mail.com, a domain that does not exist, so none of our e-mails reach you."}' \
  https://myspeedpuzzling.com/internal-api/players/<playerId>/email-block | jq
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"text": "Hi Susanne, ..."}' \
  https://myspeedpuzzling.com/internal-api/players/<playerId>/messages
```

### Puzzle image analysis

A pipeline outside the app (Jan's Mac, local open models) analyses every puzzle box image - finds and crops the
artwork (many images are photos of the box), computes colour and structure features, tags theme and style - and pushes
the results here daily. They feed later pages (a personal Insights page); nothing shows them yet. Storage is generic:
one current row per puzzle and **analyzer** (`puzzle_image_analysis`, unique `(analyzer, puzzle_id)`), the payload
(`result`) stored as it came, versioned by `analyzerVersion` - no history, a newer push replaces the row. No reviewer
needed.

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/internal-api/puzzle-images` | The work list: puzzles with a shown image, a page at a time |
| `PUT` | `/internal-api/puzzles/{puzzleId}/image-analysis/{analyzer}` | Store one analysis → `200` with the stored row |
| `POST` | `/internal-api/puzzle-image-analyses` | Store up to 200 analyses → `200` with an outcome per item |
| `GET` | `/internal-api/puzzles/{puzzleId}/image-analysis` | Every stored analysis of a puzzle, payloads included (debugging) |
| `POST` | `/internal-api/puzzle-image-claims` | A worker claims its next images (lease) → the work list's items |
| `POST` | `/internal-api/puzzle-image-claims/release` | A worker releases its claims → `{"released": n}` |
| `GET` | `/internal-api/puzzle-image-analyses` | Stored results of one analyzer in bulk, payloads included |

- **Analyzers** (`ImageAnalyzer`, a backed enum - a new kind of analysis is one new case there; payload schemas in
  [`insights/image-taxonomy.md`](./insights/image-taxonomy.md) §11): raw, from the image - `artwork`, `colors`,
  `traits`, `ocr`, `barcode`, `vision_labels`, `embed_siglip2` (SigLIP 2 of the artwork crop), `embed_siglip2_full`
  (SigLIP 2 of the whole image - its own analyzer since 2026-10-18, so it can run before `artwork` exists),
  `embed_dinov2` (embeddings as base64 float16 inside the JSON, ~3 KB a vector), `embed_dinov2_patches` (DINOv2 patch
  tokens of the crop: mean + 2×2 grid, ~14 KB, for search by a photo of a part), `segmentation`, `describe`,
  `piece_scale` (piece-sized ambiguity of the crop on a grid matching the real piece layout, CPU); derived on the Mac
  from those - `box_text`, `zeroshot`, `neighbours`, `tags`, `crop_trust` (how far to trust the artwork crop + the
  split quality marks). The largest expected payload (`ocr`, capped at 400 lines) is ~16 KB. What part of the image an analyzer looks at (the cropped artwork, the whole photo) is its own
  business - the fingerprint always names the source image.
- **imageFingerprint** - which picture an analysis describes: the first 16 hex characters of `md5(puzzle.image)`
  (`PuzzleImageFingerprint`, computed the same in SQL). A new picture always gets a file name never written before
  (`PuzzleImageNamer`, since 2026-10-07 - the image caches key on the name), so the path names the picture and nothing
  is stored on the puzzle. A secret puzzle's picture renamed by `SecretPuzzleHides` gets a new fingerprint for the same
  picture - analysed once more, never wrong. Send back exactly the `imageFingerprint` the list gave.
- **Hidden images** (`hide_until` or `hide_image_until` in the future - secret competition puzzles, placeholders before
  their reveal) are never listed, read or accepted: they answer like an unknown puzzle (`404` / `not_found`).
- **List** `?analyzer=&version=&status=missing|stale|all&limit=1..1000 (500)&after=<puzzleId>&requires=<a>,<b>`, in
  puzzle id order:
  `missing` = no row for the analyzer; `stale` = no row, or one of another picture (fingerprint), or - when `version`
  is given - of another `analyzerVersion`; `all` (default) = every puzzle with a shown image. `analyzer` is required for
  `missing` and `stale`. Each puzzle: `puzzleId`, `name`, `piecesCount`, `manufacturer` `{id, name}` (or null),
  `imageUrl` (the full-size original, `{NGINX_PROXY_BASE_URL}/original/<path>` - downloadable from anywhere),
  `imageFingerprint`, `imageRatio`, `solvedCount` (every counted result of the puzzle - solo, pairs and teams,
  suspicious ones left out, the catalogue's "Completed N×" from `puzzle_statistics`, 0 when nobody solved it; the
  pipeline proposes crops of the most-solved puzzles first; same statement, no extra query), `uploadMetadata` (what
  the picture's file carried when it was uploaded - camera EXIF or not, the capture time, the software family, the
  camera brand, the original size and format, and its `source`: `server` = read from the file that arrived,
  `browser` = read by the page before it shrank the photo (self-reported); null when not known, e.g. every picture
  stored before 2026-10;
  [upload-image-metadata.md](upload-image-metadata.md)), `analyses`
  `{<analyzer>: {analyzerVersion, imageFingerprint, analyzedAt, receivedAt}}` (an object, `{}` when none). `nextCursor` is the next page's `after`, null on the last page. `requires`
  narrows any status to puzzles whose picture already has results of those analyzers (below). Unknown parameters or
  bad values: `400` with `errors`. The last, empty page of a `stale` walk reads every puzzle once
  (~0.35 s measured on 41k × 4 analyzers) - fine once a day.
- **PUT body**: `analyzerVersion` (≤ 50 characters), `imageFingerprint`, `analyzedAt` (optional, ISO 8601, UTC without
  an offset - stored in UTC), `result` (a JSON object with at least one field, at most 64 KB JSON-encoded - the limit is
  per analyzer, `ImageAnalyzer::maxResultBytes()`). Only `artwork` payloads are looked into: `bbox` `{x, y, w, h}` and
  `corners` (4 points, `{x, y}` or `[x, y]`), when present and not null, are fractions 0..1 of the image, `w`/`h` above 0,
  `x + w ≤ 1`, `y + h ≤ 1` (a model's rounding of 1e-6 tolerated). Answers the stored row: `puzzleId`, `analyzer`,
  `analyzerVersion`, `imageFingerprint`, `current` (it describes the puzzle's present picture), `analyzedAt`,
  `receivedAt` (ISO 8601) and `result`. `404` unknown puzzle or hidden image, `409` the picture changed since it was
  listed (the error names the current fingerprint), `422` an invalid analysis or an unknown analyzer
  (`{"error", "errors": {"field": "…"}}`, e.g. `result.bbox`; a NUL character anywhere in `result` - keys too - or in
  `analyzerVersion` / `imageFingerprint` is one: Postgres refuses it), `400` malformed JSON.
- **Batch** `{"items": [{puzzleId, analyzer, analyzerVersion, imageFingerprint, analyzedAt?, result}, …]}` (1-200
  items, else `422`): one transaction, a refused item never fails the others. Answers `counts` per outcome and `items`
  in order: `{index, puzzleId, analyzer, status, message?, currentFingerprint?, errors?}` with `status` `stored`,
  `stale_fingerprint` (`currentFingerprint` = the puzzle's picture now, absent when it has none), `not_found` or
  `invalid` (`errors` by field). The same puzzle and analyzer twice in one batch: the later item wins. The audit log
  gets the counts (`summary`), never the payloads.
- **Payload notes**: `result` is jsonb - the values are kept, the **order of keys is not**. The app decodes JSON
  objects into PHP arrays, so an empty object comes back as `[]` and **a map with numeric keys** (`{"0": …, "1": …}`)
  **comes back as a list** - use string keys that are not numbers, send null or leave an empty map out. Puzzle merges
  delete the merged puzzle's rows (the survivor keeps its own, stale if it takes the merged puzzle's image).
- **Versions are compared for equality**, never ordered: a push of `1.0.0` replaces a stored `1.1.0`, and `stale` /
  claims for one version treat every other version as to-do. **Run one version per analyzer at a time** - a worker on
  an older version would overwrite the newer results.
- **Derived analyzers name other puzzles** (`neighbours`, `zeroshot`/`tags` built from them): a puzzle they name may
  have become secret since (hide_until / hide_image_until set later). Consumers re-check every referenced id against
  the hidden-image condition before showing it - only the analysed puzzle itself is filtered by the API.
- **Claims (several machines in parallel)**: a worker never works from the plain list - it claims.
  `POST /internal-api/puzzle-image-claims` `{analyzer, version, worker (≤ 64), limit (1-200, 50), leaseSeconds
  (60-7200, 1800), requires? (list of analyzers)}` takes up to `limit` puzzles that are still to do for the analyzer (no analysis, another picture or
  another `version`) and that no **other** worker holds (no claim, an expired one, or this worker's own), and answers
  them as `{"puzzles": [...]}` in the list's item shape (`claims.<analyzer>` = `{worker, expiresAt}`). **Fresh work
  comes first** (puzzle id order); this worker's own unexpired claims come after it - they are returned, and their
  lease extended, only when there is not enough fresh work to fill `limit`. So a worker keeps advancing past images it
  holds but skipped, and **pre-fetching the next batch while working on one is a plain second claim** - the first
  batch's claims stay valid, nothing has to be re-claimed; pick `leaseSeconds` to cover a batch. **Release the images
  a worker failed on or skips** (below), so another worker or a later run takes them instead of waiting for the lease.
  Two machines never get the same image: claims and stores take one advisory lock (`SerializedByLock`, held until the
  commit) - the real guarantee; the one statement is a backstop on its own (candidates `FOR NO KEY UPDATE SKIP LOCKED`,
  then `INSERT … ON CONFLICT (analyzer, puzzle_id) DO UPDATE … WHERE` the claim is expired or this worker's, `RETURNING`
  what was really taken - `ClaimPuzzleImagesHandler`, table `puzzle_image_analysis_claim`).
  **Storing a result (PUT or batch) deletes that puzzle's claim for the analyzer** in the same transaction - whichever
  worker held it. `POST /internal-api/puzzle-image-claims/release` `{worker, analyzer?, puzzleIds?}` lets go of a
  worker's own claims (on shutdown, or images it gave up on). A crashed worker's claims simply expire. The plain list
  stays read-only and ignores claims; its items show the claims held now (`claims`, `{}` when none). `400` with
  `errors` for invalid fields.
- **`requires` - what must be done first** (claim body `"requires": ["artwork", "ocr"]`, list query
  `requires=artwork,ocr`): only puzzles whose **current** picture already has a result of **every** listed analyzer,
  of **any** `analyzerVersion`. A result made from an older picture (its `imageFingerprint` is not the puzzle's
  current one) does not count - its crop or OCR lines describe a picture the puzzle no longer has. Absent or empty =
  no filter (as before). An unknown analyzer, the claimed/listed `analyzer` itself, or anything but a list of strings
  (claims) / one comma-separated value (list; `requires[]=` is refused, it would otherwise be dropped unnoticed) is a
  `400` with `errors.requires`, like the endpoints' other invalid fields; duplicates are ignored. It is only a filter
  of the candidates (`RequiredImageAnalyses`: one `EXISTS` per analyzer, a probe of the unique `(analyzer, puzzle_id)`
  index) - the claims' lock, ordering and `ON CONFLICT` guard are unchanged. **The API does not know which analyzer
  needs which**; the pipeline's profiles enforce it ([`insights/implementation-plan.md`](./insights/implementation-plan.md)
  §1.2, `image-taxonomy.md` §19):

  | Analyzer | requires |
  |---|---|
  | `ocr`, `barcode`, `embed_siglip2_full`, `artwork` | - |
  | `colors`, `traits`, `piece_scale`, `segmentation`, `embed_dinov2`, `embed_dinov2_patches`, `embed_siglip2`, `vision_labels` | `artwork` |
  | `describe` | `artwork`, `ocr` |
  | `box_text`, `zeroshot`, `neighbours`, `tags`, `crop_trust` (derived on the Mac) | their raw inputs (no image needed) |

- **Bulk read**: `GET /internal-api/puzzle-image-analyses?analyzer=<a>&limit=1..1000 (500)&after=<puzzleId>&onlyCurrent=1`
  - every stored analysis of one analyzer, in puzzle id order, hidden images left out: `{"analyzer", "items": [{puzzleId,
  analyzer, analyzerVersion, imageFingerprint, current, analyzedAt, receivedAt, result}], "nextCursor"}`. `current` =
  it describes the picture the puzzle has now; `onlyCurrent=1` returns only those. A page ends after `limit` rows or
  once its results pass ~8 MB (`GetPuzzleImageAnalyses::MAX_PAGE_BYTES`, the row crossing it is the last one) - follow
  `nextCursor` until it is null, a short page is not the end. An embedding row is ~3-6 KB, so 500-1000 rows of
  `embed_*` is ~3-6 MB.
- **Reading them in the app**: `GetPuzzleImageAnalyses::forPuzzles($puzzleIds, onlyCurrent: true)` - decoded results
  keyed by puzzle and analyzer, one statement, hidden images left out.

```bash
# How many images can the crop analyzers work on already? (stale for embed_dinov2 and the artwork crop is there)
curl -s -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  "https://myspeedpuzzling.com/internal-api/puzzle-images?analyzer=embed_dinov2&status=stale&requires=artwork&limit=1000" | jq '.puzzles | length'

# What is still to do for the colour analyzer v2 (missing, another picture, or an older version)?
curl -s -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  "https://myspeedpuzzling.com/internal-api/puzzle-images?analyzer=colors&version=colors-v2&status=stale&limit=500" | jq
# → {"puzzles": [{"puzzleId": "018d…", "name": "…", "piecesCount": 1000, "manufacturer": {"id": "…", "name": "Ravensburger"},
#     "imageUrl": "https://img.myspeedpuzzling.com/original/ravensburger-….jpg", "imageFingerprint": "3f2a9c0d4b1e7a65",
#     "imageRatio": 1.38, "solvedCount": 42, "uploadMetadata": null, "analyses": {"artwork": {"analyzerVersion": "crop-v1", "imageFingerprint": "3f2a9c0d4b1e7a65",
#     "analyzedAt": "2026-10-18T05:12:00+00:00", "receivedAt": "2026-10-18T06:00:03+00:00"}}}], "nextCursor": "018d…"}

# Store one
curl -s -X PUT -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"analyzerVersion": "crop-v1", "imageFingerprint": "3f2a9c0d4b1e7a65", "analyzedAt": "2026-10-18T05:12:00Z",
       "result": {"bbox": {"x": 0.04, "y": 0.11, "w": 0.92, "h": 0.71}, "isPhoto": true}}' \
  https://myspeedpuzzling.com/internal-api/puzzles/<puzzleId>/image-analysis/artwork

# A worker takes its next 50 images for the caption model - only those whose current picture already has its
# artwork crop and OCR lines (another Mac calling at the same moment gets others)
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"analyzer": "describe", "version": "1.0.0+qwen3vl8b-4bit", "worker": "mac-mini", "limit": 50, "leaseSeconds": 1800,
       "requires": ["artwork", "ocr"]}' \
  https://myspeedpuzzling.com/internal-api/puzzle-image-claims
# → {"puzzles": [{"puzzleId": "…", "imageUrl": "…", "imageFingerprint": "…", …,
#     "claims": {"describe": {"worker": "mac-mini", "expiresAt": "2026-10-18T15:30:00+00:00"}}}]}

# Shutting down - let the other Mac have the rest
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"worker": "mac-mini"}' https://myspeedpuzzling.com/internal-api/puzzle-image-claims/release
# → {"released": 37}

# Every current DINOv2 embedding, 500 at a time (to compute neighbours)
curl -s -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  "https://myspeedpuzzling.com/internal-api/puzzle-image-analyses?analyzer=embed_dinov2&onlyCurrent=1&limit=500&after=<nextCursor>"
# → {"analyzer": "embed_dinov2", "items": [{"puzzleId": "…", "analyzerVersion": "1.0.0+dinov2-l", "current": true,
#     "result": {"dim": 1024, "dtype": "f16", "cls": "<base64>"}, …}], "nextCursor": "…"}

# Store a batch
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"items": [{"puzzleId": "<puzzleId>", "analyzer": "tags", "analyzerVersion": "tags-v1",
                  "imageFingerprint": "3f2a9c0d4b1e7a65", "result": {"tags": ["animals", "watercolour"]}}]}' \
  https://myspeedpuzzling.com/internal-api/puzzle-image-analyses
# → {"counts": {"stored": 1, "stale_fingerprint": 0, "not_found": 0, "invalid": 0},
#    "items": [{"index": 0, "puzzleId": "…", "analyzer": "tags", "status": "stored"}]}
```

### Finished-puzzle photos

The same pipeline's `finished_photo` analyzer works on **players' photos of the finished puzzle** (the photo of a
solving time): it finds the assembled puzzle in the photo, straightens it and measures it - a second view of the
puzzle's picture for the picture-based difficulty estimate ([`insights/finished-photos.md`](./insights/finished-photos.md)).
**A photo is known only by its puzzle and `photoFingerprint`** (the first 16 hex characters of md5 of its stored path,
like `imageFingerprint` of a catalogue picture): no endpoint ever answers a player, a solving time or the stored path
(it names the player). **A private player's photo never leaves the app**, a hidden puzzle's (hide_until /
hide_image_until) neither. Nothing here is shown anywhere. Storage: `finished_photo_analysis`, one row per photo and
analyzer (keyed internally to the solving time - cascade on its deletion), `photoFingerprint` + the catalogue
`imageFingerprint` the photo was matched against; a new catalogue picture or another photo makes the row stale. The
daily `myspeedpuzzling:prune-finished-photo-analyses` deletes rows of photos that were removed, replaced or whose player
went private. The catalogue endpoints above refuse `finished_photo` (`ImageAnalyzer::catalogue()`).

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/internal-api/finished-photos` | The work list: puzzles with photos of public players, a page at a time |
| `GET` | `/internal-api/puzzles/{puzzleId}/finished-photos/{photoFingerprint}` | One photo: the image proxy's 1200 px JPEG (metadata stripped) |
| `POST` | `/internal-api/finished-photo-analyses` | Store up to 200 analyses → `200` with an outcome per item |
| `GET` | `/internal-api/finished-photo-analyses` | The stored analyses in bulk, payloads included |

- **Work list** `?analyzer=finished_photo&version=&status=missing|stale|all&limit=1..1000&perPuzzle=1..20&after=`
  (defaults: `finished_photo`, `all`, 200, 4): puzzles in id order (keyset `after`), each with `piecesCount`, its
  catalogue `imageUrl` + `imageFingerprint` (the photo is found by matching that picture) and up to `perPuzzle` photos
  - the oldest results first, so the choice is stable - each with `photoFingerprint`, `photoUrl` (the endpoint below)
  and what is stored for it (`analysis`, null = nothing). `status` filters the photos: `missing` = no analysis, `stale`
  = none, or one of another photo, another catalogue picture or (with `version`) another version. A puzzle without a
  photo left is skipped but scanned, so **a page may hold fewer puzzles than `limit`, even none - follow `nextCursor`
  until it is null**. Two statements a page; an unknown parameter is a 400.
- **One photo**: the image proxy's `puzzle_large` rendition (≤ 1200 px JPEG, EXIF orientation applied, all metadata -
  GPS included - stripped; `FinishedPhotoRendition`), streamed through the app so the stored path never leaves it,
  `Cache-Control: private, no-store`. `404` when the fingerprint is not one of the puzzle's current photos of a public
  player or the puzzle is hidden; `503` + `Retry-After` when the proxy fails (try again later). The pipeline sends the
  token only to this API's own host.
- **Store** body `{"items": [{puzzleId, analyzer: "finished_photo", analyzerVersion, photoFingerprint,
  imageFingerprint, analyzedAt?, result}]}`, one transaction, serialized (`RecordFinishedPhotoAnalyses`); outcome per
  item like the image analyses: `stored`, `stale_fingerprint` (the catalogue picture changed - `currentFingerprint` - or
  the photo is no longer one of the puzzle's), `not_found` (unknown puzzle, hidden image), `invalid` (with `errors`; the
  `result` within 64 KB). The same photo twice in a batch: the later item wins.
- **Bulk read** `?analyzer=finished_photo&limit=1..1000&after=&onlyCurrent=1`: `{puzzleId, analyzer, analyzerVersion,
  photoFingerprint, imageFingerprint, analyzedAt, receivedAt, current, result}` in analysis order (keyset `after` = the
  previous `nextCursor`); `current` = still one of the puzzle's photos of a public player, matched against its current
  catalogue picture. Hidden puzzles left out.

```sh
# What is still to do for finished_photo 1.0.0, 200 puzzles at a time
curl -s -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  'https://myspeedpuzzling.com/internal-api/finished-photos?status=stale&version=1.0.0%2Bsift-siglip2-dinov2'
# → {"analyzer": "finished_photo", "puzzles": [{"puzzleId": "018d…", "piecesCount": 1000,
#     "imageUrl": "https://img.myspeedpuzzling.com/original/….jpg", "imageFingerprint": "3f2a9c0d4b1e7a65",
#     "photos": [{"photoFingerprint": "9c1d…", "photoUrl": "https://myspeedpuzzling.com/internal-api/puzzles/018d…/finished-photos/9c1d…",
#                 "analysis": null}]}], "nextCursor": "018d…"}
```

### Puzzle tags

The tags of a puzzle's picture (`puzzle_tag`, [`insights/tags.md`](./insights/tags.md)) are derived by the app from the
image pipeline's `tags` analysis of the puzzle's **current** picture, plus the corrections of admins and moderators -
their own data, so a correction survives every re-run of the analysis. Stored, not shown publicly. No web UI for the
corrections yet; these endpoints are the way in (one tag at a time - e.g. from a spot-check sheet).

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/internal-api/puzzles/{puzzleId}/tags` | The puzzle's tags (`key`, `score`, `uncertain`, `source` = `analysis` / `correction`, `analysisVersion`, `taxonomyVersion`, `labelKey` = the registry's translation key or null, `updatedAt`) and its corrections |
| `PUT` | `/internal-api/puzzles/{puzzleId}/tag-corrections/{tagKey}` | Body `{"verdict": "add" \| "remove", "note": "…"}` (note optional, ≤ 500 characters) - replaces an earlier correction of the key; credited to `INTERNAL_API_REVIEWER_PLAYER_ID` (empty = `400`). Answers like the `GET` |
| `DELETE` | `/internal-api/puzzles/{puzzleId}/tag-corrections/{tagKey}` | The analysis decides the key again. Idempotent. Answers like the `GET` |

- `add` = the puzzle has the tag whatever the analysis says - on a key the analysis assigned it is a confirmation
  (`source: correction`, the analysis' score kept); `remove` = it does not, whatever the next analysis says.
- A write rewrites that puzzle's tags at once (`RefreshPuzzleTags` for the puzzle, its own transaction after the
  correction's); the daily `myspeedpuzzling:refresh-puzzle-tags` notices corrections too.
- `tagKey` = `<facet>.<key>` of the taxonomy (`trait.dark`, `theme.pets.cats`, lower case, digits, underscores, at
  most 100 characters). A key of no known facet is a `422`; a key the app's registry has no label for yet is fine.
- `404` for an unknown puzzle or one whose picture is hidden now (`hide_until` / `hide_image_until` ahead) - nothing is
  stored for it.

```bash
curl -s -X PUT -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"verdict": "remove", "note": "A painting, not a photo"}' \
  https://myspeedpuzzling.com/internal-api/puzzles/<puzzleId>/tag-corrections/style.photo
# → {"puzzleId": "…", "taxonomyVersion": "1.0.0",
#    "tags": [{"key": "trait.dark", "score": 0.8, "uncertain": false, "source": "analysis", "analysisVersion": "1.0.0+rules@tax1.0.0",
#              "taxonomyVersion": "1.0.0", "labelKey": "puzzle_tags.trait.dark", "updatedAt": "…"}],
#    "corrections": [{"key": "style.photo", "verdict": "remove", "note": "A painting, not a photo", "decidedById": "…", …}]}
```

### Puzzle difficulty labels and estimates

The image pipeline's `difficulty_prior` step (on Jan's Mac, [`insights/implementation-plan.md`](./insights/implementation-plan.md)
§5.3) trains a ridge model nightly: picture embeddings + pieces → the puzzle's measured difficulty. It reads its
training labels here and pushes back one **estimate** per puzzle plus a **model record** of the run. Stored, not
shown: the app predicts every first try with them side by side with the statistical model (v3) - `image` (the
estimate alone) and `blend` (shrunk toward it), live from the current estimate, reconstructed from out-of-fold ones only
- and measures those predictions for the gates (§5.4, [`insights/image-estimate-gates.md`](./insights/image-estimate-gates.md)).
No reviewer needed.

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/internal-api/puzzle-difficulty-labels` | Training labels, a page at a time (aggregates only) |
| `PUT` | `/internal-api/puzzle-difficulty-estimates` | Store up to 500 estimates → `200` with an outcome per item |
| `POST` | `/internal-api/puzzle-difficulty-estimates/model` | Record a run of the model with its evaluation → `201` with the record |
| `GET` | `/internal-api/puzzle-difficulty-estimates/model` | The current model record (`?model=` one model name) → `{"current": … \| null}` |
| `GET` | `/internal-api/puzzle-difficulty-estimates/missing` | Puzzles without an estimate of their current picture, with label + analyses (lily's quick estimates) |

- **Labels** `?limit=1..5000 (1000)&after=<puzzleId>`, in puzzle id order (`GetPuzzleDifficultyLabels`, keyset over
  `puzzle_difficulty`'s primary key): every puzzle with **at least one as-of difficulty index** - each index is a
  solver's first attempt ÷ that solver's pace just before it (`player_pace_history`, puzzle-intelligence README "Pace
  history"), so old solves are not judged by today's pace. A row the batch has not yet computed that way
  (`sum_log_indices` NULL) is no label. Each label: `puzzleId`, `logDifficulty`, `labelSource`, `meanLogIndex`,
  `indexCount` (k), `piecesCount`, `manufacturerId`, `addedAt` (for the newer-from-older holdout), `imageFingerprint`
  (the puzzle's current picture - join the embeddings of that picture on it; null = no picture). `nextCursor` = the
  next page's `after`, null on the last page. Unknown parameters or bad values: `400` with `errors`.
  **Aggregates only** - no player id, no time, no single index leaves production. **Secret puzzles**
  (`hide_until` / `hide_image_until` ahead) are never listed: no training row for them.
- **Which number is the label** - `logDifficulty` is ln of the puzzle's as-of difficulty:
  - with ≥ 5 indices, **ln of the stored median index** (`difficulty_score`, `labelSource: "median"`) - what the
    research labelled with (as-of medians, reliability 0.96 at ≥ 10 solves, `prediction-research.md` Q3), the number
    the puzzle's tier comes from (the gates compare tiers), and robust to the one solver who took a break: the batch
    caps an index at 5.0 but a few such solves still pull a mean;
  - with 1-4 indices the batch keeps no median, so **the mean ln index** (`sum_log_indices ÷ k`, `labelSource:
    "mean_log"`) - for 1-2 indices it is the median of the ln indices anyway; the plan trains on k ≥ 3, weighted
    n/(n+10), so these rows weigh little.
  - `meanLogIndex` (sum ÷ k) comes with every label: the shrinkage of stream 5d combines `sum_log_indices` with the
    prior, so the derive step can check how far the two estimators part.
- **Estimates** `PUT` `{"items": [{puzzleId, model, modelVersion, logDifficulty, logP10, logP90, outOfFold,
  trainingSize, imageFingerprint, computedAt?}, …]}` (1-500 items, else `422`) into `puzzle_difficulty_estimate`
  (one row per puzzle - **the current value only**, a newer push replaces it whole). Log space like the label:
  `logDifficulty`, `logP10`, `logP90` (its 80 % interval) numbers within ±5 with `logP10 ≤ logDifficulty ≤ logP90`
  and `logP90 - logP10` at most 1.5 (the rated puzzles' own difficulty spreads 0.44 between p10 and p90 and 0.93
  between p1 and p99 - a wider interval is a bug upstream; it becomes the window of a picture-only prediction);
  `outOfFold` = a labelled puzzle estimated by a model that did not see it (5-fold cross-fitted) - the only kind a
  reconstructed prediction may use; `model` / `modelVersion` ≤ 50 characters; `trainingSize` ≥ 1; `computedAt`
  ISO 8601 (UTC without an offset; absent = the moment of the push). One transaction, under one advisory lock
  (`SerializedByLock`, `RecordPuzzleDifficultyEstimates`); a refused item never fails the others. Answers `counts`
  per outcome and `items` in order: `{index, puzzleId, status, message?, currentFingerprint?, errors?}`, `status`
  `stored`, `stale_fingerprint` (made from another picture - `currentFingerprint` = the picture now, absent when the
  puzzle has none), `hidden` (a secret puzzle or picture - it never gets an estimate), `unknown_puzzle` or `invalid`
  (`errors` by field, unknown fields too). **Idempotent**: the same batch again stores the same values. The same
  puzzle twice in one batch: the later item wins. The audit log gets the counts, never the values.
  **`onlyIfMissing: true`** on an item (optional, since 2026-12): stored only when the puzzle has no estimate of this
  picture yet - one of the same fingerprint is kept whole, outcome **`already_estimated`** (one of an older picture is
  replaced as usual). lily's quick estimates send it; for the image pipeline's scoped token it is forced (below).
  **Optional since `difficulty_prior` 1.2.0** (absent or null = not known; stored in nullable columns, a push without
  them leaves them null - the row is replaced whole; nothing shown reads them yet): `logP25` + `logP75` the
  pipeline's own 50 % interval (both or neither, `logP10 ≤ logP25 ≤ logDifficulty ≤ logP75 ≤ logP90`);
  `pixelsPerPiece` (> 0, ≤ 100,000) the side of one piece in pixels of the original picture, √(artwork width × height ÷
  pieces); `cropTrust` (0-1) the `crop_trust` analyzer's trust in the artwork crop of the same picture;
  `pictureFactors` exactly 16 numbers within ±100 (the SigLIP 2 crop vector on a frozen, whitened PCA basis - unit
  variance over the catalogue) with `pictureFactorsVersion` (≤ 50 characters, the basis version; one without the other
  is invalid). Read back by `GetPuzzleDifficultyEstimates` / `PuzzleDifficultyEstimateResult`; `ImagePriorInput`
  carries the quartiles, pixels per piece and crop trust (its `variance()` still reads the 80 % interval only).
- **Missing** `GET …/missing?limit=1..500 (200)&after=<puzzleId>&analyses=embed_siglip2_full,artwork`
  (`GetPuzzlesMissingDifficultyEstimate`): puzzles with a shown picture and no estimate row of its fingerprint (none,
  or one of an older picture), in id order, secret ones never. Each: `puzzleId`, `imageFingerprint`, `piecesCount`,
  `manufacturerId`, `addedAt`, `label` (the labels' item shape, null without one) and `analyses` (the current picture's
  stored analyses of the analyzers named, the bulk read's item shape - an object, also when empty). `nextCursor` as
  above; unknown parameters / analyzers `400`. Usually a few hundred at most (the nightly derive estimates every
  puzzle with a picture vector), so lily's quick estimates read it every 10 minutes
  ([`insights/image-pipeline.md`](./insights/image-pipeline.md) §7a).
- **The image pipeline's scoped token** `INTERNAL_API_VISION_TOKEN` (+ optional `INTERNAL_API_VISION_NETWORK_CIDR`,
  matched on `REMOTE_ADDR` like the AI token's): valid only on `InternalApiAuthenticator::VISION_ROUTES` (by the routed
  controller and method: the work list, claims + release, the batch analysis store, the bulk analysis read, the labels,
  the model record `GET`, the missing list, the estimate `PUT`) - any other endpoint `401` (an unknown path is a `404` for every token).
  Claims and stores only `VISION_ANALYZERS` (`embed_siglip2_full`; another analyzer = `400` on a claim, that item's
  `invalid` on a store); every estimate it pushes is only-if-missing whatever it sends. lily.srv `apps/msp-vision`.
- **Model record** `POST` `{model, modelVersion, trainingSize, holdoutSpearman, evaluation, createdAt?}` → `201`
  with the record (`id`, …, `receivedAt`); invalid fields `422` with `errors`. Append-only
  (`puzzle_difficulty_estimate_model`): **the current record = the latest received** (`GET`, `?model=<name>` for one
  model name), the older rows are its history. `holdoutSpearman` (-1..1) is the number of the **push guard**: the
  Mac reads the current record first and pushes nothing when its new holdout Spearman (newer puzzles predicted from
  older ones) is more than 0.05 below it (since 1.2.0 next to a paired check on the Mac itself -
  [`insights/image-pipeline.md`](./insights/image-pipeline.md) §7). `evaluation` = the run's other numbers as the pipeline sends them, a JSON
  object ≤ 256 KB stored as it came - recommended shape `overall` `{spearman, mae, tierExact, tierWithinOne,
  window50Hit, window80Hit, count}`, `groups` `[{sizeGroup, imageKind, …the same numbers}]`, `holdouts`
  `{brands, newerFromOlder}`. Push order: record the model, then its estimates. It is not the **gate record** - that
  one measures the app's own stored predictions (`myspeedpuzzling:evaluate-image-estimates`, stream 5d).
- **Reading them in the app**: `GetPuzzleDifficultyEstimates::forPuzzles($puzzleIds)` - one statement, keyed by puzzle;
  only an estimate of the picture the puzzle has now, never one of a secret puzzle or picture (whatever is stored).
- **Merges** delete the merged puzzle's estimate with it (FK cascade); the survivor keeps its own.

```bash
# Every label, 5000 at a time
curl -s -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  "https://myspeedpuzzling.com/internal-api/puzzle-difficulty-labels?limit=5000&after=<nextCursor>"
# → {"labels": [{"puzzleId": "018d…", "logDifficulty": 0.182322, "labelSource": "median", "meanLogIndex": 0.17311,
#     "indexCount": 14, "piecesCount": 500, "manufacturerId": "018d…", "addedAt": "2025-03-02T10:11:12+00:00",
#     "imageFingerprint": "3f2a9c0d4b1e7a65"}], "nextCursor": "018d…"}

# The push guard's baseline
curl -s -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  "https://myspeedpuzzling.com/internal-api/puzzle-difficulty-estimates/model?model=ridge-siglip2-dinov2"
# → {"current": {"id": "019a…", "model": "ridge-siglip2-dinov2", "modelVersion": "1.0.0", "holdoutSpearman": 0.74, …}}

# Record tonight's run, then its estimates
curl -s -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"model": "ridge-siglip2-dinov2", "modelVersion": "1.1.0", "trainingSize": 5120, "holdoutSpearman": 0.75,
       "evaluation": {"overall": {"spearman": 0.73, "mae": 0.11, "tierExact": 0.58, "tierWithinOne": 0.9},
                      "groups": [{"sizeGroup": "500", "imageKind": "flat", "spearman": 0.76, "count": 310}]}}' \
  https://myspeedpuzzling.com/internal-api/puzzle-difficulty-estimates/model
curl -s -X PUT -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"items": [{"puzzleId": "<puzzleId>", "model": "ridge-siglip2-dinov2", "modelVersion": "1.2.0",
                  "logDifficulty": 0.12, "logP10": -0.15, "logP90": 0.4, "outOfFold": true, "trainingSize": 5120,
                  "imageFingerprint": "3f2a9c0d4b1e7a65", "computedAt": "2026-10-19T03:00:00Z",
                  "logP25": 0.02, "logP75": 0.24, "pixelsPerPiece": 41.4, "cropTrust": null,
                  "pictureFactors": [0.31, -1.2, 0.05, 0.8, -0.4, 1.1, 0.0, -0.3, 0.6, 0.2, -0.9, 0.4, 0.1, -0.2, 0.7, -0.5],
                  "pictureFactorsVersion": "1.0.0"}]}' \
  https://myspeedpuzzling.com/internal-api/puzzle-difficulty-estimates
# → {"counts": {"stored": 1, "stale_fingerprint": 0, "hidden": 0, "unknown_puzzle": 0, "invalid": 0},
#    "items": [{"index": 0, "puzzleId": "…", "status": "stored"}]}
```

### Vouchers

| Method | Path | Purpose | Body |
|---|---|---|---|
| `POST` | `/internal-api/vouchers` | Create vouchers, by the rules of `/admin/vouchers/new` (`201` with the codes - the only time they are shown) | `type` (`percentage_discount` \| `free_months`, required), `percentage` (1-100) or `months` (1-24), `validUntil` (last day, required), `count` (1-200, default 1), `maxUses` (players per code, default 1, discounts only), `note` |

- `usableInApps` in the answer says in which app a discount of this percentage can be used; the website takes any
  ([in-app-discounts.md](mobile-apps/in-app-discounts.md)).
- Lifetime vouchers are created only with `myspeedpuzzling:vouchers:generate`.
- A code is worth money: never put one into an issue, a commit or a log. The audit log keeps the number, not the codes.

### AI exports

Read-only NDJSON exports for the [myspeedpuzzling/ai](https://github.com/myspeedpuzzling/ai) repository (its D2: MSP data
only through the internal API; D3: nothing derived from players' data in git). Opened by `INTERNAL_API_TOKEN` or the
scoped [AI token](#the-ai-token-internal_api_ai_token).

```
GET /internal-api/ai/exports/{name}     name = solves | shelf | wishes | lends | searches | market | catalogue |
                                        decisions | notifications | pushes | predictions     (anything else: 404)
```

- `200`, `Content-Type: application/x-ndjson`, `Cache-Control: no-store`: one JSON object per line, camelCase keys, ids
  as UUID strings, timestamps ISO-8601 UTC (`2026-12-11T09:30:00Z`, second precision). No paging, no parameters: an
  export is read whole each run. Any query parameter is refused with `400` (rather than ignored), so a later `since`
  can never silently return everything to an old client.
- Streamed (`AiExportController` + `GetAiExportRows`): read from the database in keyset chunks of 5,000 rows (shelf: 500
  players), flushed every 1,000 lines - never the whole export in memory. One "now" per call decides secret puzzles.
- **All or nothing.** A failure after the first byte cannot change the status any more: the stream then ends with the
  line `#export-failed` (not JSON), so a reader that parses every line fails and starts again rather than taking a
  shorter export as complete. A dropped connection also ends it early - the client restarts the export either way.
  A PHP **fatal** (the stream's 900 s time limit - the web's own is 120 s -, memory) skips that line: the stream just
  ends, so a reader should also check that the record count is plausible (e.g. not far below the previous run's).
- Measured on the dev database (2026-12-11, a copy of production): `solves` 701k records ≈ 190 MB of NDJSON in ~6 s
  of database reads, `shelf` 117k / 16 MB, `wishes` 11k, `lends` 8k - PHP memory flat (chunks). The four added
  2026-12-12 read their tables by primary key in the same keyset chunks: `catalogue` ~49k puzzles (≈ 0.5 s a chunk of
  5,000 cold, tags/artists read for the chunk only), `market` ~1.7k listings + ~2.3k sales, `decisions` ~8.8k change
  requests + ~1.8k merge requests + the time-verification log; `notifications` ~1.75M rows in production (the dev copy
  has none, so it was not measured - a plain primary-key range scan, no joins). `predictions` (added 2026-12-12): ~3.3M
  rows on the dev copy then, ~4.7M with the rows of v9-v12, a primary-key range scan of `solving_time_prediction` with nested loops into the
  `puzzle_solving_time` and `puzzle` primary keys (≈ 25-150 ms a chunk of 5,000) - the biggest export.
- **Visibility:** one info line per call on the `ai_export` monolog channel (`AI export {export}: {rows} rows in {ms}
  ms`) - its own stderr handler in production (→ Loki), excluded from `fingers_crossed` and every Sentry handler
  (`SentryMonologHandlersTest`). A failed export is logged on the default channel at error level and reaches Sentry.
  The calls come over a private network, so no access log sees them otherwise.

| Export | One record per | Fields |
|---|---|---|
| `solves` | registered player of a solve | `id` (solving time), `puzzleId`, `playerId`, `solvedAt` (`finished_at`, else `tracked_at`), `solvedAtPrecision` (null = the moment is known; `day` / `month` / `year` = a date known only to that, `solvedAt` on its first moment), `seconds` (null = no time, e.g. relax), `firstAttempt`, `unboxed`, `kind` (`solo` / `pair` / `team`) |
| `shelf` | player and puzzle they own | `playerId`, `puzzleId`, `addedAt` (the earliest of its collection items) |
| `wishes` | wishlist item | `playerId`, `puzzleId`, `addedAt` |
| `lends` | lending hand-over (`lent_puzzle_transfer`) | `id`, `puzzleId`, `fromPlayerId`, `toPlayerId` (null = not a registered player), `at`, `type` (`initial_lend` / `pass` / `return`) |
| `searches` | text typed into a search (`search_query_log`, last 90 days) | `at`, `query` (normalised, trimmed, ≤ 200 characters), `locale`, `surface` (`site_search` / `puzzle_search`), `resultCount` (site search: every group's total; puzzle search: matching puzzles; null = unknown), `signedIn`, `platform` (`web` / `ios` / `android`) |
| `market` | listing (`sell_swap_list_item`) and completed sale/swap (`sold_swapped_item`) | `kind` (`listing` / `sale`), `id`, `puzzleId`, `puzzleIds` (null = one puzzle), `sellerId`, `buyerId` (registered players only, else null), `listingType` (`sell` / `swap` / `both` / `free`), `price` (number or null), `currency` (ISO code or null), `condition` (`new` / `like_new` / `normal` / `not_so_good` / `missing_pieces`; a sale's = its listing's, null on sales before 2026-12-12), `listedAt` (a sale's = when its listing was added, null on sales before 2026-12-12), `completedAt` (null for a listing), `status` (`published` / `unpublished` / `reserved` / `completed`) |
| `catalogue` | puzzle (`puzzle` + `tag_puzzle`, `puzzle_artist`, `puzzle_difficulty`) | `id`, `piecesCount`, `brandId` (manufacturer, null = none), `approved`, `addedAt` (null on old rows), `hasEan`, `tagIds` (competition tags), `artistIds` (in order), `difficultyScore`, `difficultyTier`, `difficultyConfidence` (`insufficient` / `low` / `medium` / `high`; all three null = not computed) |
| `decisions` | moderation decision (`suspicious_time_decision` + `suspicious_time_case`, `puzzle_change_request`, `puzzle_merge_request`) | `kind` (`time_verification` / `change_request` / `merge_request`), `id`, `subjectId`, `puzzleId`, `puzzleIds`, `createdAt`, `decidedAt`, `outcome`, `fields`, `source` - see below |
| `notifications` | notification (`notification`) | `id`, `playerId` (recipient), `type` (`NotificationType`, e.g. `SubscribedPlayerAddedTime`), `createdAt` (`notified_at`), `readAt` (null = unread) |
| `predictions` | stored prediction of a result (`solving_time_prediction` + its `puzzle_solving_time`) | `id` (prediction row), `timeId`, `puzzleId`, `playerId` (solo: the tracking player; pair/team: null), `kind` (`solo` / `pair` / `team`), `predictor` (`PredictorKind`), `modelVersion`, `source` (`live` / `reconstructed`), `predictable`, `method` (`personal` / `statistical` / null), `shown`, `rough` / `basis` / `resultsTogether` (group_shown only), `predictedSeconds`, `range50Low`, `range50High`, `range80Low`, `range80High`, `difficultyUsed`, `difficultySource`, `kIndices`, `paceSource`, `priorLog`, `windowBucket`, `imageModel`, `imageModelVersion`, `imageKind`, `computedAt`, `actualSeconds` (the result's `seconds_to_solve`), `solvedAt`, `firstAttempt`, `unboxed` - see below |
| `pushes` | push sent to the apps (`sent_push`) | `id`, `playerId` (recipient), `category` (`PushCategory`: `messages`, `marketplace`, …), `notificationType` (null = a chat message), `notificationId` (the `notifications` record; null for a chat message and a followed player's time), `devices` (phones it went to), `sentAt`, `openedAt` (first open from the push; null = not opened) |

What each export decides:

- **`solves`:** a solo result → its tracking player; a pair/team result → one record per **registered** member of its
  `puzzling_team` (the same `id` once per member, so `(id, playerId)` is the key). Guests and a tracker-less imported
  result's anonymous slots never appear. **Suspicious** times and **unfinished** competition results
  (`CountsAsSolve` - pieces placed, no time) are left out entirely. Competition results are included like any other;
  a relay team's result of one puzzle (`IsRelayResult` - only the relay's total is known) has `seconds: null` and reads
  like an untimed team solve.
- **`shelf`:** a puzzle in several of a player's collections is one record. Whether the player solved it is **not**
  exported - derive it from `solves` (one rule for "solved"). `copies` is not exported.
- **`lends`:** the full history (the transfers stay after a lending ended). A side typed by hand (a borrower without an
  account) is `null`; a hand-over with neither side a player, or without a known puzzle, is left out. The owner is not
  exported (the first `initial_lend`'s `fromPlayerId` is the lender).
- **`searches`:** [search-query-log.md](./search-query-log.md) - decision D10 of the ai repository (AI-12 / P4). No id
  of any kind (the row id stays inside as the keyset cursor), no player, session, IP or user agent: the log never
  stores them.
- **`market`:** one stream, `kind` tells the two apart; every record carries every key (null where it does not apply).
  A listing is deleted when it is sold or withdrawn, and the sale gets its own id with no link back - so `listing`
  records are what is offered **now**, and there is no history of withdrawn listings. Since 2026-12-12 (AI-92) a sale
  keeps its listing's `listedAt` and `condition` (time on the market = `completedAt - listedAt`; null on older sales -
  nothing to backfill). A sale's `price` is the listing's price at the moment of the sale: there is no separate final
  price, so there is no `askingPrice` field ([13-sold-and-listing-photos.md](./marketplace/13-sold-and-listing-photos.md)). A listing's `buyerId` = the
  player it is reserved for (while that player exists). A side typed by hand or anonymised by account deletion is
  `null` (its name never leaves); a sale with neither side a player is left out. `currency` is the seller's ISO
  currency setting **now** (not when listed or sold); a custom currency (the seller's own text) is `null`. Never the
  listing's comment, its photos or the seller's shipping/contact settings. **`puzzleIds`** (added 2026-12-30): a whole box offered or sold
  as one - all its puzzles, `puzzleId` is the first of them and the price is for all; never the box's name. There is no "lend" listing type - lending is
  the `lends` export.
- **`catalogue`:** every puzzle but the secret ones, unapproved included. `tagIds` = `tag_puzzle` (the competition tags;
  a tag of an event that is not public is left out like everywhere - `GetTags::sqlMayBeNamed()`); the picture tags
  (`puzzle_tag`, derived by the image pipeline, not shown publicly) are **not** exported. `hasEan` instead of the
  EANs (a puzzle can carry several, stored as one list). Never a name, a code, a picture or who added it.
- **`decisions`:** labels only - never who decided, a note, a rejection reason or a proposed value. Records come by
  kind (all `time_verification`, then `change_request`, then `merge_request`), each in id order.
  - `time_verification`: every entry of the suspicious-time decision log. `id` = the log entry, `subjectId` = the
    result (null for a decision about a puzzle: `slow_threshold_set` / `slow_threshold_removed` / `pieces_confirmed`),
    `createdAt` = when its case was raised (null = no case), `outcome` = `SuspiciousTimeDecisionKind` (`marked`,
    `trusted`, `unmarked`, …), `source` = how the case was raised (`detector` / `manual` / `moderator`). Note: this
    carries result ids of suspicious times, which `solves` leaves out - the label of what was judged.
  - `change_request`: decided requests only (pending = no decision yet). `subjectId` = `id` = the request,
    `createdAt` = submitted, `decidedAt` = reviewed (or closed as outdated), `outcome` = `approved` / `rejected` /
    `outdated`, `fields` = the names of the fields it really changed (`PuzzleProposalChanges::changedFields()`, the
    `PuzzleProposalField` values: `name`, `piecesCount`, `ean`, `image`, `artists`, …), `source` = who filed it
    (`player` / `internal_api` / `image_pipeline`, null on old rows).
  - `merge_request`: decided requests only. `puzzleId` = the survivor of an approved merge, else the puzzle it was
    reported from (null = deleted since), `puzzleIds` = every puzzle reported as one (many merged away since),
    `decidedAt` = reviewed, or reverted for `outcome: reverted` (else `approved` / `rejected` / `outdated`).
  - A decision touching a secret puzzle (its puzzle; a merge's source, survivor or any reported puzzle) is left out.
- **`notifications`:** the plain table by primary key, no target or actor ids. **History is partial:** read
  `SubscribedPlayerAddedTime` notifications older than 90 days are deleted daily (`prune-read-notifications`).
- **`pushes`:** ([push-notifications.md](./mobile-apps/push-notifications.md) "Opens", AI-93) one record per push that
  passed the settings and the burst limit (one per push, not per phone); a push APNs / FCM refused later still has one.
  `openedAt` = the first time the player opened the push's page from it (the `?pushed=` marker); null = not opened.
  History starts 2026-12-12 (the table's start); no text, path or device.
- **`predictions`:** ([07-prediction-v9.md](./insights/ai-opportunities/07-prediction-v9.md) O1, the residual lab) one
  record per `solving_time_prediction` row ([prediction-history.md](./puzzle-intelligence/prediction-history.md) "Side
  by side") - every predictor and model version stored, live and reconstructed, solo and pair/team (`group`,
  `group_baseline`, `group_shown`), in id order, with its result's outcome. The result's rules are `solves`':
  **suspicious** and **unfinished** results and secret puzzles are left out with every prediction of them. Columns as
  stored (`range50_low` → `range50Low`, `computed_at` → `computedAt`, …); `actualSeconds` = the result's
  `seconds_to_solve`, `solvedAt` = `finished_at`, else `tracked_at`. A pair/team record has `playerId: null` - join
  its line-up from `solves` by `timeId`.
  - `shown: true` = the numbers the result page showed (or its matching "not predictable"): every `group_shown` row
    (read as stored until the daily sweep removes a stale one); a solo row only when it is the
    predictor and version of the result's **frozen** shown prediction (`puzzle_solving_time.prediction_model_version`:
    a candidate version 7-12 = `candidate`, else `statistical`) **and** says the same (`predictable`, centre). So a
    prior-only prediction (`kIndices: 0` or an image difficulty, stored on the side row but shown as "not
    predictable") is `shown: false`, and so is a reconstructed side row recomputed after the shown columns froze.
  - **Several rows per time are normal, and more come with every model built side by side**: a solo time has a `candidate` row per
    version (4-7, a repeat also 8-11, 12 for both kinds once v12 is fitted: ~470k more rows, about a tenth, and a repeat 13 once v13 is). Always pick
    by `predictor` **and** `modelVersion` (or `shown`), never "the latest candidate row". The ai repository does: `residual-lab`
    keeps its listed versions only, `scoreboard` scores every version apart (v12 turns up as a line of its own). Nothing is
    filtered here: the side-by-side rows are what the scoreboard compares.
  - Not stored per side row, so not exported: an attempt number or gap (the time's shown personal prediction keeps
    `predicted_attempt_number` / `prediction_last_time_seconds` on `puzzle_solving_time` - left out for now, derive
    them from `solves`), a prior-only flag (read
    `kIndices` / `difficultySource`), when a live prediction was shown (`computedAt` = when the row was written). The
    row's `fingerprint` (what a `group_shown` row was made for) stays inside.
  - Shown predictions older than the side rows (model versions 1-2, ~16k on the dev copy) have no row and are not in
    this export.

**Privacy (all exports, guarded by `AiExportsInternalApiTest`, a canary on the exact field set):**

- Never exported: e-mails, names (players', guests', the hand-typed lending names), free text (comments, lending
  notes, chat, listing descriptions, rejection reasons, moderators' notes, proposed values), custom field values,
  photos or storage paths, shipping details, the year of birth, who reviewed or decided anything - every value is an
  id, a UTC timestamp, a number, a flag, one of the codes above, a three-letter currency code or a list of ids /
  field names. **The one deliberate exception:** `searches.query`, the text typed into a search box - tied to no
  player (it can still be anything a person typed, a name included).
- **Secret puzzles** (`hide_until` or `hide_image_until` still ahead) are in no export, with every row about them.
- **Deleted accounts** never appear: `DeletePlayerHandler` removes their rows and turns them into guests in pairs/teams.
- Unapproved puzzles (`puzzle.approved = false`, added by a player and not yet reviewed) are included - their id, and
  in `catalogue` their numbers and ids (pieces, brand, artists, tags; `approved: false`), never their name.

**Decided by Jan (2026-12-11):**

1. **Private players** (`player.is_private`) are **included** in training. MSP shows their data only to the people
   they chose; the exports carry ids only and the models' results come back into MSP, where every page applies
   `PrivateProfileAccess` as before.
2. **Blocklists** (`user_block`) are **not applied** in exports (an export has no viewer). A model's suggestion shown to
   a player must still filter `HiddenPlayers` in MSP when it names another player (swap matches).
3. **Unapproved puzzles** are **included** - real puzzles people own and solve, only not yet reviewed.

### Competitions and events

Create and edit competitions (events), their rounds and puzzles without the admin UI - e.g. set an event's links, move
its dates, enter a past championship with its rounds, or add the puzzle a round used. Every write goes through the
same messages and handlers as the web forms (`AddCompetition`, `EditCompetition`, `ApproveCompetition`,
`AddCompetitionRound`, `EditCompetitionRound`, `DeleteCompetitionRound`), the whole-list writes no form has get
their own messages (`SetCompetitionRoundPuzzles`, `SetCompetitionPuzzles`, `AddApprovedPuzzle`), and fields are validated by the web forms' own rules (`CompetitionFormData`,
`CompetitionRoundFormData`). Domain rules: [competitions-management/](./competitions-management/README.md).

| Method | Path | Purpose | Answer |
|---|---|---|---|
| `GET` | `/internal-api/competitions?q=&status=&limit=&offset=` | List / search every competition, unapproved ones too | `200` list |
| `GET` | `/internal-api/competitions/{idOrSlug}` | One competition: every field, approval state, maintainers, rounds with puzzles, its own puzzles | `200` competition |
| `POST` | `/internal-api/competitions` | Create a standalone competition (`"approve": true` approves it at once) | `201` competition |
| `PATCH` | `/internal-api/competitions/{competitionId}` | Change only the fields sent | `200` competition |
| `DELETE` | `/internal-api/competitions/{competitionId}` | Delete an event or edition nobody has a result in (with its rounds, teams, participants) - `409` otherwise | `204` |
| `POST` | `/internal-api/competitions/{competitionId}/duplicate` | Copy an event or edition as a draft (`{"name"?, "dateFrom"?, "dateTo"?, "location"?}`) - see below | `201` competition |
| `POST` | `/internal-api/competitions/{competitionId}/approve` | Approve a pending competition | `204` |
| `PUT` | `/internal-api/competitions/{competitionId}/puzzles` | Set the competition's own ("Competition puzzles") puzzles | `200` competition |
| `POST` | `/internal-api/competitions/{competitionId}/rounds` | Add a round (optionally with its `puzzleIds`) | `201` round |
| `PATCH` | `/internal-api/rounds/{roundId}` | Change only the round fields sent (`dayKnown`: false = played on one of the 7 days from `startsAt`, with `startsAt` only) | `200` round (`dayKnown`) |
| `DELETE` | `/internal-api/rounds/{roundId}` | Delete a round nobody has a result in | `204` |
| `PUT` | `/internal-api/rounds/{roundId}/puzzles` | Set the round's puzzles | `200` round |
| `POST` | `/internal-api/rounds/{roundId}/move` | Move the round to another event or edition - see [Organizations, series and drafts](#organizations-series-and-drafts) | `200` round |
| `GET` | `/internal-api/puzzles?q=&ean=&brand=&limit=&offset=` | Find puzzles (name, EAN, brand code; by brand) | `200` list |
| `POST` | `/internal-api/puzzles` | Create an approved puzzle without a photo | `201` puzzle |

**Duplicating** (`POST …/competitions/{competitionId}/duplicate`, `DuplicateCompetition` - the organisers' "Duplicate",
[competitions-management/README.md](./competitions-management/README.md#duplicating-an-event)): a new **draft** added by
the reviewer player, same name, a fresh slug, the details, settings, rounds and page content - never participants,
entries, teams, results, results links, referees, round puzzles, the event's own puzzles, tables or online timing
(each round keeps its settings - whole-round Unboxed and table names included; puzzle labels and per-puzzle Unboxed go
with the round puzzles, so set them again with `…/arrangement` / `…/unboxed` once the copy has its puzzles). An
edition's copy is a new edition of the same series. The optional body overrides `name`, `dateFrom`, `dateTo` and
`location` (validated like a `PATCH`; `location` of an online event is a `400`); **a new `dateFrom` moves `dateTo`
(unless sent), every round's start and the registration window by the same number of days**. Under an approved
organization a one-time event's copy is approved at once (the reviewer player is an admin), else it waits for approval;
publish it with `POST …/competitions/{id}/publish` or `PATCH {"draft": false}`.

```bash
# Next week's league night at the same venue - its rounds move with it
curl -X POST -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"dateFrom": "2026-11-05"}' https://myspeedpuzzling.com/internal-api/competitions/<id>/duplicate
```

Creating a competition, duplicating one, approving it and creating a puzzle need `INTERNAL_API_REVIEWER_PLAYER_ID` (the player added as
the competition's creator / the puzzle's adder, credited with the approval), and so do a `PATCH` changing
`organizationId` and moving a round (the acting player); the other endpoints do not - a `PATCH` of only `draft`
neither.

**Slugs - published URLs depend on them.** This API **keeps the slug when the name changes**, like the web forms
(their "URL" field is the web counterpart of an explicit `slug`). Only an explicit `slug` changes it: lower-case words joined by hyphens
(`^[a-z0-9]+(?:-[a-z0-9]+)*$`), free (`409` when another competition holds it - for an edition, another edition of
the same series or a standalone event, whose `/en/events/{slug}` must keep reaching it). **A slug change breaks every old URL of the event** (`/en/events/{old-slug}`, its round results
pages, links shared or indexed): there is no redirect from the old slug, so change it only when the old one is wrong.
A slug cannot be cleared (`null` / `""` is a `400`). `POST` generates the slug from the name unless `slug` is sent.
Round slugs are generated once from the name and never change.

**Fields.** The bodies use the field names of the answers (camelCase). A `PATCH` changes only the fields it holds;
`null` or `""` clears a field - except `slug` (a `400`) and `maintainerIds` (`null` keeps the list, `[]` empties it).
A field the endpoint does not know is a `400` - a typo would otherwise change nothing silently - and so is a body that
is no JSON object (`{"error": "The body must be a JSON object."}`). Every invalid field is listed at once in
`errors`, e.g. an invalid id in a list names it (`"puzzleIds": "must contain only ids - \"abc\" is not one."`).

| Competition field | Notes |
|---|---|
| `name` | Required on create |
| `shortcut`, `description` | |
| `location`, `locationCountryCode` | ISO 3166-1 alpha-2, any letter case (`"cz"`) |
| `dateFrom`, `dateTo` | ISO 8601 days (`"2026-11-14"`; a date-time counts by its day). An in-person standalone event needs location and both dates (like the form; an edition of a series needs neither - its series holds the place); `dateTo` not before `dateFrom`, at most 92 days later - plus the days between its first and last round, so an event of a whole season (a league's) or a copy of one fits, a wrong year does not |
| `link` (website), `registrationLink`, `resultsLink` | URLs |
| `isOnline` | `false` by default. **An online event has no place**, like in the web form: `true` clears `location` (sent or stored - a `PATCH` of just `{"isOnline": true}` clears it too); `locationCountryCode` stays. **Its dates stay** - optional for an online event (leave them out / `null` for an ongoing one), never cleared by `isOnline` |
| `slug` | See above |
| `maintainerIds` | Player ids who may manage the event - a list replaces the whole list, `[]` removes everyone, left out or `null` keeps it |
| `approve` | Create only: `true` approves right away (no "approved" e-mail - the reviewer player is the creator, `ApproveCompetition::$notifyCreator = false`). Not needed under an approved organization - it is approved at once there |
| `eligibility` | "Who can enter" (≤ 120 characters, `"18+"`, `"Members of the club"`) - an edition without its own shows its series' |
| `eventTypes` | What kind of event, optional - a list of `competition`, `marathon`, `workshop`, `casual_puzzling`, `puzzle_swap` (answered each once, in this order); `[]` = not set, an edition's equal to its series' is stored as not set and follows the series ([event-types.md](./events-page/event-types.md)) |
| `organizationId` | A one-time event's organization: on create it is created under it (approved at once when the organization is approved - the reviewer player is an admin, `OrganizationApprovalPolicy`), on `PATCH` it moves into it or out of it (`null`, `AssignEventToOrganization`). An edition refuses one (`409` - it is its series'). An unknown id is a `400`; `403` when the reviewer player is neither an admin nor on the organization's team |
| `draft` | Create: `true` creates a draft (only its team sees it). `PATCH`: `false` publishes, `true` takes it back to draft - `409` while somebody joined it or official results / solving times are linked to it (checked before anything of the `PATCH` is written) |

Not settable here: the logo (upload it in the UI), rejection. An edition moves to another series with
`POST …/competitions/{id}/move`, an edition is created with `POST /internal-api/series/{seriesId}/editions` (see
[Organizations, series and drafts](#organizations-series-and-drafts)); `isRecurring` + `series` in the answer tell an
edition.

**A `PATCH` validates only when it holds competition fields** (any field besides `organizationId` and `draft`, even one
sent with its stored value) - and then the whole record as it would be stored: a record saved before a rule existed (a
span longer than that, say, or an edition created through `POST …/series/{seriesId}/editions`, which does not check the
span) must be fixed in the same `PATCH` that changes any of its fields. A `PATCH` of only `organizationId` and / or
`draft` validates nothing else. Everything a `PATCH` checks - the fields, the right to the target organization, whether
it may go back to draft - is checked before anything of it is written.

| Round field | Notes |
|---|---|
| `name` | Required on create |
| `category` | `solo` (default), `duo`, `team` |
| `startsAt` | Required on create. ISO 8601 date-time, **stored and answered in UTC** like the round form stores it: with an offset (`"2026-11-14T10:00:00+01:00"`, `"…Z"`) it is that moment; without one (`"2026-11-14T10:00"`) a wall-clock time in the round's zone (the `timezone` sent along, else the round's own) - a `400` when a daylight-saving change skips or repeats that time there (send it with an offset). Left out of a `PATCH`, the start stays exactly as stored |
| `timezone` | The round's own IANA zone (`"America/Chicago"`) - its times are typed and shown in it, on the organiser's form and the event pages, and the answer carries it. A new round gets the zone of the event's other rounds, else of its country (`CountryCode::defaultTimezone()`, the series' country for an edition), else `Europe/Prague` - like the form. Only together with `startsAt` (a `400` alone: it would leave open whether the round keeps its moment or its wall-clock time); `null` is a `400` too |
| `minutesLimit` | Required on create: whole minutes ≥ 1, or an explicit `null` = a round without a time limit (a past event backfilled - shown nowhere, like the wizard's backfilled rounds; an unfinished result is recorded by its `piecesPlaced` and ranked after the finished times). A `PATCH` takes minutes only (`EditCompetitionRound` needs a limit) - `null` there is a `400`; left out, the round keeps what it has, no limit included |
| `revealDelayMinutes` | When the round's secret puzzles with an automatic reveal come out: whole minutes after `startsAt`, from `0` (when the round starts) to `240` (the longest round on record - anything later is an own reveal time, set in the UI); `10` when left out on create. Anything else (`-1`, `241`, `2.5`, `"10"`, `null`) is a `400`. Left out of a `PATCH`, the round keeps its delay. Moving the automatic reveal earlier needs `"confirmReveal": true` (see below) |
| `stopwatchRevealDelayMinutes` | When the round's secret puzzles revealed **at the stopwatch start** (`revealMode` `stopwatch`) come out: whole minutes after a start with "Reveal" ticked, from `0` (right at the start - the default, as before) to `240`. Anything else (`-1`, `241`, `2.5`, `"10"`, `null`) is a `400`. Left out of a `PATCH`, the round keeps it. Needs no `confirmReveal`: nothing written moves - it counts from the next stopwatch start (a stop, pause or reset before the moment takes that reveal back) |
| `teamSize` | Team rounds: how many people a team is expected to have, `2` to `20` - a hint for the participants sheet, never a limit. Ignored for `solo` and `duo` rounds (a pair always has 2) - a round changed to one of them loses it. `null` takes it away; left out of a `PATCH`, the round keeps it. Anything else for a team round is a `400` |
| `badgeBackgroundColor` | The round's badge colour, `"#rrggbb"` or `"#rgb"` (anything else is a `400`); `null` or left out on create = a distinct colour picked automatically by the round's place in the schedule (`"#fe696a"`, the old form default, counts as none) - `RoundBadgeColor` |
| `badgeTextColor` | Stored and answered, but never shown: every page picks black or white for contrast with the badge colour. The round form no longer asks for it |
| `resultsLink` | The organiser's results page of this round |
| `puzzleIds` | Create only: attach these puzzles right away |

**Round puzzles and the round invariant.** `PUT …/rounds/{roundId}/puzzles` makes the round's puzzles exactly
`puzzleIds` (`[]` removes all): a puzzle no longer listed is removed, a new one attached, the others keep their secret
reveal (new ones are not hidden - a secret puzzle and its reveal are set on the round's page in the UI). A hidden
puzzle - a competition's secret one, or a placeholder hidden by hand - is never attached unhidden: the event page
would show it (`409`, nothing changes; on create, no round is created). The same `409` for a puzzle that another
round of the event, of its series or of its league still keeps secret, also when only on its own event's pages: `error`
names that round and its reveal ("Reveal it there first, or wait until then."); a puzzle the round has already is never
asked about. **Several rounds of one category may share a puzzle** (a team challenge and an open round on one puzzle - since 2026-11,
[shared-puzzles-and-divisions.md](./competitions-management/shared-puzzles-and-divisions.md)): a solving time's round
then follows from each player's entry in those rounds ([round-results.md](./competitions-management/round-results.md)),
and every round puzzle of an answer carries `sharedWithRounds` - the names of the other rounds of the competition in
its category with the same puzzle, by start (`[]` when none; additive). Earlier such a list or category change was a
`409`. `SetCompetitionRoundPuzzles` is one transaction. Creating a round with `puzzleIds` checks them before the round is created, and creates the round and attaches them in one transaction (`AddCompetitionRoundWithPuzzles`): a puzzle that changes in the very same moment still refuses the list (`409`, or `404` for one deleted meanwhile) - and then no round is created either. Moving a round into an event that has one of its puzzles in a round of its category already stays refused (`409`). Unknown puzzle ids are a
`404` listing them. Solving times follow automatically: every attach/removal reconciles the competition's round results
(`CompetitionRoundsChanged` → `RoundResultsReconciler`), so `resultsCount` is current in the answer.

**Deleting a round** is refused (`409`) while any solving time belongs to it or the organiser recorded an official
result in it (`resultsCount` > 0 counts both, docs/features/competitions-management/official-results.md); the
organiser's own delete button in the UI deletes it after a confirmation listing the official results. A round `PATCH`
changing the category of a round with official results is refused (`409`).

**Secret puzzles are never revealed by accident.** A round puzzle may keep its puzzle secret until its reveal:
- `hideUntilRoundStarts` marks it secret.
- `revealMode` is `automatic` (the round's `revealDelayMinutes` after it starts, 10 unless set otherwise; it follows the round's start and delay), `scheduled`, `manual` or `stopwatch` (revealed when the round's stopwatch starts with "Reveal" ticked - `revealsAt` is `null` until such a start, then that start's moment + the round's `stopwatchRevealDelayMinutes`; it never follows the round's start, so a round `PATCH` never lists it). The API never sets the mode nor starts a stopwatch - read-only output.
- `revealsAt` is the reveal moment, in UTC.
- `hidesEverywhere` means it is hidden on the whole site, not only on the event pages.

**Round format (competition toolkit A2).** A round answers `puzzleFormat` (`total` = one result for the round,
the default; `pick` = each entrant solves `puzzlesToSolve` of the round's puzzles, `puzzlesToSolve` = their count means
"solve all") and every round puzzle its `position` (1..N in the organiser's order: the arranged ones, then the others in
the order they were added), `label` (the organiser's own, `null` = none) and `effectiveLabel` (the label, else the letter
of the position - what judges see before the reveal), and `unboxed` (round and puzzle). They are set by the round
`PATCH` (`puzzleFormat`, `puzzlesToSolve`), `PUT …/arrangement` and `PUT …/unboxed` - see
[Round format, labels, Unboxed and table names](#round-format-labels-unboxed-and-table-names). `PUT …/puzzles` that
would leave a `pick` round fewer puzzles than `puzzlesToSolve` is refused (`409`).

See the [competitions docs](./competitions-management/README.md), "Hide Until Round Starts".

A change that would reveal such a puzzle **earlier than planned** is refused with a `409` that lists the puzzles, and
nothing changes:
- **Deleting the round or removing the puzzle** (`PUT …/puzzles`) while another round has revealed it already. The
  puzzle comes out right away.
- **A round `PATCH` that moves the round's automatic reveal** (`startsAt` + `revealDelayMinutes`) **earlier.** That is
  an earlier start, a shorter delay, or both; the net moment decides (a start 15 minutes earlier with 15 minutes more
  delay asks nothing). This also applies when the new moment is still in the future, since 2026-10; before that, only
  a start that moved the reveal into the past asked.
  - Only rows that are still secret and have an automatic reveal are listed. Own reveal times and manual reveals
    never follow the round.
  - A later moment needs no yes. It keeps the puzzles hidden longer on the whole site too (`hiddenUntil` /
    `imageHiddenUntil` follow).

Each item of `revealedPuzzles` has:
- `puzzleId`, `name`.
- **When:** `rightAway` (`true` = the moment the request is applied) and `revealsAt` (the new moment in UTC, `null`
  when right away).
- **From when:** `previousRevealsAt` - the moment it moves from (UTC): for a round `PATCH`, the round's automatic
  reveal as it is now. `null` for a removal or a deleted round (the puzzle leaves the round). The organiser's form binds
  its yes to it too, so a round whose reveal moved meanwhile is asked again.
- **How far:** `scope` is one of:
  - `everywhere`: everything the round hid comes out on the whole site.
  - `name_everywhere`: its name comes out on the whole site; its picture stays hidden, on this event too, until
    `stillHiddenElsewhereUntil`.
  - `event`: another round keeps it hidden, on this event too, until `stillHiddenElsewhereUntil` - or, when that is
    `null`, it comes out on this event only: it was public elsewhere all along (a public catalogue puzzle the round
    keeps secret on its event pages only).
- `revealedEverywhere` (`true` when `scope` is `everywhere`) and `stillHiddenElsewhereUntil`. Both existed before
  `scope` and stay. `stillHiddenElsewhereUntil` = `9999-12-31T00:00:00+00:00` means until a manual reveal: another
  round waits for its organiser's "Reveal now".

To go ahead, send the same request again with `"confirmReveal": true` (in the `DELETE` body too). The organiser's form
asks the same question. The check runs in the handler after its locks (`refuseToReveal`), so a list that changed in
the meantime is decided on as it is at that point - `confirmReveal` is a blanket yes, not bound to the list the 409
showed: one that grew before the resend is applied unseen. Changing a reveal, revealing now and making a round keep its puzzle
secret on the whole site stay in the UI.

**The competition's own puzzles** ("Competition puzzles" on the standalone event page) are the puzzles of the
competition's **tag**. `PUT …/competitions/{competitionId}/puzzles` makes them exactly `puzzleIds`; a competition
without a tag gets a new one. Tag names show as badges on the puzzles, so the new tag is named like the competition's
badge - its shortcut, else its name - but never like a tag that exists already (any letter case): a taken shortcut
gives way to the name, a taken name to `"<name> (2)"`, `(3)`, …. An existing tag is never reused, even an unused one
of the same name: its puzzles may be a hand-made list somebody filters by, and two competitions would end up sharing
it. When other competitions or series carry the competition's tag the request is refused (`409`, nothing changes):
changing it would change their puzzles too. An edition gets a tag of its own; its series' tag is never touched.

**Puzzles.** `GET /internal-api/puzzles` is the site's own search (`SearchPuzzle`): every name in every language, EANs
with or without leading zeros, brand codes; approved or not; best match first. `q` and `ean` are the same search -
send one. `brand` is a brand id or a brand's exact name (any letter case; an unknown name finds nothing). Secret
competition puzzles (`hide_until` in the future) are not found, as on the site. Each puzzle: `puzzleId`, `name`,
`alternativeNames`, `piecesCount`, `manufacturerId`, `manufacturerName`, `ean`, `identificationNumber` (brand code),
`approved`, `solvedTimes`.

`POST /internal-api/puzzles` adds a puzzle **approved and without a photo** (`AddApprovedPuzzle` - besides
a competition round's new puzzle the only way to add one without a box photo; players always add through `AddPuzzle`
and moderators on the "Add puzzle" page, which shares the message - both need the photo). Body: `name` (required), `piecesCount` (required, 10-99999), the brand as `manufacturerId` **or**
`brand` (a name: an existing brand of that name - any letter case, the add form's `ManufacturerResolver` - else a new,
unapproved brand; the answer's `brandCreated` says which; approve a new one with
`POST /internal-api/manufacturers/{id}/approve`), optional `ean` / `identificationNumber` (one code, a comma-separated
string or a list; EANs must be valid barcodes), `nameLanguage`, `alternativeNames` (as for change requests). An EAN
another puzzle already carries is a `409` naming that puzzle - usually it is the same puzzle - unless
`"allowDuplicateEan": true`. Optional `artists`: the names of who made the picture, in order, at most 5 (each at most
120 characters) - an existing artist whose folded name is the same, else a new artist, public at once (`ArtistResolver`,
docs/features/artists/README.md); the answer's `artists` lists them as `[{id, name}]`. The approval is recorded like any
other: a `puzzle_approved` row in `puzzle_moderation_decision` with `source = internal_api`, shown in the puzzle's
history.

Competition answer (`GET`, and the answer of create / update / set puzzles):

```json
{
  "competitionId": "018d0004-0000-0000-0000-000000000001",
  "name": "WJPC 2024",
  "slug": "wjpc-2024",
  "shortcut": "WJPC24",
  "description": "World Jigsaw Puzzle Championship 2024",
  "location": "Prague",
  "locationCountryCode": "cz",
  "dateFrom": "2024-09-20",
  "dateTo": "2024-09-22",
  "link": "https://wjpc2024.com",
  "registrationLink": "https://wjpc2024.com/register",
  "resultsLink": "https://wjpc2024.com/results",
  "isOnline": false,
  "isRecurring": false,
  "series": null,
  "organizationId": null,
  "organization": null,
  "eligibility": null,
  "eventTypes": [],
  "logo": null,
  "tagId": "018d0001-0000-0000-0000-000000000001",
  "tagName": "WJPC",
  "status": "approved",
  "draft": false,
  "hiddenAsDraft": false,
  "approvedAt": "2024-08-01T10:12:00+00:00",
  "approvedByPlayerId": "018d0000-0000-0000-0000-000000000003",
  "rejectedAt": null,
  "rejectionReason": null,
  "publiclyVisible": true,
  "createdAt": "2024-07-30T08:00:00+00:00",
  "addedByPlayerId": "018d0000-0000-0000-0000-000000000003",
  "addedByPlayerName": "Admin User",
  "roundsCount": 1,
  "resultsCount": 3,
  "resultsWithoutRoundCount": 0,
  "seriesPickResultsCount": 0,
  "participantsCount": 4,
  "maintainers": [{"playerId": "018d0000-0000-0000-0000-000000000001", "name": "John Doe", "code": "player1"}],
  "rounds": [{
    "roundId": "018d0005-0000-0000-0000-000000000001",
    "competitionId": "018d0004-0000-0000-0000-000000000001",
    "slug": "qualification-round",
    "name": "Qualification Round",
    "category": "solo",
    "startsAt": "2024-09-20T08:00:00+00:00",
    "timezone": "Europe/Prague",
    "minutesLimit": 60,
    "revealDelayMinutes": 10,
    "teamSize": null,
    "stopwatchRevealDelayMinutes": 0,
    "badgeBackgroundColor": "#1e88e5",
    "badgeTextColor": "#000000",
    "resultsLink": null,
    "resultsCount": 3,
    "puzzleFormat": "total",
    "puzzlesToSolve": null,
    "puzzles": [{
      "puzzleId": "018d0003-0000-0000-0000-000000000001",
      "name": "Puzzle 1",
      "piecesCount": 500,
      "manufacturerId": "018d0002-0000-0000-0000-000000000001",
      "manufacturerName": "Ravensburger",
      "ean": "4005556123456",
      "identificationNumber": null,
      "approved": true,
      "hiddenUntil": null,
      "imageHiddenUntil": null,
      "roundPuzzleId": "0199a1b2-0000-7000-8000-000000000001",
      "hideUntilRoundStarts": false,
      "hideMode": null,
      "revealMode": "automatic",
      "revealsAt": null,
      "hidesEverywhere": false,
      "position": 1,
      "label": null,
      "effectiveLabel": "A",
      "sharedWithRounds": []
    }]
  }],
  "puzzles": []
}
```

`status` is the approval state - `approved`, `pending` or `rejected` (`IsCompetitionPubliclyVisible::SQL_APPROVED`; an
edition is approved through its series; **an approved draft is `approved`**). `draft` is the competition's own draft
flag, `hiddenAsDraft` = it or its series is a draft, `publiclyVisible` the whole rule (`IsCompetitionPubliclyVisible`,
drafts included). `organizationId` / `organization` is a one-time event's own organization (always `null` for an
edition - `series.organizationId` is its organization); `series` also carries `draft`. `resultsCount` counts the
solving times linked to the competition, `resultsWithoutRoundCount` those of them in none of its rounds (their puzzle is
in no round of their category), `seriesPickResultsCount` those of them that are series picks MySpeedPuzzling matched to
this edition (the player picked the series, not the edition - [high-frequency-series.md](./events-page/high-frequency-series.md);
always `0` for a one-time event; a series pick without an edition is in no competition's counts - the series answer
counts it), `participantsCount` the people who joined (not removed). The list answers
`{"total", "limit", "offset", "competitions": [...]}` with the same fields minus `maintainers`, `rounds` and `puzzles`;
its `status` filter takes `all`, `approved`, `pending` (not approved, not rejected - drafts included), `rejected` and
`draft` (the competition or its series is a draft). `GET …/{idOrSlug}` takes a slug too: a standalone competition's
first, else an edition's - several editions sharing the slug answer `409` with their ids.

Approving (`POST …/approve`) works like the admin approval queue - the competition becomes public and its creator gets
the "approved" e-mail, unless the creator is the reviewer player (`ApproveCompetition::$notifyCreator`, which only the
internal API sets to `false`; the admin approval queue always e-mails the creator). Refused (`409`) for an approved or
rejected competition and for an edition.

#### Competition examples

```sh
API="$APP_URL/internal-api"
AUTH="Authorization: Bearer $INTERNAL_API_TOKEN"

# Find an event, then read everything about it
curl -s "$API/competitions?q=wjpc" -H "$AUTH"
curl -s "$API/competitions/wjpc-2026" -H "$AUTH"

# Set its website / registration / results links (the slug stays)
curl -X PATCH "$API/competitions/019a0000-0000-7000-8000-000000000001" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"link": "https://example.com", "registrationLink": "https://example.com/register", "resultsLink": "https://example.com/results"}'

# Move it: new place and dates
curl -X PATCH "$API/competitions/019a0000-0000-7000-8000-000000000001" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"location": "Ostrava", "locationCountryCode": "cz", "dateFrom": "2026-11-14", "dateTo": "2026-11-15"}'

# Rename AND change the URL - only because the slug is sent explicitly
curl -X PATCH "$API/competitions/019a0000-0000-7000-8000-000000000001" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"name": "Ostrava Puzzle Open 2026", "slug": "ostrava-puzzle-open-2026"}'

# Enter a past championship, approved at once
curl -X POST "$API/competitions" -H "$AUTH" -H "Content-Type: application/json" -d '{
  "name": "Czech Jigsaw Puzzle Championship 2025", "shortcut": "CZJPC25",
  "location": "Brno", "locationCountryCode": "cz", "dateFrom": "2025-10-04", "dateTo": "2025-10-05",
  "link": "https://example.com/czjpc", "resultsLink": "https://example.com/czjpc/results", "approve": true
}'

# Its rounds - local times of the event, in the zone of the event's other rounds, else of its country (or send "timezone")
curl -X POST "$API/competitions/019a0000-0000-7000-8000-000000000002/rounds" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"name": "Individual Final", "category": "solo", "startsAt": "2025-10-05T10:00", "minutesLimit": 120,
       "puzzleIds": ["0199a000-0000-7000-8000-000000000010"]}'
curl -X POST "$API/competitions/019a0000-0000-7000-8000-000000000002/rounds" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"name": "Pairs", "category": "duo", "startsAt": "2025-10-04T14:00:00+02:00", "minutesLimit": 90}'

# Puzzles of a round (the whole list), and the event's own puzzles
curl -X PUT "$API/rounds/019a0000-0000-7000-8000-000000000003/puzzles" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"puzzleIds": ["0199a000-0000-7000-8000-000000000010", "0199a000-0000-7000-8000-000000000011"]}'
curl -X PUT "$API/competitions/019a0000-0000-7000-8000-000000000002/puzzles" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"puzzleIds": ["0199a000-0000-7000-8000-000000000010"]}'

# A round entered by mistake (409 once anybody has a result in it)
curl -X DELETE "$API/rounds/019a0000-0000-7000-8000-000000000004" -H "$AUTH"

# A US event: its rounds in Chicago time; a rename later keeps the start
curl -X PATCH "$API/rounds/019a0000-0000-7000-8000-000000000005" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"startsAt": "2026-10-17T08:05", "timezone": "America/Chicago"}'

# Secret puzzles out 15 minutes after the start instead of 10 (a later reveal needs no yes)
curl -X PATCH "$API/rounds/019a0000-0000-7000-8000-000000000005" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"revealDelayMinutes": 15}'

# A shorter delay or an earlier start lets them out earlier: 409 listing them, then the same request with the yes
curl -X PATCH "$API/rounds/019a0000-0000-7000-8000-000000000005" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"revealDelayMinutes": 5, "confirmReveal": true}'

# A 409 listed the secret puzzles a delete would reveal - delete anyway
curl -X DELETE "$API/rounds/019a0000-0000-7000-8000-000000000006" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"confirmReveal": true}'

# Find a puzzle by EAN or name, or add the missing one (approved, no photo)
curl -s "$API/puzzles?ean=4005556173495" -H "$AUTH"
curl -s "$API/puzzles?q=evening%20in%20paris&brand=ravensburger" -H "$AUTH"
curl -X POST "$API/puzzles" -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"name": "Championship Puzzle 2025", "brand": "Ravensburger", "piecesCount": 500, "ean": "4005556173495"}'
```

### Organizations, series and drafts

Organizations (an association, a club, a shop or brand, a venue - the level above series and one-time events), series,
editions, drafts and the restructuring tools without the admin UI - e.g. turn a series an organiser used as a bucket
into an organization, give it new series, move editions and rounds where they belong. Design of record:
[organizations/README.md](./organizations/README.md). Every write goes through the web forms' messages and handlers
(`AddOrganization`, `EditOrganization`, `ApproveOrganization`, `DeleteOrganization`, `Add/RemoveOrganizationMaintainer`,
`Publish*` / `Unpublish*`, `AddCompetitionSeries`, `EditCompetitionSeries`, `ApproveCompetitionSeries`, `AddEdition`,
`AssignEventToOrganization`) and the restructuring messages (`MoveEventToSeries`, `MoveRoundToCompetition`,
`CreateOrganizationFromSeries`); fields are validated by the forms' own rules (`OrganizationFormData`,
`CompetitionFormData` with "Recurring" ticked for a series, `EditionFormData`). The patterns of
[Competitions and events](#competitions-and-events) hold: camelCase fields, unknown fields `400`, every invalid field
listed in `errors`, JSON refusals, every write in the audit log (with `createdId` on a `201`).

| Method | Path | Purpose | Answer |
|---|---|---|---|
| `GET` | `/internal-api/organizations?q=&status=&limit=&offset=` | List / search organizations (`q`: name, short name, slug) | `200` list |
| `GET` | `/internal-api/organizations/{idOrSlug}` | One organization: fields, state, team, its series and one-time events | `200` organization |
| `POST` | `/internal-api/organizations` | Create an organization - **approved** (`"draft": true` keeps it a draft) | `201` organization |
| `PATCH` | `/internal-api/organizations/{organizationId}` | Change the fields sent (`draft` publishes / unpublishes) | `200` organization |
| `POST` | `/internal-api/organizations/{organizationId}/approve` | Approve a pending one - and its pending series and one-time events | `204` |
| `DELETE` | `/internal-api/organizations/{organizationId}` | Delete an empty organization (`409` while a series or event is under it) | `204` |
| `POST` | `/internal-api/organizations/{organizationId}/maintainers` | Add `{"playerId"}` to its team (idempotent; `409` for an 11th member) | `204` |
| `DELETE` | `/internal-api/organizations/{organizationId}/maintainers/{playerId}` | Remove a player from its team (idempotent) | `204` |
| `POST` | `/internal-api/organizations/{organizationId}/publish` · `/unpublish` | Draft off / on (always allowed) | `204` |
| `GET` | `/internal-api/series?q=&status=&limit=&offset=` | List / search series (`q`: name, slug, shortcut) | `200` list |
| `GET` | `/internal-api/series/{idOrSlug}` | One series with every edition | `200` series |
| `POST` | `/internal-api/series` | Create a series (approved at once under an approved organization, else with `"approve": true`) | `201` series |
| `PATCH` | `/internal-api/series/{seriesId}` | Change the fields sent (`organizationId` moves it, `draft` publishes / unpublishes) | `200` series |
| `POST` | `/internal-api/series/{seriesId}/publish` · `/unpublish` | Draft off / on (unpublish `409` while an edition has participants, results or solving times) | `204` |
| `POST` | `/internal-api/series/{seriesId}/editions` | Create an edition | `201` competition |
| `PUT` | `/internal-api/series/{seriesId}/organization` | `{"organizationId": "…" \| null}` - move the series into / out of an organization | `200` series |
| `POST` | `/internal-api/series/{seriesId}/create-organization` | Turn the series into an organization | `201` organization |
| `PUT` | `/internal-api/competitions/{competitionId}/organization` | `{"organizationId": "…" \| null}` - a one-time event into / out of an organization (`409` for an edition with an id; `null` on an edition changes nothing) | `200` competition |
| `POST` | `/internal-api/competitions/{competitionId}/publish` · `/unpublish` | Draft off / on (unpublish `409` while somebody joined, results or solving times are linked) | `204` |
| `POST` | `/internal-api/competitions/{competitionId}/move` | Move an edition to another series, or a one-time event into one `{"seriesId", "slug"?}` | `200` competition |
| `POST` | `/internal-api/rounds/{roundId}/move` | Move a round to another event or edition `{"competitionId"}` | `200` round |
| `POST` | `/internal-api/competitions/{competitionId}/convert-to-series` | Turn a one-time event into a series `{"keepAsEdition"?, "dropParticipants"?}` - see [Converting an event into a series](#converting-an-event-into-a-series) | `201` series |

The writes that act as somebody need `INTERNAL_API_REVIEWER_PLAYER_ID` (an admin): creating an organization or a series
(its creator), approving an organization, assigning an organization (the `organization` PUTs, a `PATCH` changing
`organizationId`), both moves and turning a series into an organization (the acting player - `400` while it is empty).
Publish / unpublish (also a `PATCH` of only `draft`), team changes, editions, deletes and converting an event into a
series do not. Putting an item under
an organization answers `403` when the reviewer player is neither an admin nor on that organization's team
(`OrganizationNotManaged`) - configure an admin.

**Approval.** The reviewer player is an admin, so:
- an organization created here, or made from a series, is **approved at once** (no e-mail);
- a series or one-time event created under, or moved into, an approved organization is **approved at once**
  (`OrganizationApprovalPolicy`, D2) - `"approve": true` is needed only outside an approved organization (under a
  pending one the item stays pending until the organization is approved); a rejected item stays rejected; an edition is
  approved through its series. There is no endpoint approving an existing pending series: send `"approve": true` on
  create, move it into an approved organization, or approve its organization;
- approving an organization (`POST …/approve`) approves its pending series and one-time events too (P2), and its creator
  gets the "approved" e-mail unless that is the reviewer player. `409` for an approved or rejected organization.

**Drafts.** A draft is visible only to its team (and admins): its page answers 404 to everyone else, it is in no list,
sitemap, picker or public API. `status` stays the approval state - **an approved draft is `approved` with
`draft: true`** and `publiclyVisible: false`. `"draft": true` on create starts a draft; `draft` on `PATCH` (or the
`publish` / `unpublish` endpoints) switches it. Publishing an item that still waits for approval puts it into the
approval queue - nobody is e-mailed (an admin acts through this API); publishing a published item changes nothing. Back to draft is refused (`409`,
`CannotUnpublish` naming `participants`, `results`, `solving_times`) for a competition somebody joined or with official
results or linked solving times, and for a series one of whose editions has any; an organization can always go back.
A draft series hides its editions; a draft organization hides only its own page (its series and events keep their own
state). The `status` filter of every list takes `draft`.

**Slugs.** As for competitions: a rename keeps the slug, only an explicit `slug` changes it, **without a redirect** from
the old one (`409` when taken - organizations among organizations, series among series; an edition within its series and
among one-time events). Organizations and series have separate addresses (`/en/organizations/{slug}`,
`/en/series/{slug}`), so an organization may take a series' slug. Only the three restructuring tools write redirects:

| Tool | Old address | Answers 301 to |
|---|---|---|
| Move an edition | `/series/{old series}/{edition}` and each `/series/{old series}/{edition}/results/{round}` | the edition / round results page where it is now |
| Move a round | its old results page (`/events/{event}/results/{round}` or `/series/{s}/{e}/results/{round}`) | its results page in the new event or edition |
| Turn a series into an organization with `newSeriesSlug` | `/series/{old slug}`; every `/series/{old slug}/{edition}` and its round results pages | the organization page; each edition's / round's current page |

A redirect leads to the target's **current** address (chained moves keep working: an edition moved twice is found from
both old addresses) and only when the old address would answer 404 - a live page, also a draft, always wins. A redirect
never leads to a draft: while the target (or its series, or the target organization) is a draft, the old address
answers 404. Deleting an organization deletes the redirects to it (the old series address of "create-organization"
answers 404 again). An explicit slug change (`PATCH`) writes no redirect.

| Organization field | Notes |
|---|---|
| `name` | Required on create, ≤ 120 characters |
| `shortName` | ≤ 30 characters ("RJA") |
| `slug` | Create: generated from the name unless sent; `PATCH`: an explicit change (cannot be cleared) |
| `about` | Plain text, ≤ 5,000 characters |
| `website` | `http(s)` URL, ≤ 255 characters |
| `socialLinks` | A list of `http(s)` URLs (each ≤ 255 characters), at most 10 after duplicates are dropped (the icon comes from the host: Instagram, Facebook, Discord, YouTube, …). A list replaces the whole list; `[]` or `null` removes every link |
| `countryCode` | ISO 3166-1 alpha-2, any letter case |
| `region` | Free text ≤ 120 characters (a state, a region, a city) |
| `kind` | `association`, `club`, `organizer` (runs events and competitions as its main activity), `shop`, `venue`, `community`, `other` - or `null` |
| `maintainerIds` | The team besides its creator, at most 10 - a list replaces it, `[]` empties it, left out or `null` keeps it; an unknown player id is a `404` |
| `draft` | See Drafts |
| `logoFromCompetitionId`, `logoFromSeriesId` | The organization shows the logo that event (or edition) or series already has - its stored file is shared, nothing is copied (logos are never deleted when replaced, like an organization made from a series shares the series' logo). An event without a logo or an unknown id is a `400` |
| `logoBase64` | The image itself, base64 (a `data:image/...;base64,` prefix is allowed): JPEG, PNG, GIF or WebP, at most 5 MB - the web form's rule; stored like the form's upload. Download a logo from a website yourself and send it here - the server never fetches a URL |

One logo field per request (two are a `400`); left out, the logo stays. There is no way to remove a logo here. The
organization answer: `organizationId`, `name`, `shortName`, `slug`, `logo`,
`about`, `website`, `socialLinks`, `countryCode`, `region`, `kind`, `status`, `draft`, `approvedAt`,
`approvedByPlayerId`, `rejectedAt`, `rejectionReason`, `publiclyVisible`, `createdAt`, `addedByPlayerId` (its creator),
`addedByPlayerName`, `seriesCount`, `eventsCount`, `maintainers` (`playerId`, `name`, `code`), `series` (the series
answer without `maintainers` / `editions`) and `events` (its one-time events with the competition list's fields). The
list answers `{"total", "limit", "offset", "organizations": [...]}` without `maintainers`, `series` and `events`.

| Series field | Notes |
|---|---|
| `name` | Required on create |
| `shortcut`, `description` | |
| `link` | The series' website (URL) |
| `isOnline` | `false` by default; `true` clears `location` |
| `location`, `locationCountryCode` | Optional, also for an in-person series (every edition has its own location); editions take the series' place when they are created |
| `eligibility` | "Who can enter", ≤ 120 characters - shown by editions without their own |
| `eventTypes` | What kind of events, optional (values as for competitions) - shown by editions without their own |
| `schedule` | "When it happens", ≤ 160 characters ("Second Thursday of the month, 7:30 pm") - free text, each date is still its own edition |
| `slug`, `maintainerIds` | As for competitions |
| `organizationId` | Create: under that organization; `PATCH`: moves it (`null` = out). An unknown id is a `400` |
| `draft`, `approve` | See Drafts and Approval (`approve` on create only) |

The series answer: `seriesId`, `name`, `slug`, `shortcut`, `description`, `link`, `isOnline`, `location`,
`locationCountryCode`, `logo`, `organizationId`, `organization` (`organizationId`, `name`, `slug`), `eligibility`,
`schedule`, `eventTypes`, `status`, `draft`, `approvedAt`, `approvedByPlayerId`, `rejectedAt`, `rejectionReason`, `publiclyVisible`
(`IsSeriesPubliclyVisible`), `createdAt`, `addedByPlayerId`, `addedByPlayerName`, `editionsCount`, `resultsCount`,
`resultsWithoutEditionCount`, `maintainers` and `editions` - every edition with
the competition list's fields (`competitionId`, `name`, `slug`, `dateFrom`, `dateTo`, `status`, `draft`,
`roundsCount`, `resultsCount`, `seriesPickResultsCount`, `participantsCount`, …; read one with
`GET /internal-api/competitions/{id}` for its rounds), by date, undated ones last. The list answers
`{"total", "limit", "offset", "series": [...]}` without `maintainers` and `editions`.

The series' `resultsCount` is all its results, **each time once**: the times linked to one of its editions (explicitly
or matched by MySpeedPuzzling) and its series picks no edition was found for - those also as
`resultsWithoutEditionCount` (a normal, permanent state, matched as soon as an edition fits -
[high-frequency-series.md](./events-page/high-frequency-series.md)). After a conversion with `"keepAsEdition": false`
every result of the event is in `resultsWithoutEditionCount` until editions exist; the editions' `seriesPickResultsCount`
tells how many the reconcile has matched since.

**Creating an edition** (`POST …/series/{seriesId}/editions`): `name` (required), `dateFrom` and `dateTo` (required,
ISO days, `dateTo` not before `dateFrom` - like the "Add edition" form; a `PATCH` of the competition can clear them
afterwards), `slug` (else generated from the name; `409` when taken in the series or by a one-time event), `link`,
`registrationLink`, `resultsLink`, `description`, `eligibility`, `eventTypes` (left out = its series'), `draft`. It takes the series' place and online flag.
The 30-day span rule of the event form is not checked here - a later `PATCH` of the edition validates the whole record
with it. Rounds follow with `POST /internal-api/competitions/{competitionId}/rounds`.

**Moving an edition** (`POST …/competitions/{competitionId}/move`, `{"seriesId": "…", "slug": "…"?}`): its rounds,
participants, results and solving times stay with it. Its slug stays unless an edition of the target series or a
one-time event holds it - then `409`, send `slug`. Its place follows the target series where it was its old series' (a place set for the edition stays), it is
online when the target series is, its organization and visibility are the target series'. A **one-time event** moves
the same way and becomes a date of the series: its own place, maintainers and draft flag stay, its followers follow the
series. `409` for a rejected one-time event, for the series it is in already, for a round with online timing when the
series is not online, and for a **draft** target series (or, when the event is public, one waiting for approval) while
the event has participants, official results or linked solving times (an event without them may move there); `400` for an unknown series. The answer is the
competition where it is now.

**Moving a round** (`POST …/rounds/{roundId}/move`, `{"competitionId": "…"}`): the round moves with its puzzles (and their
secret reveal), its table layout and **every explicit solving time that belongs to it** - their `competitionId` changes,
their round stays. "Belongs" is the round results rule ([round-results.md](./competitions-management/round-results.md)): a
time linked to the round, and a time of the old competition solved in the round's category on one of its puzzles that was
not linked yet (it gets the link). Series picks matched to the old edition (automatic links,
[high-frequency-series.md](./events-page/high-frequency-series.md) P29) do not move with the round - the series
reconcile both competitions get matches them again by the series' rule. Both competitions' round results are reconciled afterwards
(`CompetitionRoundsChanged` → `RoundResultsReconciler`). The round keeps the wall-clock zone it is shown in and its slug
(`-2`, `-3`, … when the target has it). Refused with `409`, nothing changed: the target is the same competition;
participants are entered in the round (round entries or pairs/teams - they belong to the competition, moving them is a
later step); its stopwatch is running; one of its puzzles is already in a round of the same category in the target (the
one-round-per-category invariant, naming that round); the target is hidden as a **draft** (a draft event, or an edition
of a draft series) and the round has solving times (a draft never gets linked times - an empty round may move there).
`404` for an unknown target. The answer is the round where it is
now (`competitionId`, `slug`, `resultsCount`).

**Results linked to an event but to no round.** A solving time linked to a competition whose puzzle is in none of its
rounds has no round (`resultsWithoutRoundCount`). Attaching its puzzle to a round (`PUT …/rounds/{roundId}/puzzles`)
links it: every attach reconciles the competition's round results, so the round's `resultsCount` includes it at once -
and a move of that round takes it along.

**Turning a series into an organization** (`POST …/series/{seriesId}/create-organization`): `name` (required, ≤ 120),
`shortName` (≤ 30), `slug` (else from the name - it may be the series' own slug), `kind`, `countryCode` and `region`
(≤ 120; left out = the series' country and location, `null` = none), `newSeriesName` (≤ 250), `newSeriesSlug`. The
organization gets the series' logo, its description as `about`, its link as `website`, its maintainers as the team, its
creator as creator; it is **approved**. The series' follows **move** to the organization (the followers no longer
follow the series itself - a player following both keeps one row); the series is attached to it (a pending series is
approved by the policy) and renamed / re-slugged when asked - with a new slug, its old address answers 301 to the organization and its editions' and round
results' old addresses to where they are now. `409` for a series that has an organization already or a taken slug (an
organization's or a series'). Social links and the rest follow with a `PATCH` of the organization. The answer is the
organization (with its series).

#### Converting an event into a series

`POST …/competitions/{competitionId}/convert-to-series`, body `{"keepAsEdition"?: true, "dropParticipants"?: false}`
(`ConvertCompetitionToSeries`; design of record [high-frequency-series.md](./events-page/high-frequency-series.md) "The
conversion tool"). The series is created from the one-time event like the web's "Convert to series" button does: its
name, slug (the event's when free), logo, description, website, place, shortcut, tag, maintainers, creator, approval or
rejection, draft state, organization and "Who can enter"; the event's followers follow the series. Then:

- `"keepAsEdition": true` (the default, the web button): the event becomes the series' first edition - its rounds,
  participants and solving times stay with it, its old address answers 301 to the edition page;
- `"keepAsEdition": false` - **the event becomes the series** (an umbrella event whose results belong to many contests):
  every solving time of the event becomes a **series-level** result of the new series (`competition_series_id`, no
  edition - matched to an edition by the series reconcile once editions exist), its old address `/events/{slug}` and
  every old address that led to it answer 301 to the series page (`event_url_redirect`), and the competition row is
  deleted. **Refused** with `409` (`CompetitionNotConvertible`, the reasons in `error`, nothing changes) while the event
  has rounds, official results, referees, page sections, marketplace marks (listings people bring to it), displays,
  event photos (Official photos or finishes its team hid from its Photos page - `event_photos`, galleries.md §4.6) or
  participants - participants only without `"dropParticipants": true`, which deletes them (and the participant sheet's
  change trail; removed participants never refuse it).

`409` (`CompetitionAlreadyInSeries`) for an edition, `404` for an unknown competition, `400` for an unknown field or a
non-boolean value. No reviewer player is needed - the series takes the event's creator and approval. The answer (`201`)
is the series answer (`GET /internal-api/series/{seriesId}`), the audit log's `createdId` is the new series. Every
`FOREIGN KEY` to `competition` is listed with what the conversion does with it in
`tests/ConvertCompetitionForeignKeyCoverageTest.php`.

```bash
# The umbrella event becomes the series - its results become series-level results of it
curl -X POST "$API/competitions/019a0000-0000-7000-8000-000000000031/convert-to-series" -H "$AUTH" -H "$JSON" \
  -d '{"keepAsEdition": false}'
# 409 "it has: participants. Send \"dropParticipants\": true to delete its participants." - when they may go:
curl -X POST "$API/competitions/019a0000-0000-7000-8000-000000000031/convert-to-series" -H "$AUTH" -H "$JSON" \
  -d '{"keepAsEdition": false, "dropParticipants": true}'
```

#### Restructuring example

An organiser keeps a monthly online contest and two venue nights in one series `quarry-hollow-puzzlers`, all contests
as rounds of one undated edition, each venue night an edition of its own. The organization takes over the series'
address, the series becomes the online contest, the venue nights get their own series, each contest its own edition:

```sh
API="$APP_URL/internal-api"
AUTH="Authorization: Bearer $INTERNAL_API_TOKEN"
JSON="Content-Type: application/json"

# 0. Read it all: the series with its editions, an edition with its rounds (resultsCount, resultsWithoutRoundCount)
curl -s "$API/series/quarry-hollow-puzzlers" -H "$AUTH"
curl -s "$API/competitions/019a0000-0000-7000-8000-00000000000a" -H "$AUTH"

# 1. The organization, on the series' old address; the series gets a new name and address (its old one redirects)
curl -X POST "$API/series/019a0000-0000-7000-8000-000000000001/create-organization" -H "$AUTH" -H "$JSON" -d '{
  "name": "Quarry Hollow Jigsaw Association", "shortName": "QHJA", "slug": "quarry-hollow-puzzlers",
  "kind": "association", "countryCode": "us", "region": "Quarry Hollow",
  "newSeriesName": "Quarry Hollow Virtual Contest", "newSeriesSlug": "quarry-hollow-virtual-contest"
}'
curl -X PATCH "$API/organizations/019a0000-0000-7000-8000-000000000002" -H "$AUTH" -H "$JSON" -d '{
  "socialLinks": ["https://www.instagram.com/quarryhollowpuzzles", "https://discord.gg/quarryhollow"],
  "about": "The jigsaw puzzle association of Quarry Hollow.", "website": "https://qhja.example"
}'

# 2. A series per venue night - approved at once under the approved organization (the second one alike:
#    "Old Mill Pub Puzzle", id …0007)
curl -X POST "$API/series" -H "$AUTH" -H "$JSON" -d '{
  "name": "Copper Kettle Puzzle Night", "organizationId": "019a0000-0000-7000-8000-000000000002",
  "isOnline": false, "location": "Copper Kettle Brewing, Millbrook", "locationCountryCode": "us",
  "link": "https://quarry-hollow.example/nights", "eligibility": "18+",
  "schedule": "Second Thursday of the month, 7:30 pm", "description": "Casual puzzle nights - no results kept."
}'

# 3. An edition with a round
curl -X POST "$API/series/019a0000-0000-7000-8000-000000000003/editions" -H "$AUTH" -H "$JSON" -d '{
  "name": "Copper Kettle Puzzle Night - November", "dateFrom": "2026-11-12", "dateTo": "2026-11-12",
  "registrationLink": "https://quarry-hollow.example/register/november", "eligibility": "18+"
}'
curl -X POST "$API/competitions/019a0000-0000-7000-8000-000000000004/rounds" -H "$AUTH" -H "$JSON" \
  -d '{"name": "Night Round", "startsAt": "2026-11-12T19:30", "timezone": "America/New_York", "minutesLimit": 60}'

# 4. A round without a puzzle gets the puzzle of the results linked to the edition only - they join the round -
#    then the round moves to its own edition, its results with it
curl -X PUT "$API/rounds/019a0000-0000-7000-8000-000000000005/puzzles" -H "$AUTH" -H "$JSON" \
  -d '{"puzzleIds": ["0199a000-0000-7000-8000-000000000010"]}'
curl -X POST "$API/series/019a0000-0000-7000-8000-000000000001/editions" -H "$AUTH" -H "$JSON" \
  -d '{"name": "Virtual Contest July 2026", "dateFrom": "2026-07-15", "dateTo": "2026-07-15"}'
curl -X POST "$API/rounds/019a0000-0000-7000-8000-000000000005/move" -H "$AUTH" -H "$JSON" \
  -d '{"competitionId": "019a0000-0000-7000-8000-000000000006"}'

# 5. Every other round with results moves the same way, one new edition each (repeat the two calls above per round);
#    the old edition keeps its last round - new name, address and date (an explicit slug change writes no redirect,
#    but the addresses the moves and the organization wrote keep leading to it)
curl -X PATCH "$API/competitions/019a0000-0000-7000-8000-00000000000a" -H "$AUTH" -H "$JSON" -d '{
  "name": "Virtual Contest January 2027", "slug": "virtual-contest-january-2027",
  "dateFrom": "2027-01-20", "dateTo": "2027-01-20", "registrationLink": "https://quarry-hollow.example/register/january"
}'

# 6. The venue night editions move to their series, then get a one-day date, a name and an address (a place set by
#    hand for the edition stays)
curl -X POST "$API/competitions/019a0000-0000-7000-8000-00000000000b/move" -H "$AUTH" -H "$JSON" \
  -d '{"seriesId": "019a0000-0000-7000-8000-000000000003"}'
curl -X PATCH "$API/competitions/019a0000-0000-7000-8000-00000000000b" -H "$AUTH" -H "$JSON" -d '{
  "name": "Copper Kettle Puzzle Night - October", "slug": "copper-kettle-october-2026",
  "dateFrom": "2026-10-05", "dateTo": "2026-10-05"
}'
curl -X POST "$API/competitions/019a0000-0000-7000-8000-00000000000c/move" -H "$AUTH" -H "$JSON" \
  -d '{"seriesId": "019a0000-0000-7000-8000-000000000007"}'
curl -X PATCH "$API/competitions/019a0000-0000-7000-8000-00000000000c" -H "$AUTH" -H "$JSON" -d '{
  "name": "Old Mill Pub Puzzle - November", "slug": "old-mill-november-2026",
  "dateFrom": "2026-11-24", "dateTo": "2026-11-24"
}'

# Check: the organization with its three series, each series with its editions
curl -s "$API/organizations/quarry-hollow-puzzlers" -H "$AUTH"
curl -s "$API/series/quarry-hollow-virtual-contest" -H "$AUTH"
```

`tests/Controller/InternalApi/RestructureWalkThroughInternalApiTest.php` walks this sequence in full (every round,
both venue series, the redirects of the old addresses).

### Event results sheets

An organization's results source: its results spreadsheet and the **format** it is written in, read on demand (no
cron). The format decides which events the sheet holds (`sarah_does_puzzles`: every tab one one-time event of the
organization); each event gets one nobody's result per team until the puzzlers claim their spots
(`docs/features/event-results-import/README.md`, `results-import-page.md`). The sheet must be shared "Anyone with the
link: Viewer". The spreadsheet id lives in the database only - never in the repo. The registered spreadsheet is
the default: the organization's team can change it on its results import page ("Change sheet"), so the `spreadsheetId`
a later `GET` answers may differ from the one registered.

| Method | Path | What |
|---|---|---|
| `GET` | `/internal-api/event-results-sheets` | every sheet with its `format` and what became of each tab (`gid` = the event's stable key, Sarah's format: the tab's gid): `status` (`imported` / `waiting_for_puzzle` / `problem` / `detached`), `problems` (`code`, `detail`, `line`), `competitionId`, `results` |
| `POST` | `/internal-api/event-results-sheets` | register a sheet: `spreadsheet` (its link or id), `organizationId`, `actingPlayerId` (somebody on the organization's team - the events are created as them, 422 otherwise), `timezone` of the sheet's start times (`America/Chicago`), optional `countryCode` (the organization's), optional `format` (a known format's key, `sarah_does_puzzles` when left out - `400` for an unknown one). `201` + the sheet; `409` when it is registered already |
| `POST` | `/internal-api/event-results-sheets/{id}/sync` | read it now (the import runs only on demand); answers the sheet with its tabs |

```bash
curl -s -X POST "$API/event-results-sheets" -H "$AUTH" -H 'Content-Type: application/json' -d '{
  "spreadsheet": "https://docs.google.com/spreadsheets/d/<id>/edit",
  "organizationId": "<organization id>",
  "actingPlayerId": "<player on its team>",
  "timezone": "America/Chicago",
  "format": "sarah_does_puzzles"
}'
```

The same from the console: `myspeedpuzzling:sync-results-source [<sourceId>] [--dry-run]` (no id = every source);
`--dry-run` reads the sheet through its format, says what every event would become and writes nothing - run it before
the first sync on production.

### Examples

```sh
# Mark in progress, attach the GitHub PR link
curl -X POST "$APP_URL/internal-api/feature-requests/01950000-0000-7000-8000-000000000000/mark-in-progress" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"githubUrl": "https://github.com/janmikes/speedpuzzling.cz/pull/123"}'

# Mark completed with admin comment
curl -X POST "$APP_URL/internal-api/feature-requests/01950000-0000-7000-8000-000000000000/mark-completed" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"githubUrl": "https://github.com/janmikes/speedpuzzling.cz/pull/123", "adminComment": "Shipped in v2.4."}'

# Mark declined, no body needed
curl -X POST "$APP_URL/internal-api/feature-requests/01950000-0000-7000-8000-000000000000/mark-declined" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN"

# Review queue - the imageUrl values are what you actually compare
curl -s "$APP_URL/internal-api/puzzle-merge-requests?limit=25" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN"

# Approve: keep the puzzle with the most history, take the better cover image
curl -X POST "$APP_URL/internal-api/puzzle-merge-requests/019e281a-6b16-7324-8265-0f06673a49cb/approve" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "survivorPuzzleId": "018eb4c9-d751-70db-ab5d-0b8a4e55d2a7",
    "mergedName": "East of the Sun and West of the Moon",
    "mergedPiecesCount": 500,
    "selectedImagePuzzleId": "018eb4c9-d751-70db-ab5d-0b8a4e55d2a7",
    "decisionConfidence": "high",
    "decisionNote": "Same artwork; manufacturer recorded under two spellings."
  }'

# Brands: fold both copies of "Lluneta" into the oldest, under the name the brand uses
curl -X POST "$APP_URL/internal-api/manufacturers/019a0000-0000-7000-8000-000000000001/merge" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "mergedManufacturerIds": ["019a0000-0000-7000-8000-000000000002", "019a0000-0000-7000-8000-000000000003"],
    "name": "Lluneta Puzzles",
    "decisionConfidence": "high",
    "decisionNote": "Same name typed by three players; same EAN company prefix."
  }'

# Brands: approve a new brand whose puzzles are already approved
curl -X POST "$APP_URL/internal-api/manufacturers/019a0000-0000-7000-8000-000000000004/approve" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"name": "Pusselbolaget", "decisionNote": "Real publisher, no approved brand of that name."}'

# Brands: delete an empty copy (409 if anything still uses it)
curl -X POST "$APP_URL/internal-api/manufacturers/019a0000-0000-7000-8000-000000000005/delete" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"decisionNote": "Typo copy of Trefl, its only puzzle was merged away."}'

# File a duplicate report, then approve it like any other
curl -X POST "$APP_URL/internal-api/puzzle-merge-requests" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"puzzleIds": ["01977f76-0d5a-73a0-953d-7d655a5c6dc3", "0197acfd-1132-7007-9610-c6ce24443e69"]}'

# Reject: not duplicates at all
curl -X POST "$APP_URL/internal-api/puzzle-merge-requests/019e32be-0000-7000-8000-000000000001/reject" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"rejectionReason": "These are different products - one is 500 pieces, the other 900."}'

# The image pipeline proposes a cleaner picture (its artwork crop) - fingerprint from the image list
jq -n --arg image "$(base64 < crop.jpg)" '{
    puzzleId: "018eb4c9-d751-70db-ab5d-0b8a4e55d2a7", source: "image_pipeline", image: $image,
    tags: ["artwork_crop"], confidence: 0.987, modelVersion: "artwork-crop 1.0.0",
    sourceImageFingerprint: "3f2a9c0d4b1e7a65"}' \
| curl -X POST "$APP_URL/internal-api/puzzle-change-requests" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d @-
# → 201 {"changeRequestId": "019a…", "recordVersion": "…"}; the same picture + tag again → 409 {"code": "already_proposed"}

# The pipeline's pending crops, oldest first, 100 at a time
curl -s "$APP_URL/internal-api/puzzle-change-requests?source=image_pipeline&tag=artwork_crop&status=pending" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN"
# → {"changeRequests": [{"id": "019a…", "puzzleId": "…", "status": "pending", "source": "image_pipeline",
#     "tags": ["artwork_crop"], "confidence": 0.987, "modelVersion": "artwork-crop 1.0.0",
#     "sourceImageFingerprint": "3f2a9c0d4b1e7a65", "originalImageUrl": "https://img…/original/….jpg",
#     "proposedImageUrl": "https://img…/original/proposal-019a….jpg", "originalArchiveUrl": null,
#     "createdAt": "…", "decision": null}], "nextCursor": null}

# Approve the picture with a note (the original is archived first - 409 "original_not_archived" if that fails)
curl -X POST "$APP_URL/internal-api/puzzle-change-requests/019a0000-0000-7000-8000-00000000000a/approve" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"selectedFields": ["image"], "decisionNote": "auto: confidence 0.987, band ≥ 0.98, model artwork-crop 1.0.0"}'

# Reject one - the reason goes to the reporter (the reviewer player), the note stays in the log
curl -X POST "$APP_URL/internal-api/puzzle-change-requests/019a0000-0000-7000-8000-00000000000b/reject" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"rejectionReason": "The crop cuts off part of the picture.", "decisionNote": "review: crop too tight"}'
```

### Walkthrough: an artwork crop from the claim to "Restore"

The whole path of one cleaner catalogue picture (docs/features/insights/README.md "Artwork crops",
`insights/implementation-plan.md` §1.3-§1.5). `$APP_URL` is `https://myspeedpuzzling.com` (or a local dev URL); ids and
fingerprints below are placeholders.

```bash
# 1. Claim work whose artwork box is known already - the crop embedding needs the box first ("requires")
curl -s -X POST "$APP_URL/internal-api/puzzle-image-claims" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"analyzer": "embed_siglip2", "version": "1.0.0+so400m-14-384", "worker": "m3-max", "limit": 20,
       "leaseSeconds": 1800, "requires": ["artwork"]}'
# → {"puzzles": [{"puzzleId": "018d…", "imageUrl": "https://img…/original/….jpg", "imageFingerprint": "3f2a9c0d4b1e7a65",
#     "analyses": {"artwork": {…}}, "claims": {"embed_siglip2": {"worker": "m3-max", "expiresAt": "…"}}}, …]}

# 2. Store the result for the picture it was made from (storing deletes the claim; another picture by now = 409)
curl -s -X PUT "$APP_URL/internal-api/puzzles/018d…/image-analysis/embed_siglip2" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"analyzerVersion": "1.0.0+so400m-14-384", "imageFingerprint": "3f2a9c0d4b1e7a65",
       "analyzedAt": "2026-10-18T05:12:00Z", "result": {"dim": 1152, "dtype": "f16", "vector": "<base64>"}}'

# 3. Propose the perspective-corrected crop of the same picture as a change request (base64, ≤ 15 MB)
jq -n --arg image "$(base64 < crop.jpg)" '{
    puzzleId: "018d…", source: "image_pipeline", image: $image, tags: ["artwork_crop"],
    confidence: 0.987, modelVersion: "artwork-crop 1.0.0", sourceImageFingerprint: "3f2a9c0d4b1e7a65"}' \
| curl -s -X POST "$APP_URL/internal-api/puzzle-change-requests" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' -d @-
# → 201 {"changeRequestId": "019a…", "recordVersion": "…"} - the same picture + tag ever again → 409 already_proposed

# 4. List what is pending (moderators see the same requests side by side at /admin/puzzle-change-requests/pictures)
curl -s "$APP_URL/internal-api/puzzle-change-requests?source=image_pipeline&tag=artwork_crop&status=pending" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" | jq '.changeRequests[] | {id, confidence, proposedImageUrl}'

# 5. Approve one with a note - the picture it replaces is copied to originals/<puzzleId>/<fingerprint>.<ext> first
curl -s -X POST "$APP_URL/internal-api/puzzle-change-requests/019a…/approve" \
  -H "Authorization: Bearer $INTERNAL_API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"selectedFields": ["image"], "decisionNote": "auto: confidence 0.987, band ≥ 0.98, model artwork-crop 1.0.0"}'
# → 204; listed again it is "approved" with "originalArchiveUrl" and the decision (who, when, note)
```

**6. Restore - web only.** There is no internal API endpoint for it: a moderator opens the puzzle's history
(`/admin/puzzles/<puzzleId>/history`) and uses **"Restore this picture"** under the approval's *Before* picture. The old
picture comes back from the archive copy (else the old object) under a new file name - recorded as a direct edit
("Picture restored"), nothing deleted - and the new fingerprint puts the puzzle back on the analyzers' work lists
(docs/features/puzzle-approvals.md "Restoring a picture"). Restoring stays a person's decision: it is the safety net for
a wrong automated approval, and it is one click.

## Audit trail

Table `puzzle_merge_audit`, one row per approved merge, written by `ApprovePuzzleMergeRequestHandler` — for merges done through the admin UI as well as the API.

| Column | Holds |
|---|---|
| `snapshot_before` | Full row of every puzzle involved, **plus** `migrated`: the ids of every solving time, collection item, wish-list/sell-swap entry, lending and transfer that moved, and of those dropped as duplicates |
| `snapshot_after` | The survivor as it ended up |
| `decision_source` | `admin_ui` or `internal_api` |
| `decision_confidence` / `decision_note` | Only set when the caller supplied them |
| `performed_by_id` / `performed_at` | Who and when |

The merged puzzle rows are deleted seconds later, so this snapshot is the only remaining trace of them — it is what makes a wrong merge reconstructable by hand. Review the doubtful ones first:

```sql
SELECT id, merge_request_id, decision_confidence, decision_note, performed_at
FROM puzzle_merge_audit
WHERE decision_confidence IN ('low', 'medium')
ORDER BY performed_at DESC;
```

### Audit log of every write

Every request of a writing method (`POST`, `PATCH`, `PUT`, `DELETE`) under `/internal-api/` that got past the token
check - for every endpoint, refusals included - writes one log line (`InternalApiAuditSubscriber`): `method`, `path`,
`route`, `status`, `actingPlayerId` (`INTERNAL_API_REVIEWER_PLAYER_ID` - the API has no user of its own, so this is the
admin it acts as), `targetIds` (the ids in the path) and `createdId` (what a create made). Monolog channel
`internal_api_audit`, level `info`: never a Sentry issue, and in production its own stderr handler (JSON → Loki) - not
the `fingers_crossed` one that drops info records of requests without a warning. Search Loki for
`channel="internal_api_audit"`.

## Responses

| Status | When | Body |
|---|---|---|
| `204 No Content` | Success | empty |
| `201 Created` | A duplicate report / change proposal was filed | `{"mergeRequestId": "..."}` / `{"changeRequestId": "...", "recordVersion": "..."}` |
| `200 OK` | A competition read or changed (`GET`/`PATCH`/`PUT`), a round changed | the competition / round |
| `201 Created` | A competition, round or puzzle created | the competition / round / puzzle |
| `400 Bad Request` | Body present but not valid JSON object | `{"error": "..."}` |
| `400 Bad Request` | Invalid fields of a competition / round / puzzle request (all of them at once; an unknown field too) | `{"error": "...", "errors": {"field": "what is wrong"}}` |
| `401 Unauthorized` | Missing / wrong / unconfigured token | `{"error": "..."}` |
| `400 Bad Request` | Missing/invalid field, or `INTERNAL_API_REVIEWER_PLAYER_ID` unset on a moderation endpoint | `{"error": "..."}` |
| `404 Not Found` | Unknown `featureRequestId` / `mergeRequestId` / brand / puzzle / competition / round id or slug | `{"error": "..."}` |
| `409 Conflict` | Brand already approved, or its name is taken by an approved brand, or a brand to delete is still in use; a change request already reviewed | `{"error": "..."}` |
| `409 Conflict` | A taken competition slug; the round invariant (a puzzle in two rounds of one category); a round with results to delete; a shared tag; a competition already approved / rejected / an edition to approve; a known EAN for a new puzzle | `{"error": "..."}` |
| `409 Conflict` | A puzzle changed since the `recordVersion(s)` sent with a merge / change-request approve; a change proposal of a field another pending proposal changes, or of any field while a merge request is pending (`"code": "pending_proposal"`, `"fields"`) | `{"error": "..."}` |
| `409 Conflict` | A change proposal of the image pipeline made already (`already_proposed`) or of a picture the puzzle no longer has (`image_changed`); approving an image pipeline picture of a picture the puzzle no longer has (`image_changed`) or whose original could not be archived (`original_not_archived`); rejecting a change request decided already | `{"error": "...", "code": "..."}` |
| `422 Unprocessable Entity` | A change proposal's `image` that is no JPEG / PNG / WebP of at most 15 MB | `{"error": "...", "errors": {"image": "..."}}` |
| `200 OK` | The change request list | `{"changeRequests", "nextCursor"}` |
| `409 Conflict` | A round change, a round delete or a puzzle removal that would reveal secret puzzles earlier than planned, sent without `"confirmReveal": true` | `{"error": "...", "revealedPuzzles": [...]}` |
| `422 Unprocessable Entity` | A brand merge that cannot be done (survivor in its own list) | `{"error": "..."}` |
| `200 OK` | An image analysis stored (`PUT`), a batch of them (`POST`, an outcome per item), the image list | the analysis / `{"counts", "items"}` / `{"puzzles", "nextCursor"}` |
| `404 Not Found` | An image analysis for an unknown puzzle or a hidden image | `{"error": "..."}` |
| `409 Conflict` | An image analysis of a picture the puzzle no longer has (`imageFingerprint`) | `{"error": "...", "code": "image_changed"}` |
| `422 Unprocessable Entity` | An invalid image analysis (an unknown analyzer, a `result` that is no object or over 64 KB, a bad `bbox`/`corners`), a batch that is no list of 1-200 items | `{"error": "...", "errors": {"field": "what is wrong"}}` |
| `200 OK` | Difficulty labels, a batch of difficulty estimates (an outcome per item), the current model record | `{"labels", "nextCursor"}` / `{"counts", "items"}` / `{"current"}` |
| `201 Created` | A model record of the difficulty model | the record |
| `422 Unprocessable Entity` | An invalid model record, an estimate batch that is no list of 1-500 items | `{"error": "...", "errors": {"field": "what is wrong"}}` |

Every refusal is JSON, whatever the client accepts: `InternalApiErrorResponseSubscriber` renders each 4xx HTTP
exception under `/internal-api/` (from a controller, a handler or the firewall) as `{"error": "…"}` with its status -
plus a stable `"code"` for the refusals a script branches on (exceptions implementing `InternalApiErrorCode`; never
rename a code).
Anything else (a bug, any 5xx) is left to Symfony and stays a reported 500. Both it and the audit log recognise the
API by the **decoded** path, like the firewall and the router do (`InternalApiAuthenticator::isInternalApiRequest()`),
so `/internal%2Dapi/…` is answered and logged the same.

The refusals of the competition endpoints are expected answers, not bugs: their exceptions (`CompetitionSlugTaken`,
`CompetitionSlugAmbiguous`, `CompetitionNotApprovable`, `CompetitionRoundHasResults`, `CompetitionTagShared`,
`PuzzleInTwoRoundsOfCategory`, `PuzzleEanAlreadyInCatalogue`; 400s anyway) are logged at `info` -
`config/packages/framework.php` `exceptions`, pinned by `ClientErrorLogLevelTest` - so they never become Sentry issues.

## Adding a new endpoint

The auth layer (firewall + access_control + `INTERNAL_API_TOKEN`) covers the whole `/internal-api/*` prefix. New endpoints are pure controller-drops — no security config changes:

1. Create `src/Controller/InternalApi/<Verb><Thing>Controller.php` — single `__invoke`, `#[Route(path: '/internal-api/<resource>/<action>', methods: ['POST'])]`.
2. Parse the JSON body via `InternalApiJsonBody::parse($request)` (throws `BadRequestHttpException` for malformed JSON).
3. Dispatch the relevant Messenger message via `MessageBusInterface`. Keep all business logic in the handler — controllers stay thin (per project CQRS convention).
4. Return `new Response(null, Response::HTTP_NO_CONTENT)` (or `JsonResponse` if the caller genuinely needs data).
5. Add a row to the table above and a path entry to `internal-api.openapi.yaml`.

For an id in the path use `requirements: ['xId' => FirstTryConflictsController::ID_REQUIREMENT]` (any UUID-shaped id,
as `Uuid::isValid()` - `Requirement::UUID` refuses ids outside the RFC versions: some older rows and the test fixtures'). A body of several
fields reads best through `InternalApiInput` (every field error at once, unknown fields refused). Every refusal is
rendered as JSON and every write is audited automatically - nothing to do per endpoint.

That's it. The route is auto-discovered by `config/services.php` (the controller loader scans `src/Controller/**/*Controller.php`), and the firewall protects it automatically.

## OpenAPI spec

A hand-written OpenAPI 3.1 spec lives next to this doc at [`internal-api.openapi.yaml`](./internal-api.openapi.yaml). It's not served by the app — load it in Swagger Editor / Redoc / your IDE if you want a rendered view. Keep it in sync when adding endpoints.

## Why not `/api/docs`?

The public Swagger UI at `/api/docs` is generated by API Platform from resources in `src/Api/`. Internal API controllers live in `src/Controller/InternalApi/` (plain Symfony controllers), so they're invisible to API Platform's discovery — they intentionally do not appear in the public docs. This API is for the project owner and Claude Code only.

## Files

- `src/Security/InternalApiAuthenticator.php` — bearer token check (+ the AI token: `/internal-api/ai/*` only, optional peer CIDR)
- `src/Controller/InternalApi/AiExportController.php`, `src/Query/GetAiExportRows.php`, `src/Value/AiExport.php` — the [AI exports](#ai-exports); `tests/Controller/InternalApi/AiExportsInternalApiTest.php` (canary)
- `src/Controller/InternalApi/` — endpoint controllers + `InternalApiJsonBody` helper
- `config/packages/security.php` — `internal_api` firewall + `^/internal-api/` access_control rule
- `tests/Security/InternalApiAuthenticatorTest.php` — auth tests
- `src/Entity/PuzzleMergeAudit.php` + `src/Services/PuzzleMergeSnapshotBuilder.php` — merge audit trail
- `src/Query/GetPuzzleMergeReviewQueue.php` — review queue read model
- `src/Services/ManufacturerMerger.php` — the one brand merge (also used by the approval queue)
- `src/Controller/InternalApi/InternalApiInput.php` — field-by-field body reader collecting every field error (400 with `errors`)
- `src/Controller/InternalApi/CompetitionInput.php`, `RoundInput.php` — competition / round fields onto the web forms' data objects
- `src/Query/GetAdminCompetitions.php`, `src/Query/GetAdminPuzzles.php` + `src/Results/Admin*.php` — the competition read model (everything, unapproved too)
- `src/Services/CompetitionSlugGenerator.php` — competition and series slugs (generated or explicit + uniqueness), shared with the web forms' handlers and their "URL" field (`CompetitionUrlField`)
- `src/Message/SetCompetitionRoundPuzzles.php`, `src/Message/SetCompetitionPuzzles.php`, `src/Message/AddApprovedPuzzle.php` (+ handlers) — the writes no form had
- `src/EventSubscriber/InternalApiErrorResponseSubscriber.php` — JSON refusals
- `src/EventSubscriber/InternalApiAuditSubscriber.php` — the audit log (channel `internal_api_audit`)
- `tests/Controller/InternalApi/*InternalApiTest.php` — functional tests of the competition, round, puzzle, organization, series, draft and move endpoints (`RestructureWalkThroughInternalApiTest` = the restructuring example)
- `src/Controller/InternalApi/OrganizationInput.php`, `SeriesInput.php` — organization / series fields onto the web forms' data objects
- `src/Query/GetAdminOrganizations.php`, `src/Query/GetAdminSeries.php` + `src/Results/AdminOrganization*.php`, `AdminSeries*.php` — the organization and series read models (everything, drafts and unapproved too)
- `src/Message/MoveEventToSeries.php`, `MoveRoundToCompetition.php`, `CreateOrganizationFromSeries.php` (+ handlers) — the restructuring tools (also the web pages `move_edition`, `move_competition_round`, `create_organization_from_series`)
- `src/Services/Restructuring/EventUrlRedirects.php`, `src/Query/GetEventUrlRedirect.php`, `src/EventSubscriber/EventUrlRedirectSubscriber.php` — old event addresses answer 301 after a move
- `src/EventSubscriber/ManufacturerSlugRedirectSubscriber.php` — merged slugs answer 301
- `src/Entity/PuzzleImageAnalysis.php`, `src/Value/ImageAnalyzer.php`, `src/Value/PuzzleImageFingerprint.php`, `src/Value/PuzzleImageAnalysisInput.php` — image analyses: storage, analyzers, which picture, the checks of a push
- `src/Message/RecordPuzzleImageAnalysis.php`, `RecordPuzzleImageAnalyses.php` (+ handlers), `src/Services/PuzzleImageAnalysisRecorder.php` — storing them (one rule for both)
- `src/Query/GetPuzzleImagesForAnalysis.php` (the work list), `src/Query/GetPuzzleImageAnalyses.php` (reading them back, for later pages too)
- `src/Controller/InternalApi/*PuzzleTag*Controller.php` + `PuzzleTagsJson.php`, `src/Query/GetPuzzleTags.php`, `src/Message/CorrectPuzzleTag.php` / `RemovePuzzleTagCorrection.php` / `RefreshPuzzleTags.php` (+ handlers), `src/Services/PuzzleTags/PuzzleTagWriter.php` - puzzle tags and their corrections; `tests/Controller/InternalApi/PuzzleTagsInternalApiTest.php`
- `src/Entity/PuzzleDifficultyEstimate.php`, `PuzzleDifficultyEstimateModel.php`, `src/Value/PuzzleDifficultyEstimateInput.php`, `PuzzleDifficultyEstimateModelInput.php`, `PuzzleDifficultyEstimateOutcome.php`, `src/Message/RecordPuzzleDifficultyEstimates.php`, `RecordPuzzleDifficultyEstimateModel.php` (+ handlers), `src/Query/GetPuzzleDifficultyLabels.php`, `GetPuzzleDifficultyEstimates.php` (the app's read side), `GetPuzzleDifficultyEstimateModel.php` — difficulty labels, estimates and the model record; `tests/Controller/InternalApi/PuzzleDifficultyEstimatesInternalApiTest.php`, `tests/Query/GetPuzzleDifficultyEstimatesTest.php`
- `src/Entity/PuzzleImageAnalysisClaim.php`, `src/Message/ClaimPuzzleImages.php`, `ReleasePuzzleImageClaims.php` (+ handlers) — the workers' claims
- `src/Value/PuzzleChangeRequestSource.php`, `src/Services/ImagePipelineProposalRules.php`, `src/Services/InternalApi/ProposedPuzzleImageInput.php` — change proposals with a picture and the image pipeline's metadata
- `src/Query/GetChangeRequestsForInternalApi.php` + `src/Controller/InternalApi/ListPuzzleChangeRequestsController.php` — the change request list
- `src/Services/PuzzleOriginalImageArchive.php` — the `originals/` archive copy before an image pipeline picture is approved
- `tests/Controller/InternalApi/PuzzleChangeRequestPipelineInternalApiTest.php` — the pipeline's proposals, the list, decision notes, the archive
- `src/Controller/InternalApi/*League*Controller.php` + `LeagueApiRefusal.php` (league exceptions → `code`), `LeagueApiBody.php`, `LeagueApiFields.php`, `LeagueOrganiserJson.php`, `LeaguePuzzlesJson.php`; `src/Services/InternalApi/LeagueApiReader.php`, `LeagueRulesInput.php` (rules + J20 codes, the strategies list), `LeagueRosterApi.php`; `src/Query/GetInternalApiLeagues.php`; `src/Services/Api/LeagueValueText.php` — leagues; `tests/Controller/InternalApi/LeaguesInternalApiTest.php`
