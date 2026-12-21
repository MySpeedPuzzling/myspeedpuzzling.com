# Load test of the online venue - plan for the yes or no on 8 January 2027

Written 2026-12-21. **A plan only:** nothing here has been rented, run or changed yet. Every step that rents a server,
changes the edge or deletes data waits for Jan's OK in chat.

It covers the first big venue evening: **150 puzzlers on Sunday 28 February 2027, 11:00 Eastern = 17:00 Prague** (a
team of 10 tests first, on Wednesday 24 February). Jan wants a yes or no by **Friday 8 January 2027**.

It builds on what exists. Do not do it twice:
- the video yes/no of [venue.md](venue.md) §2.5 (two runs, criteria, fallback) is adopted as it stands;
- the k6 tool [`tools/online-load/`](../../../tools/online-load/README.md) and its local results (spikes.md S5);
- the start rules of [start-precision.md](start-precision.md) and the servers' side in
  [live-video-operations.md](live-video-operations.md).

How sure each number is:
- **[measured]**: read on lily or in our own runs;
- **[code]**: read from the code (the files are named in §1.2 and §8);
- **[price]**: from a public price page on 2026-12-21;
- **[estimate]**: worked out here and not checked yet. §9 lists every one of them.

## 0. In short

| | |
|---|---|
| What is tested | **Run A**: the HTTP and Mercure load of the evening at **2×** (400 devices + 200 spectators), k6, **against production** in its quietest hour. **Run B**: the video load of §2.5 at **1×** (150 cameras + 150 second devices + 5 hosts + 50 spectators), real headless Chromium, **against the sandbox** and its own RealtimeKit app |
| Before both | A calibration with a dry run of 20 devices, which also tells how many browsers one server holds |
| Where the load comes from | **Hetzner Cloud**: 12 × CCX63 for Run B and 25 small CPX boxes for Run A. AWS spot in eu-north-1 is the fallback (§4) |
| Cost, as planned | **€60.65 for Hetzner** (excl. VAT), plus **$0-6 for RealtimeKit** and **$0 for R2** (within the free allowances). With a full rerun of Run B: €116.45 + up to $24 |
| When | dry run Tue 29 Dec 05:00 Prague · Run B Tue 5 Jan 05:00 · Run A Wed 6 Jan 05:00 · reserve slot Thu 7 Jan 05:00 · yes/no Fri 8 Jan |
| Blocked until answered | Cloudflare's limit of participants in one meeting, which is not published (§3.3). The hall is **one meeting of ~305 peers**. Ask before renting anything |

## 1. The evening's load model

### 1.1 What lily is today

| | Value | |
|---|---|---|
| CPU | Intel i9-9900K, 8 cores / 16 threads | [measured] `nproc`, `lscpu` |
| Memory | 121 GiB, 89 GiB available | [measured] `free -h` |
| Network | 1 Gbit/s | [measured] `ethtool` |
| Tenants | 159 containers in 35 compose projects: MSP production, the sandbox, shared Traefik / CrowdSec / monitoring, and about 15 other apps | [measured] `docker ps` |
| MSP web | 2 replicas × 32 FrankenPHP worker threads, `max_requests 500`, 3 GB memory each, **no CPU cap** | [measured] lily.srv compose |
| MSP Postgres | 18.7, `shared_buffers` 16 GB, `max_connections` 1000, 32 GB cap | [measured] |
| Redis | cache 384 MB (LRU, also the app's rate-limit counters); `redis-state` 64 MB, noeviction (presence, breaker) | [measured] |
| Mercure | 1.1.7, 256 MB cap; 95 subscribers connected right now | [measured] hub metrics |
| Sandbox | web 2 × 8 workers, `cpus: 2` each, 1.5 GB; db `cpus: 2`, 512 MB buffers, 100 connections; Mercure 128 MB; time-lapse worker 2 CPUs | [measured] |
| The last 7 days | MSP web peak 17.7 req/s (5-min mean 6.3); whole Traefik peak 32 req/s; lily CPU peak 30.5 % (mean 12 %); load5 max 10.6; MSP web CPU peak 0.46 cores, its db 0.9 | [measured] Prometheus |
| **Sunday 20 Dec, 15-22 Prague** (the event's slot of the week) | MSP web 6.5-7.9 req/s, lily CPU 12-16 % | [measured] Prometheus |

The event falls in **MSP's busiest hours of the week** (Sunday 17-22 Prague, measured from Prometheus on 2026-10-11). The quiet test
hour does not have that baseline, so every CPU and latency target in §2 leaves room for it.

The box also has batch work that must not overlap a run or the event:
- `lily-backup.sh` at 06:30 and 18:30 box time (the box runs on Europe/Prague and root's crontab sets no `CRON_TZ`; the
  crontab's comment says UTC). On 28 Feb, 18:30 falls inside
  the event;
- the AI jobs at 07:20-07:50;
- the vision cycle every 10 minutes while its `ENABLED` marker exists (its runs took up to 1.6 cores each this week).

### 1.2 One puzzler's device, by phase

From the code ([code], `compete_controller.js`, `round_state.js`, `compete_flow.js`, `paced_reader.js`, the panels). In
requests a minute to lily. Uploads go straight to R2: each costs lily 2 requests (presign + the `media.uploaded` event)
and R2 one PUT.

| Phase | Every device | A filming device adds | On top, driven by pushes |
|---|---|---|---|
| Lobby (a start may come): beat every 3 s, lobby board 20 s, stage 30 s, people 60 s | ~26 | periodic photo every 30 s: +4 | messages, venue, people reads (≥ 3 s apart, spread 0-2 s) |
| Last 3 minutes before GO | ~26 | photo every 10 s: +12 | - |
| Running, live stream up: beat every 15 s, people | ~5 (12 without a stream) | +4 | board up to 20 (one read per `online.board`, ≥ 3 s apart) |
| After Done, round still running | ~7 | +4 | board |
| After the end, event with more rounds (beats every 3 s again) | ~23 | - | - |

The bursts, without any spread in the code:
- **GO-2 s, GO+1 s and end+1 s**: every device fetches its state and takes 4 `/-/time` samples. That is 5 requests per
  device within about 0.5 s.
- **GO**: the board read at the panel's mount, `countdown.seen` + `start.seen`, the start still. The local k6 runs counted
  ~14 requests per phone within ±3 s of GO.
- **Done**: `finish.button`, the button still and a ±5 s burst (2 presigns + 2 PUTs + 2 events). Each Done sends one
  `online.board` to every page, and so does its automatic confirmation ~30 s later.
- **Time's up**: end+1 s as above, the end still, `timeup.pieces`, board reads within 2 s.
- **Page load**: HTML, the `compete` entry and its lazy chunks (the RealtimeKit SDK ~1 MB raw), 8 × `/-/time`, a beat,
  the stream, about 6 panel reads, `video-token`.

### 1.3 Hosts and spectators

| Page | What it does | |
|---|---|---|
| Control room | `live.json` every 2.5 s, **every 1 s in the countdown**. Each answer = 2 SQL statements, 1 Redis call, a presigned GET per participant photo and a new Mercure key. Messages every 20 s, studio invites 20 s (3 s while one is open), people 60 s. 3 Mercure streams | [code] |
| Stage / moderation / studio | state every 5 s, a presence POST every 10 s while publishing, lists 20 s | [code] |
| One host with 4 tabs open in the countdown | **~99 requests a minute** from one address and one browser. That is above the bot-blocker's 90 a minute per IP + User-Agent, and no exemption is documented for host pages | [code] - **check in Run A** |
| Watch page (spectator) | on load: HTML, 3 × `/-/time`, state, `watch/token` (= 1 `addParticipant` at Cloudflare, a hidden viewer), people. Then people every 60 s, state at GO-2 s / GO+1 s / end+1 s, 1 native EventSource. **At most 200** (`ONLINE_WATCH_MAX_SPECTATORS`, default 200); more get `studio_full` and try again every 60 s | [code] |

### 1.4 The whole evening

Assumptions [estimate]: 150 puzzlers in ~130 entries (solo, a few pairs and teams), each entry filming on one device and
70 second devices, so **200 devices**. 5 hosts and 200 spectators (the cap). Two rounds of 60 min, the lounge between them.
"Stress" = venue.md §2.5's 150 cameras + 150 second devices + 5 hosts = 305. Run A tests **2× the base**.

**Against lily (MSP):**

| Moment | Base (200 dev., 130 film) | Stress (305, 150 film) | Run A (2×: 400, 260 film) |
|---|---|---|---|
| Doors open (everybody loads within ~5 min) | ~200 HTML pages + ~2,000 API requests; ~0.6 GB of assets (no CDN in front of the site) | ~300 pages | 400 pages (k6 with `PAGE=0` for most) |
| Lobby | ~95 req/s | ~142 | ~190 |
| Last 3 min before GO | ~113 req/s | ~162 | ~225 |
| **GO** (±3 s) | ~2,800 requests; **~1,000 within 0.5 s** at GO-2 s and again at GO+1 s | ~4,300; ~1,500 | ~5,600; ~2,000 |
| Running, quiet | ~25 req/s | ~35 | ~50 |
| Running, finish wave (board fan-out at its cap) | up to ~92 req/s | ~140 | ~185 |
| **The minute after time's up** | ~1,000 within 0.5 s at end+1 s, then ~200 board reads within 2 s, ~130 end stills, ~77 req/s of 3-s beats until the next round | ×1.5 | ×2 |
| Review | hosts only: list 30 s, photos read straight from R2. Plus the 2-hour "decision" polls of the phones: 60 s each = ~3 req/s | | |
| Spectators | ~7 requests each on load, then ~3.3 req/s; 200 state reads within 0.5 s at each check | same | 200 (k6) |
| Hosts | ~2 req/s each, ~5 req/s in the countdown | | 2-3 real hosts |
| Uploads (presign + event per photo) | ~4.3 photos/s, ~13/s in the last 3 minutes | ~5 / ~15 | ~8.7 / ~26 |

**Connections:**

| | Base | Run A |
|---|---|---|
| Mercure streams | 200 devices (+ up to 200 hub streams of signed-in devices) + 200 spectators + 15 host streams = **415-615** (95 today) | 815-1,015 |
| TLS connections at Traefik | ~1 HTTP/2 connection per page (HTTP/3 is off) = ~420-620 | ~1,000 |
| PHP threads | 64; SSE holds none of them (Mercure is its own process) | 64 |
| Postgres | the workers' persistent connections, ~150 of 1,000 | same |
| Writes per upload | the media row + `VerifyOnlineMedia` on the Doctrine `async` transport (3 more writes, and a HEAD to R2 by **the one `messenger-consumer` process**, which also sends the site's e-mails). 13 uploads/s means 13 HEADs/s on one consumer - **the most likely queue to fall behind** (STATUS.md "Next" 3 has this as an open item) | ×2 |

**Against Cloudflare:**

| | Base | Stress / Run B |
|---|---|---|
| RealtimeKit hall (one meeting per event day) | 200 device peers + 5 hosts | **~305** |
| Publishers in the round | 130 puzzle cameras (900 kbit/s 720p layer + 150 kbit/s 180p layer) + 1-5 host cameras (1.5-2.5 Mbit/s) + host microphones | 150 + 5 |
| After Done (lounge in the hall) | lounge cameras (450 + 150 kbit/s), up to 12 voices, every viewer 16-24 small tiles | 150 × 16 tiles |
| Studio (one meeting per round) | host + guest + up to 200 hidden viewers | 50 viewers in Run B |
| Cloudflare REST calls | ~1 `addParticipant` per person and room (~150 + 5 + up to 200 viewers) + a key refresh per extra device or reconnect (~150): **~500 within the first minutes**. The limit is 3,500 per 5 min for RealtimeKit, **and these calls also count against the global 1,200 per 5 min per user** | same |
| Participant-minutes of the real evening | ~205 × 180 min + 200 × 120 min ≈ 61,000 → ~$102 after the 10,000 free [estimate, for the budget of February] | |
| R2 | ~31,000 PUTs and ~1 GB per evening. With the time-lapse on: +1 PUT and +2.4 MB a minute per filming device (~37 GB per evening, kept 7 days) | |

**The time-lapse is off on production** (`ONLINE_TIMELAPSE`) and there is no `timelapse` worker there. If February should
have it, the worker (2 CPUs, 1 GB) goes onto lily first. After time's up, ~130 renders wait in its queue: at the measured
20 s per 2-hour round [measured, venue.md §5], the last video is ready ~45 minutes after the end, and the worker takes 2 cores
during MSP's Sunday peak. Run B measures that on the sandbox, where the time-lapse is on.

## 2. What is tested, and when it passes

All numbers are on the test's own clock (k6, the browser's `getStats()`), unless they say lily.

### 2.1 HTTP and Mercure (Run A, 2×, production)

| Check | Pass |
|---|---|
| p95 per endpoint, steady phases | heartbeat ≤ 150 ms · `/-/time` ≤ 100 ms · state ≤ 250 ms · events ≤ 250 ms · media presign ≤ 250 ms · board ≤ 200 ms · people ≤ 300 ms · `live.json` with 400 participants ≤ 500 ms · watch token ≤ 1.5 s (includes the Cloudflare call) · watch people ≤ 300 ms |
| p95 within ±3 s of GO and of time's up | ≤ 500 ms, p99 ≤ 1 s, nothing over 5 s |
| Errors | 5xx + no answer < 0.1 % of requests; **0** API refusals (`rate_limited`, `retry`, `too_many_pending_media`) for traffic of the real clients' shape; 0 refused events; nothing left in any phone's outbox at the end |
| Mercure fan-out | push → arrival (`asOfMs` → received) p95 ≤ 500 ms, p99 ≤ 1 s with ≥ 800 subscribers; no stream dropped that was not cut on purpose; the hub < 180 MB of its 256 MB |
| Clock sync under load | every phone shows GO within 250 ms of the true GO (p99), p95 ≤ 50 ms (locally 4 ms). The offset error = the page's server time minus the generator's NTP time, with lily's own NTP state (`timedatectl`/`chronyc`) recorded before and after: p99 ≤ 100 ms, **also from the North American generator** |
| Uploads | presign → PUT → acknowledged p95 ≤ 2 s from Europe, ≤ 4 s from North America (R2 is in the EU jurisdiction; not measured from Canada yet, venue.md §6) |
| Queues | the `async` transport's oldest message < 60 s at any time (`VerifyOnlineMedia`); e-mails sent meanwhile are not delayed more than that |
| A host with 4 tabs | a real host browser keeps control room, stage, moderation and studio open through two countdowns: no 403, no challenge page, no `429`. **It runs from an ordinary home or mobile line** - not from a generator (the test router skips the bot-blocker) and not from an operator address (CrowdSec ignores those), or it proves nothing |

### 2.2 Video (Run B, 1×, sandbox)

venue.md §2.5 as it stands, plus the gaps found since:

| Check | Pass |
|---|---|
| Join | all 305 in the hall **within 60 s**; join time (navigation → `roomJoined`) p95 ≤ 5 s; `video-token` p95 ≤ 1.5 s; **0** `video_unreachable` |
| Stability | 99 % stay connected through the 15-minute round; outgoing 720p layer ≥ 25 fps on ≥ 95 % of the samples; packet loss < 2 % (p95 per stream); no freeze > 2 s |
| Host pages of 16 | a page of 16 cameras fills within 5 s; small tiles stay at 320 × 180 on ≥ 95 % of the 5-s samples (measured with 5 so far) |
| Stage picture | the host's stage picture does **not** flip between 720p and 180p on a steady line (docs/TODO.md, F2: seen ~every 30 s) - checked on viewers in two different boxes |
| Drop and rejoin | 20 devices killed and reopened: back in ≤ 15 s, the server's list of people right within 15 s, no ghost tiles |
| Lounge | 150 viewers × 16 tiles + 12 voices for 10 minutes: the same stability rules; voices heard by the right people only |
| Cloudflare REST | no 429; calls per 5 min < 600 (half of the global 1,200); the count is read from our own log |
| Time-lapse | every filming device's chunks arrive; the last of ~150 videos ready ≤ 60 min after the end; the sandbox worker stays inside its 2 CPUs |

### 2.3 lily and the other tenants (both runs)

| Check | Pass |
|---|---|
| lily CPU | ≤ 50 % of 16 threads at 2× (so the Sunday baseline of 12-16 % still leaves ~35 % free on the day); load5 ≤ 12 |
| Memory | each web replica < 2 GB of its 3 GB; Mercure as above; `redis-state` < 48 MB of 64 MB (the existing stop rule) |
| Postgres | connections < 300; no lock wait > 1 s (`pg_stat_activity`); commits/s recorded |
| **Other apps** | told apart by their Traefik service name and compose project label (anything that is not `myspeedpuzzling*` or `msp-sandbox*`): their p95 (`traefik_service_request_duration_seconds`) at most +20 % against the same hour a week earlier; every blackbox probe green; no container of theirs restarts or reaches 90 % of its memory cap |

### 2.4 Stop at once (Ctrl-C on every generator)

These are the tool README's rules, adopted: MSP's own pages slow down (Traefik p95 of the web router doubles), 5xx above
1 %, web CPU above 6 cores for a minute, `redis-state` above 48 MB. Added:
- another tenant's probe fails or its p95 doubles;
- the `async` queue's oldest message is older than 5 minutes;
- Cloudflare answers 429;
- lily load5 above 16.

## 3. Tooling

### 3.1 HTTP and Mercure: k6

[`tools/online-load/`](../../../tools/online-load/README.md): k6 v2.3.0 + xk6-sse, one VU per phone through the real
participant API with the page's cadences, a stream per phone, profiles `steady` / `start_burst` / `finish_wave`, a
markdown report. Measured locally: ~1 GB of memory and < 0.5 core per 100 phones [measured, spikes.md S5].

It predates the venue. **To build before Run A** (a branch of its own, k6 code only, ~1 day) [estimate]:
- the venue's reads of a phone (§1.2): the lobby board every 20 s, board reads on `online.board` (≥ 3 s, spread 0-2 s)
  and **the unspread board read at GO**, people every 60 s, stage every 30 s, messages and venue on their pushes;
- the 3-second beats after the end of a round in an event with more rounds;
- a `spectator` scenario: 3 × `/-/time`, state, `watch/token`, people every 60 s, the native EventSource, state at the
  three checks (no RealtimeKit join - k6 cannot);
- the clock-sync accuracy: each phone logs its offset next to the generator's NTP time (`chronyc tracking` before and
  after) so §2.1's offset error can be computed;
- the edge part of its README is out of date: `/api/compete/*` and `/-/time` have had their own router since 2026-10-14
  (`myspeedpuzzling-compete-api`: CrowdSec without captcha + 100 req/s, burst 200 per address, **no bot-blocker**).

The organiser still starts the round by hand ("Start at", at least 30 s ahead). The script never does.

### 3.2 Video: headless Chromium with a fake camera

A small Node runner (Playwright or Puppeteer) on each box opens the **real compete, control-room and watch pages** of the
sandbox with personal links, so the browsers make the real HTTP, Mercure and RealtimeKit load at once.

Flags on **every** browser, no exception:

```
--headless=new --mute-audio --use-fake-ui-for-media-stream --use-fake-device-for-media-stream
--use-file-for-fake-video-capture=/srv/load/puzzle-720p.y4m --use-file-for-fake-audio-capture=/srv/load/silence.wav
--autoplay-policy=no-user-gesture-required
```

- `--mute-audio` stays even though the boxes have no speakers: the same runner may be started on a Mac by mistake, and a
  headless browser there already played the time's-up alarm aloud once.
- **The clip** is synthetic: 1280 × 720, 15 fps, 10 s loop, made with ffmpeg (`testsrc2` + noise + a moving grid). It has
  no people and no real puzzle photo. It must be **noisy**: a calm loop encodes far below the real 900 kbit/s and
  understates the load. Each box gets a copy (~200 MB raw y4m) [estimate].
- **Roles:** camera device (publishes, MANUAL subscriptions as the page does), second device (`#paired` controls, watches the
  stage), host (control room with 16-tile pages, stage publishing a camera and microphone), spectator (watch page).
- **Collected per page, every 5 s** (injected script, JSON lines per box): `getStats()` - outgoing and incoming
  `frameHeight`, `framesPerSecond`, `packetsLost`, `jitter`, `qualityLimitationReason`, `availableOutgoingBitrate`; the join
  time; the page's own connection line; errors. The runner also kills and reopens 20 pages on a signal (drop and rejoin).
- Plus the box itself: CPU, memory and network every 5 s (`sar`), so a slow box is never mistaken for slow video.

**How many browsers one server holds** - no public figure fits our page:
- Loadero sizes a video participant at 1 core + 2 GB, and a group call at 2 cores + 4 GB
  ([Loadero](https://wiki.loadero.com/docs/features/flexible-compute-power));
- webrtcperf shows ~0.92 core and ~2 GB per browser session ([webrtcperf](https://github.com/vpalmisano/webrtcperf));
- just over 50 receive-only Chrome sessions filled 24 cores / 48 threads
  ([Flashphoner, 2021](https://habr.com/en/companies/flashphoner/articles/570250)).

Planning figures [estimate]: camera device 1.5 vCPU + 2 GB; second device and spectator 0.5 vCPU + 1 GB; host with 16 tiles
2 vCPU + 3 GB; lounge viewer with 16 tiles ~1 vCPU. One CCX63 (48 dedicated vCPU, 192 GB) at 70 % then holds ~22 camera
devices, or ~14 camera + 14 second devices. **The dry run measures the real number** (§5.2) and the fleet is sized from it.

### 3.3 What Cloudflare says about RealtimeKit and load

- **Price** [price]: audio/video participant **$0.002 a minute after 10,000 free minutes a month**, audio-only $0.0005 after
  10,000; "The included usage applies to all accounts". No beta or free period is mentioned
  ([pricing](https://developers.cloudflare.com/realtime/realtimekit/platform/pricing/)). Billed per second from join to leave;
  creating meetings and participants is free; every browser tab is billed on its own
  ([FAQ](https://developers.cloudflare.com/realtime/realtimekit/faq/)). Hidden watch-page viewers are participants too.
- **API limits** [price]: 3,500 requests per 5 min, and they count against the global API limit of 1,200 per 5 min per user
  ([RealtimeKit limits](https://developers.cloudflare.com/realtime/realtimekit/platform/limits/),
  [API limits](https://developers.cloudflare.com/fundamentals/api/reference/limits/)).
- **Participants per meeting: not published.** Error 1206 "Max participants limit reached" exists, so a cap per plan exists
  ([error codes](https://developers.cloudflare.com/realtime/realtimekit/humans/core/error-codes/)). The only number found is an
  unofficial "100 per session" in a third-party file. **Our hall is one meeting of ~305 peers, so this is the first question:**
  a support ticket to Cloudflare before any server is rented, plus a cheap probe in the dry run (110 idle browsers in one
  meeting).
- **Publishers, active speakers:** no published limit; the preset's `max_video_streams` sizes only the SDK's own grid
  (measured, venue.md §2.1).
- **Bots for load:** none with media. "Agent participants" join over a WebSocket without audio or video and are billed like
  participants ([agents](https://developers.cloudflare.com/realtime/realtimekit/agents/)), so they cannot stand in for cameras.
  Real browsers it is.
- **Load-testing policy:** nothing for RealtimeKit. Cloudflare's pages about load and DDoS tests are about one's own zones and
  disagree with each other ([simulate](https://developers.cloudflare.com/ddos-protection/reference/simulate-ddos-attack/) says
  no permission is needed; the
  [network-flow guide](https://developers.cloudflare.com/network-flow/tutorials/ddos-testing-guide/) says to contact them).
  RealtimeKit is a shared service: **tell Cloudflare in the same ticket**, with the date, ~350 participants and ~60 minutes.

## 4. Where the load generators run, and the cost

Prices on 2026-12-21, EUR excl. VAT for Hetzner, USD for AWS and Cloudflare.

### 4.1 The fleets

| Session | Boxes | Hours | What it holds |
|---|---|---|---|
| Calibration + dry run 20 (sandbox) | 1 × CCX63 + 1 × CPX62 + 1 × CPX22 | 2 | ramp browsers on dedicated vs shared CPUs; 110 idle browsers in one meeting; 20 devices end to end; k6 sanity |
| **Run B** - video (sandbox) | **12 × CCX63**, one of them in Ashburn (US East) | 4 | ~14 camera + ~14 second devices on each of 11 boxes (≤ 30 devices per address - Traefik's burst of 200); one box for 5 hosts + 50 spectators |
| **Run A** - HTTP 2× (production) | **24 × CPX22** (Nuremberg) + **1 × CPX21** (Ashburn) | 3 | ≤ 17 phones + ≤ 9 spectators per address; the US box 10 phones for clock sync and PUT times from America |

Why ≤ 30 devices per address: each real puzzler has an address of their own, and a generator must not become one huge
client. Traefik allows 100 req/s with a burst of 200 per address, and the GO peak is ~5 requests per device within 0.5 s.
Keeping to that needs no edge change for rate limits.

### 4.2 Hetzner Cloud (recommended)

Hourly prices from [general purpose (CCX)](https://www.hetzner.com/cloud/general-purpose/) and
[regular performance (CPX)](https://www.hetzner.com/cloud/regular-performance/). They include IPv4 and 20-60 TB of traffic,
so the video's upload (~71 GB an hour for 150 cameras [estimate]) costs nothing extra.

| Item | Type | vCPU / RAM | €/h | Count × hours | € |
|---|---|---|---|---|---|
| Calibration | CCX63 | 48 dedicated / 192 GB | 1.1626 | 1 × 2 | 2.33 |
| | CPX62 | 16 shared / 32 GB | 0.1779 | 1 × 2 | 0.36 |
| | CPX22 | 2 / 4 GB | 0.0272 | 1 × 2 | 0.05 |
| Run B | CCX63 | 48 / 192 GB | 1.1626 | 12 × 4 | 55.80 |
| Run A | CPX22 | 2 / 4 GB | 0.0272 | 24 × 3 | 1.96 |
| | CPX21 (Ashburn) | 3 / 4 GB | 0.0521 | 1 × 3 | 0.16 |
| **Total as planned** | | | | | **€60.65** (€73.39 with 21 % VAT) |
| A full rerun of Run B in the reserve slot | | | | | +€55.80 |

- Shared CPX for the second devices instead of CCX would save ~€16 but brings noisy neighbours into video numbers. The
  calibration compares the two, and the fleet may switch if CPX holds up.
- **Risks to check one week ahead:** the public pages show "currently unavailable" on every plan today (stock or a page
  artefact: check in the Hetzner Console); a project's server and dedicated-core limits are low by default and are raised on
  request. Run B needs 12 CCX63 = 576 dedicated vCPU at once. **Ask for the raise now** (Jan, in the Console).
- Billing per started hour is assumed; servers are deleted right after each session.

### 4.3 AWS spot in the selected Region, eu-north-1 (fallback)

From `~/.aws/config`; nothing was called at AWS. The project may create resources in this Region only, so there is no
American box on AWS. Spot from the public [Vantage data](https://instances.vantage.sh/) (average of 2026-12-21), on-demand
from AWS's price file behind [EC2 on-demand pricing](https://aws.amazon.com/ec2/pricing/on-demand/):

| Item | Type | vCPU / RAM | $/h spot (on-demand) | Count × hours | $ spot |
|---|---|---|---|---|---|
| Run B | c7i.8xlarge | 32 / 64 GiB | 0.3147 (1.5288) | 17 × 4 | 21.40 |
| Public IPv4 | | | 0.005 | 17 × 4 | 0.34 |
| Egress of the cameras (~40 GB) | | | $0.09/GB after the first 100 GB a month free | | 0-3.60 |
| **Run B total** | | | | | **~$22-25** (on-demand: ~$104) |

Run A on AWS would need 25 small instances (25 addresses); not priced here. Hetzner stays the place for it in any case.

Why AWS is only the fallback:
- the default spot quota is **5 vCPU** ([AWS](https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/using-spot-limits.html)),
  and 544 is needed. The raise is a request that can take days;
- spot instances can be taken back (Spot Advisor: 5-10 % for c7i.8xlarge);
- the project may be on the free plan or have a spend limit that pauses it mid-test (check AWS Settings > Billing);
- prices move by the hour.

It is cheaper than Hetzner only while spot stays low. **Recommended: Hetzner** - a fixed price, the provider we use, traffic
included, one American location.

Cloudflare's own compute was not considered: no Cloudflare product found runs a browser with a fake camera and our flags
(not verified in depth).

### 4.4 Cloudflare for the test itself

| | Minutes / operations | Cost |
|---|---|---|
| Calibration: ~40 browsers × 60 min | 2,400 | |
| Dry run: 20 devices × 20 min | 400 | |
| The probe: 110 idle browsers × 5 min | 550 | |
| Run B: the round 305 × 20 min (with the join ramp), the lounge 155 × 13 min, 50 spectators × 20 min | ~9,100 | |
| Run A: 2-3 real host browsers × 120 min (the spectators only take tokens) | ~360 | |
| **RealtimeKit, as planned** | **~12,800 min** | $0 if the calibration and the dry run (29 Dec, ~3,350) use December's free 10,000 and January (~9,500) stays under its own; **$5.62** if all of it falls into January; +$18.23 for a rerun of Run B; worst case (no free minutes left, rerun) $43.85 |
| R2, both runs | ~45,000 PUTs (Class A, 1 M free), ~45,000 HEAD/GET (Class B, 10 M free), ~12 GB for ≤ 7 days ≈ 2.7 GB-month (10 free) | **$0** (beyond the free tier it would be ~$0.25) - [R2 pricing](https://developers.cloudflare.com/r2/pricing/) |

The browsers stay out of RealtimeKit outside the measured windows: a meeting bills from join to leave, so 355 browsers left
connected for 90 minutes would cost 32,000 minutes. Read the used minutes from Cloudflare's dashboard before and after each
session.

**Total of the test: €60.65 + $0-6** (Hetzner excl. VAT; RealtimeKit; R2 free).

## 5. Run order and safety

### 5.1 Which target, and why

| | Production at its quiet hour | Sandbox |
|---|---|---|
| Tests what the evening uses | yes: the same web replicas, Postgres, Mercure, Traefik routers, R2 bucket | no: its caps are a quarter of production's (2 × 8 workers at 2 CPUs, db 2 CPUs); it would measure the caps |
| Data | a draft event only its creator sees; deleted afterwards | made-up by design |
| Bot-blocker in front of HTML pages | yes: it scores headless browsers and may challenge them | no (pages run on `public-edge`) |
| RealtimeKit | production's app: 300 test people in its pool for 7 days | its own app, so production's pool stays clean |
| Same physical box | yes | yes - box-level headroom and the other tenants are tested either way |

So: **Run A (HTTP, k6, 2×) on production**, where the capacity question is, with k6 skipping most HTML
(`PAGE=0`). **Run B (video, browsers) on the sandbox**: its video and R2 are Cloudflare's, not the sandbox's, and the
browsers there meet no bot-blocker.

If the sandbox's caps get in the way of Run B (the browsers' own ~160 req/s before GO on 16 workers at 4 cores),
lift them for the window: web `num 32`, `cpus` 6, then revert. That is a lily.srv change (step 9 below).

The real check of production's video comes on 24 Feb with the team of 10.

**Hours:** Tuesday or Wednesday **05:00-06:25 Prague**: the week's quietest hours (the tool's README, measured from
Prometheus on 2026-10-11) and before the 06:30 backup and the AI jobs at 07:20. At 05:00 Prague it is 23:00 on the US East Coast,
so some American players are still about. A run that is not done by 06:25 stops and goes to the reserve slot. Only the browsers and k6 stop then: the sandbox's
time-lapse queue may go on rendering after it (2 CPUs, capped), watched from Grafana.

| Date | Session | Target |
|---|---|---|
| now | Cloudflare ticket (§3.3); Hetzner limit raise; the AWS spot quota request (5 → 544 vCPU, so the fallback is real); build the k6 additions and the browser runner (branch, local walk) | - |
| Tue 29 Dec, 05:00 | calibration + dry run 20 | sandbox |
| Tue 5 Jan, 05:00 | Run B | sandbox |
| Wed 6 Jan, 05:00 | Run A | production |
| Thu 7 Jan, 05:00 | reserve: a failed or interrupted run again, or a rerun after a fix | either |
| Fri 8 Jan | yes or no (§6), written into venue.md §2.5 and STATUS.md | - |

### 5.2 The dry run with 20 (29 Dec)

1. 20 devices: 10 cameras + 10 second devices, 1 host, 5 spectators, through one 6-minute round; check every collector
   writes, the reports open, the clean-up of §5.6 works.
2. Calibration on the CCX63 and then the CPX62: camera browsers +5 every 2 minutes until CPU > 75 %, the outgoing frame rate
   < 25 fps or `qualityLimitationReason = cpu`; the same with 16-tile lounge viewers and with second devices. This gives
   `N_camera`, `N_lounge`, `N_second` per box type.
3. 110 idle browsers (no camera, nothing subscribed) join one meeting for 5 minutes: crosses the unofficial "100" without
   video cost. Error 1206 here = no-go for the one-hall design, before Run B is rented.
4. k6 with 20 phones against the sandbox with the new venue reads, `SSE=1`.
5. Size Run B's fleet from step 2; if it differs from 12 × CCX63, change §4 and tell Jan the new total before renting.

### 5.3 Telling the other apps apart, and protecting them

- **Told apart by:** Traefik's `service` label (`myspeedpuzzling-*@docker`, `msp-sandbox-*@docker` are ours, everything
  else is somebody else's), the containers' compose project label, and the per-container CPU in Prometheus
  (`container_cpu_usage_seconds_total` by `name`).
- **A Grafana view for the window** (read-only): lily CPU and load, our web/db/Mercure/Redis containers, Traefik p95 by
  service with ours and the rest as two groups, the blackbox probes, the `async` queue's age.
- **Protection:** the stop rules of §2.4 (someone else's probe or p95 stops the run); the quiet hour; batch jobs paused
  (step 7); production web has no CPU cap today, so if Run A ever needs it, `cpus: 8` on each web replica for the window is
  the brake (step 10, only if needed).

### 5.4 The edge: what would block the generators, and what to change (each needs Jan's OK)

What stands in the way today:
- `/api/compete/*`, `/-/time`: CrowdSec decisions (bans only, no captcha) + 100 req/s burst 200 per address. Fits with ≤ 30
  devices per address. **A Hetzner address that is on CrowdSec's community blocklist is refused outright** - check every
  generator address before the run.
- Watch page, control room and other HTML: `myspeedpuzzling-edge` (CrowdSec with captcha) + **the bot-blocker** (90 requests a
  minute per address + User-Agent, a risk score on HTML pages).
- Mercure: the shared `public-edge` (CrowdSec + the same rate limit).
- CrowdSec scenarios read the access log. Which of the venue's paths its exceptions cover is in the server's own repository;
  check the watch page's reads there before Run A.
- **The sandbox serves `/build` through the same per-address rate limit** (100 req/s, burst 200). ~28 cold browsers per box
  loading their chunks at once would get 429s and spoil the join times. So each box starts its browsers **one every 2 s**
  from **a warmed profile copied per browser** (assets and the service worker already cached); the 110-browser probe too,
  over 4 boxes or with the same pacing.

The changes, temporary, in lily.srv, each with Jan's OK in chat, made the day before and removed after the run:

| # | Change | Why | Undo |
|---|---|---|---|
| 1 | Read-only first: `cscli decisions list -i <address>` for every generator address | a recycled cloud address may be banned already: replace that box | - |
| 2 | A CrowdSec whitelist file `zz-whitelist-loadtest.yaml` with the generator addresses (names come from `hcloud server list`), for production and sandbox | a crawl scenario must not ban a generator mid-run; it also keeps the test from measuring the defences | delete the file, reload CrowdSec |
| 3 | A Traefik router `myspeedpuzzling-loadtest` (file provider, **priority 20**: above the pages routers (1, 10), below every specific one (50, 100) so Mercure, `/api/compete/*` and the assets keep their own): `Host(myspeedpuzzling.com) && ClientIP(<generator addresses>)`, the `myspeedpuzzling-api-edge` chain - **with** the rate limit, **without** the bot-blocker. A request body from it is not buffered at the edge (the body router's buffering is skipped) - fine for k6 | the k6 spectators' HTML and the host simulation reach the app; everything else stays as for real visitors | delete the file (Traefik watches the directory) |
| 4 | Optional: `ONLINE_WATCH_MAX_SPECTATORS=300` on the sandbox | only if Jan wants 300 spectators tested; production keeps 200 | revert the line |
| 5 | Nothing at Cloudflare: R2 and RealtimeKit see real clients | - | - |

### 5.5 The day of a run

6. The day before: the test event on its target. A **draft** event "Online load test (made-up)" with one online round (60 min), made with the
   internal API (`PUT /internal-api/rounds/{id}/online-timing`, `POST …/participants` with "Load Tester 0001…", `GET
   …/online-links`). The links file goes onto the generators only (they are access rights).
7. Pause, with Jan's OK: the vision cycle (its `ENABLED` marker), and check that no backup or restore test is due in the window.
8. Rent the boxes (`hcloud`, cloud-init: Chromium or k6, Node, the clip; SSH only from the operator's address). Record
   `chronyc tracking` on each box and the time state on lily.
9. Sandbox caps lifted (Run B only, if the calibration says so) - Jan's OK.
10. Prometheus baseline: 15 minutes of the quiet hour before the start.
11. The ramp (Run A, per the tool's README): 25 → 100 → 200 → **400 phones + 200 spectators**, then `start_burst` and
    `finish_wave` at 400. Jan or a helper schedules each start ("Start at", ≥ 30 s ahead) and presses "End now". Hosts:
    2-3 real browsers with 4 tabs each, from a home or mobile line (§2.1).
12. Run B: hosts and second devices join first, then the 150 cameras within 60 s; a 15-minute round; 20 drop and rejoin
    at minute 8; Done spread over minutes 10-14; time's up; then the lounge for 10 minutes; the time-lapse queue watched
    until the last video.
13. Every browser and k6 leaves its meeting the moment its window ends (minutes are billed).

### 5.6 Clean-up afterwards

By the rules for remote deletions: counts and names first, Jan's OK in chat for that exact deletion, the narrowest command,
a dump offered first where it is cheap.

| What | How | Check |
|---|---|---|
| Generator boxes | `hcloud server delete` by name, the SSH key and firewall too | `hcloud server list` empty; the bill the next day |
| Links files, reports with tokens | deleted from every box before it is deleted, and from the Mac | - |
| The test event (production: draft; sandbox) | reset the round, delete the event with its participants - the links die with them | read-only `SELECT count(*)` of entries, media rows and messages left for its id: 0 |
| R2 objects | production: the objects under `online/<competitionId>/` of the load event - listed and counted first, then deleted by that prefix only; sandbox: the same, or left to the 7-day prune | the count after: 0 |
| RealtimeKit participants | `myspeedpuzzling:prune-live-video-people` deletes them 7 days after the event's date (both apps); nothing to do | the app's participant count in the dashboard |
| Edge | the whitelist file and the router removed, sandbox caps and the `ENABLED` marker back | `git diff` of lily.srv clean against main; Traefik's router list |
| Messenger rows, Redis presence | consumed / expire by themselves | the queue empty |

## 6. Yes or no on 8 January

**Yes** when all of these hold:
- Run A passes §2.1 and §2.3 at **2×**;
- Run B passes §2.2, which is venue.md §2.5's yes;
- one meeting holds the hall: Cloudflare's written answer of ≥ 350 participants, or Run B's 305 all in with no error 1206
  (the 110-browser probe only rules out a cap of 100);
- the American generator's clock and upload numbers pass.

**What a no leads to**, cheapest first. Each is a known lever, so a no is a plan for February, not the end.

| What failed | The fallback |
|---|---|
| lily CPU, web threads or p95 at 2× (but fine at 1×) | for the evening: pause every batch job, move the 18:30 backup, a third web replica or 48 threads, `cpus` caps on the sandbox and the other heavy tenants for the evening; rerun Run A in the reserve slot |
| lily itself is not enough | **a dedicated web box for the event**: a Hetzner Cloud CCX43 (16 dedicated vCPU, €0.3766/h, ~€3 for an 8-hour day) with the web container, serving `/api/compete/*`, `/-/time` and the compete page through lily's Traefik over WireGuard to lily's Postgres and Redis. A lily.srv change; rehearsed on 24 Feb, never first on the 28th |
| The `async` queue falls behind on `VerifyOnlineMedia` | the HEAD outside the transaction on its own transport and consumer (STATUS.md "Next" 3) - a code change before February |
| Mercure fan-out or memory | raise its 256 MB cap; spectators on YouTube instead of the watch page (obs-youtube.md) |
| One meeting cannot hold ~305 peers | split the hall: one meeting per round and one per lounge table, or the cameras on Cloudflare's Realtime SFU (venue.md §2.5's own fallback) |
| Video unstable with 150 publishers | **a cap per round**: at most ~100 cameras per round (two heats), or camera only for the top of the board; the simple timer for the rest |
| Cloudflare REST 429s at the doors | spread the joins (keys asked for over 2-3 minutes by a server-side queue), keys made ahead for the people already checked in |
| Spectators beyond 200 | YouTube (obs-youtube.md) |

## 7. Loose ends this plan does not settle

- The per-meeting participant limit and the load-test policy for RealtimeKit wait for Cloudflare's answer (§3.3).
- Whether the time-lapse runs on production on 28 Feb (§1.4): Jan's call. With it, the `timelapse` worker goes onto lily first.
- Real phones (iPhone, Android) are not simulated: device-test.md and the team of 10 on 24 Feb cover them.
- The page load of 300 devices is served from lily without a CDN (~0.6 GB in minutes) [estimate]; Run B measures it from
  the sandbox.

## 8. Research behind this page (2026-12-21)

- lily, read-only: `nproc`, `lscpu`, `free -h`, `docker ps`/`stats`, Prometheus (7 days and Sunday 20 Dec), Mercure's
  metrics, `timedatectl`, `/etc/cron.d`; lily.srv `apps/myspeedpuzzling/compose.yaml`, `apps/msp-sandbox/compose.yaml`,
  `infra/traefik/dynamic/middlewares.yml`, `apps/myspeedpuzzling/traefik-dynamic/myspeedpuzzling.yml`, `infra/crowdsec/`.
- This repository: `assets/controllers/compete_controller.js`, `assets/online/*`, the online controllers,
  `config/services.php`, `config/packages/rate_limiter.php`, `tools/online-load/`, spikes.md S5, venue.md §2.
- Public pages: Cloudflare RealtimeKit pricing, FAQ, limits, error codes, agents, best practices; R2 pricing; Hetzner Cloud
  CCX / CPX / CX pages; AWS on-demand price file, Vantage spot data, the EC2 spot limits page; Loadero, webrtcperf, Flashphoner.

## 9. Numbers not verified

| Number | Why it is open | How it gets settled |
|---|---|---|
| Max participants in one RealtimeKit meeting | not published; only an unofficial "100" | Cloudflare ticket + the 110-browser probe |
| Whether RealtimeKit's REST calls really count against the global 1,200 per 5 min | the limits page says so; not tried | counted in Run B |
| Browsers per CCX63 (~22 cameras or ~14 + 14), vCPU per browser (0.5-2) | vendor sizing and one 2021 benchmark, not our page | calibration (§5.2) |
| 12 × CCX63 for Run B, and so €55.80 | follows from the line above | recalculated after the calibration |
| Hetzner availability ("currently unavailable" on every plan) and the project's limits | public page, not the Console | Console, a week ahead |
| Hetzner billing per started hour; the hourly price in Ashburn (the page shows one hourly price per plan; Ashburn's monthly price is slightly higher) | not stated | the invoice |
| AWS spot $0.3147/h | an average of one day from third-party data; spot moves | only if AWS is used |
| AWS project plan, spend limit, spot quota | not called | AWS Settings and Service Quotas, by Jan |
| Requests per device and phase (§1.2) | from the code; the venue's reads were never measured under load | Run A's report by endpoint |
| The evening's totals (§1.4): devices 200 / 305, 200 spectators, two 60-min rounds | assumptions about the event | the organiser's final numbers |
| Payload and HTML sizes, ~0.6 GB of assets at doors open | not measured (the dev build is not representative) | Run B |
| ~71 GB/h of camera upload, ~40 GB per Run B | 150 × 1.05 Mbit/s, from the bitrates set in code | Run B's `getStats()` |
| 61,000 participant-minutes (~$102) for the real evening | depends on how long people stay | the dashboard after 24 Feb |
| RealtimeKit's December minutes already used | not read | the dashboard before the dry run |
| R2 storage price for new subscriptions from 1 Jan 2027 ($0.0185 per GB-month) | from the changelog; too small to matter here | - |
| Time-lapse: last of ~130-150 videos ~45 min after the end | from a bench of one 2-hour round at 20 s | Run B |
| The y4m clip size (~200 MB) and whether Chromium keeps it all in memory per browser | not tried | calibration |
| Whether the bot-blocker counts a signed-in host's background requests (~99 a minute with 4 tabs) | not in the docs | Run A, real host browsers |
| How many requests a cold browser makes for the assets, and whether pacing at one per 2 s is enough | not measured | the dry run |
| The Sunday baseline on 28 Feb (12-16 % CPU, ~7 req/s on 20 Dec) | one Sunday only | Prometheus on 21 and 28 Feb |
