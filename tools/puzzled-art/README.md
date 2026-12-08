# Puzzled 2026 personality emblems (`tools/puzzled-art`)

Draws the nine personality emblems of the Puzzled 2026 year in review (one per `PuzzledPersonality` key) as
deterministic SVG, then renders PNG and WebP from them. It uses no AI, no GPU and no network. Generation runs on a
developer machine only, never in CI or in the Docker image (`.dockerignore` excludes `tools/`). The generated files
are committed:

```
public/img/puzzled/emblems/<key>.svg    optimised SVG, viewBox 0 0 1024 1024, transparent background (ids prefixed
                                        pz-<key>-, so several can be inlined into one page)
public/img/puzzled/emblems/<key>.png    1024 x 1024 RGBA (e-mails, Imagick share cards)
public/img/puzzled/emblems/<key>.webp   512 x 512 (cwebp -q 90 -m 6 -alpha_q 100 -sharp_yuv, as the badges)
```

**Seven of the nine keys ship an emblem. `perfectionist` and `marathoner` ship with NO emblem** (`emblems.CUT`): no
drawing of the Polisher passed the round-6 review and none of the Marathoner passed round 5, so nothing is written to
`public/` for them. The page shows a plain accent disc with the name, and the share card shows the piece fallback.
Their drawing code stays in `emblems.py` for previews only (`build.py --only <key> --out <dir>`); `build.py`,
`--check` and `qa.py` cover the seven shipped keys (`emblems.SHIPPED`), and `build.py` refuses to write a cut key
into `public/`.

| key | name (en) | emblem | accent |
|---|---|---|---|
| perfectionist | The Polisher | **ships with no emblem** (preview drawing only: a big jigsaw piece with one short straight highlight; a thick coral "again" arrow beside it, clear of it, that swings round its right side and points back at it (band and a 1.5 x band-wide head ONE closed outline, `loop_arrow`); a yellow sparkle above) | lavender |
| weekender | The Weekend Puzzler | a calendar page: pale weekday cells and ONE tall coral weekend block over all rows carrying a big white jigsaw piece (unoutlined, about a third of the page's width); a sun rising behind the page's top-right corner, its rays plain navy strokes | yellow |
| explorer | The Explorer | a plain round compass, a two-colour needle pointing straight north (coral north, sky south), a star point at north | teal |
| event_regular | The Event Regular | two admission tickets fanned from the left, the front one with a big white jigsaw-piece print filling most of its body, the back one's stub showing (its left notch wholly hidden) | coral |
| no_peeking | The No-Peeker | a puzzle box lid seen straight on: a coral frame whose picture (one big teal hill, no frame line) is covered by a tall lavender blindfold strip carrying a wide closed eye with three thick lashes | sky |
| team_player | The Team Player | two side-by-side cells of `grid3x3` (cells 4 and 5), coral and lavender, one shared seam, each with its other knobs and sockets; tilted 8°, about 75 % of the plate's width | lavender |
| zen | The Zen Puzzler | a teacup with two soft steam curls, one big yellow jigsaw piece (about the cup's height, turned 6°) beside it with a clear gap | teal |
| steady | The Metronome | a coral pyramid metronome on a continuous lavender base, a solid navy rod behind a big sky weight, two small arcs trailing its tip | coral |
| marathoner | The Marathoner | **ships with no emblem** (preview drawing only: a 3 x 3 jigsaw (`grid3x3`) bigger than the plate on every side, stopping a 14 px ring inside the plate's rim (no board edge or corner shows); its middle cell is empty, and that cell's own four-connector piece lies on the board just off the gap, in coral, slightly turned) | sky |

## Build

All commands run from the repository root. The tool uses the badge kit's Python environment (Python 3.14 with
shapely, svgpathtools, numpy, scipy and Pillow, from `tools/badge-art/requirements.txt`). It also needs `rsvg-convert` and
`cwebp` on PATH.

```sh
PY=tools/badge-art/.venv/bin/python               # create it once as in tools/badge-art/README.md "Quick start"
                                                   # (a git worktree has none: use the main checkout's venv)
$PY -B tools/puzzled-art/build.py                  # write public/img/puzzled/emblems (only files that changed)
$PY -B tools/puzzled-art/build.py --check          # exit 1 if any committed output would change; writes nothing
$PY -B tools/puzzled-art/qa.py                     # the QA gate (report + work/qa.json); exit 1 on a failure
$PY -B tools/puzzled-art/build.py --only zen --out tools/puzzled-art/work/preview   # a preview, never public/
$PY -B tools/puzzled-art/contact.py --src tools/puzzled-art/work/preview --dest <dir outside the repo>
```

- **Deterministic:** a second `build.py` run writes nothing, and `--check` compares bytes. Byte equality holds for the
  same rsvg-convert, cwebp and Pillow versions as the badges (`tools/badge-art/toolchain.json`).
- **Review sheet:** `contact.py` writes `index.html` (the SVGs) and `index-webp.html` (the WebPs), plus one page per
  size × background × format (`s<px>-<bg>-<svg|webp>.html`) for tight screenshots. They show all nine at 512, 160
  and 48 px on the three backgrounds the emblems sit on:
  - white;
  - the dark story background `#1b2033` → `#0d1020`;
  - the coral → indigo gradient `#fe696a` → `#4e54c8`.

  The sheet copies the files next to itself, so it works anywhere. Write it outside the repository, e.g. into the
  lab folder.

## Files

| file | what it does |
|---|---|
| `emblems.py` | one drawing function per key, and `EMBLEMS`, the ONE list of keys (enum order) |
| `kit.py` | paths, the house palette and the nine accents, `clip_in`, the plate, optical sizing, the 1024 px composition; imports the badge kit |
| `pieces.py` | loads `geometry.json`, places its pieces (scale, rotate, translate only) and logs each use |
| `geometry.json` | the piece shapes, an INPUT exported from PHP (see "Jigsaw pieces") |
| `build.py` / `qa.py` / `contact.py` | build + `--check`, the QA gate, the review sheet |

## How an emblem is made

1. **Draw.** The badge kit draws the emblem, imported rather than copied: `tools/badge-art/icons/illus.py`
   (`Path`, `Icon`, `fit`, `svg_text`, the house light `rim`) and the helpers of `icons/draw.py` (`light`,
   `round_poly`, ...).
   - The drawing uses a 100-unit box with three layers: face (constant fills), accent (the personality's wash + the
     house light) and outline (navy).
   - `illus.fit` centres the stroked bounding box on (50, 50) with its longer side 80.
   - The tool registers its nine accents and a few extra constant paints in the kit's palette at runtime. Nothing in
     `tools/badge-art` is changed.
   - Every highlight and shade band is clipped INSIDE its fill (`kit.clip_in`; the kit itself only offers
     `clip_out`), so no light crosses an outline.
   - Where shapes overlap, the back shape's outline is clipped away behind the front shape (`clip_out`), so only ONE
     outline shows; shared edges (the pair's seam, a box's inner edges) are drawn once, as one line.
2. **Compose** (`kit.master_svg`). On the 1024 canvas:
   - The **plate** comes first: a round disc of radius 492 px (48 %) in a very pale wash of the personality's
     accent (lighter top-left), with no outline.
   - Then the **icon**, sized optically. The longer side is 55.5 % of the canvas for a square icon and grows with
     the aspect (longer / shorter side) ^ 0.4 for tall or wide ones, capped at 66-72 % (round 3 scaled the art about
     1.2x inside the plate). If a corner of the icon would then come closer than 16 px to the plate's edge, the icon
     is scaled down just enough (measured on the rendered icon). Measured: 67.8-71.2 %.
   - **The one exception, the Marathoner** (`icon.canvas_box`): its board is deliberately bigger than the plate, so
     it is not fitted. It is drawn straight in canvas units (100 units = 1024 px, the plate = circle(50, 50, 48))
     and its board is clipped to a circle 14 px inside the plate's rim, so the rim stays one clean circle. The cell
     size (323 px) and the centred grid are chosen so that this circle cuts only straight runs of the cut lines
     (every knob and socket at least 6 units off it) and leaves no piece smaller than 43 % of a cell; the gap and
     the loose piece stay 16 px inside the plate.
   - Every stroke is rescaled so that the 4.5-unit outline renders at **32 px on every emblem**: one weight across
     the set, whatever the icon's size.
3. **Optimise** with the badge kit's `lib/svgopt.py` (exact path re-encoding, merged defs, per-file id prefix).
4. **Rasterise** with the badge kit's `lib/raster.py`. The PNG (1024) and the WebP (512) are both rendered from the
   optimised SVG.

### Why a plate

The emblems sit on white (the public page), on the dark story background and on the coral → indigo gradient (share
cards). A transparent icon with a navy outline sinks into the dark background, and its pastel washes clash with the
gradient. A soft round plate in the badge family's spirit fixes that. It is like the badges' white plate, tinted with
the personality's accent and without a navy ring. On white it reads as a gentle pastel disc.
- The plate is **baked into** the SVG, PNG and WebP. A consumer cannot remove it.
- If a plate-less variant is ever needed, add it in the build: `master_svg(..., plate=False)`.

## Style rules followed (the badge family, `tools/badge-art/README.md` "Style rules")

- **The icon is CENTRED and square.**
  - The stroked bounding box is centred on the canvas (qa: the opaque-pixel bbox centre is within 2 %; measured 0.0 %).
  - The emblem is square, 1024 × 1024.
  - The icon's farthest opaque point stays at least 16 px inside the plate.
- **One navy, one weight.**
  - The outline is `#2b3445` with round caps and joins, at 32 px on all nine.
  - Interior details are at least 0.55 × the outline (qa checks every stroke of the outline layer).
  - No stroke is wider than the outline.
- **Pastel washes with the house light.**
  - Fills are same-hue washes, lighter at the top-left.
  - The kit's `light()` adds a white rim light inside the outline at the top-left, always clipped inside its fill.
    A jigsaw piece gets instead ONE short straight highlight inside its body along the top edge, ending a stroke
    width before its first connector (`lit_piece`), never bent into a knob.
    The glint dot is off on all nine; a soft deep-tone shade at the bottom-right is used only on the compass bezel.
    There is no gloss.
- **House palette only.** Every chromatic fill is a tint of a house hue: coral (#EC726F / #fe696a), sky (#69b3fe),
  lavender (#4e54c8), teal-aqua (#5fc2cb) or warm sun yellow (#ffc857); `kit.PALETTE` holds the washes. Five hues
  for nine personalities, so accents repeat (perfectionist / team_player lavender, explorer / zen teal,
  event_regular / steady coral, no_peeking / marathoner sky); the subjects differ and no two neighbours in the enum
  order share one. qa checks every colour (no mustard, no burnt orange).
- **One dominant shape plus at most one accent** (piece + arrow, calendar + sun, cup + piece, box + piece ...).
- **Objects only.**
  - No text or letters anywhere (the emblems serve 6 locales; qa rejects `<text>`, fonts, images, scripts and
    external references).
  - **No speed dashes.** The only small marks are the ones a review asked for: the metronome's two arcs trailing
    its rod tip, the tea's two steam curls, the sun's rays and the Polisher's one sparkle on its piece's corner.
  - No faces, no logo, no mascot.
  - The only eye is the No-Peeker's shut eye: a lid line with lashes, the way the badge set's Unboxed eye names
    "without looking at the box".
- **Says what it is at first sight.** Each emblem was checked on the review sheet on all three backgrounds: at
  512 px and 160 px (SVG), and at 96 px and 48 px at 1× (SVG and WebP) and 2×.
- **Pieces big enough.** Each piece is placed large enough that every knob keeps its fill at 48 px, and no socket is
  ever filled navy (qa's outline-spacing check catches a knob neck that closes up).

## Jigsaw pieces: one geometry source

Every jigsaw piece in an emblem comes from **`geometry.json`**, used by the Polisher, the Event Regular (the ticket
print), the Weekend Puzzler (the weekend block), the Team Player, the Zen Puzzler and the Marathoner.
- **Where it comes from.** `geometry.json` is exported by the PHP class `Services\Puzzled\JigsawGeometry`, the
  project's only source of piece shapes. It is generated and guarded by
  `JigsawGeometryExportTest`, and copied here byte for byte as an input.
- **What it holds:** `singlePiece.path` (0..100 viewBox, knobs top and right, sockets bottom and left), `pair` (two
  pieces that fit), `grid2x2` and `grid3x3` (9 cells, seed 7, row-major, plus its cut `lines`, viewBox 0 0 300 300).
  - The Polisher, the ticket print, the weekend block's piece and the Zen piece use `singlePiece`.
  - The Marathoner uses `grid3x3`: its cut `lines` drawn once (24 px, like the Team Player's seam) over one flat
    board fill with the middle cell cut out, the gap's edge being that cell's own outline (`pieces.place`, not
    drawn as a piece) at the outline weight, and that cell (`cells[4]`, the grid's one interior cell: four
    connectors) as the loose piece, at the cells' own scale and the full outline. It lies on the board just off
    its gap; every knob and socket of the board under its edge is wholly under it or clear of its outline. The
    board's only highlight is the loose piece's. (`grid3x3` has no layout with a free side: with the board
    bleeding off three sides, its one interior cell cannot stay inside the plate, so the board bleeds off all
    four.)
  - The Team Player uses `grid3x3` cells 4 and 5 (the middle row's right pair; with cells 3 and 4 the same 5 outer
    connectors, but this pair has more knobs); its outer border is built from the two cells' own commands and its
    seam is drawn once, as the slice of cell 4 between its corners on x = 200 (`pieces.sub`), so it is exactly the
    pieces' own cut line. (`pair`, used up to round 3, has one connector per piece by design: it read as a bar.)
- **How it is placed.** `pieces.piece()` parses the path and only scales, rotates and translates it. `illus.fit()`
  later applies one more uniform scale and translation to the whole icon.
- **Never** the badge kit's `jigsaw_piece()` (the D06 knob template, a different shape: the two are never mixed),
  and never a hand-drawn piece. `qa.py` enforces both:
  - `qa.py` reads `geometry.json` on its own (not through `pieces.py`). Every piece an emblem places must appear in
    its drawing as a path with the source's exact command sequence, whose points are a uniform scale + rotation +
    translation of the source's (least squares, max residual 0.02 units, no mirror);
  - the tool's code must not reference `jigsaw_piece`, `knob_geometry`, `piece_at` or `piece_metrics`.
- **Fallback variant** (`emblems.plain_piece`, `build.py --variant fallback --out <lab dir>`, `qa.py --variant
  fallback --dir <lab dir> --only <keys>`): for any key, ONE big `singlePiece` in the key's accent with the house
  outline and one short highlight on the same plate. It is never built into `public/`.
- **When the geometry changes:** copy the new export over `geometry.json` and run `build.py`, then `qa.py`.

## QA gate (`qa.py`)

- **Per emblem:**
  - the files exist; the PNG is 1024² RGBA and the WebP 512²; the corners are transparent;
  - the SVG is < 30 KB and the WebP < 60 KB;
  - there is no text;
  - the emblem and the icon alone are centred (2 %);
  - the icon's longer side is 66-72 % of the canvas, and the nine are within 5 points of each other;
  - the icon stays inside the plate;
  - outline: one navy, 32 px everywhere, interior lines ≥ 0.55 ×;
  - palette: every colour is navy, a neutral (CIE chroma < 10) or within 20° of a house hue and not darker than
    that hue's floor (yellow L ≥ 72, so no mustard; burnt orange falls between coral and yellow and fails);
  - outline spacing, on the outline layer alone rendered at 1024 (the deliberate navy ink dots left out):
    - **gap:** no channel between two outlines narrower than half the outline (16 px), found by a morphological
      opening with a disk of radius 8 px, larger than 400 px² (smaller hits are corner wedges and line caps);
    - **fused:** no navy run thicker than 1.5 × the outline (two outlines side by side) longer than 24 px. Limit:
      two outlines that overlap by more than half their width (centre lines < 16 px apart) look like one thicker
      line and pass; the visual review catches those;
  - knobs: every outlined geometry.json shape (a piece, the seam, the grid's cut lines) keeps a visible fill in its
    knobs and sockets: its narrowest neck, in px, is wider than the line over it by at least half the outline (so a
    knob never closes up navy, and pieces stay large enough to read at 48 px);
  - a shared seam is its parent piece's own cut line, in the same place (`pair0` on x = 100, `grid3x3` cell 4 on
    x = 200; found through the same similarity as the parent piece);
  - **exemption, the Marathoner only** (`canvas_box`): the icon-alone centring, the 66-72 % size rule, the size
    spread and the in-plate rule do not apply to a board that is clipped to the plate on purpose. Instead nothing
    of it may lie outside the plate, and its gap and loose piece (`icon.inside_plate`) stay 16 px inside the plate
    with their outline;
  - the SVG on disk is exactly what the code makes now.
- **Across the set:** the pieces (and the grid's cut lines) are exact similarity copies of `geometry.json`, and the
  sizes and opaque areas are reported side by side. (Round 1's check that the nine accents are distinct is gone: the
  accents are now house hues and repeat on purpose.)
- **Not part of the gate:** the visual review. A separate reviewer scores every emblem by the image quality gate in docs/features/puzzled-2026.md (clear, on-style,
  geometry, clean, kind).
