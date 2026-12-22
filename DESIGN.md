---
name: MySpeedPuzzling
description: White pages, one coral, puzzle photos as the colour - compact, warm and easy to read
colors:
  coral: "#fe696a"
  coral-ink: "#c7393b"
  accent-indigo: "#4e54c8"
  info: "#69b3fe"
  info-ink: "#0f65bd"
  success: "#42d697"
  warning: "#fea569"
  warning-ink: "#aa4d0e"
  danger: "#f34770"
  white: "#ffffff"
  gray-100: "#f6f9fc"
  gray-200: "#f3f5f9"
  gray-300: "#e3e9ef"
  gray-400: "#dae1e7"
  gray-500: "#aeb4be"
  gray-600: "#7d879c"
  soft-ink: "#5b6478"
  gray-700: "#4b566b"
  gray-800: "#373f50"
  gray-900: "#2b3445"
typography:
  headline:
    fontFamily: "Rubik, sans-serif"
    fontSize: "1.75rem"
    fontWeight: 500
  title:
    fontFamily: "Rubik, sans-serif"
    fontSize: "1.25rem"
    fontWeight: 500
  subtitle:
    fontFamily: "Rubik, sans-serif"
    fontSize: "1.0625rem"
    fontWeight: 500
  body:
    fontFamily: "Rubik, sans-serif"
    fontSize: "0.9375rem"
    fontWeight: 400
    lineHeight: 1.5
  small:
    fontFamily: "Rubik, sans-serif"
    fontSize: "0.875rem"
    fontWeight: 400
  meta:
    fontFamily: "Rubik, sans-serif"
    fontSize: "0.8125rem"
    fontWeight: 400
  caption:
    fontFamily: "Rubik, sans-serif"
    fontSize: "0.75rem"
    fontWeight: 400
  pill:
    fontFamily: "Rubik, sans-serif"
    fontSize: "0.6875rem"
    fontWeight: 500
    lineHeight: 1.2
rounded:
  xs: "4px"
  control: "5px"
  sm: "8px"
  card: "12px"
  sheet: "16px"
  pill: "999px"
spacing:
  xs: "0.25rem"
  sm: "0.5rem"
  md: "1rem"
  lg: "1.5rem"
  xl: "3rem"
components:
  button-primary:
    backgroundColor: "{colors.coral}"
    textColor: "{colors.white}"
    rounded: "{rounded.control}"
    padding: "0.625rem 1.375rem"
  card:
    backgroundColor: "{colors.white}"
    textColor: "{colors.gray-700}"
    rounded: "{rounded.card}"
    padding: "1rem"
  result-pill:
    backgroundColor: "{colors.white}"
    textColor: "{colors.gray-700}"
    typography: "{typography.pill}"
    rounded: "{rounded.pill}"
    padding: "1px 6px"
  result-pill-first-try:
    textColor: "{colors.info-ink}"
    typography: "{typography.pill}"
    rounded: "{rounded.pill}"
    padding: "1px 6px"
  result-pill-unboxed:
    textColor: "{colors.warning-ink}"
    typography: "{typography.pill}"
    rounded: "{rounded.pill}"
    padding: "1px 6px"
---

# Design System: MySpeedPuzzling

## Overview

**Creative North Star: "The Sorted Table"**

A puzzler's table once the pieces are sorted: a light surface, everything in its group, and the only loud thing on it is
the picture on the box. The interface is the table. Puzzle photos bring the colour; one coral shows where to act.

Screens are compact and full of facts, yet calm. Density comes from good grouping and short words, not from small type or
from boxes inside boxes. A puzzler should recognise every pattern from apps they already use, and still know the page is
ours by its coral, its rounded Rubik and its real data.

This file is the standard for new and touched screens. Older screens still differ, mostly in colours and corner sizes;
bring over what you touch, do not repaint the rest on the side (`docs/design-system/colour-unification.md`).

**Key Characteristics:**

- White page, soft shadows, one accent colour
- Real puzzle photos, never decoration in their place
- Lists and rows before grids of cards
- Short plain sentences, names always readable in full
- Native habits on iOS and Android

## Colors

White and blue-grey carry the page, coral points, the photos do the rest.

### Primary

- **Coral** (`coral`, Sass `$primary`): the brand. Filled buttons with a **white** label, links, outlines, the selected state,
  icons, tints, charts.
- **Coral ink** (`coral-ink`, Sass `$primary-ink`): small coral text on a coral tint, such as an event pill. The only darker
  coral there is; never a button fill.

### Secondary

- **Indigo** (`accent-indigo`): list markers and rare second accents. Not a second button colour.

### Neutral

- **Heading** (`gray-800`), **body** (`gray-700`), **strongest** (`gray-900`).
- **Secondary text** (`gray-600`): brand, pieces, dates, hints. Something a person must read to act is body text (`gray-700`).
- **Soft ink** (`soft-ink`, Sass `$text-soft`): secondary text on a grey or tinted surface.
- **Borders** (`gray-300`), **grey fills** (`gray-100`, `gray-200`), **disabled and decoration** (`gray-400`, `gray-500`).

### State

- **Info, success, warning, danger** keep their meaning and are used as outlines, tints and icons. Text in them uses the
  ink of the hue (`info-ink`, `warning-ink`).

### Named Rules

**The One Coral Rule.** Coral looks the same on every page: white on coral, coral on white. Never dark text on coral, never a
new darker red, never a hex typed into a template: 78 different reds came from that.

**The Colour On The Icon Rule.** When coral text would be faint, keep the words neutral and dark and put the coral on the
icon next to them.

## Typography

**Font:** Rubik (self-hosted), falling back to the system sans-serif.

**Character:** One rounded, friendly family for everything. Hierarchy comes from weight and size, not from a second font.

### Hierarchy

- **Headline** (500, 1.75rem): the page title, once. Short: a phone shows it on one or two lines.
- **Title** (500, 1.25rem): a section.
- **Subtitle** (500, 1.0625rem): a card or a row's main name where it needs more weight.
- **Body** (400, 0.9375rem, line-height 1.5): text; prose at most 70 characters a line.
- **Small / Meta** (0.875rem / 0.8125rem): rows, secondary facts.
- **Caption** (0.75rem): dates and hints. **Pill** (500, 0.6875rem): result pills only - nothing on a screen is smaller.

Sizes are in rem: the root grows to 106 % from 768 px and 112.5 % from 1200 px. Numbers in columns use tabular figures.

### Named Rules

**The Full Name Rule.** Player names, puzzle names, brands and piece counts wrap; they never end in "…". Only side
information such as "2 h ago" may be cut or pinned. Two agreed exceptions: a puzzle's second name on its card and the
compact bar repeating a header.

**The No Kicker Rule.** No small label above a heading. The heading says it.

## Layout

- Phone first at 360-390 px, then the wide layout. A wide screen restructures (two columns, a side list), it does not
  stretch.
- Bootstrap's grid and spacing steps (`spacing`). Tight inside a group, `lg` between groups, more space above a heading
  than below.
- **First screen:** the title, the thing people came for, one main action. Filters fold away on a phone.
- **Section heading outside, content inside:** the title and its filters sit on the page, only the list is in the card.
- Never force equal heights; an almost empty stretched card looks broken.
- A list of similar things is a list of rows with dividers. Cards are for things that stand alone.

## Elevation & Depth

White on white needs an edge, so depth is soft and always there, never dramatic. Exact values: Sass `$box-shadow-sm`,
`$box-shadow`, `$box-shadow-lg`.

- **Card at rest:** `$box-shadow-sm`.
- **Raised:** `$box-shadow` for something above its neighbours.
- **Over the page** (sheet, menu, dialog): `$box-shadow-lg`.

### Named Rules

**The White On White Rule.** A white card on the white page always has the soft shadow. A grey-filled tile needs none.
Pick the shadow or a border, not both at full strength.

## Shapes

Gently rounded, in few steps: `xs` for thumbnails, `control` for buttons and fields, `sm` for tiles and small panels,
`card` for cards, `sheet` for bottom sheets and large panels, `pill` for pills and chips, a circle for avatars. No 6, 7, 9
or 10 px. Puzzle pieces are drawn from our approved geometry only, never a square with knobs.

## Components

### Buttons

One filled coral button per view, the rest outline or plain text. The label says what happens ("Add result", not
"Submit"). 44 px high on touch. The rare way out ("None of these") is a small grey button with an icon: always there,
never loud. The coral button has a white label, everywhere.

### Cards / Containers

White, `card` corners, soft shadow, `md` padding. Never a card inside a card, never a coloured bar down one side - use a
tint, a full border or an icon.

### Lists and rows

Picture, name, one grey line of facts, one value on the right, at most one visible action (others behind ⋯). The picture
keeps the box's own proportions.

### Result pills

What a result *is* (1st try, Unboxed, Relax …) is a pill, first. What it *achieved* (rank, personal best) is an icon and
grey text after it. Always through the shared partial (`docs/features/result-badges.md`).

### Inputs / Fields

Label above, hint below in secondary text, error under the field saying what to do. Switches save at once, typed text waits for
Save. One date picker everywhere.

### Navigation

Web: the site header. Apps: the native bars; the page's own back link is hidden there. Tabs and segmented switches for
views of the same thing, never for steps.

### Loading, empty, error

A placeholder of the final height, so nothing jumps. An empty state says what will be here and offers the one action that
fills it. No spinner that flashes for a moment.

### Icons

Bootstrap Icons, one weight; the puzzle piece through `_puzzle_icon.html.twig`. No emoji as icons.

### Motion

150-250 ms, only to show a change. Celebration belongs to one place: the moment after a finished puzzle. Everything
respects reduced motion.

## Do's and Don'ts

### Do:

- **Do** look for the shared partial first (`templates/_*.html.twig`) and extend it.
- **Do** design with real content: the longest German label, a puzzle with two names, a player without a name, no photo,
  the first result ever.
- **Do** give a number meaning: a comparison with last month or with others, not a bare tile.
- **Do** cut words before shrinking type.
- **Do** compare a redesign with the old page before replacing it. "Clean" must not lose what helped.

### Don't:

- **Don't** build a page from equal cards of icon, heading and sentence.
- **Don't** use gradient text, purple gradients, glowing shadows, glass as decoration or floating blobs.
- **Don't** put 3D props, invented scenes or jigsaw patterns behind the product. Show the real screen.
- **Don't** open a page with a wall of text, or explain a control that explains itself.
- **Don't** add a colour, font, corner size or shadow that is not in this file.
- **Don't** write like an advert: no "seamless", "elevate", "unlock", no "Not just X, but Y".

**Own worlds:** stage displays, the result picture editor, the Puzzled story, badges and printed sheets have their own
fonts, sizes and colours on purpose. E-mails follow the colours here within what mail clients can do.
