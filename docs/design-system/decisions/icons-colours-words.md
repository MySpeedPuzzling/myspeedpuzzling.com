# Why: icons, colours and words

Part of [Why it looks like this](../decisions.md): how to read an entry and the principles (the numbers in brackets) are
there. A "… Rule" in quotes stands in [DESIGN.md](../../../DESIGN.md#components). What each icon means now is only in
[icons.md](../icons.md).

## Icons

### Our own set (`set`, `fico`, 23 December, live)

- **What:** one drawing per meaning, in one line; soft coral when off, solid when on, a plain line when it only tells
  something. "The Icon Rule".
- **Why this one:** Jan: an icon helps to recognise a thing, also for people who see badly, and on and off should be seen in
  the icon itself. He chose it against our advice to keep ready-made ones for everyday things.
- **Turned down:** words only (you read every pill); ready-made icons (nothing in them says "jigsaw").
- **Cost:** every new meaning needs a drawing, tried at 16, 20 and 24 px.

### Icons that got a new sign (`ics`, `icn`, `shm`, 25 December, live)

All follow one reason, ours: the old drawing already meant something else, or came from another set. The ones that teach
something:

| Meaning | Sign | Why, and what was turned down |
|---|---|---|
| Not solved yet | an empty circle | pairs with the circle with a tick; the hourglass means waiting; the piece stands for any puzzle |
| This cannot be edited here | a crossed pencil | the padlock looked as if you had to pay |
| Shared with chosen people | an eye with a person | belongs to the open and the crossed eye; two or three people mean a pair or a team |
| Our answer | our own megaphone | the speech bubble with an arrow is close to comments |
| Add | a plain plus | a plus in a circle on a round button is a circle in a circle (`adds`) |
| Choosing the language | a speech bubble with a letter | the globe means worldwide and the world championship; a flag is a country, not a language |
| Sign in | a door with an arrow in | the opposite of Sign out; Jan asked for a real door with both posts; one person means "Me" and solo |
| The team, and a token | a shield, and a key on a card | reason not recorded; we had suggested the plain key for the token |
| Check-in, participants | a list with a tick, a list of people | reason not recorded; we had suggested people in both |
| Bring it to an event | the bag, as before | reason not recorded; the only one of that round that stayed against our suggestion |

### A recorded video (`vrec`, 26 December, live)

- **What:** a picture with a play sign: time-lapse videos, a solve filmed in advance. The camera means live video only.
- **Why this one:** ours: one sign said both "somebody is filming now" and "you can watch this later". Everybody knows the play
  sign from video pages.
- **Turned down:** a filled play sign (our set is drawn in lines); a bar under it (too many lines when small); fast forward
  (fits only a time-lapse).

### One icon for "helpful" and "good at" (`thumb`, 26 December, live)

- **What:** the thumb means both. **Why this one:** ours: a thumb says "good at" by itself and the word is always beside it.
- **Turned down:** a strong arm: one meaning each, but it looks like sport.
- **This is the exception to one icon, one meaning.** It holds only while the word stands there (9).

### A private player's face (`priv`, 25 December, live)

- **What:** hat and glasses, in our own line.
- **Why this one:** reason not recorded. The lab said for it: friendly when it is big. Against it: the lines run together in
  small lists, and there are two signs for "private".
- **Turned down:** the crossed eye (ours: our sign for hidden, clear when small).
- **In a pair or team** ("Who's solving?") too since 30 December: no flag and no letter there, both would tell something about them.

### A player without a photo (`noph`, `cface`, 25 December, live)

- **What:** the whole flag, everywhere; the first letter only where no country is known.
- **Why this one:** ours: people know the flags from every list, so only the few other places change. **Turned down:** letter
  and flag (every list would change).
- **One's own face too** since 30 December: the bars, the menu, Settings, line-ups and the pickers of players. The apps' own bars load the
  flag as a picture (`public/img/flags`). In a picker a private player is the hat and glasses as everywhere; only a
  name without an account is a grey figure.

### The Master sign keeps its star (`star2`, 25 December, live)

- **Why this one:** reason not recorded. We had suggested three arrows, because a red star beside a name also means
  "favourite". Ask before you redraw the sign of another level.

### "For organizers" and More (`menu`, 27 December)

- **What:** "For organizers" is a calendar with a plus, More is three lines.
- **Why this one:** ours: Events, a calendar with a star, stands right above it in the same bar, and an organiser adds events.
  The three lines are what people know as "there is more". The phones take the calendar with their new menu.

### The edge of a flag (`sms`, 26 December, live; organisers' pages and live rounds after 28 February)

- **What:** a thin quiet line. **Why this one:** ours: the white part of a flag needs an end; the soft shadow had none and
  looked dirty when small.
- **One rule draws it** since 30 December (`app.scss`): it finds every flag by itself. Before, a flag had to ask for it with a class, and
  about every third did not (`FlagLineGuardTest`).

## Colours

### One orange, one dark blue, one coral, one grey (`smc`, 25 December, live)

- **What:** orange for "look at this"; our dark blue for titles and times instead of almost black; the shared coral in the
  picture editor's panel; one darker grey for small words.
- **Why this one:** ours: one colour, one meaning, and small words that can be read in the sun. **Cost:** titles are a little
  softer; the orange is closer to coral than the yellow was.
- **Jan's earlier choice** was the pale grey for pages not redone yet; when most were, he took the darker one.

### One value for each quiet grey and the light coral (27 December, a tidying up, no pick)

- **What:** values that nobody could tell apart became one: the pale ground, the line between rows, the edge around something, our dark blue
  for headings and names of fields, the light coral, the very pale red of a button that deletes.
- **Why:** they were typed at different times, not chosen.
- **Seen a little:** the search field for a co-puzzler and the circle of a membership plan were too weak for a field; they have the
  edge of every other field.
- **Not touched:** the apps' menu and the site's top bar (not decided yet), the result pills, leagues, tables embedded on other sites,
  e-mails, the organisers' own parts and the pages of online events (after 28 February).

### Colours are named by what they are for (28 December, how it is built, no pick)

- **What:** in our styles a ground, a word and a line have names of their own: `$card`, `$ink`, `$line`. In the light nothing
  changes: every sheet is the same to the byte. Which name is for what: [colours-by-job.md](../colours-by-job.md).
- **Why:** one grey had three jobs. The grey of a line is also an empty bar and the edge of a tile; white is a card, a window
  and a word on coral. A dark look has to change a card and leave the word, and nobody can do that while both are called white.
- **Turned down:** turning the finished colours round by a rule (photos, coral and shadows come out wrong); a second value typed
  beside every colour (some 1900 places, forgotten in the next new rule); switching while the page runs, with a custom property
  for each colour (Sass cannot do its sums with them, and the pages of online events use the same file: not before March).
- **Cost:** a builder has to think what a colour is for. A guard says it, with the name to write.

### The iPhone's tab bar: coral instead of grey (`iosbar`, 27 December, from app 1.4.0)

- **What:** the selected tab lies on our pale coral with a thin soft line around it, and more of the page shines through the
  bar. The picture on Me has a coral ring when it is selected.
- **Why this one:** Jan: the bar had grey in it, and too much of being nice was given up for contrast. Ours: one brand colour
  instead of a grey that is not ours; the line keeps the shape of the marker over warm pictures, where the pale coral alone
  melts into the bar.
- **Turned down:** the pale coral without a line (see above); the system's full glass, because over a dark photo the words cannot be
  read; the grey marker with the hard border, for everybody.
- **Use something else when:** the phone has Increase Contrast or Reduce Transparency on: then the hard border and the whiter bar stay. They
  were made for a player who sees badly, and those switches tell us who needs them.
- **Android** keeps its bar: Jan likes it. Numbers and how it is made:
  [native-chrome.md](../../features/mobile-apps/native-chrome.md) "Tab bar look".

### The panel around a picture you share (27 December, live)

- **What:** its coral words, pale coral, greys, green ticks and the dim behind "straighten" are the shared ones. The month's carousel has the same panel.
- **Why this one:** ours: the panel is a page like any other, a word there is as readable as elsewhere. Jan said yes to it, his own reason is
  not recorded.
- **"Story / Post / Square" is the shared switch now**, as every choice of one of a few (`chos`): it was a left-over with a look of its
  own. It is 4 px lower than elsewhere, so the picture keeps its size and place. On a phone from 360 to 389 px the words
  have 10 px beside them instead of 14: in Czech, the longest language, the undo arrow stood partly outside a 360 px screen.
- **Not touched:** the picture itself, its letters and colours. People post it, and an older one beside a newer one must look the same.

### White words on coral, and on the tier colours (`tierw`, 22 and 25 December, live)

- **What:** both stay white.
- **Why this one:** on coral Jan had seen the alternatives and chose white; dark words on coral are out. On the pale tier
  colours: reason not recorded; we had suggested dark words on the three palest.
- **Turned down:** darker tier colours: the greens look alike and yellow turns brown.
- **So:** coral and the tier colours never carry something only by their words' colour. Coral is the one written exception to
  readable contrast ([PRODUCT.md](../../../PRODUCT.md)); the tier colours act like a second one that is not written there
  yet.

### No coral shadows (`sms`, 26 December, live; pages of a live round after 28 February)

- **What:** every shadow is our dark blue, also under "New" in the feed. **Why this one:** ours: it looked older than the
  rest of the site.

### White cards with a soft shadow (22 December, live)

- **What:** "The Lift Rule". **Why this one:** Jan: white on white without a shadow loses its edges and looks unfinished; he
  wants depth, and still clean. No tints from pictures: too many colours.
- **Use something else when:** it lies in a card already: a flat grey tile, or nothing.

### Links (`sms`, 26 December, live)

- **What:** dark red, with a line under them inside a sentence; the names of people stay dark.
- **Beside it a quiet kind,** dark with a line, for side ways beside facts, in page heads, notices and hints.
- **Why this one:** ours: the light red is hard to read in small letters, and the line helps who does not see red well.
- **Turned down:** dark words with a line everywhere: the calmest, but a page of links gets many lines.

### Which pages stay as they are until March (27 December, live)

- **What:** one class, `OnlineEventPages`, knows the pages of online events, the displays, the projector stopwatch and results entry. The
  pages themselves ask it, and the apps' path configuration can.
- **The problem:** the names of these pages were a pattern inside the layout. Nothing else could ask it, and the apps have to know such a
  page before it is loaded.
- **Why this one** (ours): the same pages stay as they are for every change of the look, so one list, never a second copy that
  disagrees one day.
- **Turned down:** the pattern once more in the path configuration; a mark on each controller: about two hundred, and a new one forgets it.

### Dark: who chooses, and how a page turns (27 December, live)

- **What:** dark blue. It follows the device by itself; Automatic, Light and Dark are kept on each phone or browser. The
  server decides per page and links the dark sheet, or does not ([dark-mode.md](../../features/dark-mode.md)).
- **Why this one:** Jan chose the blue, a clear favourite, that it follows the phone from the first day, and one choice
  per phone: a guest has it too, and it is known before anybody signs in. The sheet that is there or not is ours: of eight
  ways tried it was the only one where nothing dark stayed on an online event page, nothing blinked and no typed text was lost.
- **Turned down:** warm near-black and black with greys; the choice on the account; a sign on the page's root that
  the styles ask for; a script that turns the page.
- **Cost:** a full load on the way between a dark page and a light one; with Automatic everybody loads the dark sheet once per
  release, also who never sees it.

### The colours of a level in the dark (29 December, a repair, no pick)

- **What:** the ring around the picture and its "Lv 46" have values of their own in the dark: a lighter violet and magenta, the rest of
  the circle stronger, white words as in the light. Levels 40-49 are a black tab with a pale edge and a pale blue ring.
- **The problem:** both looks had the same colours. The ring of levels 40-49 is almost black: on a dark page it was gone, and the
  rest of the circle could hardly be seen on any level.
- **Why this one:** ours. A black belt stays a black belt: on a dark page it is seen by its edge. A bright tab is gold's alone, so
  level 50 stays the summit. The pale ring is bluer than both silvers of the medals, so it is not read as one.
- **Turned down:** every tab in the ring's bright colour with dark words: calm to read, but dark words on pink, and gold is one of six
  bright ones. A black ring between two pale lines: the way to the next level is not seen, and small it is a white ring.
- **The medal of "Level up"** is white in every look and keeps the colours for white: the pale ring would not be seen on it.

### Purple in the dark (`dlook`, `dtab`, `dbar`, 30 December, live on the website; in the apps with version 1.5.0)

- **What:** in the dark look the main colour is purple: the button, links, your own row and what is chosen. The quiet icons are light blue
  inside. In a chart you are purple and the other one is yellow. The light look stays coral.
- **The switch and the bar at the bottom:** the chosen place has a deep purple ground with a thin line and a very light icon. On Android
  the short tile of the system has no line.
- **The problem:** coral inside the quiet icons turned brownish on dark blue, and a grey-blue piece, a coral line and a coral icon all said
  "chosen" at once.
- **Why this one:** ours: purple is one colour in several steps, so it stays calm, and a blue icon is quiet, a purple one is chosen.
- **Every** icon that is not chosen is blue (`$icon-quiet`), also a plain line in a button, a list or a tile. Only the
  places to go to (the bars, the lists at the left of Home and Settings) have white ones. Purple is left for an icon beside a
  purple word, for something of yours and for what is on.
- **Turned down:** coral everywhere, as it was; purple inside the quiet icons too, where quiet and chosen come close to each other; blue, which
  looks like many other apps and is not in our logo. For the chosen place a full purple: it looks like a button and competes with Save.
- **Cost:** the button has another colour in each look, and notices with information use the light blue already.
- **Coral that says something stays:** wrong, delete, what waits for you, what is on now. In the apps the widgets, the icon's shortcuts and
  the notifications stay coral as well: they lie on the phone's own ground beside our coral icon.
- **Older apps stay coral altogether,** page and bars: a purple page between coral bars would look broken ([dark.md](../dark.md#two-dark-sheets)).

### The menu under the page in the dark (`mdim`, 28 December, in the apps with version 1.5.0)

- **What:** the menu's ground and its cards are each one step lighter than on a page, and the page beside it is dimmed more, with a
  fine line along its round side. In the light only the dimming changes.
- **The problem:** Jan wanted what lies beside the open menu darker in the light look and easier to tell from it in the dark one. Both were almost black.
- **Why this one:** ours: in the dark whatever lies nearer is lighter, and the menu is what is used then. Jan's reason not recorded.
- **Turned down:** only a stronger dimming with today's ground; a page made lighter and bluish instead of darker. Reasons not recorded.
- **Older apps keep the darker ground:** they paint it themselves behind the clock, another one would show a seam there.

## Words and numbers

### No capitals (`caps`, 25 December, live)

- **What:** headings in normal letters, also in the footer. **Why this one:** ours: easier to read, and like every other
  heading.

### Tips for a photo of a new puzzle (`tips`, 25 December, live)

- **What:** a finished puzzle is fine for a new one; a change needs the box.
- **The problem:** two texts said opposite things. **Why this one:** ours: nobody who adds a time is stopped by a missing
  box, but the picture everybody sees should be the box.

### Organisers are spoken to like players (`tone`, 26 December, live)

- **What:** informal in Czech and German on every page and, since 28 December, in every e-mail (Jan). Only legal texts stay
  formal, French stays "vous".
- **Why this one:** ours: most pages did it already and a few mixed both; the e-mails mixed both too, and the site and
  its mails are one voice. **Turned down:** formal for organisers, formal in e-mails.

### One-time event, organization, series, league (30 December)

- **What:** five words, one meaning each, on every page, in every help and e-mail:
  - **One-time event:** one competition or meet-up on one date or one weekend. A yearly championship is one one-time event
    **per year**.
  - **Organization:** who runs it - an association, a club, a shop. It keeps the years of a championship together, and
    everything else they run.
  - **Series:** the same format again and again, every week or month. The series is the format, an edition is one date of
    it; so a series' name has no year and no single date in it.
  - **League:** the same players or teams come back, and their results add up to a final standing.
  - **Round:** one start inside an event, with its own puzzle and ranking.
- **The problem:** two of our own texts told organisers to make a series for something yearly, and an organization keeps
  its events together too. So the same championship could be entered in two ways.
- **Why this one:** Jan's model. Ours, for the words: each year of a championship has its own name, place, registration and
  rounds, and people look for "the championship of that year", so it is an event; what stays the same is who runs it.
- **Turned down:** a series per championship with one edition a year (a level more to open, nearly empty for years, and the
  organization already does it).
- **Stays:** moving a one-time event into a series, for a date of a weekly or monthly format that was created on its own.

### Adding what you solved (`wrd` addtime, 1 January 2027)

- **What:** "Add a solve" on every button that opens the add form, "Add another solve" after a saved one. One wording in each language:
  Přidat složení, Ergebnis eintragen, Añadir resolución, Ajouter une résolution, 記録を追加.
- **The problem:** until 1 January the button said "Add a time" (the pick of 26 December). Behind it one can add a relaxed solve, which
  has no time: a player pointed out that the word does not fit there. **Why this one:** true for both, and "solve" is the word the
  achievements and statistics have in every language.
- **Where a time is there for sure, the time is named:** "Done! Add a time" on the own stopwatch, "Add my time" when several puzzled by one
  stopwatch, boards that need a time ("Add a solo time of a 500-piece puzzle"), sentences about times.
- **Its icon is the plus**, never the stopwatch: on a button the stopwatch means "start the clock". Two buttons keep it
  until 28 February: an online event's "Add a solve" and the one beside a round's puzzle (`docs/TODO.md`, `AddASolveWordTest`).
- **Turned down:** "Add a time" (see above), "Add a result" (right for relaxed solves, but sounds like a competition), "Track" (alone on a
  button it could mean "start the clock now", and other languages have no short word). German has only "Ergebnis" for it ("Puzzle
  eintragen" would be a new puzzle for the database), French "assemblage" is warmer, but "résolution" is our word everywhere else.
- **Stay:** "Add" in the top bar and "Add a puzzle" on the front page (the whole form, collection too), "Add your first puzzle" on an
  empty list (its line says "With a time or without"), "Add to my profile" (takes over an official result). The apps' own texts
  follow with a release (their `CHANGELOG.md`).
- **Since 27 December:** the English verb on buttons, invitations and achievements is "Add", not "Log" ("Add 5 first-attempt
  solves"). In running text "log" may stay ("Every puzzle you log adds XP"), and so may the noun ("Time Log").

### People you follow (`wrd` follow, 26 December, live)

- **What:** his pick: "Follow", "Following" when it is on and as the filter, "People you follow" for the page and the menu. The
  star stays.
- **The problem:** one list had two words, "favorites" and "following". **Why this one:** it says what it really does, and it
  is the word most apps use; the feed and the notifications had it already. **Turned down:** "Favorite" (warm, but "New times
  from your favorites" says less).
- **Only words:** still one list, so who may see, write to or ask whom is as before. Addresses, code and the API say
  "favorite". A split into two lists would be a task of its own.

### Who can see it (`whos`, 27 December, live)

- **What:** Everybody / Only people I choose / Only me, for a player's own collections and lists: where it is chosen, under the
  title of the page and in the library. The question above the choices is "Who can see it?".
- **Why this one:** Jan's pick on 27 December. The words answer the question with people, so there is nothing to work out. Before,
  one chose "Everybody" for a collection and its page then said "Public".
- **Turned down:** Public / Chosen people / Private: shorter, but "private" does not say whether people you chose can see it.
- **One order**, his too: Everybody, Only people I choose, Only me, wherever it is chosen (a gallery's "Anyone with the link" stands
  between). Until 30 December it was the other way round. What is chosen beforehand did not change (`WhoCanSeeItFormsTest`).
- **Galleries** keep the two choices only they have, "On my profile" and "Anyone with the link"; "Chosen people" there became
  "Only people I choose". On the owner's gallery cards it reads "Shared with 3", as in the library: three lines in German and
  French became one or two, and the number says more. Without anybody "Shared with nobody yet", not the library's "Choose people…": there
  it is a link, here a label, and a label tells how it is. Only the owner sees it.
- **On somebody else's page** these words never stand, "I" would be the wrong person: a chosen viewer reads "Shared with you",
  everybody else "This list is private".
- **Keep their own words:** an organization's collection ("Only the team"), an event's list. The API says public / shared / private.
- **In code:** `CollectionVisibility::choices()` and `translationKey()`, `collections.form.visibility.*`. A form sends the answer's
  name, never its position: with positions, a page left open while the order changed would save another answer than the picked one.

### Dates and the time of day (`wrd`, 26 December, live)

- **What:** his pick: "8 Oct 2026", this year "8 Oct"; "19:30". A full month stays full: "8 October 2026". In lists of
  results and loans every language leaves this year out (`result_date(…, 'compact')`), and a range names its year once.
- **Keeps its year:** what one needs to understand it (vouchers, membership, payments, moderators' pages), a single result on its
  own page, and My data: a table over many years that people read and export like a spreadsheet.
- **Why this one:** ours: 08.10. is August for an American and October for a European. Other languages keep their own way.
- **In code:** British English for dates, one place decides: `DateLocale` (Twig's `format_date` asks it) and
  `date_locale.js`; `ShortDate` where a language writes numbers. The pages of online events follow after February
  (`docs/TODO.md`); examples of what one may type keep "6 pm".

### Thousands (`thou`, 26 December, live)

- **What:** no comma ever, a space only from 100000; a rounded number with a plus has the space earlier: "12 500+".
- **Why this one:** Jan's own rule from October, and his change for the rounded ones; why no comma: reason not recorded.
- Prices too: "€1200", two decimals or none; how they are written is the next entry.

### How a price is written (`pric`, 26 December, live)

- **What:** the currency's sign everywhere, where the reader's language puts it: "€25" in English, "25 €" in German, "25 Kč" in
  Czech. A currency without a sign in that language keeps its letters: "CZK 25" in English. `Value\PriceText`, in Twig `|price_in`.
- **Why this one:** Jan's pick on 26 December. It is the shortest, and what people saw most already (the cards of offers);
  before, the same offer was "€25" on its card and "25 EUR" in messages and in the history.
- **Turned down:** the letters everywhere ("25 EUR"): one meaning in every language, but longer, and every card would change;
  mixed, as it was.
- **Also the web's plans and the gift vouchers:** "6,00 € / Monat". Only the writing changed; the amounts, and that a plan always
  has two decimals, are as before (`OurOwnPricesTest`).
- **Stay:** a currency the seller typed stays in the seller's words, after the number. The API and the exports give the number
  and the code. What Stripe and the stores write themselves.

### Country names (`ctry`, 26 December, live)

- **What:** four long English names are short. **Why this one:** ours: the standard list has heavy ones, and profiles and
  filters should say the same.

### Names of rounds we made (`rnme`, 26 December, live)

- **What:** in the reader's language; a name somebody typed stays as typed. **Why this one:** ours: a German event showed
  German names to everybody.
- **Where:** players' pages, with Twig `round_name(name, generatedName)` (`Services\RoundNames`). The name stays stored as it
  was written; `competition_round.generated_name` says what it means and counts only while the name is still our text.
- **Not here:** organisers' own pages (they work with the stored name: the form, the sheet's tabs, imports), online
  events, displays, standings, embeds, e-mails, the calendar file, exports and the APIs. Leagues' rounds ("Week 3 – place")
  and an imported "Solo - puzzle" have a typed part and are not marked.

### The Revenue page counts what reaches our account (29 December, admins only)

- **What:** every amount is after tax and fees: the MRR, the revenue, its parts, the months. "Players paid CZK …" stands small under
  the revenue, the only one before them. Full numbers, never "41.3k".
- **The problem:** the page showed what players paid, with "after fees" as a help line, and left those who won't renew out of the
  MRR on the card but not on the chart. Nobody could see why the MRR changed or what a month's revenue was made of.
- **Why this one:** Jan: always calculate with what reaches our account, and somebody who cancelled but is paid up counts until it
  really ends. Ours: one card never mixes the two kinds of amounts, and parts that add up explain a number without a second page.
- **The colours of the parts:** New is our indigo, Renewals the dark of words, One time grey (the designer's choice). The signs of web,
  iPhone and Android are grey there: the designer's choice too, reason not recorded.
- **Turned down:** price changes as a part of the growth, because no old prices are kept and a guess would look like a fact. The foot
  of the page says so.
- **Open again when:** the stores tell exact amounts, or Stripe charges VAT on the web.
