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
| a white button | `$button` | white |
| the chosen piece of a switch | `$plate` | white |
| a grey tile, a chip, a row under the mouse | `$fill` | `$gray-200` |
| locked, switched off | `$off` | `$gray-200` |
| the empty part of a bar, a shape while loading | `$track` | `$gray-300` |
| a dark plate on the light page: the short message, a small hint | `$toast` | `$gray-900` |
| **A word or an icon** | | |
| names, titles, numbers | `$ink` | `$gray-900` |
| sentences | `$text` | `$gray-700` |
| a small grey word | `$text-soft` | its own |
| an icon, ⋯, a mark; never a word | `$quiet` | `$gray-600` |
| switched off, decoration; never a word | `$pale` | `$gray-500` |
| a word on coral, on a photo, on a dark plate | `$white` | white, in the dark too |
| **A line** | | |
| between rows and parts | `$line` (paler: `$line-pale`) | `$gray-300`, `$gray-200` |
| round a button, round a field | `$edge`, `$field-edge` | their own |
| the gap round a face that lies on a card | `$behind` | white |
| **See-through** | | |
| a shadow: first look for a shared one, `$shadow-card` … | `rgba($shadow-tone, .1)` | `$gray-900` |
| a little darker than what lies under it | `rgba($veil, .07)` | `$gray-900` |
| the page behind a window | `rgba($dim, $window-dim)` | `$gray-900` |
| **The same in every look** | | |
| a ground that has to stay white: a QR code | `$stays-white` | white |
| a ground that is always our dark blue: the footer | `$stays-dark` | `$gray-900` |

`$primary`, `$success-ink`, `$danger-tint` and the other colours with a meaning already say their job. Names that end in `-old`
(`$fill-old`, `$ink-old` …) stand for greys we do not want any more: never in anything new, take the name without `-old`.

## Sums

`tint-color()` goes to white and `shade-color()` to black. In the dark both have to go the other way.

| Instead of | Write |
|---|---|
| `tint-color($success, 90%)`, a pale ground | `ground-tint($success, 90%)` |
| `shade-color($success, 40%)`, a word or a line | `word-shade($success, 40%)` |
| `darken($line, 5%)`, a word or a line | `word-darken($line, 5%)` |
| `mix($primary, $white, 9%)`, a ground | `mix($primary, $card, 9%)` |

## The guard

`ColoursByJobGuardTest` reads the site's own sheet (`app.scss` and what it imports). It says the line and the name to write.
The simple ones all at once:

    node assets/build/colours-by-job.js --write

Then read what it did: it sees a white ground and writes `$card`, only you know that it is a window (`$raised`) or a field
(`$field`). Until the dark look is finished some places wait for a person; `tests/colours-left-for-a-person.json` has how many per
file. Never raise a number; who clears a place lowers it.

Not read: the pages of online events, displays and tables on other sites. They keep their colours, and are never dark.

## The proof

`.github/workflows/styles.yml` runs when styles change. It compiles every sheet of main and of the pull request and writes into
the run's summary which of them changed. A change of names must change none: give such a pull request the label `same-styles`,
then one different byte is red. By hand: `node assets/build/compare-styles.js <folder before> <folder after> --same`.

## A branch older than the names

Main renamed about 1900 places at once. A branch from before gets them the same way, with everything committed:

    git fetch origin && git show origin/main:assets/build/colours-by-job.js > /tmp/colours-by-job.js && node /tmp/colours-by-job.js --catch-up

It merges main as it was before the renaming (the usual conflicts, if any: solve, commit, run it again), renames your files, and
joins the two without conflicts in the styles. Then merge main as always.
