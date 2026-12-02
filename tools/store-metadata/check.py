#!/usr/bin/env python3
"""
Checks the App Store / Google Play listing texts before fastlane uploads them.

    python3 tools/store-metadata/check.py          # from the repo root; exit code 1 on any error

What it checks (docs/features/mobile-apps/research/D-store-marketing.md has the sources):
- lengths, counted the way each store counts: characters (Unicode code points) for every text field.
  Apple's keywords field: Apple's help says "100 bytes" in one place and "100 characters" in two others; live data
  suggests characters (research D §1). We enforce the stricter one, 100 UTF-8 bytes, so neither reading can refuse an
  upload. Only Japanese (3 bytes a character) and Czech (diacritics) pay for it; if Apple ever confirms characters,
  switch the unit below to "chars" and give ja more terms.
- Apple keywords: comma separated, no space after commas, no duplicates, no word repeated from name/subtitle
- banned terms per store and locale: purchase words, the other platform, ranking claims, features the apps
  do not have, "rival" (fixed wording, .claude/rules/translations.md). Exceptions per field: membership words in the
  long description (Apple 2.3.2: say which features need the in-app membership), a "largest" claim in the long
  description and Apple's promotional text (ALLOW_MEMBERSHIP / ALLOW_LARGEST)
- URLs are https; every locale has every file
- Google Play files have no trailing newline (fastlane supply uploads them as read, research D §11)
- docs/features/mobile-apps/store/captions.json: screenshot headline/subline lengths in every locale

Files are read stripped of surrounding whitespace (fastlane uploads the trimmed text).
Standard library only.
"""

from __future__ import annotations

import json
import re
import sys
import unicodedata
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
IOS = ROOT / "ios/fastlane/metadata"
ANDROID = ROOT / "android/fastlane/metadata/android"
CAPTIONS = ROOT / "docs/features/mobile-apps/store/captions.json"

IOS_LOCALES = ["en-US", "en-GB", "cs", "de-DE", "es-ES", "fr-FR", "ja"]
ANDROID_LOCALES = ["en-US", "cs-CZ", "de-DE", "es-ES", "fr-FR", "ja-JP"]
# captions.json uses the site's locale codes
CAPTION_LOCALES = ["en", "cs", "de", "es", "fr", "ja"]

# field -> (max, unit). unit "chars" = code points, "bytes" = UTF-8 bytes
IOS_FIELDS = {
    "name.txt": (30, "chars"),
    "subtitle.txt": (30, "chars"),
    "promotional_text.txt": (170, "chars"),
    "description.txt": (4000, "chars"),
    "keywords.txt": (100, "bytes"),
    "release_notes.txt": (4000, "chars"),
    "support_url.txt": (255, "chars"),
    "marketing_url.txt": (255, "chars"),
    "privacy_url.txt": (255, "chars"),
}
ANDROID_FIELDS = {
    "title.txt": (30, "chars"),
    "short_description.txt": (80, "chars"),
    "full_description.txt": (4000, "chars"),
}
ANDROID_CHANGELOG_MAX = 500

HEADLINE_SOFT_MAX = 28  # aim
HEADLINE_HARD_MAX = 34  # CJK headlines are counted in characters too, they are short anyway
FEATURE_GRAPHIC_MAX = 46  # the feature graphic's one line wraps to two lines at 1024 x 500 (build_feature.py)
SUBLINE_MAX = 60

# Terms that must not appear in any listing text. Regexes, matched case-insensitively on the NFC text; \b works for
# Latin scripts, Japanese terms are plain substrings. The English list applies to every locale (people mix English in).
# Why: purchase words (D5, Apple 3.1.1/3.1.3, Play payments), price/promotion and ranking claims (Apple 2.3.7, Play
# metadata policy), features the apps do not have, the other platform (Apple 2.3.10), fixed wording ("rival").
W = r"\b"
BANNED_COMMON = {
    "en": [
        W + r"premium", W + r"upgrad", W + r"subscri", W + r"buy" + W, W + r"purchas", W + r"pric(e|es|ing)" + W,
        W + r"trial", W + r"members?(hip)?" + W, W + r"vip" + W, W + r"unlock", W + r"discount", W + r"voucher",
        W + r"free" + W, W + r"sale" + W,
        r"#\s?1", W + r"no\.?\s?1" + W, W + r"number one", W + r"the best", W + r"best (app|puzzle app|tracker)",
        W + r"largest", W + r"biggest", W + r"world'?s (biggest|best|first|leading)", W + r"top[- ]rated",
        W + r"leading", W + r"new" + W, W + r"popular" + W,
        W + r"rival", W + r"push notification", W + r"offline", W + r"widget", W + r"apple watch", W + r"ipad",
    ],
    "cs": [W + r"prémi", W + r"předplat", W + r"kup(t|ov|uj|te)", W + r"zkušebn", W + r"člen(stv|ov|ské)",
           W + r"zdarma", W + r"zadarmo", W + r"slev", W + r"nejlepší", W + r"největší", r"č\.\s?1" + W,
           W + r"jednička", W + r"soupeř", W + r"novink", W + r"oblíben"],
    "de": [W + r"premium", W + r"abo(nnement)?" + W, W + r"kauf", W + r"testversion", W + r"probe(abo|monat|zeit)",
           W + r"mitglied", W + r"kostenlos", W + r"gratis", W + r"rabatt", W + r"(die|der|das) beste" + W,
           W + r"größte", W + r"nr\.\s?1", W + r"nummer 1", W + r"rivale", W + r"gegner", W + r"neu" + W,
           W + r"beliebt"],
    "es": [W + r"premium", W + r"suscrip", W + r"compra(r)?" + W, W + r"prueba gratis", W + r"miembro",
           W + r"membresía", W + r"gratis", W + r"gratuit", W + r"descuento", W + r"(el|la) mejor", W + r"la mayor",
           W + r"el mayor", W + r"más grande", r"n\.?º\s?1", W + r"número 1", W + r"sin conexión", W + r"nuev[oa]" + W,
           W + r"popular"],
    "fr": [W + r"premium", W + r"abonnement", W + r"achet", W + r"achat", W + r"(essai gratuit|période d.essai)", W + r"adhési", W + r"adhérent",
           W + r"membre", W + r"gratuit", W + r"réduction", W + r"(le |la )?meilleur", W + r"plus grand",
           r"n°\s?1", W + r"numéro 1", W + r"hors ligne", W + r"nouveau" + W, W + r"populaire"],
    "ja": ["プレミアム", "サブスク", "定期購入", "購入", "課金", "無料", "お試し", "メンバーシップ", "会員", "割引",
           "最高", "最大", "一番", "ナンバーワン", "no.1", "ライバル", "オフライン", "ウィジェット", "人気", "新着"],
}
BANNED_IOS = [W + r"android", W + r"google play", W + r"play store"]

# The apps sell a membership by in-app purchase (V1-PLAN WP10). Apple 2.3.2 wants the description to say which
# features need it, so the membership words are allowed in the long description (iOS description, Play full
# description) - never in the name, subtitle, keywords, short description, promo text or captions, and prices,
# "free", trials and discounts stay banned everywhere. A verifiable "largest" claim (with its number next to it,
# research D §12, refresh_numbers.py keeps it true) is allowed in the long description and Apple's promotional
# text only: Play bans superlatives in the title, short description, icon and screenshots.
ALLOW_MEMBERSHIP = {
    W + r"subscri", W + r"members?(hip)?" + W, W + r"purchas",
    W + r"předplat", W + r"člen(stv|ov|ské)",
    W + r"abo(nnement)?" + W, W + r"mitglied",
    W + r"suscrip", W + r"miembro", W + r"membresía",
    W + r"abonnement", W + r"adhési", W + r"adhérent", W + r"membre",
    "サブスク", "メンバーシップ", "会員", "購入",
}
ALLOW_LARGEST = {W + r"largest", W + r"největší", W + r"größte", W + r"la mayor", W + r"el mayor", W + r"más grande",
                 W + r"plus grand", "最大"}
LONG_DESCRIPTIONS = {"description.txt", "full_description.txt"}
CLAIM_FIELDS = LONG_DESCRIPTIONS | {"promotional_text.txt"}


def allowed_for(field: str) -> set[str]:
    allowed: set[str] = set()
    if field in LONG_DESCRIPTIONS:
        allowed |= ALLOW_MEMBERSHIP
    if field in CLAIM_FIELDS:
        allowed |= ALLOW_LARGEST
    return allowed
BANNED_ANDROID = [W + r"iphone", W + r"ios" + W, W + r"ipad", W + r"app store", W + r"apple" + W]

SITE_LOCALE = {
    "en-US": "en", "en-GB": "en", "cs": "cs", "cs-CZ": "cs", "de-DE": "de", "es-ES": "es", "fr-FR": "fr", "ja": "ja", "ja-JP": "ja",
}

errors: list[str] = []
warnings: list[str] = []


def length(text: str, unit: str) -> int:
    text = unicodedata.normalize("NFC", text)
    return len(text.encode("utf-8")) if unit == "bytes" else len(text)


def read(path: Path) -> str | None:
    if not path.exists():
        errors.append(f"missing {path.relative_to(ROOT)}")
        return None
    raw = path.read_text(encoding="utf-8")
    if raw != raw.strip() and raw.rstrip("\n") != raw.strip():
        warnings.append(f"{path.relative_to(ROOT)}: leading/trailing spaces (fastlane trims them)")
    return raw.strip()


def lint(label: str, text: str, locale: str, platform_banned: list[str], allowed: set[str] | None = None) -> None:
    lowered = unicodedata.normalize("NFC", text).lower()
    patterns = BANNED_COMMON["en"] + (BANNED_COMMON[locale] if locale != "en" else []) + platform_banned
    for pattern in patterns:
        if allowed and pattern in allowed:
            continue
        match = re.search(pattern, lowered)
        if match:
            errors.append(f"{label}: banned term '{match.group(0).strip()}' (pattern {pattern})")
    if re.search(r"[\U0001F300-\U0001FAFF\u2600-\u27BF\u2B50]", text):
        errors.append(f"{label}: emoji/pictograph found (keep listings emoji-free)")
    for word in re.findall(r"\b[A-ZÁČĎÉĚÍŇÓŘŠŤÚŮÝŽÄÖÜ]{5,}\b", text):
        warnings.append(f"{label}: ALL CAPS word '{word}'")


def check_field(label: str, text: str, limit: int, unit: str) -> int:
    n = length(text, unit)
    if n > limit:
        errors.append(f"{label}: {n} {unit} > {limit}")
    if n == 0:
        errors.append(f"{label}: empty")
    return n


def words(text: str) -> set[str]:
    return {w.lower() for w in re.findall(r"[\w']+", text)}


def check_ios() -> list[tuple]:
    rows = []
    for loc in IOS_LOCALES:
        site = SITE_LOCALE[loc]
        values = {}
        for field, (limit, unit) in IOS_FIELDS.items():
            text = read(IOS / loc / field)
            if text is None:
                continue
            values[field] = text
            label = f"ios/{loc}/{field}"
            n = check_field(label, text, limit, unit)
            if field.endswith("_url.txt"):
                if not text.startswith("https://"):
                    errors.append(f"{label}: not an https URL")
                if any(ord(c) > 127 for c in text):
                    errors.append(f"{label}: non-ASCII URL, percent-encode it")
                continue
            lint(label, text, site, BANNED_IOS, allowed_for(field))
            extra = ""
            if field == "keywords.txt":
                extra = f" ({len(text)} chars)"
            rows.append(("ios", loc, field, n, limit, unit + extra))
        kw = values.get("keywords.txt")
        if kw is not None:
            label = f"ios/{loc}/keywords.txt"
            if ", " in kw or " ," in kw:
                errors.append(f"{label}: space next to a comma wastes bytes")
            parts = [p for p in kw.split(",")]
            if any(p == "" for p in parts):
                errors.append(f"{label}: empty keyword (double or trailing comma)")
            lowered = [p.lower() for p in parts]
            dupes = {p for p in lowered if lowered.count(p) > 1}
            if dupes:
                errors.append(f"{label}: duplicate keywords {sorted(dupes)}")
            taken = words(values.get("name.txt", "")) | words(values.get("subtitle.txt", ""))
            repeated = sorted({p for p in lowered if p in taken})
            if repeated:
                warnings.append(f"{label}: already in name/subtitle (wasted bytes) {repeated}")
    for field in ("copyright.txt", "primary_category.txt", "secondary_category.txt"):
        read(IOS / field)
    notes = read(IOS / "review_information/notes.txt")
    if notes is not None:
        if len(notes) > 4000:
            errors.append(f"ios/review_information/notes.txt: {len(notes)} chars > 4000")
        if re.search(r"password\s*[:=]\s*\S", notes, re.IGNORECASE):
            errors.append("ios/review_information/notes.txt: looks like it contains a password - never commit one")
    return rows


def no_trailing_newline(path: Path) -> None:
    if path.exists() and path.read_bytes().endswith(b"\n"):
        errors.append(f"{path.relative_to(ROOT)}: ends with a newline (supply uploads it as is)")


def check_android() -> list[tuple]:
    rows = []
    for loc in ANDROID_LOCALES:
        site = SITE_LOCALE[loc]
        for field, (limit, unit) in ANDROID_FIELDS.items():
            text = read(ANDROID / loc / field)
            if text is None:
                continue
            no_trailing_newline(ANDROID / loc / field)
            label = f"android/{loc}/{field}"
            n = check_field(label, text, limit, unit)
            lint(label, text, site, BANNED_ANDROID, allowed_for(field))
            rows.append(("android", loc, field, n, limit, unit))
        changelog = read(ANDROID / loc / "changelogs/default.txt")
        no_trailing_newline(ANDROID / loc / "changelogs/default.txt")
        if changelog is not None:
            label = f"android/{loc}/changelogs/default.txt"
            n = check_field(label, changelog, ANDROID_CHANGELOG_MAX, "chars")
            lint(label, changelog, site, BANNED_ANDROID)
            rows.append(("android", loc, "changelogs/default.txt", n, ANDROID_CHANGELOG_MAX, "chars"))
    return rows


def check_captions() -> list[tuple]:
    rows = []
    if not CAPTIONS.exists():
        errors.append(f"missing {CAPTIONS.relative_to(ROOT)}")
        return rows
    data = json.loads(CAPTIONS.read_text(encoding="utf-8"))
    items = list(data.get("frames", [])) + ([data["feature_graphic"]] if "feature_graphic" in data else [])
    for frame in items:
        fid = frame.get("id", "?")
        is_feature = frame is data.get("feature_graphic")
        soft, hard = (FEATURE_GRAPHIC_MAX, FEATURE_GRAPHIC_MAX) if is_feature else (HEADLINE_SOFT_MAX, HEADLINE_HARD_MAX)
        for loc in CAPTION_LOCALES:
            entry = frame.get("captions", {}).get(loc)
            label = f"captions/{fid}/{loc}"
            if not entry:
                errors.append(f"{label}: missing")
                continue
            headline = entry.get("headline", "")
            n = len(headline)
            if n > hard:
                errors.append(f"{label}: headline {n} chars > {hard}")
            elif n > soft:
                warnings.append(f"{label}: headline {n} chars > {soft} (aim)")
            sub = entry.get("subline", "")
            if len(sub) > SUBLINE_MAX:
                errors.append(f"{label}: subline {len(sub)} chars > {SUBLINE_MAX}")
            # captions show on both stores: lint against both platform lists
            lint(label, headline + " " + sub, loc, BANNED_IOS + BANNED_ANDROID)
            rows.append(("captions", loc, fid, n, soft, "chars"))
    return rows


def main() -> int:
    rows = check_ios() + check_android() + check_captions()
    width = max((len(f"{r[0]}/{r[1]}/{r[2]}") for r in rows), default=20)
    for store, loc, field, n, limit, unit in rows:
        flag = "  " if n <= limit else "!!"
        print(f"{flag} {f'{store}/{loc}/{field}':<{width}} {n:>5} / {limit:<5} {unit}")
    print()
    for w in warnings:
        print(f"warning: {w}")
    for e in errors:
        print(f"ERROR:   {e}")
    print(f"\n{len(errors)} error(s), {len(warnings)} warning(s)")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
