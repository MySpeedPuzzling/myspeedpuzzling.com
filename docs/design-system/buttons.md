# Buttons and the keyboard's ring

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rules: "The One Button Rule", "The Focus Rule". Why: [decisions](decisions/controls-and-forms.md#buttons-and-what-they-do).

## Which one

| Class | Look | For |
|---|---|---|
| `.btn-primary` | coral, white words | the one main action of the screen |
| `.btn-outline-primary` | white, a grey line (`$edge`), dark words, a coral icon | the second button |
| `.btn-outline-secondary` | the same without coral, the icon has the words' colour | the other buttons; "Cancel" beside another button |
| `.btn-delete` | white, `coral-ink` words | what deletes, turns somebody's work down ("Reject") or takes it back |
| `.btn-quiet` | plain words | the way out that changes nothing ("Not now", "Keep", "Cancel" under the main button), "Select all", "Back to top" |
| `.link-button` | like a link | a word in a sentence or a row that does something; `--quiet`: dark and underlined, what can be done in a row but need not be ("Withdraw", "Not this person") |

- Side by side `.btn-outline-primary` and `.btn-outline-secondary` weigh the same, so a row that needs a leader needs one `.btn-primary`.
- The coral icon must be a direct child of the button. A page with a darker coral of its own sets `--btn-icon` on its root (events,
  organiser).
- What leads to another page ("How the import works") is a link, never `.btn-quiet`. In a form both looks of "Cancel" are the `cancel` of
  `form/_end.html.twig`.
- **Deleting** also means leaving, removing and taking out, when one more press does not bring it back: in a question, and on a page or
  in a window whose own answer it is ("Remove from Wish List").
- On a coral ground the main button is white (`btn-light`), a second one has a white line and white words (`btn-outline-light`).
- The old looks (`btn-link`, the coloured outlines, `btn-accent`) are not used again: `OldButtonGuardTest` holds the places that are left,
  their numbers only fall.

## Size and place

- 44 px high (48 on Android: `html.platform-android`, written by the server), `row` at 500, 1.375rem at both ends (in a title's row on a
  phone .75rem), .375rem between buttons.
- Fully round (`$btn-border-radius: 1.75rem` in `_user-variables.scss`): a pill in every size up to 56 px high, large corners when a long
  label wraps to two lines. No shadow. Joined to a field (`.input-group`) the button keeps the field's corners, a `.btn-group` is round at
  its two ends only.
- Always one row: what does not fit on a phone is a round button with only its icon.
- A button that fits keeps its one line; only one wider than its place (a long German word at 320px) takes a second. Its neighbours
  never squeeze it. If a long label does not fit, its plus goes first.
- **Alone over the whole width** (`w-100`, `.d-grid`) is for a phone. From 576 px such a button takes `.lone-button`: at most 28rem, about
  as wide as on the sign-in pages, and it grows with the letters. It begins where the text begins; on a page whose text stands in the middle it
  gets `mx-auto`. Two that belong together: the class on the box around them. In a window it fills the window.
- **The same in the apps only: `.lone-button-in-apps`**, from 744 px (the smallest iPad held upright; an Android tablet too): "Add a solve" on a
  puzzle's page and "Competition result" in the form of a result. On the website those two keep their width. For a new button take `.lone-button`.
  Small print over the whole page has `.small-print-in-apps` beside it (the line under the MSP Rating, about 75 letters a line).
- **Two answers to one question** ("It is this one", "Not this one"): `.two-answers` around them. A phone has one under the other, from 576 px
  they stand beside each other, as wide as their words, from where the text begins; in a window they stay as on a phone, both as wide as the window; in a card whose text stands in the middle they do too
  (`justify-content-center`). The buttons are its direct children, else they are not as wide as the phone: one form around both, or
  `form="…"` when each sends its own. A no that sends something ("Deny", "Ignore") is a white button, never plain words.
  A form's end has a row of its own ([forms.md](forms.md#the-end-of-a-form)).
- **Only an icon:** `.btn-icon`, a circle of 44 px (48 in the Android app; `.btn-sm` and `.btn-xs` as high as the buttons beside them).
  `.btn-icon-until-sm` / `-until-xl`: a circle only below that width, where the word is hidden; `.btn-icon-md-until-xxl`: only between the
  two. Only the stopwatch and ⋯ go without a word, always with an `aria-label`.
- **The small button's words** (`.btn-xs`) are 12 px at normal letters on every width and grow with the reader's own beyond that (mixin
  `px-that-grows`, also the number between − and + in "Your copy"). A size in plain px stays small for somebody who needs large letters.
- **A button's height is a `min-height`**, never a `height`: "Message" on an offer is 36 px at normal letters and higher with large ones. A
  search field beside a button is as high as the button (`.directory-search`).
- **A small button to touch** (`.btn-hit` beside `.btn-sm` / `.btn-xs`): 44 px to hit (48 in the Android app) around what is drawn smaller.
  `.btn-quiet`, `.link-button` and "‹ Back to …" (`.btn-back`) have it already. A row of such buttons that can wrap has
  `.btn-hit-row` around it: its lines stand just far enough apart (9 px, 13 px in the Android app) that no two hit areas overlap.
- **Two parts in a button's words** (`.btn-facts` around two spans, "Continue to payment · €6.00 / month"): the style draws the dot between
  them, and none when they stand on two lines.

## States

| | Coral | White with a coral icon | White without coral | Deleting |
|---|---|---|---|---|
| under the mouse, pressed, chosen | `coral-hover` | coral, white words and icon | `ground` | `coral-tint`, a `coral-ink` line |
| its list is open | | stays white | stays white | |
| switched off | paler | paler | paler | paler |

## While it works

A ring turns in the pressed button when the answer takes longer than .4 s. The words stay and nothing moves, so the button keeps its
width and its colour. A second press sends nothing. Every form of the site has it: `assets/sending.js`, and `assets/button_ring.js` for a
script of its own (`showRing(button)`, `hideRing(button)`; `atMost` where nobody says when it is done). A template adds nothing.

- **Where the ring stands:** in the place of the icon; without one left of the words, as high as they are, or 14 px in the padding of a
  narrow button. Where that does not fit (a small button, one with only its icon) in the middle, in place of the words.
- **How it looks:** the colour of what it replaces or stands beside; alone on a white button `$primary-ink`. A line of 2 px, 3 px with the
  largest letters.
- It stays until the next page is there. A refused form gives the button back as it was. Back never brings a turning ring, and it
  stops when somebody answers "Leave without saving?" with staying. A form on its way asks nobody.
- **No connection:** "Not sent, no connection. Your words are still here." floats at the bottom, without the second sentence where nothing was
  typed. When the connection drops on the way nobody knows: "The connection dropped. Check if it worked."
- A screen reader hears "Loading" once, or what `data-working-words` on the button says ("Signing in…"). With less motion the ring turns all
  the same: it is the only sign that something is still happening.
- In the apps also a button that opens a file or a page in the phone's browser, and Share, for 3 s: the app does not say when it is done.
- **Saving a result** draws the same ring itself (`submit_prevention_controller.js`: it also waits for photos and sends a lost save once
  more). How far the photos are stands in a line above Save, whose room is always there: `.save-progress`.
- **"Show more", "139 more" and the gap of a leaderboard** have the same ring left of the words, or in the place of their ⋯ or arrow; the button
  does not grow (`.show-more-ring`, only hidden and shown; in the gap among one puzzle's times the stylesheet draws it). After ten seconds "This takes
  longer than usual. Try again" stands under it, also for a list a script brings: `assets/show_more_late.js`; such a script stops its request when
  it hears `show-more:again`. The boards whose buttons send a form (Records, Level, Achievements, Karma) need nothing of their own:
  `assets/sending.js` stops the form, and only then the button is pressed once more, so no row comes twice. A link that brings the rows into a
  frame needs nothing either (`assets/frame_more.js`): ring, ten seconds, a second tap asks nothing, and when no rows come "This did not load. Try
  again" under the button, never "Content missing" in the place of the list. The words come into view when the button is seen. A quiet line that brings more ("Show earlier comments", "Show more"
  among those who applauded) has the attribute `data-brings-more`, the same words and a small ring behind its last word; nothing moves for it. Home's
  feed loads by itself; its "Show more" (a page that failed or took 15 seconds, or the web past a week) has the ring and the same words after a
  tap (`home_feed_controller.js`). The apps
  keep no copy for Back of a page whose ring turns (`BUSY` in `assets/native_page_cache.js`); the website keeps none at all.
- **Without it:** what shows by itself that it works (the round switches of a puzzle turn at once), any other action of a Live Component, online events' pages until after 28 February, and for good the results desk, the participants sheet and the round stopwatch.

## How many

One coral button per screen. A message with a button (a notice, an empty list, a page that says one thing) has one, and at most
one quiet underlined way beside it. Two coral ones only for one and the same step. An event's "Registration" at the top only leads
down to the card, where "Register" does it.

## Pages that keep their own

The page of an online round and its stage (`.compete`, `.online-stage`, `.online-stage-leave`): round corners only. Size, padding, weight,
place and colours stay as walked, also in the Android app (`$btn-kept` in `components/_buttons.scss`).

## The keyboard's ring

2px in `ink` with 2px between it and the part, the same for every button, pill, switch, ×, link, fold and card that can be pressed.

- The 2px are white around a button, so it is seen on coral and on a photo; a white button has a white line outside as well; on a dark
  ground (footer, the picture viewer) the line itself is white.
- Inside where it would be cut off or lie over a neighbour: a line of a list, a row that is one link, ⋯ on a card, the ×.
- It follows the part's own corners, 4px where the part has none.
- A field keeps its edge. The clap and the comment under a result have no ring, they turn coral.
- Links, buttons and folds have it by themselves (`components/_buttons.scss`). A part that needs it elsewhere takes `@include focus-ring`
  (`$inside: true` where it would be cut off) or `focus-ring-white` for what can stand on coral or on a photo (`_mixins.scss`), in
  `:focus-visible` only. It is a real `outline`, so nothing moves and it stays in the high contrast colours of Windows.
- Never after a tap: a window or list that opens or closes moves the focus by `giveFocus()` (`assets/give_focus.js`), never by a bare
  `focus()`, which Safari takes for the keyboard's. The focus goes there for everybody, a screen reader needs it.
- Never around what is only read: a line, a notice or a heading that only a script can give the focus to (`tabindex="-1"`), so that a
  screen reader reads it. One rule takes the browser's own box away there (`$focus-no-control` in `components/_buttons.scss`); a part
  needs no `outline: 0` of its own. A row that shows where the list goes on draws its ring itself.
- The pages of a live online round, the displays, the Results desk and the participants sheet follow in March 2027 (`docs/TODO.md`):
  `.links-as-before` and `.desk-as-before` on the page's body.
