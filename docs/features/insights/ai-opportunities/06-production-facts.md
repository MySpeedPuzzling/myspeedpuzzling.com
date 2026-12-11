# Production facts behind the analysis (snapshot 2026-12-11)

Measured read-only on production on 2026-12-11. Counts move every day; re-measure before deciding a feature on them.
The picture-pipeline numbers (per-analyzer sizes, likely duplicates, EAN/pieces mismatches, artist signatures) are in
[01-picture-data.md](01-picture-data.md); the market and competitor scan in [02](02-ai-that-sees-puzzles.md) and
[03](03-ai-on-all-puzzle-data.md).

## Solves and players

| Fact | Value |
|---|---|
| Results | 629,101 (541k solo, 68k pairs, 19.5k teams) |
| First tries | 331k |
| Players / puzzles | 8,589 players from 87 countries / 43,990 puzzles |
| Re-solves | 112,909 player-puzzle pairs solved more than once; 11,333 solved 5+ times |
| Solves with a live shown prediction | 63,149 (151,045 `solving_time_prediction` rows with source `live`) - shown model v7 |
| Stopwatch | 35,465 sessions, 80,391 laps; 16,043 sessions with more than one lap |
| Activity | 143,433 player-days since 2026-07-31 |

**Key finding - speed and liking are separate signals.** Among 177,378 first tries, the re-solve rate is ~33 % in every
quartile of actual/predicted time. Still-in-collection runs 20.2 → 17.9 % across the quartiles; offered or sold ~1 %.
How fast someone was says almost nothing about whether they liked it, so a **taste model** needs its own signals
(re-solves, keeping, wishing, enjoyment), not the speed model.

## Collections, wishlists, swaps, market

| Fact | Value |
|---|---|
| Collection items | 121,487 (44,795 never solved, 47,723 solved once) |
| Wishlist items | 10,841 on 4,502 puzzles; 1,002 puzzles on 3+ wishlists, 695 of them offered nowhere |
| Wishes owned and solved by someone else | 9,581 |
| Wishes offered on the marketplace right now | 2,752 |
| Mutual wish-owns pairs of players (swap candidates, unfiltered) | 10,370 |
| Sold since 2025-12-05 | 2,349 (1,366 with a price) |
| Listings | 1,711 (1,256 priced) |
| Lending transfers | 8,661 |
| How a puzzle left | sold / swapped / given_away (`HowPuzzleLeft`) |

## Notifications and moderation

| Fact | Value |
|---|---|
| "A followed player added a time" notifications | 1,754,364 sent, 41.3 % read |
| Change requests | 6,421 approved vs 105 rejected |
| Merges | 1,741 approved vs 72 rejected |
| Suspicious-time decisions | 197 |

## Catalogue intake (from page 02)

| Fact | Value |
|---|---|
| Puzzles added by players | ~2,000 a month (3,700+ in Oct and Nov); 37 % without an EAN |
| Barcode scans that found nothing | 323 in 4 days (log since 7 Dec) |
| Finished-puzzle photos on results | 79,940 (35,419 analysed) |
| Puzzles in collections | 122,574; the top 10 % of collectors own 121+ |
| Pictures analysed by the pipeline | 49,556 (99.6 %); ~2.4 GB stored, ~1.9 GB never read by the site |
