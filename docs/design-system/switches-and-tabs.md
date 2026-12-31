# Switches and tabs

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rules: "The One Look Per Choice Rule", "The Tabs Rule". Why: [decisions](decisions/controls-and-forms.md#one-of-several).

Which one: *the same page shown in another way* is the switch, right over what it changes. *Another page* is a tab. *Less of a list* is a
[filter](filters.md), but the states of one list (open, answered, used) are the switch up to three and pills from four, because four words
with their numbers do not fit a phone. *An answer in a form* is a mark, a box or a list ([forms.md](forms.md#choices)). *Many options*: a select or a sheet.

## One of a few

A small set of choices where exactly one is on (This week / This month / All time). **One template,
`templates/_seg_switch.html.twig`** (inputs in its head comment), one stylesheet, `assets/styles/_seg-switch.scss`; no page
writes this markup or a look of its own. It carries what the page needs: links, buttons, radio buttons or tabs, counts, hooks.

- **Web and iPhone app**: a grey round track, the chosen one a white plate with a coral edge (`$shadow-chosen`)
- **Android app**: separate segments with a small gap, the chosen one round, tinted, with the same edge
- **Icon above the word** where it pictures the thing: `icon` for our own set (`one`, `pair`, `team`, `time`, `relax`, `list`);
  the stylesheet makes the chosen one solid red, `icon_look` is the look of the others (plain line, or `off` = soft filling);
  `glyph` for a Bootstrap icon our set has no drawing of. All parts are equally wide. Time periods have none.
- An option with nothing in it is dimmed; its count stays readable as 0. `waiting` = how many wait for you behind it, white on
  coral like in the tabs
- On a phone it takes the whole line, `fit: true` keeps it as wide as its words. `wide: true` (the add and edit form)
  takes the whole line on a computer too. Words wrap when they must, they are never cut.
- The look follows what a screen reader is told (`aria-current`, `aria-pressed`, `aria-checked`, `aria-selected`,
  a checked radio), so a
  controller changes the attribute and nothing else
- `icons_only: true` writes no words (said to a screen reader, shown under a mouse): the small switch of a part's look in
  its head, like the two charts on the puzzle page. A `glyph` with a colon is a drawing of `assets/icons`

**Sizes.** Track `ground`, 3px inside. Words only: 40 px high, round ends. With icons: 56 px high, track corners 19px, plate 16px, `meta`
words, icon 24 px without filling when off. In the head of the picture editors words only are 36 px high, so the picture keeps its room. Chosen: `$shadow-chosen` and `ink` words. Android: separate pieces 4px apart, corners 8px inside
and 20px outside, chosen on `coral-tint`. Always `aria-pressed`, `aria-current` or a radio: the edge alone is too faint.

## Tabs

A tab leads to a sister page (a player's profile, statistics, calendar; requests you sent and got): `_tabs.html.twig`, under the page's title.

- Dark words, a 3px coral line under the open page, 48 px high. The others grey, without a line.
- **Phones:** from edge to edge, the row slides, the edge that hides more fades, the open tab is brought into view - on load, and when the row gets another width that hides it (never for another height, never under a finger). `control` words, 14px
  between them, 15px before the first, a tab at least 44px wide (Android 48). The player's header has 10px between them. The
  organisers' rows and the public standings keep `row` words with 30px until March 2027, because online events use those pages (`docs/TODO.md`).
- **Android:** the line is as wide as the words, round at the top. **From 768 px:** from the left, as wide as the words, which are 1.0625rem there.
- A number: grey for how many there are, solid coral only for what waits for you. No icons.
- In the apps a tab takes the page's place, so Back leaves the page.

**The end of any row that slides** (tabs, the filter pills above a list, piece counts, shortcuts, the people of a comparison): it fades only while the row goes on there, by the mixin
`fades-where-it-goes-on` and `scroll-tabs` on the element around it. A mask, never a colour painted over the end (`RowFadeGuardTest`): on another
ground that is a patch, as it was on the comparison in dark.
