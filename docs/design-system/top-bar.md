# The computer's top bar

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components) ("The Top Bar Rule"), this page has the sizes,
the lines and the exceptions. Why: [decisions](decisions/controls-and-forms.md#the-computers-top-bar-with-two-menus-more-and-me-menu-27-december).

**Where:** the website from 992 px. Phones, narrow tablets and the apps keep the header around it, byte for byte
(`is_web()`; `DeskBarTest::testTheAppsKeepTheirHeader`).

**The phone's strip on top** (Feedback, Membership, the languages) fits with larger letters as it is, measured with the browser's own
setting up to twice the size, 320 to 390 px, all six languages: where there is no room its words take a second line. A `font-size` written on
`<html>` shows it too wide, but nobody has that: the rem of a media query follows the setting alone.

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
A guest: … More · search · the globe with the language · Sign in · Create an account.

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

About 3 KB more per page for a guest, 4 KB for a player, 5 KB for an admin (compressed), half of it the icons' drawings; the style sheet is 2 KB larger, once. They stay in
the page: loaded on the first hover they would come late, and without JavaScript never; one shared sheet of icons would be a second way
to print them ([icons.md](icons.md)).

## Sizes

64 px high at every width. Nothing changes up to 1240 px, from there everything grows evenly until 1480 px and then stays, from one number:
`--u: clamp(0px, 100vw - 1240px, 240px)`.

| | to 1240 | from 1480 |
|---|---|---|
| a word | 14 | 15 |
| the icon above it | 24 | 26 |
| space at each side of a word | 9 | 15 |
| search | 150 | 270 |
| stopwatch, messages, bell | 42 | 48 |
| between the columns of a menu | 14 | 26 |

What stands in the bar is at most 1480 px wide, in the middle. A menu's line is 36 px high, its words 15 px; a heading 13 px in soft grey.

**When it gets narrow** the bar gives things up one after the other: the search's field (always under 1200 px), the word Add, a size
of the letters and some space. `fitDeskBar` measures it right after the header, before anything is drawn, so nothing moves while the
page loads. Letters so large that even that is too wide: the header of before (`html.desk-off`), so its
parts stay in `base.html.twig`.

`--header-height` is 64 px from the first moment and then what `header_height_controller.js` measures. Whatever sticks to the top or is
jumped to counts with it, never with a number of its own.

## A new line

**Help and Take part of More: `src/Value/SiteMenuGroup.php`, once.** The apps' menu under the page and the website's on a phone have the
same lines (`docs/features/mobile-apps/side-menu.md`, [phone-bar.md](phone-bar.md)); a line that is not for all of them says so there. What a line needs only here (a
form in a window, `nofollow`) stands in `_words.html.twig` beside the call.

The player's own things go into **both** lists: `_account_menu_items.html.twig` (phones and apps) and `_me.html.twig`. `DeskBarTest` fails until it is there, or until
`LEFT_OUT` / `ONLY_IN_ME` says why not and where it is reached instead. A moderators' page goes only into `_admin_menu_items.html.twig`.
A page whose word should be lit: `DeskBarWord`.
