# How predictions feel to players

Status: **built 2026-12-14** (B, Friendly zones; decisions and go-ahead by Jan the same day, started 2026-12-13); decision 15 (the range is the prediction) built 2026-12-15. The brief: [`prediction-feel-brief.md`](./prediction-feel-brief.md).

The model stays as it is. This is about what a player reads after (and before) a solve.

## Directions (claude.ai artifacts, private to Jan until shared)

| | Direction | Idea | Link |
|---|---|---|---|
| A | Good news first | A slow card opens with a true, good fact about the player; the prediction is the second line | <https://claude.ai/artifact/Qxo1jAS5iwSj8xrXV3xSLU> |
| B | Friendly zones | Five zones from the five stored numbers; names and colour on the fast side, the slow side fades out; the good fact is a line under the bar, and a fastest-ever time takes the headline | <https://claude.ai/artifact/8QDDBZMr5nKBPTgnzmaed4> |
| C | Time to beat | The top of the 50 % range is a target, the two lower lines are stretch targets | <https://claude.ai/artifact/RAS6HSKusPhWKGACfqnKMQ> |

Recommendation: **B**, with A's good fact on the slow side (that is how B is drawn). C only as something a player switches on.

Jan, 2026-12-13, on decision 1: no pick yet - brainstorm, research, experiment, and offer several different approaches.

## Round 2: ten approaches

All side by side on one finish, a month of cards, what the data says, three drawn combinations, a plan for a test with
players: <https://claude.ai/artifact/6ttG63fsKRWmJ5BHdn4hkt>

Replayed on the same 12,504 cards:

| Approach | What a slow finisher sees | Measured | Weak spot |
|---|---|---|---|
| 1 We get the grade | Our guess is judged ("We were 6 min off"), the same in both directions | Median miss 2.6 min; 72 % of guesses within 10 %, a median of 7 in a player's last 10; of the slow ones 44 % within 10 %, 84 % within 20 % | Admits a miss on every card; no score for pairs and teams yet |
| 2 Twenty dots | One normal dot among twenty | Any card with both ranges | New to most players, coarse |
| 3 Kind of solve | "A long one" | Every card, half are "A classic" | Five names can still be read as grades |
| 4 Zoom out | The trend against 20 puzzles ago leads | 72 % have enough history; of the slow ones 44 % faster, 14 % steady, 42 % slower | Bad news for those 42 % |
| 5 Your own shelf | "17th of your 38" | 78 % have ten results at the size; half of the slow finishes are in the faster half of the player's own times | The other half needs a neutral line |
| 6 Only forward | The next estimate | Every card | No joy for a fast finish |
| 7 Sealed guess | Nothing until opened | Not measurable | A tap for something members pay for |
| 8 You against us | Can win with a closer own guess | Only 10 % of these results come from the stopwatch, the rest are typed in later | Needs a guess before the solve |
| 9 Speaks when it's good | No prediction | 27 % silent cards, 82 % of members meet one in a month | Silence becomes the bad news |

Combinations drawn: dots + we get the grade, zones + own shelf, kind of solve + only forward.

Extra research: dot plots of 50 outcomes led to better and more consistent decisions than text in a controlled bus study
([B](https://mucollective.northwestern.edu/project/uncertainty-bus)); people stopped wearing trackers over constantly low
sleep scores they did not even think were wrong ([B](https://www.jmir.org/2026/1/e116289)). Nothing found that tests "our
estimate was off" wording, choosing the tone, or guessing one's own time first.

A test with players: two versions, two halves of the members, 30 days, one quiet "Did you like this?". Assuming answers on
1 card in 5 and an intra-player correlation of 0.2, two versions can be told apart from about 7 points, four from about 9.

## Decisions

| # | Question | Recommendation | Decided |
|---|---|---|---|
| 1 | Which direction | B | **B, Friendly zones** (Jan 2026-12-14, after round 2: "definitely seems to be the best for me") |
| 2 | Zone names | Wow / Great / Your pace on the bar; nothing named on the slow side | **Wow / Great / Your pace** (cs Fofr / Skvělé / Tvoje tempo), Jan 2026-12-14 **Superseded by 15**: the box says "Our prediction". |
| 3 | Widen the outer range to 85 or 90 % | No | **Keep 80 %**, Jan 2026-12-14 |
| 4 | Slow-side wording | "Within your range" / "This one took its time" | **As recommended**; a fastest-ever time takes the headline, a true good fact is the green line, Jan 2026-12-14 |
| 5 | Rough estimates | No zones; the guess is at fault, not the players | **As recommended**, Jan 2026-12-14 |
| 6 | Puzzle page: a target or only zones | Only zones | **Zones, no target** (Jan 2026-12-14, after seeing all three on phones) |
| 7 | The page title and the red "slower" numbers in the history block under the card | Neutral title, no red | **Fix both**: "Puzzle done!" / "Puzzle hotové!", slower differences grey, Jan 2026-12-14 |
| 8 | Tone (Jan 2026-12-14) | - | Warm, welcoming, always encouraging; light jokes about our crystal ball; several rotating messages per result; messages short; Czech says "ty", other languages informal too |
| 9 | Odds on the cards (Jan 2026-12-14: "what is 5 in 10 lands in?") | Remove them | **No odds on cards, lists or "Why?"**: "Your pace: 57–64 min", "The wider range we expected: 53–68 min"; hit rates only on the "how predictions work" page **Superseded by 15**: the box says "Our prediction". |
| 10 | "Up to 55 min on a slower day" (player feedback 2026-12-14: the solve came months after the last one, nothing was slow about the day; Jan: calling someone or their day slow is not motivating) | Never give a reason for a longer time - we do not know it | "Our prediction: **most likely 47–52 min, up to 55 min**" (cs "nejspíš 47–52 min, klidně až 55 min"); "The wider range we expect(ed)" instead of "From a great day to a slower one"; the bar's help only says which side is faster. `RecapTextsTest::testALongerTimeIsNeverASlowDay` **Superseded by 15**: the box says "Our prediction". |
| 11 | A long break is not on the card, though the prediction counts it (Jan 2026-12-15: the player should feel we took it into account) | From two calendar months since the last solve (`SolveBreak`) | A line "4 months since you last solved this puzzle. We took that into account." - never "your break": it is the time since *this puzzle*, and most such players solve others every week (Jan 2026-12-15, the first wording said "break") (12 months at most, then "more than N years") - only where the model counts it explicitly (`ShownPredictionModel::BREAK_COUNTING_VERSIONS`, v8 on), only for the player and an admin, only between two solves whose days are known, also on a solve added later (its prediction is reconstructed as of the solve, break included); texts of its own in the two calm zones (`RecapTextSet::AfterBreak`, "Welcome back to this one!", "The pieces missed you."), a personal best still wins |
| 11b | **Shown with v12 since 2026-12-15:** time away from puzzling altogether makes us less sure of any prediction, also on a puzzle never solved before | From 30 days without any sign of the player (`PuzzlingBreak`), only for a prediction that counts it (`AWAY_COUNTING_VERSIONS`, v12), and only when the break alone made this range at least 5 % wider and the range is not narrower than without the player's record | "Good to see you back after about 3 months! Our prediction is a little less sure this time." - "back" = back here: we only know that the player added nothing, so it never says they did not puzzle. That has to be true of **when results were recorded**, not only of when they were solved: a new member logging a solve of 2023 and then today's was never away, nor was a daily puzzler who adds a forgotten March solve. So the days run from the last time they solved or recorded anything (`GetPredictionBasis::awayDays()`), a back-dated solve gets no line, and an earlier result known only to its month or year counts until the end of it. "A little less sure" has to be true as well: 5 % is where the player can see it - from there on the ranges on the card differ with and without the break for 82 % of first tries and 96 % of repeats, at 3-5 % for about half (54 %); first tries reach it after about 45 days, repeats always. Measured on 90,000 solves of the dev copy: 1,083 breaks, 728 lines (0.8 % of the cards); the first version of the rule would have said 1,501, 418 of them (28 %) to people who had not been away; about the range, no minutes (they reach 1 minute on 50 only around 4 months), no judgement. When decision 11's line applies too, **this one shows alone**: it is the one that makes us less sure, and "Why?" has the date of the last solve of the puzzle anyway. Only for the player and an admin |
| 12 | Small puzzles: where the two fast lines meet after rounding, one second under the range was "Wow" (about 27 % of cards up to 300 pieces); where the slow ones met, one second over it "took longer" | Meeting lines leave out the far zone, never the calm one (Jan 2026-12-15: keep improving the warm feel; recommended 2026-12-14) | Under the range = Great, over it = still inside the wider range (open `Within`); the bar has no Wow then. `PredictionZoneBarFactoryTest::testMeetingLinesLeaveTheFarZoneOut` |
| 13 | A repeat predicted no faster than the player's own best (player feedback 2026-12-15: first solve 49:15, "≈ 50 min for you"; Jan: "still challenging but motivating and encouraging, not disappointing", "your call") | The model stays as it is - where it says "no faster", 56 % really were not - but the card never leads with a time slower than the player's own. `OwnBestOutlook` compares the prediction, raw and as shown, with the best time on the puzzle (unboxed ones included, the recap's "personal best") | Puzzle page: **`bar_high`** (prediction at or over the best, 10 % of repeats) = the headline is "Your best here: 49:15", a green line such as "You set the bar high!", our prediction is "Your pace: 48–52 min" as before, and no "We're quite sure"; **`within_reach`** (under 5 % faster) and **`likely`** = the time as before and the green line "Time for a new best!" (without the time since 2026-12-25, Jan: the page showed it twice - it stands once, in the player's own row of the numbers below, with their place; the sentence names "a new best" / "your best", never "a new one"). Three sentences each, another one every day (not a random one per view: the apps refresh the page in place, and the sentence must not change while it is read). The list sheet follows (time + certainty); recap "Your next try" in `bar_high`: "your best, 47:05, set the bar high!" with the range instead of one time - the best as of now (`GetPredictionBasis::bestTime()`), so a solve added days later and an old recap opened again are right too. Measured on 80,000 repeats since March 2026 (v12): a new best came in 37 / 70 / 94 % of the three, so only `likely` says that one is coming and `bar_high` promises nothing. This is the player's own time, not a goal we set, and it is not on the zone bar, so decision 6 (zones, no target) stands. Pairs and teams: not yet Since 15 our range stands in the white box under the best time, and there is no certainty anywhere. |
| 14 | Show players how our predictions did for them (Jan 2026-12-15: dots, "inside of Why", with numbers and "WOW effect … still readable and understandable"; "This solve" in our coral, "so it does not look like an error") | First thing inside "Why?": a dot for each of the last 30 times over the zones of the range bar, this solve in coral, landing last with two quiet rings | **As recommended, on the ranges (decision 15).** Each time stands in the zone its *own* prediction gave it, as its recap showed it; "took longer" is hollow and slate. The title counts: "22 of your last 30 times were in our range or faster" from two thirds on, else "Your last 30 times and our ranges"; nothing at all under half. It is the player's own history, not odds, so decision 9 stands. `PredictionTrackRecord` (the rules) + `GetPredictionTrackRecord` (one statement, as of the solve): only ranges stored **live**, solo, boxed, not suspicious, from 10 of them. Production 2026-12-15: of 1,478 such players 1,176 get the count and 277 the plain title; the median player has 76 % in the range or faster. Only for the player and an admin, not on a solve added later; the apps' "Why?" sheet shows the same. Dropped with the single number: the usual miss and "our closest call" |
| 15 | One number or the range (Jan 2026-12-15: "we predicted 55 and he has it in 56, but 56 was still in the confident range"; design B chosen the same day from three) | The range is the prediction, everywhere; the single "≈ 55 min" goes | A white box on the zones says "Our prediction **53–58 min**", a flag over it "Your time **56:12**"; "under 50 min" and "up to 62 min" stand under the bar. Lists show the range in a small box, or the player's own best where decision 13 applies; next try, sheet, pairs and teams the range too; a rough guess has no zones, only its wider range in a dashed box ("Our rough guess **50–80 min**"), and the recap reads the time against that range: inside it nothing is graded, over it "we guessed a bit short". A personal best has a green flag wherever it stands. Measured on 43,788 live solo predictions of 90 days: the time matched the single number to the minute in 11.7 %, was inside the range in 49.4 % and inside it or faster in 73.2 %. Replaced: "≈ … for you", "Your pace: …", the zones in words, "We're quite sure about this one" (the width of the range says it), and the certainty bar on lists. The Puzzle Picker keeps "12 min slower than your best" (Jan: it is a fact, not a judgement) and shows our range next to it, also where the best time is faster. Only the typical time of a size (no range) keeps "≈" |

### The texts

The speed decides the set; a headline and a message are picked at random every time the card opens (Jan 2026-12-14: "rotated
randomly based on a speed, not one static message"). The numbers and the zone names on the bar are fixed. A message has at
most 45 characters. At most two per set are about the crystal ball, always the full "crystal ball" / "věštecká koule"; the
rest are about the puzzle, the pieces or the cat, never about the player. "You're getting faster" is said only when the
player's own times show it: 42 % of the slow finishes with a trend belong to players who are currently getting slower. A pair
or team is addressed in the plural. A solve added later has its own set; another member gets no message. The final texts are
`recap_prediction.say.*` in the six translation files - the lists below are what Jan read, a few were shortened or replaced since.

**Wow** - headlines: Wow, superfast! / Páni, to byl fofr! · That was lightning! / To byl blesk! · Full speed ahead! / Plný plyn! · What a pace! / To bylo tempo!

- Sonic would be jealous. / Sonic by záviděl.
- Our crystal ball didn’t see that coming! / Tohle naše věštecká koule neviděla!
- Is the table still smoking? / Nekouří se ještě ze stolu?
- The pieces never saw you coming. / Dílky se ani nestačily rozkoukat.
- Blink and it’s done. / Jedno mrknutí a hotovo.
- What a solve! / Paráda!
- No speed limits on this table. / Na tomhle stole rychlost neomezujeme.
- The box lid is still in shock. / Víko krabice je pořád v šoku.
- Next time we bring a speed camera. / Příště dáme ke stolu radar.
- The pieces are asking for a break. / Dílky prosí o přestávku.
- Did the chair even get warm? / Stihla se vůbec zahřát židle?
- The puzzle wants a slow-motion replay. / Puzzle žádá zpomalený záběr.

**Great** - headlines: A great time! / Skvělý čas! · Faster than we predicted! / Rychleji, než jsme věštili! · That went fast! / To mělo spád! · You’re flying! / Letíš!

- The last piece arrived early. / Poslední dílek dorazil s předstihem.
- The crystal ball takes its hat off. / Věštecká koule smeká.
- The edge pieces had no time to hide. / Okrajové dílky se nestihly schovat.
- That coffee clearly worked. / Ta káva očividně zabrala.
- Smooth solving! / Šlo to jako po másle!
- Keep it up! / Jen tak dál!
- The next puzzle is getting nervous. / Další puzzle už je nervózní.
- The pieces are still out of breath. / Dílky ještě popadají dech.
- Even the corner pieces were impressed. / I rohové dílky koukaly.
- The box had no time to get comfy. / Krabice se ani nestihla usadit.
- The pieces felt a strong breeze. / Dílky hlásí průvan.

**Your pace** - headlines: Right on your pace / Přesně ve tvém tempu · Spot on! / Trefa! · Like clockwork! / Jako hodinky! · Exactly your rhythm / Přesně tvůj rytmus

- Trains would envy that timing. / Takovou přesnost by vlaky záviděly.
- Just as the crystal ball foretold. / Přesně podle věštecké koule.
- Swiss watchmakers would approve. / Švýcarští hodináři uznale kývají.
- We could set our clocks by you. / Podle tebe si seřídíme hodinky.
- The crystal ball looks very smug now. / Věštecká koule se teď dme pýchou.
- Nice, steady work! / Pěkná práce!
- Not one piece was late. / Ani jeden dílek nepřišel pozdě.
- A metronome is taking notes. / Metronom si dělá poznámky.
- Cruise control, puzzle edition. / Tempomat, verze puzzle.
- The stopwatch nods politely. / Stopky uctivě pokyvují.
- We could boil eggs by your timing. / Podle tebe by šla vařit vajíčka.

**Personal best** - headlines: A new personal best! / Nový osobní rekord! · Faster than ever before! / Rychleji než kdy dřív! · Personal best broken! / Osobní rekord padl!

- We predict, you break records! / My věštíme, ty lámeš rekordy!
- Past you wants a rematch. / Tvoje minulé já chce odvetu.
- This puzzle didn’t stand a chance. / Tohle puzzle nemělo šanci.
- Your old best can retire now. / Starý rekord může do důchodu.
- The crystal ball wants your autograph. / Věštecká koule prosí o autogram.
- Lovely progress! / Krásný pokrok!
- Your old best demands a recount. / Starý rekord žádá přepočítání.
- Practice 1, puzzle 0. / Trénink 1, puzzle 0.
- This puzzle wants an easier opponent. / Tohle puzzle chce lehčího soupeře.
- Time for a bigger trophy shelf. / Bude to chtít větší poličku na poháry.
- Your old best never saw it coming. / Starý rekord nic netušil.

**Within your range** - headlines: Nicely within your range / Pěkně ve tvém rozmezí · A solid solve! / Poctivé skládání! · Another one done! / Další je hotové! · All as expected / Všechno podle plánu

- Box empty, mission complete. / Krabice prázdná, mise splněna.
- The crystal ball nods happily. / Věštecká koule spokojeně kývá.
- And now… back into the box? / A teď… zpátky do krabice?
- Good job! / Dobrá práce!
- The cat wants its table back. / Kočka chce svůj stůl zpátky.
- The pieces had a lovely time. / Dílky si to náramně užily.
- The edge was the easy part, right? / Kraje byly ta lehčí část, viď?
- The table is free again. For now. / Stůl je zase volný. Zatím.
- Tea break well deserved. / Teď si čaj vychutnej.
- The next box is already looking at you. / Další krabice už po tobě kouká.
- The puzzle gives you five stars. / Puzzle ti dává pět hvězdiček.

**Took its time** - headlines: This one took its time / Tohle puzzle si řeklo o víc času · This one put up a fight! / Tohle puzzle se nedalo! · This one had its own plans / Puzzle mělo vlastní plány · You made it! / A je hotovo!

- That one piece was hiding on purpose. / Ten jeden dílek se schovával schválně.
- The crystal ball missed a plot twist. / Takový zvrat věštecká koule nečekala.
- Was the cat sitting on the pieces? / Neseděla na dílcích kočka?
- Blame the sky. It’s always the sky. / Může za to obloha. Jako vždycky.
- The last piece always feels great. / Poslední dílek potěší pokaždé.
- Well done for finishing it! / Skvělé, že je hotové!
- And that box looked so innocent. / A to ta krabice vypadala tak nevinně.
- This puzzle just wanted company. / Tohle puzzle prostě chtělo společnost.
- Did all the pieces look the same? / Vypadaly všechny dílky stejně?
- More puzzle for the same price. / Víc zábavy za stejnou cenu.
- Half the pieces were undercover. / Půlka dílků byla v utajení.
- The pieces held a secret meeting. / Dílky měly tajnou poradu.

**Rough, our guess was short** - headlines: We guessed a bit short / Tipli jsme trochu málo · Our guess was off / Náš tip nevyšel · We’re still learning / Ještě se učíme

- So, who hid the last piece? / Tak kdo schoval poslední dílek?
- The crystal ball is still learning you two. / Věštecká koule vás dva teprve poznává.
- One more together? For science! / Dáte další? Pro vědu!
- More hands, more fun. / Víc rukou, víc legrace.
- Great teamwork! / Skvělá spolupráce!
- Two heads, one table. / Dvě hlavy, jeden stůl.
- No fights over the edge pieces? / Obešlo se to bez boje o kraje?
- The last piece has two witnesses. / Poslední dílek má dva svědky.
- Who was on sky duty? / Kdo měl na starost oblohu?
- High five! / Plácněte si!
- Whose elbow was on that piece? / Čí loket ležel na tom dílku?
- The snacks helped too, right? / Svačina taky pomohla, že?

## Production data

Read-only, 2026-12-13 about 11:25 UTC, results added in the last 30 days. Ranges as shown to players (rounded by `PredictionWindow`).

- 23,363 live solo predictions over all players; the brief's numbers reproduce. **Only 12,504 of them (54 %) could be seen as a card** (members with predictions on), so a slow headline appears about **3,360 times a month**, not 6,200: 2,763 "Just past your window" and 597 "A tougher one this time". Another 972 member cards were solves added later (no verdict).
- Where the 12,504 landed: below the 80 % range 10.5 %, then 13.6 %, inside the 50 % range 49.0 %, then 15.3 %, above the 80 % range 11.5 %.
- The split hardly matters. Share slower than the 50 % range: first tries 27.4 %, repeats 25.9 %, under 30 first tries 27.4 %, 30 and more 26.7 %, up to 300 pieces 25.9 %, 500 pieces 27.2 %, 1000 pieces 25.9 %.
- 82 % of members saw at least one slow card in 30 days, 48 % at least two in a row. Judged by the 80 % range, two in a row would happen to 16 %.
- Pairs and teams (3,595 stored group predictions, mostly reconstructed): 9.5 / 13.2 / 49.5 / 16.0 / 11.8 %. About 20 % are rough; a rough one misses by 15.7 % in the middle case, a firm one by 8.2 %. Only 184 shown rows so far, so no claims on them yet.
- Landing slow shows no link with adding another result within 7 days (93 to 95 % in every zone). So there is no evidence that slow cards reduce logging; this is correlation only.

### Is there always something good to say?

Of the 3,360 slow cards, first match from the top, facts as of the moment of the solve:

| True at that moment | Cards | Share |
|---|---|---|
| Fastest ever on this puzzle | 571 | 17.0 % |
| Faster than the last or the first time on it | 370 | 11.0 % |
| Personal best at the piece count | 14 | 0.4 % |
| Faster than their usual at the size | 712 | 21.2 % |
| Faster than their usual a year ago | 334 | 9.9 % |
| Faster than half or more of other first tries | 356 | 10.6 % |
| One of the first 5 to finish the puzzle | 232 | 6.9 % |
| Puzzle harder than average by 5 % or more | 293 | 8.7 % |
| Milestone, first of a brand or size | 49 | 1.5 % |
| Streak, n-th puzzle this month | 404 | 12.0 % |
| Nothing | 25 | 0.7 % |

Own history covers 60 %, a real achievement 70 %, at least a fact 99 %. So 978 slow cards a month (29 %) have only a fact about the puzzle or the month. Players under 30 first tries (229 cards): 49, 53 and 96 %.
**571 of 1,197 repeats told "past your window" were the player's fastest time ever on that puzzle** (427 between the ranges, 144 above the 80 % range).

## Zones and the stored numbers

- Zone lines = the stored 80 % low, 50 % low, 50 % high and 80 % high ends, through the same rounding as today. Nothing is recomputed, frozen rows stay frozen.
- The 80 % ends cannot be stretched to 85 or 90 % honestly: the windows are empirical, not symmetric quantiles, and σ is not stored. Extrapolated, "85 %" holds 83.1 % and "90 %" holds 87.8 % (85.9 to 89.6 % by size and experience). It would move 5 in 100 cards out of "slow"; judging by the stored 80 % range moves 15 in 100.
- 12,887 of 448,606 stored predictions (2.9 %; models v1 and v2) have no 80 % range: they keep today's three-part card.
- Two ends can round to the same value: then that zone and its odds sentence are left out. Up to 300 pieces this is 27 % of cards on the fast side and 21 % on the slow side; at 500 and 1000 pieces under 2 %.
- "About 1 in 10" holds by size: the fastest zone is 13.4 % up to 300 pieces, 9.4 % at 500, 8.9 % at 1000 (416 cards); the slowest 13.5, 11.0 and 8.4 %.
- Over an hour the bar labels are short (1:40, 1:51, 2:05, 2:10 h); four long ones do not fit a phone.
- Firm pair/team estimates get the same card without any odds ("1 in 10", "3 in 4"). Rough ones get no zones. A solve added later says "Back then we would have predicted 57–64 min." with its own texts (Jan 2026-12-14: "Your window back then" was unclear).
- The site and both apps are light only, so there is no dark version.

## Research, what applies to us

Marked [A] read in full, [B] abstract or summary, [C] second-hand.

1. **A forecast is not a target.** Runna says "We'd expect you to finish somewhere in this range" ([A](https://support.runna.com/en/articles/6251445-how-is-my-target-race-time-predicted)). Goals act as reference points and a miss hurts more than a beat pleases ([B](https://faculty.chicagobooth.edu/george.wu/research/goals.html)); marathon runners bunch just under round times ([B](https://econpapers.repec.org/RePEc:inm:ormnsc:v:63:y:2017:i:6:p:1657-1672)) and satisfaction jumps at the goal ([B](https://researchonline.stthomas.edu/esploro/outputs/journalArticle/Goals-as-Reference-Points-in-Marathon/991015131897003691)).
2. **Name positions, not quality.** Apple's Training Load runs from "well below" to "well above" ([A](https://www.apple.com/newsroom/2024/06/watchos-11-brings-powerful-health-and-fitness-insights/)). Garmin's "Unproductive" became a complaint thread ([A](https://forums.garmin.com/apps-software/mobile-apps-web/f/garmin-connect-mobile-ios/217411/too-much-negativity-from-the-training-status)), and Garmin itself says the status "can be demotivating" when training changes ([A](https://www.garmin.com/en-US/blog/fitness/pause-your-training-status/)).
3. **Be asymmetric in volume, not in truth.** Strava gives medals for a best, second and third, and nothing for the rest ([A](https://support.strava.com/en-us/articles/15402042-what-s-a-segment)); a low week reads "This isn't a bad thing" ([A](https://support.strava.com/en-us/articles/15401794-relative-effort)).
4. **Praise must be specific.** In 5,692 comments on Strava's AI summaries, always-positive text was called "meaningless", and "just shy" read as salt in the wound ([A](https://arxiv.org/pdf/2604.23830)). Inflated praise backfires for children with low self-esteem ([A](https://research-portal.uu.nl/ws/files/5605755/728.full.pdf)). Informational praise supports motivation, controlling praise lowers it ([A](https://depts.washington.edu/techdocs/papers/deciExtrinsicRewardsAndIntrinsicMotivation99.pdf)).
5. **About the solve, not the person.** More than a third of feedback interventions lowered performance, mostly when attention moved to the self ([B](https://mrbartonmaths.com/resourcesnew/8.%20Research/Marking%20and%20Feedback/The%20effects%20of%20feedback%20interventions.pdf)).
6. **Numbers keep trust.** A numeric range costs little trust, a vague caveat costs more ([B](https://www.cam.ac.uk/research/news/uncertainty-about-facts-can-be-reported-without-damaging-public-trust-in-news-study)). 36 % misread a picture of an 80 % interval while 94 % understood the sentence ([A](https://www.frontiersin.org/articles/10.3389/fcomp.2020.590232/full)): the sentence must carry the meaning, not the bar.
7. **Explain difficulty before the solve.** Duolingo labels hard exercises up front ([A](https://blog.duolingo.com/duolingo-difficult-exercises/)).
8. **Keep it optional, and keep others out of the moment.** Measuring can reduce enjoyment ([A](https://marketing.wharton.upenn.edu/wp-content/uploads/2016/10/Etkin-Jordan-11-12-15-Hidden-Cost.pdf)); comparing with others lowered play, positive feedback raised long-term play ([B](https://research.vu.nl/ws/files/1237378/Burgers%20Eden%20van%20Engelenburg%20Buningh%20(2015).pdf)). So the player's own history comes before other players' times.

Weak spots: no study tests "celebrate fast, normalise slow" directly, and evidence on lowering expectations on purpose is mixed ([C](https://link.springer.com/article/10.1007/s11747-024-01078-x)).

## As built

- **Zones**: `PredictionZones::of(window, range80)`; a time on a line belongs to the calmer side. Ends that meet after rounding leave a zone out; without an 80 % range (models v1, v2) there are three: Great, our prediction, the open one.
- **Bar**: `PredictionZoneBarFactory` gives every zone a fixed share of the width (17/17/46/12/8), so the names and the range in the box fit at 320 px in any language; `insights/estimate/_range_bar.html.twig` + `_range-bar.scss` draw it. The time keeps its place inside its zone (3-97 %, clear of the box's round ends) and slides against the flag's own width, so the flag never leaves the card. The short range is `PredictionWindowFormatter::compact()` ("53–58 min", "1:50–2:02 h"), in Twig `estimate|estimate_range`.
- **Bar with large letters** (`native-chrome.md` "Large letters"): the parts stand under each other - the player's time, "Our prediction", the range in its box, the bar without words (the prediction's place white with the green edge, the player's time a mark) and under it a short list, each with its zone's colour ("Wow, under 40 min", "Great", "up to 49 min"). The list is in the page always and hidden otherwise; a screen reader hears the bar's one `aria-label`. Where the bar is wide enough to keep its words (an iPad, a computer), the box, the zones and the flag grow with them (`--px`, `--letters` in `_range-bar.scss`); until 2027-01-01 the box kept 50 px and "Likely for you" lay on the range.
- **Texts**: `RecapTextSet` (which set, how many), `RecapTextPicker` (draws on every open). The recap is never kept by the apps' page cache (`NativeSnapshotPolicy`), so the texts do not change under the player's eyes.
- **Good news**: `GetRecapGoodNewsFacts` (two statements: the player's own results, everybody else's as two counts) and `RecapGoodNewsPicker` (the order: personal best, faster than last time, than the first time, best at the size, faster than usual, getting faster, faster than most first tries, among the first 5, a milestone; only in slow zones also: a harder puzzle, the count of the month, one more finished). "First try of others" leaves out players who opted out of rankings.
  A best counts the player's unboxed times too (a best that an unboxed time beats is no best); "usual" is of boxed ones, and
  "faster than last / first time" is said only when that solve was boxed - "Why?" on the same card knows no unboxed time. An unboxed solve is compared with an unboxed last one and the line says
  "your previous unboxed time"; faster than both the last and the first time says both (Jan 2026-12-16). A puzzle is called harder only when people's times say so, never from its picture alone.
- **A time waiting for verification** gets the Great texts instead of the Wow ones: calmer ones, no speed camera.
- **One time style per card** (`PredictionWindowFormatter::inMinutes()`): the range in the box and the limits
  under the bar are all in minutes or all in hours.
- **Small puzzles**: where the fast lines meet, everything under the range is Great; where the slow ones meet, everything
  over it is still inside the wider range (decision 12).
- **Calmer card (Jan 2026-12-16: "too many text and the centered icon is not that nice")**: the recap card lost its "Our
  prediction, attempt 21" line, the zone's round icon and the green star box. Now: the headline, **one** line (made
  afterwards, else a long break, else a good fact nothing else on the result page tells, else the kind message), the bar, a
  short basis ("From your 20 earlier times here", `recap_prediction.basis_short.*`) with "Why?" holding the whole sentence, the
  next try as a plain row. Pairs and teams the same. Where it stands on the page: `docs/features/result-page.md`.
- **Who sees what** did not change: the whole card for the player and an admin; another member the time, our prediction and the bar without names and limits.
- **Puzzle page**: `insights/estimate/_zones.html.twig`, its box says "Likely for you" ("Our prediction" under a best time that leads; `box_label`), also for a firm pair/team estimate; a rough one has no zones, only the wider range in a dashed box ("Our rough guess"). Lists show the range alone, or the player's own best where decision 13 applies (the Picker always the range), the sheet adds "The wider range we expect".
- **The exact rates** are on the methodology page only (`puzzle_intelligence.methodology.prediction_zones`).
- Solved on the way: the recap's title ("Puzzle done!") and the red differences in its history block.

## Found on the way (both fixed 2026-12-14)

- The recap's title is always "Great time, keep it up!", also above a slow card. Proposed: "Puzzle done!" / "Puzzle hotové!".
- The history block under the card (`templates/added_time_recap/_history.html.twig`) prints slower differences in red (`text-danger`), against the "never red" rule.
