#!/usr/bin/env bash
# Japanese caption font for the screenshot compositor and feature graphic: M PLUS Rounded 1c (SIL OFL 1.1, rounded
# like Rubik, which has no Japanese glyphs). Not committed (3.5 MB per weight) - fetched and checked against pinned
# hashes. Rubik itself comes from assets/fonts/Rubik.
set -euo pipefail
cd "$(dirname "$0")/fonts"
BASE="https://github.com/google/fonts/raw/bc0a790ea62a542b47a4ba2478249c0625057ae4/ofl/mplusrounded1c"  # pinned commit
while read -r sha file; do
  if [ ! -f "$file" ] || ! echo "$sha  $file" | shasum -a 256 -c --status; then
    curl -fsSL -o "$file" "$BASE/$file"
  fi
  echo "$sha  $file" | shasum -a 256 -c
done <<'LIST'
8c4bf1b2b3ec7eb1956b0603197a95dafa5981e4b17053f7948d149ecc37972d MPLUSRounded1c-Medium.ttf
c698330e24aadd0da80cab1f321eee9c052d41b66ef84e7e5379e81fb084a890 MPLUSRounded1c-Bold.ttf
990f04475a93ef0c7a3fadbaa3307d449172c75ca7c0f9bd754c614b93190e15 MPLUSRounded1c-ExtraBold.ttf
LIST
