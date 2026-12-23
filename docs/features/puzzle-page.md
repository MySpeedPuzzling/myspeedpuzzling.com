# The puzzle page's top

How `/puzzle/{id}` starts: the picture first, then what the puzzle is, what you can do and what there is to see. Jan chose
"Picture first" on 2026-12-23. Below it stand the prediction (`insights/estimates.md`) and the rankings
(`puzzle-leaderboard-chart.md`).

## The head

One centred column on every width, `templates/puzzle_detail.html.twig` + `assets/styles/_puzzle-page-head.scss`:

1. **The box**, whole and in its own proportions, at most 250 x 148 px, from 992 px at most 340 px each way. With the ratio
   known (`puzzle_image_ratio`) its place is kept before the picture comes. Behind it its own blurred copy, a CSS
   background of the small preset (the compact bar loads it anyway): the box stays the page's one `<img>` for search
   engines. No picture, no light.
2. **Share** in the corner, beside the name from 992 px. Nothing for a secret puzzle (`sharing.md`).
3. **The name**, whole however long it is: smaller letters over 32 and over 60 characters. Then "500 pieces · Brand" and
   the artists.
4. **One line of facts**: the difficulty (members only), what a solve earns ("3 XP", the whole sentence is the link's
   title), the offers.
5. **The marks** (`_badges`) and "Pending Proposal". Turbo streams put the whole content of `#puzzle-badges-<id>` anew:
   nothing but `_badges` may stand in it.
6. **The buttons in one row**: Add time, the stopwatch (its icon alone on a phone, always with its name for screen readers;
   its word from 576 px, in the 340 px column only beside a short label), the menu. The plus goes for labels over 20
   letters and below 360 px. 44 px high, 48 px in the Android app.
7. **The chips**: Insights, "9 photos", the tips and questions, Details. A chip opens its panel right below or leads to a
   page. One line that scrolls sideways on a phone, wrapping from 768 px. The words of the Q&A chip:
   `home-feed/phase-5-puzzle-qa.md` "The chip".

From 992 px the same column stands left of the rankings and the tips and questions are always open, last in it (`order`).

## Guards

`PuzzleDetailControllerTest`, `PuzzleDetailQueryBudgetTest` (the page's statements), `SharingButtonsTest`, `PuzzleQaTest`,
`ResultPhotosGridTest`, `ProgressionPagesTest` (the XP). A guest's page is the same for every guest: the shared cache
keeps it.
