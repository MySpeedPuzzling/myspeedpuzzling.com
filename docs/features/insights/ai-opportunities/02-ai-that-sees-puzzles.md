<!-- Source: https://claude.ai/artifact/VPDMux4KhLCLtndAg2q5aq (published page, 2026-12-11). Converted verbatim from the rendered page; numbers are the production
snapshot of 2026-12-11. Mock UIs from the page appear as loose text lines. Status of each proposal: README.md tracker. -->

> **AI that sees puzzles (vision features, models, architecture)** - analysis of 2026-12-11. Original page: https://claude.ai/artifact/VPDMux4KhLCLtndAg2q5aq. Tracker and decisions: [README](README.md).

# Nobody else knows both what's on a puzzle and how long it takes to solve.

Retailers have pictures, tracker apps have times. MySpeedPuzzling now has both: AI descriptions, colours and look-alikes for 49,500 puzzles, joined to 520,000 real solve times. That combination is what makes the ideas below possible, and hard to copy.

The closest competitor found, the iOS app Puzzlr, already does box OCR, batch scanning, timelapses and finish-time prediction, with no sign of understanding the pictures. Camera and search by picture are where we can be clearly ahead.

**323** barcode scans that found nothing in 4 days (log since 7 Dec)

**~2,000** puzzles added by players each month; 37 % have no EAN

**79,940** finished-puzzle photos on results

**122,574** puzzles in collections; the top 10 % of collectors own 121+

## Six flagship ideas

Each mock uses real numbers and colours from production. Pills say what it needs: data ready uses what is stored, new model needs another model or live inference, new capture needs new photos or video from players.

1 · Discover

### Search that understands pictures

Type what you want to see, in any of the 6 languages: "cats in a library at night", "lighthouse in a storm". Narrow by colour chips, by subject, or start from a puzzle and say "this, but 500 pieces" (Google Lens' multisearch idea). Long-press a puzzle to get tappable words for what is in it, the way Pinterest does.

- Subjects are already counted: dog on 4,526 puzzles, cat 3,751, horse 1,826, castle 1,540, Disney characters on 650.
- Colour: an OKLab palette for every puzzle, so "mostly blue and gold" or "pastel" is a distance query.
- One player was already promised image search (TODO, F112).

tags, captions, palettes readypgvector + query text encoderEffort M

cozy cats in a library at night

catbooknightnavygold1000 pcnot solved yet

Cat library

Night reading

Cozy study

Window cat

Bookshop

Old books

Purple dusk

Harbour cat

Mock. Colours are palettes of real catalogue puzzles.

2 · Camera

### The camera knows every puzzle

Point the phone at a box with no barcode, a whole shelf of boxes, a box in a shop, or someone's finished puzzle, and the app says what it is. In a shop it shows "you own it", "on your wishlist", "you solved it in 1:12" or "for sale on MSP" (Amazon Lens Live and Vivino style).

- On iOS we can skip shipping a model: the pipeline already stores Apple Vision feature prints; the phone computes the same print and compares.
- Shelf scan: spines carry text, so spine OCR plus brand and title search, with a confidence and a "check these" step (as book shelf scanners do).
- The puzzle-part search the pipeline was designed for (DINOv2 patch grid) finds a puzzle from a photo of a section.

embeddings + feature prints readymatching in app or servercamera bridgeEffort M-L

Ravensburger · 1000

**Venice at dusk**  
Ravensburger · 1000 pieces

In your collection✓

Your time1:12:40

For sale on MSP3 listings

3 · Catalogue

### Add a puzzle from one photo

The box photo is already required and uploaded before the form is saved. Read it at once: name, brand, pieces, EAN, product code, artist and age straight from the box, each field marked as suggested, filled only when confident (eBay's "magical listing" rule). If the picture looks like a puzzle we already have, say so before a duplicate is created.

- ~2,000 additions a month, 3,700+ in October and November; every one is typed by hand today.
- The same step turns a listing photo into a marketplace listing (Mercari: 1 in 3 first-time sellers use it).

OCR + box-text rules existlive OCR/VLM per uploadEffort M

NameWinter Village from box

BrandJumbo from box

Pieces1000 "1000 Teile"

EAN8710126190647 barcode

ArtistJan van Haasteren signature

This picture looks like **Winter Village, 500 pieces** already in the catalogue. Same puzzle in another size?

4 · Personal

### A match score for you

Vivino's "Match for You" for puzzles: how well a puzzle fits your taste, and how long it will take you, on every puzzle page and in the Picker. Then the personal picture of it: your "puzzle universe", a map of the whole catalogue with your solves lit up and the regions you have never touched (Spotify's musical map idea).

- Taste comes from the embeddings and tags of what you solve, wish for and collect; time from the personal estimates already live.
- "Train your weak spot": Insights now shows image traits as strengths and weak spots, so suggest puzzles with that trait at your level.

data readyEffort M

87%

**Good match for you**

You love villages and winter scenes. About 58 min for you.

Village scenes31

Winter22

Large sky areas6

Bars: your solves with that trait. Red = a weak spot worth training.

5 · The solve

### The solve, measured

Speed puzzlers film themselves. Align a frame every few seconds to the box picture (the same registration that already works on 95 % of finished photos) and draw the progress curve: % placed over time, pieces per minute, when the border was done. Compare your curve with your best, or with the winner of an online round.

- Finished photos that match the puzzle can carry a quiet "photo matches the puzzle" mark and support time verification.
- Holes in a registered finished photo mean missing pieces: a "complete, photo-checked" mark for marketplace listings.
- Online competitions already collect finish photos; reviewers' verdicts are labels for a completeness model.

registration workssolve video or timed photosEffort M-L

this solve 41:20 · your best 44:05 · border done at 6:10

6 · Explore

### Puzzles of the world, and the art behind them

A world map of puzzles by the place they show: tap Paris, see its 509 puzzles; a line like "you puzzled your way through N countries" in the year recap. Fine-art puzzles linked to the real painting on Wikidata, its artist and its museum: 926,000 paintings listed there, 287,000 with an image to match against. Badges for themes, as iNaturalist's Seek does for species.

- Places already named: Paris 509, London 366, New York 268, Amsterdam 124, Venice 114, Prague 39, and Hogwarts 96 (a fictional place: it needs a map of its own).
- Fine art: Thomas Kinkade, Van Gogh, Klimt, Hokusai, Monet, Mucha signatures found.

places + signatures readygeocoding + Wikidata match (Mac batch)Effort M

Paris 509

London 366

New York 268

Amsterdam 124

Venice 114

San Francisco 114

Prague 39

## What others do with images and AI

Patterns from products people already know, and the puzzle version of each.

| Who | What it does | Our version |
|----|----|----|
| **Pinterest visual search** | Long-press any pin; a vision-language model gives tappable words for style, colour and subject; a bar narrows by colour | Long-press a puzzle for chips of its themes, places and palette; tap to search |
| **Google Lens multisearch** | Photo plus words: "this, but blue" | "This puzzle, but winter / 500 pieces / not Ravensburger" |
| **Amazon Lens Live** | On-device detector finds products in the live camera, server matches them, swipeable results | Shop-shelf mode: owned, wishlisted, your time, for sale on MSP |
| **Vivino** | Label photo matched to the catalogue; result card with rating, price and a personal "Match for You" | Puzzle card after a scan with your predicted time and a taste match |
| **Seek by iNaturalist** | Live on-device recognition, badges per species group, monthly challenges | Theme badges (10 lighthouses, every continent), monthly theme challenges |
| **Google Arts & Culture Art Palette** | Pick five colours or upload a photo, get artworks with the same palette | Colour search; "match my wall" from a room photo to puzzles worth framing |
| **Immich / Google Photos** | CLIP-style embeddings for search in plain words; Ask Photos plans the search with an LLM | Search in plain words in 6 languages, combined with existing filters |
| **TCGplayer, shelf-scanner apps** | Many cards or book spines in one frame, with confidence and a review step | Shelf scan into the collection; the player confirms uncertain matches |
| **Brickit** | Photo of a brick pile; counts and suggests builds; highlights where a brick is | Piece finder for casual puzzlers (never in timed solves) |
| **eBay, Mercari, Depop** | Listing drafted from photos; fields filled only when confident; the seller confirms | Sell from one photo: identify, pre-fill, price from MSP's own sales |
| **Spotify Wrapped, Every Noise at Once** | Personal recap with games; a 2D map of the whole catalogue | Puzzled image slides; your puzzle universe map |
| **Framed, Artle** | One image a day, more revealed after each miss | Daily "Guess the puzzle" from a zoomed crop, box text blanked |
| **Heuritech, Dragonfly AI** | Visual trend forecasting; predicted attention for packaging | Aggregate theme and palette trends for brands; pre-release difficulty from artwork |

## Models that would unlock more

What the pipeline runs today, and what to add. Licences matter: several popular models forbid commercial use.

| Model or tool | Unlocks | Runs on | Licence |
|----|----|----|----|
| **pgvector 0.8 (HNSW, halfvec)** | Live similar-puzzle and text search inside Postgres, filtered by brand and pieces | Server | PostgreSQL licence |
| **SigLIP 2 text tower (have)** | Text-to-picture search: en/de/es/fr strong; cs and ja weaker (translate those queries first) | Server, CPU | Apache-2.0 |
| **bge-m3 / multilingual-e5 / Qwen3-Embedding-0.6B** | Caption search in all 6 languages, hybrid with full text | Server, CPU | MIT / MIT / Apache-2.0 |
| **Apple Vision feature print (have)** | Identify a box on iPhone with no model shipped | iPhone | Built into iOS |
| **SigLIP2-B via ExecuTorch / LiteRT** | Offline recognition on both platforms (~13 MB index) | Phone | Apache-2.0 |
| **SAM 3** | Masks for any word ("cat", "balloon"): counting, precise crops, shelf boxes | Mac (MLX port) | Custom, commercial allowed |
| **Florence-2** | Cheap detection and OCR-style captions | Mac or server | MIT |
| **DINOv3** | Finer patch features: piece finder, part-of-picture search | Mac | Commercial allowed |
| **LightGlue + ALIKED** | Confirm where a piece or a frame sits on the box picture | Mac or server | Apache-2.0 / BSD-3 |
| **MediaPipe Hand Landmarker** | Hide hands in solve videos, measure idle time | Phone or browser | Apache-2.0 |
| **Qwen3.5 27B / 35B-A3B, Gemma 4** | Richer, more accurate descriptions; video understanding | Mac (64 GB) | Apache-2.0 |
| **Wikidata + Wikimedia Commons** | Link fine-art puzzles to paintings; coordinates for places | Mac batch | CC0 data |
| **Real-ESRGAN / AuraSR-v2** | Zoom on low-resolution pictures (6,015 flagged), labelled, never analysed | Mac | BSD-3 / Apache-2.0 |
| **A small hosted LLM (e.g. Claude Haiku)** | Turn "1000 piece cats not Ravensburger under an hour" into filters; SEO texts in 6 languages | API | Commercial |

Blocked for us (non-commercial or research-only): jina-clip-v2, jina-embeddings-v4, nllb-clip-siglip, MobileCLIP2, the original SuperPoint weights, MASt3R, SUPIR, RMBG-2.0, StreetCLIP. Copyleft: YOLO-World, YOLOE, VectorChord. Licences and dates come from the research and are worth re-checking before use.

## How it would run: three layers

Heavy work stays on the Macs for free; the server answers live queries; the phone does what must be instant or offline.

### Mac batch (today)

Describe, embed, tag, match paintings and places, find duplicates, build the taste map. Nightly, free, results pushed through the internal API.

Add: Wikidata painting match, geocoding, SAM 3 masks, a stronger describe model (Qwen3.5 27B fits the 64 GB Mac).

### Server, live

pgvector in Postgres (50k × 1152 as halfvec ≈ 115 MB) with hybrid search: full text + vectors merged by rank. A small container embeds the query text (about 0.5-2 GB RAM). Czech and Japanese queries translated first.

Add: pgvector extension, query encoder container, a small LLM call to turn sentences into filters.

### On the phone

iOS: Apple Vision feature print against the stored prints, no model to ship. Both platforms later: a small image model with a ~13 MB index of the catalogue for offline recognition.

Add: camera bridge component in both shells (the web hook exists, the shells don't implement it).

## All 38 ideas

Filter by area. Each says what it needs and how big it is.

Areas: Discover, Explore, Camera, Catalogue, Personal, Solve, Community, Marketplace, Organisers & brands.

38 ideas

Discover

### Search in plain words

"Lighthouse in a storm" in any of 6 languages, merged with full-text results.

new modelEffort M

Discover

### Colour search

Colour chips, a vivid-to-muted slider, "mostly blue and gold" from the OKLab palettes.

data readyEffort S-M

Discover

### Browse by subject

Dogs (4,526), cats (3,751), horses, castles, maps: subject chips in search and the Picker.

data readyEffort S-M

Discover

### This, but…

Start from a puzzle, change one thing: season, size, brand, difficulty.

new modelEffort M

Discover

### Tappable words

Long-press a puzzle for chips of what is in it; each chip is a search.

data readyEffort S

Discover

### Puzzles like this

Visually closest puzzles on every puzzle page, filtered to unsolved or for sale.

data readyEffort S

Discover

### Other editions

Same picture in another size (1,067 pairs) or by another brand (604).

data readyEffort S

Discover

### Match my wall

Photo of a room, get puzzles whose palette fits it, for framing.

new modelEffort M

Explore

### World map of puzzles

Every named place on a map; Paris 509, London 366, New York 268.

new modelEffort M

Explore

### Fine art, linked

Reproductions matched to Wikidata paintings: artist, year, museum.

new modelEffort M

Explore

### Theme pages in 6 languages

"Harry Potter puzzles", "Cat puzzles" landing pages with real difficulty data.

data readyEffort M

Camera

### Box without a barcode

Identify by picture when the EAN scan misses (80 misses a day).

new modelEffort M

Camera

### Shelf scan

Many boxes or spines in one photo into the collection, with a check step.

new captureEffort L

Camera

### Shop mode

Owned, wishlisted, your time and MSP listings over a shop shelf.

new modelEffort M

Camera

### Which puzzle is this?

Photo of an assembled puzzle or part of it finds the puzzle.

new modelEffort M-L

Camera

### Stray piece

Found a piece under the sofa: which of your puzzles, and where it goes. Casual only.

new captureEffort L

Catalogue

### Add from one photo

Name, brand, pieces, EAN, artist pre-filled from the box photo.

new modelEffort M

Catalogue

### Duplicate warning by picture

Before a puzzle is created, show look-alikes already in the catalogue.

new modelEffort M

Catalogue

### Catalogue autopilot

Duplicates, missing and wrong EANs, piece counts, artists as change proposals.

data readyEffort S

Catalogue

### Cleaner pictures

Auto-crop and straighten uploads at once; labelled zoom for low-resolution ones.

new modelEffort S-M

Personal

### Match score

Taste match and your predicted time on every puzzle.

data readyEffort M

Personal

### Your puzzle universe

Map of the catalogue with your solves lit up and unexplored regions.

data readyEffort M

Personal

### Train your weak spot

Puzzles with your weakest image trait at your level.

data readyEffort S-M

Personal

### Theme badges

10 lighthouses, every continent, 50 cats: badges from tags.

data readyEffort S

Personal

### Smart shelves

Collections that sort themselves by theme, colour or place.

data readyEffort S

Personal

### Puzzled image slides

Your colours, themes and places of the year; puzzle age from release years.

data readyEffort S

Solve

### Progress curve

% placed over time from a solve video or timed photos; compare runs.

new captureEffort M-L

Solve

### Photo-verified results

A quiet mark when the finished photo matches the puzzle; helps time verification.

data readyEffort M

Solve

### Missing-piece check

Holes in the registered photo flag missing pieces.

data readyEffort M

Solve

### Online completeness model

Train on reviewer verdicts to support online round review.

new captureEffort M

Community

### Guess the puzzle

Daily zoomed crop, revealed step by step; archive and streaks.

data readyEffort S-M

Community

### Monthly theme challenge

"Solve a lighthouse this month" with a shared count.

data readyEffort S

Marketplace

### Sell from one photo

Identify, pre-fill, suggest a price from MSP sales; seller confirms.

new modelEffort M

Marketplace

### Complete, photo-checked

Listings with a finished photo that shows no holes get a mark.

data readyEffort M

Marketplace

### Wishlist look-alikes

When a wished puzzle is not for sale, listings that look like it.

data readyEffort S

Organisers & brands

### Round builder

Fair puzzles by picture difficulty, no look-alikes the field has solved.

data readyEffort M

Organisers & brands

### Trend reports

Aggregate theme and palette trends from solves and wishlists, for brands.

data readyEffort M

Organisers & brands

### Pre-release difficulty

Brands upload artwork under NDA, get predicted difficulty (B2B).

data readyEffort M

## Roadmap in three waves

### Wave 1: use what we have

1.  Catalogue fixes as change proposals (duplicates, EANs, artists)
2.  Puzzles like this + other editions on the puzzle page
3.  Moderator UI for tag corrections (unblocks every public tag use)
4.  Colour and subject filters in search and the Picker
5.  Alt text, Puzzled image slides, theme badges

### Wave 2: live search

1.  pgvector + query encoder: search in plain words, 6 languages
2.  "This, but…" from any puzzle
3.  Match score + puzzle universe
4.  Add a puzzle from one photo, duplicate warning
5.  World map + fine art linked to Wikidata

### Wave 3: the camera and the solve

1.  Camera bridge; identify a box without a barcode (iOS first)
2.  Shelf scan into the collection, shop mode
3.  Photo-verified results, complete-puzzle listings
4.  Progress curves from solve videos
5.  Pre-release difficulty for brands (B2B)

## Care points

### Tags are guesses until moderated

Public filters, pages and badges show wrong tags to everyone. The moderator correction UI comes first; keep a tag only when two models agree.

### No face recognition

Grouping photos by person is biometric data under GDPR. Detect faces only to offer blurring, never to identify.

### Speed puzzling stays fair

A piece finder or live hints never run during timed solves or competitions; label it as a casual tool.

### Honest pictures

Upscaled pictures invent detail. Show them only as a labelled zoom and keep them out of every analysis.

### Secret puzzles

Anything that lists other puzzles (look-alikes, maps, search) skips puzzles with hide_until or hide_image_until until revealed.

### Player photos and video

Finished photos are never shown to others; private players' photos stay private. Sending solve videos to a cloud model needs consent; the Macs cost nothing.

### Proposals, never writes

Catalogue fixes from AI go through change proposals and moderator review, as all catalogue fixes do.

### Licences

Check each model's licence before use; several popular ones are research-only.

Sources: production read-only queries on 11 Dec 2026; code on `main`; web research on other products and models (Pinterest, Google, Amazon, Vivino, iNaturalist, eBay, Mercari, Immich, pgvector, Meta, Google, Apple, Qwen documentation). Earlier page on the stored data: [What the puzzle pictures can do](https://claude.ai/artifact/2C58ALQzqsbMTHv4qmVSMa).
