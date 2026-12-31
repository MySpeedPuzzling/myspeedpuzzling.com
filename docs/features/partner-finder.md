# Partner finder (pairs and teams)

Feature request: https://myspeedpuzzling.com/en/feature-requests/019e6d4a-d7c7-735d-a003-4d7c69e98ebd · issue #283 ·
proposal with mockups: https://claude.ai/artifact/6iA6NVEmPFCbe5jfSaeBq6

Puzzlers going to an in-person event list themselves as looking for a pair partner, a team, or more people for their
group. Others browse the listings of that event, filter them (kind, country, "good at"), and send "I'd like to puzzle with
you". The listed puzzler gets an in-app notification and an e-mail naming who it is; nobody's e-mail address is ever
shared, a reply opens a chat. **Free for everyone**; members see more about speed.

## Summary (as built)

The whole feature in one paragraph (moved here from `.claude/rules/features/events.md`, 2026-12-19); the sections below
hold the details.

free for everyone: puzzlers going to an in-person event list themselves (`partner_listing`: on my own / a group of N, looking for a pair and/or a team or "need M more", preset "Good at" chips `PartnerStrength` ≤ 4 + ≤ 5 custom chips (a custom chip folding equal to a preset label in any locale becomes the preset, `PartnerStrengthNormalizer`), languages, goal, note ≤ 200). Eligibility = one rule `PartnerFinderEligibility::SQL_QUALIFIES` (the marketplace rule + has a slug + a duo/team round or no rounds; PHP pre-check `mightQualify()` pinned against it). Listing marks you going on plain events (`PartnerFinderAttendance` = the shared self-join `CompetitionSelfJoin`, never takes anyone off the organiser's list; managed registration: no spot needed). Pages `event_partners` / `edition_partners` (one listings statement, guests a teaser only, `noindex`), gate `partner_finder` (`/en/partner-finder`, footer link, 1 statement), event page card `_partner_card.html.twig` (4 states, `HintType::PartnerFinderCard`, signed-in +1 statement) + "Find a partner (N)" button, `/en/events` tag rides on `GetEventGoingCounts`. "I'd like to puzzle with you" = `partner_request` → notification + async e-mail naming the sender (`player.partner_finder_emails`, one-click unsubscribe), the owner's Reply opens an accepted chat (`StartConversation::$partnerRequestId`, checked in the handler); blocks hide listings both ways and a block is silent. Auto-close on leaving + cron `myspeedpuzzling:close-partner-listings` (event over, entered in a pair/team entry). Phase 2: "Found my partner" may name who (`PartnerTeamUpCandidates` = exchanged a request, still listed) → `PartnerTeamedUp` asks them to close theirs (never closed for them), co-member picker (`partner_co_members_controller.js`, newly added told once - `PartnerGroupMember`), "N found a partner here" (event CTE), daily `myspeedpuzzling:remind-partner-listings` = "Still looking?" once per listing, event in 2-14 days and listing ≥ 5 days old (`reminded_at`)

## Jan's decisions (2026-10-22, don't re-litigate)

| # | Decision |
|---|---|
| D1 | A listing answers two questions: **"I am"** on my own / a group of N (optional registered co-members) and **"Looking for"** a pair partner and/or a team (multi-select). A group says "we need M more". Offered kinds come from the event's rounds (`competition_round.category` duo → pair, team → team, `team_size` shown); an event without rounds offers both; an event whose rounds are all solo has no finder. |
| D2 | Browsing is open. **Listing marks you going in the same step** (plain events). Events with managed registration: listing allowed **without a spot** (pairs often can't register without a partner) - the row shows "Registered" / "Not registered yet"; waitlisted may list. Sending a request also marks the sender going on plain events. Leaving the event closes the listing. |
| D3 | "Good at" = preset chips (`PartnerStrength`, translated, ≤ 4) **plus up to 5 custom chips** (≤ 30 chars, shown as typed, never translated, dedup by `SearchText::fold()`; a custom chip folding equal to a preset label in any of the 6 locales becomes that preset). Custom chips on ≥ 2 open listings of the event join the filter row. Plus languages (≤ 4 ISO 639-1 codes), goal (`PartnerGoal`), one note ≤ 200. |
| D4 | Signed-in viewers see the median 500 (else median 1000; best times until 2026-10-22, Jan: a median reads a typical pace) + puzzles solved (`community_player_stats`) + MSP rating when on the ladder. **Members** also see the skill tier, a "Similar to you / Faster / Slower" badge and the "Closest to my speed" sort. Ranking opt-out = no rating, no tier. Non-members see the locked tier chip. |
| D5 | Guests see a **teaser** only (counts per kind, flags per country, faces) + "Sign in to see who". Signed-in see every listing. Page `noindex`, not in the sitemap. Private players may list: name, flag and listing shown, no stats, no profile link (unless `PrivateProfileAccess` reveals them). Blocks hide both ways. |
| D6 | "I'd like to puzzle with you" = a `partner_request` (kind + optional note ≤ 200) → in-app notification + **async** e-mail naming who. The receiver's **Reply** starts a conversation from their side (works with direct messages off). The sender only ever sees "Sent". One request per listing per sender; rate limiter 10/day; silent when blocked (the sender still sees "Sent"). New switch `player.partner_finder_emails` (default on) with signed one-click unsubscribe. |
| D7 | "Found my partner" closes the listing (a group with `needed > 1` counts down instead). "Remove" and "Found my partner" without a name have Undo ([undo.md](undo.md)). Auto-close: leaving the event, the event over (daily cron), being entered in a pair/team entry of the event. |
| D8 | The event page card is dismissed **once for good** (`HintType::PartnerFinderCard`); the "Find a partner (N)" button always stays. No card for a listed player (status line instead) or a player already in a pair/team entry. |
| D9 | After "I'm going": the marketplace "What I bring" picker keeps priority; everybody else gets the partner card in other words (the `EventJustJoined` flash). |
| Perf | Jan: "keep in mind the performance" - budgets below are pinned by tests. |

## Data model

`partner_listing` (`Entity\PartnerListing`)

| column | type | notes |
|---|---|---|
| id | uuid | UUIDv7, client-generated in the form (a resend is a no-op) |
| competition_id | uuid FK → competition, CASCADE | one-time event or series edition |
| player_id | uuid FK → player, CASCADE | |
| group_size | smallint | 1 = on my own, 2..20 = a group |
| looking_for | jsonb | list of `PartnerKind` values (`pair`, `team`), ≥ 1 |
| needed | smallint null | groups only: how many more people |
| co_member_ids | jsonb | registered players in the group (≤ group_size - 1) |
| goal | string null | `PartnerGoal`: `top_result` / `either` / `fun_first` |
| strengths | jsonb | `PartnerStrength` values, ≤ 4 |
| custom_strengths | jsonb | strings, ≤ 5, each ≤ 30 |
| languages | jsonb | ISO 639-1 codes, ≤ 4 |
| note | varchar(200) null | |
| created_at, updated_at | timestamptz | |
| closed_at | timestamptz null | null = open |
| closed_reason | string null | `PartnerListingClosedReason`: `found` / `withdrawn` / `not_going` / `event_over` / `entered` |

`partner_request` (`Entity\PartnerRequest`): id, listing_id (CASCADE), from_player_id (CASCADE), kind (`PartnerKind`),
note varchar(200) null, created_at, replied_at null. Unique `(listing_id, from_player_id)`.

`notification.target_partner_request_id` (CASCADE) + `NotificationType::PartnerRequest`, actor = the sender.
`player.partner_finder_emails` bool default true.

Indexes (custom, `docs/database-indexes.md`): `custom_partner_listing_one_open` unique `(competition_id, player_id) WHERE
closed_at IS NULL`; `custom_partner_listing_open_by_event` `(competition_id) WHERE closed_at IS NULL`;
`partner_request (from_player_id, created_at)`.

## Shared names (the contract between the parts)

- Values: `PartnerKind`, `PartnerGoal`, `PartnerStrength`, `PartnerListingClosedReason`.
- Eligibility: `Query\PartnerFinderEligibility` - `SQL_QUALIFIES` (in person, dated, not over, publicly visible incl.
  drafts rule - built on `GetMarketplaceEvents::SQL_QUALIFIES`) + has a slug (the finder pages live under it) + "offers
  pair or team" (`EXISTS` duo/team round, or no rounds at all); `qualifyingOffer(competitionId)`; PHP pre-check
  `mightQualify(...)` that needs no query (like `JoinCompetitionController::mightBeMarketplaceEvent`), pinned by a test
  against the SQL.
- Going: `Services\PartnerFinder\PartnerFinderAttendance::ensureGoing(Competition, Player)` - plain events: the same
  effect as `JoinCompetitionHandler` self-join (shared code, no nested dispatch); managed registration: nothing. Callers
  are `SerializedByLock` on `CompetitionParticipantsLock`.
- In a pair/team entry: `PartnerFinderEligibility::sqlPlayerEntered($competitionIdSql, $playerIdSql)` = EXISTS a
  not-deleted `competition_participant` of the player in the competition with a `competition_participant_round.team_id`.
- Strengths: `Services\PartnerFinder\PartnerStrengthNormalizer::normalize(list<string> $presets, list<string> $custom)`
  → `PartnerStrengthsNormalized` (throws `Exceptions\PartnerListingInvalid`), label lookup in
  `PartnerStrengthCatalogue` (all 6 locales, built lazily once per process, `ResetInterface` not needed - deterministic).
- Routes (all 6 locales):
  - `event_partners` `/en/events/{slug}/partners` and `edition_partners` `/en/series/{seriesSlug}/{editionSlug}/partners`
    (slug + edition redirect + draft rules like the round results pages)
  - `partner_listing_form` GET/POST `/en/partners/{competitionId}/list-me` (modal on `Turbo-Frame: modal-frame`, else page)
  - `partner_listing_close` POST `/en/partners/listing/{listingId}/close` (`reason` = found / withdrawn)
  - `partner_request_send` POST `/en/partners/listing/{listingId}/request`
  - `partner_request_reply` POST `/en/partners/request/{requestId}/reply`
  - `partner_finder_emails_unsubscribe` (signed, one click, like `digest_emails_unsubscribe`)
- CSRF: stateless tokens `partner_listing`, `partner_request`.
- Translations: `messages` → `partner_finder.page.*`, `partner_finder.form.*`, `partner_finder.listing.*` (part A),
  `partner_finder.card.*`, `partner_finder.events_tag.*` (part B), `partner_finder.request.*`,
  `partner_finder.notification.*`, `partner_finder.settings.*` (part C), `partner_finder.gate.*` (part D), `partner_finder.strength.*`,
  `partner_finder.goal.*`, `partner_finder.kind.*` (foundation); `emails` → `partner_request.*` (part C). Build in
  English; all 6 locales at the end.
- Styles: `assets/styles/_partner-finder.scss` (page + listing, part A), `assets/styles/_partner-finder-card.scss`
  (event page card, part B), both imported from `app.scss` by the foundation.

## Performance budgets (pinned by tests)

| Surface | Guest | Signed-in |
|---|---|---|
| `/en/events` | +0 (`listing_count` column on `GetEventGoingCounts`) | +0 |
| event / edition page, cannot qualify (PHP pre-check) | +0 | +0 |
| event / edition page, qualifying | +0 (plain "Find a partner" link, no count) | ≤ +1 (`GetPartnerCardData`: count, faces, own listing, entered) - hint dismissed rides on `IsHintDismissed::dismissedAmong` |
| finder page | 1 teaser statement + the event load | exactly 1 listings statement + the event load |
| gate page `/en/partner-finder` (+ its `?event=` redirect) | exactly 1 | 1 + what every signed-in request loads |

The listings statement: CTE of open listings for the event with `HiddenPlayers::sqlExclude()` and
`PrivateProfileAccess::sqlIsPrivate()` inside, `LIMIT 100` newest first, then primary-key joins to
`community_player_stats`, `player_elo` (500 pieces), `player_skill` (members only, else NULL in SQL), and an `EXISTS` on
`partner_request` for the viewer's "sent". Filtering, sorting and the custom filter chips run over the loaded rows (PHP +
one Stimulus controller) - no further statements. E-mails are sent by an async message, never in the request.
Pair/team result counts per puzzler are **phase 2** (they need precomputed columns on `community_player_stats`).

## Delivery (who owns what)

- **Foundation**: entities, values, repositories, migration + custom indexes, `PartnerFinderEligibility`,
  `PartnerFinderAttendance`, strength normalizer + catalogue, `HintType`/`NotificationType` cases, `player` column,
  shared fixtures, empty SCSS partials, the `partner_finder.strength|goal|kind` copy.
- **Part A - listing + finder page**: `ListForPartner`, `EditPartnerListing`, `ClosePartnerListing` (+ group countdown),
  `GetPartnerListings` (listings + teaser), finder controllers/templates, listing form (modal), `partner_finder_controller.js`
  (filter/sort rows), `partner_strengths_controller.js`, country select options from loaded rows, canaries + coverage +
  `PartnerFinderQueryBudgetTest`. Renders the request button posting to `partner_request_send` and the Sent state.
- **Part B - event pages + agenda**: card `templates/event_parts/_partner_card.html.twig` (4 states), "Find a partner (N)"
  button, `GetPartnerCardData`, `listing_count` on `GetEventGoingCounts` + `RowTagType::PartnerListings`, `afterJoin()`
  flash, `HintType` dismissal, detail/events budget tests.
- **Part C - contact + lifecycle**: `SendPartnerRequest`, async `SendPartnerRequestEmail`, notification type rendering,
  e-mail template + unsubscribe + settings switch, rate limiter `partner_request`, `ReplyToPartnerRequest` +
  `StartConversation` bypass (`partnerRequestId`, ownership checked in the handler), close on `LeaveCompetition`, cron
  `myspeedpuzzling:close-partner-listings` (event over + entered).

## Phase 2 (Jan, 2026-10-23)

Built: "Close yours too?" (+ its e-mail), the reminder two weeks before the event, the "found a partner here" count, the
co-member picker, the "N looking for a partner" link in "Your events" - see "Phase 2 as built". Skipped by Jan: pair/team
result counts on the cards, a finder across events ("you are always looking for a specific event"), API v1 access.

## Foundation as built (2026-10-22)

What the parts can rely on. Migration `Version20261022172651`; fixtures in `.claude/fixtures.md` "Partner finder".

**Values** (`src/Value/`): `PartnerKind` (`pair`, `team`; `fromRoundCategory(RoundCategory): ?self` - solo → null;
`translationKey()`), `PartnerGoal` (`top_result`, `either`, `fun_first`; `translationKey()`), `PartnerStrength` (10 cases;
`translationKey()` = `partner_finder.strength.<value>`), `PartnerListingClosedReason` (`found`, `withdrawn`, `not_going`,
`event_over`, `entered`). `HintType::PartnerFinderCard`, `NotificationType::PartnerRequest`.

**Entities**
- `PartnerListing` - constructor `(UuidInterface $id, Competition $competition, Player $player, int $groupSize,
  list<PartnerKind> $lookingFor, ?int $needed, list<string> $coMemberIds, ?PartnerGoal $goal,
  PartnerStrengthsNormalized $strengths, list<string> $languages, ?string $note, DateTimeImmutable $createdAt)`;
  `edit(` same values from `$groupSize` to `$note`, `DateTimeImmutable $now)`; `close(PartnerListingClosedReason, $now)`
  (closing a closed listing keeps the first reason); `reduceNeeded($now)` (a group with `needed > 1` counts down, anything
  else closes as `found` - this is "Found my partner"); `isOpen()`, `isGroup()`; typed getters `lookingFor()`,
  `strengths()`, `customStrengths()`, `languages()`, `coMemberIds()`; public read-only props `groupSize`, `needed`, `goal`,
  `note`, `createdAt`, `updatedAt`, `closedAt`, `closedReason`. Constants `GROUP_SIZE_MAX` (20), `MAX_LANGUAGES` (4),
  `NOTE_MAX_LENGTH` (200).
  Rules checked in the entity (before anything changes, throws `PartnerListingInvalid`): group size 1..20; ≥ 1 kind; **a
  group (≥ 2) never looks for a pair**; on my own → `needed` null, a group → `needed` ≥ 1 and `groupSize + needed` ≤ 20;
  co-members valid UUIDs, lower-cased, deduplicated, the player himself dropped, ≤ `groupSize - 1`; languages
  `/^[a-z]{2}$/` after trim + lower case, deduplicated, ≤ 4; note trimmed, `''` → null, ≤ 200; ≤ 4 presets / ≤ 5 customs.
  **Not** checked there (the handler's job): the event offers the kinds (`PartnerFinderEligibility`), co-members exist /
  are not blocked, language codes are real ISO 639-1 codes.
- `PartnerRequest` - `(UuidInterface $id, PartnerListing $listing, Player $fromPlayer, PartnerKind $kind, ?string $note,
  DateTimeImmutable $createdAt)` (note trimmed, `''` → null, > 200 = `InvalidArgumentException` - validate in the form);
  `markReplied($now)` (keeps the first moment), `isReplied()`. Unique `partner_request_listing_sender_unique`
  (listing_id, from_player_id); the per-sender index is a normal Doctrine index `partner_request_sender_created`
  (from_player_id, created_at), not a custom one.
- `Notification::$targetPartnerRequest` (CASCADE), `Player::$partnerFinderEmails` + `changePartnerFinderEmails(bool)`.
- Timestamps are `DATETIME_IMMUTABLE` (timestamp without time zone, UTC) like every other entity, not timestamptz.

**Repositories**: `PartnerListingRepository::save()`, `get(string): PartnerListing` (throws `PartnerListingNotFound`,
404), `findOpenFor(string $competitionId, string $playerId): ?PartnerListing`. `PartnerRequestRepository::save()`,
`get(string): PartnerRequest` (throws `PartnerRequestNotFound`, 404), `findFor(string $listingId, string $fromPlayerId):
?PartnerRequest`. Persist only.

**`Exceptions\PartnerListingInvalid`** (extends `UnprocessableEntityHttpException`, 422): `$field` (one of `FIELD_STRENGTHS`,
`FIELD_CUSTOM_STRENGTHS`, `FIELD_GROUP_SIZE`, `FIELD_NEEDED`, `FIELD_LOOKING_FOR`, `FIELD_CO_MEMBERS`, `FIELD_LANGUAGES`,
`FIELD_NOTE`), `$translationKey` (`partner_finder.invalid.*`, all 6 locales), `$translationParameters`,
`trans(TranslatorInterface)`. Attach it to the form field named by `$field`.

**`Query\PartnerFinderEligibility`**
- `SQL_QUALIFIES` = `GetMarketplaceEvents::SQL_QUALIFIES` AND `SQL_HAS_SLUG` (`c.slug IS NOT NULL` - an old event without a
  slug has no finder, so `PartnerFinderUrls::finder()/event()` never meet a null slug) AND `SQL_OFFERS_PAIR_OR_TEAM`
  (aliases `c` + `cs` LEFT JOINed on `cs.id = c.series_id`; binds `:marketplace_today` - pass `todayParameter()`).
- `todayParameter(): array{marketplace_today: string}`
- `static sqlPlayerEntered(string $competitionIdSql, string $playerIdSql): string` - `EXISTS` a not deleted
  `competition_participant` of the player with a `competition_participant_round.team_id IS NOT NULL`.
- `mightQualify(CompetitionEvent $competition, list<RoundCategory> $roundCategories): bool` - no query; false = never a
  finder (online, undated, slugless, over, draft, rejected, unapproved one-time event, all rounds solo). The event pages already
  load their rounds (`EditionRoundDetail::$category`). Pinned against the SQL by `PartnerFinderEligibilityTest`.
- `qualifyingOffer(string $competitionId): ?Results\PartnerFinderOffer` - what the rounds offer, null = no finder (the
  foundation's `qualifies()` / `offeredKinds()` had no caller and were removed).
- `Results\PartnerFinderOffer`: `list<PartnerKind> $kinds` (PartnerKind order), `?int $teamSize` (largest `team_size` of the
  team rounds, null when none set or no team kind), `offersAny()`, `offers(PartnerKind)`, static
  `fromRoundCategories(list<RoundCategory>, ?int $teamSize = null)` ([] = no rounds = both kinds).

**Going**: `Services\PartnerFinder\PartnerFinderAttendance::ensureGoing(Competition, Player): bool` (true = made going
now). Managed registration → nothing; **already connected to any row of the event (own or the organiser's) → nothing**
(unlike "I'm going", which lets an organiser's row go - we never take a player off the organiser's list). Otherwise exactly
JoinCompetitionHandler's self-join: the shared code is `Services\CompetitionSelfJoin` (`takeOwnRow()`, `handOwnLink()`,
`releaseOtherParticipants()`), which `JoinCompetitionHandler` now calls too. The caller checks eligibility (visibility
included) first. `SerializedByLockMessagesTest` detects `PartnerFinderAttendance` as a participant writer: every message
whose handler uses it must be `SerializedByLock` with `CompetitionParticipantsLock::key($this->competitionId)` and have a
`competitionId` property. Whether somebody is going: `GetMarketplaceEvents::isPlayerGoing()` / `sqlPlayerGoing()`.

**Strengths**: `Services\PartnerFinder\PartnerStrengthNormalizer::normalize(list<string> $presets, list<string> $custom):
Results\PartnerStrengthsNormalized` (`list<PartnerStrength> $presets`, `list<string> $custom`, `presetValues()`, constants
`MAX_PRESETS` 4, `MAX_CUSTOM` 5, `MAX_CUSTOM_LENGTH` 30). Presets are enum values (unknown → invalid); customs: whitespace
collapsed + trimmed, empty dropped, `<` `>` or control/format characters → invalid, > 30 characters → invalid, a label of
any locale or the value (also with `_` as a space) → that preset (appended after the picked ones, once), deduplicated by
`SearchText::fold()` keeping the first spelling; over the limits → invalid. `PartnerStrengthCatalogue::find(string):
?PartnerStrength` (lazy, once per process; loads all 6 catalogues - ~23 MB without opcache, shared memory with it).

**Translations**: each locale file ends with a `partner_finder:` block with one comment line per part - add your subtrees
right below your own line. Foundation keys: `strength.*`, `goal.*`, `kind.*` (Pair / Team), `invalid.*`.

**Styles**: `assets/styles/_partner-finder.scss` (part A), `_partner-finder-card.scss` (part B), imported after the
event-detail partials in `app.scss`.

## Part B as built (2026-10-22)

**Agenda.** `GetEventGoingCounts::forCompetitions()` now returns `Results\EventsPage\EventCounts` (`going`,
`partnerListings`, lower-case competition id => count, only non-zero) from the same one statement (two grouped counts
`FULL JOIN … USING (competition_id)`; the listings side reads only open rows of the asked events). The events page, the
series page and the organization page pass `partnerListingCounts` through their builders to `EventRowFactory`, which adds
`RowTagType::PartnerListings` after `GoingCount` on coming in-person rows with a count > 0 ("6 looking for a partner",
key `partner_finder.events_tag.looking`, the label kind `partner`). Statement counts unchanged
(`EventsPageQueryBudgetTest` untouched and green).

**Event / edition page.** `Services\PartnerFinder\PartnerFinderCardResolver::forEventPage()` (both detail controllers,
template variable `partner_finder`: `null|Results\PartnerFinderCard`):
- not public or `PartnerFinderEligibility::mightQualify()` false → null, no query, no button, no card;
- guest → card object without data: the plain "Find a partner" link, no count, no query;
- signed in → `Query\GetPartnerCardData::forViewer()` - ONE statement: open listings count and up to 4 faces newest first,
  both **agreeing with the finder page**: listers hidden both ways (`HiddenPlayers::sqlExclude()` + "the lister blocks
  the viewer", inside the limited subquery) - otherwise a blocked viewer would see the blocker's face and a count one
  higher than the page's rows; private players hidden from the viewer are counted but get no face
  (`PrivateProfileAccess::sqlIsPrivate()`), never the viewer. Only the agenda tag on `/en/events`
  (`GetEventGoingCounts`) stays an unfiltered aggregate, like "N going"; the viewer's
  own open listing (kinds, group size, needed, requests received minus hidden senders), `sqlPlayerEntered()`, and the
  closed card (`EXISTS` on `dismissed_hint` for `HintType::PartnerFinderCard` - the pages had no `IsHintDismissed` call
  to share). `SQL_QUALIFIES` in the `WHERE`: null = no finder at all.
- `PartnerFinderCardResolver::stateFor()` → `Value\PartnerCardState`: `Listed` (own open listing, status line, not
  closable, also after closing the card) · `Invite` (going, or any state of a managed registration; other words =
  `EventJustJoined` flash) · `Browse` (not going, somebody listed) · null (guest, in a pair/team entry, card closed, not
  going and nobody listed).
- Templates: `event_parts/_partner_finder_button.html.twig` (in Taking part, right after "I'm going"; badge with the count
  when > 0) and `event_parts/_partner_card.html.twig` (at the end of the Taking part section, i.e. directly under the
  button and above the marketplace card: the card continues "I'm going", the marketplace card is about what to buy there).
  Close × = `dismiss_hint_controller.js` with `partner_finder_card`. "List me" opens `partner_listing_form` in
  `modal-frame`; "See who's looking" and "Manage" go to the finder page.
- The `EventJustJoined` flash is taken once per page (`$justJoined`) and passed to both cards; `afterJoin()` unchanged
  (every finder event is a marketplace event, so the flash is set; the picker redirect keeps priority). Both cards
  change their words after "I'm going", none gets a colour. The card is the shared notice (`_notice.html.twig`, a tip with a
  heading), "listed" a `_status_line.html.twig`, the faces `_face_stack.html.twig` as on the marketplace card.

**Budgets (measured, pinned in `DetailPagesQueryBudgetTest`).** Hilltop (in person, a pairs round = a finder): guest 12
(unchanged), player / organiser / creator 19 → **20**. Season One (online) unchanged 12 / 19. New
`testThePartnerFinderCostsOneStatementForAPlayerOnly`: Partner Finder Open costs a player exactly one statement more than
the same page with solo rounds only, a guest the same.

**Links.** The button and the card link to part A's `event_partners` / `edition_partners` and `partner_listing_form`
(the merge guards from the parallel build are gone).

**Tests.** `GetPartnerCardDataTest`, `PartnerFinderCardResolverTest` (states, wording keys), `PartnerFinderCardTest`
(guest link, browse, listed, group, highlighted after "I'm going", closed card), `GetEventGoingCountsTest` (listing
counts), `EventsPageBuilderTest::testPartnerListingsTagFollowsTheGoingCountOnInPersonEvents`,
`BlocklistCanaryTest::testBlockedPlayerIsNoFaceOnThePartnerCard`. `DraftVisibilityCoverageTest` accepts
`PartnerFinderEligibility::SQL_QUALIFIES` as a decision (it embeds the marketplace rule) - part A's listings query
benefits too. Copy in all 6 locales (`partner_finder.card.*`, `partner_finder.events_tag.*`).

## Part A as built (2026-10-22)

**Routes** (`src/Controller/PartnerFinder/`): `event_partners` (`EventPartnersController`; an edition's slug 301s to
`edition_partners`) and `edition_partners` (`EditionPartnersController`) in all 6 locales (cs `…/partaci`, es
`…/companeros`, fr `…/partenaires`, de `…/partner`, en/ja `…/partners`), GET only, sharing
`AbstractPartnerFinderPageController::renderFinder()`; a draft is a `DraftNotVisible` 404 for everybody (its team too -
it has no finder), an event without a finder `PartnerFinderNotAvailable` (404); `X-Robots-Tag: noindex` + `noindex,
follow`. `partner_listing_form` GET/POST `/{_locale}/partners/{competitionId}/list-me` (`PartnerListingFormController`:
modal on `Turbo-Frame: modal-frame` → success = close + `refresh` stream with the flash; full page → 303 to the finder;
`PartnerListingInvalid` → error on the field it names, 422). `partner_listing_close` POST
`/{_locale}/partners/listing/{listingId}/close` (`ClosePartnerListingController`, stateless CSRF `partner_listing`,
`reason` = `found` | anything else = withdrawn, `return` validated by `ReturnUrl`, PRG with a flash). URLs of an event's
finder/page: `Services\PartnerFinder\PartnerFinderUrls`.

**Messages**: `ListForPartner` (`SerializedByLock` on `CompetitionParticipantsLock::key($competitionId)`; calls
`PartnerFinderAttendance::ensureGoing()` after saving), `EditPartnerListing` (`coMemberIds: null` = keep),
`ClosePartnerListing` (owner only, `found` → `reduceNeeded()`, `withdrawn` → `close()`). Checks before anything changes,
shared in `Services\PartnerFinder\PartnerListingRules`: the event qualifies (`qualifyingOffer()`), every kind is offered
(else `PartnerListingInvalid::lookingFor()` - the form offers only the event's kinds), strengths
(`PartnerStrengthNormalizer`), co-members (`Query\GetAllowedPartnerCoMembers`: exist, no block either way, public or
the lister on their allow list - else `FIELD_CO_MEMBERS`), languages (`Symfony\Component\Intl\Languages::exists()`, two
letters). **Decisions**: the same listing id again = no-op (a resent form); "List me" with another id while an open
listing exists **edits the open one** (two tabs, an old form - the newest values win) instead of failing on the unique
index; the id of the player's own listing **closed meanwhile** (an edit form posted after "Found my partner" in another
tab or an auto-close) lists them afresh with a **new id** - the old one stays closed with its reason, and "You're
listed" is true. Both throw `PartnerListingInvalid` (unwrapped by `UnwrapHttpExceptionMiddleware`) - catch it directly.

**Read model** `Query\GetPartnerListings` (statement counts pinned by `PartnerFinderQueryBudgetTest`: guest 2 = the event
by slug + the teaser; signed in 6 = the event + the listings + the 4 statements of every signed-in request):
- `forEvent(string $competitionId, string $viewerId, bool $viewerIsMember): ?Results\PartnerListings` - ONE statement:
  `event` CTE (`PartnerFinderEligibility::SQL_QUALIFIES` + the rounds' categories/team size) → `listing` CTE (open,
  `HiddenPlayers::sqlExclude()` + "the lister blocks the viewer", `PrivateProfileAccess::sqlIsPrivate()` as
  `private_to_viewer` - never for the viewer's own row nor the viewer as a co-member -, own first then newest, `LIMIT 100`, `COUNT(*) OVER ()` = `totalOpen`) → joins
  `community_player_stats` (median 500/1000 = `median500_seconds`/`median1000_seconds`, every solo attempt, suspicious left out, written by the 15-min community stats cron; solved - NULL for a masked private player), `player_elo` 500 (NULL when opted
  out), `player_skill` 500 **only for members** (else `NULL` and the table is not joined), registered (the going rule,
  managed registration only), `sent` (EXISTS), `requests_count` (own row only), co-members as JSON (masked/blocked left
  out), the viewer's own median 500. null = no finder.
- `teaserForEvent(string $competitionId): ?Results\PartnerFinderTeaser` - ONE statement: total, pairs / teams (on their
  own), groups, per country, 8 newest faces (avatar only when public). No names, notes or links reach guest HTML.
- `Results\PartnerListings`: `others()`, `ownRow()`, `isCapped()`, `kindCounts()`, `countryCounts()`,
  `strengthFilters()` (presets at least one other listing has, in `PartnerStrength` order + custom chips of ≥ 2 listings
  folded equal, first spelling), `customChipSuggestions()`. `Results\PartnerListingRow::speedComparedTo($viewerMedian500)`
  = `similar` (±10 %) / `faster` / `slower`, `speedDistance()` for "Closest to my speed" - both in PHP, members only.

**Page** (`templates/partner_finder/`): `finder.html.twig` (crumbs, header + "List me", own listing under "Your listing",
`_filters.html.twig`, rows, "Showing the newest 100 of N", privacy line), `_teaser.html.twig`, `_listing_row.html.twig`,
`_listing_action.html.twig` (`<turbo-frame id="partner-listing-{id}">`: own = "N got in touch" + Edit / Found my partner
(Found one more for a group needing > 1) / Remove; others = Going | Registered | Not registered yet + `✓ Sent` or a
`<details>` "I'd like to puzzle with you" panel posting `_token` / `kind` (radios only for two kinds) / `note` (≤ 200) /
`return` to `partner_request_send`). Row data attributes for `assets/controllers/partner_finder_controller.js`:
`data-kinds` (`pair` / `team` on one's own, `group`), `data-country` (lower case), `data-strengths` (preset values +
`c:` + 12 hex of md5 of the folded custom chip - `PartnerListingRow::customKey()`), `data-order` (server order),
`data-median500`, `data-median1000` (median seconds, empty = unknown), `data-distance` (members). The own row carries none (it is
never filtered). Non-members see the tier as the lock (`#membersExclusiveModal`).

**Above the rows** (`_filters.html.twig`, since 2026-12-25 from the shared parts, `docs/design-system/filters.md` "A list filtered in
the browser"): the kind of listing as the shared one-of-a-few switch with its counts - the main question of the page, so it stays in
sight -, then the pills "Country" (only the countries present, with counts) and "Good at" (one at a time) with their sheet, the
count of what is shown now (`role="status"`, said politely) and the order. A filter that cannot take anybody away is not there, and up
to three listings have nothing above them (the own one does not count).
- **"Clear all" sets the switch back to "All" too**, an exception among the switches above a list: the kind takes people away like
  the pills do, and nobody may be left because of it. The order stays. It is still no filter to count: "Filters (1)" and "Nobody fits
  this filter" count the pills alone.
- "Closest to my speed" has the padlock for non-members and opens the members-only window. A member without a typical time of 500
  pieces does not see the line: there is no speed to be close to, and a grey line did not say why.
- The filters are not in the address (`docs/TODO.md`).

**Form** `FormType\PartnerListingFormType` / `FormData\PartnerListingFormData` + `_listing_form.html.twig` (modal
`_listing_form_modal.html.twig`, page `listing_form.html.twig`): hidden `listingId` (UUIDv7, kept on a 422), "I am" (only
when the event has a team round), group size + "we need" (prefilled `teamSize - 2`), "Looking for" (offered kinds only;
`partner_listing_form_controller.js` turns "a pair partner" off for a group), goal (optional; "Clear selection" on its line takes a chosen one back, a
form without a goal empties the saved one), preset chips (≤ 4), "your own words"
= one comma-separated text input (`partner_strengths_controller.js` makes chips of it; suggestions = the event's chips
from the finder page's `data-partner-finder-custom-chips` + preset labels), languages (TomSelect, ≤ 4, prefilled from
`CountryLanguage` + English), note with counter, consent line (going / managed registration / edit).

**Deviations**: no co-member picker in the form yet (`docs/TODO.md`) - the messages and checks support co-members, an edit
keeps them. Styles only in
`_partner-finder.scss`; it reuses the player card's tier chips (`players-card-chip*`).

## Part C as built (2026-10-22)

**Send** - `partner_request_send` (POST, stateless CSRF `partner_request`, fields `_token`, `kind`, `note`, `return`) →
`SendPartnerRequest` (SerializedByLock on the event's participants lock) → `SendPartnerRequestHandler`. Checked before
anything changes: the lock key is the listing's event, not the sender's own listing, listing open, kind in the listing's
`lookingFor()` **and** offered by the event (`PartnerFinderEligibility::qualifyingOffer()` - null = no finder any more)
→ `Exceptions\PartnerRequestNotPossible` (422). Asked already (unique listing + sender) = done, nothing changes. Then the
rate limiter `partner_request` (10 per sliding day per sender, consumed in the handler so every way in counts; test
override 100000) → `Exceptions\PartnerRequestLimitReached` (429) - counted before the block check, so a blocked sender
hits the limit like anybody else. A block either way (`GetUserBlocks::isBlocked()` both directions) = nothing saved, no
notification, no e-mail, no exception. Otherwise: `PartnerFinderAttendance::ensureGoing()`, the `PartnerRequest`, the
`Notification` (`PartnerRequest`, `targetPartnerRequest`, actor = sender) and `SendPartnerRequestEmail(requestId)` with
`DispatchAfterCurrentBusStamp` (after the commit). The controller answers what was sent in the row itself: "Sent" takes
the place of the form (`_sent_stream.html.twig`), the same bytes whatever was stored. `.limit_reached` and `.not_possible` are about the senders themselves:
from the row's frame they answer 422 and stand above the note, which stays (`partner_finder/_refused_stream.html.twig`; a
redirect drew only the row anew, without the note and without the sentence). `.not_possible` can never be sent from this form, so
it also takes away the button and the line about what they will be told. Without a frame every answer is a flash after a 303 to `return` (`partner_finder.request.flash.sent`, also for a block). The
page itself shows "Sent" from its `EXISTS` on `partner_request`; nothing is stored for a block.

**E-mail** - `SendPartnerRequestEmail` is routed to `async` (`config/packages/messenger.php`, like the digest).
`SendPartnerRequestEmailHandler` reads fresh and skips a gone request/listing, a closed listing, `partner_finder_emails`
off, no account e-mail. `templates/emails/partner_request.html.twig` (`emails` → `partner_request.*`), the receiver's
locale, from `notify@notify.myspeedpuzzling.com`, `X-Transport: notifications` (MailStreamRouting drops a hard-bounced
address on that stream), RFC 8058 `List-Unsubscribe` + `-Post` and a visible "Stop these e-mails". Content: who asks
(name + country always - sending is consent; best 500 else best 1000 + puzzles solved from `GetPlayerCard` only when the
sender's profile is public; languages of the sender's own open listing at the event), the note, "Reply to …" →
`partner_request_reply` (GET page), "Close your listing" → the finder page. Nobody's e-mail address.

**Unsubscribe + settings** - `Services\PartnerFinder\PartnerFinderEmailsUnsubscribeUrl` (signed, never expires) →
`partner_finder_emails_unsubscribe` `/{_locale}/partner-finder-emails/unsubscribe/{playerId}` (GET page, POST switches
off; one-click POST = plain 200) → `ChangePartnerFinderEmails(playerId, enabled)` (its only sender). The edit-profile
"Messaging & Notifications" form has the `partnerFinderEmails` checkbox (`partner_finder.settings.*`), saved by the
form's one message `EditMessagingSettings::$partnerFinderEmails` (null = keep). `PlayerProfile::$partnerFinderEmails` rides on `GetPlayerProfile`.

**Notification** - `GetNotifications` has a `PartnerRequest` branch (+7 NULL columns on every other branch): who asks as
`targetPlayer*` (`PrivateProfileAccess::sqlIsPrivate('actor')` decides only the profile link - the name is always shown),
`HiddenPlayers` on the actor (also in the unread count), kind, note, replied, event name + slugs. Requests received are
bilateral history, filtered by the owner's own blocks only - the same rule on the card's and the finder row's "N got in
touch" and in this list; a sender who blocks the owner later stays there (removing it would be the tell), Reply refuses
neutrally.
`PlayerNotification::isPartnerRequestNotification()`; `notifications.html.twig` row: text, note, "See the listings"
(Twig `partner_finder_url(slug, seriesSlug)`), a Reply / Open chat POST button.

**Reply** - `partner_request_reply` `/{_locale}/partners/request/{requestId}/reply`: GET = the request page for the
listing's owner (404 for anybody else - the e-mail lands here, mail scanners never reply), POST (CSRF `partner_request`)
→ `ReplyToPartnerRequest(requestId, playerId, locale)` → handler: owner only (`PartnerRequestNotFound` otherwise);
checked before anything changes: the replier's messaging muted → `MessagingMuted` (flash `.reply_muted`), a block either
way since the request → `Exceptions\PartnerReplyNotPossible` (no chat; neutral flash `.reply_unavailable`, never why);
then the nested `StartConversation(..., partnerRequestId:)` with `partner_finder.request.reply_message` in the replier's
page language, and only after it `markReplied()`; replying again after the chat exists does nothing → redirect to
`conversation_detail`. Any other failure bubbles (500, Sentry). A failed CSRF check on send / close / reply changes
nothing and says `partner_finder.listing.flash_expired`.
**The bypass**: `StartConversation::$partnerRequestId` (new, last named argument). `StartConversationHandler` loads the
request and throws `PartnerRequestNotFound` unless initiator = listing owner and recipient = request sender; only then
the `allowDirectMessages` check is skipped. The chat is **accepted from the start** (the asker asked first): an existing
accepted conversation is reused (as before), a pending one in either direction is accepted and gets the message,
otherwise a new accepted conversation (Mercure notices, no "conversation request" notification).

**Lifecycle** - `LeaveCompetitionHandler` closes the leaver's open listing of that event (`not_going`, through the
entity, same transaction). Cron `myspeedpuzzling:close-partner-listings` → `CloseFinishedPartnerListings` →
two set-based UPDATEs (genuine bulk, commented): `event_over` = `COALESCE(date_to, date_from)::date < today` (the
`SQL_QUALIFIES` date rule), then `entered` = `PartnerFinderEligibility::sqlPlayerEntered()`. Lily cron line (daily, add
on deploy): `17 3 * * * docker compose exec web php bin/console myspeedpuzzling:close-partner-listings`.

**URLs**: `Services\PartnerFinder\PartnerFinderUrls` (shared with part A): `finder()`, `event()`, and `forCompetition()` /
`forSlugs()` for another locale or an absolute URL (e-mails).

## Part D as built (2026-10-22): the gate page

The page marketing links to: route `partner_finder` (`Controller\PartnerFinder\PartnerFinderGateController`, GET) in all 6
locales - en `/en/partner-finder`, cs `/hledani-partaku`, de `/de/partnersuche`, es `/es/buscar-companero`, fr
`/fr/trouver-un-partenaire`, ja `/ja/パートナー探し`. Indexable (`index, follow` on the bare URL, `noindex, follow` with any
query string), canonical + hreflang from `base.html.twig`, listed in `sitemap-static.xml`. Footer: "Partner finder" with
in Discover, right after Events.

**One statement for everybody**: `Query\GetPartnerFinderEvents::all()` → `Results\PartnerFinderGate` (`list<
Results\PartnerFinderEvent>` = `MarketplaceEvent` + `listingCount`) - every event with `PartnerFinderEligibility::
SQL_QUALIFIES` that has a page (one-time event: its slug; edition: its own and its series' slug), nearest first, the open
listings counted by a correlated `COUNT(*)` on `custom_partner_listing_open_by_event` (an aggregate - nobody's identity,
so no blocklist / private filtering). The controller reads nothing of the viewer, so guest HTML is the same for every
guest and a signed-in player gets the same page (only the layout's own statements on top). Pinned by
`PartnerFinderGateControllerTest::testTheGuestPageCostsOneStatement` (page and redirect = 1).

**Page** (`templates/partner_finder/gate.html.twig`, styles `assets/styles/_partner-finder-gate.scss`): a soft coral hero
(eyebrow, title, lead, "Free for everyone" + "Your e-mail address stays private"), "How it works" in 3 numbered steps,
the picker card, then "Events with people looking" = `PartnerFinderGate::mostLooking(6)` (only events with an open
listing, most first, nearest first on a tie; logo, date, name, place + flag, "N looking for a partner", "See who's looking"),
else an empty-state line inviting to be the first.

**Picker**: a plain `<select name="event">` in a GET form to the same route; each option's text is "Name · date · place"
(the native select without JavaScript) and its `data-data` JSON the row (`name` = `CompetitionReference::displayName()`,
so an edition reads "Series · Edition", `series`, `dates` = `event_dates()`, `place`, `flag` `fi fi-xx`, `logo` thumbnail,
`looking` "N looking" when > 0, `url` = `partner_finder_url()`). `assets/controllers/partner_finder_gate_controller.js` turns it into
a TomSelect (`dataAttr: 'data'` - TomSelect reads it from the option's `dataset`; shipped as `'data-data'` the JSON
stayed one string and the picker found nothing on production, 2026-10-22, now guarded by `TomSelectDataAttrTest` for
every template with `data-data` options; each option = logo (or a calendar tile) · name · coral dates · flag + place ·
"N looking", search over name + series + place - typing a series name finds its editions, so a
series needs no entry of its own; all options, no cap) and opens the picked finder with Turbo `visit()`; it hides the
submit button only once it runs. Without JavaScript `?event=<competition id>` → 302 to that event's finder
(`PartnerFinderUrls::forSlugs()`), an id without a finder (passed meanwhile, a draft, nonsense) renders the page again.

**Tests**: `GetPartnerFinderEventsTest` (qualifying only: drafts, a draft edition, online, past and solo-only events out;
closed listings not counted; nearest first; editions named with their series; `mostLooking()` order),
`PartnerFinderGateControllerTest` (guest page with the fixture event `partner-finder-open` in the picker and the cards,
redirect, no redirect for a draft / nonsense, empty state, signed-in, budget, static sitemap), `DraftCanaryTest` (the
picker never lists a draft edition or an edition of a draft series - Draft Night has solo rounds only, no canary),
`SiteFooterTest` (no New badges since 2026-11-11). Copy in all 6 locales (`partner_finder.gate.*`, footer label `partner_finder.gate.footer_link`).

## Phase 2 as built (2026-10-23)

**"Close yours too?"** Closing with "Found my partner" asks "Who did you team up with?" when there is anybody to name:
`Services\PartnerFinder\PartnerTeamUpCandidates` = the people the owner exchanged an "I'd like to puzzle with you" with
at that event, either way, who still have an open listing there, nobody blocked either way - one SQL rule for the own
row (`GetPartnerListings`, `PartnerListingRow::$teamUpCandidates`, same statement - named even when private, avatar
masked) and the handler's check. The step is a `<details>` panel like the contact one (`_listing_action.html.twig`);
with no candidate the button closes at once as before. `ClosePartnerListing::$teamedUpWith` - each named candidate gets
a `PartnerTeamedUp` notification (actor = the owner, `notification.target_partner_listing_id` = the owner's listing);
anybody else is ignored; each person is told once per listing (a group counting down names the same people again -
`NotificationRepository::hasPartnerListingNotification()`). **Never closed for them** (Jan asked whether it could be automatic): one click by the other
person would silently take somebody's listing down - a mistaken pick, a pair partner who still looks for a team. The
notification says "still listed there? close yours" only while the reader has an open listing at the event
(`partner_reader_listed`, computed in `GetNotifications`) and links to the finder.

**Jan, 2026-10-23: "we can never close someone else's offering"** - only when both agree; so beside the notification
the named player gets an e-mail with "Update my listing" (`SendPartnerTeamedUpEmail`, async after the close; nothing
when their listing closed meanwhile, these e-mails are off or a block stands either way by now). When they close theirs
too, both sides agreed - nothing is ever closed by the other side's click.

**"Your events"** (`/en/events`): an event of the viewer's (going, followed, a followed series' next edition) with people
looking shows "N looking for a partner" linking straight to its finder (`AgendaRow::$partnerFinderUrl` from
`EventUrls::partnerFinder()`, the count rides on the agenda's PartnerListings tag - no query of its own).

**Private and blocked (reviewed 2026-10-23)**: a private player hidden from the viewer shows name and flag only on every
surface - no avatar, code, median, solved count, MSP, tier, similar-speed badge or profile link (finder rows, co-member
chips = "a private puzzler", teaser faces = flag only, event card = no face, notifications = name without picture since
`076f5ba92`, request e-mail = name + country, no numbers). The co-member picker never offers a private player hidden
from the lister (`PersonSuggestion::$isHidden`). Blocks hide both ways everywhere a person is shown or contacted;
counts (gate page, agenda tag, "found here", the reminder's count of newcomers) are aggregates for everybody.

**Co-members** ("a group of N" + who): the form's hidden `coMembers` field (player ids, comma-separated) is filled by
`partner_co_members_controller.js` - TomSelect over the add form's suggestions (`my_co_puzzlers`: favorites first, then
co-puzzlers) and the player search (`player_search_autocomplete?format=co-puzzler`), registered players only, never the
viewer, at most "group size - 1" (shrinking the group drops the last picks). Without JavaScript the field keeps what the
listing has. The picker is always TomSelect's multi mode (it fixes the mode from `maxItems` once - a group of 2 would
start single). An edit checks only newly named co-members (`PartnerListingRules::editedCoMembers()`); one already on
the listing who blocked the lister or went private since drops out quietly instead of making every edit fail. Prefill = `GetAllowedPartnerCoMembers::choices()` (the same rule as the check, no query without ids). Each
newly added co-member gets a `PartnerGroupMember` notification - once, an edit that keeps them tells nobody
(`PartnerGroupMemberNotifier`, players loaded before anything changes).

**"N found a partner here"**: listings closed as `found` at the event, counted in the event CTE of both
`GetPartnerListings` statements (`foundCount` on `PartnerListings` / `PartnerFinderTeaser`) - shown under the page lead
from 1. No extra statement (budget tests unchanged).

**"Still looking?" reminder**: daily `myspeedpuzzling:remind-partner-listings` (lily.srv cron) → `RemindPartnerListings`
picks every open listing not reminded yet whose event still has a finder and starts in 2-14 days and that is at least
5 days old (`RemindPartnerListingsHandler::LAST_DAYS_BEFORE` / `REMIND_DAYS_BEFORE` / `MIN_LISTING_AGE_DAYS` - Jan,
2026-10-26: never "the next day", never in the last two days; a listing made 6 days or less before the event gets none,
7 days before = reminded 2 days before; edits do not restart the 5 days; the first version reminded one listing a day
after it was made); marks `partner_listing.reminded_at` (once per listing, whatever the e-mail
does) and queues `SendPartnerListingReminder` (async). The e-mail (`emails/partner_reminder.html.twig`): event + dates,
"N puzzlers have listed since you did" (`CountNewPartnerListings`, blocks either way left out) or "nobody new", "See
who's looking", "Found your partner already? Close your listing", the partner finder e-mails opt-out
(`player.partner_finder_emails`, one-click unsubscribe). Nothing for a closed listing or a player who switched them off.

**Tests**: `PartnerListingHandlersTest` (only a candidate is told, never closed for them, blocks either way, co-members
told once), `RemindPartnerListingsTest` (the window, once per listing, the e-mail and its count, opt-out, blocks),
`GetPartnerListingsTest` (found count incl. teaser, candidates on the own row only), `GetNotificationsTest` (the new
branch, `partner_reader_listed`, blocked actor left out), `PartnerFinderPagesTest` (co-member through the form +
notification + prefill, the team-up step end to end). Copy in all 6 locales.
