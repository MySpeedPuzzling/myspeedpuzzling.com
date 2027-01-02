# Why: buttons, choices, filters, forms and windows

Part of [Why it looks like this](../decisions.md): how to read an entry and the principles (the numbers in brackets) are
there. A "… Rule" in quotes stands in [DESIGN.md](../../../DESIGN.md#components).

## Buttons and what they do

### Buttons (`buttons`, 23 December, live)

- **What:** round ends, one coral, the others white with a grey line; one row. "The One Button Rule".
- **The problem:** two coral buttons side by side, one with a glow.
- **Why this one:** Jan's pick, with his changes: more room at both ends, always one row, the stopwatch as its icon alone on
  a phone and called "Stopwatch". Why round and not the gently rounded ones: reason not recorded.
- **Turned down:** gently rounded corners; a second button on pale coral (warmer, louder).

### A button that stands alone on a wide screen (29 December, live)

- **What:** from 576 px it is at most 28rem wide, on a computer too. In the middle where the page's text stands in the middle, else
  where the text begins.
- **The problem:** the phone's button over the whole width became a bar of 700 px on a tablet and 1,040 px on a computer.
- **Why 28rem:** the buttons of the two-step sign-in pages have it already, and it grows with the letters.
- **In the apps only (1 January 2027):** "Add a solve" on a puzzle's page and "Competition result" in the form of a result are at most as wide from
  744 px, where the apps came to the iPad. The website was not to change with it, so they have a class of their own (`.lone-button-in-apps`).

### A field on a wide screen (30 December)

- **What:** from 576 px a search or writing field is at most 640 px wide, on a computer too.
- **The problem:** one line to type into was up to 990 px wide on a tablet on its side and 1,220 px on a computer.
- **Only a maximum:** fields beside each other keep their columns.
- **The button ends with the fields:** alone at the far edge of the page it stood up to 580 px away from what it sends.
- **Turned down:** the limit on tablets only, the same field would be wider again on a computer; the chat's writing bar, which belongs to its
  conversation and is as wide as that.

### A button while it works (`sending`, 28 December, live)

- **What:** after .4 s a ring turns in the pressed button, in the place of its icon or left of the words. The words stay, a second press
  does nothing. Without a connection the page says that nothing was sent, and that your words are still here.
  [buttons.md](../buttons.md#while-it-works)
- **The problem:** Send and Save only went pale, so on a slow line nobody knew if the tap had counted. Six sign-in buttons changed their
  words, twenty more were meant to and never did.
- **Why this one:** Jan's pick. It comes only when it takes longer than a blink, it works for every button and in every language, and the
  button keeps its width.
- **The ring stands left of the words, not in their place,** ours: what was pressed can still be read. Only a small button and one with
  only an icon give their place to it, there is no room beside them.
- **Saving a result has it too** (30 December). It kept "Saving…" and "Uploading photos… 62%" in the button at first, because a ring cannot
  say how far the photos are. A line above the button says that now, in room that is always there, so Save keeps its word and its place.
- **Turned down:** other words ("Sending…"): every button needs its own in six languages, and the button changes its width. Only pale, as
  before.

### Registration on an event page (`regb`, 26 December, live)

- **What:** "Registration" at the top and the button in the card are both coral; once you are in, the top one is white with a
  tick. The waitlist is white with its hourglass, and the card says in words that the event is full.
- **Why this one:** ours. They are the same step, so people find it from the top and at the card: an exception to one coral
  button (14). The waitlist is no sure place, so its button is quieter; on it, the top one says "On the waitlist" with the hourglass.
  Nobody gets the tick before their first round: it would say they are done. A series' next date has the same button.
- **Turned down:** coral only in the card: always the one that really does it, but at the top nothing calls you to register.
  As before: two coral ones and an orange one, and the top one stayed coral even when you were registered.

### "Registration" while nobody can register (`regc`, 26 December, live)

- **What:** the same word at the same place, only white: before registration opens, after it closes, and where no round is
  on offer. On the day it opens it turns coral. The series' next date too, for events online and in person.
- **The problem:** always coral, it called you to do something you could not do yet, or any more.
- **Why this one:** ours. Coral then always means: you can do it now. The button stays, because the card it leads to says when
  registration opens.
- **Turned down:** coral all the time, as before.

### A button that deletes (`del`, 23 December, live)

- **What:** white with red words.
- **The problem:** it was coral, like every other "go on".
- **Why this one:** ours. The red doesn't shout and nothing invites a tap.
- **Turned down:** solid red with white words: clearly different from coral, but louder.

### Removing something (`undo`, 26 December, live)

- **What:** at once with Undo when nothing is lost (a wish, a favourite, a bare entry in a collection); a question that says
  what goes when something is; always a question for a gallery, a league, an account. [undo.md](../../features/undo.md)
- **People** too: a favourite, the comparison, who may see a profile, a collection or an album. "Clear" in the comparison asks
  only when somebody could not come back, for example because they went private since: then there is no Undo to offer.
- **The questions that stay name what goes:** an offer closes its open requests and the people are told; a result is named by its
  time and puzzle; the return of a loan asks only when it has a note, because the note is deleted with it.
- **The problem:** nearly everything asked, but the same thing on the puzzle page did not.
- **Why this one:** ours. Quick where it can't hurt, careful where it can (11). Several ticked at once still ask:
  Jan's earlier wish. In a collection the question then says how many of them hold something.
- **Undo puts the card back where it was**, ours: a list drawn anew would lose the place, the filter and the rows opened with
  "Show more", and flash white in the apps.
- **Turned down:** always ask (tidying a long wishlist means a question each, and then people say yes without reading); never
  ask (the message is gone after ten seconds, and a second removal hides the first Undo).

### Start and Stop of the stopwatch (`swc`, 26 December, live; online events and the round stopwatch after 28 February)

- **What:** Start green, Stop red as before, both darker (`$success-button`, `$danger-button`): the two colours of the drawing
  he picked. Your own stopwatch only: the pages of an online event and the organisers' round stopwatch follow in March.
- **The problem:** the white word was hard to read, 1.9 to 1 on the light green (now 4.6) and 3.5 to 1 on the pink red (now 5.6),
  which is also close to our coral.
- **Why this one:** ours. You know what a tap will do before you read the word.
- **Turned down:** Start coral, Stop dark: the colour no longer says go or stop. As before: two strong colours of their own, with
  a hard-to-read word.
- **The moderators' pages** have the same green for "Approve", for the same reason (white was 1.9 to 1). Their orange buttons keep the
  light orange with dark words, as time verification already had it (white was 1.9 to 1, dark is 6.4).

### Reset of the stopwatch (`rst`, 26 December, live)

- **What:** Reset asks first, in our own window on the web, in the system's box in the apps, with the same words.
- **The problem:** on the web the measured time was gone with one tap, with no way to get it back. The apps asked already.
- **Why this one:** ours. A time can't be lost by mistake (11), and the website and the apps do the same.
- **Turned down:** no question on the web, as before: one tap less every time you reset.

### A stopwatch for several people with a time for each (`swmode`, `swplist`, `swgo`, 31 December; for everybody since 1 January 2027)

- **What:** his three picks. The kind is chosen where the people are added, "Together" is chosen already. Who is done reads everybody's
  time, the fastest first, and no place numbers. 3, 2, 1 on every phone, the start four seconds after the tap. The code to join stands
  under the clock until the start.
- **Choice rows with a line of explanation, not the switch of two:** a third way (puzzle chess) gets a row of its own, and the two
  names alone do not say what happens to the time.
- **The first of the four seconds says only "Get ready":** the other phones need it to hear of the start, so everybody sees the same 3.
- **Who still puzzles reads "done", never the time** (ours): the time would tell them what they have to beat.
- **The number lies over the digits** (ours): nothing on the page moves when it comes and goes.
- **The code is smaller on a phone** (ours, 1 January), 207 px instead of 240 with its white edge: in the apps the tab bar lay over its last
  rows until one scrolled. The clock above it keeps its place, it stands where it does on the others' phones. In the window it stays 240.
- **"You are in already" is a page with a button, not a jump** (coordinator, 1 January): an app asks for the code's address again on Back,
  and sent on by itself the same stopwatch came back. The price is one more tap for who scans the code a second time.
- **The code stays valid while somebody looks at it** (ours): a table that starts late scans the same one. Later it is in the window
  behind the row for who is late. [stopwatch.md](../../features/stopwatch.md#own-pace)
- **The invitation stands first on the shelf** (ours, 1 January), before the own stopwatches: somebody waits for the answer, and the row is
  gone once it is given. No heading of its own: the sentence says whose stopwatch it is, and it is never cut. Turned down: an own
  running stopwatch before it. Under 360 px its "Open" is the arrow alone: beside the word the German sentence stood in five lines, and the
  whole row is the link. The other rows have short names and keep the word.
- **Its switch is in Privacy, "Who can contact you"** (ours): what others may do is there, what reaches the phone is in Notifications. It says
  "notification", because the switch above it is about messages. [stopwatch.md](../../features/stopwatch.md#the-invitation)

### One clock on several phones (`swwith`, `swpeople`, `swjoin`, 31 December, built 2 January 2027; for nobody until `STOPWATCH_SAME_CLOCK` is on)

- **What:** his three picks of 31 December. The people stand in one row, which says who tapped last, a code is shown in the window, and a late Stop goes
  back and asks once.
- **No third kind to choose** (ours): "Together" is one thing. Whether one phone lies on the table or three is not decided before the
  start, and nobody would know why to choose it.
- **The late Stop is asked about after the time has changed**, in the place of the buttons: as he picked it. Asked first, two phones at one
  table would show two times.
- **The buttons rest for a second after somebody else's tap** (ours): Continue comes up where Stop was, and a thumb is on its way.
- **While it runs nobody is missing** (ours): "1 of 3 has opened it" would read as if something was wrong at a table with one phone. A grey face and a line
  in the window are enough. Before the start the row says who is in and who not yet, but only once somebody has joined.
- **On the shelf it only opens** (ours): a wrong tap in a list would stop the clock for everybody at the table.
- **"Anna saves the result of this stopwatch", without the reason** (coordinator, 2 January): the reason would tell about a block or a private profile.
  A form sent all the same is answered with "Nothing was saved. Your time is still here." (designer): who saves it stands right under that.
- **"Continued by you" without a time after "keep going"** (designer): the clock goes on from the moment of the Stop, twenty minutes ago maybe.
- **"has not joined yet", not "not opened yet"** (designer): somebody may have looked and not joined, and it sounded as if a message had gone out.
  [stopwatch.md](../../features/stopwatch.md#its-page)

### Keeping a game of puzzle chess (`swchguest`, `swchsave`, 31 December; for admins until `PUZZLE_CHESS` is on)

- **What:** his picks. Everybody may play, only saving needs an account. What stays is the game itself, seen by its people alone, and one tap puts
  the puzzle into the solved ones of both, without a time: the edge was built before the clocks ran, and turns take longer.
- **Turned down:** nothing but the result on the screen ("Who won last time?" had no answer); only signed-in people play (many would leave before
  the first game).
- **"Save" stands beside "Play again", the × asks** (ours): a game nobody has decided about is not dropped in silence, and "Keep it" saves it in
  the same tap. "Play again" does not ask, who taps it has just seen "Save".
- **"Which puzzle was it?" is asked after the game, with a button** (ours): a game keeps its puzzle for good, so one tap on a wrong line must not
  be enough.
- **Three sentences for who sees it** (ours): "Only you", "Only you and Tom", "Only the people who played". The last one stands for everybody
  without a name there, who may be a private player.
- **The people one puzzles with open under the name that is touched** (ours, 1 January): the rows of "Who is solving with you?" on the stopwatch. Not
  there before a touch: "Play" stays on the first screen.
- **The windows over a game of puzzle chess: their margins do not grow with the letters** (ours, 1 January). With the largest letters at 320 px the air
  had taken the room, words were cut off and a name stood one letter per line.
- **German "gewinnst mit 0:34 Vorsprung"**, as on the halves: "gewinnst mit 0:34" read like the winner's own time.

### The list behind ⋯ (`dots`, `ddots`, 23 December, live on the web, the phones' own menus from app version 1.5.0)

- **What:** the iPhone's own menu, Android's own sheet, from the bottom on the web, beside its button on a computer. "The
  List Rule".
- **Why this one:** reason not recorded. The lab said for it: the most natural in the apps. Against it: it needs new versions
  of both apps, and until people update they see the web's list. We had suggested the web's list everywhere.
- **Turned down:** beside the button on a phone too: little room at the end of a page, and it doesn't say which puzzle it is
  about.
- **In the apps** (29 December, Jan saw both phones in light and dark: "i love it"): the pick had no title in Apple's menu. A row's list has one after
  all, small and grey, because the menu lies over the row and nothing said which puzzle it was. "New" and the second line under
  "Suggest a change" are left out there, so more of the list is seen at once. [action-lists.md](../action-lists.md#in-the-apps)
- **"Share" of a result has Android's own sign in the Android app** (29 December), as every other Share since 15 December; the box with the
  arrow on every platform was the word of 9 December for the feed.
- On a computer the name on top was turned down: one more line in every list, and the button is right there.
- **In a library every line stands once on the page** (29 December, nothing to see). Closed lists were two thirds of a long page, and a phone
  runs out of memory. Turned down: fetching the list on the tap (a wait, and nothing without a connection), and rules in the browser for
  which line belongs where (two places that decide, one of them wrong some day).
  [action-lists.md](../action-lists.md#in-a-long-list)

### A list that goes on: "Show 50 more" (`more`, 23 December, live)

- **Why this one:** ours. You decide, you know how long the list is, and the end of the page stays in reach.
- **Jan:** the feed goes on by itself, as people know it (5).
- **Turned down:** going on by itself everywhere (one never reaches the end, and a place is hard to find again); pages
  everywhere (you start at the top each time).
- **Use something else when:** the pages have addresses search engines know (a brand's puzzles): then "‹ Page 3 of 24 ›".

### Back to top (`sms`, 26 December, live)

- **What:** the same word at the end of the list, big enough to hit, with an arrow, quiet and dark. **Why this one:** ours.
- **Turned down:** a round button that follows you: it lies on the pictures and close to the bar at the bottom.

### Back keeps your place (27 December, live; online events after 28 February)

- **What:** Back and Forward show the page where you left it, with the rows you had opened, at once and without sliding.
- **The problem:** every Back on the website was a new page load that started at the top: a tap on a puzzle far down a list
  cost the whole way there again.
- **Why this one:** Jan tried it in Safari on his own iPhone: it works, so everybody gets it. The apps always did it.
- **In the apps also the rows you had opened and your filters** (28 December, live). **The problem:** after "Show more" Back
  showed the short list again, on Android without the search and filters.
- **Home still starts at the top.** **Why:** ours: it comes back with its first few cards and what came meanwhile on top of
  them, so the old place would be another card or the footer.
- **The notifications, too** (28 December, live): after Back, and when the bell is opened again on another tab of the
  app, the same lines are marked as new, what was open is open and the place is the same. **Why:** ours: every line leads to a
  page of its own, and coming back for the next one everything counted as seen. **Opened anew with something new in it, it
  starts at the top.** **Why:** ours: news stands there, further down nobody would see it. The website's dropdown stays as it is.

### After editing a result you are where you were (`editback`, 27 December, live)

- **What:** you edit a result in the window over a list. The window closes, the list stands at the same height with the rows
  you had opened, and "Edited information has been saved." floats over it. The same after deleting it in the window, and after
  a change in My data. Recent activity and My data open the window too.
- **The problem:** the list started at the top again and was short again. From Recent activity you ended on another page.
- **Why this one:** Jan's choice, his reason is not recorded. Ours for the window: the list stays under it, so no address has to
  travel along.
- **Delete in the "…" menu of a row** keeps the place too. It led to the top of your results, without your filters.
- **A row of My data opens the window on a phone too**, not only from the wide table. **Why:** a page could only lead back to the
  top of the list. The page is still there for a new tab.
- **When your filter leaves the result out now**, the message says that instead: "Saved. Your filter now hides this result."
  Else a changed result would just be gone. **Turned down:** that sentence after the usual message, four lines on a small phone.
- **When the order moves it**, the page stays where it is and does not go after the row.
- **When there is something to read** ("The photo could not be uploaded right now"), the page starts at the top as before.
  **Why:** such a message stands above the list and does not float: at the old place nobody would see it.
- **Lost:** Home still starts at the top, as on Back. The pages of online events wait until after 28 February 2027.

## One of several

### One of a few (`switch`, 23 December, live)

- **What:** a grey track, the chosen one a white plate with a coral edge and a soft shadow. "The One Look Per Choice Rule".
- **Why this one:** Jan wanted the icons of the add form, recognised at once by people who see badly, and some depth on the
  chosen one. The coral edge is ours: without it the white plate can hardly be told from the track.
- **Turned down:** full coral (it competes with the main button); underlined (looks like tabs, so people expect another
  page).
- **Use something else when:** it leads to another page (tabs), narrows a list (a filter), or the words are long (marks).
- Periods have no icon: the same calendar three times tells nobody anything.

### Choices in a form (`chl`, 26 December, live)

- **What:** big marks, one under another; round for one, square for several; the whole line can be tapped.
- **Why this one:** ours: all answers are seen at once and are easy to hit.
- **Jan added:** where the answer is a **way** and not a value, and needs an icon and an explanation, a box around each
  answer is right: the kinds of event in the wizard. Few of them, on a page, and the answer decides what comes next.
- **The same question has one look:** ours: "who can see it" is big marks everywhere, also where two short words would fit the
  switch.
- **The kinds of a collection stay boxes, in its window too:** it is the same question as on the page.
- **Turned down:** boxes everywhere (tall, and in a window a box in a box); a field that opens a list (answers seen only
  after a tap, right for more than about eight); small buttons side by side (long German answers make an untidy pile).

### Option cards on the organisers' pages (23 December, live)

- **What:** they stay cards. Only a league's settings use plain lines, because there it was three cards inside a card.
- **Why this one:** Jan saw lines and cards side by side on the real pages and liked the cards more. We had agreed on lines
  and built them.
- **What we learned:** designers agreeing with each other is not his look at the page. For a new panel of long choices in a
  card, show him both.

### Notification settings: topics first (`notset`, 30 December)

- **What:** the first page says in one look what you get and where: bell, phone, e-mail. A tap opens the topic, and there each kind has all its
  switches together. [notifications.md](../../features/notifications.md)
- **The problem:** one list of switches, four phone screens long, and about ten more kinds come with the next versions of the apps. To stop
  applause you looked in two places.
- **Why this one:** Jan's pick. He wanted less noise and a quick answer to "what do I get, and how do I stop it?". A new kind adds a line inside a
  topic, the first page stays as short.
- **The price:** one tap more, and people who know the old page learn a new one. The old addresses still lead to the right place.
- **Turned down:** the same page with the phone's part in groups: it grows to five phone screens, and applause still stands in two places.
- **What others may see or do** stands in Privacy: it is no notification.
- **Phone switches only with a phone that receives them:** ours. A switch that does nothing would be one more line to read. In the apps "Turn on" stands
  in their place, so nobody finds something missing and no way to it.

### Points for each division in a league's settings (29 December, live)

- **What:** three answers one under another, as the other rules of that page, each with one line that says what it does; the
  third (the place in the whole round) has a short example. In the league wizard the same question is option cards.
- **The problem:** three short names next to each other do not say what happens to the points.
- **Why this one:** ours: nobody has to try them to know. Another answer than the saved one says at once, before the save, that
  all points are calculated again - only in a league that has played.
- **Turned down:** both at once (points by the whole round and by the division): one league, one answer.

### Your series in the event wizard (`wser`, 26 December, live)

- **What:** each series stays a small card, with the same grey arrow as the cards under it (30 December). **Why this one:** ours, following his choice of the option cards above.
- **Turned down:** a list with lines: the names are easier to read down the page, but on a computer it is taller.

### A league's divisions (`ldiv`, `dldiv`, 26 December, live)

- **What:** two to four short names are the switch; more, or longer ones, become one button that says where you are and
  opens the list, with arrows to the next one. On a phone the list is our sheet, on a computer it opens at the button, in two
  columns from seven names on. A league's sides follow the same rule; its dates stay pills.
- **Short** = together at most about 40 letters, four counted for the space around each: that is what still stands in one
  line in German on a phone 320 px wide (`ShortNames`).
- **The problem:** all names stood at the top, line after line, and the table started far below.
- **Why this one:** ours: the table starts at once and any name fits. **Lost:** the other divisions are one tap away.
- The page opens with the division you play in now. "Find my row" is the small "My row" of the lists of times.
- **Turned down:** one line that slides (with many divisions most names are off the screen); all divisions under each other
  (your table may stand far down); small buttons in lines (every name in sight, but with many still half a phone).
- **Use something else when:** the table stands on a club's own website: there the names stay in sight.

### What is chosen (`chos`, `epil`, 25 and 26 December, live)

- **What:** one coral line of 2 px everywhere, a thin white gap before it on colours and pictures, no pale glow.
- **The problem:** the line differed from page to page, and the picture editor had the site's only dark pills.
- **Why this one:** ours: one sign for one thing (4), seen on every colour (3).
- **Today in a calendar** is not chosen, so it never has the line: its number stands white in a coral circle. Before, today and
  the chosen day had the same line.

### Tabs (`tabs`, 23 December, live)

- **What:** underlined, they slide on a phone; for sister pages only. "The Tabs Rule".
- **Why this one:** ours. The player's pages already had it, and any number of tabs fits, in German too.
- **Turned down:** small pills (look like filters: another page, or fewer things?); three and the rest under "More" (most
  pages hidden).
- **Smaller, closer words on a phone** (27 December): more tabs in view, the same size as in the player's header. All five leaderboards
  fit most phones, and where a row slides, the edge more often cuts a word, which says that there is more. Turned down: a script that
  changes the gaps, because the row would move after it is drawn.
- **The moderators' pages** had rows of their own (Bootstrap's `nav-tabs`). Most were no tabs: open, approved and rejected are less of the
  same list. Now up to three states are the switch, four are pills, because four words with their numbers do not fit a phone.

### Shortcuts of a tab (`mshell`, 27 December, live)

- **What:** the places that belong to Puzzles and to Community stand on that tab's first screen, in one row that slides, icon above the word.
  "The Shortcuts Rule".
- **Why this one:** ours. Jan picked the menu that lies under the page, with this row in its drawing. A menu for everything
  opened each page in whatever tab one was in; a place on its own tab is found again, and the menu gets short.
- **Turned down:** the long menu as it was.
- **Use something else when:** it is a sister page (tabs), or it narrows the list below (a filter).

### From an event to its league's table (30 December, live)

- **What:** "League table" is the last of the grey facts under an event's name, above every tab. The event's Overview also has two
  rows after the rounds to work on: the league, and its table. The league's own pages say "The table now" in the same place,
  and a series with one league has the fact and the rows too: on a phone its rows stand below all its dates.
- **The problem:** an event and a league both have a tab "Overview", but only the league's holds the table, as its last part. An
  event said nothing about its league, so an organiser who had seen the table once did not find it again.
- **Why this one:** ours. Ways are added and nothing moves: people who know where a thing is still find it there. The facts already
  lead to the series, so the league is looked for beside it.
- **After the rounds, not at the top:** what waits today comes first. At the top the rows pushed the day's button to the end of a
  phone's first screen.
- **The cup, not a table:** the small table is the sign of "My data"; the cup already stands for leaderboards.
- **Turned down:** another tab (one more word to slide past on a phone); a new name for one of the two Overviews (a name people
  know); a line of its own under the league's tabs (it pushed the work down); the public page for somebody who may not manage
  the league (it could name a league that is not published).

## Filters

### Above a list (`fbar`, `fdesk`, 23 December, live)

- **What:** the search on top, under it one row of pills, the same on a phone and a computer. [filters.md](../filters.md)
- **The problem:** eleven looks; on one page you could not even see what was on.
- **Why this one:** Jan: the search belongs outside the filters, and the row is like one he knows and likes in another tool.
  Ours: a pill shows its value, so no second row of chips is needed, and the list starts high with two filters or fifteen.
- **Turned down:** one button and chips below it (closest to what was there); a column on the left (too much for a page with
  two filters); an open bar (it grows with every new filter).
- **Use something else when:** it sorts. The order is never a filter and stands on its own at the end.

### The country on Community (`andland`, 28 December, live)

- **What:** in the Android app one button with the country beside the title, as on the iPhone and on the website. It opens the
  same list from the bottom, World and your own country first. Back closes the list.
- **The problem:** Android had a row of its own for it (World, your country, More) above week and month.
- **Why this one:** ours: the same place on Android, iPhone and the website, and one row less before the first names.
- **Turned down:** the row as it was. Your own country is two taps away instead of one, that is the price.

### The sheet on a phone (`fsheet`, 23 December, live)

- **What:** short choices open, long ones as a line. **Why this one:** ours; Jan took it as a try. What is used most is one
  tap away, brands open on their own.
- **Turned down:** everything open (long); one line each (every choice one more tap).
- **Open again when:** people do not find a filter that is folded to a line.

### Filters of your solved puzzles (`solpl`, 25 December, live)

- **What:** all of them stay in sight, up to twelve.
- **Why this one:** reason not recorded. We had suggested six and the rest in "Filters", because on a phone the row slides a
  long way. Until the reason is known, ask before you shorten another row of filters.

### Remember my filters (`keepf`, 29 December, live)

- **What:** a switch at the end of the filters of a list of your own. Switched on, the list opens the way you left it, and a line under
  the count says so.
- **The problem:** whoever always looks at the same part of a list sets the same filters at every visit.
- **Why this one:** Jan's pick. It is off until somebody wants it, so nobody finds puzzles missing without having asked for it, and it stands where the filters are.
- **After a puzzle was added the list opens whole once** (ours): a new puzzle that is not there looks like one that was not saved.
- **"12 of 214 puzzles"** (ours): a number alone would look like the whole list.
- **On this device only, and not deleted when you sign out** (ours): another player on the same phone never gets them, and signing in
  again should not cost the setting.
- **On one's results Solo, Pairs or Teams is kept too**: the switch promises the list the way it was left.
- **Collections and own fields never stand in the address** (ours): an address gets copied and sent, and they are nobody else's business.
- **An event chosen in the marketplace is not kept** (ours): it is for one trip, and after it the marketplace would open nearly empty.
- **The marketplace and the puzzle database say "12 puzzles", not "12 of 214"** (ours): the whole is not yours, so its number says nothing to you.
- **On a puzzle's times, the MSP Rating, Insights, Players, Records and the boards of Level, Achievement Points and Karma too** (30 December; ours, Jan's question said "every list with filters"). We had left them out, as a
  board that is not whole gives a wrong picture. The line about last time answers that: there it stands at every visit and after every reload.
- **Records keep neither the type nor the pieces** (ours): Solo, Pair or Team and 500 or 1000 are other boards, and links lead to one of them.
- **A puzzle with one to four times is always whole** (ours): there are no filters to take one away with.
- **Not in the Puzzle Picker** (Jan, 19 August 2026): its presets do the job, and the plain address sets everything back.
- **Not on an event, a comparison, a club's or somebody else's list, nor a list to work through** (ours): another thing each time, or it has to be whole.
- **Not on feature requests and the players of one country** (ours): they have no "Filters" window, where the switch stands, and a few one-tap
  choices are no reason to draw one.
- **Turned down:** a line above the list that offers the last filters at every visit (one more tap each time, and one more line above every
  list); keeping them until the browser is closed, without a switch (nobody would know when they are there and when not).

### The search moves up while you type (`srch`, `srchok`, 27 December, live)

- **What:** on a phone the field goes to the top of the screen, so the first results are seen above the keyboard.
- **The problem:** the keyboard covers half of the screen, so you typed and did not see what you found.
- **Why this one:** ours. First only admins had it, to try it on real phones. Jan tried it and opened it for everybody.
- **Lost:** the page moves once. The pages of online events wait until their events of February 2027 are over.
- **Not in the add and edit form:** ours. There the search picks one date of a series. After the choice the page stayed up, and
  the line that says what was chosen stood under the head.

### Names over the keyboard in "Who is solving with you?" (1 January)

- **What:** while you type, the window's button steps aside and the field goes up, so that three found people are seen over the keyboard.
  Choosing one closes the keyboard, and the button is there again.
- **The problem:** the field stood directly above the button and everybody found was behind it. They were seen only after the keyboard had
  been closed, together with the red "… is not added yet".
- **Why this one:** the lists of our forms do it already, and before somebody is chosen there is nothing to press the button for.
- **The red words wait for a press of the button:** a keyboard that closes on the way to a name is no mistake.

### The page goes back at once, then one pixel for Safari (31 December, ours)

- **What:** the page goes back in one move with the keyboard, as everywhere. Safari on an iPhone gets one pixel and back once the keyboard has gone.
  [forms.md](../forms.md) "On a phone the list goes down to the keyboard"
- **The problem:** after our move back Safari gave the page's head the taps of a strip in the middle of the page, on the add form in 6 of 6 rounds on an
  iPhone simulator. A tap on Brand opened Home.
- **Why this one:** nobody sees it, and the fault was gone in every round on the three pages tried (add form, Edit profile, new event).
- **Turned down:** going back only when the keyboard has gone. It repairs the fault too, but the page jumps a second time, a third of a second later.

## Forms

### Fields (`fld`, 23 December, live)

- **What:** white boxes, words above, a red star or "optional", the switch on the left of its words. [forms.md](../forms.md)
- **The problem:** edges so light that they were hardly seen, and pale small words.
- **Why this one:** Jan's three changes: say what is needed as before, the switch on the left (reason not recorded), a thin
  line between the parts where a phone has no cards. Ours for the rest: an empty and a filled field look different, and
  nothing is cut.
- **Turned down:** grey boxes with the words inside (long words cut, grey can look locked); words on the left (long words and
  long answers fight for one line; right for the lists of Settings).

### No empty line in a field (27 December, live)

- **What:** "Who can see it?" of a new collection in the add form offers its answers only, "Only me" is chosen. The line under
  the countries a seller ships to says "Search".
- **The problem:** the empty answer saved "Only me" without saying so, and the empty line looked like a mistake.
- **Why this one:** ours. What is chosen is what is saved. A field for one country needs no such word: since 26 December the
  cursor stands beside the chosen country.
- **Nationality follows it too** (28 December, live): "Choose your country" stood there in dark letters like a chosen
  country, and what you typed came after it. Now it is grey and goes away while you type, as in the other country fields.
  A chosen country goes away too while you type: on a computer the field is narrow and cut the name to "G…". It is back as
  soon as the field is empty, because Backspace there removes the country, and nobody should lose it unseen.
- **Nationality and Time zone open their list at the tap** (31 December): they were the only two fields to choose from that
  waited for a letter, and a tap that shows nothing looks broken. Why they waited is written nowhere (looked for it). The list
  opens only at the person's own tap or key: open, it would cover the words when a link or a refused form puts the cursor
  there. What is chosen is marked and in view, and the first row, "Choose your country", is grey: it takes the choice away.
- **One grey for the hint in every field you choose from** (28 December, live): the colour of the other fields' hints. It
  was the browser's own, a little lighter. The pages of online events follow after 28 February.
- **Turned down:** the word only while the field is in use. The field gets lower when you leave it, so the next tap can miss.

### Own fields keep "optional" at each one (`sms`, 26 December, live)

- **Why this one:** reason not recorded; it stays as today. We had suggested saying it once.
- **Turned down:** one sentence above them; no word at all (a star would mark what is needed, and there is none).

### A refused form shows its topmost mistake (30 December, live)

- **What:** after every refusal the page or the window goes to the topmost mistake by itself. [forms.md](../forms.md)
- **The problem:** only the organisers' forms did it. Elsewhere you had to look for the mistake or tap "Go there", and the add form without a
  brand showed a keyboard on the iPhone and no reason.
- **Why this one:** Jan's rule: "any failed validation should scroll if possible to the first (top most) failure in the form for great UX".
  Ours for the rest: at once instead of a glide, because a keyboard ends a glide; no keyboard by itself on a phone, because it would
  hide the other mistakes.
- **"Go there" stays:** it helps after scrolling away.

### The end of a form (`fend`, `dfend`, 23 December, live)

- **What:** a phone: the main button over the whole width, Cancel as words below. A computer: one row on the right, Delete
  alone on the left.
- **The problem:** the main button stood in five places, so the same job changed sides between a page and a window.
- **Why this one:** ours: the same as in his windows, easy to hit, long German fits, and nobody hits Delete by accident.
- **Turned down:** a bar that stays (covers a part of every screen, little room with the keyboard up); side by side on a
  phone (German gets tight, and Cancel is as easy to hit as Save); full width on a computer (a very long bar).
- **Use something else when:** the form is in a window: there the buttons do stay in view.
- **From 576 px on a page too (29 December, live):** a small tablet held upright and a phone on its side had the phone's
  long bars, one below the other. They get the computer's row; three buttons fit in it in German. A window keeps 768 px, its width
  is not the screen's.
- **The last ends made by hand (30 December):** a pick holds for the thing on every page. A question without fields ("Is this you?",
  "Accept", another app that asks for access) takes the two answers of [buttons.md](../buttons.md) and not a form's end: the answers stand
  where the text begins, right under the question, and the no is an answer, not a way out.
- **No Cancel on any page of the apps (30 December):** it was drawn with the pick and built only here and there. The shared part decides now,
  so no page can forget it. Back is always at the top, two ways back would be one too many. "Later" and "Keep it" stay: they answer
  the page's question.

### "Is it one of these?" while a new event is typed (30 December, the designer's drawing)

- **What:** under the day, grey inside the form's card: up to three events, each with its page. No button, no answer asked.
- **The problem:** the same championship was added twice, once as a series without a date and once as an event.
- **Why this one:** ours: it is said the moment it can be known, and whoever is right goes on without a tap.
- **Turned down:** asking before the save, as for an event that already happened (one more step for everybody, and here it is
  mostly a new event); showing everything of the same weekend and country (mostly strangers' events: soon nobody reads it).

### "What do you want to add?" (`kinds`, 30 December)

- **What:** two groups, "You were there" and "You organise it, or it is coming up". Every card says in one sentence what it is and has an
  example, always seen. A tap on a card opens its first step: no circle, no Continue. "Compare them" opens one window with
  everything one club runs.
- **The problem:** Jan could not tell "An event that already happened" from the others: it said when, the difference is who, so an
  organiser whose event is over lands in the players' form. And a yearly championship was added as a series.
- **Why this one:** a tap goes straight on: Jan's pick, his reason is not recorded; the texts from the card's edge are his own idea,
  they save a lot of room on a phone. Ours for the tap: one tap less, and a wrong card costs one Back, to the same place.
- **The example always seen:** you compare the examples with your own event and never tap to find out. **Cost:** a longer page.
- **Turned down:** the example only in the card you chose (shorter, but seen only after the choice); a tap that chooses, then
  Continue (time to change one's mind, but a second tap, and on a phone the bar covers the next card).
- **Use something else when:** the answer is saved with a form: then it is a choice and shows what is chosen.

### An answer with an icon inside a form (30 December)

- **What:** in the wizards the icon stands beside the title and the text starts at the card's edge, as on "What do you want to add?". No
  circle: the chosen card has the coral edge, a light ground and a tick in its corner. Two answers stand side by side, three and
  more one under another; three of a word each fill one line on a computer.
- **The problem:** circle and icon together pushed every text about 85 px to the right on a 390 px phone.
- **Why this one:** Jan's idea for the cards of `kinds`. There a tap goes straight on; here the answer is saved with the form, so the card
  has to show what is chosen. The tick is there because colour alone does not reach everybody.
- **A question nobody answered:** its cards get the red edge, there is no circle to be red.
- **Use something else when:** the answers have no icon: they keep the circle.

### The event wizard's bar (`wbar`, 26 December, live)

- **What:** Back and Continue stay at the bottom of the screen in "Add an event". It is the exception to "no bar that stays"
  on a page.
- **Why this one:** ours: you answer and go on at once, without scrolling past the rest. The first page has no bar any more, its cards
  lead on by themselves (30 December). **Cost:** it covers a
  strip of the page until you reach its end.
- **Turned down:** the two buttons at the end, as when you add a time: nothing is covered, but on a phone nothing tells you
  that Continue is further down.

### The bar of "Choose your rounds" (`chrb`, 26 December, live)

- **What:** the bar with Save only says what the button will do; when registration closes stands above, at the entry fee. On
  the narrowest phones (under 360px) the button goes under the words, over the whole width. The form without an account and
  its personal page have the same bar. The closing date looks the same wherever it stands, with the calendar of every date.
- **The problem:** beside the button the words got a few letters a line: in German at 320px the bar covered two fifths of
  the screen, most of it for a date that never changes while you choose.
- **Why this one:** ours. It stays on the screen because the list of rounds can be long (as `wbar`).
- **Not under each other on every phone:** from 360px short words fit beside the button and the bar stays lower that way.
- **Turned down:** as before, with the closing date in the bar.

### Cancel when you edit a time (`sms`, 26 December, live)

- **What:** on the website yes, in the apps no. **Why this one:** ours: in the apps it would be a second Back. In a window
  Cancel stays everywhere.

### The add form on a computer (`addcol`, 25 December, live)

- **What:** one column in the middle. **Why this one:** ours: half of the page stood empty under one small card, and it reads
  like on the phone. **Lost:** the page is longer.

### The explanations of Brand and Puzzle (`lvlq`, 26 December, live)

- **What:** they stand at the foot of the open list and no longer under the fields. The line goes while "Add as a new …" is in the
  list, because that row says the same. A screen reader still hears them on the field.
- **Why this one:** ours. On a phone the time starts on the first screen, and you read how to add a new brand at the moment you
  look for one.
- **Lost:** before you tap the field, nothing says that you may type a new brand.

### The town in the list of people (29 December, live)

- **What:** who looks for a player to add reads the name, the code and, where the profile shows one, the town. The chosen person keeps
  name and code only. A private player has no town there. An online event's pages stay without it.
- **The problem:** two people of one name could be told apart only by a code nobody knows by heart.
- **Why the town:** the organiser knows where their helpers live, and the profile shows it to everybody anyway.
- **On a narrow phone the town goes under the name:** cut to "Maple F…" it says nothing. So there is no dot before it.

### "Wait for the awards night" is said once (29 December, live)

- **What:** one quiet line above the last week's nights: publish their results only at the awards night. While it stands, "Check and
  publish" on them is white.
- **The problem:** an organiser who published the last week as usual gave the winners away before the evening they were invited to.
- **Turned down:** the line in every row: on a phone it took more room than the night itself. The coral button beside it: it said
  "do it" where the line said "wait".

### A picker without the cursor, and after a refused save (26 December, live; online events after 28 February)

- **What:** a picker of one thing is as high without the cursor as with it. Saved without a brand or a puzzle, the cursor is in the
  field and its list stays shut until a tap or a key.
- **The problem:** under a long brand name the cursor had a line of its own. It went away as the finger touched Puzzle, the tap
  missed, and the puzzle's name was typed into Brand and offered as a new brand. After a refused save the open list covered
  "This field is required!".
- **Why this one:** ours. What you are about to tap must not move, and what is missing must be readable before you choose.
- **Lost:** a name that just fills the field takes two lines also without the cursor. The pages of online events stay as they
  were until 28 February.

### "Mark as solved" takes your today, and the calendar marks it (28 December, live)

- **What:** "Mark as solved" and scanning many boxes take today where the player is. The activity calendar marks the day it is
  where the viewer is and ends with their month.
- **The problem:** without a time zone in the profile a morning in New Zealand was "in the future" and refused. The calendar
  marked the server's day: in the evening in America tomorrow, and on the last evening of a month already the next month.
- **Why this one:** ours. Without a time zone the country says enough: the latest day it has there. Only without a country any day
  that has begun somewhere is taken, because a wrong refusal is worse than a day one too late.
- **Turned down:** the latest day anywhere for everybody without a time zone. On New Year's Eve it would offer next year to most
  players in Europe and America.

### The day a new result starts with (27 December, live)

- **What:** "Date completed" of a new result starts with today where the player is. The device decides, and the time zone in the
  profile is the first guess. A date somebody typed or picked is never changed.
- **The problem:** the form started with the server's day. In the evening in America that is tomorrow: the field looked empty and
  tomorrow was saved. In the morning in New Zealand it was yesterday, and nothing showed it.
- **Why this one:** ours. The device knows where a traveller is, and most players have no time zone in their profile. The guess
  first, so that no date changes before your eyes.
- **Turned down:** the time zone of the profile alone (wrong on a journey, missing for most). Today in an edited result without a
  date: empty means "I do not remember the date", and today would undo that answer.
- **Lost:** right after midnight the form offers the new day, also for a puzzle finished ten minutes before.

### The event list while you type (27 December, live)

- **What:** the events that match stay in the order of the whole list: live now, just over, coming up. The dates of a series
  come after them.
- **The problem:** as soon as you typed, the shortest names came first, so an event of years ago could stand above the one
  of last weekend.
- **Why this one:** ours, asked for by an organiser. You add a result soon after the event.
- **Lost:** a name that is exactly what you typed can stand lower than a longer one.

### A brand typed with other punctuation (28 December, live)

- **What:** in every form "cobble-hill" finds Cobble Hill, "D.Toys" and "dtoys" find D-Toys, like the picker of puzzles does.
  In the add form and when several puzzles are added at once, "Add as a new brand" with such a name takes the brand that is
  there, when there is only one.
- **Why:** ours. A brand that is not found gets added a second time, and then its puzzles are in two places.
- **With two such brands** none is chosen: nobody can know which one is meant. Both stand in the list.
- **"Suggest a change" only finds them:** there the new name may be the old one with its punctuation put right, so what is added
  as new stays new.
- **The organisers' forms** (a round's puzzles, the wizards) only find them too: nothing is taken there without being asked.
- **A space or an accent makes no other name either** (since 30 December; first they did): a brand typed with a space more or less was added a second time. Such
  a brand stands first in the list, and "Add as a new brand" is not offered then. A name that is only similar keeps the offer.

### "1st try" and Unboxed in the add form (24 December, live)

- **What:** the same signs as on a result. **Why this one:** Jan: people should recognise them at first sight.

### "None of these" and other quiet ways out (19 December, live)

- **What:** a small grey button with an icon, apart from the main choices, always there.
- **Why this one:** Jan. A white one over the whole width did not read as a button, a red one stood out too much and gets
  tapped by mistake; without it people are stuck.

### The cursor after a brand (28 December)

- **What:** as soon as a brand is chosen the cursor is in Puzzle and its list shows the loading sign. Enter on a typed name waits
  for the list. After 10 seconds that Enter is forgotten and a new one does nothing; the sign turns until the list has come or
  failed. So long "Add as a new puzzle" is drawn as a row to tap, not as the row Enter takes. A player who has gone on to another
  field stays there; the name they typed becomes the brand's puzzle only if exactly one has exactly that name (capitals and
  spaces aside, and the pieces if they are filled in).
- **The problem:** the cursor stayed in Brand until the brand's puzzles were here. On a slow connection the puzzle's name was
  typed into Brand and became a new brand in place of the chosen one; and who was already typing the time was taken back to Puzzle.
- **Why this one:** ours: people type on without looking. Enter waits, because before the list is here nobody can tell whether the
  puzzle is in it, and it would be added a second time. The one exact name is chosen for the same reason, as "Did you mean" does.
- **On a phone** no keyboard opens unasked: after a scan, or when the player closed it before tapping the brand, no field has the
  cursor afterwards; a tap on Puzzle opens its list. **Why:** a keyboard closed on purpose stays closed, as everywhere on a phone.
- **When the list does not come** the typed name stays and nothing is added by itself; "Add as a new puzzle" is there to tap.
- **Turned down:** Puzzle locked until the list is here (the typed letters would be lost); choosing the nearest name for the player.

### A brand's puzzles that did not load (28 December, live)

- **What:** "This brand's puzzles could not be loaded. Try again" stands at the top of the open list, above "Add as a new puzzle",
  and under the field while the list is shut. Coming back to Puzzle asks again by itself, as Brand does. What was typed stays.
  On a phone "Try again" opens no keyboard.
- **The problem:** a list that failed looked like a brand without the puzzle, so the puzzle was added a second time.
- **Why in two places:** the open list hides what is under the field, and somebody who has gone on to the time has no list open.
- **Nothing moves under the finger:** the line keeps its height while it loads, in the list and under the field. In the list "Add as
  a new puzzle" would else move up to where "Try again" was, and a second tap would add it. The field somebody is in further down stays
  where it is when the line comes or goes, also when the known puzzle takes the place of the typed one and its fields go.
- **Only the add and the edit form** have the words; the organisers' forms stay as they are for now.

### A puzzle is found with a dot its name lacks (28 December)

- **What:** in the puzzle pickers "mr. bean" finds "Mr Bean", as in the site's search. What is found without this comes first.
- **The problem:** the picker found nothing and offered "Add as a new puzzle": the easy way to a second Mr Bean.
- **Why this one:** ours, one rule for both searches: punctuation never decides whether a puzzle is found.
- **Turned down:** single letters ("c.", "a-z"): they would list half the brand.

### Collections in the add form without a membership (`pcol`, 26 December, live)

- **What:** only the main collection, with the way to the membership. **Why this one:** ours: it was meant so and had broken.
  Nobody loses a collection or a puzzle.
- **The same everywhere a puzzle goes into an own collection:** the puzzle page, a whole box, "Move to…". On the page of an own
  collection "Add puzzle" stays, with the lock, and opens the members window. Taking a puzzle out never needs a membership.

## Windows and the page around them

### Windows (`win`, `wdesk`, 23 December, live)

- **What:** from the bottom on a phone, the main button over the width, Cancel below; a card in the middle on a computer.
  "The Window Rule".
- **The problem:** twelve looks, the main button sometimes left and sometimes right, and the buttons scrolled away with the
  text.
- **Why this one:** ours: always in view, easy to hit, and German fits.
- **Turned down:** side by side (tight in German); on top as in Apple's own apps (the keyboard never covers them, but they
  are far from the thumb).

### A window that stands still (29 December, live)

- **What:** "Move to…" opens with the tap at its final height, its list open and without the keyboard on a touch screen; the rows
  leave once the window has gone; the bar and the message share one place. How: [windows.md](../windows.md#a-window-that-stands-still).
- **The problem:** on a phone with a long list the window came up in two steps, the header behind it jumped with the keyboard,
  the list lay over the button, and rows, bar and message changed while the window was still closing.
- **Why this one:** decided while repairing it, Jan has not picked it from drawings. What moves without a touch makes people tap
  the wrong thing. The list is what the window is for, so
  it is there at once; most people have few collections and never need the keyboard. After ten seconds "Try again" stands where the
  coral button was: a window with only the × would be a dead end.
- **Turned down:** the grey shapes of any window (another height, so it jumped when the content came); the keyboard at once (half
  of the screen gone before anybody wants to type); a list that lies over the buttons.

### A list over the keyboard (29 December)

- **What:** in "Move to…" and every other list of collections what exists comes first and "Add as a new collection" last. While somebody
  types and the keyboard leaves little room, the buttons of the window step aside. [windows.md](../windows.md#a-list-over-the-keyboard)
- **The problem:** with the keyboard open one and a half lines of the list were seen. After "Mini" only "Add as a new collection:
  Mini" stood there, the existing "Mini shelf" lay hidden behind the buttons, and a tap made a second collection.
- **Why this one:** ours, the rule of the brand and puzzle lists. While you type there is nothing to press yet: the buttons need the
  chosen collection. The filters do the same.
- **Turned down:** a lower title or field (still under two lines on a small phone); a list over the buttons (it hides what it lies
  on, and a tap beside a line presses them); hiding the title too, except on a phone on its side: it says what is being moved.
- **Rows of 44px on touch** in every list with "Add as a new …", also Brand in the add form: they were 32px, and the card lay on
  the lower 5px of the only match.
- **Lost:** Cancel is one tap further away while the keyboard is up; the × is there. The higher rows cost about a line and a half. In
  the lowest windows "Add as a new …" is no longer always in view.

### Rows for a finger in every list (31 December)

- **What:** a row of every list that opens at the tap is 44 px high on a touch screen, 48 px in the Android app: countries, time zones,
  languages, the filters, the country search on Players.
- **The problem:** they were 30 px, less than a finger needs. Only the lists with "Add as a new …", Nationality and Time
  zone had more.
- **Why one rule:** the same thing on every page, and a new picker has it without a line of its own.
- **Stays:** with a mouse nothing changes. The pages of online events, the Results desk and the participants sheet wait for March 2027.
- **A higher list:** 236 px instead of 200, 256 px in the Android app. In 200 px four rows filled the list of countries, and it looked
  finished after the fourth. Where the page knows the room beside the keyboard, that height counts as before.
- **The one exception:** lists with "Add as a new …" keep 44 px in the Android app and their 200 px: with 48 px less of the third row
  shows above it, and a puzzle that is third is added a second time.
- **Lost:** an open list shows about five rows, not six and a half. Typing finds the rest.

### The same list with a mouse (29 December)

- **What:** on a computer a list with "Add as a new …" is as high as the room under it, up to 24rem: about four puzzles
  above the card. Without room it keeps the 200 px it had. Phones and the apps did not change.
- **The problem:** since the card stays in view, the 200 px showed one puzzle and a half above it, beside an empty half of the window.
- **Why this one:** ours. The height is chosen before the list is seen and stays while somebody types, so nothing jumps. The
  list ends in the middle of a row, never at its edge, so that everybody sees that it goes on. The
  pictures of puzzles have their room before they are loaded: square and tall ones made the rows higher under the mouse. They
  are a little smaller for it.
- **Turned down:** one higher number for every list: it would reach below a low window.

### The computer's top bar with two menus, More and Me (`menu`, 27 December)

- **What:** the site's sections as words with an icon above them, two menus (Me, More), one row of 64 px. "The Top Bar Rule".
- **The problem:** two rows of 97 px, a list behind the picture with up to 20 lines in no order, and half of the site only in the
  footer.
- **Why two menus and not one large one:** Jan's pick. *Me* is everything that is yours, *More* is the rest: who looks for something
  knows which of the two before opening it.
- **Hover as well as a click:** a menu is looked into without deciding, and a click still works for a finger and the keyboard. It
  waits a moment (200 ms), so a mouse on its way to the search opens nothing.
- **No number on the shield:** a moderator would always see one. The counts stand at the queues.
- **It grows with the window:** on a big screen it looked too condensed to Jan. The menus get wider with it, never taller.
- **Turned down:** a panel from the side (it covers the page and is a phone's way); one popup with everything; the search as wide
  as the free space (it pushed the words together); the bar as wide as the window (at 1920 px the logo is far from the page).
- **The menus are in every page** (3 to 5 KB more, compressed), not loaded when they open: the first hover answers at once, and the
  menus work without JavaScript.
- **Its buttons are round** like every button here, which is what Jan chose; the drawing had soft corners.
- **Large letters** that do not fit: words move into More, then the header of before.

### The computer's top bar on a tablet, shorter (`tabhead` a, 30 December)

- **What:** from 576 to 991 px the computer's bar, one row of 64 px. Words without room stand at the top of More, in the bar's order.
- **The problem:** an upright tablet was the last one with the header of before: 98 px high, Home, Puzzles and Community nowhere to be seen, and 21
  lines behind the face.
- **Why this one:** turn the tablet and it is still the same bar. The price is one tap more for Leaderboards and Events, on the
  narrowest tablets for Marketplace and the stopwatch too.
- **Community goes last,** and a guest's languages before it: Sign in and Create an account always stay in view.
- **Lines of 44 px** in the menus under a finger, also on a tablet on its side.
- **The rows of shortcuts** on Puzzles and Community go there, as on a computer: the bar and More have the same places.
- **On a computer with very large letters** words move too, before the header of before comes back: else a tablet would change its header when turned.
- **Turned down:** the phone's bar at the bottom (it jumps to the top when the tablet is turned, and Leaderboards, Events and Marketplace are all
  hidden); two rows (116 px on every page, three with the tabs of a page).

### The website's bar on a phone (`bar`, `mshell`, 26 and 27 December, live for admins)

- **What:** the five places of the apps at the bottom of the website on a phone, ☰ on the left of a lower header. "The Phone Bar Rule".
- **The problem:** two rows of 101 px on top, nine lines behind ☰ and more than twenty behind the picture, in another order than in the apps.
- **The same as in the apps:** who uses both finds everything in the same place.
- **It never moves,** also on a page with a bar of its own: both stand there. A bar that leaves with the first letter and comes back after
  Save is two jumps for 56 px, and while somebody types it is away anyway.
- **The address decides which place is lit,** not the place somebody came from as in the apps: a website has no pile of pages per place, and
  a reload or Back would show another one.
- **The level ring stays** around the picture in the bar, and is around the large picture on Me.
- **A guest's header keeps "Sign in",** "Create an account" moves into ☰ and on Me: both do not fit beside the search at 320 px.
- **The ☰ opens the apps' menu** in a panel from the left, with the lines from one list. **Turned down:** the whole page sliding aside as in the apps (a
  web page moved as one card breaks what is fixed in it, and the browser's bars stay where they are); a swipe that opens it (at the edge it is the browser's Back).
- **Turned down:** one column of tiles on Me on a narrow phone (hyphens instead, as in the apps' menu); room for another bar by
  letting this one step aside.

### The Me page: shortcuts and a list (`me`, 22 December, on the website and in both apps)

- **What:** the player's card with three numbers, four shortcuts, then every other page as a line in its group. The details are in
  [phone-bar.md](../phone-bar.md#me).
- **Why:** Jan picked it out of three drawings. The puzzle library is the first shortcut, his wish. His other wish was no "top 500" in the
  numbers but something about one's own activity: "This month" stands there.
- **Ours:** thin lines between the numbers instead of the drawing's three grey boxes, because the rule for numbers came a day later (`glance`).
  Without a rating this year stands there, in January last year, so a player never sees a lock or two zeros. The numbers count as on Statistics,
  so one word has one number. "Events you organise" is in Account, as in the computer's Me.
- **Before:** two columns of grey tiles, all alike, and two chips.

### One dim for the whole screen (27 December, live)

- **What:** in the apps every window dims the page in the same dark blue, once, and in the iPhone app the strips behind the glass
  bars dim and clear in the same moment as the page.
- **The problem:** Jan: the page came apart into pieces when a window opened. A result and a player's card also dimmed in two
  colours, and a window over a card made the page darker a second time.
- **Why this one:** Jan: the pieces looked weird, not like a native app. Ours for the colour: it was already the rule, only the
  apps still had black.
- **Turned down:** no fade at all (the strips would be right by themselves, but the page jumps).
- **Not yet:** the pages of online events, the results desk and the participants sheet, until the online events of
  February 2027 are over: people who run an event see nothing change before it.

### One sheet in the apps, with a handle (27 December, live)

- **What:** every sheet has a handle and goes down with a finger; one that is only looked at has no ×. "The sheet in the apps" in
  windows.md.
- **The problem:** Jan saw two kinds of cards that opened differently. A result faded in, had a × and could not be pulled; a player's
  card came up from below, had a handle and felt more like a part of the phone.
- **Why this one:** Jan's pick is the feel of the player card, so its limits and its spring are everybody's.
- **The handle is a button:** ours. Who cannot pull, or uses a screen reader, closes it with a tap.
- **The dim stays while the finger pulls** and goes with the slide. Apple's own gets lighter with the finger; here the iPhone would
  have to colour the strips behind its bars again in every frame of the pull.
- **Back closes what is on top** (28 December, live): with a window open, the Back in the app's bar and the iPhone's swipe
  left the whole page; only Android's own Back closed the window first. Now all of them do.
- **While a result scrolls** the handle and one line with the puzzle's name and ⋯ stay, as before. **Turned down** by us: the whole
  head. It has three lines and would take about 100px of a small phone.
- **The grey shapes are as high as what comes:** ours. They answer the tap at once, and the sheet comes up once. As high as an
  ordinary window's they made a result jump up, and a player's card step down.
- **Before:** no handle, because these windows could not be dragged (polish.md, 9 December). Now they can.

### Titles (`ttl`, 23 December, live)

- **What:** one size for a page, one for a part, no icon beside them; buttons with icon and word below on a phone. "The Page
  Title Rule".
- **Why this one:** ours for the place: big enough for a finger, and a long name has the whole width. Jan: a little smaller
  on a phone. **Cost:** one more line on every page with buttons.
- **Turned down:** round buttons beside the name (you must guess what they are); one ⋯ (calm, but many would never find what
  is in it).

### The page's name in the apps' bar (`barname`, 28 December, live)

- **What:** in both apps an inner page's name stands in the top bar once its heading has gone under it, on one line; it goes
  again when the heading is back. A tab's first page keeps the logo and the menu.
- **Not on** a page whose own strip already shows the name under the bar (the puzzle page): twice the same name, one above the
  other, helps nobody.
- **Why this one:** Jan picked it, so people know where they are after a long scroll; apps on both phones do it. It replaces his "no title in the bar" of 2 December: then the logo
  and ☰ stood there, with the new menu they do not.
- **Cost:** an iPhone has room for about 15 letters between Back and the three buttons. A longer name ends in "…", on a small
  iPhone nearly every name.
- **Turned down:** no name at all, as before.

### Lists from edge to edge on a phone (23 December, live)

- **What:** "The Edge to Edge Rule". **Why this one:** Jan: a phone is narrow, and the room at both sides was lost in every
  list.
- **Use something else when:** it is a form, a single card or a notice: they keep the gap. Cards with lines inside stand
  apart by a grey gap.

### Long names (23 December, live)

- **What:** names wrap; in a dense list of times they may end in "…" on one line. "The Full Name Rule".
- **Why this one:** ours for whole names: half a name helps nobody. Jan for the one line in lists of times, where a tap has
  the whole name.

### A part's link with very large letters (27 December, live)

- **What:** the link beside the name of a part ("All 32 results") goes under the name when the name's longest word has no room beside it.
- **The problem:** with letters twice as big, "Your latest results" on a phone read "late / st / resu / lts": the link took the room.
- **Why this one** (ours): with normal letters nothing moves, the link stays beside a name of two lines as before.
- **Turned down:** the link under the name whenever both do not fit on one line. It would move links on many pages that are fine today.

### Buttons beside a page's name and a notice, with large letters (30 December, live)

- **What:** where the first button of a page has no room for its words beside the others as round ones, the others go under it, all
  together; each keeps its word where it has room. A button beside the title ("Manage my offers") goes under the title the same way.
  In a notice the words and the button go under the icon as soon as their longest word has no room beside it.
- **The problem:** with letters twice as big "Requests" was "Re…" and "Upcoming events" broke in the middle of both words. In
  German it began at letters a quarter bigger: "Puzzle hinzu…".
- **Why this one:** ours: whole words, and only where they do not fit. The word decides, not a width, so it holds in every language.
  With normal letters nothing moves.
- **Turned down:** the first button on a line of its own on every phone with large letters (two rows where one is enough); smaller
  letters in buttons (somebody asked their phone for large ones); the words cut at a hyphen (half a button's name); the others always
  round with large letters (in the apps "Edit" and "Scan" have room and lost their words, "New" lay over the scanner's icon).

### The search of a list with large letters (31 December)

- **What:** the field grows with the reader's letters and keeps the room it has over and under its words at normal ones: 44 px, 68 px
  on a phone with letters twice as big. The glass, the × and the barcode sign stand in its middle.
- **The problem:** it was 44 px high whatever the letters, so big words filled it from edge to edge.
- **Why one rule:** every list has the same field. At normal letters nothing moves.
- **Stays:** the pages of online events, the Results desk, the participants sheet and the competitors' list wait for March 2027.

### A seller's name on an offer with large letters (31 December)

- **What:** it may take a second line, also beside "Message" on a computer. What needs more ends in "…"; a word longer than the line is broken
  without a hyphen. In a wide window the flag stands clear of "Message", and the gap beside the face does not grow with the letters.
- **The problem:** one line left "Maximilia…" of a long name beside "Message".
- **Why two lines:** most names fit, and the card keeps its shape. At normal letters nothing moves: one line.
- **Turned down:** "Message" under the name on a computer too. Every card would be higher for a few very long names, and the whole name is one
  tap away on the seller's page.

### An offer's name and its price with large letters in the apps (2 January 2027, decided by the designer)

- **What:** from 165 % on a phone the name has the whole line, and "Reserved", "Swap" or the price stands under it, on the right. Below that
  they stay side by side, and the name may take a fourth line before it ends in "…".
- **The problem:** a long name broke inside its words and was cut ("Somm-erland-scha…"), and "Reserved" lay on it. A browser already put the
  price under the name; in the apps only the words grow, so the same rule never began there.
- **Why every card, also one with a short name:** all cards look the same then. It costs one or two lines.
- **Turned down:** the same from 130 % on: every card would be higher for a few very long words.

### A sign beside its words with large letters (2 January 2027)

- **What:** the place of a sign is as wide as the sign: beside the words of a button, a label, a card or a row. In a shape that stays as it is
  (a collection's coloured square, like the round buttons) the drawing takes at most 60 %. A lock alone in its column stops at its size of 165 %.
- **The problem:** in the apps the sign grew and its place did not: it lay on the words, or was squeezed to a dot before them.
- **The lists in Collections stand one under another** where two in a row would cut their names into pieces ("Wuns-chlist-e").
- **A hyphen in a button** only where its one word is wider than the screen ("Benachrichtigungseinstellungen"). Everywhere else the words stay whole.

### Folds (`fold`, `dfold`, 23 December, live)

- **What:** one list of lines, an arrow that turns; one column in the middle on a computer. "The Fold Rule".
- **The problem:** about fifty ways to make it, four signs for it.
- **Why this one:** ours: it is what phones do, and the arrow is the one of fields that open.
- **Turned down:** plus and minus (a plus means "add" here); a card each (fewer questions fit); the title on the left (only
  good for a page of nothing but questions).

### The ring for the keyboard (`ring`, 25 December, live)

- **What:** one dark line with a white gap. "The Focus Rule".
- **Why this one:** ours: seen on white, on coral and on a photo. **Turned down:** a coral ring: hardly seen on coral, and a
  chosen filter already has a coral line.
- **No ring for the clap and the comment** under a result, they turn coral. **Why:** Jan: a ring is too close to these small
  icons (10 December).

### Getting ready for an online round: one short thing after another (`onready`, 28 December, live)

- **What:** four short lines (camera, "Can you hear us?", a photo of the empty mat, a time-lapse). One is open; an answer folds it
  and opens the next. None of them holds back "I'm ready".
- **The problem:** everything stood open at once, and people who heard nothing found out when the hosts were already talking.
- **Why this one:** Jan's pick. The only proof that somebody hears is their own answer, because no website can see silent mode or
  the volume. So the sound is tested the way a host's voice plays, not with the beeps, which play in silent mode too.
- **Ours:** the time-lapse has two buttons and nothing chosen in advance, because it is a consent. "optional" stands at the photo,
  so nobody thinks they must.

### "Can't hear?" beside the speaking host (`onhear`, 28 December, live)

- **What:** a small button beside "… is speaking". It says what to try on this device and plays the test sound.
- **Why this one:** Jan's pick. It is there in the moment somebody sees a host talk and hears nothing.
- **Ours:** a sheet from the bottom, but at the top while puzzling: from the bottom it would cover Finished.

### The membership page's bar (`mbar`, 25 December, live)

- **What:** its button is white. **Why this one:** ours: it often stood under another coral button that does the same (14).
  The bar is still always there.

### Light or dark (`appr`, `dsw`, 28 December)

- **What:** a small page "Appearance" for everybody: Automatic, Light, Dark, big marks one under another, saved at once. The way
  there is at the foot of every page beside the language, in the apps' menu above "Language" and in Settings. Dark comes by
  itself with the phone, and the first dark page says so once, with "Change".
- **Why this one:** Jan's picks. The choice belongs to the phone and not to the account, so it needs no sign-in.
- **Ours:** "phone" only on a phone, "device" on everything wider: on a computer or an iPad "your phone" would be wrong. The quiet
  word before the arrow in the menu is there whole or not at all, because a cut word says nothing. No link at the foot of a page
  that never turns, where the choice would seem broken.

### Back after a saved form, in the apps (29 December)

- **What:** a page a form leads to takes the form's place. Back goes to where the form was opened. "Finish your profile" goes back
  there by itself, for Save and for "Later"; after signing up it leads to Home.
- **The problem:** a hidden result, a puzzle put into a collection, the profile and the first message left the form under the next page.
  Back showed it empty, as if nothing had been saved, or opened the same conversation again.
- **Why this one:** ours: an ordinary result does the same already, and a sent form is no place to go back to. Going one page back from
  the profile leaves no second Home over the first. Home after signing up: ours too, reason not recorded.
- **The event wizard is different** (31 December): Back after its first step shows that step with what was saved, on the website too.
  Ours: a step is a place to go back to, as the page's own "Back" does. An empty page there made a second draft.
- **Turned down:** a second Home over the form: two more Backs to get to where one was. The same on the website: a browser's
  Back loads the form again everywhere, and people know it.

### Leave without saving? (`askl`, 28 December)

- **What:** the question of Edit profile for four more forms over something already saved: a result (a hidden one too), an offer, the
  offers' settings, an artist's page. A new offer and the request for API access keep their words instead.
- **The problem:** × , Cancel or Back threw away a changed result or a long description without a word.
- **Why this one:** Jan's pick. Keeping the words quietly works only in a field that starts empty: over a saved text an old draft
  would look like the saved one and could hide a change made on another device.
- **Cancel asks too** (ours): on a phone it stands right under Save, and in a window it does the same as ×.
- **The rounds of a registration ask too** (ours, 29 December), with and without an account: ticks that look like a registration are
  easily left unsaved. Only a tick of the person's own counts, not the ones an e-mail's link set. The first choice asks nothing.
- **"Fix time" of a hidden result does not ask** (ours): it holds hardly more than a time, which is quickly typed again.
- **The organisers' pages ask at the apps' own Back too** (ours, 31 December). **The problem:** the phone's Back left "Add an event" at
  once and the typed name was gone, while the page's own Back asked. **Why this way:** the same question in the same words, so nothing
  new to learn; one change in the script all these forms share, so no page can forget it. The online events' own pages wait until
  after 28 February 2027.
- **Turned down:** the phones' own box in the apps, because Edit profile already asks with the page's window there; a question at a
  second tap on the same tab or a push message, which needs new apps.

### Copy these puzzles to other nights (29 December)

- **What:** a page of its own behind a white outlined button below a league night's puzzles: what goes along, then the nights
  still to come with what each has now, then one button that says the number, "Copy to 3 nights".
- **The problem:** two places that play the same boxes meant typing every puzzle again for each night.
- **Why this one:** only empty nights of the same week are ticked at first; a night that stands in another week of any league
  both are in is not (in doubt not ticked). Replacing somebody's own choice is a decision, made
  night by night, so "Tick all empty nights" never touches such a night. With nothing ticked the button is off and says why:
  "Tick a night first".
- **Orange once:** only the row of a ticked night whose puzzles go. The line above the button says it again with the number, in
  normal text, because after a long list it is the last thing read before saving.
- **Turned down:** a window (a season's list is too long for one on a phone); undoing it (replaced puzzles, labels and secrets
  would all have to be kept for it), so the page says before the button that it can't be undone in one step.

### "Who gets my data?" at a registration (`regpv`, 29 December)

- **What:** a closed fold right above the button: the organisers, everybody, MySpeedPuzzling, whom to write to, and the organiser's own
  text at its end. A tick "I have read what the organisers of this event do with my data" only when the organiser asks for it, with the
  way to the text right under it.
- **The problem:** organisers of real events have a privacy text of their own and nowhere to put it, and the form
  said about the data only "How we handle your data: privacy policy", a link to a long page.
- **Why this one:** Jan's pick. The answer stands where the question comes up, short, and whoever does not ask scrolls past one line.
- **With an account only where the organiser has a text** (ours): there the profile is public already, and an event that asks for nothing
  new looks as it did.
- **The text is not opened in a window, the fold opens** (ours): nothing typed is lost, and it works without a script.
- **On a phone it goes on with the list of rounds above it**, one line between them; in the e-mails the organiser's text is the last
  thing: it may be long, and the button to the registration must not go down with it.
- **Turned down:** leaving it at the link to the privacy policy (nothing about this event there, no place for the organiser's words);
  a tick at every event: it is the organiser's choice and starts switched off.

### A phone number at a registration (`regph`, 29 December)

- **What:** the organiser chooses "Do not ask", "Ask, may be left empty" or "Ask, has to be filled in". Every event starts with "Do not ask".
- **The problem:** organisers of real events call people on the day (late, a changed hall) and collected the numbers in a form elsewhere.
- **Why this one:** Jan's pick. A number is more personal than a name: nobody is asked for it because the site can, and whoever does not switch it
  on sees no change, in the forms or in the sheet.
- **Under the field stands who sees it and what for** (ours), and the fold above the button says when it is deleted.
- **Any way of writing a number is right** (ours): a strict format would refuse real numbers, and an organiser only dials them.
- **Asked once, changed in a fold of its own** (ours): on the page of the rounds it would stand between the rounds and their button every time.
- **Turned down:** a field at every event (most need none); one free question of the organiser's own (nobody could then say who sees the answer
  and when it goes).

### The rows under a field (`sugg`, 30 December)

- **What:** what is found under Brand, Puzzle, Artist, Event and the co-puzzlers has one look: picture, name, facts under it, 56 px high.
- **The problem:** five lists, five looks: the name began at another place in each row, the number stood in brackets behind it, codes and EAN
  ran into the name, and the typed letters lay on pink.
- **Why this one:** Jan's pick (c), built in two steps: first the rows, then the height of the list on phones.
- **"Add as a new …" keeps its dashed card with the red plus** (Jan): the drawing had a quieter line, Jan likes the card.
- **The artist's line is the same card, and artist and guest stand last too** (designer): on top it was the easy tap that made somebody twice, or a
  guest of a player who has an account.
- **No fact went:** each has its place now, and nothing is cut.
- **The scanner's brands have the row too** (coordinator): it is the same list of brands, and it had kept a look of its own.
  The light ground under a logo came back with it, for the add form too (designer): a dark logo could not be read in the dark look.
- **Pieces, brand code and EAN are one running line** that breaks only between two of them (coordinator): a line each made every puzzle a row higher.
- **On a phone a bit of the third row peeps out above the card** (designer): two whole rows looked like the whole list, and whoever has the third
  puzzle would add it again. The card is 49 px there instead of 57.
- **The list ends inside a row** (designer), about a third to a half of it showing: rows of one line ended exactly after three, and nobody saw that
  more follows.
- **The field goes to the top with its words and an ×, and the page is back after the choice** (Jan's pick c; the return is ours): in December the
  search of the add form stayed out of "the search moves up" because the page stayed up after a choice.
- **The help line under the rows goes by the room, not by the size of the letters**: fewer than two whole rows above it, and it is
  left out. On a small phone it took as much room as the rows, at 200 % it ended behind the keyboard; the "Add as a new …" card says the
  same. The room it leaves brings the field's name and the × back at 360x560.
- **At 200 % the card comes after the last row**: a fixed one would leave less than one puzzle to read.
- **The height is only for admins at first** (`LISTS_TO_KEYBOARD`): keyboards differ, and the add form must never break.
- **The sign of the kind stands where a logo is missing** (ours): names in one column are faster to read than names that jump.

### "Who can see this puzzle?" on the add form (`pnewc`, 30 December)

- **What:** under the name of a new puzzle in "Puzzle to Collection" one small line: the question, "Everybody" chosen, "Only me" beside it.
- **The problem:** "Add as a new puzzle" to one's own collection looked private, and the puzzle with its picture was public at once.
- **Why this one:** Jan's pick (a), then made quieter by Jan: "Only me" is rare, so nobody else pays for it with a tap or a longer form.
- **All fields are there right away and none moves** (Jan): the answer turns two stars into "optional" and
  changes words in their places.
- **What guards a private picture is that line**, where the picture is picked: "Everybody will see this photo."
- **"Only me" never turns public by itself** (ours): with a result it is refused, not saved for everybody.
- **The refusal is said once,** in the notice with its two ways out, and the page opens there. In a red box on top too, the buttons stood
  700 px below what the player read first.
- **The photo is called "Picture" with "Only me",** as in "Only a puzzle": with "optional" after it the long name took one more line in German,
  and everything below moved.
- **A pale field says why:** under Artist stands "Only for puzzles in the puzzle database."
- **Turned down:** nothing chosen, with a star (a tap more for everybody), two big boxes with explanations (louder than the fields), the photo only
  after the answer (the form would grow under the finger), a second line in Speed and Relax (the one under the photo says it).

### A puzzle on its own (`ponly`, 29 December)

- **What:** a ⋯ beside "Add..." lists the other ways of adding: only a puzzle, stopwatch, scan several, many results from a spreadsheet, an
  event. "Only a puzzle" searches first, then asks "Who can see it?": Everybody or Only me.
- **The problem:** every way in wanted a time or a collection. A custom-made puzzle had no place at all, because every new puzzle was public.
- **Why this one:** Jan's pick (a). The add form keeps its three choices, which nearly everybody needs, and the list has room for what comes next.
- **"Everybody" stands first and is chosen, "Only me" is one tap away** (Jan, 30 December): a puzzle only for oneself is rare, and nobody else should
  pay for it with a tap. What guards a private picture is the line under the photo, which says who will see it.
- **The search comes first** (ours): most puzzles are there already, and their page has time, collection and wish list.
- **"Only me" asks for a name, nothing else** (ours): a custom-made puzzle has no brand, and nobody has to count its pieces.
- **A chosen photo goes along to the other answer**, like everything typed: the line under it changes with it.
- **On a phone the ⋯ stands in the title's own line**, not in a row of its own as other pages' buttons: alone there it only pushed the form down.
- **"Use my picture as this photo" is never ticked for the player**, and photo and tick take each other away: what is seen is what is sent.
- **"Offer a puzzle" is a line of its own in that list, with the same search** (30 December): whoever wants to sell looks for selling, not for a
  puzzle's page. Nothing asks who can see the puzzle, an offer is for others. The message after saving stays on the offer's page: whoever makes
  no offer after all has to know that the puzzle is in.
- **Ten found puzzles, then "Show more"**, and "None of these, add it as new" right below: the way out is seen without a long way down. Up to
  twelve all show, nothing folds away for one or two rows.
- **One name for the place: "puzzle database"**, also on "Unlisted puzzles", which said "catalogue".
- **Turned down:** "Only me" chosen at first (safer for a private picture, a tap more for nearly everybody), a line under the open puzzle list (seen only by whoever searches there), the library's ⋯ (nobody looks for it there), a fourth
  choice "Other" in the switch (narrower for everybody, for a few).

## Two results, two puzzles of one box (1 January 2027)

- **What:** under a first-try conflict a quiet, folded line "Were they different puzzles from one box?", with one button per own result.
- **Why folded, and at every conflict:** nearly everybody has to pick one first try, and that stays the first thing. We mostly do not know
  that a box holds several puzzles, so the line cannot wait until we do.
- **The button opens the result's edit** with the list of puzzles open. A result has one place where it changes its puzzle, with every check.
- **"Add it first" stands under the list, not in it:** the list finds puzzles; whoever does not find theirs reads on below.
- **Nothing moves before "Save":** after adding, the puzzle is chosen and a notice says what saving does.
- **Turned down:** moving the result at once after adding (a change nobody confirmed), the new puzzle's fields inside the edit (a second add form).

## Two photo fields for a result (30 December 2026)

- **What:** "Finished puzzle" and "The box" beside each other, two equal dashed tiles with their name in them; with photos the name
  stands above them.
- **Why this one:** Jan's pick. Everybody sees at once what to photograph, and the box helps the next person with this puzzle.
- **Asked only where it is missing:** a field that is nearly always there and nearly never needed would make the form longer for all.
- **The line under it says who sees the photo of the box:** everybody, once a moderator has checked it. "Show to others: Off: only
  you …" stands in the same part and is about the result's photos; without the line somebody could show a photo they thought was private.
- **Words on a photo have it for themselves:** the crop button and "Cover" hide while "Not uploaded" or "Tap to try again" stands there,
  and the words stand on the lower edge: in the middle the × covered the first line of a longer text. German, Czech and Japanese got
  shorter ones; smaller letters were turned down, they are 10 px already.
- **"Drag and drop" only where there is a mouse:** the new puzzle's photo says on a phone's browser what the apps say.
- **Turned down:** both photos staying on the result (thousands of results would show the same box); one field where every photo gets
  a name afterwards (nobody sees beforehand that a photo of the box is welcome).

## A solve on a puzzle only the player sees (January 2027)

- **What:** "Add a solve" on the private puzzle's own page opens a small form: time, day, who with, first try, comment. ⋯ at each solve
  typed there has Edit and Delete.
- **Why:** a puzzle can be private or public, with a time or without one (Jan). Until now a time made it public.
- **A form of its own, not the add form with parts hidden** (ours): a private solve has room for five things, and the add form must never break.
- **The sentence about who sees it stands over the fields**, before anything is typed: afterwards it would be too late to matter.
- **Names are typed, not picked** (ours): a list of players would promise that the other person gets the result too, and nobody is told.
- **The quiet button:** on this page matching the puzzle stays the main thing to do, so "Add a solve" has an outline.
- **Turned down:** Edit and Delete at solves from a spreadsheet (the next reading of the file would bring the old ones back).

## "What did you solve?" for a puzzle in bags (1 January 2027)

- **Jan's yes** to the look, and for everybody at once.
- **What:** under a puzzle from 6,000 pieces the form asks "The whole puzzle" or "One bag". The known bags are tiles with what is printed
  on them, the picked one shows its picture and pieces, and "Not here? Add this bag" stands below. How it works:
  [bag-question.md](../../features/bag-question.md).
- **The problem:** an evening with one bag was saved as a time for the whole puzzle, because the form had no place for it.
- **Asked only where it can matter:** a smaller puzzle hardly ever comes in bags, and everybody else's form stays as it was.
- **Nothing is chosen beforehand, and no answer means the whole:** whoever does not care saves as before. Somebody in the middle of their bags
  gets "One bag", since that is what they came for. In Edit time never: a saved result stays what it is.
- **"One bag" without a letter is refused:** saved as the whole, it would be the very mistake the question is there for.
- **Tiles, not a list:** the letter is on the bag in the player's hand. They are the tiles of the boxes, with the same check for solved ones.
- **A solved bag is no warning:** one quiet line says it, and where to tap if it was another one. Solving a bag again is normal.
- **"3 of 10 bags" only when it is true:** until the known bags add up to the whole, it says "3 bags solved", without a bar or "All bags solved!".
- **A new bag asks for two things and a photo:** without a picture nobody could tell it from the others. Under the photo stands that everybody
  will see it, because "Show to others" beside it is about the result's photos only. It names the finished
  puzzle, not "your photo": the photo of the box beside it goes to the moderators. The same words on the add form and in Edit time.
- **After saving, the next bag is the one button:** it takes the place of "Add another solve", which would mean the same.
- **The page moves to the question only when it is out of sight after a choice,** once. Somebody who never solved a bag would save the
  whole without having been asked. An answer stays voluntary.
- **Turned down:** two buttons under a solved bag ("Again" / "Another one"), since the tiles above do it already; a grey box for the missing
  photo, where every other field has a red line.
