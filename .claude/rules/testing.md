---
paths:
  - "tests/**"
  - "phpunit.xml.dist"
  - ".github/workflows/test.yml"
---

# Writing tests that keep CI fast

CI must stay under 5 minutes from push to green. The suite has ~24k tests across 4 ParaTest shards, and every test
you add is paid on every push. Measured on the runners (2026-12-12, `docs/ci-pipeline.md` "Test suite speed"):

| kind | cost per test | share of CI time |
|---|---|---|
| plain unit test (`TestCase`) | ~0.02 s | 3 % |
| `KernelTestCase` (container, DB) | ~0.1 s | 23 % |
| `WebTestCase` request (full page) | ~0.2 s per page, more for listings | 57 % |
| node/jsdom script test | ~1-3 s per node process | 17 % |

Assertions, DomCrawler parsing and CSS selectors cost almost nothing. 1.9 M assertions per run took seconds. What
costs is **rendering pages, starting processes and waiting**.

## Test at the lowest level that can see the behaviour

- **Logic goes to the service or value object, not through HTTP.** A table of rules, a calculation or a regex list
  (path configuration, formatting, plural choice) is tested by calling the class, all cases in one test. Do not
  request a page 40 times to read one value out of each response.
- **A page gets a few functional tests.** It renders for a guest and for a member, the form saves and redirects, and
  the access rule holds. Each one renders the page once. Details inside the page (one label, one badge) belong to the
  Twig component's or the query's own test.
- **Privacy and visibility canaries stay** (`BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`, ...).
  They protect real guarantees across surfaces. Add a new surface to them as one more case, never as a new class that
  renders every surface again.

## No page walks and no Cartesian products

- **Never loop over many pages or all 6 locales inside one test method.** ParaTest gives a whole class to one worker,
  and one method can't be split, so a 400-request walk sets the floor of its shard (`NativeTitlesTest` took 171 s).
  If every locale must be checked, use a data provider so the cases spread out, or check the translations directly
  (catalogue, `TranslatorInterface`) instead of rendering pages.
- **Cover each axis where it matters, not every combination.** If contrast depends on the style and text width on
  the locale, check each locale once and each style once. Don't check every locale in every style.
  `PuzzledCardRendererTest` went from 157 s to ~70 s this way without losing a guarantee.
- **Build expensive fixtures once per class** (static memo or `setUpBeforeClass`): generated images, big files,
  parsed documents. They must not be rebuilt for every data set.
- **Volume tests** ("2,000 rows with flat memory", "the largest file") are fine, but one case each. Don't add data
  sets to them.

## Script tests (node + jsdom)

- **Never wait real time.** Use a controllable clock or the module's injectable timeout. An 11-second `bodyDelayMs`
  costs 11 seconds on every push.
- **One node process per class, not per scenario** wherever scenarios are independent. The harness runs a list of
  scenarios, each in a fresh window, and every test method asserts on its own scenario's result.

## Budgets

- A test method over ~5 s or a class over ~30 s in CI needs a reason in its docblock. A class over ~60 s is split or
  made cheaper. ParaTest deals classes to shards by duration and runs the slowest first, so a class can never finish
  faster than its own duration.
- Before you finish a test class, check how long it takes (`bin/worktree phpunit <file> --log-junit var/j.xml`). The
  machine is shared and noisy, so compare relative numbers.
- Never read the real clock in tests (`SystemClockCoverageTest`).
