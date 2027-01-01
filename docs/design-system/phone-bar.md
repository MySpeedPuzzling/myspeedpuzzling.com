# The bar on a phone

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components) ("The Phone Bar Rule"), this page has the sizes, the
places and the exceptions. Why: [decisions](decisions/controls-and-forms.md#the-websites-bar-on-a-phone-bar-mshell-26-and-27-december-live-for-admins).

**Where:** the website up to 575.98 px, behind `PHONE_BAR_WEB` (`docs/features/feature_flags.md`). Tablets and computers keep their header,
the apps have a native bar with the same places. **Not** on the pages of online events, the displays, the Results desk and the
participants sheet (`OnlineEventPages::staysLight()`) until the events of February 2027 are over, and not in what has a layout of its
own (studio, embeds, prints, stories).

| Part | File |
|---|---|
| Who has it on which page | `src/Services/PhoneBar.php`, Twig `phone_bar_is_on()` |
| The five places | `templates/phone_bar/_bar.html.twig`, their marks `_marks.html.twig` |
| Which place is lit | `src/Value/PhoneBarPlace.php` |
| The look, the header's too | `assets/styles/_phone-bar.scss`, before the styles are there `_critical.html.twig` |
| Away while somebody types | `assets/phone_bar.js` (`PhoneBarScriptTest`) |
| Me | `src/Controller/MeController.php`, the apps' template `native/you.html.twig`; a guest gets `native/sign_in_gate.html.twig` |
| The menu behind the ☰ | `templates/phone_bar/_menu.html.twig` around the lines it shares with the apps (`native/_side_menu_lines.html.twig`), `assets/phone_menu.js` (`PhoneMenuScriptTest`), `_phone-menu.scss` |

## The five places

Home, Puzzles, Add, Community, Me: the apps' words and marks (`native_app.titles.*`), a guest sees the same five. Me is the player's
picture with the level ring.

- **Always there, it never moves.** On a page with a bar of its own (Save, a selection) both stand, ours at the very end. Only the
  keyboard takes it away; the page keeps its room below, or a field at its end could not be scrolled above the keyboard.
- **The address decides what is lit**, so a reload, Back and a link from elsewhere always say the same. The map is that of the computer's
  top bar; a page without one of the five words belongs to the place whose [shortcuts](shortcuts.md) lead to it: Marketplace, scanning, brands,
  artists and "What next?" to Puzzles, events, leaderboards, comparing and the partner finder to Community. Help, messages and the
  moderators' pages light nothing. (In the apps every place keeps its own pages, so there the place somebody came from stays lit.)
- **Its links are links:** what asks before something unsaved is lost asks here too.

## Me

Everything that is the player's own, the same page on the website and as the Me tab of the apps
([native-chrome.md](../features/mobile-apps/native-chrome.md) "You page"). Jan's pick of 22 December 2026, "Shortcuts and a list".

1. **The player's card:** face with the level ring, name, code, Member. The whole card opens the profile. In it, with thin lines and no boxes
   ([numbers.md](numbers.md)): Solved, This month, Rating.
2. **Four shortcuts:** Puzzle library, Statistics, Insights, My galleries. The library first.
3. **Everything else as lines** (`native/_menu_line.html.twig`) under a heading: Your puzzling, Your data, Account, Help. Log out last.

- **One list.** The items, their conditions and signs come from `_account_menu_items.html.twig`, as the picture's menu of a tablet. There every
  item says its place on Me (`me`) and its icon (`me_icon`); an item without a place fails `NativeAccountMenuParityTest`. Only Membership is
  this page's own.
- **The numbers** (`GetMyNumbers`, one statement) are those of the player's Statistics page and of the widgets: alone, in a pair and in a team,
  never a result that waits for its check, never an unfinished one. So "Solved" may be lower than the number of results on the profile, which
  counts every result. The month is the player's own. A result known only to its year counts in no month, but in its year.
- **No rating** (none yet, or left the rankings): this year instead. In January that would be the month once more, so last year. When that has
  nothing either, two numbers stand alone: never a lock, an empty box or a second zero. Before the first solve there are no numbers.
- **Never old:** the website's page is not stored, and the apps load it again whenever its tab is shown (`NativeSnapshotPolicy::REVISIT_ROUTES`).
- **Little room:** under 375 px the shortcuts stand two by two with the icon beside the word, with large letters one below the other, and the
  three numbers become lines. Styles: `_me-page.scss`, the lines `_side-menu.scss`.
- **The same list elsewhere:** the computer's menu Me has a pick of its own (`desk` D5, [top-bar.md](top-bar.md)). A tablet has the
  computer's. The page `/native/{locale}/more` of app versions without the
  top bar keeps its tiles on purpose: it goes away with those versions.

## The header

☰ · logo · search · messages · bell. A guest: ☰ · logo · search · "Sign in". It is the header of before with other styles, so there is one bell and
one number of messages in a page. What it gave away:

| Was in the header | Is now |
|---|---|
| Add, Home, Puzzles, Community | the bar |
| the picture's menu | Me |
| "Create an account" | the first button of the menu, on a guest's Me; as before on the guests' Home and on the sign-in page |
| Membership with "Trial" | Me; a guest's in the menu |
| Send feedback, the languages | the menu; the languages in the footer as before |
| the moderators' shield | the first line of the menu with how many wait, the page Moderation the apps have |
| the nine lines behind the old ☰ | the bar and the menu |

`PhoneBarTest::testNothingOfThePhonesHeaderIsLost` compares the two.

## The menu

The ☰ opens the apps' menu ([side-menu.md](../features/mobile-apps/side-menu.md)) in a panel from the left over the page: 80 % of the screen,
at most 340 px, with a × at the top. **One list for both** (`_side_menu_lines.html.twig`): a new line stands in the apps and here. Only here:
"Get the app" and a guest's Membership (`SiteMenuPlace::Website`; the apps say nothing of a purchase), "Create an account" as the coral button,
because "Sign in" stands in the header, languages that are links, and a mark on the line of the page one is on. The version of the app is left out.

- **It closes** with ×, a tap beside it, Escape, Back, a tapped line, and when the phone is turned on its side. No swipe opens or closes it: at the
  edge a swipe is the browser's Back, and Back closes the menu.
- **Afterwards the history is as if it had never been open.** While open it has an entry of its own. A tapped line first closes the menu and
  gives the entry back, then it is tapped once more, so it is an ordinary link of the page: what asks about something unsaved asks, over the
  page and not over the menu, and Back from the next page leads here with the menu closed. `back_question.js` hears Back for it: a browser
  asks the window's listeners in the order they were added, and one added after Turbo's comes too late (Turbo loads the page again).
- **In the dark** its ground is a card's colour and its cards are one step lighter (`is-lifted` in `_side-menu.scss`), the page behind is black at
  50 %, and a fine line marks the edge: ground, page and edge are told apart. The apps' menu keeps the darker ground until the app paints this one
  behind the clock; then the same class goes there.
- **The line of the page one is on** has the bar's pink ground and is a little bolder, so colour is not its only mark. Its letters stand a little
  closer: no word wraps differently for it.
- **The page behind** is dimmed in one piece with its header and the bar, silent for a screen reader, and holds still under a finger.
- **Safari's own strips** above and below the page keep one colour while the menu is open, that of the page's own bar. Seven ways to dim
  them with the page were tried on iOS 27.2, none changed it. When the phone goes from light to dark meanwhile, they stay
  white until the menu is closed: rare, left as it is.
- Wider than a phone, and on a page without the bar, the same ☰ opens the list of before (`#navbarCollapse`).

## Sizes

- The bar 56 px and the room of the home indicator, layer 1020 as the header: windows, sheets and the search lie over it, the comparison
  launcher slides behind it. **What stands at the end of the screen counts with it by itself** when it asks the three lengths of `app.scss`
  (`--page-bar`, `--page-safe`, `--page-end`; `.claude/rules/frontend.md`).
- Marks 26 px, Add a coral disc of 28 px, the picture 22 px and 30 px with its ring.
- Words 12 px, below 360 px 11 px, German and Japanese 10 px there. Never smaller.
- The lit place: a tinted ground (`$primary-tint`) with a thin line, the word in `$primary-ink`, the filled mark in `$icon-on`.
- **Large letters:** the words grow as far as all five fit beside each other, at most 1.4 times; marks do not grow. `fitPhoneBar` measures it right
  behind the bar, before anything is drawn.
- **The whole page enlarged in the browser** (Safari's "aA", Chrome's zoom: 200 % leave 195 of 390 px): where not even the normal words fit
  beside each other, `fitPhoneBar` makes them smaller until all five are there. On the glass they are no smaller than on the same
  phone at 100 % (320 and 390 px, six languages). The marks stay as they are down to 186 px and take their share of the width below.
- The header 56 px, what is tapped in it 44 px, "Sign in" 40 px high.
