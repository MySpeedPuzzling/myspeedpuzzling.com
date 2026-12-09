#!/usr/bin/env python3
"""Puzzled 2026 personality icons: the approved achievement-badge icons (tools/badge-art, MSP coral colourway),
one per PuzzledPersonality key, copied to public/img/puzzled/personality/ as SVG + 1024 px PNG (the share cards) +
512 px WebP. No drawing here, no AI: the art is the badge kit's, so the year in review speaks the site's language.

Run from the repository root:  python3 -B tools/puzzled-art/personality_icons.py   (needs rsvg-convert + cwebp)
"""
import pathlib, shutil, subprocess, sys

ROOT = pathlib.Path(__file__).resolve().parents[2]
SRC = ROOT / "tools/badge-art/icons/svg"
OUT = ROOT / "public/img/puzzled/personality"

# personality key -> badge icon (same meaning)
ICONS = {
    "perfectionist": "muscle-memory",    # The Polisher: back to the same puzzle again -> the loop arrow
    "weekender": "weekend-puzzler",      # the sofa
    "explorer": "brand-explorer",        # many brands -> the brand tag
    "event_regular": "competitor",       # the trophy
    "no_peeking": "unboxed",             # the crossed-out eye
    "team_player": "team-spirit",        # the group
    "zen": "zen-puzzler",                # the lotus
    "steady": "steady-hands",            # The Metronome: every quarter ticked -> the calendar of ticks
    "marathoner": "marathoner",          # the mountain
}


def main() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    for key, icon in ICONS.items():
        src = SRC / f"{icon}-msp.svg"
        if not src.is_file():
            print(f"missing {src}", file=sys.stderr)
            return 1
        svg = OUT / f"{key}.svg"
        shutil.copyfile(src, svg)
        subprocess.run(["rsvg-convert", "-w", "1024", "-h", "1024", str(svg), "-o", str(OUT / f"{key}.png")], check=True)
        tmp = OUT / f".{key}-512.png"
        subprocess.run(["rsvg-convert", "-w", "512", "-h", "512", str(svg), "-o", str(tmp)], check=True)
        subprocess.run(["cwebp", "-quiet", "-q", "90", "-m", "6", "-alpha_q", "100", "-sharp_yuv", str(tmp), "-o", str(OUT / f"{key}.webp")], check=True)
        tmp.unlink()
        print(f"{key:14} <- {icon}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
