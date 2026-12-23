---
name: MySpeedPuzzling
description: Quiet white screens where the puzzle picture and the time stand out, and one coral shows what to do
colors:
  coral: "#fe696a"
  coral-ink: "#c7393b"
  coral-tint: "#ffeded"
  icon-on: "#ee5253"
  ink: "#2b3445"
  text: "#4b566b"
  quiet: "#7d879c"
  soft: "#5b6478"
  line: "#e3e9ef"
  ground: "#f3f5f9"
  white: "#ffffff"
  success: "#42d697"
  info: "#69b3fe"
  info-ink: "#0f65bd"
  warning: "#fea569"
  warning-ink: "#aa4d0e"
  danger: "#f34770"
typography:
  title:
    fontFamily: "Rubik, sans-serif"
    fontSize: "1.5rem"
    fontWeight: 500
    lineHeight: 1.2
  heading:
    fontFamily: "Rubik, sans-serif"
    fontSize: "1.125rem"
    fontWeight: 500
  body:
    fontFamily: "Rubik, sans-serif"
    fontSize: "1rem"
    lineHeight: 1.5
  row:
    fontFamily: "Rubik, sans-serif"
    fontSize: "0.9375rem"
  meta:
    fontFamily: "Rubik, sans-serif"
    fontSize: "0.8125rem"
  tiny:
    fontFamily: "Rubik, sans-serif"
    fontSize: "0.75rem"
  pill:
    fontFamily: "Rubik, sans-serif"
    fontSize: "0.6875rem"
    fontWeight: 500
rounded:
  control: "8px"
  card: "12px"
  sheet: "16px"
  pill: "999px"
spacing:
  hair: "0.25rem"
  inside: "0.5rem"
  row: "0.75rem"
  between: "1rem"
  section: "1.5rem"
  chapter: "3rem"
components:
  button-primary:
    backgroundColor: "{colors.coral}"
    textColor: "{colors.white}"
    typography: "{typography.row}"
    rounded: "{rounded.pill}"
    padding: "0 1.125rem"
  button-secondary:
    backgroundColor: "{colors.white}"
    textColor: "{colors.ink}"
    typography: "{typography.row}"
    rounded: "{rounded.pill}"
    padding: "0 1.125rem"
  card:
    backgroundColor: "{colors.white}"
    rounded: "{rounded.card}"
    padding: "1rem"
  switch:
    backgroundColor: "{colors.ground}"
    textColor: "{colors.text}"
    typography: "{typography.meta}"
    rounded: "{rounded.pill}"
---

# Design System: MySpeedPuzzling

## Overview

**Creative North Star: "One glance, one tap"**

A puzzler opens a screen with one question: how fast was I, what do I solve next, is this puzzle good? One glance answers
it, one tap does the next thing. Whatever does neither moves lower, folds away or goes.

The look follows: a quiet white page, dark words, air between groups and little inside them. The puzzle picture and the
time stand out. This is where we are going, not a record of today; a page moves here when we work on it, and only after
Jan has seen it (`docs/design-system/page-review.md`). **Copy from:** Settings, Statistics, the organiser pages; the order and
density of the Home feed. The components below are Jan's picks from the design lab (2026-12-22/23); they reach the site part by
part. **Not decided yet:** the menu, the Me page, dialogs.

**The Familiar Rule.** People know our pages by heart. The names, the order and the places of the main things stay, unless
one sentence says what gets easier. Calm a page down; do not reinvent it.

**The One Question Rule.** Write down the question the screen answers. The answer is in the first phone screen (390 x 700),
above everything that explains, advertises or configures.

**The Say It Once Rule.** One fact, one control, one place per screen.

## Colors

**The Coral Points Rule.** Coral has four jobs: the main action and links, what is selected, *you* among others (your row,
your bar), and a small icon that leads a row or a button. Never on table heads, ⋯ buttons, plain numbers or frames.

- White on `coral`; small coral words on `coral-tint` are `coral-ink`. Never dark text on coral, never a new red.
- `icon-on` is only the solid fill of an icon that is on (The Icon Rule), never a button, a word or a frame.
- `ink`: titles, names, numbers. `text`: sentences. `quiet`: the second line. `soft`: the second line on grey or a tint.
- `success`, `info`, `warning`, `danger` only say a state: an icon or a tint with dark words. Never orange words on orange.
- A colour that means nothing (another tile colour per list) goes.

**The White Rule.** Cards stay white. No tints taken from puzzle pictures (Jan, 2026-12-22: "i do not like so many different
colors"). The one place a picture's colours may spill is the glow of The Lift Rule.

## Typography

**The Six Sizes Rule.** Rubik in six sizes, and the pill. `title` once per page, and for the one big number. `heading` for
sections and cards. `body` for sentences and fields, `row` for lists and buttons (names 500), `meta` for the second line,
`tiny` for dates and axis labels. Unsure between two: the smaller one, heavier. Numbers use tabular figures.

**The Full Name Rule.** Names of players, puzzles, brands and events, and piece counts, wrap; they never end in "…". No room?
Say something shorter that is whole: "Used at 2 competitions" instead of half a name.

**The Plain Heading Rule.** Sentence case, no small label above it, no icon beside it. No capitals for style.

## Layout

**The Three Distances Rule.** `inside` a group, `between` neighbours, `section` between sections. `hair` and `row` are for the
inside of a row, `chapter` for long pages. No other gaps.

**The One Notice Rule.** At most one banner, hint or promotion above the content. The next one waits its turn.

**The Free View Rule.** At most one floating thing, and it never covers data: the list ends above it.

- Order on a phone: title, answer, main action, choices, list, the rest. Help stands last or folds.
- Wide screens restructure: a side column, or two columns that both have content. Forms stay within 39rem, prose within 70
  characters. Never force equal heights.
- A section's heading and choices stand on the page, only its content is in the card.

## Elevation & Depth

**The Lift Rule.** A card lifts softly off the page: a close shadow plus a wide faint one below, always our dark blue. Only the
picture of a big moment has a glow: the picture itself, blurred behind it, over a faint dark blue shadow so a white box stands
out too. Never around the card, never in a small row; no picture, no glow.

**The One Box Rule.** A white card with the soft shadow (`$box-shadow-sm`) and at most a hairline edge; inside it nothing is
boxed again except fields and grey tiles. No coloured frames. Buttons have no shadow. Menus, sheets and dialogs:
`$box-shadow-lg`.

## Shapes

Four corners: `control` (fields, tiles, pictures), `card`, `sheet`, `pill` (buttons, search, chips, switches, pills). Avatars are round.

## Components

**The Big Moment Rule.** A list of equals is dull. What is worth a look (a record, a personal best, a photo) gets the
big picture; everything else stays one compact line. The order stays newest first.
A fastest time is a big moment only from `FeedWeight::MIN_SOLVERS_RECORD` puzzlers on.
A personal best (`pb_previous`: their fastest solo time at that piece count) always is. The viewer's own time is on the card.

**The Icon Rule.** One icon, one meaning, on every page (dictionary: `docs/design-system/icons.md`). Three looks: *off* = line
with soft coral, *on* = solid `icon-on` with white inner lines, *line* = plain, for what only tells something. "On" always has
a second sign (a tick, an edge, a changed word). A heart or a star without a word is empty when off. The word stays beside an
icon unless everybody knows it. 24 px where the icon is what you recognise: some of us see badly.

**The Puzzle Line Rule.** Picture, name, pieces and brand, then one line of facts with icons (time, solves). Difficulty sits on
the picture's lower corner, solved or the wishlist heart on the upper one. No difficulty for people without a membership.

**The Offer Rule.** An offer is the puzzle line with its price, the seller's words, and the seller below: face, name, rating, Message.

**The Player Card Rule.** Tap a player anywhere: the same card, and the name links to the profile. What you share ("23 puzzles
you've both solved") and shortcuts, never best times side by side. The rating page shows the rating and its history in it.

**The Result Line Rule.** Our signature: the picture left in its own proportions (56-64 px), the name,
one `meta` line of facts, the time right in `ink`. Pills stand under the name, at most three. The whole line opens; other
actions wait behind one grey ⋯. Rankings put the place first and the player's face where the picture is.

**The One Button Rule.** One solid coral button per screen, for what most people came to do. The others are white with a grey
edge, dark words and at most a coral icon; the quietest is plain text. Round ends, room left and right, always one row: what does
not fit on a phone is a round button with only its icon. 44 px to touch (48 on Android). The label says what happens.

**The One Look Per Choice Rule.** *One of a few* (Solo / Pair / Team, Week / Month): a grey track; the chosen one is a white
plate with a coral edge and a soft shadow, on Android tinted in Material's joined shape. An icon above the word where one helps
(solo, pair, team), never for periods. *Sister pages*: underlined tabs. *Many options*: a select or a sheet.

**The Filter Rule.** The same everywhere: search on top (with the scanner where people look for a puzzle), under it one row of pills,
"Filters" first, the order at the right of the count. A pill with a value is tinted and says it. On a phone "Filters" opens a sheet:
short choices open, long ones as a line. A computer shows the same row. Kept on Back, empty on a fresh visit.

**The Glass Rule.** Locked for members: made-up shapes, blurred, the words and one button below. Never real data behind it, never
numbers one could read. In small places a lock and "Members". A person's own true count in plain words may invite.

**The Tap To Change Rule.** What a puzzle is to you (solved, wishlist, collection, for sale) are round toggles under its name. They
change at once, with Undo.

- **Pills** say what a thing is, in one or two words (`docs/features/result-badges.md`). What it is *to you* (solved, on your
  wishlist) is one grey line with icons, never a row of coloured pills.
- **Fields.** Label above. Mark what is optional, not what is required. A hint only where people really go wrong; the error
  says what to do. Rare fields fold behind "More details".
- **Numbers** come with a comparison (last month, the median). **Charts:** you in coral, others grey-blue, labels on the chart.
- **Tables:** a small grey head, dividers, no stripes.
- **Empty, loading, error, locked:** say what will be here and offer the one step. A placeholder has the final height. One lock per section.
- **Motion:** 150-250 ms, only to show a change. The celebration belongs to the moment after a finished puzzle.
- **Apps:** the shells draw the bars, Back and search. Never a web copy of a native part.

## Do's and Don'ts

### Do:

- **Do** take something away before you add something.
- **Do** change a shared part for every page at once, never on one page only.
- **Do** design with real content: long German, two names, no photo, no results yet, 500 results.
- **Do** write like a friend who puzzles: short, warm, never blaming.

### Don't:

- **Don't** ship a visible change Jan has not seen before and after.
- **Don't** lose what helped people on the old page.
- **Don't** build a page of equal cards with icon, heading and sentence.
- **Don't** decorate with gradients, glow (except The Lift Rule), glass, blobs, 3D props or jigsaw patterns.
- **Don't** explain a control; make it clear.
- **Don't** shrink type to fit; cut words.

**Own worlds:** stage displays, picture editors, Puzzled, badges and printed sheets have their own look. E-mails follow the
colours.
