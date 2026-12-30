# MySpeedPuzzling Design System

Visual identity and style reference for MySpeedPuzzling.com.

**[`DESIGN.md`](../../DESIGN.md) has the rules**: what is always so, and what never. **The pages below have the rest of each component**: sizes,
states, exceptions, what each platform does, which template. Read the component's page before you touch it. **Why** it looks like that,
and what was turned down: [decisions.md](decisions.md). The product facts: [`PRODUCT.md`](../../PRODUCT.md).

## The page of each component

| You work on … | Page | Rules in `DESIGN.md` |
|---|---|---|
| **Buttons**, what deletes, the keyboard's ring | [buttons.md](buttons.md) | One Button, Focus |
| **Cards**, grey tiles, lists from edge to edge; **Shadows, rings and bars** | [cards-and-shadows.md](cards-and-shadows.md) | One Box, Lift, Edge to Edge |
| **A page's title**, its buttons, the name of a part | [titles.md](titles.md) | Page Title, Plain Heading |
| **The computer's top bar**, its menus More and Me | [top-bar.md](top-bar.md) | Top Bar |
| **The bar on a phone**, its header and the page Me | [phone-bar.md](phone-bar.md) | Phone Bar |
| **Shortcuts**: the places that belong to a tab | [shortcuts.md](shortcuts.md) | Shortcuts |
| **Links** and names | [links.md](links.md) | Link |
| **Windows**, questions, a sheet from the bottom | [windows.md](windows.md) | Window, Question |
| **The list behind ⋯**, a list to pick from | [action-lists.md](action-lists.md) | List |
| **One of a few** (the switch), **tabs** | [switches-and-tabs.md](switches-and-tabs.md) | One Look Per Choice, Tabs |
| **Filters**, search, the order | [filters.md](filters.md) | Filter |
| **Form fields**, choices, the end of a form | [forms.md](forms.md) | |
| **Folds** | [folds.md](folds.md) | Fold |
| **Show more**, page numbers, "Show all" | [long-lists.md](long-lists.md) | Show More, Page Numbers |
| **Loading** | [loading.md](loading.md) | Loading |
| **Nothing here**, one thing to say, for members only | [nothing-here.md](nothing-here.md) | Nothing Here, One Thing Page, Glass |
| **Notices and messages** | [notices-and-messages.md](notices-and-messages.md) | One Notice, Message |
| **Labels** | [labels.md](labels.md); a result's own: [result-badges.md](../features/result-badges.md) | |
| **A colour in a stylesheet**: `$card`, `$ink`, `$line`; how the dark look is made | [colours-by-job.md](colours-by-job.md), [dark.md](dark.md) | |
| **Icons** | [icons.md](icons.md) | Icon |
| **Numbers**, **progress** | [numbers.md](numbers.md), [progress.md](progress.md) | |
| **Tables** | [tables.md](tables.md) | |
| **Charts** | [charts.md](charts.md) | |
| **Puzzles, results, the people in them**, places to go on to | [puzzles-and-results.md](puzzles-and-results.md); [list-of-times.md](../features/list-of-times.md) | Big Moment, Puzzle Line, Offer, Tap To Change, Result Line, List Of Times, People Of A Result, Player Card, Prediction |

A new component gets its page here in the same change: a line in the table, its rule in `DESIGN.md`, its entry in
[decisions.md](decisions.md#a-new-component).

Also here: one coral ([colour-unification.md](colour-unification.md)), reviewing a page ([page-review.md](page-review.md)), working with the design
tool ([impeccable.md](impeccable.md)). The rest of this page is the logo, the mood and the artwork, and the Sass names of colours; where it
differs, `DESIGN.md` wins.

## Color Palette

### Brand Colors

| Name | Hex | Sass | Usage |
|------|-----|-------------|-------|
| **Primary (Coral-salmon)** | `#fe696a` | `$primary` | Buttons, badges, active navigation, CTA elements |
| **Accent (Indigo)** | `#4e54c8` | `$accent` | List markers, secondary interactive elements |
| **Info (Sky blue)** | `#69b3fe` | `$info` | Informational badges, secondary accents |
| **Success (Soft green)** | `#42d697` | `$success` | Success states, positive indicators |
| **Warning (Soft orange)** | `#fea569` | `$warning` | Warning states |
| **Danger (Pink-red)** | `#f34770` | `$danger` | Error states, destructive actions |

The user-facing brand color used in marketing and social is `#EC726F`, which is very close to the CSS primary `#fe696a`. Both are coral-salmon tones.

### Neutrals

The greys themselves. A rule never uses them by these names but by their job: `$card`, `$ink`, `$line`
([colours-by-job.md](colours-by-job.md)).

| Name | Hex | Sass | Usage |
|------|-----|-------------|-------|
| White | `#ffffff` | `$white` | Page background, card backgrounds |
| Gray 100 | `#f6f9fc` | `$gray-100` | Not for anything new: `$gray-200`. Still on the organiser and online event pages, the stripes of a league, the site's top bar, `.bg-secondary` and the apps' menu |
| Gray 200 | `#f3f5f9` | `$gray-200` / `$secondary` | The one pale ground: tiles, a row under the mouse, section fills |
| Gray 300 | `#e3e9ef` | `$gray-300` / `$border-color` | Borders, dividers |
| Gray 400 | `#dae1e7` | `$gray-400` | Not for anything new: `$gray-300` for a line, `$edge` around something. Still on result pills, leagues, the organiser and online event pages |
| Gray 500 | `#aeb4be` | `$gray-500` | Decoration only, too pale for words. Grey words, also the ones inside an empty field: `$text-soft` |
| Gray 600 | `#7d879c` | `$gray-600` | Icons, ⋯, marks, lines, what is switched off. Never words |
| Gray 700 | `#4b566b` | `$gray-700` / `$body-color` | Body text |
| Gray 800 | `#373f50` | `$gray-800` / `$dark` | Not for anything new: `$gray-900`. Still `.text-dark`, a few buttons, the apps' menu, parts of the organiser pages, the online event pages |
| Gray 900 | `#2b3445` | `$gray-900` / `$headings-color` | Headings, names, numbers |

### The names of `DESIGN.md` in Sass

| `DESIGN.md` | Sass | `DESIGN.md` | Sass |
|---|---|---|---|
| `coral` | `$primary` | `line` | `$line`, `$border-color` |
| `coral-ink` | `$primary-ink`, `$link-color` | `edge` | `$edge` |
| `coral-tint` | `$primary-tint` | `field-edge` | `$field-edge` |
| `icon-on` | `$icon-on` | `pale` | `$pale` |
| `ink` | `$ink` | `progress-fill` | `$progress-fill` |
| `text` | `$text`, `$body-color` | `ground` | `$fill` |
| `soft` | `$text-soft` | `on-dark`, `on-dark-success` | `$primary-on-dark`, `$success-on-dark` |
| `quiet` | `$quiet` | `less` | `$numbers-down` (`_numbers.scss`) |

`success`, `info`, `warning`, `danger` with their `-ink`, `-tint` and `-button` have the same names. Bootstrap makes the two `-hover` shades.

### Color Personality

The palette is **warm and approachable**. The coral-salmon primary avoids the aggressiveness of pure red while maintaining energy and sportiness. The blue-gray neutrals keep things professional without being cold. Overall the colors say: "competitive but friendly community".

## Typography

### Font

**Rubik** (Google Fonts) with weights 300, 400, 500, 700. Rubik is a rounded, geometric sans-serif that reinforces the friendly, approachable brand personality.

```
font-family: 'Rubik', sans-serif;
font-display: optional; // No FOUT - invisible text until font loads, falls back if slow
```

### Sizes

The sizes and what each is for: `DESIGN.md` "Typography" ("The Few Sizes Rule"). In Sass: `$title-size`, `$title-size-wide`, `$heading-size`,
`$font-size-base`, `-md`, `-sm`, `-ms`, `-xs`. A bare `<h1>` to `<h6>` keeps Bootstrap's larger sizes: use `_page_head.html.twig` and
`_part_head.html.twig` ([titles.md](titles.md)).

### Text Colors

- **Headings**: `#2b3445` (gray-900, `$headings-color`) - dark blue-gray, strong but not black
- **Body text**: `#4b566b` (gray-700) - softer blue-gray for comfortable reading
- **Links**: `#c7393b` (`$link-color`, `coral-ink`), underlined in running text, darker under the mouse (`DESIGN.md` "The Link Rule")
- **Captions/secondary**: `#5b6478` (`$text-soft`, `.text-muted`)

## Spacing & Layout

### Grid

- Bootstrap 5 grid with custom breakpoints
- Max container width: 1260px at xl breakpoint
- Gutter: 1.875rem (30px)
- Base spacer: 1rem with multipliers (0.25, 0.5, 1, 1.5, 3)

### Breakpoints

| Name | Width |
|------|-------|
| xs | 0 |
| sm | 500px |
| md | 768px |
| lg | 992px |
| xl | 1280px |
| xxl | 1400px |

## The bar at the top

- Fixed to top of page
- **Frosted glass effect**: `backdrop-filter: blur(10px)` on semi-transparent white `rgba(255,255,255,.66)`
- Whatever sticks to the top or is jumped to counts with `--header-height`, never with a number of its own ([top-bar.md](top-bar.md#sizes))
- Navigation icons are thin-line style with labels below
- Active nav item highlighted in coral primary color
- Right side: Search, Sign in, Add, notification bell with badge count

## Logo

### Description

A **stopwatch merged with a jigsaw puzzle piece** - the two core concepts of speed puzzling unified into one mark.

### Visual Characteristics

- **Style**: Semi-flat line illustration with soft color fills
- **Outlines**: Consistent ~2px dark navy blue strokes (`#2b3445`)
- **Fills**: Soft gradient washes - coral-salmon, sky blue, lavender-purple, teal-aqua
- **Clock face**: White to light blue subtle gradient
- **Speed lines**: Horizontal dashes on the left side suggesting motion
- **Geometry**: Rounded and friendly, no sharp or aggressive angles
- **Background**: Transparent (PNG)

### Color Breakdown in Logo

- Coral-salmon pink (`#EC726F`) - warm accent shapes
- Sky blue - cool accent shapes
- Lavender-purple - depth accents on puzzle piece
- Dark navy (`#2b3445`) - all outlines and clock hands
- White/light blue - clock face
- Teal-aqua - small decorative accents

## Overall Aesthetic

### Mood

**Competitive but welcoming.** The site serves a community of speed puzzling enthusiasts - from casual hobbyists to world championship competitors. The design balances:

- **Sporty energy** (coral color, speed lines, timers, leaderboards) with **warmth** (rounded fonts, soft colors, no harsh contrasts)
- **Data-rich content** (times, rankings, statistics, PPM scores) with **clean readability** (generous spacing, clear hierarchy, subtle cards)
- **Community feel** (player names with country flags, puzzle images, completion counts) with **professional polish** (consistent components, frosted glass navbar, soft shadows)

### Design Principles

1. **Light and airy** - White-dominant with coral accents, never dark or heavy
2. **Rounded and friendly** - Rubik font, rounded corners, soft shadows, no sharp edges
3. **Information-dense but not cluttered** - Good use of hierarchy, spacing, and progressive disclosure
4. **Consistent coral accent** - The coral-salmon color ties everything together as the single brand color that appears in buttons, links, badges, and the logo
5. **Photography as content** - Puzzle box images are the main visual content; UI chrome stays minimal and lets the colorful puzzle images shine

### What the Design is NOT

- Not dark/moody (no dark mode, no heavy backgrounds)
- Not minimalist to the point of being sparse (it's information-rich)
- Not corporate/enterprise (it's a community hobby platform)
- Not childish despite the playful subject (clean, professional execution)
- Not gradient-heavy or neon (colors are soft and muted)
