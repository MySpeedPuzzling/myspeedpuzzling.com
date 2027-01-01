---
paths:
  - "translations/**"
  - ".claude/skills/missing-translations/**"
---

# Translations and wording

Loaded when you edit the message catalogues. 6 locales: en (source), cs, de, es, fr, ja. Every key a job introduces
exists in all six before the PR / feature request is done (skill `missing-translations` checks at scale).

**How we speak to the reader:** in everything a player sees we say **du** in German and **ty** in Czech (Jan, 2026-12): small
letters ("du", "dein"), the imperative as people say it ("suche", never "such"). Two people and more (a pair, a team, a
league's players) are "ihr" / "vy". Czech avoids forms that depend on the reader's gender ("puzzle, která máš složená", not
"jsi složil"); another player's action has both ("půjčil(a)"). **Organisers are spoken to the same way** (Jan, 2026-12-26):
they are puzzlers too, and most of their pages said "ty" already. **E-mails too** (Jan, 2026-12-28), to one reader and without
gendered forms ("díky za vyzkoušení", never "že jsi to vyzkoušel/a"; `OrganisersInformalTest`). **Formal stay** ("Sie" / "vy")
only legal texts.
"Sie" and "Ihr" often mean "they" and "their": read the sentence, never search and replace. "Odhlásilo tě to", never "Byli jste
odhlášeni" (no gender).
**French says "vous"**, to players too, also in what one player sends another in their own name (`*.chat.*`); a
sentence that begins with a verb as well ("Réessayez", never "Réessaie"). `FrenchVousTest` finds tu / toi / ton / ta / tes / te / t'.
The one exception: predictions say "tu" to one player (`recap_prediction`, `insights.estimate`, `added_time_recap`,
`puzzle_intelligence.prediction`; Jan 2026-12-14, `RecapTextsTest`).
**Spanish is one for Spain and Latin America**: one person is "tú" (hosts of an online competition "usted"), several are
"ustedes", never "vosotros" ("pueden", "armaron", an imperative "Esperen"). Best without a person ("El tiempo juntos",
"Solo tú y tu equipo pueden verlo"), because "su" can also mean his, her and their. `SpanishUstedesTest` finds the forms.
**A country's name never stands inside a sentence** ("aus Niederlande", "in United States" want an article or a case): it
comes last after a colon ("Noch keine Zeiten: Niederlande") or in brackets, else the sentence says "this country" / "your country".
**English dates are British** (Jan 2026-12): "8 Oct 2026", "8 October 2026", "19:30" - never "Oct 8", "10 pm". The formatters
do it by themselves (`DateLocale`, `assets/date_locale.js`; `EnglishDatesTest`); a date written into a text is ours to get
right. An example of what one may type keeps "6 pm".

Words and texts the features fixed on purpose (the reason is in the feature's entry under `.claude/rules/features/`):

- **Never "suspicious"** in anything a person reads - "Needs verification" / "Awaiting verification" (results.md, time verification).
- **Never "rival"** for the compare feature or "Someone at your speed" (players.md, Compare).
- **"Someone was faster than you"** in Home's feed and its notification (`home_feed.card.beat_your_time*`, `home_feed.settings.kind.beat_your_time`, `notifications.faster.*`, `native_app.push.title.faster`, `native_app.push.categories.faster.*`, `native_app.push.faster_body*`, `edit_profile.notify_faster`, home-feed.md): neutral, "was
  faster than you on …" - never "defeated" / "beat you" (cs never "porazil": "byl/a rychlejší než ty").
- **"Add a solve"** is the one name of the button that opens the add form, because a relaxed solve has no time (Jan 2027-01-01: Přidat
  složení, Ergebnis eintragen, Añadir resolución, Ajouter une résolution, 記録を追加); "Add another solve" after a saved one. "Add a
  time" only where a clock has just stopped (`stopwatch.finish`) or the sentence needs a time (`AddASolveWordTest`).
- **"This device" / "your device"** for what the app runs on, never "phone": an iPad is none (2027-01-01; cs zařízení, de Gerät, es dispositivo, fr
  appareil, ja 端末). "Phone" stays where one is meant: a phone's camera that scans a code, the phone with the two-factor app, a
  phone number, online events' pages and the page a competitor opens at an event (`competitor_page.proposal.offline`, `.sign_in_again`,
  `.reload`, `time_proposal.reason.clock_ahead`) - both until March 2027.
- **"Follow"**, never "favorite", for people (Jan 2026-12-26): the button Follow / Following, the filter Following, the page and
  menu "People you follow". One list as before: code, addresses and the API keep `favorite`. Pages of online events never had it.
- **"Everybody / Only people I choose / Only me"** say who sees a player's own collections and lists (Jan 2026-12-27; de Alle /
  Nur Personen, die ich auswähle / Nur ich) - never "Public", "Private" or "Visibility" as the state's name; one key set,
  `collections.form.visibility.*`. Galleries add "On my profile" and "Anyone with the link"; organizations have their own words.
- **"Spot"**, never "place", for a person's seat at an event, in a round, pair or team (registration, waitlists, claims; Jan
  2026-12-27) - "place" is the ranking ("the place in that round"), a seat at a table, a town or venue, and the position in a
  waitlist. English only: the other languages keep the word they have.
- **The skill tier has one name** (docs/design-system/decisions/puzzles-and-results.md, `pline`): fr "niveau de compétence", es "nivel de habilidad", cs "úroveň
  dovedností"; where it must be short "Compétence", "Habilidad", "Dovednost". Never "niveau", "nivel", "úroveň" alone: that is the XP level.
- **Leagues** (`league*` blocks, leagues.md): people read team, player, week (or **round** - a league's own word for one date, its texts in `league_round.*`, league-divisions.md; event rounds stay "nights"), night, league, division, **side** (a team-of-teams group - never "group" except the wizard's "Do teams play in different groups?") - never "edition", "leg", "entrant", "standing" or "rival" (the one exemption: the wizard card's "… add up to a final standing"). "The ticketing export", never a vendor's name.
- German: the join link of an online event is **"Beitrittslink"**, never "Anmeldelink" - that word is the sign-in link of our
  e-mails and an event's link to an outside registration.
- **The place where all puzzles are is the "puzzle database"**, never "catalogue": cs databáze puzzlí, de Puzzle-Datenbank, es base de
  datos de puzzles, fr base de données de puzzles, ja パズルデータベース; "database" alone where the sentence names puzzles already.
  `PuzzleDatabaseWordTest` finds the old word and lists what keeps it (legal text, moderators, a badge's name; "catalogue number" is the brand's).
- The puzzle code field is called **Brand code** in every locale (catalogue.md, puzzle names and codes).
- E-mail preheaders: key `<email>.preheader`, all 6 locales, under 90 characters (email.md, transactional e-mails).
- Every plural text under `compete` / `online_rounds` renders for every count in every locale - `OnlinePluralMessagesTest` (events.md, online competitions).
- Members-only features: `membership.benefits.items.*` change together with `templates/membership/_benefits.html.twig` (root CLAUDE.md).
- Texts read by the browser go through `browser_translation()` (raw message + the catalogue's locale) so `assets/translation_choice.js` picks plural forms like PHP (players.md, live activity feed).
- `[[timelapse]]…[[/timelapse]]` and `[[cloudflare_storage]]…` in `privacy_policy.content_v2` / `data_deletion.content` mark passages shown only where that switch is on (`legal_text_parts`, venue.md §7): the same markers in every locale.
- **An address without a language** never changes the player's saved one (`UserLocaleListener`). When it says something or leads to a page, its route sets `SPEAKS_PLAYER_LOCALE` (the reader's language, never shared-cached) - `LanguageLessAddressTest`.
