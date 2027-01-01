---
paths:
  - "src/Controller/MonthRecap/**"
  - "src/Services/MonthRecap/**"
  - "src/Value/MonthRecapCalendar.php"
  - "src/Results/MonthRecap*.php"
  - "src/Query/GetPlayerMonthRecap.php"
  - "src/Query/GetMonthRecapCardAnswers.php"
  - "src/Entity/MonthRecapCard.php"
  - "src/Repository/MonthRecapCardRepository.php"
  - "src/Message/*MonthRecap*.php"
  - "src/MessageHandler/*MonthRecap*.php"
  - "src/Twig/MonthRecapTwigExtension.php"
  - "templates/month_recap/**"
  - "assets/result_picture/**"
  - "assets/controllers/month_recap_controller.js"
  - "assets/controllers/month_card_controller.js"
  - "assets/styles/_month-recap.scss"
  - "tests/Controller/MonthRecap/**"
  - "tests/Services/MonthRecap/**"
  - "tests/MonthRecap*.php"
  - "tests/month-recap-harness.mjs"
  - "docs/features/month-recap.md"
---

# The month recap: the card and the carousel

Design of record: `docs/features/month-recap.md`. Free for everybody. The first one is December 2026, on 1 January 2027.

- **Nothing before its day**: `Value\MonthRecapCalendar` is the only place that decides (the player's own day; without a zone
  the last one of their country, without a country of the world). The card: days 1-10. No env switch: the date is the gate.
- **No trace**: without a solve in the month, in an app before 1.2.0, after × or sharing, `month_recap_card()` is null and neither the card
  nor its address is in the page (`MonthRecapPagesTest::assertNoTrace`).
- The apps: only a shell with the `picture-share` component (`MonthRecapAvailability::canShareAMonth()`,
  `docs/features/mobile-apps/share-studio.md`); all pages go to it at once, iOS says whether they were shared, Android never.
- One card at a time: the month before Puzzled, on Home only (not on the profile since 2026-12-26). A new card there joins that order; it is `SeasonCard`, under the page's one notice.
- The line and the letters come in a **lazy frame**; the title and the link never wait for it. Nothing slow in the page itself.
- Counting is Puzzled's (`YearRecapPersonResults`) through the one class `GetPlayerMonthRecap`; a held back picture takes the
  player's photos with it; teammates are only counted, never named.
- `carousel.js` and both controllers **have no words of their own**: pictures are written with `MonthRecapFacts`
  (`month_recap.*`), buttons with the template's `texts`, plurals ready for every count. `MonthRecapScriptTest` draws every page
  in every look and fails on a word the server did not send. New page or look: add its names in all 6 languages.
- The card's pictures come from the image host and lock their canvas: `renderLetters()` draws on canvases of its own, never on
  the engine's shared `scratch` ones, or the editor's export would fail afterwards. The editor's come from this site
  (`month_recap_picture`).
- **A picture's address must end in `.jpg`**, whatever the file is, and hold nothing readable: CrowdSec's
  `http-crawl-non_statics` bans an IP after about 40 different non-static GETs (one editor asks for up to 240), and a stored
  path carries the uploader's player id. Same address every time (a day in the browser's cache). `MonthRecapPictures` only.
- Share and Save wait for the pictures the set draws (`usedBy()`), 8 s at most, never for the whole month. A picture that comes
  never rebuilds the panel while a field is focused; a field writes to the page it was made for (`this.writing`).
- "My times" off takes every time away: a new statistic that is a time goes into `TIMES` in `carousel.js`.
- **The way back**: × and sharing end only the card. "Share your December" (`month_recap/_share_button.html.twig`, the card's words) stays in Statistics
  and in the owner's activity calendar for every finished month with a solve, no last day; the message after sharing or saving says so.
- The Twig functions run inside Home, Statistics and the calendar: they catch everything, log and show nothing.
- `engine.js` is shared with the live picture editor: after a change there run `ResultPictureScriptTest` too.
- The notice "Your December is ready" is off until a yes (`docs/features/quiet-notices.md`): × and sharing end it like the card. No e-mail about it without Jan's yes.
- The foot of every page is the picture editor's (`signature()` in `engine.js`): the player's short address `/@code` only together with their name.
