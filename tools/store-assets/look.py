"""Overviews to look at, one picture per phone and language, in out/look/.

    .venv/bin/python look.py captures      the screenshots; stops when one is missing or shows the sandbox's orange strip
    .venv/bin/python look.py drawn         the finished pictures (build.sh)
"""
import sys
from pathlib import Path

from PIL import Image

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE / "capture"))
import pages  # noqa: E402

OUT = HERE / "out/look"


def has_strip(im: Image.Image) -> bool:
    """A row in the upper part that is mostly orange: the strip every page of the sandbox carries"""
    small = im.resize((90, im.height * 90 // im.width))
    rows = range(small.height * 2 // 5)
    return any(sum(r > 235 and 130 < g < 190 and 50 < b < 130 for r, g, b in (small.getpixel((x, y)) for x in range(90))) > 45 for y in rows)


def sheet(files: list[Path], to: Path) -> None:
    ims = [im.resize((330, im.height * 330 // im.width)) for im in (Image.open(f).convert("RGB") for f in files)]
    columns, height = (len(ims) + 1) // 2, max(im.height for im in ims)
    page = Image.new("RGB", (columns * 338, 2 * height + 8), "gray")
    for i, im in enumerate(ims):
        page.paste(im, (i % columns * 338, i // columns * (height + 8)))
    to.parent.mkdir(parents=True, exist_ok=True)
    page.save(to)
    print(to)


def main() -> None:
    if sys.argv[1:] not in (["captures"], ["drawn"]):
        sys.exit(__doc__)
    what, wrong = sys.argv[1], []
    for platform, names in pages.NAMES.items():
        if platform == "ipad" and not (HERE / "captures/ipad").exists():
            continue  # no iPad pictures were taken
        for code in pages.LOCALES:
            if what == "drawn":
                files = sorted((HERE / "out" / platform / code).glob("*.png"))
            else:
                files = [HERE / "captures" / platform / code / f"{n}.png" for n in names]
                wrong += [f"missing: {f}" for f in files if not f.exists()]
                files = [f for f in files if f.exists()]
                wrong += [f"sandbox strip: {f}" for f in files if has_strip(Image.open(f).convert("RGB"))]
            if files:
                sheet(files, OUT / f"{what}-{platform}-{code}.png")
            elif what == "drawn":
                wrong.append(f"nothing drawn: {platform}/{code}")
    if wrong:
        sys.exit("\n".join(wrong))


if __name__ == "__main__":
    main()
