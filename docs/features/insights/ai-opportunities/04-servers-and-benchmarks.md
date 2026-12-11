# Servers, benchmarks and APIs for the AI features (2026-12-11)

How much CPU, memory and disk the models need, whether lily can carry them next to everything else, what a dedicated
Hetzner server would change, and where an API (Anthropic) is the better answer. The page version of the estimates is
section "Can lily run it?" in [03-ai-on-all-puzzle-data.md](03-ai-on-all-puzzle-data.md); **this file holds the measured
numbers, which supersede the page's estimates where they differ.**

Operator constraint (Jan, 2026-12-11): **AI work on lily may use at most half the CPU** (8 of 16 threads) so the site
and the other projects on the box are never starved.

## 1. The model that matters on a server: SigLIP 2 so400m

Everything live on the server (search in plain words, recognising a box photo as a fallback) needs only the query
encoder of SigLIP 2 (`google/siglip2-so400m-patch14-384`); the catalogue's image vectors are already computed on the Mac
by the image pipeline (`embed_siglip2`, `embed_siglip2_full`).

| Part | Parameters | Weights fp32 |
|---|---|---|
| Text tower (query encoder for word search) | 708 M | ~2.8 GB |
| Image tower (camera / photo fallback) | 428 M | ~1.7 GB |
| Whole model | 1.14 B | 4.5 GB on disk |

Peak RSS while encoding: 3.9 GB (Mac), 6 GB container usage on lily with both towers and int8 copies loaded.

## 2. Measured: M3 Max CPU (no GPU, MPS off)

Script: [`tools/siglip_bench_mac.py`](tools/siglip_bench_mac.py). The image pipeline was running at the same time, so the
image numbers are noisy.

| Text encode (1 query) | 1 thread | 2 threads | 4 threads | 8 threads |
|---|---|---|---|---|
| fp32 | 709 ms | 336 ms | 162 ms | 139 ms |

Image encode: 0.8-4 s (noisy). torch dynamic int8 quantisation does not run on Mac ARM (`NoQEngine`), so int8 was
measured only on lily ([`tools/siglip_quant_mac.py`](tools/siglip_quant_mac.py) is the failed attempt).

## 3. Measured: lily (i9-9900K, AVX2, capped container)

Script: [`tools/siglip_bench_lily.py`](tools/siglip_bench_lily.py), run by
[`tools/siglip_bench_lily_run.sh`](tools/siglip_bench_lily_run.sh):
`docker run --rm --cpus=8 --cpu-shares=256 --memory=16g python:3.12-slim`, torch 2.15.0+cpu, transformers (current),
dynamic int8 (`torch.ao.quantization.quantize_dynamic`, Linear layers). Model load 2.6 s (warm cache).

**Quality of int8: cosine to fp32 = 0.897.** Too lossy for search ranking - int8 dynamic quantisation as is must
not be used; use fp32, or a better quantisation (static/ONNX/OpenVINO int8 with calibration, or bf16) and re-measure.

| Text encode (1 query), median / max | 1 thread | 2 threads | 4 threads | 8 threads |
|---|---|---|---|---|
| fp32 | 584 / 609 ms | 362 / 381 ms | 242 / 256 ms | 199 / 227 ms |
| int8 | 343 / 357 ms | 192 / 200 ms | 131 / 151 ms | 113 / 121 ms |

| Image encode (1 photo), median / max | 1 thread | 4 threads | 8 threads |
|---|---|---|---|
| fp32 | 7,088 / 7,110 ms | 2,241 / 2,280 ms | 1,719 / 1,916 ms |
| int8 | 4,870 / 4,881 ms | 1,581 / 1,610 ms | 1,427 / 1,687 ms |

**Burst: N people press search in the same second** (int8 text, 4 workers × 1 thread):

| N | all done after | p50 | p95 | max | throughput |
|---|---|---|---|---|---|
| 20 | 2.07 s | 1,265 ms | 2,048 ms | 2,070 ms | 9.7 / s |
| 30 | 3.16 s | 1,646 ms | 2,829 ms | 3,158 ms | 9.5 / s |
| 100 | 10.23 s | 5,389 ms | 9,830 ms | 10,228 ms | 9.8 / s |

The remaining layouts (2×2, 8×1, 4×2, and all fp32 bursts) did not finish: the container hung after the first layout
and was stopped after 2 h. **fp32 bursts are not measured yet**; expect roughly half the int8 throughput
(~5 queries/s on 4-8 threads) from the single-query numbers.

### What this means

- **Word search on lily works for normal traffic.** One query ≈ 0.2-0.25 s fp32 on 4-8 threads + 5-20 ms pgvector.
  Realistic load (100 people searching every 20 s ≈ 5 queries/s) is at the edge of fp32 on 8 threads.
- **Needed for search on lily:** a query cache (most queries repeat: "cat", "lighthouse"), a queue limit, and an
  instant fallback to name/tag search when the queue is full. Own container, `--cpus` ≤ 4-8, low `cpu-shares`.
- **Camera recognition does not belong on lily's CPU** (1.4-2.2 s per photo, queues fast). iOS can match stored
  Apple Vision feature prints on the phone; Android needs a small on-device model, lily only as a slow fallback.
- **No self-hosted language model on lily**: a 9B 4-bit model gives 4-8 tokens/s on this CPU (memory bandwidth),
  20-40 s per short note, one at a time. Use the API (section 5).

## 4. Dedicated server for AI? (Hetzner Server Auction snapshot 2026-12-11 13:28 UTC)

EUR per month, excl. VAT, no setup fee (source: hetzner.com/sb live data). **These looked high - check the price
shown in Jan's account before deciding.**

| CPU | RAM | Disks | EUR/month |
|---|---|---|---|
| AMD EPYC 7502P (32 cores / 64 threads) | 128 GB | 1 × 960 GB DC SSD | 423.70 (HEL1) / 424.70 (FSN1); 454.70-512.70 with more disk |
| Intel i9-9900K (= lily) | 64 GB | - | 143.70 |
| AMD Ryzen 7 3700X | 64 GB | - | 159.70 |
| Intel Xeon W-2145 | 128 GB | - | 231.70 |
| AMD Ryzen 9 3900 | 64 GB | - | 247.70 |
| AMD Ryzen 9 3900 | 128 GB | - | 304.70 |
| AMD Ryzen 7 7700 | 192 GB DDR5 | - | 341.70 |
| AMD Ryzen 9 5950X | 128 GB | - | 383.70 / 420.70 |
| Intel Xeon Gold 5412U + NVIDIA RTX 6000 Ada | - | - | 1,036.70 / 1,066.70 |

Estimate against the lily measurement: the EPYC 7502P (all 32 cores for AI, AVX2, no AVX-512) ≈ 3-4× lily's capped
throughput for text queries (~30-40 int8 queries/s), image encode ≈ 0.5-1 s. Worth it only when search traffic or
server-side camera recognition actually outgrows the capped container on lily; not needed for wave 1/2. A GPU box
(RTX 6000 Ada) would make server-side image recognition and a self-hosted LLM practical, at ~EUR 1,050/month.

## 5. APIs: where they help

Anthropic list prices per million tokens (2026-12): Haiku 5.5 $0.10 in / $0.50 out, Sonnet 5.5 $2 / $10,
Opus 5.5 $4 / $20; Batch API -50 %. Volume basis: ~940 results a day in 2026.

| Use | Verdict | Cost and speed |
|---|---|---|
| AI coach notes | Yes | Haiku 5.5, ~2k in / 200 out ≈ $0.0003-0.0005 a note → ≈ $10-15 a month |
| Ask your puzzles | Yes (or free via an MCP server over API v1) | Haiku 5.5 with 2-3 tool calls ≈ $0.002 a question |
| Event recaps, moderation summaries | Yes | Sonnet 5.5 ≈ $0.05 per recap; moderation in Batch at half price |
| Add a puzzle from a photo | Yes | name / brand / pieces / EAN from the box picture in 2-5 s, < 1 cent; lily has no OCR like Apple Vision |
| Translating comments and Q&A | Yes | fractions of a cent; label as translated, keep the original |
| Query translation for word search | Only for weak languages (cs, ja) | ≈ $0.0001 and +0.5-1 s, cached |
| Embedding / image-recognition APIs | No | our own vectors cover 49,550 pictures; a vendor means re-embedding everything + network time per search |
| A second vendor (OpenAI etc.) | No | nothing needs it; one vendor, one DPA |

## 6. pgvector

Done: see [05-pgvector.md](05-pgvector.md).
