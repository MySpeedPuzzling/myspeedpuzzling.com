# How the dark look is made

Which page may turn, the choice and the colours of the first paint: [dark-mode.md](../features/dark-mode.md).

- **One sheet over the light one.** `assets/styles/dark.scss` is the whole site compiled once more with other values for the
  [names by job](colours-by-job.md). The page links `dark` after `app`, or it does not: the light page has not one byte more.
- **Values only.** A rule that looks wrong in the dark has the wrong name: change it in its own file (`$card` → `$raised`), do not
  write a rule into `dark.scss`. Only Bootstrap's classes with two jobs (`.bg-white`, `.text-dark`) have a line there, and the level's
  colours: the edge of the black tab, and the white medal.
- **A library's own sheet comes later** and wins (flatpickr, Quill, Coloris; a controller loads it), so its dark colours are the one
  exception: a block at the end of `dark.scss` behind `:not(#dark)`. A new library with a window of its own needs one too.
- **The main colour is purple here**, coral in the light. One colour in steps, each with its own name, because no single purple can be read
  both under a white word and as a line on dark blue: [the names](colours-by-job.md#the-main-colour).
- **Purple = chosen, yours or "press here"; light blue in an icon = quiet.** A filled purple is never decoration, so a level's chip has a
  dark ground with light words.
- **Coral that says something stays coral** (`$stays-coral…`): wrong, refused, delete, waits for you, on now. So do pictures, medals, the
  logo and everything that leaves the site (share pictures, e-mails).
- Pictures get no filter. Whatever lies higher is lighter: page, card, window. A
  shadow lifts nothing on a dark page, so a card has a thin light upper edge.
- **`$line` and `$fill` are see-through**: the same step on the page, on a card and in a window. So neither may be the ground of something
  that sticks or floats over what scrolls: that is `$page` or `$raised`.
- **A grey that lies on something else is solid**: `$fill-solid`, a grey face on another face `lb-avatar-ground-on()` (`_leaderboard.scss`).
  Otherwise what is below shines through.
- **Never dark:** pages of online events, displays, tables on other sites, the Puzzled story, print, e-mails.

## Your own row

One look wherever a list or a table has the viewer's own row: the ground `$primary-tint` and `$bar-coral`, the line at its side
(purple in the dark). These places draw it. A new one takes the two names and joins the list:

| Where | Drawn by |
|---|---|
| lists of times, a round's results, the boards of players (rating, XP) | `.times-row.is-own`, `_times.scss` |
| rows of results | `_result-row.scss`, three layouts |
| your time in the box of a puzzle card | `.puzzle-card-box.is-own`, `_puzzle-card.scss` |
| your time on a result's page | `.pr-summary.is-own`, `_puzzle-result.scss` |
| your number among the numbers of a page | `.numbers__own`, `_numbers.scss` |
| a comparison: cards, table, league table | `.cmp-row-self`, `.is-self`, `.small-table-lit` in `.cmp-league` |
| an event's standings, also in stages | `.small-table-lit` in `.standing-table`, `_event-rounds.scss` |
| a league's tables and its rows on a phone | the page's own `<style>`, `league/_viewer_rows_style.html.twig` |
| the ranking of a league's people | `.rk-row--you`, `_league-ranking.scss` |
| your place in a bracket | `.bracket-entry-viewer`, `_bracket.scss`: ground only, a line of words and not a row |

- **`.small-table-lit` alone is not "you"**: in a guide or among the countries it is the row the page is about, so it keeps the pale
  tint of the main colour. A comparison and the standings say "you" with it.
- **In the light** a comparison, the standings and the leagues have the ground without the line. The purple lines stand in `dark.scss`
  behind its `@if`, that of a league's tables in their page's own style.
- Your own ad in the partner finder and your own part of an achievement have an edge around them, no row.
- `.table-active-player` is the standings' row on other sites. The embed is always light.

## Two dark sheets

An app paints its bars itself, in colours compiled into it. The first apps with the dark look have coral bars, and a purple page between
them would look broken. So there are two sheets, and a page links **one** of them:

| Who | Sheet |
|---|---|
| a browser; an app that says `appearance-purple` | `dark.scss`, purple |
| an app that says `appearance` only | `dark-coral.scss`, as the dark look was before |
| an app that says neither | none, it stays light |

- **One place decides:** `PageAppearance::darkSheet()`. The link, the first paint and the viewer's rows of a league ask it. The browser's bar
  has the same dark blue in both.
- **`dark-coral.scss` holds only the values that differ** and imports `dark.scss`, where these values are `!default`. A new value that is
  purple needs its coral one there. A line that only a second colour makes necessary stands behind `@if $primary-fill != $primary`.
- **An app that updates never mixes them:** the new app says the new word with its first request, both sheets are tracked by Turbo
  (another one = a full load), and the apps run no service worker.
- **The offline page's button** is purple in the dark since the same change, without a new `CACHE_VERSION`: that would make every
  visitor load all files again for one button. A browser that kept the old page has it in coral until the next version.
- It goes when the last app with coral bars is gone ([TODO](../TODO.md)): the file, `DarkSheet`, the entry and `appearance-purple`.

## Why only a third of it is sent

`assets/build/only-what-turns.js` compares the dark compile with the light one and keeps, for every property that turns anywhere,
**all** its lines in their order. Only the changed lines would be smaller and wrong: `.btn` turns, `.btn-primary` after it does not, and
the dark `.btn` would now come last and win.

| | raw | gzip |
|---|---|---|
| `app.css` | 1.48 MB | 257 KB |
| the dark compile, whole | 1.48 MB | 258 KB |
| **`dark.css`** | **0.47 MB** | **81 KB** |

The step stops the build when it cannot keep that promise: a rule that is only in one of the two, or a new property that turns
(it says which list to add it to). It never lets an empty sheet through: the page's self-heal takes one for a broken file.

A development build (`encore dev`, the watcher) leaves the sheet whole. It looks the same and saves a third compile.

## Charts

A chart is drawn on a canvas, and a canvas knows no CSS. So a colour that turns is a name there too:

- **The one place** is `assets/styles/_chart-colours.scss`: `$chart-grid` with its light value, `--chart-grid` for the page. Its dark value
  stands in `dark.scss` like every other.
- **PHP says the name**: `ChartColour::Grid->value` (`src/Value/ChartColour.php`), never a typed grey. Green, blue and orange are the
  same in every look and stay in the chart's own class. You are `Own` or `You`, the one compared with is `Other`: coral and indigo in
  the light, purple and yellow in the dark.
- **A name with a colour behind a comma** (`ChartColour::Bars`) is known to the purple sheet only; every other look takes the colour. So
  `app.css` gets no new custom property.
- **The month calendar has names of its own** though it is no canvas (`$calendar-solo`, `$calendar-duo`, `$calendar-team`, in the same file):
  in the purple look your own solves are purple and a team's light lilac, in every other look as in the light. Not the charts' yellow: that
  is the one you are compared with, and in a day's cell it would stand beside the gold of a first attempt.
- **`assets/chart_colours.js` puts the colour in** before Chart.js gets the chart, also for what a chart does not say (Chart.js's own words
  and grid). When the phone turns light or dark, every chart on the page is drawn again.
- A controller that builds its own chart asks `chartColour('grid')` and draws again in `onLookTurned()` (`statistics_activity_controller.js`).

## A switch that is off

A switch that is off has a ground of its own in dark, `$form-switch-bg` (#59647f), also in the iPhone app's settings and photo row: on a sheet the
colour of a track (#3a4563) could hardly be told from the sheet. Android's have an outline and keep theirs; the pages of online events follow after
28 February 2027 (`$form-switch-bg-old`).

## The proof

`assets/build/check-dark.js` proves both sheets and runs on CI when styles change (`.github/workflows/styles.yml`). It takes every property of the whole sheet,
not only what some page shows, and asks: do its lines come out in the same order as in the whole dark compile? Then the same line wins
on every element of every page.

    node assets/build/check-dark.js .

It also asks whether the words can still be read (`assets/build/dark-words.js`): a rule whose word on its ground has 3 : 1 in the light
and less in the dark turns the run red, in every state, also one no test page shows. What stays on purpose is listed there with its
reason (`KNOWN`), and a line that is found no longer must go from the list. It does not see a ground that comes from a parent, a
picture or a custom property, nor a library's own sheet: those need a look at the page.

And it asks whether a box in a box leaves its ground behind (`assets/build/box-grounds.js`): a rule that takes the shadow and the edge or
the round corners off says `background: none` as well. A ground in the card's colour that never had an edge (`.lb-relax`, a list in a
window) it cannot see: white on white in the light, a square in the dark. The rule for those: **what has no edge and no shadow has no
ground**, only what covers something that scrolls has the ground it lies on.

The colours of a level (`.xp-level-band-*`) are custom properties, so they have a check of their own (`assets/build/level-colours.js`): on
page and card the ring has 3 : 1, the tab or its edge 3 : 1, the tab's words 4.5 : 1, and the rest of the circle is seen but quieter than the
arc. The round medal of a level is white in every look, so there the ring keeps the colours for white.
