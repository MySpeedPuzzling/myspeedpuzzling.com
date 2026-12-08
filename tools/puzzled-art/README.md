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

| key | name (en) | emblem | accent |
|---|---|---|---|
| perfectionist | The Polisher | a jigsaw piece, a polishing cloth draped over its lower-left half, a white shine | orchid |
| weekender | The Weekend Puzzler | a calendar page whose last two cells of the week are filled in, a sun behind it | butter |
| explorer | The Explorer | a pocket compass, needle to the north-east | teal |
| event_regular | The Event Regular | an admission ticket with a perforated stub, a second ticket behind it | coral |
| no_peeking | The No-Peeker | a closed puzzle box with a shut eye (lid line + lashes) on its front | sky |
| team_player | The Team Player | two fitting pieces, each held up by a hand from below | rose |
| zen | The Zen Puzzler | a teacup with an hourglass lying on its side in front of it | mint |
| steady | The Metronome | a pyramid metronome, rod leaning to the right | apricot |
| marathoner | The Marathoner | a stack of three puzzle boxes with piece prints, one more piece on top | lavender |

## Build

All commands run from the repository root. The tool uses the badge kit's Python environment (Python 3.14 with
shapely, svgpathtools, numpy and Pillow, from `tools/badge-art/requirements.txt`). It also needs `rsvg-convert` and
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
| `kit.py` | paths, the nine accents, the plate, optical sizing, the 1024 px composition; imports the badge kit |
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
2. **Compose** (`kit.master_svg`). On the 1024 canvas:
   - The **plate** comes first: a round disc of radius 466 px (45.5 %) in a very pale wash of the personality's
     accent (lighter top-left), with no outline.
   - Then the **icon**, sized optically. The longer side is 55.5 % of the canvas for a square icon and grows with
     the aspect (longer / shorter side) ^ 0.4 for tall or wide ones, capped at 53-59 %. Measured: 55.7-58.8 %.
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
  - The icon's farthest opaque point stays at least 22 px inside the plate.
- **One navy, one weight.**
  - The outline is `#2b3445` with round caps and joins, at 32 px on all nine.
  - Interior details are at least 0.55 × the outline (qa checks every stroke of the outline layer).
  - No stroke is wider than the outline.
- **Pastel washes with the house light.**
  - Fills are same-hue washes, lighter at the top-left.
  - The kit's `light()` adds a white rim light inside the outline at the top-left, a glint dot, and a soft deep-tone
    shade at the bottom-right. There is no gloss.
- **One accent per personality.** The nine accents are distinct: qa checks the CIE76 distance of every pair
  (≥ 15; the closest pair, orchid / lavender, is 18.3). Small constant paints (coral, sky, butter, white) support
  them, as in the badges.
- **Objects only.**
  - No text or letters anywhere (the emblems serve 6 locales; qa rejects `<text>`, fonts, images, scripts and
    external references).
  - **No speed or motion dashes**, no swing arcs on the metronome, no steam on the tea, no detached marks.
  - No faces, no logo, no mascot.
  - The only eye is the No-Peeker's shut eye: a lid line with lashes, the way the badge set's Unboxed eye names
    "without looking at the box".
  - The hands of the Team Player are plain white shapes with cuffs, in no skin tone.
- **Says what it is at first sight.** Each emblem was checked on the review sheet on all three backgrounds: at
  512 px and 160 px (SVG), and at 48 px at 1× (SVG and WebP) and 2×.

## Jigsaw pieces: one geometry source

Every jigsaw piece in an emblem comes from **`geometry.json`**, used by the Polisher, the Team Player and the
Marathoner.
- **Where it comes from.** `geometry.json` is exported by the PHP class `Services\Puzzled\JigsawGeometry`, the
  project's only source of piece shapes (PLAN §6.1: the approved prototype bezier). It is generated and guarded by
  `JigsawGeometryExportTest`, and copied here byte for byte as an input.
- **What it holds:** `singlePiece.path` (0..100 viewBox, knobs top and right, sockets bottom and left), `pair` (two
  pieces that fit) and `grid2x2`.
  - The Polisher and the Marathoner (the piece on top and the three box prints) use `singlePiece`.
  - The Team Player uses `pair`. Those are the two pieces of a 2 × 1 puzzle: flat outer sides, one knob entering one
    socket, so each piece has exactly one connector by design. It is not a simplification.
- **How it is placed.** `pieces.piece()` parses the path and only scales, rotates and translates it. `illus.fit()`
  later applies one more uniform scale and translation to the whole icon.
- **Never** the badge kit's `jigsaw_piece()` (the D06 knob template, a different shape: the two are never mixed),
  and never a hand-drawn piece. `qa.py` enforces both:
  - `qa.py` reads `geometry.json` on its own (not through `pieces.py`). Every piece an emblem places must appear in
    its drawing as a path with the source's exact command sequence, whose points are a uniform scale + rotation +
    translation of the source's (least squares, max residual 0.02 units, no mirror);
  - the tool's code must not reference `jigsaw_piece`, `knob_geometry`, `piece_at` or `piece_metrics`.
- **When the geometry changes:** copy the new export over `geometry.json` and run `build.py`, then `qa.py`.

## QA gate (`qa.py`)

- **Per emblem:**
  - the files exist; the PNG is 1024² RGBA and the WebP 512²; the corners are transparent;
  - the SVG is < 30 KB and the WebP < 60 KB;
  - there is no text;
  - the emblem and the icon alone are centred (2 %);
  - the icon's longer side is 50-60 % of the canvas, and the nine are within 5 points of each other;
  - the icon stays inside the plate;
  - outline: one navy, 32 px everywhere, interior lines ≥ 0.55 ×;
  - the SVG on disk is exactly what the code makes now.
- **Across the set:** the pieces are exact similarity copies of `geometry.json`, the accents are distinct, and the
  sizes and opaque areas are reported side by side.
- **Not part of the gate:** the visual review. A separate reviewer scores every emblem by PLAN §7 (clear, on-style,
  geometry, clean, kind).
