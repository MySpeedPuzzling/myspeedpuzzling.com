<!-- Source: https://claude.ai/artifact/2C58ALQzqsbMTHv4qmVSMa (published page, 2026-12-11). Converted verbatim from the rendered page; numbers are the production
snapshot of 2026-12-11. Mock UIs from the page appear as loose text lines. Status of each proposal: README.md tracker. -->

> **What the puzzle pictures can do (unused image-pipeline data)** - analysis of 2026-12-11. Original page: https://claude.ai/artifact/2C58ALQzqsbMTHv4qmVSMa. Tracker and decisions: [README](README.md).

# We know what's in 49,500 puzzle pictures. The site reads one corner of it.

The AI models stored 2.4 GB of facts about almost every puzzle picture: what it shows, its characters, artist signatures, the box text, its barcode, its colours and the 30 most similar puzzles. Today that feeds estimates, Insights' image traits and an admin mismatch list. Captions, similar puzzles, box text, barcodes and every embedding sit unread.

**49,556** puzzles analysed (99.6 %)

**~1.9 GB** of it never read by the site

**35,419** finished photos analysed

embed_dinov2_patches677 MB

zeroshot219 MB

embed_siglip2174 MB

embed_siglip2_full166 MB

embed_dinov2157 MB

vision_labels156 MB

traits134 MB

neighbours121 MB

tags93 MB

describe91 MB

colors86 MB

artwork83 MB

piece_scale76 MB

ocr43 MB

crop_trust39 MB

segmentation38 MB

box_text26 MB

barcode17 MB

Size on production, 11 Dec 2026. "Indirect" analyzers (embeddings, segmentation, vision labels) only feed other models, nothing on the site.

## Quick wins: data already there, small builds

Each uses stored data as it is. Most are a query, a template and translations.

### Catalogue autopilot

Turn the mismatches the models found into change proposals for moderators, through the existing proposal flow. Nothing is written directly.

**631** near-identical pictures with the same brand and piece count (likely duplicates) · **52** puzzles without an EAN whose box shows a valid one · **52** whose barcode disagrees with the catalogue · **206** box piece counts that disagree · **6,593** puzzles with a readable artist signature and no artist linked (Jan van Haasteren 277, Trevor Mitchell 143, Thomas Kinkade 110).

Cleaner catalogueEffort S

### Same picture, other editions

On the puzzle page: "This picture also exists as 1000 pieces" or "also by another brand". Players pick the size they want; times compare across editions.

**1,067** pairs of the same picture with a different piece count · **604** across brands (licensed re-releases). From `neighbours`, similarity ≥ 0.97.

Players + SEOEffort S

### Puzzles like this

A strip of the visually closest puzzles on every puzzle page and in the Picker. Top 30 neighbours are stored per puzzle (two models), so it is one lookup.

`neighbours` for **49,442** puzzles. Can filter to ones the player has not solved, or ones for sale in the marketplace.

DiscoveryEffort S

### Alt text and captions

Use the model's one-line alt text on every puzzle image, and the caption as a short description on puzzle pages. Screen readers and image search both gain.

**48,657** alt texts and captions, e.g. "Stitch from Disney wearing sunglasses and eating a large ice cream cone against a striped background."

Accessibility + SEOEffort S

### Box facts on the puzzle page

Show what the box says: recommended age, finished size in cm, the series. Useful to buyers and for frames.

Age on **2,039** boxes, size in cm on **1,623**, series on **179**, special mentions (glow in the dark, Wasgij, multi-pack).

Small but usefulEffort S

### Seasonal picks

"Christmas puzzles you have not solved" on Home and in the Picker right now; Halloween, Easter and summer at their time.

Holiday and season tags on every analysed puzzle; **5,814** in seasons/holidays. Marketplace can surface Christmas listings in December.

EngagementEffort S-M

## Big bets: new ways to find, choose and trust puzzles

These change how people use the site. They need design work, and some need tags a moderator can correct first.

### Browse by theme, subject and character

Filters in search and the Picker ("cats, 1000 pieces", "lighthouses", "Harry Potter") and theme landing pages in 6 locales.

Top themes: countryside/village 23,370 · animals 11,153 · city 10,949 · fantasy 9,062 · licensed 5,165. Characters on **5,679** puzzles: Disney 650, Harry Potter 281, Star Wars 190, Stitch 104. Places on 8,077.

SEO + discoveryEffort M-L

### Your puzzle taste

Insights learns what each player solves and enjoys: themes, styles, colours. "You solve animals 18 % faster than landscapes", "Your colours this year". The Picker can then suggest by taste, not only by difficulty.

Tags + colours exist for every puzzle the player solved; Puzzled 2026 already reads colours. Joins with results like the image traits now do.

MembersEffort M

### Photo-verified results

Match a result's finished photo to the puzzle's own picture. When it matches, the result can carry a quiet "photo matches the puzzle" mark and time verification can trust it more.

**35,419** finished photos analysed, **33,540** registered onto the puzzle picture (95 %). The remaining 1,879 are worth a moderator look (wrong puzzle or not assembled).

TrustEffort M

### Find a puzzle by its picture

In the apps: photograph a box without a barcode, or someone else's finished puzzle, and the app finds it. The barcode scanner's missing half.

Embeddings exist for every puzzle. Needs a server-side image model or the on-device Apple feature print (stored as `vision_labels.featurePrint`) to match.

WowEffort L

### Search by meaning

"Lighthouse at night", "cats in a library": text search over captions and subjects, later over the SigLIP embeddings with pgvector.

Captions and subjects for 48,657 puzzles work with plain Postgres full-text search first; embeddings later.

DiscoveryEffort M

### Organiser round builder

Pick competition puzzles with similar picture difficulty and no lookalikes the field has already solved. Works for brand-new puzzles that have no results yet.

Picture traits, picture-only estimates and neighbours combined. Ties into the competition toolkit.

OrganisersEffort M

## Later: worth keeping in mind

### Kids and family corner

Low piece counts, cartoon style, age from the box: a page for parents and a filter.

Age on 2,039 boxes; style and audience tags on all.

FamiliesEffort M

### Seek-and-find and collage lists

Players who love Where's-Wally-style or collage puzzles get their own list and filter.

450 seek-and-find, 5,786 collage grids detected.

Niche fansEffort S

### Brand art reports

Aggregates per brand: which themes they publish, which themes are solved fastest. For the B2B brand report idea.

Theme tags × results; aggregates only, never player rows.

B2BEffort M

### Guess the puzzle

A daily mini game: a zoomed crop of a popular puzzle, guess which it is.

Artwork crops + popularity; light build, fun on Home.

FunEffort S-M

### Wishlist look-alikes

When a wished-for puzzle is not for sale, show listings of puzzles that look like it.

Neighbours × marketplace listings.

MarketplaceEffort S

## What we have, and what reads it today

One row per analyzer. "Read by" names the place in the app; an empty cell means nothing in PHP reads it.

| Analyzer | What it holds | Read by today | Status |
|----|----|----|----|
| `describe` | Caption, alt text, themes, subjects, characters, place, artist signature, style, mood, season, holiday, collage, seek-and-find | Only indirectly, through tags | Unused |
| `neighbours` | 30 most similar puzzles per puzzle, two models |  | Unused |
| `ocr / barcode` | Every line of box text with position; barcodes and QR codes | Only indirectly, through box_text | Unused |
| `embeddings (4)` | SigLIP 2 and DINOv2 vectors, crop and full picture, patch grid | Estimate model, zero-shot, neighbours (Python) | Unused |
| `zeroshot` | Percentile score for every taxonomy key | Only indirectly, through tags | Unused |
| `vision_labels / segmentation` | Apple labels, faces, saliency, aesthetics, feature print; segmented classes | Estimate model (Python), tags | Unused |
| `tags` | Assigned tags, candidates, 10 skill scores, entities | Insights image traits (6 keys), Puzzled recap (not shown yet) | Partly |
| `box_text` | Pieces, EANs, product codes, brand, age, size, series, specials | Admin box-text mismatch list (pieces, EANs, codes, brand) | Partly |
| `colors` | Palette, colour families, lightness and colourfulness stats | Puzzled 2026 colour slide (flag still off) | Partly |
| `traits / piece_scale` | Detail, flat areas, gradients, lookalike pieces | Prediction spread model | Partly |
| `artwork / crop_trust` | Picture kind, crop box, trust, "not the picture" | Estimates, "image needs improvement" page, crop proposals | Used |
| `finished photos` | Photo matched onto the puzzle picture, pieces, seams, glare, vectors | Estimate model only (Python) | Unused |

## Care points before anything goes public

### Tags are model guesses

A 9B model wrote them. Noise exists ("licensed_entertainment" shows up as a character 99 times; "J. H. H." as an artist). Public use needs thresholds and the moderator correction UI that `tags.md` lists as later.

### Secret puzzles

Puzzles with `hide_until` or `hide_image_until` must stay out of every similar-puzzles strip, theme page and search until revealed.

### Proposals, never writes

Catalogue fixes go through change proposals (the existing flow), as with every catalogue correction so far.

### Licensed names

Character and franchise pages describe what is on the picture; no logos, no implied partnership.

## Recommended order

1.  **Catalogue autopilot as change proposals** (duplicates, missing and wrong EANs, piece counts, artists). Moderators already review proposals, nothing new for players to learn, and every later feature gets cleaner data.
2.  **"Same picture, other editions" + "Puzzles like this" on the puzzle page.** Neighbours are computed already; it is the first thing every player sees from the picture data.
3.  **Alt text from the captions** on puzzle images: accessibility and image search for 48,657 pictures, a one-day job.
4.  **Tag corrections for moderators** (the missing piece from `tags.md`), then **theme filters + theme pages**. Corrections first, because public pages make wrong tags visible.
5.  **Photo-verified results** from the finished-photo matches, paired with time verification.
6.  **Find a puzzle by its picture** in the apps, once the earlier steps have proven the similarity data in public.

Measured read-only on production on 11 Dec 2026 (tables `puzzle_image_analysis`, `finished_photo_analysis`, `puzzle`, `puzzle_artist`). Usage mapped from the code on `main`. Counts move as the pipeline runs; describe is at 98.1 %.
