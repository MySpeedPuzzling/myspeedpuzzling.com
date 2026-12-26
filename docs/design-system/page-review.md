# Page by page to the new standard

`DESIGN.md` says where we are going. We do not redesign everything at once: a page moves when somebody works on it. Jan,
2026-12-22: "any design changes made now must go to review so we do not create something i dislike - this is sensitive because
users are already used to our design".

## How a look gets decided: the design lab

1. **One component at a time** (a feed card, a button, a switch), never a whole page at once.
2. The lab shows today's version and two or three variants with real puzzles, as the web, the iPhone app and the Android app,
   and all picks together on whole screens.
3. Jan picks and comments. The pick goes into `DESIGN.md` as a rule, into the component's page ([index](README.md)) and into the shared partial or Sass once, **for every page at
   the same time**: a button must never look different on two pages. The reason, and what was turned down, goes into
   [decisions.md](decisions.md) in the same change. Read "How we decide" there before drawing anything.
4. That shared change is its own PR, compared with the picked picture on real pages (web, both apps, guest / member /
   non-member, 320 px, long German). A pick is Jan's yes for what its picture shows; a state no picture shows keeps today's
   look or is asked about.
5. Shared parts touch other people's work: tell the other sessions which page or component comes next, before it starts.
6. After the deploy the changed pages are looked at on production.

What the native shells draw (bars, tabs, Back, the search screen) is not drawn again in the web.

## You worked on a page: review it

Look at it at 390 px and at 1280 px, signed in, with real content. Answer with yes or no:

1. Which question does the page answer? Is the answer in the first phone screen?
2. Is there exactly one solid coral button, or none?
3. Is coral only on actions, on what is selected, on "you" and on small leading icons?
4. Is every fact, control and link there only once?
5. Does every choice use the look for its job (one of a few, sister pages, filter, many)?
6. At most one notice above the content? Does nothing floating cover data?
7. Is every name whole? Also in German, with two names, without a photo?
8. No box in a box, no coloured frame, no capitals, no small label above a heading?
9. Do the empty, loading, error and locked states say what to do?
10. Would someone who used this page yesterday find everything in the same place?
11. In the apps: no second Back, 44 / 48 px to touch, no jump while loading?

Small gaps in what you touched: fix them in the same PR. Bigger ones: one line in the table below, and tell Jan.

The **add-result form** is changed only on purpose, in a PR of its own, tested in a browser on all three platforms.

## Known gaps (seen 2026-12-22)

| Page | Gap |
|---|---|
| Puzzle detail | seven status pills in six colours; Solo / Pair / Team twice in two looks; filled coral table head; the times start on the second phone screen |
| Puzzle database | a coral ⋯ in every row; event names cut; coral group for week / month on the web only |
| Own profile | up to three notices above the content; Share is the loudest button |
| Library | seven icon tile colours without a meaning |
| Add result | "Required" on every field, a hint under most; choices in three looks |
| Marketplace | orange words on orange; filled badges and a dark strip in every card; Filters alone in a card |
| Insights, Membership | small capital labels above headings |
| Compare pill | covers times at the end of a list |
| Event page, once it is over | "Add my time" and "Final standings" are both solid |
| Event page, a competitor | "Your competitor page" is solid, and can be there twice |
| Event page, online timing | "Open my competition page" is solid beside the header's button |
| Event page, a draft | "Publish" is solid; not looked at beside the header's button |
