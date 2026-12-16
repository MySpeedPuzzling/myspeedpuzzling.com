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
- Board: whoever took part; solo among solo (names only followed people who are not private), pairs/teams among their kind (no names). Month: whoever took part. Else 404.
- Nothing long stands above "What next": never more than four tries as bars (`RecapTriesBuilder`), the rest behind a button.
- The drawings (small pictures over the facts, the dot chart, bars, stairs, squares) are server-made SVG/CSS from numbers that
  are there anyway; the words stand in HTML beside them. Level tile = the Live component with `display: contents` boxes.
- What the approved drawing has and the page has not is listed in the doc with its reason - keep that list true.
- Members-only: prediction, the list of tries (player or admin only), rating and skill. No lock on the first screen.
- "Add your photo" (`result_photo_controller.js`) sends through the picture editor's route and never leaves the page; without the
  script it is a link to the edit form. Only for who may edit the result, up to `ResultPhoto::MAX_PHOTOS`, never an imported one.
- The add form and its handlers are never touched for this page.
