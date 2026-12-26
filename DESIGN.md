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
(`docs/design-system/page-review.md`). **Copy from:** Settings, Statistics; the order and density of the Home feed. The
components are picks from the design lab, motion is our working rule. This page says what; why, and what was turned down, is in
[`docs/design-system/decisions.md`](docs/design-system/decisions.md).

**Not decided yet:** the menu, the Me page, the top and bottom bar, and a few more (the list is at the end of
[`decisions.md`](docs/design-system/decisions.md#not-decided-yet)). Nothing below decides them; they keep today's look.

**The Familiar Rule.** People know our pages by heart. The names, the order and the places of the main things stay, unless
one sentence says what gets easier. Calm a page down; do not reinvent it.

**The One Question Rule.** Write down the question the screen answers. The answer is in the first phone screen (390 x 700),
above everything that explains, advertises or configures.

**The Say It Once Rule.** One fact, one control, one place per screen.

## Colors

**The Coral Points Rule.** Coral has four jobs: the main action and links, what is selected, *you* among others (your row,
your bar, your time), and a small icon that leads a row or a button or marks a win. Never on table heads, ⋯ buttons, plain numbers or frames.

- White on `coral`; small coral words that tell something are `coral-ink`, on white and on `coral-tint`. Never dark text on coral, never a new red.
- `coral-hover` is a coral button under the mouse and pressed, `coral-ink-hover` a link under the mouse.
- `icon-on` is only the solid fill of an icon that is on (The Icon Rule), never a button, a word or a frame.
- `ink`: titles, names, numbers. `text`: sentences. `soft`: the second line and every other grey word. `quiet`: icons, ⋯,
  lines and what is switched off, never words (`PaleGreyWordsGuardTest`).
- `line`: between rows and parts. `edge`: around a white button or a pill. `field-edge`: around a field, darker, so an empty one is seen.
  `pale`: a pill's edge under the mouse, a dashed line, a choice that is not possible now. Never words one has to read.
- `progress-fill`: the filled part of a bar that is not about you.
- `success`, `info`, `warning`, `danger` only say a state: an icon or a tint. Words on a tint are `ink`
  or that colour's own `-ink`, never the colour itself.
- `less`: something went down ("▼ 3"), always with an arrow, a sign or the word. More is `success-ink`.
- `difficulty-average`: the icon of "Average" on white. The other signs of difficulty, the tiers and the medals have
  colours of their own in their style files.
- A colour that means nothing (another tile colour per list) goes.

**The Link Rule.** Two kinds of links, never a third:

- **Leads further:** `coral-ink`, darker under the mouse. This is every link that says nothing else (`$link-color`, never typed
  again). In running text it has a line under it, by itself (`_links.scss`); alone on its line it has none and gets
  `text-decoration-none`. Words outside a paragraph that stand in a sentence give theirs `link-underline`.
- **The quiet link:** dark with a line: a side way beside facts or beside a red link, in a page head, a notice or a hint ("Puzzle
  page" in a round, "Used at", "Report gallery"). Never in running text. The part it stands in does it, or `.link-button--quiet`.

A name is neither: people, and puzzles in a row, are `ink` without a line (the flag or face beside it says it is a person), in a
sentence and in a page's head medium (500), so it is seen among grey words. `player_card()` does it, a name without a card gets
`name-link`. A tag, a button, a tab, the breadcrumb, the footer and "Show all ›" keep their own look.

**The White Rule.** Cards stay white. No tints taken from puzzle pictures. The one place a picture's colours may spill is the glow
of The Lift Rule.

## Typography

**The Few Sizes Rule.** Rubik only, in the sizes above. Unsure between two: the smaller one, heavier. Words that do not fit get
fewer, never smaller.

- `title`: a page's name, once (`title-wide` from 768 px). `window-title`: the name of a window and a question.
- `heading`: sections and cards. `body`: sentences, fields and a puzzle's name in a list.
- `row`: other lists and buttons (names 500). `control`: switches and filter pills.
- `meta`: the second line. `tiny`: dates and axis labels. `pill`: result pills.
- `number`: a time or a price. `number-big`: the one of a big moment.
- Numbers use tabular figures: the numbers themselves, never a whole page or a sentence (Rubik then makes brackets as wide as a
  digit too).

**The Full Name Rule.** Names of players, puzzles, brands and events, and piece counts, wrap; they do not end in "…". Only a
puzzle's name in a list stops after three lines, and its page says it whole. In a list of times a
name may end in "…" in two cases only: it is alone on its line and still longer than that, or it stands in a computer's one-line row
and is longer than its column (22 letters fit). Two names share a line only when both fit whole. No room? Say something shorter that is whole: "Used at 2 competitions" instead of half a name.

**The Page Title Rule.** A page's name is its one `<h1>`, whole, no icon beside it. Always `templates/_page_head.html.twig` (how to
use it: `docs/design-system/README.md` "A page's title").

- Its buttons: on phones a row of their own below it, on a computer beside it. Icon + word, quiet, at most three, the most used
  first, the rest behind ⋯. Where the words do not fit, the last button becomes round.
- One more button may stand in the title's own line on a phone, when it leads to the reader's own things and a row of its own would
  only push the list down: "Manage my offers" on the marketplace.
- What else belongs to the name is small: a state (BETA, New, Default) right after it, facts (whose, how many, Private / Public) on
  one line under it.
- A sentence or two under it has the size of normal words and at most about 65 characters in a line.

**The Plain Heading Rule.** A section heading: one size (`heading`), sentence case, no small label above it, no icon beside it, at
most one quiet thing on its right ("Show all"). No capitals for style. `templates/_part_head.html.twig`.

## Layout

**The Three Distances Rule.** `inside` a group, `between` neighbours, `section` between sections. `hair` and `row` are for the
inside of a row, `chapter` for long pages. Between groups use only these.

**The One Notice Rule.** At most one banner, hint or promotion above the content, right under the title. Floating messages do not
count. The most important first, the next one when it is done: what doesn't work, what waits for you, tips and offers. The answer
to what you just did goes before them for that one view; "Confirm your e-mail" gives way to a page's own trouble.
On Home and on the own profile: one notice, and in its season one card under it (the month's or Puzzled, never both).

- One look, `_notice.html.twig`: the white card, dark words, only the icon on its round plate has a colour. In a card or a form it
  is `ground` without a shadow. Its button is white; only where it is the screen's one step ("Try again") it is coral (a second
  way beside it: The One Button Rule). On a computer they stand on the right, in a narrow column under the words, below 360 px
  they start under the icon. The icon stays with the first lines, however tall the card gets.
- In a window what does not work or was refused stands first, right under the head: above the buttons a tall window would hide it.
  A hint about one field or choice stays at that field.
- A page only its team can open yet (a draft, a preview) says so in this notice, `waiting` with the crossed-out eye. It stands
  above the trail, not under the title: everything under it is what visitors will see. Publish is its
  coral button, the way on or back the underlined link.
- One that is a part of the page with a name of its own (Marketplace and partners on an event's page) gives its title a level
  (`heading`) and has more words, never a colour or a frame of its own.
- Only a tip or an offer can be closed (×). The others go away when it is done. One exception (`close`): what the page said about
  the last step where one goes on working in the same place without a reload ("Scan many boxes").
- How a page stands right now ("Only the people you chose see this page.") is no notice but a quiet line under its name, with at
  most one underlined way to change it: `_status_line.html.twig`.

**The Edge to Edge Rule.** On a phone (below 576 px) every list runs from one side of the screen to the other: puzzles, results,
times, offers. The rows and the lines between them reach both edges, the content stands 10 px from them, a small disc on a
picture may hang out into that room. Forms, single cards, notices, headings and the buttons above a list keep the page's gap, and
so does a list in a window or a sheet. Cards that have lines of their own inside (offers) stand apart by a grey gap instead of a
line. In code: the mixin `list-edge-to-edge` (`assets/styles/_mixins.scss`; the gap is its `$gap`), never margins of a list's own.

**The Free View Rule.** At most one floating thing, and it never covers data: the list ends above it.

- Order on a phone: title, answer, main action, choices, list, the rest. Help stands last or folds.
- Wide screens restructure: a side column, or two columns that both have content. Forms stay within 39rem, prose within 70
  characters. Never force equal heights.
- A section's heading and choices stand on the page, only its content is in the card.

## Elevation & Depth

**The Lift Rule.** A card lifts softly off the page: a close shadow plus a wide faint one below, always our dark blue. Only the
picture of a big moment has a glow: the picture itself, blurred behind it, over a faint dark blue shadow so a white box stands
out too. Never around the card, never in a small row; no picture, no glow. The light
never lies under words: it has faded out before the first line below or beside the picture.

Smaller things have their own name in `_variables.scss`: `$shadow-picture`, `$shadow-disc`, `$shadow-pill`, `$ring-white`, `$line-chosen`,
`$ring-chosen`, `$bar-coral` and a few more; when to use which: `docs/design-system/README.md` "Shadows, rings and bars". No value typed in place.

**The One Box Rule.** A white card with `$shadow-card`, one that has to stand out with `$shadow-card-big`. Bootstrap's `.card` is that
card by itself (`docs/design-system/README.md` "Cards").

- Inside it nothing is boxed again except fields, choices and grey tiles (`.grey-tile`: things that belong together, or an example,
  never one inside another). One thing and a plain explanation have no box and no indent.
- No coloured frames and no boxes made by hand (`CardFrameGuardTest`). A field or a card with an error keeps its red frame.
- A list of people or puzzles is one card, a line between its rows. Option cards on organiser pages stay cards.
- Windows have `$shadow-window`, from the bottom `$shadow-sheet`. Menus keep today's shadow until they are decided. Buttons have none
  (The One Button Rule).

## Shapes

The bigger the part, the rounder:

- `small`: small pictures, tiles and marks inside a row.
- `control`: puzzle pictures; on Android filter pills and the pieces of a switch too.
- `field`: fields, grey tiles, dashed frames.
- `search`: the search above a list, and the from / to fields in the filter sheet.
- `card`: cards, and the list behind ⋯ beside its button.
- `card-big`: a big moment, a members-only panel, windows and questions from 576 px.
- `sheet`: what comes from the bottom of a phone in a browser, and a question there. `sheet-app`: the same in the apps.
- `pill`: buttons, switches, filter pills, labels. Avatars are round. A switch with icons has its own two (The One Look Per Choice Rule).

## Components

**The Made Of Components Rule.** A page is put together only from shared components: one partial and one style file each, used
everywhere, no variant for a single page. One that nobody decided, or that does not fit, keeps today's look until choices are
drawn and Jan picks one; then it changes everywhere at once. Before you design a new one: "How we decide" and "A new component" in
[`docs/design-system/decisions.md`](docs/design-system/decisions.md); its entry there is part of the same change.

**The Big Moment Rule.** A list of equals is dull. A fastest time (from `FeedWeight::MIN_SOLVERS_RECORD` puzzlers on) and every
personal best (`pb_previous`: their fastest solo time at that piece count) get the big picture in its own light; other finishes stay
one compact row. A finish with photos shows its photos, without the glow. The order stays newest first. The viewer's own time
is on the card.

**The Icon Rule.** One icon, one meaning, on every page (dictionary: `docs/design-system/icons.md`). Three looks: *off* = line
with soft coral, *on* = solid `icon-on` with white inner lines, *line* = plain, for what only tells something. "On" always has
a second sign (a tick, an edge, a changed word). A heart or a star without a word is empty when off. The word stays beside an
icon unless everybody knows it. 24 px where the icon is what you recognise, so it helps people with poor sight.

**The Puzzle Line Rule.** Picture, name, pieces and brand, then one line of facts with icons (time, solves). Difficulty sits on
the picture's lower corner, solved or the wishlist heart on the upper one. No difficulty for people without a membership.

**The Offer Rule.** An offer is the puzzle line with its price, the seller's words, and the seller below: face, name, rating, Message.

**The Player Card Rule.** Tap a player anywhere: the same card, and the name links to the profile. What you share ("23 puzzles
you've both solved") and shortcuts, never best times side by side. The rating page shows the rating and its history in it.

**The People Of A Result Rule.** The names of the people of one result, outside of a list (`lb-people`): face and name are one
link, `ink`, medium weight, side by side where whole names fit, else under each other; a long one goes on on the next line. Their
lines are 36 px high (40 in the Android app) without a gap, so they read as one team. That is less than the 44 (48) of everything
else that is tapped, and only for these names and the quiet "Team page" right under them: not for buttons, switches, choices or
rows that are tapped as a whole.

**The Result Line Rule.** Our signature: the picture left in its own proportions (56-64 px), the name,
one `meta` line of facts, the time right in `ink`. Pills stand under the name. The whole line opens; other
actions wait behind one grey ⋯. Rankings put the place first and the player's face where the picture is.

**The List Of Times Rule.** One table for who, how fast, how far behind (`templates/times/`, `docs/features/list-of-times.md`): two
lines on a phone, columns on a computer, whose names stay under the menu. The crown = behind the fastest, the arrow up = behind
the one above. A fact that does not fit is left out whole, the tap on the row has them all. Your row is pale coral with "You".
Places 1 to 3 are gold, silver and bronze on the leaderboards and in a round's results; the cup is for the winner of a round's official
results, whose rows open nothing and so leave nothing out.

**The Prediction Rule.** One Solo / Pair / Team switch drives the prediction and the times. The difficulty is said once.

**The One Button Rule.** One solid coral button per screen, for what most people came to do. The others are white with an `edge`
line, dark words and at most a coral icon. The label says what happens. Round ends, no shadow, always one row: what does not fit on a
phone is a round button with only its icon. A word in a sentence or a row that does something is a link (`.link-button`).

- **A way out that changes nothing** ("Not now", "Keep", Cancel): plain text under the main button (`.btn-quiet`), white with an
  `edge` line beside another button.
- **A message with a button** (a notice, an empty list, a page that says one thing) has one, and at most one quiet underlined way
  beside it.
- **One exception to one coral button:** two of them for one and the same step. An event's "Registration" at the top only leads down
  to the card, where "Register" does it.
- 44 px high (48 on Android), `row` at 500, 1.375rem at both ends (in a title's row on a phone .75rem), .375rem between buttons.
- Only the stopwatch and ⋯ go without a word, always with an `aria-label`. If a long label does not fit, its plus goes first.
- A button that fits keeps its one line; only one wider than its place (a long German word at 320px) takes a second. Its neighbours
  never squeeze it.
- Under the mouse and pressed the coral one is `coral-hover`, a white one with a coral icon turns coral with white words, a white one
  without coral gets the `ground`, a deleting one a very pale red and a `coral-ink` line. Switched off it is paler. A white one
  stays white while its list is open. Loading: The Loading Rule.
- **A button that deletes,** turns somebody's work down ("Reject") or takes it back is white with `coral-ink` words (`.btn-delete`), never
  solid red: in a question, and on a page or in a window whose own answer it is ("Remove from Wish List"). Also for leaving, removing
  and taking out, when one more press does not bring it back.
- The old looks (`btn-link`, the coloured outlines, `btn-accent`) are not used again: `OldButtonGuardTest` holds the places that are
  left, their numbers only fall.
- On a coral ground the main button is white (`btn-light`), a second one has a white line and white words (`btn-outline-light`).

**The Focus Rule.** Who uses the keyboard sees where they are: a line of 2px in `ink`, 2px away from the part, the same for every
button, pill, switch, ×, link, fold and card that can be pressed. Only for the keyboard, never after a tap or a click. Nothing moves.

- It is seen on every ground: the 2px around a button are white, a white button has a white line outside as well, and on a dark
  ground (footer, the picture viewer) the line itself is white.
- It stands inside where it would be cut off or lie over a neighbour: a line of a list, a row that is one link, ⋯ on a card, the ×.
- It follows the part's own corners. No part draws a ring of its own colour; how: `docs/design-system/README.md` "The keyboard's ring".
- A field keeps its edge. The clap and the comment under a result have no ring, they turn coral.
- The organiser pages and those of a live online round follow in March 2027 (`docs/TODO.md`).

**The Window Rule.** Every window has one frame (`_window.scss`): white, no edge, no line under the title, the page dimmed in our
dark blue. The title is `window-title` in `ink`, the × 44px to hit (Android 48), its cross ends where the text ends.

- Phones, in a browser and in the apps: from the bottom over the whole width, as high as its content, 20px corners at the top
  (28px in the apps). A tall one leaves a strip of the page. Behind the iPhone app's glass menu it goes on in its own white, never
  the dimmed grey, and so does a full-screen window (`sheet-behind-the-menu`). Only a question stays dimmed there, and
  a photo over the whole screen goes on in its black. A grab handle only where a finger can pull
  the window down (the achievement); anywhere else it promises a drag that is not there.
- From 576px: a card in the middle, 16px corners, 1.5rem inside.
- The buttons of a window are always in view: in one that can be taller than the screen they stand in the `.modal-footer` and only
  the fields scroll. That is for windows; on a page the end of a form is never a bar that stays (docs/design-system/forms.md).
  On a phone on its side (`$window-low-screen`) only the title with × stays, the buttons come after the last line.
  A question keeps its buttons in view there too: it has no ×, so a text that ends at its lower edge would show no way out.
  A form folded away in a `<details data-holds-the-form>` takes the buttons with it until it is opened.
- Where only the content scrolls, a line shows under the title as soon as something lies under it, and one above the buttons.
- A window's own stylesheet sets no corners, shadow or place of its own.

**The Show More Rule.** Under a list that goes on: a second button that says how many come ("Show 50 more"), under it "50 of
1891", and "Show all" while the whole list has at most 500 rows. When everything is shown nothing stands there. A total nobody
counted is not said, and never counted for this. In code: `_show_more.html.twig`, however the
list grows.

- On a phone as wide as the page, 48 px high; on a computer as wide as its words, in the middle.
- A short list on a page, whose other rows are here already: a quiet line as wide as the list, "Show 17 more" with an arrow down
  (`_show_rest.html.twig`), no count under it. What is not the rest of that list (a whole table, a second group) is a fold.
- The library's lists have every row in the page: 50 show, "Show all" is offered at any length, and the search, filters, sorts and
  "Select all" take the rows that wait too (`_rows_in_steps.html.twig`). A full box is one row; the words count puzzles.
- After a tap the focus stands on the first new row and nothing scrolls.
- A link to another page that has the whole list: the words and › (`_show_all.html.twig`), at the right of the part's name or under its
  first rows. Words that may need two lines stand on a line of their own, the › right behind the last word (`is-sentence`). Never an
  arrow →, never a button.
- The one exception to "never a button": a row of photos that slides sideways on a phone ends with a tile as large as a photo,
  "Show all" and the number under it (`.rp-tile-all` in `result_photos/_strip.html.twig`), only when there are more photos than the
  row holds and always besides the link in the part's head, never instead of it; on a computer the last photo in the row says "+N".

**The Page Numbers Rule.** A list whose pages have addresses of their own (the catalogue, photos, a history) ends with "‹ Page 3 of 24 ›":
two round arrows of 48 px and the words between them. In code: `_page_numbers.html.twig`.

- An arrow that leads nowhere is not there and its place stays, so nothing moves from page to page. A total nobody counted: as in
  The Show More Rule.
- Brand, piece-count and artist pages also have the quiet links "First" and "Last" from six pages on, never the one to where you are:
  in the same line, on a phone under the arrows.
- Real links with the page's filters. The first page has its plain address, never `?page=1`.

**The Loading Rule.** A part that comes after its page keeps its room and shows nothing for the first second. Then still grey shapes
stand in the real rows' places, never a spinner and never a made-up chart. After ten seconds the last row gives way to "This takes
longer than usual. Try again". A failed load says "This did not load. Try again" at once. In code: `_loading.html.twig` +
`loading_place_controller.js`; the times are `$loading-wait` and `$loading-slow` in `_loading.scss`, for a button's "Saving…" too.

- The shapes are the real rows' own boxes with `ls-bar`, `ls-block` and `ls-face` in them, so nothing jumps. Headings stay above them.
- A window somebody opened (the bell, a player's card, the line-up sheet) shows the shapes from the start: `ls-now` on the place.
- The page's own window (`modal-frame`) opens with its content, or after 300 ms with shapes: a title, three lines, a button and a real
  ×. Until then what was tapped answers: it stays pressed (the whole row, or the button of a menu that closed) and a second tap does
  nothing. No wheel on it. "Try again" after ten seconds drops the first request.
- A screen reader hears one "Loading" and the words after a failure. "Try again" is a button, 44 px (48 px on Android).
- A page from the cache and Back show the content, not the shapes.
- A list somebody filters or sorts keeps its old rows; after the same second they fade to half until the answer is there. No wheel,
  and what is above the list stays as it is. In code: `ls-list` around the rows and their number.

**The Question Rule.** Before something is gone the website asks in its own small window: the question as the title, what happens
as the text, the button says what it does ("Delete", "Block", never "OK"). The apps ask with the system's box.

- 420 px wide with 16px corners; on a phone 20px from both sides with 20px corners, the buttons under each other, Cancel last. No
  ×. Escape and a tap beside it are Cancel. The focus starts on Cancel where something is gone, else on the verb.
- Organiser pages (`organizer/_confirm_dialog.html.twig`) and "Replace a saved result?" (`replace_results_dialog.js`) look the same,
  but the focus always starts on Cancel / "Go back": hosts press Enter fast. "Go back" stands above "Replace", outlined;
  "Replace" always has red words: a saved time is overwritten.
- While it is sent the window stays: a wheel in the button after .4 s, "Close" after 10 s. A lost connection is said in it.
- A question with a count, a small choice or a third answer stays a window of the page and looks the same, in the apps too (28px
  corners there): `_question_window.html.twig`. Three answers stand under each other everywhere: the main one, the other one
  outlined, Cancel. An answer that loses something is never the quiet Cancel ("Discard" is outlined).

**The List Rule.** What can be done with a thing stands behind ⋯ (`action_list/`, `_action-list.scss`): every line has its icon and
is tall enough for a finger, in `ink` with a `text` icon.

- On a phone from the bottom like a window: the thing's picture, name and second line on top (under a page's title its name, over ticked rows how many), × beside them, lines 48px (Android
  52), the page dimmed. A tap beside it only closes it. A long list scrolls, its top stays.
- From 576px beside its button, up to 320px wide: 14px corners, `$shadow-action-list`, lines 38px (44 under a finger), `ground` under the mouse, the page not dimmed.
- What deletes or removes comes last, after a divider, in `coral-ink`, and asks first - unless one tap brings it back (off the Wish List). No other line has a colour of its own, no icon either: one that is on is filled in the same grey.
- *One of many* (the order of a list, the country): no icons, a coral tick before the chosen line, its words in
  medium; a flag stands at the end. A field ("Another country…") is the last line, on a phone the list stands on the keyboard.
- *Whose times* ("Estimates for", "Who's solving?"): one row for both lists (`insights/line_up/_choice_row.html.twig`): faces, the name, how
  often together, a thin line between rows, the coral tick at the end (Android a radio in front). Rows at least 52px; beside its
  button up to 380px wide and 25rem high, then it scrolls.
- *Several can be on* (the columns of a table): the same tick before each one, the words stay normal. The same action for several
  rounds: words only, never a mix.
- Until March 2027 the lists of the organiser pages (`.mng-menu-list`) have this look but open beside the button on a phone too (`docs/TODO.md`). The events page's ⋯ comes from the bottom.
- The button for what can be done with a thing is ⋯, in the Android app ⋮ (`_more_icon.html.twig`, `more_icon.js`), in grey, over a photo white on a
  dark round. Where one thing is chosen it says in words what is chosen, with a small arrow.
- For members only: a lock at the end. A second line under the words and "New" at the end are the only other things in a line. One
  exception: the live event pill has the live dot in the icon's place and the event's time at the end.

**The One Look Per Choice Rule.** *One of a few* (Solo / Pair / Team, Week / Month): a grey track; the chosen one is a white
plate with a coral edge and a soft shadow, on Android tinted in Material's joined shape. An icon above the word where one helps
(solo, pair, team), never for periods.

- Track `ground`, 3px inside. Words only: 40 px high, round ends. With icons: 56 px high, track corners 19px, plate 16px, `meta`
  words, icon 24 px without filling when off.
- Chosen: `$shadow-chosen` and `ink` words. Android: separate pieces 4px apart, corners 8px inside and 20px outside, chosen on
  `coral-tint`. Always `aria-pressed`, `aria-current` or a radio: the edge alone is too faint.

Other choices: *sister pages*: tabs (below). *Many options*: a select or a sheet.

**The Tabs Rule.** A tab leads to a sister page (a player's profile, statistics, calendar; requests you sent and got): `_tabs.html.twig`,
under the page's title. What shows the *same* page in another way is the switch above, right over what it changes; the two never look alike.

- Dark words, a 3px coral line under the open page, 48 px high. Phones: from edge to edge, the row slides, the edge that hides more
  fades, the open tab is brought into view. Android: the line is as wide as the words, round at the top. From 768 px: from the left,
  as wide as the words, which are 1.0625rem there (`row` on a phone).
- A number: grey for how many there are, solid coral only for what waits for you. No icons.
- In the apps a tab takes the page's place, so Back leaves the page.

**The Filter Rule.** The same everywhere (`filters/_bar.html.twig`, `docs/design-system/filters.md`): search on top (with the scanner where
people look for a puzzle), under it one row of pills, "Filters" first, the order at the right of the count. A pill with a value is
tinted and says it. On a phone "Filters" opens a sheet: short choices open, long ones as a line. A computer shows the same row. Kept
on Back, empty on a fresh visit.

- A pill is 36 px high in a 44 px touch area (48 on Android), `control` words, an `edge` line. Chosen ones come right after
  "Filters", on `coral-tint`, each with its own ×. "Filters" counts what is on; "Clear all" stands by the count.
- A page with few filters shows only the pills. Search text is 16 px, or iOS zooms in.

**The One Thing Page Rule.** A private list, a dead link, a used voucher, an error (with its drawing instead of the icon): a big
thin icon, what happened, one sentence what it means for you, one coral button that helps (a way out beside it: The One Button
Rule; `_one_thing.html.twig`). In the middle, no card, no notice box, 460px wide on a computer. A tick is green, a warning orange;
a fact worth keeping (how long a link works) is one small line. The words blame nobody and give nothing away. No way back: the
apps have theirs.

**The Fold Rule.** What opens on a tap is a line of at least 48px, 500, with an arrow at its end that turns up. The whole line opens
it, an open one stays open. No link or button in the title. Always `_fold.html.twig`: a page writes no
`<details>` of its own (what it can do, how wide it is and what is no fold: `docs/design-system/README.md` "Folds").

- Several are one list with lines between them, edge to edge on a phone, never a card each.
- On a computer a page of questions is one column in the middle, and the text around the questions ends where they end.
- A part of a page that folds is the same line, how much is in it quiet before the arrow. Inside a card it is "tell me more".
- A whole card that folds opens by its first line; what it sums up stays seen while closed. Its way out stands beside the line.
- An open line gets the light grey head only in a list of folds that each hold rows of their own (weeks, teams).
- "Tell me more" inside a text: the words with the arrow right behind them, 44px high, never coral. "More" becomes "Less" while it is
  open, a question keeps its words.

**The Nothing Here Rule.** An empty list shows what it will be: a faint drawing of its rows that fades out, over its end one
sentence, one coral button that helps (a way out beside it: The One Button Rule). Dashed frames that stand still, never filled
shapes: those say "still loading". The words invite ("Which puzzle would you love to have?"), they never say "empty". Somebody
else's list says one sentence, no button. Where other lists follow on the same page the drawing is one row (`short`).
`_nothing_here.html.twig`.

A filter or a search that leaves nothing says so with one row only, so the button stays above the keyboard: "Nobody fits all
3 filters" with "Clear all" (the filters, never the typed words or the order), "Nothing found for “…”" with one hint and the way
back. Both at once: "Clear all", and "Clear the search" underlined. `_nothing_found.html.twig`.

A small part of a page (comments, photos, a day of the calendar, the bell) says one quiet line with its icon, no drawing, no box:
`_status_line.html.twig`. A link in it only when the way on is not already beside it. A later page
whose entries are all gone says it the same way: "Nothing more here."

**The Glass Rule.** Locked for members: made-up shapes, blurred, the words and one button below. Never real data behind it, never
numbers one could read. One lock per section; in small places a lock and "Members". A person's own true count in plain words may invite.
Use `members_only/_glass.html.twig`, which takes no data (`MembersOnlyCanaryTest`).

**The Message Rule.** What the site says after you did something has three kinds:

- *At the place*, when the thing is on the screen: a line beside or under it ("Saved", what is wrong with a field).
- *Floating*, when it left the screen or can be undone: short, `ink` ground, white words, a green tick or a light coral triangle,
  bottom centre. One at a time, one action at most (`on-dark`). It stays 6 s, 10 s with an action or more
  than 60 characters, and waits while touched. A menu, window or sheet opened after it lies over it: it waits underneath with
  its time standing still and stays 4 s more at least.
  `_toast_stream.html.twig`, or `say()` in a script; never a second one built by a page.
- *A notice on the page*, when it must be read: money, the account, a page that is not there, anything over 120 characters.

Nothing floats on a page used live during a round (compete, stage, studio, control room, screens, watch): `FlashMessageTwigExtension::OLD_LOOK_ROUTES`.
Trouble floats only as "Couldn't save, try again". Never rely on the colour: the icon and the words say it.

**The Tap To Change Rule.** What a puzzle is to you (solved, wishlist, collection, sell or lend) are four round toggles under
its facts. Wishlist and collection change at once, with Undo; what Undo could not bring back (notes, photos, an offer) asks first and is named in the question - on the puzzle page and in the lists (`docs/features/undo.md`).

- **Labels** say what a thing is, in one or two words: for sale, waiting, reserved, private (`_label.html.twig`,
  `docs/design-system/labels.md`). A grey line is a fact, a coral line is about you, solid coral is new for you. No green,
  orange or blue: the word says it and its icon helps. Only a result's 1st try and Unboxed keep a colour
  (`docs/features/result-badges.md`). That you solved a puzzle or wish for it is a mark on the picture's corner in a list, the rest
  of what it is *to you* (in a collection, for sale, lent) a label under its facts. On the puzzle page the round toggles say it, and a
  label only what they do not (ordered, lent, borrowed, a list of your own).
- **Form fields** (`docs/design-system/forms.md`). Name above, a 48px box with a `field-edge` line. Where some fields are needed and some
  are not: a star or the word "optional", and "* Please fill in" once above. Nothing beside a field that already has an answer.
  A hint only where people really go wrong; the error takes its place and says what to do. Rare fields fold behind "More details".
- **The end of a form.** Phone: the main button over the whole width, Cancel below, Delete after a line. Computer: one row on the
  right, Delete alone on the left. No bar that stays, except Back and Continue in "Add an event" and Save in "Choose your rounds".
  The place of Cancel only ever leads away and changes nothing: another answer that sends or saves ("I solved them alone") is a
  white outlined second button, under the main one or left of it.
- **Places to go on to** (a brand, a number of pieces) are a plain list in columns with thin lines (`_place_links.html.twig`): names two on
  a phone and up to four on a computer, the number of puzzles in grey at the right, on a phone under the name in words; numbers of pieces
  three and up to eight. A brand has its logo in a small white circle in front, or its initial on a grey one (`puzzle/_brand_logo.html.twig`).
  Never pills: those tell something or filter.
- **Numbers** before a list are one white card, yours first on pale coral (`_numbers.html.twig`). What they are compared with, and when
  they get a colour: `docs/design-system/numbers.md`. **Charts** keep the look they have
  (`PuzzleTimesChart`): you in red with the word "You", first tries blue, repeats light coral, the median a dashed line.
- **Progress** is one bar with its number beside it in words, coral when it is about you, grey when it is not (`_progress.html.twig`,
  `docs/design-system/progress.md`).
- **Tables** of facts and numbers are the small table (`assets/styles/_small-table.scss`, `docs/design-system/README.md` "Tables"): a
  quiet grey line of column names, thin lines, numbers on the right; no stripes, no hover, no coloured head. On a phone at most
  three columns stand side by side, the others follow under the first two. People's times are The List Of Times.
- **Motion:** 150-300 ms, only to show a change. The celebration belongs to the moment after a finished puzzle.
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
