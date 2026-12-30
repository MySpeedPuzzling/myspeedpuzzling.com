# Barcode scanner: reliable EAN reading

**Status:** research and proposal 2026-10-05. Step 0 shipped 2026-10-06. The camera fixes of Step 2, the resolution,
cropped decoding and acceptance of Step 3 and the debug overlay of Step 1 shipped together on 2026-10-13 (§5.6).
The beacon and the server net shipped on 2026-10-18 (§5.1), both readers side by side on Android on 2026-10-19 (§5.7).
Step 4 is not built. What a scan the catalogue does not know suggests (the brand code in the barcode, Open Icecat):
[missed-scan-suggestions.md](missed-scan-suggestions.md) (2026-12).
**Scope:** `barcode_scanner_controller.js` and everything that reads its output: multiscan, the add-time form, the global
search, plus the server-side EAN lookup (`SearchPuzzle::allByEan()`).

## 1. Why now

On 2026-10-04 the scanner switched to our own zbar decoder on every platform (`47316906`) and started decoding each camera
frame once (`f2a9655a`). The reason was a real misread: Android's built-in detector read Ravensburger `4005555011897` as
`0045555011897`, stored as `45555011897` (`docs/features/multiscan/README.md`, "Decoder").

The first Android player we asked to re-test replied (2026-10-05):

> I just tried scanning the code now and it didn't work - the camera couldn't focus properly, so I can't check how the
> code is read on my device.

Production says the same. Add-form barcode lookups (`/puzzle-by-ean-search/…`, Traefik spans in Tempo, 2026-09-28 to
2026-10-05):

| | before the switch (141 h) | after (27 h) |
|---|---|---|
| Android lookups per day | 169 | 92 (-46 %) |
| iOS lookups per day | 128 | 140 |
| Android share of lookups | 57 % | 40 % |
| Android share of players who scanned | 54 % | 41 % |

27 hours over a weekend is a short window, so read it as a strong signal, not a precise number. Nobody saw it until a
player wrote back, because a scan that fails leaves no trace on the server.

Who scans:
- The add-time form scanner is open to every signed-in player: about 290 successful scans a day from about 750 players a
  week. Of them, 53 % are on Android (47 % Chrome, 6 % Samsung Internet), 44 % on iOS (38 % Safari, 7 % Chrome) and 2 %
  on desktop.
- Multiscan and the global search scanner are members only. Multiscan saw about 115 scans a day from 41 players a week.

So the fix swapped a rare wrong read for no read at all on a big part of Android. This document explains why, and
proposes a scanner that reads blurry, small codes on every phone *and* never hands over a wrong code.

## 2. What happens on an Android phone today

Three things stack up.

**1. Possibly the wrong lens.**
- `facingMode: 'environment'` does not mean "the main camera" in Chrome on Android:
  - the Android device factory lists cameras from the highest index down and appends back cameras in that order;
  - Blink then prefers the first match ([factory source](https://github.com/chromium/chromium/blob/main/media/capture/video/android/video_capture_device_factory_android.cc),
    [tie-break](https://github.com/chromium/chromium/blob/main/third_party/blink/renderer/modules/mediastream/media_stream_constraints_util_video_device.cc)).
- So on phones that expose several back cameras (Samsung especially), the scanner opens the **highest-index** one. That is
  often the ultra-wide, which frequently has no autofocus. A telephoto would not focus closer than about 40-60 cm.
- Field reports: Galaxy S21 opens the ultra-wide ([quagga2 #504](https://github.com/ericblade/quagga2/discussions/504)),
  "always use the last element" ([W3C mediacapture-extensions #20](https://github.com/w3c/mediacapture-extensions/issues/20)).
- Every commercial web SDK re-picks the camera on Android: STRICH, Scandit and Dynamsoft take "camera 0, facing back".
  Chrome 139 renamed the labels from "camera2 N" to "camera N".
- iPhones are fine. Since iOS 16.4, Safari picks the triple/dual-wide virtual camera, which switches to macro by itself.

**2. Few pixels.**
- `getUserMedia({ video: { facingMode: { ideal: 'environment' } } })` asks for no resolution, so Chrome on Android
  delivers **640×480**. Held upright, that is **480 px across**.
- The scanner zooms to 2× where it can. Chrome implements zoom as a crop of the whole sensor (`SCALER_CROP_REGION`),
  scaled down to the stream, so it adds real detail. It does not change the lens's minimum focus distance.

**3. A strict decoder, a focus that is never nudged.**
- zbar decodes the whole frame. It needs **≥ 1.5 px per bar module** on perfectly sharp frames and about 2 with real-world
  blur, and the bars must be sharp: blur up to about 0.45 module (σ). Every read must also pass zbar's `quality > 8` and
  agree over **10 different frames**.
- Chrome runs continuous autofocus over the whole frame and never triggers a new focus pass. `focusMode: 'single-shot'`
  has been a no-op since 2017. What does restart it is a mode change (manual → continuous), which is what STRICH's
  tap-to-focus does.

Pixels per bar module on a typical phone main camera (26 mm equivalent), phone upright, 2× zoom, a puzzle box EAN printed
at 80 % size (module 0.264 mm):

| Stream | across | at 10 cm | at 15 cm | at 20 cm | at 30 cm | zbar's 2 px/module up to |
|---|---|---|---|---|---|---|
| 640×480 (today) | 480 px | 2.5 | 1.7 | 1.3 | 0.8 | **12.7 cm** |
| 1280×720 | 720 px | 5.1 | 3.4 | 2.5 | 1.7 | 25 cm |
| 1920×1080 | 1080 px | 7.6 | 5.1 | 3.8 | 2.5 | 38 cm |

Without zoom support, halve the distances: 640×480 then needs the phone at about 6 cm. A 100 % EAN gives 1.25× more.

Phone main cameras focus from roughly 10-20 cm (Safari reports 0.15 m for the iPhone 13 Pro's main camera). **At
640×480, zbar can only read inside the zone where the camera cannot focus.** The player moves closer to make the code
bigger, the picture goes soft, and nothing reads. On the wrong lens it is worse. The preview looks soft anyway: 480 px
stretched over a phone screen 1,100+ device pixels wide.

Google's detector got away with it because it reads coarser and blurrier frames than zbar. That is also the decoder
that produced the misread.

We do not know which phone, lens or resolution the reporter's scanner actually opened. The beacon in §5.1 will log it.

## 3. Findings (synthetic frames)

A simulator renders camera frames of EAN-13 codes with a controlled sampling (px per module) and blur, plus noise, low
contrast, tilt, perspective, bars printed wider or thinner, glare, phone-style sharpening and gamma. Every decoder sees
the very same frames. The method and scripts are in §9.

### 3.1 Blur is the wall, and it sits in a different place for each decoder

Share of single frames read correctly. Gaussian blur σ in bar modules, sampling 2-3 px/module:

| Blur σ (modules) | 0.3 | 0.45 | 0.6 | 0.75 | 0.9 | 1.05 |
|---|---|---|---|---|---|---|
| zbar, `quality > 8` (today) | 100 % | 77-87 % | 7-10 % | 0 % | 0 % | 0 % |
| zxing-cpp (`zxing-wasm` 3.1.4) | 90-100 % | 73-80 % | 3-30 % | 0 % | 0 % | 0 % |
| Model-based prototype (§5.4) | 100 % | 100 % | 100 % | 100 % | 100 % | 100 % |

Defocus (a disk, the shape real out-of-focus blur has), 2-3 px/module:

| Disk radius (modules) | 0.5 | 0.7 | 0.9 | 1.1 | 1.3 | 1.5 |
|---|---|---|---|---|---|---|
| zbar, `quality > 8` | 100 % | 87-100 % | 3-10 % | 0 % | 0 % | 0 % |
| zxing-cpp | 70-97 % | 73-93 % | 47-63 % | 0 % | 0 % | 0 % |
| Model-based prototype | 100 % | 100 % | 100 % | 100 % | 100 % | 100 % |

Sampling: zbar needs ≥ 1.5 px/module even on sharp frames (1.25 → ~50 %). The prototype read 100 % at 1.25 px/module.

Mixed "hard" frames (random blur of both kinds, motion blur, noise up to 18 levels, contrast down to 25 %, tilt ±8°,
perspective, uneven bars, gamma, sharpening halos), 150 frames:

| | read correctly | wrong |
|---|---|---|
| zbar, `quality > 8` | 45 | 0 |
| zxing-cpp | 62 | 0 |
| Model-based prototype | 148 | 2, both below the acceptance threshold |

### 3.2 Misreads: where they come from

- The Android misread is a *parity* misread: every G-coded digit of the left half comes back as the L-coded digit one bar
  module away. The parity pattern becomes LLLLLL, so the first digit becomes `0`, and for some prefixes the check digit
  still holds.
- All known check-digit-valid misreads are reproduced by a uniform bar width change of at most one module: our two, plus
  three reported against ZXing. The bars come out thinner or thicker than nominal from printing, exposure or blur.
- Decoders that classify each digit by its bar and space widths (the ZXing family) fall into it. zxing-cpp made exactly
  this misread in the simulation: `0065577011897` for `4005555011897`, `0065530100330` for `4005556100330`,
  `0045517011897`, …
- Google's Android engine is not ZXing:
  - Chrome's `BarcodeDetector` wraps Play services' "Barhopper";
  - ML Kit's build of it ships TFLite models for 1D codes (a feature extractor plus an autoregressive decoder), so it is at
    least partly a neural sequence decoder;
  - that explains both its blur tolerance and its stable, check-digit-valid misreads;
  - its public misreads go beyond the parity kind (EAN-13 `9100000013510` read as `2455340606005`; a blurry EAN-13 read as
    an EAN-8). **A read from the native detector alone can never be trusted, whatever its first digit.**
- zbar measures edge-to-similar-edge distances. UPC was designed for exactly that, because they do not change when all
  bars grow or shrink. zbar never made the parity misread here.
- zbar is not flawless: in Dynamsoft's benchmark on out-of-focus EAN-13 it made 8 misreads (§3.5). Its remaining risk is
  two bar-width-tested digit errors (1↔7, 2↔8) that cancel in the check digit. They are random, not stable, so a few
  agreeing frames filter them.
- The model-based prototype fits the bar width change as a parameter, so it does not make it either. On 243 frames of the
  three exposed codes, with bars changed by -0.6 to +0.6 module plus blur: prototype 240 right, 0 wrong; zbar 74 right,
  0 wrong; zxing 77 right, **5 wrong, all of them this misread**.
- Wrong reads cluster on codes starting with `0`, the UPC-A space. Most of zxing's wrong reads in every run started with
  `0`, and zbar's rare garbage reads after aggressive sharpening did too. But **26.5 % of catalogue codes genuinely start
  with `0`** (Buffalo Games, Ceaco, Masterpieces, Cobble Hill, Eurographics, …). So `0` codes need more evidence, they
  cannot simply be refused.
- Exposure is wide: **51.6 % of catalogue codes** have a same-direction parity misread that keeps the check digit. It is
  not a Ravensburger quirk; Ravensburger is simply the most scanned brand.

### 3.3 The catalogue is an exact safety net

When a scanned code is not found, the codes it could have been misread from can be computed (the inverse of the parity
misread) and looked up:

- Across the catalogue (dump of 2026-10-04), **every one of the 57,176 possible misread codes resolves to exactly one
  catalogue code**, the right one. Nothing is ambiguous.
- No genuine code can be "corrected" by mistake: the correction only runs when the code is not found. Only 2 genuine-looking
  catalogue codes collide, and both are stored misreads.
- Catalogue codes that are still misreads:
  - `45555014409`, `45555018124`, `45555020493` (already in `docs/TODO.md`).
  - **New:** `045570100330` on *The World of Trolls* (`01947b9c-24c6-7359-972a-54f6a6d86402`). This is most likely
    Ravensburger `4005556100330`, read with a mixed-direction parity misread. Worth a look at the box.

### 3.4 Speed

zbar on an M-series Mac (phones are roughly 3-6× slower):

| Frame | every line both ways | every 2nd line both ways |
|---|---|---|
| 480×640 full frame (today) | 11.6 ms | 6.5 ms |
| 1080×1920 full frame | 71 ms | 36 ms |
| 1080×640 centre band of 1080p | 24 ms | **11.5 ms** |

Decoding the band the viewfinder shows, at full resolution, costs about what today's 640×480 frame costs.

The prototype decoder is unoptimised: about 65 ms per scanline band on a Mac, 70 % of it in a list-Viterbi written with
string keys and objects. The model maths itself is about 5 % of the time. An implementation with typed arrays, and
templates built by adding precomputed edge responses, should be well over 10× faster. It still has to be measured on a
mid-range Android.

### 3.5 What others found

- **Gallo & Manduchi** ([TPAMI 2011](https://users.soe.ucsc.edu/~manduchi/papers/barcodes.pdf)) decoded UPC-A with
  deformable templates and dynamic programming, the same family as our prototype:
  - it reads scanlines down to about 1.05 px/module;
  - on their "no focus" set it read 9 of 21 codes, where two commercial decoders of the time read none.
  - No open-source implementation of that decoder exists, and no open-source JS/WASM decoder beats zbar or zxing on blurry
    EAN. `zedbar` (Rust/WASM, 2026) is a port of zbar with the same decoder.
- **Dynamsoft's benchmark** on out-of-focus EAN-13 (ArTe-Lab set 2, vendor-run, versions not disclosed):

  | Engine | Read rate | Misreads |
  |---|---|---|
  | Dynamsoft | 81.9 % | 0 |
  | Scandit | 79.1 % | 1 |
  | zbar | 14.0 % | 8 |
  | zxing-cpp | 10.2 % | 2 |

  Same picture as our simulation: free decoders hit a blur wall early, and the paid ones use model-based or neural
  deblurring.
- **Reference false-read rate:** UPC-A by laser scanners with reference decoders, about 1 error in 400-800k characters
  (Ohio University / AIM data integrity test). A mod-10 check digit lets about 10 % of random multi-digit errors through.
- **Upstream activity:** zbar's EAN decoder has not changed since 2019 and `@undecaf/zbar-wasm` is dormant (0.11.0, 2024,
  still zbar 0.23.90), so upgrading changes packaging, not reading. zxing-cpp is active (3.1.1, 2026-07) but has nothing
  for the parity misread.

## 4. Requirements

1. Read within about a second at a comfortable 15-30 cm, on Android and iOS, in normal indoor light.
2. Never hand over a wrong code. Target: no check-digit-valid misread in 100,000 accepted scans, and no "code" read off
   box art.
3. The same decoding path on every platform, so a bug or fix shows on Jan's iPhone too.
4. Tell the player what to do when it cannot read ("move further away", "turn on the light"), instead of silently failing.
5. Measured, so the next regression shows in the numbers before players write in.

## 5. Proposal: one step at a time, each one measured

Not everything at once:
- **The failures are per device.** Lens choice, focus behaviour and supported resolutions differ by phone model and
  browser. We can test four phones; the 11,000+ players' phones test it for us, but only if we measure.
- **2026-10-04 was a one-shot change** verified on one iPhone and in simulation. It cost a large share of Android scans,
  and nobody saw it for a day.
- **One variable per release.** With five changes in one release, a drop on Samsung Internet cannot be traced to any of
  them, and undoing it means undoing the good ones too.
- **Wrong reads are too rare to count.** At our volume (~290 add-form + ~115 multiscan scans a day), a 1-in-10,000
  misread shows up about once a month. Misread safety is therefore verified by construction, not by an A/B test:
  - the synthetic bench (§7);
  - cross-engine agreement in shadow mode (§5.4);
  - the server net (§5.1).

Development can overlap: Step 3 can be built while Step 2 is measured. The gates are on rollout, not on coding.

### 5.0 Step 0, now: stop the loss on Android (shipped 2026-10-06)

- Restore the engine choice from before `47316906`:
  - the browser's `BarcodeDetector` where it supports `ean_13` (Android Chrome, Samsung Internet);
  - zbar everywhere else.
  - Keep `f2a9655a` (one decode per frame, frames with two codes ignored, loop guard).
- The misread stays contained meanwhile:
  - `Value\EanList` already refuses the `45555…` forms on the add form and in "Suggest a change";
  - §5.1 widens the net within days.
- The trade-off: the parity misread (16 stored cases in ~2.5 years of native scanning) against a large share of Android
  scans failing now.
- As built (`_detectorClass()` + `_nativeReadsEan()`):
  - the native detector is used when `getSupportedFormats()` lists `ean_13`;
  - zbar is downloaded only when it is needed, so Android no longer depends on jsdelivr;
  - checked with mocked browsers (every branch, incl. the CDN down) and with Chrome's fake camera on the zbar path
    (Ravensburger code read in 490 ms). Chrome on Linux does not expose `BarcodeDetector` at all.
- **Check:** re-run the Tempo count (§1) after a few days. Android lookups per day should be back near 169.

### 5.1 Step 1, days 1-3: measure, and the server net. Nothing changes in how the scanner reads

**Shipped 2026-10-18 (Jan: "build only what is definitely an improvement, checked and verified"):**
- **Server net** = `Query\FindPuzzlesByScannedEan` (+ `Value\EanParityMisread`): `SearchPuzzle::allByEan()` first; when it
  finds nothing for a code starting with 0, every code the read could be a parity misread of (first digit 1-9, each G
  digit any digit one module away, check digit right - at most 68), one query on `search_codes` (11 ms worst case on the
  dev copy of production), corrected only when **exactly one** of them is in the catalogue (hidden puzzles count, but are
  never returned). Used by the add form / "Report duplicate" (`puzzle_by_ean_search`, answers `correctedEan`) and
  multiscan (`GetMultiscanCandidates`); **API v1 keeps the exact lookup** and `FindPuzzlesByExactEan` (the write guard)
  too. Checked on the production catalogue (24,471 codes, 2026-10-18): all 61,415 possible misreads of catalogue codes
  lead back to the right code, 0 to a wrong one, 0 ambiguous; of the 6,558 genuine codes starting with 0 none would be
  taken for another code if it were new (the 2 that would are themselves stored misreads, `45555018124`,
  `45555020493`). Each correction is an info line "Scanned barcode corrected from a misread" on channel
  `barcode_scanner`.
- **Beacon** `POST /-/scan-session` (`ScanSessionController`): one report per camera session, sent with `sendBeacon`
  when the camera stops or on `pagehide` - page (ids → `{id}`), engine / forced, outcome `read` / `no-read`, reads,
  first read and duration in ms, frames and decode time, codes seen, camera label and pick, video size, zoom, focus
  modes, torch, the phone model (client hints) and the user agent. Info line "Barcode scanner session" on channel
  `barcode_scanner` (own prod handler, counted in Loki, never Sentry). "Typed by hand" is not reported.
- Not built: the `EanList` generalisation (refusing codes needs its own check - the server net already keeps a
  correctable misread from being offered as a new puzzle), the A/B switch (§5.5), change proposals for stored misreads.

**One beacon per scanner session**, `POST /-/scan-session`, like `/-/asset-load-failure`. Logged at `info` on its own
channel, kept out of Sentry. Fields:
- page (multiscan / add form / search) and platform group;
- the phone model where the browser tells it (`navigator.userAgentData.getHighEntropyValues(['model'])`, Chromium only;
  user agents no longer carry it);
- camera label, video size, zoom, `getSettings()` and `getCapabilities()` (focus modes, torch, `focusDistance.min`);
- engine(s) that produced the accepted code, time to accept, frames decoded;
- outcome: accepted / closed without a read / typed by hand;
- the experiment variant, and whether the server corrected the code.

**`?scan-debug=1` overlay** with the same live data, plus per-frame reads. Testers and players can send a screenshot
instead of "it doesn't focus".

**Server net:**
- `SearchPuzzle::allByEan()`, when nothing is found and the code starts with `0`: compute the codes it could have been
  misread from (inverse parity misread, any direction) and look them up.
  - Exactly one found → return it, marked as corrected, and log it.
  - It is one chokepoint: multiscan (`GetMultiscanCandidates`), the add form (`SearchPuzzleByEanController`) and API v1.
- `Value\EanList`: generalise the `45555…` rule. Refuse a code whose 7-digit prefix is a misread image of a well-used
  catalogue prefix, when that prefix is not itself a real one, and suggest the original. `LinkEanToPuzzle` and quick-add
  use the same rule.
- File change proposals for the stored misreads (§3.3), as Jan's rule says.

**Gate:** 3-5 days of baseline per platform group (Android Chrome, Samsung Internet, iOS Safari, iOS Chrome):
- sessions opened;
- share that read a code;
- median time to read;
- the top phone models of sessions that never read.

### 5.2 Step 2: camera fixes (about 1 day to build), A/B

Small changes in `barcode_scanner_controller.js` that help any decoder:

- **The main lens on Android:**
  - after the first `getUserMedia` (labels need permission), enumerate the `videoinput` devices and prefer the back camera
    labelled `/camera2? 0, facing back/`;
  - check that its capabilities have `'continuous'` in `focusMode` (a torch and a small `focusDistance.min` confirm the
    main camera), otherwise try the next back camera;
  - reopen with `deviceId: { exact }` when it differs from what `facingMode` gave, and remember the choice in
    `localStorage` (deviceId, with the label as fallback);
  - iOS keeps `facingMode`, because Safari already picks the right virtual camera.
- **More pixels:** ask in landscape numbers, `width: { ideal: 1280 }, height: { ideal: 720 }` plus `resizeMode: 'none'`
  (a native camera format, not a scaled one). Read the real size from `videoWidth`/`videoHeight`, never from
  `getSettings()`, which can report the unrotated size on iOS. 720p already doubles px/module: 1.5× the pixels across,
  and a 16:9 stream held upright sees a narrower strip (table in §2).
- **Keep the speed:** a whole 720p frame costs zbar about 3× today's 640×480. So hand `detect()` a canvas with the centre
  band of the video instead of the `<video>`.
- **Focus:**
  - `focusMode: 'continuous'` plus a centre `pointsOfInterest`, re-applied after each zoom change (zoom clears it);
  - a "kick" when the player taps the viewfinder or after ~2 s without a read: manual at ~0.25 m (clamped to the
    camera's range) → 250 ms → continuous. A mode change restarts Chrome's autofocus; `single-shot` does nothing.
- **Torch** button where `getCapabilities().torch` exists (Chrome Android 59+, Safari about 17.4+).

**Gate:**
- 50/50 by session for about 5 days. Keep it when the read rate is better on Android and not worse on any group.
- Ask Vanja to scan her Ravensburger box with `?scan-debug=1` (done 2026-10-18, §5.7).
- If a group gets worse, the beacon's camera labels and models show which phones; fix and repeat.

### 5.3 Step 3: frame pipeline (2-4 days to build), A/B

- **Resolution:** `width: { ideal: 1920 }, height: { ideal: 1080 }` once decoding is cropped, falling back to what the
  phone gives. At 2× zoom that is ≥ 2 px/module up to about 38 cm, comfortably inside every camera's focus range (table
  in §2).
- **Decode what the player sees:**
  - grab only a centred band at full resolution, about 90 % of the width × 25-40 % of the height (STRICH's advice for 1D
    codes). Use `VideoFrame.copyTo()` of the Y plane, which is 8-bit grey already and exactly what zbar takes, or
    `createImageBitmap(video, sx, sy, sw, sh)`;
  - rows and columns alternate per frame, so a box held sideways still reads (Jan's 2026-10-04 call).
- **Web Worker:**
  - decoding off the main thread, paced by `requestVideoFrameCallback`, one frame in flight (the newest frame wins);
  - zbar called directly (`@undecaf/zbar-wasm`, inlined build bundled through npm so the service worker caches it);
  - nothing fetched from jsdelivr at run time any more, and `@undecaf/barcode-detector-polyfill` goes away;
  - a canvas fallback for browsers without `VideoFrame`/OffscreenCanvas.
- **Zoom:** keep about 2×, derived from `focusDistance.min` where the browser gives it (Apple's WWDC21 approach: zoom so
  a typical code fills the frame at the closest distance the lens can focus), capped at 2.5×. On Chrome it is real sensor
  detail; at 1080p, more than ~2× adds none.
- **Guide** (texts in all 6 locales, handed to Stimulus through data attributes):
  - an EAN-shaped frame in the viewfinder and one line: "Hold the box about 20 cm away";
  - live hints once Step 4 provides px/module and blur estimates: "Move further away", "Move closer".
- **Acceptance:**
  - zbar reads need 4 agreeing frames with `quality ≥ 3` instead of 10 with `quality > 8`, and only if no other code was
    read in the last ~2 s. zbar's wrong reads are rare and change from frame to frame; STRICH accepts an EAN after 2
    identical reads within 350 ms;
  - codes starting with `0`, and EAN-8 (store codes like Innovakids `2…`), keep a higher bar.

**Gate:** as Step 2, plus decode time per frame on the slowest phones in the beacon.

### 5.4 Step 4: our own blur-tolerant decoder (1-2 weeks to build), shadow first

Productionise the prototype from §3 as a second engine next to zbar, in the same worker. It is the Gallo & Manduchi
family (§3.5) with two additions: the bar width change is a fitted parameter, and evidence adds up over frames. Paid SDKs
get their blur tolerance the same way, through model-based or neural decoding.

- **How it works:** averaged scanline bands → locate the code → fit geometry, blur and bar width change → decode all 12
  digits jointly with the parity pattern and the check digit (list Viterbi) → rescore the best candidates with the exact
  blurred model. Output: best code, its log-likelihood margin over the runner-up (normalised by the fit's own residual),
  and the estimated px/module and blur.
- **Why it is safe:** wrong decodes and non-codes have tiny margins. In the stress set, real reads scored 58 or more
  (median 2,627). Every wrong decode and every negative frame scored 47 or less: 750 frames of codes 30 % out of frame,
  random stripes, two codes side by side. Margins add up over frames, so the evidence for a real code grows with every
  frame and a fluke does not.
- **Work left:**
  - typed-array implementation and speed on a real Android;
  - EAN-8;
  - localisation in busy box art and with two codes in view;
  - vertical orientation;
  - calibration on real frames (§7).
- **Fusion with zbar:** a code is accepted when evidence from either engine crosses its threshold, from at least 2 frames,
  and no other code competes. Agreement of both engines is the fast path. A `0`… code or an EAN-8 needs both engines, or
  twice the margin.

**Gates:**
1. **Shadow, 1-2 weeks.** It runs on real sessions and logs what it would have read (code, margin, time to read), but
   never hands anything over. It passes when:
   - it never confidently disagrees with a code another engine accepted;
   - its margins on real frames separate as they did in simulation;
   - we know how many failed sessions it would have saved.
2. **Live for 50 % of sessions:** read rate and time to read.
3. **On Android, own decoder vs Google's detector:** Google's detector goes when ours is at least as good. Then every
   platform runs the same path.

### 5.5 Rules for every step

- **A switch per step:** a server-side setting rendered into the page, so a bad step is undone without a code change.
  `?scanner=…` forces a variant for support cases.
- **A/B by scanner session,** random, recorded in the beacon.
- **Pass:**
  - the read rate is not worse on any platform group and better where intended;
  - roll back if any group drops by more than ~5 points.
- **Volume:** ~170 Android sessions a day split 50/50 gives ~400 per arm in 5 days, enough to see a 10-point change in the
  read rate. A drop like 2026-10-04 shows within hours.
- **Device coverage:** the beacon lists the models of sessions that never read. They become the test list for the next
  step.

### 5.6 Shipped 2026-10-13: the camera fixes in one release

A player wrote from multiscan (2026-10-13): the barcode looked blurry, and a "2.0 zoom" box with plus and minus showed
for a moment and went away. The box was behind the video: the zoom pill had no `z-index` while the `<video>` has 20,
so it showed only until the first frame painted - on every scanner but the global search. Jan's call: fix the camera
side in one go instead of one A/B step at a time (§5.5). What changed in `barcode_scanner_controller.js`:

- **HUD** (`templates/_barcode_scanner_hud.html.twig`, used by all four scanners): one hint line "Hold the barcode about
  20 cm away. Tap the picture to refocus." (hidden once a code reads) and a pill with the light and the zoom, at
  `z-index: 40`. The zoom label is translated, the number in the page's locale.
- **Resolution:** `width: { ideal: 1920 }, height: { ideal: 1080 }, resizeMode: { ideal: 'none' }`. Later
  `applyConstraints` calls re-send the track's own constraints (minus the device), since a call replaces the whole set.
- **Lens on Android:** after the first `facingMode` stream, `enumerateDevices()`; a device labelled
  `camera 0, facing back` / `camera2 0, facing back` other than the one opened is opened instead (the first stream is
  stopped first - several phones cannot hold two). Kept only when its `focusMode` has `continuous`. The choice is
  remembered in `localStorage` `msp-scan-camera` (a device id, or `facing` = keep facingMode); a remembered id that
  fails is forgotten. iOS keeps `facingMode`.
- **Zoom:** 1.5× by default (Jan), clamped to the camera's range; ± changes it by 0.5 and the choice is remembered in
  `msp-scan-zoom`.
- **Focus:** `focusMode: 'continuous'` + `pointsOfInterest` at the centre, re-applied with every zoom change. A kick
  (manual at 0.25 m → 250 ms → continuous) on a tap on the picture, 2.5 s after the start without any code, then every
  6 s while no code is seen.
- **Torch** button where `getCapabilities().torch` is true.
- **Frames:** the browser's detector gets the whole frame (Google asks for 720p-1080p). zbar gets a centred band of
  what is on screen (object-fit: cover in multiscan), 90 % of the width × up to 60 % of the width tall, alternating with
  an upright band where the picture is taller than wide. Corner marks on the overlay show the band. Measured with
  Chrome's fake camera at 1080p: 7-22 ms per frame on an M-series Mac, first read after 0.6-1.0 s.
- **Acceptance:** zbar needs 4 agreeing frames with `quality >= 3` (8 for codes starting with `0` and for EAN-8), the
  browser's detector keeps 10; on both, nothing is accepted while another valid code was seen in the last 2 s, and a
  frame with two different codes still counts for nothing.
- **`?scan-debug=1`** (read from the page's URL on every camera start, never remembered - a tab that once had
  the link must not keep it on other pages, 2026-10-13 fix): a panel under the picture with
  engine and band, the accepted code, codes seen with zbar's quality, frames and decode time, the device model
  (Chromium's client hints), then camera label and how it was picked, every camera's label, video size, zoom, focus
  mode and distance, the last refocus, torch and the user agent. What was read comes first and a "Copy" button puts
  the whole text (+ the page URL) on the clipboard (2026-10-18): on multiscan the pinned action bar covered the end of
  the panel in a Galaxy S24 screenshot. Ask a player for the copied text or a screenshot, not for "it doesn't focus".
- **`?scanner=zbar` / `?scanner=native`** forces a decoder while it is in the URL (same rule; `?scanner=auto` or no
  parameter = the default; a forced native detector where the browser has none falls back to zbar). The debug panel's first line says
  `(forced …)`. Meant for comparing both decoders on one Android phone before the default changes - zbar on Android
  is still blur-limited (§3.1), and the last blind switch cost half of the Android scans (§1).

- **Viewfinder height:** held upright, the phone delivers a 1080×1920 stream, which full width is taller than the
  screen (the global search overflowed on an iPhone, 2026-10-13). The scanner window, its panel and the global search
  cap the video at 50vh with `object-fit: cover`, overlay cropped the same way (`barcode-scanner-viewfinder` mixin in
  `app.scss`); multiscan already had its own cap. zbar decodes only what is on screen.

Not done: the beacon, so nothing measures the change yet - the Tempo count of `/puzzle-by-ean-search/` per platform
(§1) is the check until it exists.

### 5.7 Both readers side by side on Android (2026-10-19)

**Why.** Vanja's test (Galaxy S25, Samsung Internet 30, multiscan, her Christmas Town box `4005555017585`,
2026-10-18) with the camera fixes of §5.6 - main lens, 1080×1920, zoom 1.5, focus at 0.25 m:

| | Google's reader (default) | zbar (`?scanner=zbar`) |
|---|---|---|
| right code accepted after | 0.6 s | 1.2 s |
| right reads | 1018 in 120 s | 247 in 10 s, quality 113 |
| wrong codes seen | `045555017585` (the parity misread) ×6, `4005555017479` ×1 | none |

- The camera fixes cured what Step 0 rolled back for: zbar reads on that Android phone.
- Google's reader still misreads at 1080p. `4005555017479` passes the check digit and is not a parity misread, so the
  lookups' correction (§5.1) cannot catch it - only the 10 agreeing reads kept it out.
- One flagship is not the 53 % of scans made on Android: zbar's blur wall (§3.1) bites on cheaper cameras. Switching
  Android to zbar on her result alone would repeat 2026-10-04.

So, where the browser reads EAN-13 itself, **both readers run on every camera session** instead of choosing one
(`_enginePlan()`): Google's reader on the whole frame, zbar on the centred band, **each in its own loop**. zbar is
downloaded while the camera opens and joins when it arrives - the first frames are never held up by jsdelivr, and if it
cannot be downloaded the session runs on Google's reader alone (`zbarMissing` in the report).

**zbar is a helper with a budget** (`HelperBudget` in `assets/barcode_acceptance.js`). The first version ran both in one
loop, every frame waiting for both. The first production session on a mid-range phone (Galaxy A33, 2026-10-18, an hour
after release) showed what that costs: Google's reader took **418 ms a frame instead of its 83 ms alone**, the scan
8.4 s - both share the phone's main thread and CPU. Now:
- Google's reader keeps its own pace, exactly as before the change;
- zbar starts once Google's reader decoded 5 frames alone - their median is its baseline on this phone;
- after each crop + decode zbar waits three times as long as it took (a quarter of the time at most);
- Google's reader is judged on the average of every 5 frames: clearly slower than its baseline (more than 1.5x and
  50 ms) = zbar waits twice as long right away, up to 32x (practically off); it comes back one step only after 3 good
  windows in a row (at most 1.25x or 30 ms over the baseline). A phone too slow for both scans as before the change,
  with Google's reader alone.
- The milliseconds on top of the ratio (2026-10-19, from 261 production sessions on 72 Android phones): the baseline is
  taken before a box is in view, and Google's reader takes longer on a frame holding a code (Vanja's Galaxy S25: 20-24
  -> 45 ms). With 30 ms to trip and the ratio alone to return, fast phones stepped zbar back to 16-32x and kept it
  there for the whole scan - 2.1 s from Google's first sight of the code to acceptance, against 0.8 s at backoff ≤ 2.

Simulated in Chrome (Google's reader 350 ms slower while zbar ran in the last 300 ms): zbar backed off to 32x and
Google's reader stayed at 41 ms a frame (baseline 40) - before the budget it averaged 204 ms.

**When a code is handed over** - `assets/barcode_acceptance.js`, pinned by `BarcodeAcceptanceScriptTest`:
- **zbar** by its own rule (4 agreeing reads with quality ≥ 3, 8 for codes starting with `0` and EAN-8) while zbar read
  no other code twice in the last 2 s, or with it in one frame - the rule it reads with alone on every iPhone. A code
  only Google's reader saw does not stop it: in the browser run a reader repeating its misread on every frame blocked
  the right code forever. A one-off zbar misread does not either (2026-10-19): on Allison's Anatolian box (a white
  label tight around the bars) zbar read the right code from 0.8 s on, 390 times, but single misreads with quality
  4-9 held it up for 2 s each - accepted after 3.6 s, 4.6 s and 11.6 s in her three tries.
- **Google's reader** by its own rule (10 agreeing reads) while *neither* reader saw another code in the last 2 s - zbar
  contradicting it stops its misread.
- **Both agreeing**: the same code read twice by each reader, each within the last 2 s, is accepted at once - unless both
  saw another code then (two boxes in view). One reader's stray misread does not hold it up. The two fail differently
  (Google's repeats its misreads, zbar's change from frame to frame), so they do not agree on a wrong code.
- Google's reader reports a code starting with `0` as its 12 UPC-A digits, zbar as 13: both are compared, and handed
  over, as 13 digits (`canonicalCode()`), or the two would block each other on every US box.

Measured in Chrome with a fake camera showing a real barcode (zbar real, Google's reader simulated):

| Google's reader | before (alone) | both side by side |
|---|---|---|
| reads the box | 0.66 s | **0.45-0.48 s**, by both (zbar waits for the 5 baseline frames) |
| repeats the misread on every frame | the misread handed over (the lookups correct the parity kind) | the right code after 0.67 s, by zbar; the misread never |
| reads nothing (too blurry for it) | no read | zbar, 0.66 s |
| is slowed down by zbar (a slow phone) | - | zbar steps back until Google's reader keeps its pace |
| zbar cannot be downloaded | - | Google's reader alone, as before |

`?scanner=native` keeps the old behaviour (Google's reader alone), `?scanner=zbar` zbar alone - for support cases and
for a quick rollback test on a player's phone.

**The reports** (`/-/scan-session`) say who decided (`accepted_by`: `native` / `zbar` / `both`) and give each reader's own
numbers: frames, decode time, when it first saw the accepted code and when its rule alone would have accepted
(`first_seen_ms`, `solo_ms`), Google's reader's baseline per frame (`native.baseline_ms`) and how far zbar had to step
back (`zbar.max_backoff`), plus every code seen per reader (`seen`, e.g. `4005555017585 native x3 zbar x2 q113,
0045555017585 native x1 zbar x0`). Every Android session therefore compares both readers on the same frames - no
50/50 split needed. The debug panel shows the same per reader.

**Decision after about two weeks of reports** (TODO.md "Barcode scanner"):
- the share of Android sessions where zbar saw the accepted code, and how much later than Google's reader;
- the sessions only Google's reader read, by phone model - the test list for Step 4;
- how often Google's reader saw a different code than the accepted one (its misread rate in the field).

If zbar sees the code in practically every session that reads, Android drops Google's reader and every platform runs
one path (requirement 3). If not, both stay until Step 4's decoder can replace Google's.

### 5.8 The scanner rests while there is nothing to read (2026-10-19)

Allison (iPhone Pro, multiscan, 2026-10-18): "I can use it for about 2 minutes (20ish puzzles) before I'm worried about
the temperature of my phone". The reports showed why: every iPhone session decoded **every camera frame, 25-29 a
second, for as long as the camera was open** (her session: 3,913 frames in 208 s; another one ran 19.5 minutes), each
costing 15-35 ms of crop and zbar - half to all of a core, nonstop. Since §5.6 the frames are 1080p, so each costs more
than the 640×480 ones before.

Now:
- every frame is decoded only while a reader saw any code in the last second (`ACTIVE_FOR_MS`); otherwise at most 10
  a second (`RESTING_INTERVAL_MS`). In multiscan a box taken within the cooldown, still in view, counts as nothing new;
- the overlay (a full-size canvas) is redrawn only when the guide moved or a code's outline was drawn, not every frame.

Hardening after an independent review (2026-10-19, `54d98f44` + the next commit):
- every loop step runs in try/catch and always schedules the next frame - next to Google's reader, zbar's loop read a
  property of a reader not yet downloaded once the first second passed without a code, and the error ended the loop
  for the session (silently Google's reader alone again);
- after every wait a step checks the session is still the one running (a stop or quick restart replaces its state),
  and drops a result that arrives while multiscan is paused;
- nothing is decoded while the tab is hidden, and a frame is decoded once: the 250 ms fallback (and
  requestAnimationFrame) decode only when the browser's frame counter moved - a stalled camera decoded again and again
  counted one frame as many agreeing reads;
- only reads of the last 3 s count towards an acceptance (`READ_WINDOW_MS`) - a misread now and then over a long
  session could add up before;
- the 250 ms fallback timers are cleared when the frame arrives, the overlay's guide position is read from the layout
  twice a second, not on every frame.

Measured in Chrome with a fake camera: nothing in view 25-29 → 8-10 decodes a second; a box appearing after 4 s read
0.2-0.3 s after it appeared (at most 0.1 s added to the first sight); multiscan with a box held in view re-reads it
every ~2.7 s as before, at 10-15 decodes a second instead of ~30. The reports' `frames` / `duration_ms` show the
effect in the field.

### 5.9 zbar from our own server (2026-10-19)

Since §5.7 every Android session downloads zbar too, and every iPhone depends on it. jsdelivr is a reliable CDN
(Cloudflare + Fastly, a year of cache), so this is not a rescue - what self-hosting buys:
- no extra DNS + TLS connection to a third party on the first scan (~0.1-0.3 s on mobile);
- works where jsdelivr is blocked (some company networks, countries, content blockers); visitors' IPs stay with us.

**The files:** `public/barcode-scanner/zbar-wasm-0.9.15/` - `zbar-wasm.js` + `zbar.wasm` (@undecaf/zbar-wasm 0.9.15,
LGPL-2.1+) and `barcode-detector-polyfill.js` (@undecaf/barcode-detector-polyfill 0.9.21, MIT), each package's
LICENSE next to them. The exact bytes of the npm tarballs (sha512 = the registry's integrity), identical to what
jsdelivr serves; `BarcodeScannerCaddyRuleTest` pins their sha256. zbar finds its `.wasm` next to the script that
loaded it. About 264 KB, 169 KB over the wire (brotli). **A new version is a new directory, never new bytes here.**

**Serving:** `.docker/barcode-scanner/barcode-scanner.caddyfile` (copied by the Dockerfile, like the finish
detector's rule): `public, max-age=31536000, immutable` for existing files, `no-store` for a missing one, `encode zstd
br gzip`, never PHP; `.wasm` gets `application/wasm` from /etc/mime.types. Checked with FrankenPHP of the base image.
**The service worker never touches it** - it intercepts `/build/*`, `/fonts/*`, navigations and images only - so no
`CACHE_VERSION` bump, now or for a new version (a new directory).

**Loading** (`_loadZbar()` / `_zbarFrom()`): our copy first, jsdelivr only when ours does not work, each within 8 s:
- our `.wasm` is fetched first - a source whose `.wasm` does not arrive is skipped before any of its scripts runs;
- a source counts only once zbar's WebAssembly instance started (`zbarWasm.getInstance()`) - a script that loads with
  a `.wasm` that does not would otherwise fail on every frame without falling back;
- **two copies of zbar are never loaded into one page**: they share globals, and the second one's `detect()` never
  answered (tested). Once a source's scripts ran - or were still downloading when the 8 s ran out - no other source is
  tried; zbar is then unavailable for that page view, as when jsdelivr failed before.

**Each script runs once per document** (`assets/zbar_scripts.js`, shared with the QR reader of the judge pages; 2026-12-27, the
apps' error beacon: "zbarWasm is not defined", "barcodeDetectorPolyfill has already been declared"): the document outlives
Turbo visits, and a second scanner took a script still downloading for loaded, so the polyfill ran before zbar. It declares
itself with `const`: after that it can neither be read nor run again. Whoever asks waits for the same download.

The reports carry `zbar_source` (`self` / `cdn`) and `zbar_failures` (the sources that failed before it).

Tested in Chrome (fake camera, our files served by the dev stack): ours works → `self`; our script blocked → `cdn`,
reads; our `.wasm` blocked → `cdn`, reads; both blocked → zbar unavailable (iOS-like: no reader; Android: Google's
reader alone, reads); our scripts ran but the `.wasm` failed afterwards → no second copy, unavailable.

### 5.10 The camera is let go while the page is hidden (2026-10-19)

Jan's iPhone (Safari + the PWA, 2026-10-19 00:46): multiscan showed a black picture with the spinner and never read,
until a reload. The reports: those sessions ran the current code (`zbar_source: self`) and decoded frames, but several
camera sessions of that phone overlapped (the Hub's global search for 58 s, multiscan pages next to each other). An
iPhone gives the camera to one page at a time; a page that loses it - to another tab, the PWA or an app - keeps a muted
track, a black picture until reload. Nothing ever let go of the camera while its page was in the background.

Now (`_visibilityChanged()`, `_restartCamera()`):
- **page hidden** → the camera stops (its session is reported) and is released; shown again → it starts again if it
  was running. A camera still opening when the page is hidden is given back at once;
- **the camera taken away while the page is shown** (the track `ended`) → stopped and started again after 500 ms, at
  most 3 times a minute, so a camera another app keeps taking cannot loop.

**Reopening (same night, 00:58):** in Safari the global search's scanner opened a second time (after a read) showed
the spinner over a blank picture - the camera on, 72 frames decoded in 6.7 s, nothing painted. Neither Chrome nor
Playwright's WebKit reproduces it (the old code paints every reopen there too), so two guards plus evidence:
- every camera start after the first gets a **fresh `<video>`** instead of the reused one (since the page-change fix
  below: on every start, `_freshVideo()`), and
  stopping no longer calls `video.load()`;
- `play()` is asked again once the stream's metadata arrives (iOS may refuse the first one, which comes after the
  camera wait, outside the tap);
- the session report says what the picture did: `video_paused`, `video_ready_state`, `video_connected`,
  `video_shown` (on-screen size), `play_error`, `video_frames_total` - the next failing session shows which it was.

Tested in Chrome: hidden → no live track; shown → a new one, reads; `ended` → restarted, the 4th within a minute is
not. Also less battery: a scanner left open in a background tab no longer runs at all.

**After a page change (2026-10-19, 07:15):** the reports answered it - every scanner opened after a Turbo page change
(add form, global search, multiscan; any page) was playing (`video_paused` false, `video_ready_state` 4, no
`play_error`) with **0 frames painted** (`video_frames_total` 0, often `video_shown` 0x0) until a reload. Turbo builds
the next page in a parsed document of its own and moves its body in, so the `<video>` was not made by the page's
document, and Safari paints no camera stream into such an element. Now **every camera start makes its `<video>` with
`document.createElement`** (`_freshVideo()`: attributes copied, `muted` / `playsInline` / `autoplay` set as properties
too), which also covers the reopening case above.

**One window for the reader (2026-12-25):** where the camera has no place on the page (add form, "Puzzles needing
improvement") the host includes `_barcode_scanner_window.html.twig` and says its id, its Stimulus target and what "Type the
number instead" does. On the web (class `scanner-window`) the hint stands under the picture since 2026-12-30, as in the apps:
at 320 px two German lines covered the lower part of the picture. The light and the zoom stay on the picture, the picture
keeps its size, and the hint's room stays once it is gone. On a screen lower than 400 px, and in every other scanner, it
still lies over the picture. The frame of this window has no lowest height, so that the outline and the hint end with a low
picture too.

**One window on the stream (2026-10-19):** every scanner renders `_barcode_scanner_viewfinder.html.twig` and the
same `.barcode-scanner-viewfinder`: the `<video>` is an 8:5 window (max 42vh) on the stream, `object-fit: cover`. The
scanners had shown different crops of the same camera (the add form and global search up to half the screen,
multiscan a quarter), so the same box held the same way looked - and read - differently from page to page. The zoom
is the player's one remembered choice (`msp-scan-zoom`) everywhere; Safari and the installed PWA keep separate storage,
so each remembers its own.

**The picture only when final (2026-10-19):** an iPhone showed the camera for about a third of a second unscaled - a
narrow portrait strip at 1x in the middle of the window - before the crop and the zoom applied. The video, the read
overlay and the zoom pill stay transparent (opacity: the readers decode meanwhile) with the spinner and the hint until
the zoom is set and three frames in a row came at one size (`_revealWhenSteady()`, class `barcode-scanner-live`),
never longer than 2 s.

### 5.11 The add form after a read (2026-12-19)

Asma's Android app (1.2.0, Samsung S24, 2026-12-18, MSP #711): the "Barcode reader" sheet stayed open and empty, no
camera, and only restarting the app helped. The phone was online (her screenshot's status bar: Wi-Fi with traffic,
music streaming), yet from the evening before until the app's cold start at 05:20 UTC no request of her app's WebView
reached us - only the shell's own path-configuration fetch (OkHttp, 21:24 UTC). No lookup of hers arrived either, and
every app lookup of those days answered 200 quickly (824 of them). So her lookup most likely never got an answer (a
request stuck in the WebView, or her network to us); a restart starts the WebView's network afresh, which would fit
"only a restart helps". That part is inferred, not proven. Reproduced on the emulator: a read stops the
camera and hides the viewfinder (as always), but the add form closed the sheet only **after** the code's lookup
(`puzzle_by_ean_search`) had answered. A failed lookup only logged to the console, so the sheet stayed open and empty
and the read code was lost. A slow lookup showed the same empty sheet until it answered. Closing it with ✕ and scanning
again did start the camera on the emulator; "won't reopen until a restart" was not reproduced.

Now (`time_form_autocomplete_controller.js`, `_searchPuzzleByEan()` / `_lookUpEan()`):
- the sheet closes **with the read**, before the lookup;
- after 250 ms without an answer the line above the form says "Looking up <code> …" (grey, spinner);
- no answer within 15 s (headers and body), an error status or a body that is no lookup answer → "We could not look up
  the barcode <code> (no connection?). Try again, or search by name." with **Try again** (asks again, no camera);
- an answer to an older scan (the scanner opened again meanwhile) is not shown;
- one Bootstrap Modal instance for every opening (`getOrCreateInstance`; a new one each time left the old one's handlers).

Guard: `AddFormScanLookupScriptTest` (jsdom, virtual clock). Only the add-time form has this sheet; the improvement
list's scanner already closed its sheet at the read.

**Seen on the way:** the Android app keeps one WebView per tab and every one of them reports `visible`, so a scanner
left open in a tab the player switched away from kept the camera running (§5.10 releases it only on
`visibilitychange`). Her multiscan sessions after the restart ran 4 to 26 minutes with nothing seen while she was on
other tabs. Fixed in §5.12.

### 5.12 The camera is let go in a hidden tab of the Android app (2026-12-19)

The Android shell hides a tab's container, which its WebView does not notice: no `visibilitychange` on a tab switch,
and when the app comes back every tab turns visible together. The shell already tells the tab it shows
(`msp:shown-again`, `ShownAgain.kt`) but never the one it hides. So the page shown tells the others itself
(`assets/native_tab_front.js`, installed in the apps from `app.js`): on `msp:shown-again` it posts its id on the
BroadcastChannel `msp-tab-front` (every WebView of the app is one browser profile - checked on the emulator), and every
other page hears it is behind (`msp:tab-left`, once). The scanner:

- `msp:tab-left` while scanning or with the camera still opening = stop, remember to resume (as a hidden page);
- `msp:shown-again` = resume, once the WebView is visible (the shell may say it while the app is still coming back);
- the app back in front makes every tab visible: a page behind does not resume on that, only its own "shown again";
- only a scanner the player opened comes back: "tab left" looks at Scan's `active` state, never at the wrapper (the add
  form shows it before the scanner was ever opened); closing on purpose (`barcode-scan:close`) and every start drop a
  pending resume;
- a touch on the page clears "behind" - a "shown again" the shell could not deliver (its tab not ready) never keeps a
  page from scanning; the player's own tap on Scan always gets the camera.

Web only: every public Android build has `shown-again` (since 2026-12-06, before 1.2.0), so no app release is needed.
Known edge: a tab opened for the first time (tabs load lazily, unless the preload got there first) has no page yet
when the shell says "shown again", so nothing is sent for that one switch - the next switch tells. iOS reports hidden tabs as hidden itself and the web has one page per tab: nobody sends the word there. Guard:
`NativeTabFrontScriptTest` (three tabs in jsdom). Walked on the emulator (debug build of main): the add form's scanner live
→ Home tab = camera off → app to the background and back on Home = still off → Add tab = camera live again.

## 6. Open questions for Jan

1. OK to restore Google's detector on Android right away (§5.0), until our own decoder replaces it (§5.4)?
2. Server correction: return the corrected puzzle silently (proposed), or ask "Did you mean …?" first?
3. Own decoder: JavaScript in a worker first (proposed), or straight to Rust/WASM?
4. Real frames for calibration (§7): OK to add an opt-in "send these frames" button in debug mode?

## 7. Testing

- **Synthetic bench:** move the simulator into the repo (`tests/barcode/`, node). It is the decoders' regression test:
  read rate per blur/px cell must not drop, and zero accepted wrong reads on the exposed codes (`4005555…`, `4005556…`,
  `3770039…`) and on the negative frames.
- **Fake camera e2e:** the Selenium + `.y4m` harness from 2026-10-04 checks the pipeline wiring (frames, worker,
  acceptance, stop/start).
- **Real devices:**
  - Phones: Jan's iPhone, a Samsung A-series, a Pixel, and Vanja's phone.
  - Boxes: Ravensburger `4005555`/`4005556`, Blitz `3770039`, a US UPC box (Buffalo Games or Ceaco), Trefl, Clementoni,
    Schmidt, one glossy box, one small or truncated code.
  - Conditions: 10 / 15 / 20 / 30 cm, normal and dim light.
  - Record time to read and the debug overlay.
- **Real-frame corpus:** in debug mode, an opt-in button sends the last ~20 frames of a failed session. That gives us real
  Android blur to calibrate the thresholds on, not only synthetic frames.

## 8. What is deliberately not proposed

- **zxing-wasm:** it reads somewhat more than zbar, but makes exactly the misread we are fighting (§3.2).
- **A paid SDK.** Dynamsoft and Scandit read about 80 % of out-of-focus EAN-13 in Dynamsoft's benchmark (§3.5). Cost
  (2026):

  | SDK | Price | Notes |
  |---|---|---|
  | STRICH | €99/month up to 10k scans; €249/month up to 100k | Licence check reports scan counts |
  | Dynamsoft | from $1,499/year | |
  | Scanbot | from $2,500/year, unlimited scans | Fully offline |
  | Scandit | quote only, annual | Licence tied to the domain |

  Even Scandit was still fixing EAN false positives in 2026, so our misread gate (agreement + server net) would stay
  anyway. Not needed if Step 4 holds up on real frames; it stays the fallback if it does not.
- **zbar upgrade or `zedbar`:** same EAN decoder, same blur wall.
- **Refusing every code that starts with `0`:** that is a quarter of the catalogue.

## 9. Method and numbers

- **Simulator:** renders an EAN-13 into a grey frame with a sub-pixel 1D profile, then applies:
  - Gaussian, disk (defocus) and box (motion) blur;
  - bar width change and per-edge jitter;
  - tilt and perspective;
  - illumination gradient, glare, gamma and unsharp-mask sharpening;
  - sensor noise.
- **Decoders compared on identical frames:**
  - `@undecaf/zbar-wasm` 0.9.15 (what production loads) and 0.11.0, which behaves the same;
  - zxing-cpp through `zxing-wasm` 3.1.4;
  - the model-based prototype.
- **Catalogue numbers:** 21,739 valid EAN-13/UPC-A puzzle codes (dump of 2026-10-04); 83 eight-digit codes in the dev
  database, 59 of them valid EAN-8.
- Scripts, raw results and the code dump are local to Jan's Mac, not in git: `.claude/worktrees/barcode-research/`. Its
  README lists the commands (`grid.mjs`, `mlegrid.mjs`, `stress.mjs`, `misreadcase.mjs`, `inverse_any.mjs`,
  `speed.mjs`), and `mle.mjs` is the decoder prototype. They move into `tests/barcode/` with Step 4.
