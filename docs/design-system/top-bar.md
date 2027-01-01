# The computer's top bar

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components) ("The Top Bar Rule"), this page has the sizes,
the lines and the exceptions. Why: [decisions](decisions/controls-and-forms.md#the-computers-top-bar-with-two-menus-more-and-me-menu-27-december).

**Where:** the website from 576 px, so a tablet has the same bar upright and on its side, only shorter. Phones have
[their own](phone-bar.md); the apps keep the header around it, byte for byte (`is_web()`; `DeskBarTest::testTheAppsKeepTheirHeader`).

**Not yet between 576 and 991 px:** the pages of online events, the displays, the Results desk and the participants sheet. Until the events of
February 2027 are over they keep the header of before there (`has-tablet-bar` is missing on their header, `tablet_bar_is_on()`).

**The phone's strip on top** (Feedback, Membership, the languages) fits with larger letters as it is, measured with the browser's own
setting up to twice the size, 320 to 390 px, all six languages: where there is no room its words take a second line. A `font-size` written on
`<html>` shows it too wide, but nobody has that: the rem of a media query follows the setting alone.
Where a browser makes only words larger, no query hears of it: the strip did not wrap and a page of 390 px was 170 px too wide at twice the size.
So on a phone its links may always take a second line, each with its sign, and the languages stay at the end.

**The signs beside the logo** with larger letters: the number of messages and of the bell stays on the bottom of its button, inside the bar, and
grows to 24 px at most (it lay on the page's title). Where a browser makes only words larger (`text-size-adjust`), signs and numbers keep their
size: some signs are letters of an icon font, others drawings, and only the letters grew.

**The whole page enlarged in a phone's browser** leaves a window of fewer pixels (200 % of 390 px: 195). Under 300 px the logo and the ☰ give their
air to the buttons, and sign, face and number get smaller with their button. Under 20 px the arrow at the face goes. A button is 23 px wide in 195 px, that is 46 px on the screen; 16 px in
160 px, 32 px on the screen. The header with the phone bar has fewer buttons: 34 px and 23 px there, 68 px and 45 px on the screen.

| Part | File |
|---|---|
| The words and More | `templates/desk_bar/_words.html.twig` |
| Search, Add, stopwatch, shield; a guest's languages, Sign in, Create an account | `templates/desk_bar/_tools.html.twig` |
| Me | `templates/desk_bar/_me.html.twig` |
| A group, a word that opens, its panel | `templates/desk_bar/_macros.html.twig` |
| The look | `assets/styles/_desk-bar.scss`, before the styles are there `_critical.html.twig` |
| The menus' behaviour | `assets/controllers/desk_menu_controller.js` (`DeskMenuScriptTest`) |
| What is left out when it gets narrow | `templates/desk_bar/_fit.html.twig` (`window.fitDeskBar`) |
| Which word is lit | `src/Value/DeskBarWord.php` |

## What stands in it

Logo · Home, Puzzles, Marketplace, Community, Leaderboards, Events, More · search · Add, stopwatch, (shield), messages, bell · Me.
A guest: … More · search · the language (its sign `lang` and two letters) · Sign in · Create an account.

An address no route knows: nobody knows who is there (`viewer_is_known()`), so a plain Me without a menu stands at the end
(`desk_bar/_me_unknown.html.twig`), the phone bar's address: a player's page, for a guest the sign-in.

- **Me** is everything that is yours, in groups: Your puzzling, Your puzzles, Account; its head opens the profile, its foot
  logs out. **More** is the rest of the site: Discover, Help, Take part, and the languages at its foot.
- **The page you are on** has its word in dark with a coral line under it, its icon filled (`on`), its line in the menu
  `aria-current="page"`. Another player's page belongs to Community, your own to Me. Where a small bar of the page stands under
  this one (a puzzle, a profile), the coral line is that bar's alone.
- **Messages, the bell, the stopwatch and the shield** have no word and so no coral line: the open one has the grey field.
- **One bell, one number of messages** in a page, for every width: the bar only gives them another look.
- **The shield** has no number. Its menu is the moderators' shared list with the count of each queue, none for 0, in English.
- A line that is new says so for its time (`_label.html.twig`), a free trial stands at Membership: 8 px after the word, never at
  the end of the line, where it looks like a button.
- **Buttons** are the site's own ([buttons.md](buttons.md)), 40 px high like the search: Add and Create an account coral, Sign in white
  with a grey line. Add as its plus alone is a circle.
- **A word that has moved into More** (see "When it gets narrow") is a grey tile at the top of that menu, 52 px high, in the bar's order. When it is the open
  page, More is lit in the bar and the tile's icon is filled.
- An open menu, a hovered word: a grey field (`$fill`). No line in a menu has a colour of its own.

## How a menu opens

- On hover after 200 ms, gone 500 ms after the mouse left the word and its menu; the next word's menu takes its place after the
  same 200 ms. Only under a mouse that moves: after Back from the keyboard, or after a big picture whose X lies over Me has closed,
  nothing opens until the next move. A click opens and closes as well, so a finger and a trackpad work the same.
- **Keyboard:** the word is a button (`aria-expanded`, `aria-controls`), its panel stands right behind it, so Tab goes on into
  the lines. Escape closes and gives the focus back to the word.
- One thing open at a time, the bell's list included. Leaving the page closes it, and it is closed on Back.
- **Without JavaScript** a word that has the focus shows its menu (`scripting: none`), and the footer leads everywhere as before.

## What it weighs

About 3 KB more per page for a guest, 4 KB for a player, 5 KB for an admin (compressed), half of it the icons' drawings; the style sheet is 2 KB larger, once.
The shorter bar of a tablet added 0.6 KB to a page and 2 KB to the sheet. The menus stay in
the page: loaded on the first hover they would come late, and without JavaScript never; one shared sheet of icons would be a second way
to print them ([icons.md](icons.md)).

## Sizes

64 px high at every width. Nothing changes from 992 to 1240 px, from there everything grows evenly until 1480 px and then stays, from one number:
`--u: clamp(0px, 100vw - 1240px, 240px)`.

| | to 1240 | from 1480 |
|---|---|---|
| a word | 14 | 15 |
| the icon above it | 24 | 26 |
| space at each side of a word | 9 | 15 |
| search | 150 | 270 |
| stopwatch, messages, bell | 42 | 48 |
| between the columns of a menu | 14 | 26 |

What stands in the bar is at most 1480 px wide, in the middle. A menu's line is 36 px high, below 992 px and
wherever a finger is what points (a tablet on its side) 44 px; its words 15 px; a heading 13 px in soft grey.
Add, Sign in, Create an account and the search's field stay 40 px high there and are 44 px to hit (`button-hit-area`).

### When it gets narrow

The bar gives things up one after the other, only as many as it has to:

1. the search's field (always under 1200 px), then the word Add;
2. below 992 px: Events, then Leaderboards. They stand at the top of More;
3. a size of the letters and some space (from 992 px before any word goes, so at normal letters a computer keeps all its words);
4. Marketplace, then the stopwatch - for a guest the languages, which are then at the foot of More as a player's always are;
5. Community, the very last. Home, Puzzles, search, Add, messages, bell and Me stay, and so do a guest's Sign in and Create an account;
6. the header of before (`html.desk-off`), for letters so large that even that is too wide. So its parts stay in `base.html.twig`. The strip above it takes
   a second line then, each sign with its words; the languages stay at the end of the first.

An upright tablet of 768 px misses Events and Leaderboards, one of 600 px Marketplace as well. A moved word is in the page twice and shown
once, so a screen reader and the keyboard meet it once.

**`fitDeskBar` measures right after the header, before anything is drawn.** The browser holds the first picture back for it: the `rel="expect"` link in
`_critical.html.twig` waits for `#desk-fitted`, right behind the header and that script. Without the link a frame came now and then between the styles
and the script, and search, Add and Me jumped. What it found stays on `<html>` for the next page Turbo brings; it asks again when the window turns.

**The face with larger words.** The bar stays 64 px high and puts sign and word in its middle, so where only words grow
(`text-size-adjust`) the word pushed the face up by half of what it grew, and the level ring out of the bar. Now the face and the room under the
word give that half each: the ring stays whole with its 4 px above, the face gets smaller (26 px, at twice the size 18 px), and "Me" stands on one
line with the other words. It is a flex box with two items that shrink (`.desk-word--me` in `_desk-bar.scss`), no script: nothing moves after the page is
drawn. At normal letters nothing has to give, so the face is where it was.

**Letters made larger on an open page** tell no script: no window changes its size. So `desk_menu_controller.js` keeps one word nobody sees in the
header and watches its width and the bar's (`ResizeObserver`). The word is in no step of the bar, so what the bar gives up never asks again: one
change, one answer, before the next picture is drawn. Nothing of it on the pages of online events until 28 February 2027.
Where that brings back the header of before, a browser notes "ResizeObserver loop completed with undelivered notifications": the header is higher then,
and the observer of its height (`header_height_controller.js`) hears of it one frame later. Nothing is lost, so the note stays.

*What the waiting costs*, measured on the computer's and a tablet's widths against the bar without it, on a page of text and on one with a big picture:
the first picture comes a frame or two later (more on a slow device), the largest part of the page does not, it even comes a little sooner, because
the first picture already holds the content. People wait for the content, so the link stays at every width.
*Tried instead:* measuring at the moment the styles arrive - the frame still came before it.

**The link has no media.** Only from 576 px is there a bar to wait for, but `media="(min-width: 576px)"` on it ends the page in WebKit builds
since 5 November 2026 (325914@main; seen in a test build, 627.1.12; contained in Safari Technology Preview 257, not tried there). There
`HTMLLinkElement::mediaAttributeMatches()` asks a view that a text read by `DOMParser` does not have, and Turbo reads every page that way.
So phones on the web wait for `#desk-fitted` too; it stands right behind the header. Guard: `DeskBarTest`.

**Known limit:** Chrome before 124, Safari before 18.2 and Firefox before 162 do not know `rel="expect"`. There a first load shows the bar now and then
for one frame without its words, and search and Add may move once in it. A click to the next page and Back never do.

**The menus** are never wider than the window: under 700 px (or with letters as much larger) the three columns are two, then one, and in a low window
they scroll inside and fade at the lower end while something is below ([windows.md](windows.md#windows) "A list that goes on"). So the ground and the
shadow lie on `.desk-panel::before`, behind the box that fades.

`--header-height` is 64 px from the first moment and then what `header_height_controller.js` measures. Whatever sticks to the top or is
jumped to counts with it, never with a number of its own.

## A new line

**Help and Take part of More: `src/Value/SiteMenuGroup.php`, once.** The apps' menu under the page and the website's on a phone have the
same lines (`docs/features/mobile-apps/side-menu.md`, [phone-bar.md](phone-bar.md)); a line that is not for all of them says so there. What a line needs only here (a
form in a window, `nofollow`) stands in `_words.html.twig` beside the call.

The player's own things go into **both** lists: `_account_menu_items.html.twig` (phones and apps) and `_me.html.twig`. `DeskBarTest` fails until it is there, or until
`LEFT_OUT` / `ONLY_IN_ME` says why not and where it is reached instead. A moderators' page goes only into `_admin_menu_items.html.twig`.
A page whose word should be lit: `DeskBarWord`.
