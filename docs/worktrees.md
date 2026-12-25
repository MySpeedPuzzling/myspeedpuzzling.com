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
| `bin/worktree phpunit <files…>` | PHPUnit on test files or directories; one file runs at once, anything more waits for a slot |
| `bin/worktree cs` / `cs-fix` | PHP_CodeSniffer check / fix |
| `bin/worktree console <args>` | `bin/console` (dev environment) |
| `bin/worktree composer <args>` | Composer |
| `bin/worktree run <command…>` | anything else in the same container |
| `bin/worktree serve [options]` | the worktree's web server for a browser, see "Web server" below; `serve stop`, `serve logs` |
| `bin/worktree status` | web server, vendor, test database, result cache, busy slots; test databases left behind by worktrees that are gone (only listed, nothing is dropped) |
| `bin/worktree cleanup` | stops the web server, drops the worktree's test databases, deletes its Xcode DerivedData (`~/Library/Developer/Xcode/DerivedData/*` whose `WorkspacePath` is inside the worktree) and its own simulators/emulators (named `wt_<slug>` or `wt_<slug>-…`; a booted or running one is left with a message) - before `git worktree remove`. The shared devices (`msp-iphone`, `msp_pixel`, `msp_play`, Xcode's standard ones) never match |

## What it does

- **Caps every container**: 4 CPUs and 4 GB (`WORKTREE_CPUS`, `WORKTREE_MEMORY`). PHPStan reads the cgroup quota and
  starts 4 workers; ParaTest gets `--processes=4` (`WORKTREE_TEST_PROCESSES`).
- **Slots**: `phpstan`, `test` and `checks` wait for one of a few host-wide slots (`/usr/bin/lockf` on
  `var/worktree-slots/slot-N.lock` of the main checkout). Default, read from Docker Desktop's settings file: one per
  4 VM CPUs and per 4 GB of VM memory above 3 GB, whichever is lower (8 CPUs / 8 GB = 1 slot, 12 CPUs / 16 GB = 3);
  `WORKTREE_SLOTS` overrides it. `phpunit` with exactly one test file (one process, capped) skips the queue: it must not
  wait behind another worktree's 13-minute suite. With several files, a directory or no file at all it takes a slot like
  `test` - until 2026-12-24 such runs of hundreds of tests went beside the queue. Memory is the tighter limit: a ParaTest container with 4 workers took 2.3-2.7 GB, and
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

## Web server: `bin/worktree serve`

For looking at a branch in a browser (Chrome, Selenium, a simulator). It starts FrankenPHP in worker mode in the
background, waits until the first page has answered (10-30 s, the container is compiled) and prints the addresses:

```bash
bin/worktree serve                                        # the database of the .env files
bin/worktree serve --database sp_<slug>_test_walk   # an own copy of the data for a walk that writes; `cleanup` drops it
bin/worktree serve -e APP_DEBUG=0 -e MAILER_DSN=null://null
bin/worktree serve stop
```

- **Without `--database` it is the shared dev database**: a walk that writes, or a branch with migrations, gets its own.
- **Port**: always the same one for a worktree (18200-18899, from its name; the next free one when taken), or `--port`.
  Open it as `http://127.0.0.1:<port>`, never `localhost`: cookies ignore the port, so the dev site would sign you out.
  Two worktrees at once share `127.0.0.1` the same way - `http://<anything>.localhost:<port>` keeps them apart.
  Other containers reach it as `http://wt-<slug>-serve:8080`.
- **Edits show up by themselves**: FrankenPHP watches `src/`, `config/`, `templates/` and `translations/` and restarts its
  workers (1-3 s). A changed `.env` or `public/index.php` needs `serve` again, which replaces the running server.
- **Assets**: the worktree's own `public/build`, else the main checkout's. `/build`, `/img` and `/fonts` are sent with
  `no-cache` instead of the image's long cache: a dev build's `app.js` keeps its name when it changes. The site's service
  worker still caches them (`/-/reset` clears it, with the login).
- **Limits**: 2 workers (`WORKTREE_SERVE_WORKERS`; one person looks at it, see "Measured"), `WORKTREE_CPUS`, 2 GB (`WORKTREE_SERVE_MEMORY`). One server per
  worktree; to compare with main, make a worktree of main and run it there.
- **An older branch without the command**: run `/Users/janmikes/www/speedpuzzling.cz/bin/worktree serve` from inside the
  worktree.

Not `php -S`, which sessions used before: it is slower, hides state leaking between requests (production runs worker
mode), needs a router script to serve `/build` and always reads as `unhealthy`. Headless Chrome on `/login`, dev mode,
3 CPUs, median of 6 rounds on a busy Mac (2026-12-23):

| Server | Server response | First load | Second load | Downloaded |
|---|---|---|---|---|
| `php -S`, 6 processes | 510 ms | 853 ms | 560 ms | 14.2 MB |
| FrankenPHP, no worker | 499 ms | 825 ms | 447 ms | 3.0 MB |
| FrankenPHP, 4 workers | 134 ms | 406 ms | 201 ms | 3.0 MB |

2 workers instead of 4 (default since 2026-12-24), three signed-in pages with their frames, median of 6 loads, two
rounds on a busy Mac: 660 MB instead of 730 MB after the pages, all of a page there in 0.7-1.1 s instead of 0.7-0.9 s.

## Panther tests: a real browser

`tests/Panther` runs neither on CI nor in `checks`: only when asked. In a worktree it needs a server in the **test**
environment and a Chrome of its own (the compose services `web-test` and `chrome` serve the main checkout's code). `<slug>`
and the test database are what `bin/worktree status` prints; the server's name has `-` where the slug has `_`:

```bash
# .env.test.local (not in git), once:  PANTHER_SELENIUM_HOST=http://wt-<slug>-chrome:4444
#                                      PANTHER_EXTERNAL_BASE_URI=http://wt-<slug>-serve:8080
bin/worktree phpunit tests/DatabaseClockCoverageTest.php        # any test: makes the test database and its template
docker run -d --rm --name wt-<slug>-chrome --network speedpuzzlingcz_default --shm-size=2g --cpus=3 --memory=3g \
    -e SE_NODE_MAX_SESSIONS=4 seleniarm/standalone-chromium:latest
APP_ENV=test bin/worktree serve -e FRANKENPHP_WORKER= --database sp_<slug>_test
bin/worktree phpunit tests/Panther --testdox                    # 65 tests, 5-9 minutes; or one file
bin/worktree serve stop && docker rm -f -v wt-<slug>-chrome
```

- **`FRANKENPHP_WORKER=` (empty) is needed**: every test has its own database, whose address the server reads anew with
  each request (`var/panther_db_url.txt`, `public/index.php`); a worker would keep the first one.
- The page's scripts and styles are the worktree's `public/build`, else the main checkout's: build your own when they differ.
- Pictures of failed tests are in `var/error-screenshots/`, the server's errors in `var/log/test.log`. "Database
  speedpuzzling_panther_… does not exist" there is a page's late request after its test had ended.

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

The first `phpunit <one file>` of a new worktree takes 36-49 s, the next ones 5-6 s (2026-12-24, load 13-20). An empty
Symfony test cache costs about 15 s of that, the missing test database about 11 s, both together up to 43 s - once per
worktree. Neither is seeded from a sibling, on purpose:

- **Test cache** (`var/cache/test`): Symfony and Twig compare file times, not contents. A copy written after this
  worktree was checked out counts as fresh although it was built from another branch's code. With its time set back
  everything is built again and nothing is saved. (PHPStan's cache is different: it records every file's hash.)
- **Test database**: the hash that decides about a rebuild (`tests/bootstrap.php`) covers migrations and fixtures, but
  the schema is created from the entities and the fixtures run the handlers in `src/`. A template chosen by that hash
  could hold another branch's schema or data. Safe would only be a template of exactly the same code, which hardly ever
  exists while main moves several times a day.
