---
paths:
  - "templates/puzzle_detail.html.twig"
  - "src/Controller/PuzzleDetailController.php"
  - "assets/styles/_puzzle-page-head.scss"
  - "docs/features/puzzle-page.md"
---

# The puzzle page's top

Design of record: `docs/features/puzzle-page.md` - read it first, update both.

- **One centred column on every width**: box in its own light → Share → name → one line of facts → marks → buttons in one row
  → chips (`_puzzle-page-head.scss`); from 992 px it is the 340 px column left of the rankings.
- **Turbo streams replace the whole content of `#puzzle-badges-<id>`**: nothing but `_badges` may stand in it (the offers and
  "Pending Proposal" stood there once and were gone after the first wishlist click).
- The light behind the box is a CSS background, never a second `<img>` (catalogue.md "A puzzle page's Google preview").
- The difficulty word is for members only; XP without it for everybody else. A free player's lock is the prediction card's.
- A chip opens a panel or leads to a page; a gallery never stands on the page itself. No statement for the head alone
  (`PuzzleDetailQueryBudgetTest`), a guest's page is the same for every guest.
- The rest of the page: leaderboard and chart `results.md` / `docs/features/puzzle-leaderboard-chart.md`, prediction
  `insights.md`, tips and questions `home-feed.md`, boxes `multi-box.md`.
