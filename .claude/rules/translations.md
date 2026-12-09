---
paths:
  - "translations/**"
  - ".claude/skills/missing-translations/**"
---

# Translations and wording

Loaded when you edit the message catalogues. 6 locales: en (source), cs, de, es, fr, ja. Every key a job introduces
exists in all six before the PR / feature request is done (skill `missing-translations` checks at scale).

Words and texts the features fixed on purpose (the reason is in the feature's entry under `.claude/rules/features/`):

- **Never "suspicious"** in anything a person reads - "Needs verification" / "Awaiting verification" (results.md, time verification).
- **Never "rival"** for the compare feature or "Someone at your speed" (players.md, Compare).
- **"Someone was faster than you"** in Home's feed (`home_feed.card.beat_your_time*`, `home_feed.settings.kind.beat_your_time`, home-feed.md): neutral, "was
  faster than you on …" - never "defeated" / "beat you" (cs never "porazil": "byl/a rychlejší než ty").
- **Leagues** (`league*` blocks, leagues.md): people read team, player, week, night, league, division, **side** (a team-of-teams group - never "group" except the wizard's "Do teams play in different groups?") - never "edition", "leg", "entrant", "standing" or "rival" (the one exemption: the wizard card's "… add up to a final standing"). "The ticketing export", never a vendor's name.
- The puzzle code field is called **Brand code** in every locale (catalogue.md, puzzle names and codes).
- E-mail preheaders: key `<email>.preheader`, all 6 locales, under 90 characters (email.md, transactional e-mails).
- Every plural text under `compete` / `online_rounds` renders for every count in every locale - `OnlinePluralMessagesTest` (events.md, online competitions).
- Members-only features: `membership.benefits.items.*` change together with `templates/membership/_benefits.html.twig` (root CLAUDE.md).
- **Home, never "Hub"** in every locale: `menu.hub` = `hub.title` = `native_app.titles.home` (URLs `/hub` stay) - navigation.md, `NavigationWordsTest::testNoHubLeft`.
- **Spanish says "puzzle(s)", never "puzle(s)"** - also the apps' Spanish tab label (navigation.md, `NavigationWordsTest::testSpanishSaysPuzzles`).
- **The web's place labels are the apps' tab words** `native_app.titles.*`: `menu.hub`, `menu.puzzles_overview`, `menu.puzzle_add`, `menu.community` - change both together (es Add = "Añadir"); navigation.md, `NavigationWordsTest::testTheWebsPlacesAreTheAppsTabWords`.
- **German bar label "Events"** via `menu.events_short`; event pages and titles keep "Veranstaltungen" (navigation.md).
- **The guides' "where" lines** (`onboarding.guide.*.where`, `import_guide.newcomer.where`) name items through placeholders (`%me%`, `%add%`, `%edit_profile%`, `%import%`…) that the templates fill with the items' own labels - never type a menu label into them, never "avatar menu" (`NavigationWordsTest::testTheGuidesSayWhereThingsAreNow`).
- Texts read by the browser go through `browser_translation()` (raw message + the catalogue's locale) so `assets/translation_choice.js` picks plural forms like PHP (players.md, live activity feed).
