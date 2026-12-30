---
paths:
  - "tests/**"
  - "phpunit.xml.dist"
  - ".github/workflows/test.yml"
---

# Useful tests that stay fast

The suite exists to catch real regressions, so broad tests are welcome: walks over every page, every locale, every
style or every combination often find what a single case misses. CI should still go from push to green in under 5
minutes, and every test is paid on every push. So write the useful test, then make it cheap. Measured on the runners
(2026-12-12, `docs/ci-pipeline.md` "Test suite speed"):

| kind | cost per case | share of CI time |
|---|---|---|
| plain unit test (`TestCase`) | ~0.02 s | 3 % |
| `KernelTestCase` (container, DB) | ~0.1 s | 23 % |
| `WebTestCase` request (full page) | ~0.2 s per page, more for listings | 57 % |
| node/jsdom script test | ~1-3 s per node process | 17 % |

Assertions, DomCrawler parsing and CSS selectors cost almost nothing (1.9 M assertions per run took seconds). Time
goes into **rendering pages, booting kernels, starting processes and waiting**. Assert as much as is useful; cut the
renders, boots, processes and waits instead.

## Pick the level that sees the behaviour

- A rule table, a calculation or a list of patterns (path configuration, formatting, plural choice) is checked by
  calling its class: all cases at the cost of one test. Use a page only when the page is what might break (routing,
  the template, the response).
- A page or flow gets a few functional tests (guest, member, the form saves and redirects, the access rule). A detail
  inside it can be asserted on a render that a test already does.
- Privacy and visibility canaries (`BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`, ...) stay
  and grow: a new surface is one more case in them.

## Make broad tests cheap

- **One render, many assertions.** When several properties of the same page or image matter, render it once and
  check all of them, rather than once per property.
- **Page walks keep one kernel.** Every test client keeps its kernel between requests (`tests/KeptKernelBrowser.php`,
  as a FrankenPHP worker does: services reset between requests, no container rebuild + full GC per request).
  `NativeTitlesTest`'s ~400-request walk went from 47 s to 23 s in CI. A test that changes the environment between
  requests boots the kernel again (`OverridesFeatureFlagEnv` does it for you). A test that fails only because the
  kernel was kept has found a service that leaks one request's state into the next, in production too: fix the
  service (`ResetInterface`), not the test.
- **Combinations: cover each axis where it actually varies.** Before a full product, ask what each dimension
  changes. If contrast depends on the style and text width on the locale and tier, a matrix that covers every locale,
  every tier and every style, with each one at its hardest case, keeps every guarantee at a fraction of the renders
  (`PuzzledCardRendererTest`, 157 s → ~70 s in CI). A full product is right when the dimensions really interact, or
  when each case is cheap (unit level).
- **Build expensive fixtures once per class** (a static memo or `setUpBeforeClass`): generated images, big files,
  parsed documents, seeded data that the tests only read.
- **Volume tests** ("2,000 rows with flat memory") prove their point with one big case.

## Spread the time across workers

ParaTest gives a whole test class to one worker, and the shards are dealt out by each class's last duration with the
slowest classes running first. A class can never finish faster than its own duration, so one 150 s class sets the
floor of its shard. Data sets of one class stay on that one worker. **Split a class that grows past ~60 s into
several classes** (per locale group, per area of the walk), and the work then runs in parallel.

## Counting statements

- **An answer kept for 1-3 seconds is no warm cache.** The test's pool drops it by the real clock (`SharedAnswers`,
  `OnlineBoard` 2 s, `PartnersOfEvent` 3 s, the studio's state 2 s), so on a slow machine one view finds it and the other
  builds it again: "20 is identical to 18". Two views are compared with that answer built anew by both
  (`OnlineBoard::forget()` right before the counted request); a test of the kept answer itself gives it up to three reads,
  or puts the pool in memory on the test's clock (`LoungeVenueQueryCountTest`).

## Script tests (node + jsdom)

- **No real waits.** Use a controllable clock or the module's injectable timeout. An 11-second `bodyDelayMs` costs
  11 seconds on every push.
- **A harness with real Stimulus** (`tests/*-harness.mjs`) puts in `tests/harness-clock.mjs` and waits with
  `clock.advance(ms)`: `setTimeout(resolve, 20)` loses against two animation frames in a row on a busy CI machine. It starts with
  `const application = new Application(root); await application.start();` - `Application.start()` does not say when it runs.
  An error in a timer lands in `clock.errors`: assert that it is empty. Real time (Bootstrap's transitions): an `until(done)`
  with a high cap.
- **One node process per class, not per scenario**, wherever scenarios are independent. The harness runs a list of
  scenarios, each in a fresh window, and every test method asserts on its own scenario's result.

## Check the cost

- Time a new or changed class (`bin/worktree phpunit <file> --log-junit var/j.xml`). The machine is shared and
  noisy, so compare before and after under the same conditions. CI's per-class times are in the `junit-*` artifacts
  of every run.
- A method over ~5 s or a class over ~30 s in CI says in its docblock why it needs the time.
- Never read the real clock in tests (`SystemClockCoverageTest`).
