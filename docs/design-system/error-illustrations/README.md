# Error page illustrations (403, 404, 500)

`public/img/errors/*.webp` - 560 px squares on white, shown at 280 px by `templates/bundles/TwigBundle/Exception/`.
Made 2026-12-18 to replace the 2023 ChatGPT pictures.

| Page | File | Idea |
|---|---|---|
| 403 (and its texts `error.403.*`) | `403-piece-does-not-fit.webp` | a locked hole; the coral piece has the hole's exact shape but is too big |
| 404 | `404-missing-piece.webp` | a 3×3 puzzle with the centre piece missing, a magnifying glass over the hole |
| 500 + every other status (`error.html.twig`) | `500-broken-piece.webp` | a cracked piece held together by two plasters - "we are fixing it" |

## How they are made (why not one AI picture)

AI models draw jigsaw knobs wrong (dumbbells, knobs on the outer border), and a FLUX.2 Klein 4B edit pass over
correct pieces bent them again. So the pieces come from code and the AI draws only the props:

1. `render.py` - the pieces: the approved Puzzled grid curve (cell 100, neck 38→62, cubic controls 28/72 and ±26),
   brand pastel gradients, navy `#2b3445` outline. Rendered with `rsvg-convert`.
2. `props.py` (uses `gen.py`) - FLUX.2 Klein 4B Q8 text-to-image on local ComfyUI (:8000), MSP style prefix, one object
   on white: magnifier (seed 8), padlock (seed 3), plasters (seed 3).
3. `compose.py` - border-connected flood fill cut-out (no neural matting), only the largest shape kept (the prop's own
   dashes are dropped, ours are drawn in SVG), the magnifier's glass made 27 % opaque so the hole shows through.
4. `build.py` (403, 500) / `build404.py` - composition, trim to a square, 560 px WebP q86 (~11-16 KB).

Scripts expect to sit next to `out/` (prop PNGs) and write to `final/`; run them with the ComfyUI venv Python
(numpy, scipy, Pillow).
