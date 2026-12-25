# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

The iOS and Android apps are Hotwire Native shells around this same website, so the record stays `web`. What each
platform needs on top of that is under Capabilities and Constraints.

## Users

**Every puzzler comes first** (decided 2026-12-22). When a screen has to choose, it serves the hobby puzzler on a phone:
someone who tracks the puzzles they solved, watches their own progress and keeps their collection in order.

Others, important but second:

- **Speed puzzlers** time themselves, compare results on the same puzzle and take part in competitions.
- **Organisers** run events, leagues and online competitions, often on a laptop, on the day under time pressure.
- **Moderators** keep the puzzle catalogue correct and work through queues.

Typical moments: just after the last piece (add the result quickly, one hand, tired eyes); on the sofa, browsing what
others solved; in a shop or at a swap table, checking whether a puzzle is already at home; at an event, looking for a
round, a table or a result.

## Product Purpose

MySpeedPuzzling keeps everything about a person's puzzling in one place: solved puzzles and times, progress, collection,
wishlist, lending and selling, events and the community. Success is a puzzler who comes back after every puzzle because
adding it was quick and what they saw afterwards was worth it.

## Positioning

"Your puzzles, all in one place." The catalogue, the results of the whole community on the same puzzle and the person's
own collection are one connected thing: a time means something because others solved the same box.

## Operating Context

- Mostly phones, in the browser or in the apps. Organiser tools and spreadsheets are mostly used on a computer; stage
  displays run on a projector; name tags, table sheets and labels are printed.
- Six languages: English (source), Czech, German, Spanish, French, Japanese. German and French texts run long, Japanese
  wraps differently.
- Real content is uneven: long puzzle names, several names for one puzzle, missing pictures, players without a name
  (`#CODE`), first results with nothing to compare.

## Capabilities and Constraints

- **Three platforms, each its own way.** The web stays a good website, iOS behaves like iOS, Android like Android. The
  shells already have native Back, tab bar and search; a page never adds a second one. Rules: `CLAUDE.md` "Three
  platforms", `docs/features/mobile-apps/`.
- **Stack:** Symfony, Twig, Turbo, Stimulus, Live Components, Bootstrap 5.2 (prefix `cz-`), Sass. No React, no Tailwind.
- **Privacy is part of every list:** private players, blocked players, unverified times, drafts and secret puzzles
  (`.claude/rules/queries.md`).
- **Forms ask only what the system cannot work out itself.**
- **The add-result form is the most important flow.** It must never break or get slower.
- **SEO never costs usability:** text written for search engines stays at the bottom of a page.
- **Words fixed on purpose:** `.claude/rules/translations.md` (never "suspicious", never "rival", "Brand code" …).

## Brand Commitments

- Name: MySpeedPuzzling. Logo: a stopwatch merged with a jigsaw piece, used exactly as it is, never redrawn.
- Brand colour: coral. The mascot is hand-made; it is never described or replaced as generated art.
- Voice: warm, plain, encouraging, a light joke where it fits. Never blames the player for a problem we detected, never
  makes a slow time feel bad. Lead with tracking and community; competing is an option, not the entry ticket.

## Evidence on Hand

- Live numbers come from the database (`CommunityShowcase`, `CatalogueStatsProvider`) - never typed into a template.
- Puzzle box photos and players' own photos are the real imagery. Illustrations: `docs/design-system/prompts`.
- There are no customer quotes or press logos to use. Never invent testimonials, numbers or players.

## Product Principles

1. **What people came for is at the top.** Explanations, settings and SEO text come after it.
2. **Ask less, know more.** Hide a question whose answer is already known.
3. **One clear next step**, and a quiet but always visible way out.
4. **Good for the first puzzle and for the thousandth.** Empty, small and huge accounts all look right.
5. **The same thing looks the same everywhere.** Reuse the shared part before drawing a new one.

## Accessibility & Inclusion

- **Text people read meets WCAG AA contrast**, with one exception Jan chose on 2026-12-22 after seeing the alternatives: coral
  (white on coral buttons, coral links) stays. Coral never carries information alone. Grey words are #5b6478 (Jan, 2026-12-25), not
  yet on the online event's pages and displays; the embedded table keeps its grey. The paler grey is for icons, lines and what is
  switched off.
- Touch targets of 44 px, visible keyboard focus, meaning never carried by colour alone, reduced motion respected.
