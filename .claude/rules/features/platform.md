---
paths:
  - "src/**/*Sandbox*"
  - "src/**/*ApiUsage*"
  - "src/**/*ApiCaller*"
  - "src/**/*Wjpf*"
  - "src/**/*PlayerActivity*"
  - "src/**/*ActivityDay*"
  - "src/Services/Sandbox/**"
  - "src/Services/ApiUsage/**"
  - "src/Services/Wjpf/**"
  - "templates/sandbox/**"
  - ".github/**"
  - ".docker/**"
  - "compose*.yml"
  - "Dockerfile*"
  - "bin/migrate-database"
  - "docs/features/sandbox/**"
  - "docs/features/api/usage-statistics.md"
  - "docs/features/activity-analytics.md"
  - "src/Services/AppAnalytics/**"
  - "src/Query/GetAppStatistics.php"
  - "docs/features/wjpf-pairing/**"
  - "docs/ci-pipeline.md"
  - "templates/**/*api_usage*"
  - "src/**/*HealthCheck*"
  - "src/**/Sandbox/**"
  - "src/**/Wjpf/**"
  - "src/**/*ActivityDaily*"
  - "src/**/*PlayerLocale*"
  - "config/packages/sentry.php"
  - "src/Services/Storage/**"
  - "src/Twig/TemplateTracingTwigExtension.php"
  - "docs/features/tracing.md"
  - "src/Services/Sentry/**"
  - "src/Services/Logging/**"
  - "templates/bundles/TwigBundle/Exception/**"
  - "docs/features/sentry-error-code.md"
---

# Platform and operations

Loaded automatically when you read or edit files of this area (the sandbox installation, activity analytics, WJPF pairing, CI/deploy and health checks). Read on purpose when planning work here before touching code. Each entry is the as-built summary; its doc under `docs/features/` is the design of record - read it before changing behaviour, and update both when behaviour changes.

- **Sandbox (sandbox.myspeedpuzzling.com)**: `docs/features/sandbox/README.md` — a second LIVE installation (lily `/srv/msp-sandbox`, `SANDBOX=1`): made-up players + the public catalogue, everybody a member, real e-mail marked `[Sandbox]`, never indexed (welcome page with an Enter button, `SandboxGate`). **"On production"/nothing said = myspeedpuzzling.com, "on sandbox" = the sandbox - never mix hosts, tokens or servers** (internal API: `INTERNAL_API_TOKEN` vs `SANDBOX_INTERNAL_API_TOKEN` in `.env.local`, skill `internal-api`). Copying a real account there (same e-mail + password): skill `sandbox-copy-account` (`/srv/msp-sandbox/copy-account.sh <email>`, never via HTTP)
- **Sandbox - how it is built and fed**: `docs/features/sandbox/README.md` (server side: lily.srv `apps/msp-sandbox/`, D88) — a public test copy, same image as production, deployed after each production deploy (`test.yml` job `deploy-sandbox`). `SANDBOX=1` (`SandboxMode`) = banner + noindex everywhere (`SandboxNoIndexSubscriber`, meta) + a membership for every sign-in (`GrantSandboxMembership`, a `granted_until` grant - no code switch). Data: the PUBLIC catalogue copied once from production (`SandboxCatalogue::COLUMNS` = the only columns that travel; read-only export `myspeedpuzzling:sandbox:export-catalogue`), made-up players `test-user+N@myspeedpuzzling.com` (password `sandbox`) with a history logged through `AddPuzzleSolvingTime` (`myspeedpuzzling:sandbox:seed`, clock set per result) and a 10-minute activity cron (`myspeedpuzzling:sandbox:simulate-activity`). Every sandbox-only message/command calls `SandboxMode::assertOn()` - refuses on production. Sentry environment from `SENTRY_ENVIRONMENT` (unset = kernel env, `prod` on production). **Demo events** (real events DM): `myspeedpuzzling:sandbox:demo-events --date=` builds two made-up events (`speed-puzzle-world-series-demo`, `winter-carnival-jigsaw-demo`) + on request `--event=spws-toronto-2027-demo` the confirmed SPWS format 1:1 (`competitions-management/spws-demo-event.md`: hall table names, secret puzzles with the stopwatch reveal, per-puzzle unboxed, organization, SPWS-branded displays; `--maintainer`/`--logo` given on the box, never in the repo; and `--event=st-paul-winter-carnival-2027-demo` = the Carnival 2027 format as we guess it, built on its real Sunday `--date=2027-02-07`, winter-look displays; the welcome gate leaves `/embed/` and the analytics studio's cookie-less `/analytics-studio/` JSON open) through the organiser's/judge's own messages (`SandboxDemoEvents`), idempotent by slug + names, never overwrites a recorded result; organiser `test-user+1`, referee `test-user+2`; README "Demo events" has the run line + 5-minute demo scripts
- **Activity Analytics**: `docs/features/activity-analytics.md` — daily player presence (`player_activity_day`, UTC days, 24-month prune) + immortal per-locale aggregates (`activity_daily_summary`); written by `PlayerActivitySubscriber` on kernel.terminate with Redis dedup; per-day platform flags `seen_web`/`seen_ios`/`seen_android` (UA via `PlatformDetector::fromRequest()`, marker per platform, upsert only turns a flag on; pre-split rows = web) → summary `active_web`/`active_ios`/`active_android` (overlap; `active_players` = distinct; pre-split summaries 0 = all web); crons `myspeedpuzzling:snapshot-activity-summary` + `myspeedpuzzling:prune-player-activity` (daily); **apps and web devices** (2026-12-13, `ClientDevice` from the UA): `seen_web_ios/_android/_computer`, `player_app` (first/last day + version per app, `started_as`), `player.registered_from`, `result_entry` (device of a result, written at terminate - the add form only leaves a note), `membership_day.billed_by`; an app's own HTTP requests without our UA (`/native/*`, okhttp, CFNetwork) are no web visit; the admin page `/admin/apps` (`GetAppStatistics`, aggregates only), plain daily counts `app_metric_day` (`AppMetricSubscriber::note()`, counted at terminate) and `/get-app?from=` (device → store with the campaign, `AppLinkSource`) - each store off until `APP_PUBLIC_SINCE_IOS` / `_ANDROID`; the stores' own numbers (`store_*` metrics) come from the daily `ImportStoreStatistics` (`AppStoreReports`, `GooglePlayReports`: replaces the days it reads, columns by name, a store without credentials is skipped)
- **WJPF Pairing**: `docs/features/wjpf-pairing/README.md` — connects a player with their worldjigsawpuzzle.org account (`wjpf_identity`, one row per player; `wjpf_id` deliberately non-unique). **Only with the player's explicit consent (Jan 2026-12-14, promised in the privacy policy section 11)**: consent page `/connect/wjpf` → single-use code → WJPF redeems it at `POST /api/v0/wjpf-pairing` (token from body *or* query, `idusuario`/`idjugador` both accepted). No lookup by e-mail in either direction - the sync command, `WjpfClient` and the e-mail answer were removed; never bring them back

## CI / deploy pipeline
`docs/ci-pipeline.md` — one workflow (`test.yml`) from push to production: ParaTest in 4 shards dealt out by the last main run's test durations (`test-history`, slowest classes first) on Postgres 18.7 (as production), the image builds while the gates run (`sha-<commit>` only), `deploy` re-tags it `main` + fires the lily webhook once the gates pass (`deploy-fast` right after the image when a same-repo PR already verified the exact tree), out-of-order guard, carried `/build` assets via the `website:build-assets` image. **Mobile apps** (`ios.yml`, `android.yml`, same doc "Mobile apps"): GitHub-hosted runners only; `*.md`/`fastlane/**` changes skip them (not required checks - if they ever become required, use an always-run job instead of `paths`); a newer push cancels the build in flight, release runs (`workflow_dispatch`) have a `run_id` group and are never cancelled; iOS: `build-for-testing` once, then an explicit simulator boot (never in parallel with the build - it starves the CPU) + `test-without-building` with one retry (8 min cap per attempt), pinned+sha256-checked+cached XcodeGen release binary, cached SwiftPM clones, no DerivedData cache; Android = pinned `setup-gradle` (Gradle home cache, wrapper validation), no setup-java cache

Health checks: `/-/health-check/liveness` is Traefik's load balancer check and answers 503 while `/tmp/drain` exists - lily.srv's drain-first blue-green rollout drains an old container that way before stopping it. Docker's health check is `/-/health-check/container`, which ignores the drain. Never change the Traefik health check path label casually: a `traefik.*` label differing between old and new containers makes Traefik drop the service for ~11 s
- **Tracing (Sentry)**: `docs/features/tracing.md` - every object storage operation is a span `object_storage` (`ObjectStorageTracing`: operation, kind, outcome ok/failed/spooled/served_from_spool, bytes, attempts; **never a path, id or message**; the operation runs once whatever tracing does; a new top folder of the bucket goes into `KINDS`). Templates: the bundle's Twig tracing is off, `TemplateTracingTwigExtension` records the outermost templates + those of 5 ms or more, at most 50 spans a transaction, totals in `twig.render_ms` / `twig.templates` - the SDK keeps only 1,000 spans (then queries vanish) and Sentry refuses heavy transactions (`too_large:transaction`)
- **Error reports without row values**: PostgreSQL puts the refused row into its error (`DETAIL: Failing row contains (…)`, `Key (…)=(…)`, `invalid input syntax … "…"`). `RefusedRowText` cuts the text where the first value may begin and keeps SQLSTATE, table, column, constraint, statement and parameter number; it runs in `OnlineTokenRedactor::redactReport()`, so in every log line (`RedactOnlineTokensProcessor`, wrapped Messenger exceptions too) and every Sentry event (`OnlineTokenSentryScrubber`). In an event of a database error `RefusedRowSentryScrubber` also withholds the stack's arguments and the form's values (names, ids and yes / no stay). Guard: `DatabaseErrorsWithoutRowValuesTest` (really refused rows)
- **Error code on the error pages**: `docs/features/sentry-error-code.md` - the 500 / generic error page shows the id of the Sentry error event the request sent (`SentryErrorCode`, called last in `SentryBeforeSend`), kept on the **main request's attributes** - never in a service or the SDK's runtime context (worker mode: the next request must never see it); no code when no event was sent. Scope data in worker mode: per-worker constants on the global scope, per-request data on the isolation scope during the request or in `before_send` - never set before the request's context starts (SDK 5 drops it), never keep an isolation scope in a long-lived service
- **Failing object storage**: `docs/features/photo-uploads/README.md` §4.3 - `FailoverS3Adapter` turns every failure into a `FilesystemException` (callers catch only that; `ObjectStorageFailure::isOutage()` = not just a missing object), a body that stops halfway is retried once from the start, and `ObjectStoragePatience` lets one web request lose at most 12 s to the storage in all (6 s as always, then single 1.5 s attempts, then not asked); consumers and crons have no limit. A new `S3Client` gets its HTTP client from `ObjectStorageHttpClientFactory`
