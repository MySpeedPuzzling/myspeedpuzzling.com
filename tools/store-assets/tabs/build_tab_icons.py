#!/usr/bin/env python3
"""The apps' bottom tab bar icons (Jan's pick 2026-12-03, proposal C - docs/features/mobile-apps/native-chrome.md
"Tab bar"): Phosphor outline when idle, fill when selected, Add as a brand-coral disc with a white plus.

Puzzles (Jan 2026-12-06): Lucide's `puzzle` on Android (outline idle, the same shape filled when selected - the
website draws it too, templates/_puzzle_icon.html.twig); iOS uses Apple's SF Symbol `puzzlepiece` / `puzzlepiece.fill`
in code (TabBar.swift TabSymbol), so no TabPuzzles* image sets are written - SF Symbols may be used on Apple
platforms only.

Writes the iOS asset catalog image sets (SVG, vector data kept) and the Android vector drawables from the glyphs in
./phosphor (only the ones used; @phosphor-icons/core 2.1.1, MIT - ./phosphor/LICENSE.txt) and ./lucide (lucide-static
1.88.0, ISC - ./lucide/LICENSE.txt). Run it again after changing a glyph, a size or a colour:

    python3 -I tools/store-assets/tabs/build_tab_icons.py
"""
import json
import pathlib
import re

HERE = pathlib.Path(__file__).resolve().parent
REPO = HERE.parents[2]
IOS_ASSETS = REPO / 'ios/MySpeedPuzzling/Assets.xcassets'
ANDROID_RES = REPO / 'android/app/src/main/res'

# Tab -> Phosphor glyph (outline = regular weight, selected = fill)
GLYPHS = {
    'home': 'house',
    'community': 'users',
    'profile': 'user-circle',  # the guest's icon; a signed-in player gets the picture
}
# Tab -> Lucide glyph (stroke only: outline idle, the same path filled and stroked when selected) - Android only
LUCIDE_GLYPHS = {
    'puzzles': 'puzzle',
}
# Lucide draws in a 24-unit box with 2-unit lines; 1.5 is the Phosphor regular glyphs' line (16 of 256 = 1.5 of 24)
# and Bootstrap Icons' on the website, so the piece is no heavier than its neighbours
LUCIDE_STROKE = 1.5

CORAL = '#FE696A'  # brand ($primary), the Add disc
PURPLE = '#7457E0'  # the Add disc in the dark (Palette.swift `coral`; TabBarTests compares them)
IDLE = '#4B566B'  # $gray-700, 7.4:1 on white
# Android takes its colours from the app's theme by name (res/values/palette.xml): idle $gray-700, selected a deeper coral
AND_IDLE = '?attr/mspTabIdle'
AND_SELECTED = '?attr/mspTabSelected'
# The main colour and what stands on it: coral, purple in the dark
AND_CORAL = '?attr/mspCoral'
AND_ON_CORAL = '?attr/mspOnCoral'

# Every shape stands on one line (Jan 2026-12-03: the same icon -> label gap on all five tabs): the glyphs' visible
# bottom, the disc's bottom and the picture ring's bottom end at the same height, so the bigger disc rises above the
# glyphs instead of reaching down towards its label. Visible bottom of each glyph in Phosphor's 256-unit box
# (rasterised once; fill and regular share it):
BOTTOM = {'house': 224, 'users': 208, 'user-circle': 232}
# Lucide's in its 24-unit box: the path reaches 22, the round-joined line half its width beyond
LUCIDE_BOTTOM = {'puzzle': 22 + LUCIDE_STROKE / 2}

# iOS: the glyphs as large as the research drew them (Phosphor's box at 30 pt), 224 units tall, each ending at the
# image's bottom edge; the bar centres every image, so all of them end GLYPH_HALF below the centre line
IOS_BOX = 30
IOS_SPAN = 224
IOS_GLYPH = IOS_BOX * IOS_SPAN / 256  # 26.25 pt, the glyph images' side
# The disc 30 pt with a 16 pt plus, on an image as much taller than the disc as needed to end where the glyphs end
IOS_DISC, IOS_PLUS = 30, 16
# Android: one 28 dp icon slot (itemIconSize; 34 until the compact bar of 2026-12-09) - the disc fills it, every glyph (24 dp box) ends at its bottom edge
AND_ICON, AND_GLYPH = 28, 24
AND_PLUS = 16


def path_of(name: str) -> str:
    svg = (HERE / 'phosphor' / f'{name}.svg').read_text()
    paths = re.findall(r'<path d="([^"]+)"', svg)
    assert len(paths) == 1, name
    return paths[0]


def lucide_path_of(name: str) -> str:
    svg = (HERE / 'lucide' / f'{name}.svg').read_text()
    paths = re.findall(r'<path d="([^"]+)"', svg)
    assert len(paths) == 1, name
    return paths[0]


def write(path: pathlib.Path, text: str) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(text)


# ---- iOS -------------------------------------------------------------------------------------------------------------

def ios_imageset(name: str, svg: str, template: bool) -> None:
    folder = IOS_ASSETS / f'{name}.imageset'
    write(folder / f'{name}.svg', svg)
    write(folder / 'Contents.json', json.dumps({
        'images': [{'filename': f'{name}.svg', 'idiom': 'universal'}],
        'info': {'author': 'xcode', 'version': 1},
        'properties': {
            # Sharp in the Large Content Viewer (long press at accessibility text sizes)
            'preserves-vector-representation': True,
            'template-rendering-intent': 'template' if template else 'original',
        },
    }, indent=2) + '\n')


def ios_glyph(name: str, glyph: str) -> str:
    side = round(IOS_GLYPH, 2)
    left = (256 - IOS_SPAN) / 2
    top = BOTTOM[glyph] - IOS_SPAN
    return (f'<svg xmlns="http://www.w3.org/2000/svg" width="{side}" height="{side}" '
            f'viewBox="{left:g} {top:g} {IOS_SPAN} {IOS_SPAN}">'
            f'<path fill="#000000" d="{path_of(name)}"/></svg>\n')


def ios_disc(ground: str) -> str:
    scale = IOS_PLUS / 256
    offset = (IOS_DISC - IOS_PLUS) / 2
    r = IOS_DISC / 2
    # Empty space under the disc: the bar centres the image, so the disc ends where the glyphs end
    height = IOS_DISC + (IOS_DISC - IOS_GLYPH)
    return (f'<svg xmlns="http://www.w3.org/2000/svg" width="{IOS_DISC}" height="{height:g}" viewBox="0 0 {IOS_DISC} {height:g}">'
            f'<circle cx="{r}" cy="{r}" r="{r}" fill="{ground}"/>'
            f'<path fill="#FFFFFF" transform="translate({offset} {offset}) scale({scale})" d="{path_of("plus-bold")}"/></svg>\n')


# ---- Android ---------------------------------------------------------------------------------------------------------

def android_vector(body: str, source: str = 'Phosphor, MIT') -> str:
    return ('<?xml version="1.0" encoding="utf-8"?>\n'
            f'<!-- Generated by tools/store-assets/tabs/build_tab_icons.py ({source}) - do not edit by hand -->\n'
            '<vector xmlns:android="http://schemas.android.com/apk/res/android"\n'
            f'    android:width="{AND_ICON}dp"\n'
            f'    android:height="{AND_ICON}dp"\n'
            f'    android:viewportWidth="{AND_ICON}"\n'
            f'    android:viewportHeight="{AND_ICON}">\n'
            f'{body}'
            '</vector>\n')


def android_glyph(name: str, glyph: str, color: str) -> str:
    scale = AND_GLYPH / 256
    left = (AND_ICON - AND_GLYPH) / 2
    # The glyph's visible bottom on the slot's bottom edge
    top = AND_ICON - BOTTOM[glyph] * scale
    return android_vector(
        f'    <group android:scaleX="{scale}" android:scaleY="{scale}" android:translateX="{left:g}" android:translateY="{top:g}">\n'
        f'        <path android:fillColor="{color}" android:pathData="{path_of(name)}" />\n'
        '    </group>\n')


def android_lucide_glyph(name: str, color: str, filled: bool) -> str:
    scale = AND_GLYPH / 24
    left = (AND_ICON - AND_GLYPH) / 2
    # The glyph's visible bottom on the slot's bottom edge
    top = AND_ICON - LUCIDE_BOTTOM[name] * scale
    fill = color if filled else '#00000000'
    return android_vector(
        f'    <group android:scaleX="{scale:g}" android:scaleY="{scale:g}" android:translateX="{left:g}" android:translateY="{top:g}">\n'
        f'        <path android:fillColor="{fill}" android:strokeColor="{color}" android:strokeWidth="{LUCIDE_STROKE:g}"\n'
        '            android:strokeLineCap="round" android:strokeLineJoin="round"\n'
        f'            android:pathData="{lucide_path_of(name)}" />\n'
        '    </group>\n', source='Lucide, ISC')


def android_disc() -> str:
    r = AND_ICON / 2
    scale = AND_PLUS / 256
    offset = (AND_ICON - AND_PLUS) / 2
    return android_vector(
        f'    <path android:fillColor="{AND_CORAL}" android:pathData="M{r},0a{r},{r} 0,1 1,0,{AND_ICON}a{r},{r} 0,1 1,0,-{AND_ICON}z" />\n'
        f'    <group android:scaleX="{scale}" android:scaleY="{scale}" android:translateX="{offset}" android:translateY="{offset}">\n'
        f'        <path android:fillColor="{AND_ON_CORAL}" android:pathData="{path_of("plus-bold")}" />\n'
        '    </group>\n')


def android_selector(tab: str) -> str:
    return ('<?xml version="1.0" encoding="utf-8"?>\n'
            '<!-- Generated by tools/store-assets/tabs/build_tab_icons.py - the bottom bar shows the fill when the tab is selected -->\n'
            '<selector xmlns:android="http://schemas.android.com/apk/res/android">\n'
            f'    <item android:state_checked="true" android:drawable="@drawable/ic_tab_{tab}_fill" />\n'
            f'    <item android:drawable="@drawable/ic_tab_{tab}_outline" />\n'
            '</selector>\n')


def main() -> None:
    for tab, glyph in GLYPHS.items():
        cap = tab.capitalize()
        ios_imageset(f'Tab{cap}', ios_glyph(f'{glyph}-regular', glyph), template=True)
        ios_imageset(f'Tab{cap}Selected', ios_glyph(f'{glyph}-fill', glyph), template=True)
        write(ANDROID_RES / f'drawable/ic_tab_{tab}_outline.xml', android_glyph(f'{glyph}-regular', glyph, AND_IDLE))
        write(ANDROID_RES / f'drawable/ic_tab_{tab}_fill.xml', android_glyph(f'{glyph}-fill', glyph, AND_SELECTED))
        write(ANDROID_RES / f'drawable/ic_tab_{tab}.xml', android_selector(tab))
    for tab, glyph in LUCIDE_GLYPHS.items():
        # iOS: an SF Symbol in code (TabBar.swift), no image set
        write(ANDROID_RES / f'drawable/ic_tab_{tab}_outline.xml', android_lucide_glyph(glyph, AND_IDLE, filled=False))
        write(ANDROID_RES / f'drawable/ic_tab_{tab}_fill.xml', android_lucide_glyph(glyph, AND_SELECTED, filled=True))
        write(ANDROID_RES / f'drawable/ic_tab_{tab}.xml', android_selector(tab))
    ios_imageset('TabAdd', ios_disc(CORAL), template=False)
    ios_imageset('TabAddDark', ios_disc(PURPLE), template=False)
    write(ANDROID_RES / 'drawable/ic_tab_add.xml', android_disc())
    print('written: iOS Tab*.imageset, Android ic_tab_*.xml')


if __name__ == '__main__':
    main()
