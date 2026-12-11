<!-- Source: https://claude.ai/artifact/GTn4Te4H2RdPLSX7dXCECm (published page, 2026-12-11). Converted verbatim from the rendered page; numbers are the production
snapshot of 2026-12-11. Mock UIs from the page appear as loose text lines. Status of each proposal: README.md tracker. -->

> **AI on all our puzzle data (times, collections, wishlists, market, notifications) + server/API analysis** - analysis of 2026-12-11. Original page: https://claude.ai/artifact/GTn4Te4H2RdPLSX7dXCECm. Tracker and decisions: [README](README.md).

# Our models know how fast you'll be. None of them knows what you'll enjoy.

You asked whether I looked at the rest of the data, not only the pictures. The straight answer:

**Not as a whole, until now.** The two picture pages used solve times only where they meet a picture (match score, predicted time on the camera, the solve curve). The October brainstorm (`docs/features/insights/data-opportunities.md`) and the November ideas page did statistics on the times: handicap, learning curve, pairs, retention. Nobody had looked at learned models across every data stream together, or at language models on top of them.

**Yes, it opens three new kinds of features.** A second model for taste, next to the speed model. Matching people and puzzles across collections, wishlists, the marketplace and lending. And a language layer that turns our numbers into words, answers and summaries in six languages.

### The ledger: what we hold (production, 2026-12-11) and what reads it today

Solves629,101Models read it541k solo, 68k pairs, 19.5k teams · 331k first tries · 8,589 players, 43,990 puzzles

Re-solves112,909Nothing reads itplayer–puzzle pairs solved twice or more; 11,333 five times or more. Read only as repeats for speed

Stopwatch80,391 lapsNothing reads it35,465 sessions, 16,043 with breaks; not linked to the result they became

Shelf121,487Shown, not modelledcollection items: 44,795 never solved, 47,723 solved once and kept, 4,377 with a note

Wishes10,841Shown, not modelled4,502 puzzles; 1,002 on 3+ wishlists, 695 of those offered nowhere

Market2,349 soldShown, not modelledsince 2025-12-05, 1,366 with a price · 1,711 listings · 46 ratings

Lending8,661Shown, not modelledhand-overs of 2,052 puzzles: 4,812 lends, 3,190 returns, 659 passed on

People17,780 teamsShown, not modelledco-puzzlers in 87 countries · 1.75M followed-result notifications, 41 % read

Events27,147Models read itevent results · 970 competitions · 843 rounds · 5,221 participants

Moderation9,163Nothing reads itdecisions: change requests, merges, brands · 197 time-verification decisions

App use143,433Nothing reads itplayer-days since 2026-07-31 (web, iOS, Android) · 1.26M XP entries

Models read itShown, not modelledNothing reads it

## What already runs on the times: more than most products have

Nothing on this page redoes these. They are the base the new ideas stand on, and several give the new models free inputs (predictions, pace, difficulty, picture factors).

**Pace history** Every player's pace as it was on each day, so difficulty is measured against who they were then.

**Difficulty with unfinished tries** Censored first tries at a round's time limit refine the score (Kaplan–Meier).

**Prediction model v7 (shown since 2026-10-31)**Calibrated 50 % and 80 % windows, drift, a difficulty slope and a rank-4 taste factor on 16 picture factors: it learns which pictures you are fast at.

**Prediction history** Every solo time keeps what was predicted for it; 63,149 were predicted live, before the solve, and checked honestly.

**MSP rating and skill tiers** Ladder, history, what counts.

**Time verification** Detector, cases, player replies, moderator decisions.

**Puzzle Picker + Insights**Filters by difficulty, gap and time budget; the personal Insights page.

**Puzzled 2026 + Home feed**The year in review; the feed of results.

## Speed and liking are separate signals

Take 177,378 solo first tries older than 120 days, each with the prediction stored for it, and split them into four equal groups by how the solve went against that prediction. Then ask what the player did afterwards.

**Coming back to a puzzle does not depend on how well it went.** A third of players re-solve the puzzle whether they beat the prediction by a mile or struggled. Keeping it on the shelf barely moves (20 % against 18 %), and almost nobody puts it up for sale.

So every model we have, including the v7 taste factor (it learns which *kinds of picture* you are fast at), predicts speed. None predicts whether you will love a puzzle, come back to it, keep it or want the next one like it. That second model is the biggest gap, and the data for it is already there: re-solves, kept versus passed on, wishes, finished photos, lending to friends, and now reactions and comments.

Solo first tries, grouped by actual ÷ predicted time (quarter 1 = fastest against prediction)

Re-solved later

Q1 fastest

33.4 %

Q2

33.3 %

Q3

33.6 %

Q4 slowest

33.2 %

Still in collection

Q1 fastest

20.2 %

Q2

20.0 %

Q3

19.2 %

Q4 slowest

17.9 %

Offered or sold

Q1 fastest

0.9 %

Q2

1.1 %

Q3

1.0 %

Q4 slowest

0.9 %

Production, 2026-12-11; first tries with a stored prediction, not marked suspicious, solved before 2026-08-13. "Offered or sold" = on the player's sell/swap list now or sold since 2025-12-05.

## Eight flagships the rest of the data makes possible

Each one uses data we already collect. Pictures add to most of them; a language model is what makes three of them possible at all. Labels: Data ready Needs data first New infrastructure.

1 · The taste model

### A second model for what you'll love, next to how fast you'll be

Learn a taste vector for every player and puzzle from what people do, not what they rate: own, wish, re-solve, keep, lend to a friend, photograph, react. The picture's SigLIP vector and describe tags ride along as side features, so a puzzle added this morning already has a taste position.

- "For you" in the Picker: liking × predicted time × what fits tonight.
- "Players with your taste loved…", and a taste profile in words from the describe tags ("dark cityscapes, cottages in snow, no skies").
- Better Puzzled personalities; for brands, aggregate "what people want that nobody prints".

Data ready121k shelf items · 10.8k wishes · 113k re-solved pairs · 80k photosImplicit-feedback factorisation

**Harbour lights at dusk · 1000**

You'd love it: high≈ 2 h 05 minLike 3 you kept

**Winter cottage · 500**

You'd love it: high≈ 52 minOn 4 wishlists

Illustration with made-up puzzles.

2 · Swap and lend matchmaker

### Find the trades that are already sitting in the data

10,370 pairs of players each own something the other has on their wishlist. That count is before removing private collections, blocks and puzzles people want to keep, but it shows the size. 9,581 of the 10,841 wishes (88 %) are for puzzles someone else owns and has already solved.

- Two-way swaps first, then three-way rings (A → B → C → A) with the same cycle search kidney-exchange programmes use.
- A "ready to let go" model ranks which owned puzzles are realistic offers: solved once, kept long, similar ones sold or passed on before. It is the missing half of the shelved "Ready to pass on" (#505).
- Lending routes: 8,661 hand-overs of 2,052 puzzles so far. Suggest who nearby could lend it next.

Data readyOpt-in "open to swaps"Graph matching + a small classifier

You own, solved once  
**Autumn market**

⇄

On your wishlist  
**Lighthouse cove**

A ring of three also works: you → a player in Germany → a player in Austria → you. Each ships one puzzle and gets one from their wishlist.

Illustration; in the app only for players who opted in, with public collections.

3 · An AI coach that only says what is true

### Two or three sentences after each result, and a weekly note

Code computes the facts (the window, difficulty, your practice curve, your best for the size, what the picture had: sky, repeating pattern, colour families from describe). A language model only turns them into a friendly note in your language. It never does arithmetic and never adds a fact that code did not give it.

- "Next step" picks: the puzzle that moves you towards a goal ("sub-60 on 500"), on a ladder of difficulty and taste.
- Fits the recap card that exists today: always encouraging, never red.

Data readyLLM API or the Mac's QwenMembers

After your resultWritten by AI from your numbers

Your 3rd-fastest 1000 this year, 6 % quicker than your window. Last time a big sky held you up; this picture had none. You've now beaten the window 4 times in a row. Fancy a harder one? The next step up on your ladder is waiting.

Illustration. Highlighted parts are filled in by code, the sentence around them by the model.

4 · Ask your puzzles

### Questions in plain words, answered from your own data

"What was my fastest 1000 from Ravensburger this year?" "Which puzzles on my shelf would I finish in under two hours?" "Cats I own but haven't solved." The model does not write SQL. It calls the read models we already have (results, collection, predictions, picture search), with the asker's own access rules, and answers in their language with links.

- For organisers: "Who in my event has already solved this puzzle?"
- On the apps it fits the native search screen.
- A cheaper first step: an MCP server over API v1, like Strava's connector for Claude (June 2026). Members ask in their own assistant and we pay nothing per question.

Data readyLLM API with tool callingSame privacy rules as the pages

cats I own but haven't solved, under 2 hours

**4 puzzles on your shelf**

1.  Library cat · 500 · ≈ 58 min
2.  Cats in the garden · 1000 · ≈ 1 h 49 min
3.  Kitten basket · 500 · ≈ 1 h 06 min
4.  Window cat · 300 · ≈ 34 min

From: your collection, picture tags (cat), your predicted times

Illustration with made-up puzzles.

5 · Competition brain

### Fair rounds, live chances and the story told afterwards

- **Round builder:** picks puzzles no entrant has solved or owns, at a target difficulty. For a brand-new puzzle the picture model gives the difficulty.
- **Live chances** while a round runs, from the calibrated prediction windows. 63,149 solves had their prediction made live, before the time existed (151,045 prediction rows across all models), so the windows can be checked honestly.
- **Seeding and balanced heats** from ratings; a fairness report afterwards.
- **The recap written for you:** upsets, personal bests and close finishes in six languages, for the organiser to edit and post.
- **Moonshot:** a never-seen picture generated for a final, with its difficulty predicted before printing, so nobody can have practised it.

Data ready970 competitions · 843 rounds · 27k event results

Round 2 · 500 pieces · 31 min in

\#K7Q2

46 %

\#M3XA

27 %

\#R9LT

15 %

\#B2FN

8 %

Others

4 %

Illustration: chance of finishing first, refreshed as players report progress.

6 · Moderation that learns from its own decisions

### Moderators decide; the model sorts the queue

- **Change requests:** 6,421 approved, 105 rejected. Learn which kinds are always fine (a missing EAN that matches the barcode the pipeline read) and put them first, or approve them automatically with a visible note.
- **Merges:** 1,741 approved, 72 rejected. Combine picture similarity, the same EAN and players who own both into ranked merge suggestions.
- **Time verification v2:** 197 decisions so far, too few to learn alone. Use them to tune the detector, and add stopwatch laps and the finished-photo match as evidence.
- **Reports and comments:** a language model summarises and pre-sorts, a person decides.

Data readyShadow mode first

**Queue, sorted by the model**

1.  EAN added, matches the box barcode auto-OK
2.  Pieces 1000 → 1008, box text agrees likely OK
3.  Name change on a puzzle solved 412 times look closely

Every automatic decision is listed and can be undone.

Illustration.

7 · Fewer, better notifications

### Send what people open, at the moment they come back

"A player you follow added a time" has been sent 1,754,364 times and 41 % were read; most other kinds are read more than 90 % of the time. Learn per player which followed results they open (co-puzzlers, same country, similar pace, a puzzle they own) and bundle the rest into a digest.

- Churn risk from the 143,433 player-days logged since July: the second day is the lever (20 % of one-result newcomers stay, 66 % with three days).
- Renewal risk for members, so help arrives before the subscription lapses.

Data readyLogistic regression or boosted trees

Followed results

41 %

Lent to you

90 %

Change approved

96 %

Rate a sale

97 %

Share of notifications read, by kind (production).

8 · Market sense

### A fair price range and where the demand is

1,366 priced sales in a year and 1,256 priced listings, with condition, brand, pieces, wishes and rarity. Enough for a range with an honest width ("most sell for €6–9"), not yet for a single number. Demand signals are stronger: 1,002 puzzles are on three or more wishlists, and 695 of them are not offered anywhere.

- "Likely to go within a week at this price" once sale dates are paired with listing dates.
- For brands, aggregates only: most-wanted titles that are out of print.

Needs data firstQuantile regression

**Your listing · 1000 · like new**

Most sell for €6–9On 7 wishlists

Illustration with made-up numbers.

## How the streams combine

Filled dot: needed. Ring: makes it better. The pictures improve almost everything; the language model unlocks three ideas that statistics alone could never deliver.

| Flagship | Times | Shelf + wishes | Market + lending | People + events | Pictures | Language model |
|----|----|----|----|----|----|----|
| 1 Taste model |  |  |  |  |  |  |
| 2 Swap and lend matchmaker |  |  |  |  |  |  |
| 3 AI coach |  |  |  |  |  |  |
| 4 Ask your puzzles |  |  |  |  |  |  |
| 5 Competition brain |  |  |  |  |  |  |
| 6 Moderation that learns |  |  |  |  |  |  |
| 7 Better notifications |  |  |  |  |  |  |
| 8 Market sense |  |  |  |  |  |  |

## What others do with this kind of data

Products that turned activity data into features, the mistakes they made, and what each means for us. Sources checked 2026-12-11; dates as published.

| Who | What they do | For us |
|----|----|----|
| [Strava Athlete Intelligence (2024–25)](https://www.cyclingweekly.com/news/strava-says-its-new-ai-feature-is-not-a-novelty-but-i-think-its-pointless) | An LLM writes a summary of each activity for subscribers. Reviews are split: some call it pointless when it only repeats numbers. | Coach notes must add something: compare with the prediction, the picture, the practice curve. Never only restate the time. |
| [Strava connector for Claude (Jun 2026)](https://www.t3.com/active/strava-claude-ai-training-data-integration-0626) | Subscribers give Claude read-only, revocable access to their training data and ask questions in their own assistant. | Ask your puzzles could start as an MCP server over API v1 and its OAuth scopes: members ask in their own assistant, and we pay no LLM cost. |
| [Strava leaderboard integrity (2025)](https://the5krunner.com/2025/02/27/new-strava-releases-further-details-about-how-they-protect-leaderboard-integrity/) | Each upload is scored on 57 factors; the athlete is asked to fix or hide the activity before it is removed. | A plausibility score per result and a "fix it yourself" prompt before moderator review. |
| [Strava Fitness & Freshness](https://support.strava.com/en-us/articles/15402032-how-fitness-freshness-is-calculated) | Fitness and fatigue as two load sums that fade at different speeds (Banister model). | A "puzzle form" curve: explains misses after a heavy week or a long break. |
| [Peloton IQ, Runna (2025)](https://www.onepeloton.com/blog/what-is-peloton-iq) | Weekly plans and next sessions picked from history and a goal. | A competition prep plan: practice puzzles from your own shelf at the right difficulty. |
| [Zwift Racing Score (2024)](https://support.zwift.com/en_us/racing-score-faq-BkG9_Rqrh) | A 0–1000 score, first estimated from training data, then updated by race results; it sets race categories automatically. | Automatic divisions for competitions and leagues, with newcomers placed from their home times. |
| [Chess.com puzzle re-rating (2025)](https://www.chess.com/news/view/announcing-new-puzzles-rating-system) | Every player and puzzle re-rated by replaying about 17 billion attempts; players choose Standard, Hard or Extra Hard relative to their rating. | A "at my level / a stretch" filter, and a full replay whenever a formula changes. |
| [Chess.com fair-play report](https://www.chess.com/news/view/fair-play-team-estimates-cheating-rate-titled-tuesday) | Published a base rate (under 2 % cheating) instead of accusing people; most over-performance is normal variance. | Publish verification statistics; never treat one fast time as proof. |
| [Lichess Kaladin](https://github.com/lichess-org/kaladin) | A neural network looks for play unusual for that player; humans decide and review every appeal. | Moderator decisions become the labels; deviation from a player's own pace is the strongest signal. |
| [Duolingo growth model + reminder bandit](https://blog.duolingo.com/growth-model-duolingo) | Users in states (new, current, at risk, dormant, back); a bandit picks the reminder wording. | Pick "we miss you" wording by bandit, measured by a solve within days. |
| [Vivino Match for You](https://www.vivino.com/wine-news/introducing-match-for-you) | After 5 ratings, the chance you will like a wine, separate from its average score. | The taste model's "You'd love it", next to the predicted time. |
| [StoryGraph AI preview](https://roadmap.thestorygraph.com/requests-ideas/posts/personalized-previews-that-don-t-always-tell-me-i-ll-love-every-) | Users report it praising books they rated 1/5 and ask to exclude reads. | AI text stays grounded in the player's own data, and players can exclude puzzles. |
| [Spotify Wrapped 2025](https://techcrunch.com/2025/12/03/spotifys-2025-wrapped-becomes-a-multiplayer-experience) | Facts relative to peers ("Listening Age"); an LLM tells the story behind fixed facts. | Puzzled facts relative to players at your level; the LLM only narrates. |
| [eBay Product Research, Depop, Discogs](https://www.ebay.com/help/selling/selling-tools/terapeak-research?id=4853) | Sold-price range and sell-through rate per item; wantlist alerts on new listings. | Per puzzle "sold for / how fast it sells", and "tell me when it's listed under €X". |
| [Google PHIA (Nature Comms 2026)](https://arxiv.org/abs/2406.06464v3) | An agent answers questions about wearable data by writing and running code over a read-only view. | The pattern for Ask your puzzles if tool calls are not enough: a sandboxed read-only view of one member's data. |
| [Reddit harassment filter, translation (2024)](https://techcrunch.com/2024/09/25/reddit-is-bringing-ai-powered-automatic-translation-to-dozens-of-new-countries) | An LLM trained on moderator actions pre-flags into the queue; translations are labelled with the original one click away. | Triage into our existing queues; translated comments labelled, original kept. |
| [Puzzlr (iOS)](https://apps.apple.com/app/id6767252083) | Smart ETA mid-solve from pieces placed, a rating where 1000 = community pace, tournaments by link, Pro subscription. | Its live ETA is the one gap; our depth of data and real events are the edge. |
| [Fable reading recaps (Dec 2024)](https://www.thestar.com.my/tech/tech-news/2025/01/06/fable-a-book-app-makes-changes-after-offensive-ai-messages) | AI "roasts" in yearly recaps produced offensive text; the company apologised. | No roasting tone, no guesses about who someone is, in Puzzled or coach notes. |

## Models and where they would run

No idea here needs a big model trained by us. Most are small classical models over tables we have; the language model is rented per call, or runs on the Macs that already run the picture pipeline.

| Job | Method | Runs | Data | Licence |
|----|----|----|----|----|
| Taste model | Implicit-feedback matrix factorisation (ALS or LightFM with side features) | Nightly Python job; vectors into Postgres | Shelf, wishes, re-solves, photos, lends + SigLIP vectors | implicit (MIT), LightFM (Apache-2.0) |
| Ready to let go, churn, notification opens | Logistic regression or gradient-boosted trees | Nightly job; scores in a table | Collection and sale history, activity days, notification reads | LightGBM (MIT) or plain PHP |
| Swap rings | Cycle search on the wish-owns graph (2- and 3-cycles) | SQL for 2-way; OR-Tools for rings | Wishes, public collections, opt-in | OR-Tools (Apache-2.0) |
| Coach notes, recaps, report summaries | Language model writing from facts code computed | LLM API per result, or batch on the Mac (Qwen 3.5 9B already runs there) | Stored predictions, pace, difficulty, describe | Commercial API terms / Apache-2.0 |
| Ask your puzzles | Language model with tool calling over the read models | LLM API (needs to be live) | Every read model the asker may see | Commercial API terms |
| Live chances | Monte Carlo from the calibrated windows | PHP, during the round | Predictions, progress reports | Own code |
| Comment and Q&A understanding | Multilingual text embeddings + small classifier | Mac or server | Comments, Q&A, reports | multilingual-e5 (MIT) |
| Price range | Quantile regression | Nightly job, later | Priced sales and listings, condition, demand | LightGBM (MIT) |

## Can lily run it? Yes, except the language model

Lily: Intel i9-9900K (8 cores, 16 threads, AVX2, no GPU), 121 GB RAM with about 90 GB free, DDR4-2666, 474 GB free disk; the load average is 2–3 of 16, measured 2026-12-11. The model timings below were measured on the M3 Max CPU (no GPU) and converted to lily; they are estimates until a short benchmark runs on lily itself.

| Workload | Runs | RAM | CPU | Disk | Speed |
|----|----|----|----|----|----|
| Search by words (text encoder) | lily, own container capped at 4 CPUs | 1–3 GB per worker (int8 / fp32) | 4 cores at peak, idle otherwise | ≈ 3 GB (text half of SigLIP 2, 4.5 GB whole) | 0.2–0.5 s a query (M3 CPU: 0.71 s on 1 thread, 0.14–0.16 s on 4–8) |
| Vector search (pgvector) | lily Postgres (pgvector image) | +0.3–0.5 GB (50k × 1152 halfvec + HNSW) | negligible | ≈ 0.5 GB | 5–20 ms |
| Similar puzzles, colour and subject chips | lily Postgres | none new | negligible | none (already stored) | a few ms |
| Camera: recognise a box | phone first (iOS Vision feature print), lily as fallback | 1–2 GB | heavy: a whole core-second or more per photo | ≈ 2 GB (vision half) | 1–2 s on lily (M3 CPU: 0.8–4 s, noisy) |
| Taste model, ready-to-let-go, churn, notification scores | nightly job on lily (or the Mac) | \< 1 GB | 1 core for a minute or two | MBs | scores read in ms |
| Swap matching | nightly SQL | none | seconds | none | ms to read |
| Live chances in a round | PHP, on request | none | ms | none | \< 10 ms |
| Language model (coach, ask, recaps) | API | none on lily | none | none | 1–5 s, runs after the save, nobody waits |
| Language model hosted on lily | not recommended | ≈ 6 GB (9B, 4-bit) | all 8 cores | ≈ 6 GB | 4–8 words a second: 20–40 s per note, one at a time (memory speed limits it) |

### Will 20, 30 or 100 people at once be fine?

### Most features: any number

Similar puzzles, chips, swaps, scores and live chances are database reads of a few ms. 100 people at once cost less than one page view each.

### Word search: fine for 20–30, needs care at 100

Only the step that turns your words into a vector costs CPU. 100 people searching every 20 seconds is about 5 queries a second; 4 cores handle that with int8 (often 2–3× faster than fp32 on AVX2 CPUs), plus a cache of common queries ("cat", "lighthouse"). 100 clicks in the same second would queue for 2–4 s, so the page shows name and tag results at once and adds the picture matches when they are ready (a Turbo stream). Nobody stares at a spinner.

### Camera scans: on the phone

On lily, 20 people scanning at the same moment would queue to 10–20 s. On iOS the phone can match against stored feature prints with no server work; Android needs a small on-device model or the server fallback.

### Never starve the site

The search container gets a CPU cap (4 of 16 threads) and a queue limit. When the queue is full, search falls back to name search, so the web, Postgres and the other projects on lily keep their share.

### Where an API helps, and what it would cost

Prices: Anthropic list prices per million tokens. Haiku 5.5 \$0.10 in / \$0.50 out, Sonnet 5.5 \$2 / \$10, and the Batch API halves both. Volume: about 940 results a day in 2026.

| Use | Worth it? | Cost and speed |
|----|----|----|
| AI coach notes | Yes | Haiku 5.5: ≈ 2k tokens in, 200 out ≈ \$0.0003–0.0005 a note → ≈ \$10–15 a month at today's volume (Sonnet 5.5 ≈ 20× more) |
| Ask your puzzles | Yes (or free via an MCP server) | Haiku 5.5 with 2–3 tool calls ≈ \$0.002 a question; 200 questions a day ≈ \$0.40. Prompt caching cuts the repeated tool definitions |
| Event recaps, moderation summaries | Yes | Sonnet 5.5 ≈ \$0.05 per recap; moderation via the Batch API at half price. Cents a week |
| Add a puzzle from a photo | Yes | Reads name, brand, pieces and EAN from the box picture in 2–5 s for under a cent. Lily has no OCR like the Mac's Apple Vision |
| Translating comments and Q&A | Yes | Fractions of a cent per comment; label it as translated and keep the original |
| Query translation for word search | Only for weak languages | SigLIP 2 is weaker in Czech and Japanese; translate those queries, cache them, ≈ \$0.0001 and +0.5–1 s |
| Embedding or image-recognition APIs | No | Our own vectors already cover 49,550 pictures; a vendor would need the whole catalogue re-embedded and adds network time to every search |
| A second vendor (OpenAI and others) | No | No feature here needs it; one vendor, one data-processing agreement |

## Care points

### Self-only by default

Taste, coach notes and answers are for the player alone. Public surfaces show aggregates with thresholds, as the October rules say.

### Private stays private

Chat messages and custom field values are never read by any model. Private players, blocked players and shared-only collections follow the same rules as every page (the canary tests).

### The model writes, code counts

Every number in a coach note or answer is inserted by code. The model gets facts, never raw tables, never names or e-mails. Labelled as written by AI, with an off switch.

### Matching is opt-in

Swap and lend suggestions only between players who said they are open to it, only from public collections, never across a block. Never tell someone who owns what without consent.

### No ranking of people by taste

Liking scores are never shown about other people and never used in leaderboards or the rating.

### Profiling is disclosed

The privacy policy explains personalised suggestions and how to switch them off (GDPR profiling). Under the EU AI Act a chat-like assistant must say it is AI.

### Encouraging, never red

Coach notes follow the recap card's rule: what went well, what is next; no shaming for slow solves.

### Shadow mode before automation

Moderation triage runs silently first and is measured against moderators' own decisions before it decides anything.

## A roadmap in three waves

### 1 · With what we have

1.  Liking signals as one table (re-solve, kept, passed on, wished, photo, lent) + "For you" v0 from co-ownership.
2.  Two-way swap matches, opt-in, public collections only.
3.  Notification ranking for followed results.
4.  Change-request and merge triage in shadow mode, measured against moderators.

### 2 · One model job + a language model

1.  The taste model with picture side features; vectors in Postgres (needs pgvector, as for picture search).
2.  AI coach notes after results, then weekly.
3.  Event recaps in six languages; live chances in online rounds.
4.  Churn and renewal nudges.

### 3 · Bigger bets

1.  Ask your puzzles (tool calling over the read models).
2.  Round builder and generated final puzzles.
3.  Three-way swap rings and lending routes.
4.  Market sense once listing and sale dates are paired.

## Start collecting now

Small additions that make the models above much better. Items from the October list that are still open are marked.

### Open to swaps

A switch on the shelf, or per puzzle: the signal the matchmaker needs most.

### Link the stopwatch to its result

Today only player + puzzle join them; 80k laps sit unused.

From October, still open

### Listing date on a sold item

Copy the listing's date and asking price onto the sale: time-to-sell and discount.

From October, still open

### Push opens per kind

The app knows when a push is opened; store it like read_at for in-app notifications.

### Why a puzzle left the shelf

Previously owned already keeps how it left (sold, swapped, given away); one optional reason more: "didn't enjoy it".

### Enjoyment in one tap

The October plan: an optional ★ behind "More optional details" on the add form. Even a few thousand labels calibrate the taste model.

From October, still open

Counts: production database, read-only queries, 2026-12-11. Teams = 3 or more puzzlers. The swap count joins wishlists to every collection; private collections, blocks and willingness are not filtered yet. Companion pages: "What the puzzle pictures can do" and "AI that sees puzzles". Earlier brainstorm: `docs/features/insights/data-opportunities.md` (2026-10-18).
