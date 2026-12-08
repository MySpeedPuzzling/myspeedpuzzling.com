# Noto Sans JP (subset) - Puzzled 2026 share cards

Rubik has no CJK glyphs, so the server-drawn Puzzled cards (`src/Services/Puzzled/PuzzledCardRenderer.php`, fonts in `PuzzledCardFonts.php`) draw Japanese text and any
name with kana or kanji in these two static subsets. Licence: SIL Open Font License 1.1 (`OFL.txt`, copied unchanged
from the source). Used only by PHP (Imagick) - not part of the web build.

| File | Weight | Characters | Size |
|---|---|---|---|
| `NotoSansJP-Bold.ttf` | 700 | Basic Latin, Latin-1, general punctuation, CJK symbols and punctuation, hiragana, katakana (+ phonetic extensions), half/full-width forms, circled numbers, the 2,136 Jōyō kanji + 863 Jinmeiyō kanji (3,004 code points: names) | 1.10 MB |
| `NotoSansJP-Regular.ttf` | 400 | the same, kanji: Jōyō only (2,140 code points: the card's labels) | 0.81 MB |

## Source

- Font: `ofl/notosansjp/NotoSansJP[wght].ttf` of https://github.com/google/fonts (commit
  `295d98a7a0c17c68f1341eaeea354e7960ea70d3`, 2022-11-03), name table "Version 2.004-H2", upstream
  https://github.com/notofonts/noto-cjk. SHA-256 of the downloaded file:
  `c2f3b4d463500a2ddcd3849cded1fceeb9fd6d1c32e6cbecd568453ba50fc68f`.
  Download: `https://github.com/google/fonts/raw/main/ofl/notosansjp/NotoSansJP%5Bwght%5D.ttf` (+ `OFL.txt` next to it).
- Kanji lists: Unicode 18.0.0 Unihan database, `Unihan_OtherMappings.txt` fields `kJoyoKanji` and `kJinmeiyoKanji`
  (https://www.unicode.org/Public/UCD/latest/ucd/Unihan.zip, dated 2026-07-31).

## Build (fonttools 4.x, run outside the repo)

The google/fonts file is a variable font whose default instance is Thin; ImageMagick cannot pick an axis value, so a
static instance is cut first, then subset.

```bash
grep -E "^U\+[0-9A-F]+\s+(kJoyoKanji|kJinmeiyoKanji)" Unihan_OtherMappings.txt | awk '{print $1}' | sort -u > kanji.txt
grep -E "^U\+[0-9A-F]+\s+kJoyoKanji" Unihan_OtherMappings.txt | awk '{print $1}' | sort -u > joyo.txt
BASE="U+0020-007E,U+00A0-00FF,U+0131,U+0152-0153,U+2000-206F,U+20AC,U+2122,U+2190-2193,U+2212,U+2460-2473,U+25CB,U+25CF,U+3000-303F,U+3040-309F,U+30A0-30FF,U+31F0-31FF,U+FF01-FF60,U+FF61-FF9F,U+FFE0-FFEE"
{ echo "$BASE"; paste -sd, kanji.txt; } | paste -sd, - > unicodes.txt
{ echo "$BASE"; paste -sd, joyo.txt; } | paste -sd, - > unicodes-joyo.txt

fonttools varLib.instancer -q -o NotoSansJP-Bold-full.ttf 'NotoSansJP[wght].ttf' wght=700
fonttools varLib.instancer -q -o NotoSansJP-Regular-full.ttf 'NotoSansJP[wght].ttf' wght=400

pyftsubset NotoSansJP-Bold-full.ttf --unicodes-file=unicodes.txt --layout-features='kern,palt,vert,locl' \
    --no-hinting --name-IDs='*' --output-file=NotoSansJP-Bold.ttf
pyftsubset NotoSansJP-Regular-full.ttf --unicodes-file=unicodes-joyo.txt --layout-features='kern,palt,vert,locl' \
    --no-hinting --name-IDs='*' --output-file=NotoSansJP-Regular.ttf
```

A character missing from both subsets is drawn in the next font of the chain (`PuzzledCardFonts`: Rubik, Noto Sans JP,
the base image's Droid Sans Fallback) and left out when no font has it - never a box. `PuzzledCardRendererTest` checks every
card string of every locale against these files.
