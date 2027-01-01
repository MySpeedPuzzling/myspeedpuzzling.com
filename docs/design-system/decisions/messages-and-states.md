# Why: messages, empty places, loading and what is locked

Part of [Why it looks like this](../decisions.md): how to read an entry and the principles (the numbers in brackets) are
there. A "… Rule" in quotes stands in [DESIGN.md](../../../DESIGN.md#components).

## What the site tells you

### Messages after you did something (`msg`, 23 December, live)

- **What:** short, dark, at the bottom, one button at most. "The Message Rule".
- **The problem:** thirteen looks, some gone after three seconds, white words on light green.
- **Why this one:** ours: easy to read on any page; the feed had it already and Android does it too.
- **Turned down:** a white card at the bottom (easy to miss on a white page); from the top (covers the title, far from the
  thumb).
- **Use something else when:** it must be read (money, the account): a notice on the page. Where the thing itself is on the
  screen: a line beside it.
- **On a small phone** the button stays beside the words, which wrap; it goes under them only where they would get narrower than
  about 150 px.
- **The settings** had a dark pill of their own for "Saved" until 30 December. "Saved" stands beside its switch, so the pill was only the
  way out for a switch without a row: now that is this message. A failure is never said here: it must stay until a save works.
- **The ✓ after a switch has a place of its own** (1 January): where "✓ Saved" has no room behind the name, the ✓ stands right before
  the switch, in a place every switch row keeps free. Before, it stood behind the name: under a name of two lines it took a line of
  its own, so the row grew for two seconds and the next switch moved away under the finger. Turned down: the ✓ always kept on the
  last word's line, because with a full line both of them move to a new one.

### Closing a message (28 December)

- **What:** a × at the end of every message; one without an action also goes when it is tapped. The swipe stays.
- **The problem:** Jan could not get rid of one and asked for a tap or a × that closes it. There was only the swipe,
  which nobody is told about, and nothing at all for a mouse.
- **Why this one:** ours: the × is seen, the tap is what Jan asked for too, the swipe is what Android does. Google's own message has the ×
  as a choice, for people who cannot swipe.
- **Turned down:** ours: a tap that also closes one with an action. A tap that just misses Undo would throw the Undo away.
- **Before:** without a × (23 December), reason not recorded.

### A message and what opens after it (26 December, live)

- **What:** a menu or a window opened while a message shows lies over it. The message waits underneath and its time stands
  still.
- **The problem:** the message lay over an open menu, and on a phone over the buttons of a window.
- **Why this one:** ours: what somebody just opened is what they want now, and the Undo is not lost.
- **Turned down:** the message moves aside: a phone has no room for it, and an Undo that moves is missed by the finger.

### A message over an open window (30 December)

- **What:** a message that comes while a window is open stands above the window's buttons, as it stands above a bar.
- **The problem:** "Couldn't send it" lay over "Send", the button that somebody needs next.
- **Why this one:** ours: the same rule as for bars, for every window at once. The words of the form lie under it for a moment, they
  can be scrolled and the × is there.
- **Turned down:** ours: a line inside the window: every window would need a place for it, and the message says it already.

### A message on a page that loads twice (30 December, live)

- **What:** the message waits for the load that is shown.
- **The problem:** "Display added." and others never appeared when the next page has other sheets: Turbo loads such a page twice, and the
  first answer, which nobody sees, had used the message up.
- **Why this one:** ours: it covers every message and every reason for a second load, and changes nothing for a page without a message.
- **Turned down:** ours: the browser keeps the messages of the first answer and shows them after the second load: it finds only those at the
  top and the floating ones, and a new token or a voucher code would lie in the browser's storage. Ours: the dark sheet is exchanged
  without a second load: the pages with a sheet of their own and the first visit after a release would still lose it, and the second
  load is there on purpose (`docs/features/dark-mode.md`).

### Notices on a page (`note`, `dnote`, 23 December, live)

- **What:** a white card with a coloured icon, light grey inside a form; only one above the content. "The One Notice Rule".
- **The problem:** seven colours, nearly everything looked like a warning, and three boxes pushed the list down.
- **Why this one:** ours: calm and still easy to see, dark words, the icon says the kind. On a computer the button stands at
  the right: the least height, always the same place.
- **Turned down:** a soft colour behind it (seen first, but four colours are back); a line without a box (something important
  is easy to miss).

### A message that cannot be sent (29 December)

- **What:** the notice first. The words below it, read-only, grey, as tall as they are, with "Copy" - or without it where they go
  along to the conversation by themselves; its button is the one coral one. "Send message" only where sending again can work.
- **The problem:** the window closed without a word and the text was gone.
- **Why this one:** ours: a button that is refused every time is no way on, and words nobody can send are still worth keeping.
- **Turned down:** the form with the notice above it and "Send message" still there (two buttons, one of them in vain).

### The first e-mail came back (29 December, waits for Jan's look)

- **What:** a new account whose address does not exist gets a page of its own in the look of "Check your email": the reason in
  one sentence, the address ready to correct, "This address is right, try again" under it. Every other reason is a notice.
- **The problem:** the sign-up looked fine, and the player never got a sign-in link or a notification.
- **Why this one:** Jan's: accounts there today are never locked, so they get a strip; a new one is minutes old and the typing
  mistake is still in sight. Ours: the reason names the provider ("Gmail says …"), so nobody feels blamed.
- **Turned down:** the same page for everybody (locks out people who have used the site for years); a page also for a full inbox
  or a provider that blocks us (nothing the player did); a window over the page (closed without reading).

### The code to confirm the address (29 December, waits for Jan's look)

- **What:** six digits, the field of the sign-in code, on the welcome page above the question and on a page of its own. Its button
  is outlined on the welcome page: the coral one is still the first puzzle.
- **The problem:** 31 % of new accounts never opened the link: it means leaving the page for the mail app.
- **Why this one:** ours: the code can be read in the phone's notification. The link stays for a computer.
- **Turned down:** the code instead of the welcome question (asks for work before the first look at the site).

### The site's line in a conversation (`smc`, 25 December, live)

- **What:** a white card with the puzzle, its buttons right below.
- **The problem:** a yellow box that looked like a warning, for good news.
- **Why this one:** reason not recorded. The lab said for it: you see which puzzle it is about; against it: it is taller than
  any message. We had suggested a quiet line with an icon, as chat apps have.

### Labels (`labels`, 23 December, live)

- **What:** a thin grey line for a fact, coral for you, solid coral for new. [labels.md](../labels.md)
- **The problem:** about ten colours, and the same colour meant different things.
- **Why this one:** ours: easy to read, and what is about you stands out. **Cost:** "Reserved" or "Declined" do not shout,
  you have to read them.
- **Turned down:** icon and word without a box ("Draft" is easy to miss, several look like a sentence); soft colours (four to
  learn, and beside "1st try" and Unboxed a row is colourful again).

### Applause in the bell is one row (`bellapp`, 30 December)

- **What:** from two results on, the applause under one heading is one row: up to two faces, "Anna, Petr and 5 others applauded 4
  of your finishes", the puzzles' names, two pictures. A tap opens the results in place, each with who applauded. "Was faster than
  you" folds the same way in a row of its own.
- **The problem:** whoever gets a lot of applause saw nothing else in the bell, and what needs an answer was pushed out.
- **Why this one:** ours: the row of a followed puzzler's day looks and opens like this already, so there is nothing to learn. The
  names stay in sight, which is the joy of it, and the bell's few places show different things again.
- **Turned down:** one line for all applause that leads to a list of its own, like the times of followed puzzlers (the names are a
  tap away; applause is about you, their times are not); a row for each result (as it was).
- **Always:** comments keep a row each and stand before the applause: somebody wrote words. One result alone keeps its sentence.

## When there is nothing, or not yet

### Nothing here yet (`none`, 23 December, taken back on 29 December; now `empty`, live)

- **What:** a small icon in two colours, one sentence, one button, in the middle, no card. "The Nothing Here Rule".
- **The problem:** some 35 ways to say it, mostly with nothing to tap, and a yellow warning after a search.
- **Before:** a faint, dashed drawing of the rows that will be here, the words over its end (`none`, reason not recorded). The lab had warned
  that it can look like loading; dashed frames that stand still were to prevent that.
- **Why it was taken back:** a faint list looks as if the page had not finished loading. Drawn shapes may stand only for something that is
  still on its way, and an empty list never has drawn rows or frames, anywhere.
- **Why this one:** ours: it looks least like loading (grey rows start at the left, this stands in the middle), it says what will be here, and
  people know it from other apps. The button stays in view above the keyboard: in the iPhone app the icon steps aside for it.
- **Turned down:** on 29 December only the words and the button (bare for somebody new, and somebody else's list is one lonely
  sentence), and from the left with the icon beside the words (closer to the shape of a row). On 23 December a short white card
  (ours), and a big icon in the middle (the most room, the button could end up under the keyboard).

### A search in an own list that finds nothing (29 December, live)

- **What:** the rows "Show others which ones you solved" and "Filter by my fields / Display" step back while something is typed and nothing is
  found. The count and the order stay.
- **The problem:** on a phone the sentence and its button lay under the keyboard: one saw an empty list and no reason.
- **Why this one:** the sentence is what must be seen. The button does the same as the × in the field, which is always in sight. "0 puzzles" and the
  order stay as in the puzzle database: one look for one state.
- **Turned down:** the count and the order step back too (ours: the whole button in sight on the iPhone, but only just, and gone again with
  larger letters); stepping back when the keyboard comes (things would move with it).

### A picker's search without a hit (28 December, live)

- **What:** the open list says "Nothing found for “…”" in one plain line: brand, puzzle and event when editing a result, event when adding one.
- **The problem:** the list shut without a word, and Enter on a puzzle that was not found saved the result with its old puzzle. After two
  letters the event picker said the library's own "No results found", also when the search itself had failed. With the line there the list
  is open, and Enter stays in it.
- **Why this one:** the words the other searches have, in the line the other pickers have. Only when it is true: not while the list is on its
  way, not after it failed.
- **Not on the add form's brand and puzzle:** "Add as a new …" is the answer there.

### A page that says one thing (`one`, `done`, 23 December, live)

- **What:** no card, a big thin icon, one sentence, one button, in the middle. "The One Thing Page Rule".
- **Why this one:** reason not recorded. The lab said for it: even simpler, and on a phone it looks like a page of the app;
  against it: a bit lost on a big screen.
- **Turned down:** a white card (ours: tidy, the family of the notices); with the mascot (the friendliest, but he runs and
  smiles also when you delete your account).

### While something loads (`load`, 23 December, live)

- **What:** nothing for a second, then grey shapes in the real places, after ten seconds "Try again". "The Loading Rule".
- **Why this one:** ours: most things are there within a second and a flash only makes the site feel slower; the shapes say
  what is coming, and nothing jumps.
- **Turned down:** a small circle (says nothing about what comes); a thin line on top (an empty page under it looks broken).

### An open list while it loads (30 December)

- **What:** `load` for the lists under a field, "Show more" and the picture editors, which still had a wheel. No panel in the first second,
  then grey rows; rows that are here fade; words after ten seconds and after a failure. [loading.md](../loading.md#an-open-list)
- **The problem:** a wheel in most pickers, the word "Loading" in one, nothing in the others. Most searches had no end when the server did not
  answer, and a failed one said "nothing found". A brand list that did not load offered only "Add as a new brand".
- **Why this one:** ours: the field has its ring and the cursor, that is answer enough for a second. An empty white panel and grey
  rows at once both flash with a quick answer. "Add as a new …" comes with the answer: a slow second must not lead somebody to add
  a brand that is there.
- **The puzzles of a brand are not cut off** after ten seconds: on a slow phone the answer may still come.
- **A list that did not load stays said** while somebody searches beside it: a search that finds nothing says nothing about the list.
- **The picture editors' grey card is one step darker** than the usual grey: the ground round it has that grey already (31 December).

### Progress (`prog`, 23 December, live)

- **What:** one thicker bar with its number, coral for you, grey for the rest; steps are numbers.
  [progress.md](../progress.md)
- **Why this one:** ours: a bar alone is a guess. "Full" is a word, not a colour.
- **Turned down:** a ring (long numbers don't fit, two rings are hard to compare); small blocks (playful, but two near
  numbers look the same).
- **Never more than what is needed** (27 December): ours. With enough puzzles and no skill tier yet the card read "11 / 10". The
  number is counted at once, the tier only every 15 minutes, so the number is not the reason any more. The card then says "The
  skill tier shows up within 15 minutes", without a bar.
  In the MSP Rating card a condition that is reached has its tick and the number alone, "63" and not "63 / 50".

### A search that repaired a typing mistake (29 December, live)

- **What:** one quiet line above the results: "No matches for “harry poter”. Showing results for “harry potter”." and "Add a
  puzzle that is missing" (`_search_repair_line.html.twig`, a status line). The site search on the web and in the apps, and
  the puzzle database.
- **The problem:** one wrong letter answered "No matches", and the puzzle was there.
- **Why this one:** the results are there at once, without a tap, and the line says why they do not match the text. The way
  to add a puzzle stays, because the typed name may be right.
- **Turned down:** "Did you mean …?" with a link (a tap more for the same results); repairing without a word (marks in the
  names would not match what was typed); a coloured box (nothing is wrong); saying it when only the order of the words
  differs (the person's own words are in the names); repairing names of people.

## What is locked, and who is hidden

### For members only (`lock`, 23 December, live)

- **What:** a blurred, made-up picture, the words and one button below. "The Glass Rule".
- **The problem:** at least eight looks, most said only that it is for members and not what it is.
- **Why this one:** Jan: behind it are only made-up things, never real data. Ours: the picture shows there is something nice,
  the words say what.
- **Turned down:** words on the picture (says less); one line (nobody gets curious).
- **Use something else when:** the place is small: a lock and "Members". Or a person's own true number in plain words can
  invite: the teaser on Insights, which Jan likes and which stays, and the quiet lines with a padlock on Statistics and
  Compare.

### Lending and selling without a membership (`lcs`, 25 December, live)

- **What:** the same glass. **Why this one:** ours: a padlock says no, but not what you would get. Giving back, passing on
  and closing old offers stay free: nobody is locked out of something they started.

### The free trial (`smc`, 25 December, live)

- **What:** its offer keeps the light coral ground, the one at the end of the page is a white card.
- **Why this one:** ours: the first is the one thing on that page that should catch the eye; the second was the only dark box
  on the site.

### A private player in messages (`hname`, 25 December, live)

- **What:** "Private player" until they answer. **Why this one:** ours: the conversation showed the name before they said
  yes. Their answer shows who they are.

### A participant whose name the organiser hid (31 December)

- **What:** "Hidden Puzzler" in place of the name, without flag and link; time and place stay. The organiser sees the real name with
  the mark "Hidden from public". **The problem:** people ask for their name to be taken out of public results.
- **Why this one:** Jan: "sounds the best to me", and the site says it already for somebody who is not shown.
- **Turned down:** "Name withheld". Also short names ("Anna S.") for everybody by default: Jan wants full names, short ones only where
  the organiser chose them.

### Difficulty for people without a membership (23 December, live)

- **What:** not shown in lists. **Why this one:** reason not recorded; we had suggested it.

### What waits for review, under its field (29 December, live)

- **What:** every field of "Suggest a change" stays open; under it a small line "Waiting for review: 1500" (`.waiting-value`),
  one's own with "Take it back" behind the sentence. A long value stops after two lines with "Show more" (`.cut-text`, the
  same as a comment on a collection's puzzle).
- **The problem:** the field was locked, so a player who knew better could not say so and had to wait for weeks.
- **Why this one:** a player asked for it and Jan wants it: the moderator decides between two values, not the first one who came.
- **After "Take it back"** the tapped line says "Your suggestion is taken back." The site's message lay over the window's buttons,
  a notice at its top is out of sight for somebody further down.
- **Turned down:** the name of who suggested it (nobody should feel corrected by a person); the photo itself (nobody
  approved it yet); a link to a list of what waits (the value stands there already).
