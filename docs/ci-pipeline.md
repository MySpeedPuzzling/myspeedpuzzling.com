# CI / deploy pipeline

One workflow, `.github/workflows/test.yml` ("CI"), from push to production. The
old separate Release workflow (it only started building once every test had
passed) is gone. Measured 2026-10-04: push to main → lily webhook ~2 min, → live
~2.5 min (was 7-10 min).

A push to `main` touching only `docs/**`, `.claude/**` or a root `*.md` (TODO items, skills, notes) runs
nothing - no test reads those files and the image leaves them out (`.dockerignore`). A push mixing them with
code runs as usual. Pull requests always run.

A newer push to a pull request cancels its older run (workflow-level `concurrency`, group `CI-<ref>`). A run on
`main` has a group of its own (`CI-<run id>`), so this never cancels it or makes it wait. Only its `docker` and
deploy jobs take turns, in job-level groups (a waiting job gives way to a newer one).

## Jobs

| job | runs on | what |
|---|---|---|
| `test-history` | PR + main | Restores the newest saved test durations once and hands the same file to every shard (`.phpunit.cache/test-run-history`); a missing cache = an empty history, the shards then split by test count, still alike. |
| `tests (1/4..4/4)` | PR + main | ParaTest shards (`--shard=i/4 --shard-test-distribution=duration --order-by=duration-descending`): classes dealt out by their last duration, longest first, each shard runs its slowest classes first. One worker per CPU, each worker on its own clone of the test database (`tests/bootstrap.php`). Postgres 18.7, as development and production. Uploads its JUnit (`junit-i`). |
| `test-history-save` | main | Builds every test's duration from the shards' JUnit (`.github/scripts/test_run_history_from_junit.py`) and saves it as cache `test-run-history-<run id>` - PRs read main's caches. |
| `phpstan`, `migrations-up-to-date` | PR + main | gates; every migration from scratch on Postgres 18.7 |
| `coding-standards` | PR + main | advisory (`continue-on-error`), never blocks a deploy; PHPCS with its cache, in the app image |
| `docker` | main | builds the production image **while the gates run**, pushes `website:sha-<commit>` only, plus `website:build-assets` |
| `verified` | same-repo PRs | after every gate passed: uploads an artifact `verified-tree-<tree sha>` for the tree the PR run tested (the PR merged into main) |
| `plan` | main | is there such an artifact for this commit's tree? |
| `deploy` | main | after every gate + `docker` (tree not verified) |
| `deploy-fast` | main | after `docker` only, when `plan` found the tree verified - the squash merge of a PR whose CI ran on the current main. The gates still run as a second opinion |
| `sentry-release` | main | after whichever deploy job fired |

Both deploy jobs run `.github/actions/deploy-production`: skip if the commit is
**behind** the revision production runs (compare API against the
`org.opencontainers.image.revision` label of `website:main` - pipelines of quick
pushes can finish out of order), otherwise `docker buildx imagetools create` the
commit's image as `website:main` (registry-side copy) and fire the lily webhook
(`{"app":"myspeedpuzzling","tag":"main"}`). A red commit never reaches `main`.

## Test suite speed (measured 2026-12-12, PRs #804-#820)

The slowest test shard grew from ~100 s (early October) to ~980 s (December) while the suite grew only from ~15k to
~23.6k tests. Measured on the runners with JUnit times, an excimer wall-clock profile per ParaTest worker and
`gc_status()` per test (throwaway branch `ci/test-timing`):

- **Half of all worker time was opcache refusing the cold cache.** `opcache.file_update_protection` (default 2 s)
  never caches a file younger than the *process start* - for a CLI worker that means never. CI starts with an empty
  `var/cache`, so the compiled routes (`url_generating_routes.php` + `url_matching_routes.php`, 2.8 MB, 4,783 routes)
  and translation catalogues were written after the workers started and compiled again on every kernel boot (~40 ms
  each; `Router` skips its own static cache when `opcache.enable_cli` is on). The fresh arrays also fed Symfony's
  `gc_collect_cycles()` after every test and every kernel reboot: GC was 21 % of worker time. `phpunit.xml.dist` sets
  `opcache.file_update_protection=0`: worker time about halved (6,164-7,153 → 3,273-4,266 worker-seconds, GC
  1,301 → 163-268 s), the slowest shard 816-982 s → 460-666 s (two clean runs). Locally the cache is usually
  warm, which is why it never showed there (and why `opcache.enable_cli` "did nothing" in October).
- Not the cost: assertions (1.9 M per run; 871k of them in one 4.8 s test), CSS selectors (parsing a 190 KB page
  into a Crawler takes ~5 ms, one `filter()` ~0.16 ms), kernel boot itself (~1 ms, the container is cached).
- Where the time goes by test type (after the fix): WebTestCase 57 % (8,446 tests, 0.22 s each), KernelTestCase 23 %
  (0.10 s), node/jsdom script tests 17 % (603 tests, 0.91 s each - a new node process per scenario, some with real
  waits of 11-12 s), plain unit tests 3.5 % (7,354 tests, 0.016 s).
- ParaTest ran a shard's classes in suite (alphabetical) order and dealt shards out round-robin: a heavy class late in
  the alphabet started last and finished alone (shard 2: three workers done at ~244 s, the fourth ran
  `PuzzledCardRendererTest`, 157 s, last). Since PR #814: 4 shards, duration sharding + `--order-by=duration-descending`
  from the last green main run's durations - all shards MUST read the same history (`test-history` job), or they would
  disagree on the split and a test would run twice or never (checked: 23,656 tests over 4 shards = main's 3 shards).
- ParaTest hands a whole test class to one worker: a class is a floor for its shard (`PuzzledCardRendererTest` 158 s,
  `NativePageRefreshScriptTest` 135 s, `AddFormListsScriptTest` 130 s after the fix).
- Script tests without real waits or a process per scenario (2026-12-12): a harness runs on the virtual clock of
  `tests/harness-clock.mjs` (setTimeout, requestAnimationFrame and Date.now move only when the scenario waits; the
  production module's own timeouts run untouched) and, with `--serve` (`tests/harness-serve.mjs`), takes one scenario
  per line from `tests/ScriptHarnessProcess.php` - one node process per test class, each scenario in a fresh jsdom
  window (Turbo-based harnesses also import Turbo and the app's modules afresh per scenario). Locally
  `AddFormListsScriptTest` 163 s → 2.6 s, `NativePageRefreshScriptTest` 188 s → 2.7 s, `NativePageCacheScriptTest`
  33-47 s → 0.9 s, `ImportAnswersScriptTest` (clock only) 34 s → 3.8 s; `ParticipantsSheetPeopleScriptsTest` 23 s →
  3.8 s (its harness waited ~20 s for leftover jsdom timers after answering - a harness ends once it has written its
  answer). Still CPU-bound in jsdom, not waits: `CollectionFilterScriptTest`'s 1,754-card sort (the selection
  controller recounts every card after each reconcile chunk).
- Every test client keeps its kernel between requests (PR #819, `tests/KeptKernelBrowser.php` as `test.client`,
  `disableReboot()` - as a FrankenPHP worker): a reboot cost a container rebuild + a full GC per request. The suite
  -10 % worker time, page walks about half (`NativeTitlesTest` 47 → 23 s); `OverridesFeatureFlagEnv` boots the kernel
  again after changing an env flag. `PuzzledCardRendererTest` covers each axis where it varies (PR #813, 157 → ~100 s).
- **Worker memory:** a ParaTest worker keeps ~0.1 MB per test class (median, after GC) plus one-time caches - PHPStan's
  container in the rule test (~100 MB, static by PHPStan's design; a process of its own since 2026-12-31, below), API
  Platform's metadata in the first API test (~25-45 MB). A whole local run (~600 classes per worker) reached
  300-494 MB of the 512 MB limit and crashed a worker now and then. `--max-batch-size=100` (CI and `bin/worktree`; it counts test
  files) starts a worker afresh after 100 classes - a local full run green again (10:46).
- **A worker's opcache needs room (2026-12-19).** Batches of 100 were not enough: workers still died at PHP's 512 MB
  limit or killed by the kernel (exit 137). Every ParaTest worker is a process with an opcache of its own, and a CLI
  process can never empty a full one. The first test on a cold cache alone can load ~11,000 files = the image's 192 MB;
  from then on everything else (routes, translation catalogues of 2-4 MB each) was compiled into the worker's own
  memory. Shard 4/4 measured test by test: 192 MB = opcache full in all 4 first workers, up to 452 MB held, one worker
  killed (`RedisSlidingWindowLimiterTest` forks 24 copies of it); 512 MB = opcache at most 389 MB, at most 112 MB held,
  green. `PHP_OPCACHE_MEMORY_CONSUMPTION=512` was set for tests only: `test.yml` (640 since 2026-12-31),
  `bin/worktree` and the dev `web` service; production keeps the image's value.
- **One test threw a worker's opcache away (2026-12-31).** A worker died at its 512 MB again (required the compiled
  routes, 45 % into group 1/4). Measured per test class, all four groups, no crash in that run:

  | Group (512 MB) | Opcache used at most | Wasted | Keys of 32,531 | Worker's own memory at most |
  |---|---|---|---|---|
  | 1/4 | 415 MB | 0 | 26,171 | 184 MB |
  | 2/4 | 407 MB | 0 | 25,313 | 202 MB |
  | 3/4 | 499 MB | 4 MB | 28,933 | 283 MB |
  | 4/4 | 498 MB | 346 MB in another worker, which was full | 30,132 | 280 MB |

  The waste came from one class: `SystemClockRuleTest` ran PHPStan inside the worker, and PHPStan 2.4 calls
  `opcache_invalidate()` on every file the process has included before it runs an autoloader inside its file-read trap
  (`AutoloadSourceLocator::invalidateIncludedFiles()`; a class of its own stubs triggers it, so no fixture avoids it).
  A CLI process never gets invalidated memory back: everything was compiled a second time into what was left. With
  1024 MB the same test wasted 361 MB and its worker ran out of keys instead. It now runs PHPStan's
  `RuleTestCase` (`SystemClockRuleAnalysis`) in a small PHP process of its own - **never run PHPStan inside a test
  worker.** (The `phpstan` command instead took 11-16 s where this takes 2-3 s on a loaded Mac.) That the
  crashed worker had run this class is likely (same group; in the three measured runs the class that died came after it in the same
  worker), not proven: the log does not say.
- **640 MB on CI:** the 498-499 MB are real use. `ErrorPageViewerTest` and `PuzzledGateTest` boot the app with
  `debug: false`, which loads a second container (+90-117 MB). The runner has 16 GB, at least 10 GB of them stayed
  available. `bin/worktree` stays at 512: four workers of 0.9-1 GB each are close to its container's 4 GB. Larger
  interned strings (64 MB instead of 16) saved up to ~60 MB and were full again, so they were left alone.
- **The number of files is a limit too, and was reached (2026-12-31).** The image's `opcache.max_accelerated_files` 20000
  rounds up to a prime of 32,531 keys, and a file takes one or two. 30,132 were in use when measured; in the first run
  with the line below, a worker of group 2/4 ended with all 32,531 and no memory wasted - every further file then goes
  into the worker's own memory. `test.yml` sets `PHP_OPCACHE_MAX_ACCELERATED_FILES=40000` = 65,407 keys, for ~1.3 MB
  per worker. To measure: `opcache_get_status(false)['opcache_statistics']`, `num_cached_keys` against
  `max_cached_keys`, at the end of a worker. `cache_full` is true for this limit too.
- **A worker says it itself:** when its opcache ended full, waiting for a restart or with more than 100 MB wasted,
  `tests/bootstrap.php` writes one line to `var/opcache-warnings.log`, and CI prints it after the tests (a warning,
  never a failure).
- **Result (2026-12-12):** worker time ~6,500 → ~2,600 s; a PR from push to green 280-312 s, the shards 184-258 s
  (PR #820's run). Runners vary: one main run had a shard whose same classes ran 1.6-1.9x slower. How to keep it
  that way when writing tests: `.claude/rules/testing.md` (make broad tests cheap - never cut what they catch).

## The competing page measured by a browser (`compete-layout.yml`)

A workflow of its own, for pull requests only and never part of the deploy. It runs when the page's templates, styles,
translations or the check itself change (any change of `messages.*.yml` counts: a filter cannot look inside a file).

- `compete page rendered` (our image, Postgres): `CompetePageLayoutTest` writes the page in 6 languages to `var/compete-layout/`.
- `compete page measured` (a plain runner, its own Chrome): `tests/compete-layout.mjs` puts the page into every state of a run on 10
  screen sizes and fails when Finished is not whole on the first screen, moves, or something covers the clock or the hosts' row.

Two jobs, because our image has no browser. The same on a computer: `bin/worktree phpunit
tests/Controller/Compete/CompetePageLayoutTest.php && node tests/compete-layout.mjs` (built styles needed; pictures of every
state with `LAYOUT_PICTURES=<folder>`).

## A big list measured by a browser (`far-rows-browser.yml`)

What the reader looks at stands still while a big collection's list grows, shrinks or gets something above it: jsdom has no layout and
no scroll anchoring. `big list measured` (a plain runner, its own Chrome, nothing installed or built) runs
`node tests/far-rows-browser.mjs`: the real scripts, the page and the server played. Only for pull requests that touch them, never part of
the deploy. The same command runs on a computer, `SERVE=1` for another browser.

## PHPStan and PHPCS (measured 2026-10-04)

Measured side by side on the runners (throwaway workflow on `ci/static-analysis-speed`):

- **PHPStan stays in the app image.** It is a gate, and it must report what it reports locally. On the bare runner,
  PHP was 8.5.11 with a different extension set, and the result cache never matched
  (`metaExtensions`: phpstan-symfony hashes the dumped container, which differed between runs there). Inside the image
  the result cache works: a typical commit takes 5-7s, against ~50s for a full analysis.
  - A full analysis runs whenever the container changes, e.g. any new service class. That is the case where
    `phpstan` can become the slowest gate.
    (Measured again locally 2026-12-08 on PHPStan 2.3.7: a new service class re-analysed one file, not all -
    `docs/worktrees.md`.)
  - `cache:warmup --no-optional-warmers` takes 3s instead of 10s; PHPStan only needs the container dump.
  - "Used memory" sums the parallel workers. 2 GB on a full run is not near any limit.
- **PHPCS runs with its cache** (`phpcs.xml`: `cache` + `parallel`): job time 66-103s down to ~17s on plain
  PHP (`setup-php`). Moved back into the app image once the base image pulled in ~11s: a few seconds slower,
  but the same PHP build as every other job, no extra action and no restore-only vendor cache - and the job is
  advisory and finishes long before the test shards, so it never sets the pipeline's pace.
- The job containers' `Initialize containers` step (pulling the base image) is a fixed cost of every job - see below.

## Mobile apps (`ios.yml`, `android.yml`)

Separate workflows, GitHub-hosted runners only (no self-hosted runner, free plan). They run when a PR or a push to
`main` changes `ios/**` / `android/**` or the workflow itself - **not** for `*.md` or `fastlane/**` (store
listing texts and artwork, checked by `store-listings.yml`) there, which no build reads. No branch protection requires these checks, so a skipped run never blocks a merge;
if they ever become required checks, the path filter must move into a job that always runs and succeeds when nothing
relevant changed (a workflow skipped by `paths` leaves a required check pending forever).

- **Concurrency**: a newer push to the same branch/PR cancels the build in flight (`<workflow>-<ref>` group) - on
  `main` too, unlike `test.yml`. macOS
  runners are the scarce part - 5 at once on the free plan, and on 2026-12-02 several jobs were cancelled after 15-40
  min with "The job was not acquired by Runner of type hosted" when many mobile branches pushed together. A release run
  (`workflow_dispatch`: TestFlight, Play) has a group of its own (`run_id`): never cancelled, never cancels.
- **Timeouts**: iOS build job 30 min, TestFlight 45, Android build 20, Play release 30, plus step timeouts on the iOS
  build (15), simulator wait (10) and tests (18). They bound a stuck job; they do not count queue time, so they do not
  shorten the "not acquired" waits above.
- **iOS** (`macos-26`):
  - `build-for-testing` once (never retried - a build error is real), then the simulator is booted explicitly
    (`simctl boot` + `bootstatus -b`), then `test-without-building` with **one retry** for a failed attempt (a
    simulator that times out launching the app on a busy runner). Each attempt is capped at 8 min
    (`perl -e 'alarm …'`: macOS has no `timeout`), the simulator is rebooted before the second, a pass on the second
    attempt leaves a warning annotation, and every attempt's `.xcresult` is uploaded when the job fails.
    `StoreKitBillingTests` stay skipped on the runner (#524, no Xcode 27 there yet).
  - Before this, ~3.5 of the job's ~5-6 min were the simulator booting inside `xcodebuild test` (build ~50 s, Swift
    packages ~10 s). Booting it **in parallel** with the build was tried first and dropped: the boot starved the
    runner's CPU (XcodeGen 1 s → 33 s, build ~50 s → 6.5 min, job 12 min).
  - XcodeGen is the release binary of a pinned version, checked against the release asset's sha256 and cached
    (`actions/cache`, key = version + sha256), instead of `brew install xcodegen`. Bump: `XCODEGEN_VERSION` +
    `XCODEGEN_SHA256` from `gh api repos/yonaskolb/XcodeGen/releases --jq '.[0].assets[] | select(.name=="xcodegen.zip") | .digest'`.
  - Swift packages are cloned into `ios/build/SourcePackages` (`-clonedSourcePackagesDirPath`) and cached, key =
    `project.yml` (no `Package.resolved` in git - the `.xcodeproj` is generated).
  - Not cached on purpose: DerivedData (a fresh checkout's file times make Xcode rebuild anyway, the whole build is
    ~50 s, and the repo's Actions cache is shared - 4.9 of 10 GB on 2026-12-02). The TestFlight job uses no build
    caches at all, only the cached XcodeGen.
- **Android** (`ubuntu-latest`): `gradle/actions/setup-gradle` (pinned to a commit, v6.4.1) caches the Gradle User
  Home - dependencies, wrapper, build cache - written by `main` runs and read by PR runs, and validates the wrapper jar's
  checksum (`validate-wrappers`, default on). It already did so before 2026-12-02 (cache hits in every run checked; no
  HTTP 429 from Maven Central in the last 62 runs' logs). Not added: setup-java's `cache: gradle` (caches the same files
  twice) and the configuration cache (setup-gradle saves it only with a `cache-encryption-key` secret - a later option,
  the configuration phase is a few seconds here).

Measured on #528 and the first runs after it (2026-12-02; job time on the runner, queue excluded):

| | before | after |
|---|---|---|
| iOS job | median 6.9 min over the 40 green runs before (3.5-16.8); 10.0 min for an old-style run in the same evening window as the new ones | 7.8 / 9.5 / 10.4 min |
| iOS steps | brew XcodeGen ~7 s, `xcodebuild test` 4-7 min (build ~50 s + simulator boot ~3.5 min inside it + tests) | XcodeGen from cache 1-2 s, build 65-85 s, boot 1.7-2.9 min, tests ~1.8 min inside `xcodebuild` (3-5 min step) |
| Android job | median 92 s (Gradle 66 s) | 84 s (Gradle 58 s) |

So the iOS job is about as fast as before, a little faster in the same window; runner speed varies more than
anything these changes save. The gains are elsewhere: fewer macOS jobs queued (superseded pushes cancelled - seen
on main the same evening: "Canceling since a higher priority waiting request for Android-refs/heads/main exists"),
docs/store-only changes skipped, and a simulator boot or launch hiccup costs a retry instead of a red run. Caches:
a PR run restored `xcodegen-macOS-2.48.0-…` and `spm-macOS-…`; the first `main` run after the merge missed both
(caches saved on a PR ref are not visible to `main`) and saved them for later runs. No test retry fired in the first
runs.

## Base image

`ghcr.io/myspeedpuzzling/web-base-php85:main` (repo `MySpeedPuzzling/Docker`,
rebuilt daily, Debian 13 since Docker#10, 2026-12-29) is the job container of the gates, the dev `web` service and the
`FROM` of the production image. Since 2026-10-04 it ships no cmake or -dev
headers (Docker#2), no wkhtmltopdf,
inkscape or librsvg2-bin (Docker#3), and its layers are **zstd**-compressed:
amd64 640 → 348 MB, cold pull on a runner 24-33 s → 11 s. Pulling needs
Docker >= 23 (runners 28, lily 29).

Why the tools could go: the app never shells out; QR codes and vouchers are PNG
endpoints (PDFs for print are made from them outside the app); inkscape was only
ImageMagick's `svg:decode` delegate, and no upload accepts SVG
(`EditProfileFormType` was the last one) and no stored image is one. Every text
the app draws uses its bundled TTF files (`assets/fonts`), never system fonts.

A change to the base image is validated the way myspeedpuzzling.com#235 and
#237 did it: build the Docker repo branch as its own tag (`workflow_dispatch` on
the branch), run the app CI inside it, and compare every image generator and the
upload pipeline pixel by pixel against the current image (temporary
`ImageParityDumpTest` + `base-image-check.yml`, recoverable from those PRs; the
newest version, with a tiled 48 MP HEIC, a tolerance for close pictures and the
time-lapse test with ffmpeg, is in #2173). It does not cover the Puzzled, profile,
story and collage cards: capture those from their tests on both images.

The PHP extensions come from `mlocati/install-php-extensions`, pinned by digest;
Dependabot proposes new versions in the Docker repo (Docker#6 and #7,
2026-12-29) - run the image's workflow on its branch before merging, pull
requests do not build it. It replaced `docker-php-extension-installer`,
which is discontinued and knew excimer only from PECL (last release 1.2.6);
the new one installs from Packagist too. The app has nothing to change for it:
the Xdebug ini keeps the name the Dockerfile removes. The extensions themselves
have no pinned version.

libheif, which decodes the HEIC and AVIF photos people upload, is Debian's own
package since Debian 13 (Docker#10), so its security fixes come with the daily
rebuild; before, we compiled it. Its codecs are separate `libheif-plugin-*`
packages, and the build fails when HEIC or AVIF cannot be read and written.

ImageMagick is version 7 since Debian 13. Its policy (`imagemagick-policy.xml` in
the Docker repo) allows **only** JPEG, PNG, GIF, WebP, HEIC, AVIF and its own plain
colours and gradients, and no external programs: most of its security holes are in
decoders of formats nobody sends us. A new format in the app (SVG, TIFF, PDF, …)
must be added there first.

What else changed with Debian 13 (#2172, #2174): ICU 76 writes English dates with a
weekday and no year without the comma ("Sun 4 Oct") and German months in digits
without the zero ("3/2021"); ffmpeg is 7.1; a HEIC keeps its wide colour profile
(before, colours were stored duller) and an AVIF upload stays an AVIF (before, it was
saved as HEIC data in a `.avif` file).

The daily rebuild runs without the build cache (Docker#9), so Debian's fixes
arrive within a day; before, it changed nothing until FrankenPHP published a new
base image.

Rollback: `docker buildx imagetools create -t ghcr.io/myspeedpuzzling/web-base-php85:main
ghcr.io/myspeedpuzzling/web-base-php85@<previous digest>`, then push to main
(the next build uses it). Digests: before Docker#2
`sha256:75d4a8165fdea5ba821601b427f68e9ef0a336f32001392d4793589c31b4e5a6`,
before Docker#3 `sha256:3ebd588bef8eb04f1c483351623ec67267f739d31f231c7d9e7850d64134f511`,
before Docker#6 `sha256:43c58a5cd816b0a8154f26183d993f07bf7448a024ff85fdc1ef1088f82b03fc`,
before Docker#8 `sha256:99187cf9931c90b38204682597b7d148de9fa88ddbac52a31039c44df22aca1d`
(that one has the old libheif with the security holes - only for an emergency),
before Docker#10 (the last one on Debian 12)
`sha256:beebce0c84113240107c4e6cdcfb88fefe132fa1597b9470dff7dbc382199566` - going
back to it also needs #2174 reverted, its tests expect the dates of Debian 13,
before Docker#12 (its Caddyfile compresses a Live Component's answers too, `application/vnd.live-component+html`)
`sha256:2613772e06a3b259678c9880ff1ddc87a69a98f1c4799c331433f26bb3ee6148`; with Docker#12, 2026-12-30, it is
`sha256:98dc033f9ed54370589cefa4241004d6d7c1e1f6255b038331998d3af5f078c8`.

## Known holes in packages (`dependencies.yml`)

Two things watch for them since 2026-12-30:

- **GitHub's alerts** (Security tab of the repository) list every known hole in every lock file, `tools/` too. Only the
  alerts are on: nothing opens pull requests by itself.
- **`dependencies.yml`** runs on a pull request that changes the packages, every day, and by hand. PHP: any known hole
  fails it, development packages too. JavaScript: high and critical ones in what reaches the browser, which is
  `dependencies` in `package.json` - so a package the site's code imports belongs there, not in `devDependencies`
  (tom-select moved). Symfony's own `@symfony/ux-*` come from Composer and are checked there.

It is **not** part of `test.yml` on purpose: a hole is published at any hour (two for openspout, which only our tests use,
came 90 minutes before the Debian 13 release), and that must not stop a deploy that has nothing to do with it.

## Carried build assets

Each image carries recent builds' hashed `/build` files (see
`.docker/merge-previous-build.php`, age-based retention). They come from the
tiny `website:build-assets` image (Dockerfile target `build-assets`), which every
main build pushes after the app image; builds are serialized
(`concurrency: docker-build-main`) so the chain stays complete. If the tag is
missing, the `docker` job seeds it from `website:main` (one-time ~30 s).

## Operations

- Redeploy / roll back: re-POST the webhook with `tag=sha-<7 chars>` of a prior
  build, or queue a lily job by hand (see the production access notes), or re-tag
  `website:main` with `docker buildx imagetools create`.
- A failed deploy job never touches production: lily keeps the previous
  generation. Re-run the job.
- Locally: `vendor/bin/paratest --testsuite "Project Test Suite"` runs what one
  CI shard runs, all shards at once.
