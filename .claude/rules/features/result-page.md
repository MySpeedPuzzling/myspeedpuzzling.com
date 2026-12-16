---
paths:
  - "templates/result_page/**"
  - "templates/added_time_recap.html.twig"
  - "src/Controller/ResultPage/**"
  - "src/Controller/AddedTimeRecapController.php"
  - "src/Services/Recap/**"
  - "src/Query/GetPlayerMonthSoFar.php"
  - "assets/controllers/result_hero_controller.js"
  - "assets/controllers/optional_frame_controller.js"
  - "assets/styles/_result-page.scss"
  - "docs/features/result-page.md"
---

# The result page (after a saved time)

Design of record: `docs/features/result-page.md`.

- The first answer holds the whole result (picture address, time, words, facts, Share); anything slow or able to fail is a
  frame after it (`result-board`, `result-month`) with `optional-frame`, which hides itself on an error.
- Words and facts are decided in `RecapHeroBuilder`, never in Twig. Never "slow", never a low place.
- `SolvedPuzzleDetail::$players` are the **others** of a pair/team: people = 1 + count.
- Board: solo, the player only, names only followed people who are not private. Month: whoever took part. Else 404.
- Members-only: prediction, the list of tries (player or admin only), rating and skill. No lock on the first screen.
- The add form and its handlers are never touched for this page.
