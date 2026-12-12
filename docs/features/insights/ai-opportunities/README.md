# AI opportunities: research, analysis and decision tracker

Research of 2026-12-11 into what MySpeedPuzzling can do with AI models: with the image-pipeline data, with models that
"see" puzzles, and with the rest of our data (times, collections, wishlists, market, notifications, moderation). It
also covers server resources, benchmarks, APIs and the pgvector rollout. **This README is the tracker:** each
proposal has an id and a status, and gets a decision here (implement / defer / decline) with a date and a reason.

**The big picture, one page:** https://claude.ai/artifact/K3T2zxcp1vGR3dp1cgMSnR ("All AI opportunities": the map of all
59 ids, filterable catalogue, 13 flagships, one roadmap, data, benchmarks, models, care points). Its source is
[`page/index.html`](page/index.html): edit it there and republish to the same artifact (slug
`921c0719-778c-4e8a-ae30-a7ea3201bdbe`) when statuses or ideas change, so the page and this tracker never drift.

**Where the models are built:** the public repository [myspeedpuzzling/ai](https://github.com/myspeedpuzzling/ai)
(local `~/www/myspeedpuzzling/ai`, Python). It trains and scores on exports from the internal API and pushes results
back; MSP stores and shows them and never waits on it. Its `docs/roadmap.md` holds the preparations P0-P7.

## Files

| File | What | Page (claude.ai) |
|---|---|---|
| [01-picture-data.md](01-picture-data.md) | What the stored picture data can do: per-analyzer inventory (size, who reads it), 17 ideas, care points, recommended order | [open](https://claude.ai/artifact/2C58ALQzqsbMTHv4qmVSMa) |
| [02-ai-that-sees-puzzles.md](02-ai-that-sees-puzzles.md) | Vision features: 6 flagships with mocks, competitor scan (Puzzlr, Lens, Vivino, eBay…), models + licences, 3-layer architecture, all 38 ideas, roadmap, care points | [open](https://claude.ai/artifact/VPDMux4KhLCLtndAg2q5aq) |
| [03-ai-on-all-puzzle-data.md](03-ai-on-all-puzzle-data.md) | Non-picture data: the data ledger, what already runs, "speed ≠ liking", 8 flagships, combination matrix, 18 inspirations, models, "Can lily run it?", API costs, care points, roadmap, start collecting now | [open](https://claude.ai/artifact/GTn4Te4H2RdPLSX7dXCECm) |
| [04-servers-and-benchmarks.md](04-servers-and-benchmarks.md) | **Measured** SigLIP 2 benchmarks (Mac + lily, fp32/int8, bursts of 20/30/100), what lily can carry at half its CPU, Hetzner offers, where APIs help | - |
| [05-pgvector.md](05-pgvector.md) | Why vectors stay in Postgres, the image, the rollout (done), local pgvector numbers, the next app PR | - |
| [06-production-facts.md](06-production-facts.md) | The production numbers the analysis stands on (snapshot 2026-12-11) | - |
| [07-prediction-v9.md](07-prediction-v9.md) | What the AI side can add to prediction model v9 (solo, pairs, teams): where v8 loses precision, 7 opportunities in order, who does what | - |
| [08-precise-prediction-research.md](08-precise-prediction-research.md) | The most precise prediction model: literature (response-time models, timeSVD++, TrueSkill Through Time, team process loss, conformal windows, picture complexity), two experiments on our data, one architecture, ranked plan, lily vs Mac | - |
| [09-out-of-the-box.md](09-out-of-the-box.md) | Vectors of improvement (tested: own trend does not help the next solve), picture → personalised puzzle vector, piece-ambiguity measure, other approaches judged (sequence models, GNN, TabPFN, laps), ranked | - |
| [10-gap-experiments.md](10-gap-experiments.md) | Where predictions miss most (gap map in plain numbers) and each experiment's result: describe (no, twice), v9 long-gap fade (shipped), pairs/teams headroom, lily picture latency | - |
| [tools/](tools/) | Benchmark scripts (`siglip_bench_lily.py` + runner, Mac scripts) and the pgvector smoke SQL | - |

The three earlier pages the big one merges (kept for their UI mocks; private claude.ai artifacts): picture data https://claude.ai/artifact/2C58ALQzqsbMTHv4qmVSMa ·
vision https://claude.ai/artifact/VPDMux4KhLCLtndAg2q5aq · all data https://claude.ai/artifact/GTn4Te4H2RdPLSX7dXCECm.
Earlier, related: [../data-opportunities.md](../data-opportunities.md) (October data list), [../image-pipeline.md](../image-pipeline.md)
(runbook), [../tags.md](../tags.md), [../STATUS.md](../STATUS.md).

## Key findings (short)

1. **We have both sides**: AI facts about 49,556 puzzle pictures and ~630k real solves. Nobody else found has both. The
   closest competitor (iOS Puzzlr) does box OCR, batch scan, timelapse and finish prediction, but has nothing that
   understands the pictures.
2. **~1.9 GB of the 2.4 GB of picture data is never read by the site**: captions, look-alikes (`neighbours`), box text,
   barcodes and every embedding.
3. **Speed says nothing about liking**: the re-solve rate is ~33 % in every quartile of actual/predicted time
   (177k first tries). A taste model needs its own signals (06, 03).
4. **Lily can run word search, nothing heavier**: query encoding 0.2-0.25 s (fp32, 4-8 threads), ~10 queries/s at
   int8 - but int8 dynamic quantisation is too lossy (cosine 0.90). Camera recognition goes on the phone; language
   models go to the API (Haiku 5.5: coach notes ≈ $10-15/month). (04)
5. **pgvector is live** on production and sandbox (image 18.7 + pgvector 1.0.0, 55 s maintenance page); the
   extension is available, not created yet. (05)

## Status values

`proposed` (analysed, no decision) · `implement` (decided, planned) · `in progress` · `done` · `deferred` (good, not
now - say until when or what) · `declined` (say why). Effort as on the pages: S ≈ days, M ≈ a week or two, L ≈ more.
Needs: **ready** = stored data is enough · **model** = new model or live inference · **capture** = new photos/video/
input from players · **infra** = pgvector, encoder service or app bridge first.

## Tracker

Sources: 01 = picture data, 02 = vision, 03 = all data. Where pages overlap, the proposal is listed once.

### Infrastructure (enablers)

| Id | Proposal | Needs | Status | Decision / notes |
|---|---|---|---|---|
| AI-I1 | pgvector on production + sandbox (own image) | - | **done** 2026-12-11 | lily.srv D119; [05](05-pgvector.md) |
| AI-I2 | App: dev + CI on the image, `CREATE EXTENSION`, DBAL `halfvec`, `puzzle_embedding` table + HNSW, fill from `embed_siglip2` | I1 | **done** 2026-12-11 | #747 + #752, live; backfilled 49,577 × 2 (5 hidden puzzles left out), 407 MB incl. 128 MB HNSW; [05](05-pgvector.md) "Built" |
| AI-I3 | Query text encoder service on lily (SigLIP 2 text tower, capped container, cache, queue limit, name-search fallback) | I2 | proposed | needs a better quantisation than dynamic int8 or fp32; [04](04-servers-and-benchmarks.md) |
| AI-I4 | Native camera bridge in the iOS + Android shells (iOS: Apple Vision feature print on device) | - | proposed | none of the shells has it yet |
| AI-I5 | Claude API integration (Haiku 5.5 for notes / Q&A / box reading; Batch for moderation) | - | proposed | costs in [04](04-servers-and-benchmarks.md) §5 |

### Catalogue

| Id | Proposal | Src | Effort | Needs | Status | Decision / notes |
|---|---|---|---|---|---|---|
| AI-01 | Catalogue autopilot: likely duplicates, missing/wrong EANs, piece mismatches, artist signatures → **change proposals** for moderators | 01, 02 | S | ready | proposed | 01's #1 recommendation (631 dups, 52+52 EANs, 206 pieces, 6,593 signatures) |
| AI-02 | Add a puzzle from one photo (name, brand, pieces, EAN, code, artist read from the box) | 02 | M | model (API/OCR) | proposed | |
| AI-03 | Duplicate warning by picture while adding | 02 | M | model | proposed | pairs with AI-02 |
| AI-04 | Cleaner pictures (crop/straighten box photos) | 02 | S-M | model | proposed | |
| AI-05 | Box facts on the puzzle page (from box text) | 01 | S | ready | proposed | |
| AI-06 | Alt text and captions from `describe` | 01 | S | ready | proposed | 01's #3; accessibility + image SEO |

### Discover and explore

| Id | Proposal | Src | Effort | Needs | Status | Decision / notes |
|---|---|---|---|---|---|---|
| AI-10 | Same picture, other editions | 01, 02 | S | ready | proposed | 01's #2 |
| AI-11 | Puzzles like this (from `neighbours`, filter unsolved / for sale) | 01, 02 | S | ready | proposed | 01's #2 |
| AI-12 | Search in plain words / by meaning, 6 languages | 01, 02 | M | infra I2+I3 | proposed | promised to a player (TODO F112); P4 search-query log implemented 2026-12-11 ([search-query-log.md](../../search-query-log.md), `searches` export) |
| AI-13 | Colour search (chips, vivid-muted, OKLab palettes) | 02 | S-M | ready | proposed | |
| AI-14 | Browse by theme / subject / character + theme pages in 6 languages | 01, 02 | M-L | ready (+ tag corrections) | proposed | 01's #4: tag-correction UI for moderators first |
| AI-15 | "This, but…" (same puzzle, change season/size/brand/difficulty) | 02 | M | infra | proposed | |
| AI-16 | Tappable words (long-press → chips → search) | 02 | S | ready | proposed | |
| AI-17 | Seasonal picks | 01 | S-M | ready | proposed | |
| AI-18 | Match my wall (photo of a room → matching puzzles) | 02 | M | model | proposed | |
| AI-19 | World map of puzzles (places geocoded) | 02 | M | model (Mac batch) | proposed | |
| AI-20 | Fine art, linked (Wikidata match of paintings/artists) | 02 | M | model (Mac batch) | proposed | |
| AI-21 | Kids and family corner | 01 | M | ready | proposed | |
| AI-22 | Seek-and-find and collage lists | 01 | S | ready | proposed | |

### Camera

| Id | Proposal | Src | Effort | Needs | Status | Decision / notes |
|---|---|---|---|---|---|---|
| AI-30 | Which puzzle is this? / box without a barcode / find a puzzle by its picture | 01, 02 | M-L | I4 | proposed | 01's #6; 323 failed scans in 4 days |
| AI-31 | Shelf scan (many boxes at once, spine OCR + check step) | 02 | L | capture + I4 | proposed | |
| AI-32 | Shop mode ("you own it", "on your wishlist", "your time", "for sale on MSP") | 02 | M | I4 | proposed | |
| AI-33 | Stray piece (which puzzle is this piece from) | 02 | L | capture | proposed | DINOv2 patch grid |

### Personal

| Id | Proposal | Src | Effort | Needs | Status | Decision / notes |
|---|---|---|---|---|---|---|
| AI-40 | Taste model + match score ("Good match for you", "For you" in the Picker) | 01, 02, 03 | M | ready (+ I2 for vectors) | proposed | 03 flagship 1; wave 1 = liking-signals table + co-ownership v0 |
| AI-41 | Your puzzle universe (map of the catalogue with your solves) | 02 | M | ready | proposed | |
| AI-42 | Train your weak spot (image traits → suggestions) | 02 | S-M | ready | proposed | image traits count since 2026-12-11 |
| AI-43 | Theme badges | 02 | S | ready | proposed | |
| AI-44 | Smart shelves (auto collections by theme) | 02 | S | ready | proposed | |
| AI-45 | Puzzled image slides (year in review) | 02 | S | ready | proposed | |
| AI-46 | AI coach: 2-3 true sentences after each result, weekly note (facts by code, words by LLM) | 03 | M | I5 | proposed | 03 flagship 3; ≈ $10-15/month Haiku |
| AI-47 | Ask your puzzles (plain-word questions over own data; MCP server over API v1 first) | 03 | M-L | I5 | proposed | 03 flagship 4 |
| AI-48 | Wishlist look-alikes | 01, 02 | S | ready | proposed | |
| AI-49 | Churn and renewal nudges | 03 | M | model | proposed | 03 wave 2 |

### Solve and trust

| Id | Proposal | Src | Effort | Needs | Status | Decision / notes |
|---|---|---|---|---|---|---|
| AI-50 | The solve, measured: progress curve from solve video / timed photos | 02 | M-L | capture | proposed | |
| AI-51 | Photo-verified results (finished photo matches the puzzle) | 01, 02 | M | ready | proposed | 01's #5; pairs with time verification |
| AI-52 | Missing-piece check / "complete, photo-checked" for listings | 02 | M | ready | proposed | |
| AI-53 | Online completeness model (from reviewers' verdicts) | 02 | M | capture | proposed | |

### Community and notifications

| Id | Proposal | Src | Effort | Needs | Status | Decision / notes |
|---|---|---|---|---|---|---|
| AI-60 | Guess the puzzle (game) | 01, 02 | S-M | ready | proposed | |
| AI-61 | Monthly theme challenge | 02 | S | ready | proposed | |
| AI-62 | Fewer, better notifications (rank followed-result notifications by what gets opened) | 03 | M | ready (+ AI-93) | proposed | 03 flagship 7; 1.75 M sent, 41 % read |
| AI-63 | Moderation triage (change requests, merges) in shadow mode first | 03 | M | ready | proposed | 03 flagship 6 |

### Marketplace

| Id | Proposal | Src | Effort | Needs | Status | Decision / notes |
|---|---|---|---|---|---|---|
| AI-70 | Swap and lend matchmaker (two-way, opt-in, public collections; later three-way rings, lending routes) | 03 | M | ready (+ AI-90) | proposed | 03 flagship 2; 10,370 mutual pairs unfiltered |
| AI-71 | Sell from one photo | 02 | M | model | proposed | |
| AI-72 | Market sense: fair price range, where the demand is | 03 | M | capture (AI-92) | proposed | 03 flagship 8 |

### Organisers and brands

| Id | Proposal | Src | Effort | Needs | Status | Decision / notes |
|---|---|---|---|---|---|---|
| AI-80 | Round builder (balanced puzzle sets, generated final puzzles) | 01, 02, 03 | M | ready | proposed | |
| AI-81 | Competition brain: live chances in online rounds, event recaps in 6 languages | 03 | M | I5 | proposed | 03 flagship 5 |
| AI-82 | Brand art reports / trend reports ("what people want that nobody prints") | 01, 02 | M | ready | proposed | aggregates with thresholds only |
| AI-83 | Pre-release difficulty (estimate from the picture before anyone solves it) | 02 | M | ready | proposed | `ImageEstimateGate` exists |

### Start collecting now (data the models need)

| Id | Proposal | Src | Effort | Status | Decision / notes |
|---|---|---|---|---|---|
| AI-90 | "Open to swaps" switch (shelf or per puzzle) | 03 | S | proposed | needed by AI-70 |
| AI-91 | Link the stopwatch session to its result | 03 | S | proposed | from October, still open; 80k laps unused |
| AI-92 | Listing date + asking price copied onto a sale | 03 | S | proposed | from October, still open; needed by AI-72 |
| AI-93 | Push opens per notification kind | 03 | S | proposed | needed by AI-62 |
| AI-94 | Why a puzzle left the shelf: optional "didn't enjoy it" | 03 | S | proposed | taste signal |
| AI-95 | Enjoyment in one tap (optional ★ on the add form) | 03 | S | proposed | from October, still open; calibrates AI-40 |

## Recommended order (from the analysis, not decided)

- **Picture data first** (01): AI-01 → AI-10 + AI-11 → AI-06 → tag corrections + AI-14 → AI-51 → AI-30.
- **Waves** (02 + 03):
  1. With what we have: AI-01, AI-10, AI-11, AI-13, AI-16, AI-06; the liking-signals table + "For you" v0 (AI-40);
     AI-70 v1; AI-62; AI-63 in shadow mode; start collecting AI-90 to AI-95.
  2. One model job + a language model: I2 + I3 → AI-12; the taste model with picture features (AI-40); AI-46;
     AI-81; AI-49.
  3. Bigger bets: I4 → AI-30 / AI-32; AI-47; AI-80; three-way swaps; AI-72; AI-50.

## Care points that apply to every proposal

Full lists in each file. The ones every decision must keep:
- **Proposals, never direct writes**: the catalogue changes only through moderator-reviewed proposals.
- **Tags are model guesses** until a moderator can correct them. No public theme pages before that.
- **Secret puzzles stay secret.**
- **Privacy rules apply to every new surface**: private, blocked and shared-only data, and the canary tests.
- **Self-only by default**: taste, notes and answers. Public surfaces show aggregates with thresholds only.
- **Matching is opt-in**: no ranking of people by taste, and profiling is disclosed.
- **The model writes the words, code computes the numbers.** Encouraging, never red.
- **Shadow mode before automation**: no face recognition, licences are checked, speed puzzling stays fair.

## Decision log

Newest first. One line per decision: date · ids · decision · reason (who decided).

- 2026-12-11 · AI-12 / P4 · implement: search-query log (no player id, 90 days); decline: logging what players were
  shown and picked (Jan).
- 2026-12-11 · AI-I1 · done: pgvector on production and sandbox, vectors stay in Postgres (Jan: "yes, start
  preparing the image", "you are allowed to do it now with small maintenance").
- 2026-12-11 · research · AI work on lily uses at most half the CPU (Jan).
