# Worktrees: `bin/worktree`

Many Claude Code sessions work at once, each in its own git worktree under `.claude/worktrees/`. All of them run PHP in
the **same Docker Desktop VM** (8 vCPUs / 8 GB in 2026-12). On 2026-12-08 that VM sat at a load of 55-70 with 1-2 GB
of its swap in use, and the Docker daemon took over a minute to answer `docker ps`. The cause was not one tool but how
the worktrees ran them: every session improvised its own `docker run`, every run took every CPU, a new worktree
started PHPStan with an empty result cache, and nothing limited how many ran at once.

`bin/worktree` is the one way to run PHP in a worktree. The main checkout keeps `docker compose exec web …`; the
script refuses to run there.

## Commands

| Command | What it runs |
|---|---|
| `bin/worktree checks` | every gate after a PHP change: `phpcbf`, `phpcs`, PHPStan, ParaTest, `doctrine:schema:validate` (on the worktree's test database), `cache:warmup` |
| `bin/worktree phpstan [args]` | `cache:warmup --no-optional-warmers` + full PHPStan analysis |
| `bin/worktree test [args]` | ParaTest, `Project Test Suite` (`--filter=…` and other args are passed on) |
| `bin/worktree phpunit <files…>` | PHPUnit on single files or directories |
| `bin/worktree cs` / `cs-fix` | PHP_CodeSniffer check / fix |
| `bin/worktree console <args>` | `bin/console` (dev environment) |
| `bin/worktree composer <args>` | Composer |
| `bin/worktree run <command…>` | anything else in the same container |
| `bin/worktree status` | vendor, test database, result cache, busy slots |
| `bin/worktree cleanup` | drops the worktree's test databases, deletes its Xcode DerivedData (`~/Library/Developer/Xcode/DerivedData/*` whose `WorkspacePath` is inside the worktree) and its own simulators/emulators (named `wt_<slug>` or `wt_<slug>-…`; a booted or running one is left with a message) - before `git worktree remove`. The shared devices (`msp-iphone`, `msp_pixel`, `msp_play`, Xcode's standard ones) never match |

## What it does

- **Caps every container**: 4 CPUs and 4 GB (`WORKTREE_CPUS`, `WORKTREE_MEMORY`). PHPStan reads the cgroup quota and
  starts 4 workers; ParaTest gets `--processes=4` (`WORKTREE_TEST_PROCESSES`).
- **Slots**: `phpstan`, `test` and `checks` wait for one of a few host-wide slots (`/usr/bin/lockf` on
  `var/worktree-slots/slot-N.lock` of the main checkout). Default, read from Docker Desktop's settings file: one per
  4 VM CPUs and per 4 GB of VM memory above 3 GB, whichever is lower (8 CPUs / 8 GB = 1 slot, 12 CPUs / 16 GB = 3);
  `WORKTREE_SLOTS` overrides it. `phpunit` (one process, capped) skips the queue: a single test file must not wait
  behind another worktree's 13-minute suite. Memory is the tighter limit: a ParaTest container with 4 workers took 2.3-2.7 GB, and
  two of them pushed the 8 GB VM 3.2 GB into its 3.5 GB swap (2026-12-09). Ten sessions then queue instead of pushing the VM
  into swap, which makes every one of them slower. A waiting job says so once.
- **PHPStan result cache seeding**: the first `phpstan`/`checks` of a worktree copies `var/phpstan` from the freshest
  sibling checkout (main or another worktree) with the same `composer.lock`, as an APFS clone (instant, no extra disk).
  This is safe: the cache records every file's hash and the metadata it was built with (PHPStan, PHP, extensions,
  `composer.lock`, config), and PHPStan re-analyses whatever differs - another branch's cache only costs the files that
  differ. Every worktree is mounted at `/app`, so the paths match.
- **vendor/**: the main checkout's, mounted read-only, while `composer.lock` is the same; otherwise the worktree gets
  its own (a clone of main's brought up to its lock by `composer install`). `node_modules/` and `public/build/` are
  borrowed from the main checkout the same way when the worktree has none.
- **Test database**: `sp_<worktree>_test` (ParaTest clones `…_test_<N>` from `…_test_template`, `tests/bootstrap.php`).
  Tests run through `bin/worktree phpunit` / `test`, never `bin/worktree run vendor/bin/phpunit`: that one gets the
  development database's address. The bootstrap replaces its database, so it refuses a name without `_test`.
  An older worktree's own `.env.test.local` `DATABASE_URL` wins.
- **No Xdebug**: the container skips the image's entrypoint, so the extension is not loaded.
- **Ctrl-C / a killed session** stops the container too (`docker kill` in a trap), so a slot is never held by an
  orphan.

## Measured (2026-12-08, PHPStan 2.3.7, 4 CPUs, VM under load)

| PHPStan run | Time |
|---|---|
| Cold - no result cache (what every new worktree did) | 122 s, ~8 CPU-minutes, ~1 GiB |
| Seeded from main's cache one day and five commits old | 30 s (1,382 files re-analysed) |
| Fresh worktree off main, seeded, PHPStan 2.4.0 (2026-12-09) | 22 s incl. the first container warmup (0 files re-analysed); rerun 6 s |
| Warm, nothing changed | 5 s |
| Warm + one new service class | 13 s (1 file re-analysed) |
| Any run with a list of files | no cache at all: "Result cache not used because only files were passed" |

Of 13 worktree result caches written on 2026-12-08, 12 had done a full analysis that same day.

- Xdebug loaded in debug mode (the compose `web` service had `XDEBUG_MODE: debug`) made the tests **2.3x** slower
  (`tests/Value`: 13.8 s vs 5.8 s). Jan's local, gitignored `compose.override.yml` now sets
  `XDEBUG_MODE: ${XDEBUG_MODE:-off}` for `web`: `XDEBUG_MODE=debug docker compose up -d web` to debug.
- PHPStan's `parallel.loadLimit` does nothing in 2.3.7/2.4.0: it never reads the system load (it reported 8 usable
  cores at a load of 60). Its cgroup CPU quota detection does work, which is why the script caps with `--cpus`.
- ParaTest counts CPUs without the quota (still 8 under `--cpus=3`), hence the explicit `--processes`.

## PHPStan configuration (`phpstan.neon`)

- `parallel.maximumNumberOfProcesses: 4` - the GitHub runner has 4 vCPUs, so CI is unchanged; locally no single run
  takes the whole VM. `parallel` does not invalidate the result cache.
- `resultCacheSkipIfOlderThanDays: 30` (default 7) - the cache records its last full analysis; after that many days
  PHPStan throws it away and starts over, in every checkout, seeded ones included. Incremental results stay correct
  (every file is hashed); the periodic full run only guards against a missed dependency.
- PHPStan 2.4.0. Its turbo extension (native code shipped in `vendor/phpstan/phpstan/turbo-ext/`) was already active
  on 2.3.7: PHPStan restarts itself with it (`-d extension=…phpstan_turbo-8.5-zts.so` in `ps`); nothing to configure.
  `vendor/bin/phpstan diagnose` describes it. 2.4.0 adds speed-ups (native parser, PHPDoc parsed once, worker data in a
  spool file) and reports about 65 new findings, fixed with the upgrade.

## Docker Desktop VM

The Mac has 14 cores and 36 GB; Docker gets 8 CPUs / 8 GB. Raising it helps only together with the caps above (more
vCPUs alone means more workers per run and more memory per run).

- **CPUs are not reserved**: a vCPU is a host thread; idle ones leave the cores to macOS apps. 12 is safe.
- **Memory is reserved in practice**: Apple's Virtualization framework allocates guest memory when the guest touches
  it, and Docker Desktop does not give freed memory back while containers run (no free page reporting; Resource Saver
  only stops the VM when *no* container runs). After a day the VM holds its whole limit. 16 GB leaves ~20 GB to macOS;
  restarting Docker Desktop gives it all back.

## Not done / ideas

- The test database of a new worktree is built from migrations + fixtures on its first test run. Seeding it from the
  main checkout's template (`CREATE DATABASE … TEMPLATE`) would save that, but only while the migrations are the same.
