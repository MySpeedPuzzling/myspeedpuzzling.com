# Shortcuts

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rule: "The Shortcuts Rule". Why: [decisions](decisions/controls-and-forms.md#shortcuts-of-a-tab-mshell-27-december-being-built).

The places that belong to a tab, on its first screen: one row under the page's name, icon above the word, that slides sideways. **One
template, `templates/_shortcuts.html.twig`** (inputs in its head comment), one stylesheet, `assets/styles/_shortcuts.scss`; `scroll-tabs` fades
the edge that hides more.

| Tab | Its places, the most used first |
|---|---|
| Puzzles | What next?, Marketplace, Scanning, Brands, Puzzle artists, Improve puzzles |
| Community | Events, Leaderboards, Compare, Partner finder, Latest times, WJPC, All achievements |

- **Where:** in the apps, and on the website wherever the computer's top bar does not stand (narrower than 992 px, or letters too large for
  it). The top bar has these places in its words and in More, so a computer does not get them twice. On Puzzles the row takes
  the place of the buttons beside the page's name.
- **Not on a country's page of Community in the apps:** that one lies on top of the first screen, Back leads to the row.
- **Size:** 56 px high and at least 64 px wide, 24 px icon, 13 px words that never wrap. From one edge of the screen to the other, the first
  word where the page's text begins. Nothing is chosen in it, so nothing is coral but the soft filling of the icons.
- **Icons:** those of the top bar and of the menu, a place has the same one everywhere ([icons.md](icons.md)).
- **A new page of a tab** gets its place here and in the top bar's More. The apps' menu under the page leaves these places out:
  one missing here cannot be reached in the apps (`ShortcutsTest`).
