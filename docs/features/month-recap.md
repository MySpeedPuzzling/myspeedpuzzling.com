# The month recap: the card and the carousel

A player's finished month as pictures for Instagram: a ready set of up to ten pages they can change, and a card that says
"Your December is ready" in the first days of the next month. Approved by Jan 2026-12-16 (card design "Letters", first recap
December 2026 shown on 1 January 2027, free for everybody). The sibling of the picture editor for one result
([result-picture.md](result-picture.md)), whose drawing helpers it uses.

## When a month opens

`Value\MonthRecapCalendar` (pure, tested on its own) decides, always in **the player's own day**:

- their time zone; without one (40 % of the players who puzzled in November 2026) the zone of their country where the day
  starts last; without a country the last zone of the world. So "nothing before the 1st" holds for everybody, at the price of
  a card that comes some hours late.
- **The card**: days 1-10 of a month, about the month before, the first one about December 2026.
- **The editor and its button in Statistics and the calendar**: every finished month with a solve, from 1 January 2027 on. Admins may open them
  before that day (to look at it on production); the card has no such exception.

The zone decides only *when*. What belongs to a month is the calendar month of the stored dates, as on every other page.

## What is counted

One query class, `GetPlayerMonthRecap`: Puzzled's rule (`YearRecapPersonResults`, as `GetPlayerMonthSoFar` on the result
page) - own results and every pair or team the player was in, never a suspicious time or a secret puzzle; an unfinished result
adds its pieces and its time, but is no solve; an official (imported) result is a solve without a time; a result known only
to its year is in no month. Hidden results are not in `puzzle_solving_time` until they are released, so they can not slip in.

- A puzzle whose picture is still held back has neither its picture nor the player's photos of it.
- Teammates are never named: a page says only how many puzzles were solved with friends.
- Photos are those the player may edit, as in the picture editor. A player with a private profile starts with their name
  switched off.
- A personal best is a solo time faster than every earlier solo time of the same player on that puzzle.
- No place in any ranking anywhere.

## The card

`month_recap/_card.html.twig` on Home (web, and the apps from 1.2.0; on the own profile too until 2026-12-26), behind the Twig function `month_recap_card()`: null for a
visitor, in an older app, outside days 1-10, without a solve in the month, after × or after sharing - and then nothing of it is in
the page, not even the address. The title and the link are in the page; the line and the letters come in a lazy frame with its
room kept, so a slow or broken answer costs the page nothing and the card still opens the recap.

- Never two cards: the month goes before Puzzled.
- × = `month_recap_card.hidden_at` for this month, on all devices. Sharing or saving the recap = `shared_at`; a card on the page
  under the editor goes at the same moment (`tellMonthShared()`).
- **Left in peace**: the third card hidden in a row is the last (a shared one before it starts the count again). Counted in
  answered cards, not calendar months, so it also works for somebody who puzzles every other month. Kept as
  `left_in_peace_at` on that third card, so nothing but the player's own wish ends it - sharing a month from Statistics does
  not. Statistics then offers "Show the card again", which clears the marks.
- A failure of any of its questions is logged (a warning) and the page is shown without the card.

## The way back

"Share your December" (`month_recap/_share_button.html.twig`, `month_recap_link()`), an outlined button for the owner alone, in the
words of the card: in **Statistics** under the period and in the **activity calendar** under the month's name. Every finished
month with a solve has it, without a last day, also the months before the first card. × and sharing end the card only.

- **After sharing or saving** the message adds "You can find the month in Statistics any time", the sentence × says: the card
  leaves Home at that moment. Android never tells whether the pages were shared, so nothing is said there and the card stays.
- Why (1 January 2027): the link in Statistics said "Make pictures of this month to share" in plain text. A player who knew the card
  looked under December and did not recognise it; the calendar, where people also look at a month, had none. So: the card's
  words, a button, both places. Turned down: anything more on Home.

## The editor

`/{_locale}/my-month/{YYYY-MM}` (`month_recap`), the owner only - there is no player in the address. A month that is not
finished or has no solve leads to Statistics. So does an app before 1.2.0: it takes one picture at a time. An app with the
`picture-share` component has all of it ([share-studio.md](mobile-apps/share-studio.md)): Share gives it all the pages, Save
puts them into Photos in their order.

- **Ready sets** (Big letters, The whole story, Photo album, Exhibition, Just one page), **Design** (look, colour, the layer
  running through the pages, name and times), **This page** (statistics, pictures, words) and **Pages** (order, add, remove).
- `assets/result_picture/carousel.js` draws, `assets/controllers/month_recap_controller.js` is the editor. Neither knows a
  word: every text comes from `MonthRecapFacts` (written into pictures) or the template (buttons), with the plurals done.
- Pictures: small ones (400 px) for walls and letters, the 1200 px rendition only for pages showing few of them. They come
  from this site (`month_recap_picture`) - a canvas that drew a picture of the images host can not
  always be saved (result-picture.md "Why the pictures come from the site"). The editor opens with what is there after the
  first pictures; a picture that does not come is left out. Never more than four requests at once, small and large together; the
  pictures the pages show go first (`carousel.usedBy()` draws the set very small and listens), the rest of the month takes two
  places behind them.
- **Share and Save wait for the pictures of the pages only**, at most 8 s ("Loading pictures…" on the button), then go without
  those that did not come; once they are here the next tap makes the pages anew.
  A change made meanwhile counts at once and shares the same 8 s. A page whose chosen pictures did not come shows its own
  default ones, never an empty page.
- The buttons are out of sight, their place kept, until the script knows how many pages the month opens with; then they have their
  words and their width at once (`tellActions()`), also while the first pictures are on their way. Only the number can still change:
  a page whose pictures all failed is left out. When the script takes longer than a second, a grey shape stands in the main button's
  place, together with the picture's grey place.
- The service worker leaves these pictures alone (and the result picture's): its image cache has no owner and holds 200.
- **A picture's address** is its stored path, encrypted for the player (`MonthRecapPictures`): a teammate's photo carries the
  teammate's id in its path. It **always ends in `.jpg`**, whatever the file is - CrowdSec's `http-crawl-non_statics` bans an
  IP after about 40 different addresses without a static ending - and is the same every time, so the browser keeps the
  picture for a day.
- At most 120 covers and 120 photos; a puzzle solved again gives way to one not shown yet. The wall holds all 120 in every
  look and shape (`testAMonthFullOfPuzzlesFillsTheWall`).
- "The one that fought back" is always the slowest puzzle for its pieces (from two times on, else the page is not offered);
  the player may put another picture there.
- Out: a phone that shares files gets all the pages in order in its share window; any other browser saves one zip (one page =
  one jpg). Making the files waits for the pictures still on their way.

## Left out on purpose

- An e-mail about it: waits for Jan. The notification came in December 2026, off until a yes ([quiet-notices.md](quiet-notices.md) "Your month is ready"):
  × or sharing ends it as well, and the offer to be told next time stands under the card.
- "Instagram story" for a recap: Instagram's story editor takes one background, not ten pages. The share window has Instagram.
