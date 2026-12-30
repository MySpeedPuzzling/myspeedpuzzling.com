---
name: MySpeedPuzzling
description: Quiet white screens where the puzzle picture and the time stand out, and one coral shows what to do
colors:
  coral: "#fe696a"
  coral-hover: "#fe4042"
  coral-ink: "#c7393b"
  coral-ink-hover: "#a02d2f"
  coral-tint: "#ffeded"
  icon-on: "#ee5253"
  ink: "#2b3445"
  text: "#4b566b"
  quiet: "#7d879c"
  soft: "#5b6478"
  line: "#e3e9ef"
  edge: "#cfd7e2"
  field-edge: "#858fa3"
  pale: "#aeb4be"
  progress-fill: "#6b768c"
  ground: "#f3f5f9"
  white: "#ffffff"
  on-dark: "#ffb3b3"
  on-dark-success: "#7fe3b8"
  success: "#42d697"
  info: "#69b3fe"
  info-ink: "#0f65bd"
  warning: "#fea569"
  warning-ink: "#aa4d0e"
  info-tint: "#e8f2ff"
  warning-tint: "#fff1e6"
  danger-ink: "#b92740"
  success-ink: "#17714a"
  success-tint: "#e7f7f0"
  success-button: "#1a8558"
  danger-button: "#c8213f"
  danger: "#f34770"
  less: "#a8393b"
  difficulty-average: "#a88f00"
typography:
  title:
    fontFamily: "Rubik, sans-serif"
    fontSize: "1.375rem"
    fontWeight: 500
    lineHeight: 1.2
  title-wide:
    fontFamily: "Rubik, sans-serif"
    fontSize: "1.5625rem"
    fontWeight: 500
    lineHeight: 1.2
  window-title:
    fontFamily: "Rubik, sans-serif"
    fontSize: "1.25rem"
    fontWeight: 500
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
  number:
    fontFamily: "Rubik, sans-serif"
    fontSize: "1.0625rem"
    fontWeight: 500
  number-big:
    fontFamily: "Rubik, sans-serif"
    fontSize: "1.625rem"
    fontWeight: 500
  control:
    fontFamily: "Rubik, sans-serif"
    fontSize: "0.875rem"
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
  small: "6px"
  control: "8px"
  field: "10px"
  search: "12px"
  card: "14px"
  card-big: "16px"
  sheet: "20px"
  sheet-app: "28px"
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
    padding: "0 1.375rem"
  button-secondary:
    backgroundColor: "{colors.white}"
    textColor: "{colors.ink}"
    typography: "{typography.row}"
    rounded: "{rounded.pill}"
    padding: "0 1.375rem"
  card:
    backgroundColor: "{colors.white}"
    rounded: "{rounded.card}"
    padding: "1.25rem"
  switch:
    backgroundColor: "{colors.ground}"
    textColor: "{colors.text}"
    typography: "{typography.control}"
    rounded: "{rounded.pill}"
---

# Design System: MySpeedPuzzling

## Overview

**Creative North Star: "One glance, one tap"**

A puzzler opens a screen with one question: how fast was I, what do I solve next, is this puzzle good? One glance answers
it, one tap does the next thing. Whatever does neither moves lower, folds away or goes.

The look follows: a quiet white page, dark words, air between groups and little inside them. The puzzle picture and the
time stand out. Most of the site is built this way. Still waiting: the menu, the rest of the profile, and until March 2027 the
organisers' pages and the online events. A page that waits moves here when we work on it, and only after Jan has seen it
([page-review.md](docs/design-system/page-review.md)). **Copy from:** Settings, Statistics; the order and density of the Home feed.

**How to use this page.** It says what is always so and what never. **Before you touch a component, read its page:** the sizes, the
states, the exceptions and what each platform does stand there, not here. The arrow at the end of a rule leads to it, all pages are in
[docs/design-system/README.md](docs/design-system/README.md). Why, and what was turned down: [decisions.md](docs/design-system/decisions.md).

**Not decided yet:** how "Add event" explains an event, a series and a league ([the list](docs/design-system/decisions.md#not-decided-yet)).
Nothing below decides it; it keeps today's look.

**The Familiar Rule.** People know our pages by heart. The names, the order and the places of the main things stay, unless
one sentence says what gets easier. Calm a page down; do not reinvent it.

**The One Question Rule.** Write down the question the screen answers. The answer is in the first phone screen (390 x 700),
above everything that explains, advertises or configures.

**The Say It Once Rule.** One fact, one control, one place per screen.

## Colors

**The Coral Points Rule.** Coral has four jobs: the main action and links, what is selected, *you* among others (your row, your bar,
your time), and a small icon that leads a row or a button or marks a win. Never on table heads, ⋯ buttons, plain numbers or frames.
Never dark text on coral, never a new red.

- `coral`: a ground under white words, a line, an icon. `coral-hover`: a coral button under the mouse and pressed.
- `coral-ink`: small coral words and links, on white and on `coral-tint`. `coral-ink-hover`: a link under the mouse.
- `icon-on`: only the solid fill of an icon that is on, never a button, a word or a frame.
- `ink`: titles, names, numbers. `text`: sentences. `soft`: the second line and every other grey word.
- `quiet`: icons, ⋯, lines and what is switched off, never words (`PaleGreyWordsGuardTest`).
- `line`: between rows and parts. `edge`: around a white button or a pill. `field-edge`: around a field, darker, so an empty one is seen.
- `pale`: a pill's edge under the mouse, a dashed line, a choice that is not possible now. Never words one has to read.
- `progress-fill`: the filled part of a bar that is not about you.
- `success`, `info`, `warning`, `danger` only say a state: an icon or a tint. Words on a tint are `ink` or that colour's own
  `-ink`, never the colour itself.
- `less`: something went down ("▼ 3"), always with an arrow, a sign or the word. More is `success-ink`.
- `difficulty-average`: the icon of "Average" on white. The other signs of difficulty, the tiers and the medals have colours of
  their own in their style files.
- A colour that means nothing (another tile colour per list) goes.

**The Link Rule.** Two kinds of links, never a third:

- **Leads further:** `coral-ink`, darker under the mouse. This is every link that says nothing else. In running text it has a line
  under it, alone on its line it has none.
- **The quiet link:** dark with a line: a side way beside facts or beside a red link, in a page head, a notice or a hint. Never in
  running text.

A name is neither: people, and puzzles in a row, are `ink` without a line, in a sentence and in a page's head medium (500). A tag, a
button, a tab, the breadcrumb, the footer and "Show all ›" keep their own look. → [links.md](docs/design-system/links.md)

**The White Rule.** Cards stay white. No tints taken from puzzle pictures. The one place a picture's colours may spill is the glow
of The Lift Rule.

## Typography

**The Few Sizes Rule.** Rubik only, in the sizes above. Unsure between two: the smaller one, heavier. Words that do not fit get
fewer, never smaller.

- `title`: a page's name, once (`title-wide` from 768 px). `window-title`: the name of a window and a question.
- `heading`: sections and cards. `body`: sentences, fields and a puzzle's name in a list.
- `row`: other lists and buttons (names 500). `control`: switches and filter pills.
- `meta`: the second line. `tiny`: dates and axis labels. `pill`: result pills.
- `number`: a time or a price. `number-big`: the one of a big moment. Numbers use tabular figures: the numbers themselves, never a whole
  page or a sentence (Rubik then makes brackets as wide as a digit too).

**The Full Name Rule.** Names of players, puzzles, brands and events, and piece counts, wrap; they do not end in "…". Two exceptions: a
puzzle's name in a list stops after three lines, and in a list of times a name may end in "…" where a whole line or column of its own is still
too short. Two names share a line only when both fit whole. No room? Say something shorter that is whole: "Used at 2 competitions"
instead of half a name. → [puzzles-and-results.md](docs/design-system/puzzles-and-results.md#a-list-of-times)

**The Page Title Rule.** A page's name is its one `<h1>`, whole, no icon beside it. At most three quiet buttons with icon and word, the
rest behind ⋯: under the name on a phone, beside it on a computer. Always `_page_head.html.twig`. → [titles.md](docs/design-system/titles.md)

**The Plain Heading Rule.** A section heading: one size (`heading`), sentence case, no small label above it, no icon beside it, at
most one quiet thing on its right ("Show all"). No capitals for style. → [titles.md](docs/design-system/titles.md#the-name-of-a-part)

## Layout

**The Three Distances Rule.** `inside` a group, `between` neighbours, `section` between sections. `hair` and `row` are for the
inside of a row, `chapter` for long pages. Between groups use only these.

**The One Notice Rule.** At most one banner, hint or promotion above the content, right under the title; the most important first, the
next one when it is done. One look: the white card, dark words, only the icon has a colour. → [notices-and-messages.md](docs/design-system/notices-and-messages.md)

**The Edge to Edge Rule.** On a phone (below 576 px) every list runs from one side of the screen to the other: puzzles, results,
times, offers. The rows and the lines between them reach both edges, the content stands 10 px from them. Forms, single cards, notices,
headings and the buttons above a list keep the page's gap, and so does a list in a window or a sheet. Cards that have lines of their own
inside (offers) stand apart by a grey gap instead of a line. → [cards-and-shadows.md](docs/design-system/cards-and-shadows.md#lists-on-a-phone)

**The Free View Rule.** At most one floating thing, and it never covers data: the list ends above it.

- Order on a phone: title, answer, main action, choices, list, the rest. Help stands last or folds.
- Wide screens restructure: a side column, or two columns that both have content. Forms stay within 39rem, prose within 70
  characters. Never force equal heights.
- A section's heading and choices stand on the page, only its content is in the card.

## Elevation & Depth

**The Lift Rule.** A card lifts softly off the page: a close shadow plus a wide faint one below, always our dark blue. Only the picture
of a big moment has a glow, its own colours behind it, never around the card and never under words. Every shadow, ring and bar has a name
in `_variables.scss`, no value is typed in place. → [cards-and-shadows.md](docs/design-system/cards-and-shadows.md#shadows-rings-and-bars)

**The One Box Rule.** A white card with `$shadow-card`, one that has to stand out with `$shadow-card-big`; Bootstrap's `.card` is that card
by itself. → [cards-and-shadows.md](docs/design-system/cards-and-shadows.md)

- Inside it nothing is boxed again except fields, choices and grey tiles (things that belong together, or an example, never one inside
  another). One thing and a plain explanation have no box and no indent.
- No coloured frames and no boxes made by hand. Only a field or a card with an error has a red one.
- A list of people or puzzles is one card, a line between its rows. Option cards on organiser pages stay cards.
- Menus keep today's shadow until they are decided. Buttons have none.

## Shapes

The bigger the part, the rounder:

- `small`: small pictures, tiles and marks inside a row.
- `control`: puzzle pictures; on Android filter pills and the pieces of a switch too.
- `field`: fields, grey tiles, dashed frames. `search`: the search above a list, the from / to fields in the filter sheet.
- `card`: cards, the list behind ⋯ beside its button. `card-big`: a big moment, a members-only panel, windows and questions from 576 px.
- `sheet`: what comes from the bottom of a phone in a browser, and a question there. `sheet-app`: the same in the apps.
- `pill`: buttons, switches, filter pills, labels. Avatars are round.

## Components

**The Made Of Components Rule.** A page is put together only from shared components: one partial and one style file each, used
everywhere, no variant for a single page. One that nobody decided, or that does not fit, keeps today's look until choices are
drawn and Jan picks one; then it changes everywhere at once. Before you design a new one: "How we decide" and "A new component" in
[decisions.md](docs/design-system/decisions.md); its entry there is part of the same change.

### Puzzles, results, people

**The Big Moment Rule.** A list of equals is dull: a fastest time and every personal best get the big picture in its own light, other
finishes stay one compact row. The order stays newest first. → [puzzles-and-results.md](docs/design-system/puzzles-and-results.md#a-big-moment-in-the-feed)

**The Puzzle Line Rule.** Picture, name, pieces and brand, then one line of facts with icons. Difficulty sits on the picture's lower
corner, solved or the wishlist heart on the upper one. No difficulty for people without a membership.
→ [puzzles-and-results.md](docs/design-system/puzzles-and-results.md#a-puzzle-in-a-list)

**The Offer Rule.** An offer is the puzzle line with its price, the seller's words, and the seller below: face, name, rating, Message.
→ [puzzles-and-results.md](docs/design-system/puzzles-and-results.md#a-puzzle-in-a-list)

**The Tap To Change Rule.** What a puzzle is to you (solved, wishlist, collection, sell or lend) are four round toggles under its facts.
Wishlist and collection change at once, with Undo; what Undo could not bring back asks first.
→ [puzzles-and-results.md](docs/design-system/puzzles-and-results.md#what-a-puzzle-is-to-you)

**The Result Line Rule.** Our signature: the picture left in its own proportions, the name, one `meta` line of facts, the time right in
`ink`. The whole line opens; other actions wait behind one grey ⋯. → [puzzles-and-results.md](docs/design-system/puzzles-and-results.md#one-result)

**The List Of Times Rule.** One table for who, how fast, how far behind: two lines on a phone, columns on a computer. The date
is in every row, applause and comments have one place, a fact that does not fit goes on the next line. Your row is pale coral with "You". → [list-of-times.md](docs/features/list-of-times.md)

**The People Of A Result Rule.** Outside of a list, face and name of each are one link, side by side where whole names fit, else under
each other. Their lines are lower than anything else that is tapped, so they read as one team; nothing else may be.
→ [puzzles-and-results.md](docs/design-system/puzzles-and-results.md#the-people-of-one-result)

**The Player Card Rule.** Tap a player anywhere: the same card, and the name links to the profile. What you share and shortcuts, never
best times side by side. → [puzzles-and-results.md](docs/design-system/puzzles-and-results.md#the-player-card)

**The Prediction Rule.** One Solo / Pair / Team switch drives the prediction and the times. The difficulty is said once.
→ [puzzles-and-results.md](docs/design-system/puzzles-and-results.md#predictions-and-charts)

### Buttons, choices, lists

**The One Button Rule.** One solid coral button per screen, for what most people came to do; the others are white with a grey line and dark
words, and a way out that changes nothing is plain words. What deletes is white with `coral-ink` words, never solid red. The label says
what happens, the ends are round, never a shadow. While it works a ring turns beside its words. → [buttons.md](docs/design-system/buttons.md)

**The Focus Rule.** Who uses the keyboard sees where they are: one dark ring with a white gap, the same for everything that can be
pressed, never after a tap or a click, and nothing moves. No part draws a ring of its own.
→ [buttons.md](docs/design-system/buttons.md#the-keyboards-ring)

**The List Rule.** What can be done with a thing stands behind ⋯: every line has its icon and is tall enough for a finger, from the bottom
on a phone, beside its button on a computer. What deletes comes last, after a divider, in `coral-ink`; no other line has a colour.
→ [action-lists.md](docs/design-system/action-lists.md)

**The One Look Per Choice Rule.** *One of a few* (Solo / Pair / Team, Week / Month) is a grey track with the chosen one as a white plate with
a coral edge. *Sister pages* are tabs, *less of a list* is a filter, *many options* are a select or a sheet.
→ [switches-and-tabs.md](docs/design-system/switches-and-tabs.md)

**The Tabs Rule.** A tab leads to a sister page: dark words, a coral line under the open one, no icons. What shows the *same* page in
another way is the switch, right over what it changes; the two never look alike. → [switches-and-tabs.md](docs/design-system/switches-and-tabs.md#tabs)

**The Top Bar Rule.** On a computer and a tablet the site's sections are words with an icon, everything of yours is in *Me* and the rest in *More*. Both
open on hover and on a click, never as a panel from the side, and the open page has its word lit. A word without room stands at the top of *More*.
→ [top-bar.md](docs/design-system/top-bar.md)

**The Phone Bar Rule.** On a phone the website has the apps' five places at the bottom: Home, Puzzles, Add, Community, Me. The bar never
moves, only the keyboard takes it away, and what stands at the end of the screen stands above it.
The ☰ opens the apps' menu in a panel from the left.
→ [phone-bar.md](docs/design-system/phone-bar.md)

**The Shortcuts Rule.** The places that belong to a tab are one row on its first screen, icon above the word, the most used first; it slides
sideways. Not where the computer's top bar has them. → [shortcuts.md](docs/design-system/shortcuts.md)

**The Filter Rule.** The same everywhere: search on top, under it one row of pills, "Filters" first, the order at the right of the count.
A pill with a value is tinted and says it. Kept on Back, empty on a fresh visit. → [filters.md](docs/design-system/filters.md)

**The Fold Rule.** What opens on a tap is a whole line with an arrow at its end that turns up, always `_fold.html.twig`. Several are one list
with lines between them, never a card each. No link or button in the title. → [folds.md](docs/design-system/folds.md)

**The Show More Rule.** Under a list that goes on: a second button that says how many come ("Show 50 more"), under it how many there are;
when everything is shown nothing stands there. A total nobody counted is never said. The way to the whole list on another page is a link
with ›, never a button. → [long-lists.md](docs/design-system/long-lists.md)

**The Page Numbers Rule.** A list whose pages have addresses of their own (the catalogue, photos, a history) ends with "‹ Page 3 of 24 ›",
real links that keep their place from page to page. → [long-lists.md](docs/design-system/long-lists.md#page-numbers)

### Windows, messages, places with nothing

**The Window Rule.** Every window has one frame: from the bottom on a phone, a card in the middle on a computer, its buttons always in
view. A window's own stylesheet sets no corners, shadow or place. → [windows.md](docs/design-system/windows.md)

**The Question Rule.** Before something is gone the website asks in its own small window: the question as the title, what happens
as the text, the button says what it does ("Delete", never "OK"). The apps ask with the system's box. "Leave without saving?" is the
page's own window everywhere, and only over something already saved.
→ [windows.md](docs/design-system/windows.md#questions-before-something-is-gone)

**The Message Rule.** What the site says after you did something stands *at the place* when the thing is on the screen; *floats*, short and
dark, when it left the screen or can be undone; and is *a notice on the page* when it must be read. What floats has a × and goes
with it, with a swipe, and with a tap when it offers nothing to do. Never by colour alone.
→ [notices-and-messages.md](docs/design-system/notices-and-messages.md#messages-after-you-did-something)

**The Loading Rule.** Nothing for the first second, then still grey shapes in the real rows' places, so nothing jumps; after ten seconds, or
when it failed, "Try again". Never a spinner in their place, never a made-up chart. → [loading.md](docs/design-system/loading.md)

**The Nothing Here Rule.** An empty list shows a small two-colour icon, one inviting sentence and one coral button that helps, in the
middle, no card. Never drawn rows or frames: grey shapes only mean "still loading". After a filter or a search the button is "Clear all".
Never the word "empty". → [nothing-here.md](docs/design-system/nothing-here.md)

**The One Thing Page Rule.** A private list, a dead link, an error: a big thin icon, what happened, one sentence what it means for you, one
coral button that helps. No card, no way back. The words blame nobody. → [nothing-here.md](docs/design-system/nothing-here.md#a-page-that-says-one-thing)

**The Glass Rule.** Locked for members: made-up shapes, blurred, the words and one button below. Never real data behind it, never numbers one
could read. One lock per section. → [nothing-here.md](docs/design-system/nothing-here.md#for-members-only)

### Smaller parts

**The Icon Rule.** One icon, one meaning, on every page. Three looks: *off* = line with soft coral, *on* = solid `icon-on`, *line* = plain,
for what only tells something. "On" always has a second sign, and the word stays beside an icon unless everybody knows it.
→ [icons.md](docs/design-system/icons.md)

- **Labels** say what a thing is, in one or two words: a grey line is a fact, a coral line is about you, solid coral is new for you. No
  green, orange or blue; only a result's 1st try and Unboxed keep a colour. → [labels.md](docs/design-system/labels.md)
- **Form fields:** the name above, a white box with a `field-edge` line, a star or "optional" only where a form has both. The error says
  what to do; a refused form shows its topmost mistake by itself. A form ends with the main button, the way out beside or below it and Delete apart; on a page no bar that stays.
  → [forms.md](docs/design-system/forms.md)
- **Numbers** before a list are one white card, yours first on pale coral. → [numbers.md](docs/design-system/numbers.md)
- **Progress** is one bar with its number beside it, coral when it is about you, else grey. → [progress.md](docs/design-system/progress.md)
- **Tables** of facts and numbers are quiet: a grey line of column names, thin lines, no stripes, no hover, no coloured head.
  → [tables.md](docs/design-system/tables.md)
- **Places to go on to** (a brand, a number of pieces) are a plain list with thin lines, never pills. **Charts** keep the look they have.
  → [puzzles-and-results.md](docs/design-system/puzzles-and-results.md#places-to-go-on-to)
- **Motion** (our working rule, nobody picked it yet): 150-300 ms, only to show a change. The celebration belongs to the moment after a finished puzzle.
- **Apps:** the shells draw the bars, Back and search. Never a web copy of a native part.

## Do's and Don'ts

### Do:

- **Do** take something away before you add something.
- **Do** change a shared part for every page at once, never on one page only.
- **Do** design with real content: long German, two names, no photo, no results yet, 500 results.
- **Do** write like a friend who puzzles: short, warm, never blaming.

### Don't:

- **Don't** ship a visible change that is neither one of Jan's picks nor seen by him before and after.
- **Don't** lose what helped people on the old page.
- **Don't** build a page of equal cards with icon, heading and sentence.
- **Don't** decorate: no gradients, blobs, 3D props or jigsaw patterns; glow and glass only as The Lift Rule and The Glass Rule say.
- **Don't** explain a control; make it clear.

**Own worlds:** stage displays, picture editors, Puzzled, badges and printed sheets have their own look. E-mails follow the
colours.
