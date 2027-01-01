# Sandbox — sandbox.myspeedpuzzling.com

A public test copy of MySpeedPuzzling: API developers try the API and OAuth2 there, organisers try how an event is
set up, we try features — on made-up players and results, with no effect on anybody real.

The server side (compose stack, crons, secrets, first deploy and seed) lives in the infra repo:
`lily.srv` → `apps/msp-sandbox/README.md`, decision **D88**. This document is the design and the app's part.

## 1. Jan's calls (2026-11-13)

- Host **`sandbox.myspeedpuzzling.com`**.
- **Anyone may use it**, just for testing.
- **It must never be indexed.** Considered: basic auth with a simple password for everyone, or a Cloudflare challenge.
- **No real data, no payments, no effect on real users.** Made-up players may use addresses like
  `test-user+1@myspeedpuzzling.com`.
- **Everybody is a member.** Stripe: switched off, or the Stripe sandbox — both acceptable.
- **No newsletter, no social login.** Mobile apps are not in use.
- **As few crons as possible.**
- **Sentry: the same project, environment `sandbox`.**
- **No refresh from production.** Instead a cron in which a random player logs a time within the usual range on a
  random puzzle.
- No load testing planned (CrowdSec).

## 2. The one rule

**The sandbox shares nothing writable with production and holds nothing that identifies a person.**

Own database, Redis, Mercure, bucket `myspeedpuzzling-sandbox` (in production's Hetzner project - Jan's call; its key
could reach production's bucket and backups, the app only ever uses `S3_BUCKET`), own secrets (Infisical
`myspeedpuzzling-sandbox`; only `SENTRY_DSN` is production's), own OAuth2 keys (a sandbox token is worthless on production and the other way round). Its
e-mail is real but marked and kept apart from production (§6). The one thing it reads from production is the **public** image host for catalogue
pictures — what any browser gets.

## 3. Search engines: a welcome page with an Enter button

**Since 2026-11-13 (Jan's call, replaces the published basicAuth password `sandbox`/`sandbox`):** until a visitor
pressed **Enter**, every page answers the sandbox's welcome page (`templates/sandbox/gate.html.twig`, picture
`public/img/sandbox/sandbox-gate.webp`) with **401** + `noindex` + `no-store`: what the sandbox is, that nothing done
there touches production, that its e-mails are real with `[Sandbox]` in the subject. Enter is a **POST**
(`/sandbox/enter`, `SandboxEnterController`): it sets the cookie `msp_sandbox_entered` (1 year, HttpOnly, Lax) and
continues to the page asked for (`ReturnUrl::tryFrom()`, else `/`). Crawlers follow links, they do not submit forms,
so none of them ever gets a real page. The check (`SandboxGateSubscriber`) runs before routing - an unknown URL is the
welcome page too, never a 404 page of the site. Why not the password: links in e-mails (sign-in, password reset,
OAuth2 claim, an invitation) landed on the browser's password prompt; `https://user:pass@host` links are a phishing
pattern spam filters punish and browsers treat differently.

Even if a bot pressed the button, nothing would be indexed: every answer carries `X-Robots-Tag: noindex, nofollow,
noarchive, nosnippet, noimageindex` (Traefik on every router **and** the app's `SandboxNoIndexSubscriber`), every page
a `<meta name="robots" content="noindex…">` (`base.html.twig`), and `robots.txt` says `Disallow: /` (site and images).

Never behind the welcome page (`SandboxGate::isOpenPath()`, the same list as lily's open router): `/api/`,
`/oauth2/token`, `/internal-api/`, `/-/` (health, telemetry), `robots.txt`, `/sandbox/enter`, `/embed/` (the
standing embed, framed by other sites), the analytics studio's cookie-less JSON (`/analytics-studio/<round>/state|
analytics|predictions|round-predictions|entrant/<id>` - SPWS demo walk 2026-11-24); static files never reach
the app. They are JSON or files, carry `noindex` and nothing links to them from outside. `/api/docs` (Swagger UI) is
HTML there: noindex + robots.txt + no inbound links.

**Why not a Cloudflare challenge:** every API client (curl, a server-side OAuth2 token exchange) fails a challenge,
the challenge needs the host proxied through Cloudflare (today the `*.myspeedpuzzling.com` wildcard is DNS-only), and
it depends on Cloudflare's bot scoring instead of a rule that holds by construction.

The host will show up in Certificate Transparency logs (every Let's Encrypt certificate is public) — bots will
knock and get the welcome page with a 401.

## 4. Data

### What comes from production: the public catalogue — once

`myspeedpuzzling:sandbox:export-catalogue` (read-only, run on production) prints brands, puzzles, competition tags,
picture tags, public organizations, series, events, their rounds and round puzzles — what anybody can read on
myspeedpuzzling.com. `myspeedpuzzling:sandbox:import-catalogue` loads it on the sandbox. One class decides both:
`Services\Sandbox\SandboxCatalogue` (`COLUMNS` = the only columns that travel).

Never exported: any column naming a player (`added_by`, `approved_by`, `rejected_by`, …), rejection notes, picture
upload metadata, unapproved puzzles, still-secret puzzles (`hide_until` / `hide_image_until` in the future — also as
round puzzles), non-public events, and every table of people, results, collections, registrations, messages.
Real API developers want real puzzles: a real EAN scanned at home finds its puzzle on the sandbox too.

### What is made up: the people and their history

- **`test-user+1..200@myspeedpuzzling.com`** — names, countries and languages from `SandboxPeople` (invented
  combinations), registration dates spread over three years, every one a member, every one public, all with the
  password **`sandbox`** (published: take over any of them to test with a history). Plus
  **`test-user+free@myspeedpuzzling.com`** — the one free account (an ended grant).
- **A history** of ~25,000 results (`SandboxResultPlanner::history()`): a few heavy players, many occasional ones,
  mostly the piece count the player prefers, a first try on most first solves, repeats faster, ~8 % pairs and ~3 %
  teams, times from `SandboxTimeModel` (base by piece count × the player's speed × the puzzle's difficulty — both
  derived from their ids, so a player stays fast and a puzzle hard in every later result too — × noise).
- **Every result is logged through `AddPuzzleSolvingTime`**, the add-time form's own message, so statistics,
  rankings, XP, first tries, predictions, notifications and feeds follow exactly as for a person. The seed sets the
  app's clock to the moment the made-up player saves each result (`Clock::set()`, the `clock` service follows the
  global clock), so tracked dates look like a history that happened.
- **The activity cron** `myspeedpuzzling:sandbox:simulate-activity` (every 10 minutes, 2 results): a random made-up
  player (weighted by how active they are) logs a time within their usual range on a random catalogue puzzle — Jan's
  idea instead of refreshing from production.

**Why not a pseudonymised copy of production** (the first proposal): production's leaderboards are public, so a
pseudonymised player whose times match a real player's times on the same puzzles is that player again — renaming
does not anonymise a history. Jan's call is "no real data"; made-up histories need no scrubbing rules, no checks
and no table policy to keep current.

**Refusals:** the sandbox-only messages (`CreateSandboxPlayers`, `ImportSandboxCatalogue`, `GrantSandboxMembership`)
and commands call `SandboxMode::assertOn()` first: on production (`SANDBOX=0`) they refuse before writing anything
(`SandboxOnlyMessagesTest`). The export is the only one that runs on production, and it only reads.

### Copying a real account (Jan, 2026-11-13)

On request a real person's account is copied from production: they sign in on the sandbox with the **same e-mail and
password**. Only the sign-in and the basic profile (e-mail, password hash, verified flag, name, code - a new one when
the sandbox has it taken - country, language, time zone); never results, collections, pictures or anything private.
An e-mail registered on the sandbox already keeps everything it has there and only gets production's password. Made-up
`test-user+…` addresses are refused.

Run on lily (Claude Code over ssh): `/srv/msp-sandbox/copy-account.sh <email>` = production's read-only
`myspeedpuzzling:sandbox:export-account <email>` (`SandboxAccountExport`, JSON) piped into the sandbox's
`myspeedpuzzling:sandbox:import-account` (`CopyAccountToSandbox`, sandbox only). **Deliberately not an internal API
endpoint**: production's internal API would hand out password hashes to whoever holds its token, and the caller would
see the hash; the pipe keeps it inside the box (never on disk, in a log, a terminal or the network).

### Demo events (real events DM, 2026-11-18)

Made-up events for showing the competition toolkit to organisers (Jan's demo ~2 Dec 2026). Invented names,
people and results - modelled on the formats only, never on a real event's data. The first two are built by a plain
run, the third and fourth only with `--event` (they take the real organisers' accounts and logo, given on the box):

| Slug | Event | Zone |
|---|---|---|
| `speed-puzzle-world-series-demo` | "Speed Puzzle World Series - demo", Toronto: Individual (5 one-puzzle rounds, 75 min), Pairs (Challenges 1 + 2 and 3 + 4 = one round "Solve all 2 (order recorded)" each, 90 min, 500 pcs; Challenge 5 one 250-piece puzzle - wooden when the catalogue has one - 45 min, **unboxed**), Teams of 4 (two blocks of 2 × 1000 pcs, 90 min). One sum standing per championship: 5 s per missing piece, total only, finished-with-missing penalised, no-show = nothing placed (`as_zero_pieces`). Tables by name on each championship's first round (pairs 1.., teams 101.., individuals 201..), copied to the later rounds ("Use these tables in later rounds"). A hall timer screen (live top 10), an OBS overlay (live board + the v2 standings element) and a "Challenges board" pinned to Pairs - Challenges 1 + 2 (a leaderboard per challenge ranked by its own time - real events L2b). | `America/Toronto` |
| `winter-carnival-jigsaw-demo` | "Winter Carnival Jigsaw - demo", Saint Paul MN: Saturday "500 Teams CHALLENGE" (90 min), "1000 Teams" (3 h, same teams and tables), "500 Teams OPEN #1" (2 h); Sunday "500 PAIRS" (divisions Regular / Senior 55+), "500 SOLO" (Regular / Senior 55+ / Junior under 16), "500 Teams OPEN #2" and "500 FAMILY" at the same time (15:00-17:00). CHALLENGE, OPEN #1 and OPEN #2 share one puzzle (shared puzzles S2). A "Divisions board" display pinned to 500 SOLO (a leaderboard per division with the division ranks - real events L2b). | `America/Chicago` |
| `spws-toronto-2027-demo` | "Speed Puzzle World Series Toronto 2027 - demo" - **the confirmed SPWS format 1:1** ([spws-demo-event.md](../competitions-management/spws-demo-event.md), guide for the call: [spws-demo-guide.md](../competitions-management/toolkit/spws-demo-guide.md)): Pairs (C1 + C2 and C3 + C4 back to back, 90 min; C5 unboxed, 60 min), Teams of 4 (two blocks, 120 / 150 min; C4 unboxed on its own), Individual C1-C5 (75 min, C5 unboxed); catalogue stand-ins by brand (Speedmaster, Boardwalk, Wentworth wooden 250, Buffalo Games, Ravensburger), Teams C3 + C4 = two new secret puzzles revealed when the stopwatch starts. Hall table names A1-H22 (two places "A1 L"/"A1 R" for pairs and individuals), same tables per championship. 30 pairs, 16 teams, 40 individuals (the first 40 team people), a tie in every published round. Organization "Speed Puzzle World Series (demo)" owns it; five displays in the SPWS navy + gold (hall screen, stream overlay, championship standings, challenge board, lower third). Demo day = the Teams day: Pairs the day before published, Teams C1 + C2 running, Teams C3 + C4 and the individual days planned. | `America/Toronto` |
| `st-paul-winter-carnival-2027-demo` | "St. Paul Winter Carnival Jigsaw Puzzle Competition 2027 - demo" (2026-11-24) - **the 2027 format as we guess it** until the organisers answer (the guesses are listed in their guide, which lives outside the repo): the website's schedule - Saturday "500 Teams CHALLENGE" 9:00 (90 min), "1000 Teams" 11:15 (3 h; the 40 CHALLENGE teams keep their tables + 40 more teams), "500 Teams OPEN #1" 15:00 (2 h); Sunday "500 Pairs" 9:30 (2 h, Regular / Senior 55+), "500 Solo" 12:15 (2 h, Regular / Senior 55+ / Junior 15 and under), "500 Teams OPEN #2" + "500 Family Teams" side by side 15:00 (2 h). CHALLENGE, OPEN #1 and OPEN #2 share one puzzle; every puzzle a PuzzleTwist stand-in. Each contest ranked on its own (no standing), divisions ranked inside the round next to the overall ranking, unfinished by pieces placed, ties share the place. Plain table numbers from 1 per contest, Family Teams 61.. (the same hall as OPEN #2). 40 / 80 / 60 / 60 / 30 teams, 60 pairs (CHALLENGE people), 120 solo (1000-only people) = 920 people. Organization "St. Paul Winter Carnival puzzle committee (demo)"; displays in a neutral winter look (no logo): "Hall screen" (current round), "Hall screen - Family Teams" (pinned), "Stream overlay", plus the "Divisions board" on 500 Solo. Demo day = the Sunday: Saturday, Pairs and Solo published; OPEN #2 and Family wait for their stopwatches (`stopwatchFromStart`, see "Two modes" below). | `America/Chicago` |

`--date` is the demo day: everything of the day before is recorded and **published** (World Series: the first block
of each championship; Carnival: Saturday), the demo day's first rounds run with some results in (a third finished, on
a block another third with only its first challenge's split) and are unpublished, the rest is planned. In every
published round the last entrant by name did not start (the no-show), the one before ran out of time with pieces
missing, the 3rd and 6th finished with 1 and 2 pieces missing. Carnival Sunday: PAIRS and SOLO published, OPEN #2 and
FAMILY running.

People: the made-up players `test-user+3..` (linked to their profiles - sign in as one to see "your" competitor page),
then made-up guests (`SandboxPeople` names) - ~126 World Series and ~240 Carnival participants. **Organiser:
`test-user+1@myspeedpuzzling.com`**, **referee: `test-user+2@myspeedpuzzling.com`** (password `sandbox`); Jan's admin
account sees every organiser page too. Competitor pages on (QR mode: a tag per competitor, live results before
publishing, time proposals).

**Run it on the box** (after `myspeedpuzzling:sandbox:seed`; safe to repeat - it completes what exists, never
duplicates and never overwrites a recorded result):

```bash
cd /srv/msp-sandbox && docker compose exec -T web php bin/console myspeedpuzzling:sandbox:demo-events --date=2026-12-02
```

The SPWS demo (the logo file copied into the container first - it is never in the repository; `--maintainer` = the
organisers' sandbox accounts, copied there with the skill `sandbox-copy-account`; both shape a **new** event only):

```bash
docker compose cp /root/spws-logo.png web:/tmp/spws-logo.png
docker compose exec -T web php bin/console myspeedpuzzling:sandbox:demo-events --date=2026-12-02 \
  --event=spws-toronto-2027-demo --logo=/tmp/spws-logo.png --maintainer=<organiser e-mail> --maintainer=<organiser e-mail>
```

`--date` there is the **Toronto** Teams day; Teams Challenges 3 + 4 starts 15:00 Toronto that day - the secret
puzzles are added only while that is ahead. To rebuild after a rehearsal: delete the event (admin, Delete) and run
it again (the organization is found again and reused).

The St. Paul Winter Carnival 2027 demo, on its **real Sunday** (so the organisers start OPEN #2 and Family Teams early
themselves and Reset them - nothing is seeded there; `--maintainer` = their sandbox accounts, no logo yet):

```bash
docker compose exec -T web php bin/console myspeedpuzzling:sandbox:demo-events --date=2027-02-07 \
  --event=st-paul-winter-carnival-2027-demo --maintainer=<organiser e-mail>
```

It sits next to the older made-up `winter-carnival-jigsaw-demo` (18 Nov, 2 Dec dates, old times and counts), which
stays as it is - a re-run never moves rounds, and replacing it would mean deleting it.

**Two modes of the demo day's running block** (Teams Challenges 1 + 2, `SandboxDemoRound::$stopwatchFromStart`,
[spws-demo-ux-leftovers.md](../competitions-management/spws-demo-ux-leftovers.md) §5):
- `--date` **today or past** (in Toronto; e.g. the call's day): the block is seeded within its first hour (some teams
  finished, some with Challenge 1 only) and its stopwatch runs from its own start - started at 10:00 Toronto when the
  build runs later, scheduled for 10:00 when it runs earlier (it then counts down and starts by itself). 10:00-12:00
  it runs (Finished now on the judge's phone), from 11:00 every seeded time lies in the clock's past, after 12:00
  "Time's up" until somebody stops it.
- `--date` **in the future** (e.g. the real Teams day `--date=2027-06-03`, so the organisers try it now): the block has
  **no results and no stopwatch** - like every later round, any stopwatch can be started early by the organisers (a
  Start or a countdown, Reset puts it back). Seeded splits would be later than a clock started today and block
  "Finished now"; a start scheduled months ahead would refuse their own Start. Everything else is the same: the Pairs
  day (the day before) is recorded and published - standings, the tie, a no-show per round, missing pieces, plates.

It prints every URL (event page, toolkit hub, participants sheet, competitor list, standings and their embeds, displays, and per round
the desk, the judge page, the stopwatch, the round results and the analytics studio). Options: `--organizer=<email>`,
`--referee=<email>` (empty = none). A line starting with `TODO:` says what could not be built (no catalogue puzzle for a
round - import the catalogue first).
Rehearsal leftovers: a result typed during a rehearsal stays; to start over, delete the two events (admin) and run it
again.

Code: `SandboxDemoEventsConsoleCommand` → `Services\Sandbox\SandboxDemoEvents` (dispatches the organiser's and judge's
own messages one by one: `AddCompetition`, `AddCompetitionRound`, `SetCompetitionRoundPuzzles`, `EditCompetitionRound`
(pick), `ArrangeRoundPuzzles`, `ChangeRoundUnboxed`, `ImportCompetitionParticipants` (a CSV with `external_id`),
`SetCompetitionDivisions` + `SetRoundEntryDivisions`, `AssignTableNumbers`, `CopyRoundTableNumbers`,
`RecordRoundResults`, `PublishRoundResults`, `CreateCompetitionStanding` + `PublishCompetitionStanding`,
`AddCompetitionDisplay` + `ChangeCompetitionDisplayFollow` + `SaveCompetitionDisplayDesign`, `ChangeCompetitorPageSettings`, `AddCompetitionReferee`),
the events in `SandboxDemoEventDefinitions` (SPWS: also `SetRoundTableLabels`, `AddPuzzleToCompetitionRound` +
`ChangeRoundPuzzleReveal`, per-puzzle `ChangeRoundUnboxed`, `AddOrganization` + `AssignEventToOrganization` +
`AddOrganizationMaintainer`; displays `SandboxDemoDisplays`), results in `SandboxDemoResultPlanner` (deterministic from the entrant's
name), reads in `Query\GetSandboxDemoData`. Test: `tests/Services/Sandbox/SandboxDemoEventsTest.php`.

#### Demo script - World Series (5 minutes)

1. **Event page** (`/en/events/speed-puzzle-world-series-demo`): three championships in the rounds timeline, the
   standings links. Challenge 5 shows no box picture (unboxed).
2. **Round results** of "Pairs - Challenges 1 + 2": per-challenge chips and times, then `?challenge=1` and
   `?challenge=2` - each challenge's own ranking; the no-show, the time's up with pieces missing, "+ 1 piece missing".
3. **Standing** "Pairs championship": provisional after 1 of 3 rounds, penalties in the totals, the no-show ranked.
   **Embed** (the SPWS Wix site's view): open the printed `Standing embed` URL (`/embed/standing/<standingId>`, add
   `?theme=dark`) - the same table, compact, "Results by MySpeedPuzzling"; to show it framed, paste the snippet from
   the standings page's "Embed on your website" into any HTML page (e.g. a local file or codepen.io) - the sandbox's
   welcome gate leaves `/embed/` open, so it works on another site without the gate's cookie.
4. Sign in as `test-user+1` → **toolkit hub** → standings page (rules: 5 s, total only, as_zero_pieces) → **seating**
   of "Pairs - Challenges 3 + 4" (same tables as round 1).
5. **Results desk** of "Pairs - Challenges 3 + 4": some finished, some with only Challenge 3's split, the standing
   preview; **stopwatch** page → Start.
6. **Judge page** (`/en/live-results/<roundId>`) on a phone: "Finished now" on Challenge 3, then Challenge 4; "+ Pieces
   missing"; a time's up.
7. **Displays**: the hall timer screen running with the live board, the OBS overlay with the championship standing.
8. **Competitor page** (competitor list → a pair) and the **analytics studio** of the running block.

#### Demo script - Winter Carnival (5 minutes)

1. **Event page** (`/en/events/winter-carnival-jigsaw-demo`): Saturday and Sunday, OPEN #2 and FAMILY at the same time.
2. **Round results** of "500 SOLO": the division labels, then `?division=S55` and `?division=U16` (D5 - the short
   labels or the division id); "500 PAIRS" with `?division=REG`.
3. **Round results** of "500 Teams OPEN #1": the same puzzle as CHALLENGE (shared puzzle), unfinished teams ranked by
   pieces placed.
4. Sign in as `test-user+1` → toolkit hub → **Divisions** card (event divisions, which round uses which) →
   **participants sheet**.
5. **Results desk** of "500 Teams OPEN #2" (running; division-free) and "500 SOLO" (division column, ranks per
   division); **stopwatch** of OPEN #2 + FAMILY → Start both.
6. **Judge page** of "500 FAMILY" on a phone: record a finish; the **competitor page** of a family team.
7. **Analytics studio** of "500 SOLO".

## 5. Membership, payments

- **Everybody is a member through data**, not a code switch: a `membership.granted_until` far in the future
  (`SandboxMembership::grantedUntil()`, 2099-12-31) — the same mechanism as an admin grant or a free trial, so every
  members-only check (PHP, Twig and the many SQL queries) works unchanged. The seed grants it to the made-up players;
  `SandboxMembershipOnLoginSubscriber` → `GrantSandboxMembership` grants it on every sign-in on the sandbox (right
  after a registration too) to a player who has **no membership row** — the free account keeps its ended one.
- **Stripe:** a dummy key (`sk_test_sandbox_not_connected`): the client builds, nothing calls Stripe unless somebody
  presses Buy on the free account (an error, in Sentry under `sandbox`). With a **test-mode** key + webhook secret
  in Infisical the checkout works against the Stripe sandbox instead — lily's `deploy.sh` refuses a live key.

## 6. E-mail, newsletter, outside services

- **Real e-mail through production's SES account** (Jan 2026-11-13: organisers and API developers use the sandbox for
  real - sign-in links, password resets, OAuth2 claim links must arrive). `MAILER_DSN` = production's SES API DSN in
  the sandbox's Infisical project. `SandboxMailSubscriber` (sandbox only) guards every message:
  - mail to the made-up players (`test-user+…@myspeedpuzzling.com`, `SandboxPeople::isMadeUpEmail()`) is never sent;
  - the subject starts with `[Sandbox] `;
  - every sender moves to the sandbox's own SES identity `sandbox.myspeedpuzzling.com` (`notify@notify.…` →
    `notify@sandbox.…`, `robot@mail.…` → `robot@sandbox.…`; verified domain with Easy DKIM, `SandboxMail`);
  - every message carries the SES tag `sandbox=1`.
  Production's SES event handler ignores every event of a sandbox message (`SesEvent::isFromSandbox()`: the sender
  domain or the tag), so a bounce or complaint about a sandbox mail never suppresses an address or switches off
  anybody's e-mails on production. The sandbox itself receives no SES events (`SES_EVENTS_TOPIC_ARNS` empty), so it
  keeps no bounce list of its own - fine at its volume. No VERP (`BOUNCE_EMAIL_DOMAIN` empty).
- Newsletter off: empty `LISTMONK_*` — `ListmonkClient::isEnabled()` is false and every caller checks it.
- Off by empty settings, set to `""` explicitly in lily's compose (the image's own `.env` has real defaults for some):
  WJPF (their side stores pairings permanently), social login (no button, no route — `SocialLoginSettings`), Google
  Analytics, Turnstile, the CV worker, the puzzle-puzzle.cz login.

## 7. Sentry

`config/packages/sentry.php` takes the environment from `SENTRY_ENVIRONMENT`, falling back to the kernel environment.
The sandbox sets `sandbox`; production sets nothing and keeps sending `prod` (its old `SENTRY_ENVIRONMENT=production`
lines were removed in the same lily change — the app ignored them until now, and honouring them would have renamed
production's environment under every alert and saved search). The sandbox's crons never use `sentry-cli monitors`
(a check-in under production's slugs would hide production's own misses).

## 8. Environment

What lily's `apps/msp-sandbox/compose.yaml` sets, against production:

| Variable | Sandbox | Production |
|---|---|---|
| `SANDBOX` / `SANDBOX_URL` | `1` / `https://sandbox.myspeedpuzzling.com` | unset (`0`) / set once the sandbox is announced |
| `APP_URL` | `https://sandbox.myspeedpuzzling.com/` | `https://myspeedpuzzling.com/` |
| `SENTRY_ENVIRONMENT` | `sandbox` | unset → `prod` |
| `SENTRY_TRACES/PROFILES_SAMPLE_RATE` | `0` | 0.1 / 0.25 |
| `MAILER_DSN` | production's SES (Infisical), guarded by `SandboxMailSubscriber` | SES (Infisical) |
| `S3_BUCKET`, keys | `myspeedpuzzling-sandbox`, own key pair | `myspeedpuzzling` |
| `UPLOADS_BASE_URL`, `NGINX_PROXY_BASE_URL` | `https://sandbox-img.myspeedpuzzling.com` | `https://img.myspeedpuzzling.com` |
| `PREDICTION_SHOWN_MODEL` | `v7` | `v13` |
| `PREDICTION_CANDIDATE_ROWS`, `PREDICTION_GROUP_ROWS` | `0` | `1` |
| `LISTMONK_*`, `WJPF_*`, social login, `GA_TRACKING`, `TURNSTILE_*`, `SES_EVENTS_TOPIC_ARNS`, `ONLINE_CV_URL`, `PUZZLE_PUZZLE_*` | `""` | set |
| `REALTIMEKIT_ACCOUNT_ID`, `REALTIMEKIT_APP_ID`, `REALTIMEKIT_API_TOKEN` | set: an app and a token of its own (`""` = no live video) | none yet, then its own ([live-video-operations.md](../online-competitions/live-video-operations.md)) |
| `KARMA_INFINITE_PLAYER_IDS`, `INTERNAL_API_REVIEWER_PLAYER_ID`, `STRIPE_PLAN_SWITCH_PORTAL_CONFIGURATION` | `""` (production ids mean nothing there) | set |
| `STRIPE_API_KEY`, `STRIPE_WEBHOOK_SECRET` | dummy, or a test-mode pair | live |
| `APP_SECRET`, `MERCURE_JWT_SECRET`, `OAUTH2_*`, `POSTGRES_PASSWORD` | own, minted for the sandbox | own |
| `SENTRY_DSN` | production's value | — |

Everything else comes from the image's defaults, like on production.

## 9. Crons

17 instead of production's 48 (lily `apps/msp-sandbox/cron.d/msp-sandbox`, each line says why the rest is not
there): the activity simulation; hourly instead of every 15 minutes the Insights batch, round results, community
stats, XP bonuses, the shown model's evidence; the API usage flush as often as production (the page API developers
look at); daily badges, karma, the prediction fits, insights, the predictions backfill, search keys, two prunes.
All behind a marker file (`/var/lib/msp-sandbox/cron.on`), created only after the first seed.

## 10. What else differs or could break

- **One web container** (8 workers, capped at 2 CPUs) serves pages and API — a hammered sandbox slows itself, not
  production. CrowdSec bans are box-wide: an IP banned on the sandbox is banned on production too.
- **Photos** uploaded on the sandbox go to its own bucket (needs its CORS rule —
  `myspeedpuzzling:online-media:cors --apply` on the sandbox); catalogue pictures come from production's public image
  host through the sandbox's image cache.
- **Admins are SQL-only** there too: sign up, then `UPDATE player SET is_admin = true …` (lily README). Events created
  by testers wait for approval like on production — an admin approves them, or the tester tests in the unapproved
  state.
- **Hard-coded production addresses** stay where they belong (JSON-LD organization ids, the banner's "Go to
  MySpeedPuzzling" link, internal notification recipients — those mails reach Jan, `[Sandbox] `-prefixed). The For developers page's
  examples now name the installation they are read on.
- **Mobile apps** have production built in — not in use, nothing to do.
- **Cookies** are host-only: production's sign-in does not reach the sandbox.

## 11. Code map

| What | Where |
|---|---|
| The switch | `Services\Sandbox\SandboxMode` (`SANDBOX`), Twig globals `sandbox`, `sandbox_url` |
| Noindex header | `EventSubscriber\SandboxNoIndexSubscriber` |
| Welcome page (Enter) | `Services\Sandbox\SandboxGate`, `EventSubscriber\SandboxGateSubscriber`, `Controller\SandboxEnterController`, `templates/sandbox/gate.html.twig` (`sandbox_gate.*`, 6 locales), picture prompt `docs/design-system/prompts/subjects/sandbox-gate.md` |
| Banner, noindex meta | `templates/base.html.twig` (`sandbox_banner.*` in 6 locales) |
| For developers | `templates/for-developers.html.twig` — examples on `app.request.schemeAndHttpHost`, Sandbox section when `SANDBOX_URL` is set (`for_developers.sandbox_*`, 6 locales) |
| Membership | `EventSubscriber\SandboxMembershipOnLoginSubscriber` → `GrantSandboxMembership`, `Services\Sandbox\SandboxMembership` |
| Catalogue | `Services\Sandbox\SandboxCatalogue`, commands `myspeedpuzzling:sandbox:export-catalogue` / `import-catalogue`, `ImportSandboxCatalogue` |
| People + results | `CreateSandboxPlayers`, `Services\Sandbox\SandboxPeople`, `SandboxTimeModel`, `SandboxResultPlanner`, `Query\GetSandboxSimulationData`, `Value\SandboxPlayer`/`SandboxPuzzle`/`SandboxPlannedResult`, commands `myspeedpuzzling:sandbox:seed` / `simulate-activity` |
| Demo events | `myspeedpuzzling:sandbox:demo-events`, `Services\Sandbox\SandboxDemoEvents` / `SandboxDemoEventDefinitions` / `SandboxDemoResultPlanner`, `Query\GetSandboxDemoData`, `Value\SandboxDemo{Event,Round,Group}` ("Demo events" above) |
| Copying a real account | `Services\Sandbox\SandboxAccountExport`, `CopyAccountToSandbox`, commands `myspeedpuzzling:sandbox:export-account` / `import-account`, lily `apps/msp-sandbox/copy-account.sh` |
| Sentry environment | `config/packages/sentry.php` |
| Deploy | `.github/workflows/test.yml` job `deploy-sandbox` (after a production deploy; a notice until the GitHub secret `DEPLOY_WEBHOOK_SECRET_SANDBOX` exists) |
| Tests | `tests/Services/Sandbox/*`, `SandboxOnlyMessagesTest`, `CreateSandboxPlayersHandlerTest`, `GrantSandboxMembershipHandlerTest`, `SandboxSimulatedResultsTest`, `SandboxNoIndexSubscriberTest`, `SandboxPagesTest`, `SandboxGateTest`, `CopyAccountToSandboxHandlerTest`, `SandboxDemoEventsTest` |

A new table that should be in the catalogue: add it to `SandboxCatalogue::COLUMNS` with its export query —
**public data only**. A new member feature needs nothing: the sandbox's members are ordinary members.

## 12. Rollout

1. Merge the lily change (delivers the stack and the cron file — the cron does nothing until its marker exists;
   removes production's ignored `SENTRY_ENVIRONMENT`).
2. Merge this change — production deploys it with everything sandbox-only switched off; the `deploy-sandbox` CI job
   prints a notice.
3. One-time setup, first deploy, first seed: lily `apps/msp-sandbox/README.md`.
4. Smoke test (below), then announce: `SANDBOX_URL` on production (For developers page).

## 13. Smoke test

- [ ] `curl -sI https://sandbox.myspeedpuzzling.com/` → 401 (the welcome page, no `WWW-Authenticate`), `X-Robots-Tag: noindex…`
- [ ] After Enter: back on the page asked for; the banner on every page, `<meta name="robots" content="noindex…">`, Sentry
      environment `sandbox` on a deliberate 404-free error (e.g. the free account's Buy with the dummy key)
- [ ] `/robots.txt` and `https://sandbox-img.myspeedpuzzling.com/robots.txt` → `Disallow: /`
- [ ] Register with a password → signed in → a member (the membership page says so); the verification e-mail
      arrives from `…@sandbox.myspeedpuzzling.com`, subject `[Sandbox] …`, DKIM pass
- [ ] A made-up player's notification is not sent (log line "Sandbox: e-mail to made-up players only")
- [ ] Puzzle pages show their box pictures (production's public images through `sandbox-img`)
- [ ] Add a solve with a photo → saved, the photo shows (the sandbox bucket + CORS)
- [ ] For developers → create a personal access token → `curl -H "Authorization: Bearer …"
      https://sandbox.myspeedpuzzling.com/api/v1/me` → the sandbox account; the same token on production → 401
- [ ] Register an OAuth2 app, approve it as the sandbox admin, run the authorization code flow end to end (the
      welcome page appears once in the browser)
- [ ] Create an event with rounds as a made-up player; approve it as the admin; it is on `/en/events`
- [ ] `test-user+free@myspeedpuzzling.com` sees the membership offer; every other made-up player is a member
- [ ] Ten minutes later: new results of made-up players on the Hub (the activity cron)
- [ ] Production unchanged: its Sentry events still `prod`, no new e-mails, no sandbox host in production's logs
