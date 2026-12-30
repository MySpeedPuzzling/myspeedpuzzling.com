# Colours by job

**A rule says what a colour is for, not what it looks like.** `$white` and `$gray-900` are looks; `$card` and `$ink` are jobs.
In the light it makes no difference, `$card` *is* white. In the dark look a card is dark blue and the ink on it is light: a rule
with a job turns by itself, a rule with `$white` stays white. Why we did it: [decisions](decisions/icons-colours-words.md#colours).

The names live in [`assets/styles/_colours.scss`](../../assets/styles/_colours.scss) and are there in every stylesheet that imports
`variables`.

## Which name do I write?

Ask what the place is.

| It is … | Write | In the light |
|---|---|---|
| **A ground** | | |
| the page itself | `$page` | white |
| a page whose cards lie on grey | `$back` | `$gray-200` |
| a card, a list | `$card` | white |
| a window, an open list, the list behind ⋯ | `$raised` | white |
| a field | `$field` | white |
| a white button; see-through in the dark, over a photo take `$raised` | `$button` | white |
| the chosen piece of a switch | `$switch-piece` | white |
| under somebody's logo | `$logo-ground` | white |
| a badge on a photo; the top bar on a computer, Android's bottom bar | `$card` | white |
| rows from edge to edge on a phone, a card on a computer | `@include row-ground` | white |
| a bar that sticks while you scroll | the ground it lies on, mostly `$page` | white |
| a grey tile, a chip, a row under the mouse | `$fill` | `$gray-200` |
| the same where nothing may show through: the round × on the corner of a photo | `$fill-solid` | `$gray-200` |
| locked, switched off | `$off` | `$gray-200` |
| the empty part of a bar | `$track` | `$gray-300` |
| a shape while loading | `$shape-bar` | `$gray-300` |
| the short message, a small hint: stands out from the page in both looks | `$toast` | `$gray-900` |
| under a small white word or tick: a round sign | `$primary-ground`, `$success-ground` …, never an `…-ink`: that one turns light | their own |
| under a white word or sign in the main colour: a button, a switch that is on | `$primary-fill`, never `$primary` | `$primary` |
| the chosen tab | no ground: words `$ink`, under them 3 px `$primary` | |
| **A word or an icon** | | |
| names, titles, numbers | `$ink` | `$gray-900` |
| a word on a ground in a word's colour (`$ink`, `$success-ink`: a pressed chip); that ground is light in the dark | `$on-ink` | white |
| sentences | `$text` | `$gray-700` |
| a small grey word | `$text-soft` | its own |
| words in a locked field | `$text-soft` | its own |
| an icon, ⋯, a mark; as a word only on a button that is off | `$quiet` | `$gray-600` |
| switched off, decoration; never a word | `$pale` | `$gray-500` |
| a word, a ring or a tick on coral, on a photo, on a dark plate | `$white` | white, in the dark too |
| **A line** | | |
| between rows and parts | `$line` (paler: `$line-pale`) | `$gray-300`, `$gray-200` |
| round a button, round a field | `$edge`, `$field-edge` | their own |
| the gap round something, in the colour of what is behind it; never a ring or a tick | `$behind` | white |
| **See-through** | | |
| a shadow: first look for a shared one, `$shadow-card` … | `rgba($shadow-tone, .1)` | `$gray-900` |
| sets off a little from what lies under it: darker in the light, lighter in the dark | `rgba($veil, .07)` | `$gray-900` |
| the page behind a window | `rgba($dim, $window-dim)` | `$gray-900` |
| **The same in every look** | | |
| a ground that has to stay white: a QR code, the knob of a switch, the white button on coral or on a picture | `$stays-white` | white |
| the word on it | `$on-stays-white` | `$gray-800` |
| a ground that is always our dark blue: the footer, the stage behind a picture; a dark word on orange, or on a white plate that stays white | `$stays-dark` | `$gray-900` |

### The main colour

Coral in the light, purple in the dark. In the dark one purple cannot do every job: dark enough for a white word it is lost as a line on dark blue.

| It is … | Write | In the light |
|---|---|---|
| a line, a bar or a dot without a word, the icon of something of yours or that is on | `$primary` | coral |
| an icon that is not chosen and has no word in the main colour beside it | `$icon-quiet` | `$primary` |
| under a white word or a white sign | `$primary-fill` | `$primary` |
| the large band with white words at the end of a page | `$primary-band` | coral into red |
| a word, a link | `$primary-ink` | its own |
| something of yours: your row | `$primary-tint` | its own |
| something chosen: its ground, its thin edge, its word | `$chosen-ground`, `$chosen-edge`, `$chosen-word` | `$primary-tint`, `$primary-on-dark`, `$primary-ink` |
| the lines inside an icon that is on | `$icon-on-in` | white |
| the one you are compared with in a chart | `$chart-other` | `$accent` |
| **coral in every look, because it says something:** waits for you, on now | `$stays-coral` | `$primary` |
| wrong, refused, delete: the word, its pale ground | `$stays-coral-ink`, `$stays-coral-tint` | `$primary-ink`, `$primary-tint` |

A part of a window has no ground or `$fill`; only what covers something that scrolls is `$raised`.

`$primary`, `$success-ink`, `$danger-tint` and the other colours with a meaning already say their job. Names that end in `-old`
(`$fill-old`, `$ink-old` …) stand for greys we do not want any more: never in anything new, take the name without `-old`.

## Sums

`tint-color()` goes to white and `shade-color()` to black. In the dark both have to go the other way.

| Instead of | Write |
|---|---|
| `tint-color($success, 90%)`, a pale ground | `ground-tint($success, 90%)` |
| `shade-color($success, 40%)`, a word or a line | `word-shade($success, 40%)` |
| `darken($line, 5%)`, a word or a line | `word-darken($line, 5%)` |
| the edge of a filled button | the same sum as its ground: it stays |
| `mix($primary, $white, 9%)`, a ground | `mix($primary, $card, 9%)` |

## No custom properties yet

A name is a Sass variable, not a `--name` in `app.css`, until after 28 February 2027: the pages of online events use the same file.
**The one exception is `--chart-…`** (`_chart-colours.scss`): a chart is drawn on a canvas, which knows no Sass, and nothing but the chart
script reads them, so no page can look different because of them (`ChartColourTest`).

## The guard

`ColoursByJobGuardTest` reads the site's own sheet (`app.scss` and what it imports). It says the line and the name to write.
It also says no to an `…-ink` as a ground and to `rgba($line, …)` or `rgba($fill, …)`: both are see-through in the dark, and Sass
would put the new share in the place of theirs. The simple ones all at once:

    node assets/build/colours-by-job.js --write

Then read what it did: it sees a white ground and writes `$card`, only you know that it is a window (`$raised`) or a field
(`$field`). Until the dark look is finished some places wait for a person; `tests/colours-left-for-a-person.json` has how many per
file. Never raise a number; who clears a place lowers it.

Not read: the pages of online events, displays and tables on other sites. They keep their colours, and are never dark.

## The proof

`.github/workflows/styles.yml` runs when styles change. It compiles every sheet of main and of the pull request and writes into
the run's summary which of them changed; that is never red. A change that must not show in the light can prove it by hand, one
different byte is an error: `node assets/build/compare-styles.js <folder before> <folder after> --same`.

## A branch older than the names

Main renamed about 1900 places at once. A branch from before gets them the same way, with everything committed:

    git fetch origin && git show origin/main:assets/build/colours-by-job.js > /tmp/colours-by-job.js && node /tmp/colours-by-job.js --catch-up

It merges main as it was before the renaming (the usual conflicts, if any: solve, commit, run it again), renames your files, and
joins the two without conflicts in the styles. Then merge main as always.
