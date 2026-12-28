# Error page illustrations (403, 404, 500)

`public/img/errors/*.webp` on white, shown by `templates/bundles/TwigBundle/Exception/` (404 at 280 px, 403 and 500
at 340 px wide). Made 2026-12-18 to replace the 2023 ChatGPT pictures.

| Page | File | Scene |
|---|---|---|
| 403 (and its texts `error.403.*`) | `403-piece-does-not-fit.webp` | a coral piece bouncer in sunglasses, arms crossed, by a velvet rope with a padlock sign; a small surprised blue piece is not let in |
| 404 | `404-missing-piece.webp` | a detective with a magnifying glass looks at the empty spot of a puzzle on an easel, a "?" bubble |
| 500 + every other status (`error.html.twig`) | `500-broken-piece.webp` | a cracked blue piece with a plaster; a coral repair character with a hard hat, wrench and toolbox fixes it |

## How they are made

The house recipe from `docs/design-system/prompts/` (style prefix + `subjects/_generation-tips.md`): **Z-Image Turbo
Q8 GGUF**, 9 steps, cfg 1, euler/simple, ModelSamplingAuraFlow shift 3, text encoder `qwen_3_4b` (type `lumina2`),
1024×1024, on the local ComfyUI (:8000).

1. `generate.py 404,500,403 1,2,3,4` - the style prefix, one subject per page and an anatomy paragraph (flat front-view
   pieces, one knob or socket per side, no text). About 5 min per picture on the M3 Max. Renders go to `out/`.
2. Pick by eye: piece anatomy right (no dumbbells, no double bumps), characters readable at 300 px.
3. `finish.py` - the chosen seeds, cropped (Z-Image likes to add loose pieces above the scene), cleaned, trimmed,
   resized and saved as WebP q84 (15-20 KB).

The first attempt (code-drawn pieces + Klein 4B props) was rejected as too plain; a FLUX.2 Klein 4B pass over
pieces bends their knobs, so whole scenes from Z-Image it is.

In the dark look each has a file without the white ground, `*-dark.webp`: `docs/design-system/dark-drawings/cut.py`.
