# The menu under the page

Jan's pick, 2026-12-27: "The page slides aside". The ☰ on the left of a tab's first page pushes the page to the right and
shows the menu that lies under it; a tap on the page, a push back or system Back closes it. This is the website's half: the
page of the menu, its ☰ and the switch. For everybody whose app has it, from 1.4.0 (`feature_flags.md`
"SIDE_MENU_IOS, SIDE_MENU_ANDROID"). Every other app keeps the ☰ and the sheet or drawer it has (`native-chrome.md`).

## What the app and the website agree on

| | |
|---|---|
| Name in the user agent | `side-menu`, only a name |
| Address | `/native/side-menu`, kept for years (`NativeContractTest`). Leads to `/native/{locale}/side-menu` in the player's language |
| ☰ | the `button` component's first button: `id: menu`, `side: left`, `style: side-menu`. On Home, Puzzles, Community and Me (for a guest also the pages that ask to sign in there), never on Add. The app hides it where the same page was opened further inside |
| Width | what shows: 80 % of the screen, at most 340 px. 256 at 320, 288 at 360, 312 at 390 |
| Room at the bars | the page leaves `env(safe-area-inset-top / -bottom)`; on Android the app does and both are 0 |
| Ground | the colour the app paints before the page is there and behind the clock: "In the dark" below |
| Loading | the app keeps it loaded and loads it again after signing in, signing out and a change of the language. The page sends nothing for that |
| A tap | a normal address, the app opens it on the tab in front. Never `/native/tab/…` |
| Language | chosen here: the menu comes back in it and `app-language` tells the app, which then loads its tabs again |

## Its layout

`templates/native/side_menu.html.twig` is a whole document, not a child of `base.html.twig`. It stays loaded behind the
page and loads again after signing in, so with the site's layout it would swallow the message meant for the page in front,
use up an announcement shown once and hold one more live connection. `NativeSideMenuTest` keeps them out.

It turns dark with the site ([dark-mode.md](../dark-mode.md)): the same dark sheet in its head and the same word to the shell about the
chosen look, both only while the look is open for the person.

### In the dark

The app paints the menu's ground too, so the page has to have the colour of the version that asks (`NativeSideMenu::LIFTED_FROM_APP_VERSION`,
`is-lifted` on `<body>`, the values in `dark.scss`):

| App | Ground, light | Ground, dark | Cards, dark | Pressed card |
|---|---|---|---|---|
| up to 1.4.0 | `#f3f5f9` | `#0b1020` | `#1c243a` | `$fill` |
| from 1.5.0 | the same | `#1c243a` | `#29324c` | `#353e59` |

From 1.5.0 (its test builds were called 1.4.1, so the code says that) the app also dims the page beside the menu more and draws a fine line along its round side (Jan's pick, 2026-12-28).

**Large letters:** it measures them by itself (`_letter_size.html.twig`, native-chrome.md "Large letters: one place that knows them"). The
languages then stand two in a row or one under another, at least 44 / 48 px high, the lines lose their arrow and their glyphs stay
as large as our icons. Looked at from 256 to 329 px, 115 to 200 %, in six languages.

## What is in it

`native/_side_menu_lines.html.twig`: the website's menu on a phone has the same inside
([phone-bar.md](../../design-system/phone-bar.md) "The menu"), so a change here is a change there. What only one of them has hangs on `web`.

More · for a guest the way in · for moderators "Waiting for a moderator" with the number of everything that waits · Events,
Leaderboards, Marketplace, Stopwatch · Help · Take part · language · what the stores ask for (a guest reads how to delete an account, a player can do it) · the version.

- **Help and Take part** come from `SiteMenuGroup`, the same lines as the computer's More and the website's menu on a phone: a new page is added there once.
  Instagram and GitHub close Help (Jan 2026-12-28, over putting them on "Help and support"); they open outside the app.
- **Appearance** has a card of its own above "Language", with the choice before the arrow - under the word where both do not fit beside
  each other, never cut or gone -, while the dark look is open for the
  person ([dark-mode.md](../dark-mode.md) "The page").
- What is the player's own is on Me, what belongs to a tab is on that tab.
- The four big ones stand two by two; one below the other once a word does not fit or the letters are at 125 % or more
  (`native_menu_controller.js`, shared with today's menu). Where even that is too narrow for one word, all four have the icon above it.
- **Moderation** (`/native/{locale}/moderation`): the queues and, for admins, their tools, from
  `_admin_menu_items.html.twig`. A page and not a part of the menu, so a queue is one Back away from the list. In English.

`NativeSideMenuTest::testNothingOfTodaysMenuIsLost` compares it with today's menu: a page is in the new one, on Me, or its new
place is named (`MOVED`) and really links it - most of those are the shortcuts on Puzzles and Community
([shortcuts.md](../../design-system/shortcuts.md)).
