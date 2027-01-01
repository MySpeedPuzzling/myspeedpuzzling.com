# The puzzlers' call: pictures of others while puzzling

**State: the rules exist and the server knows who may be shown, no page of a round shows it yet.** The rules run on our measuring page only (`/admin/call`,
`docs/features/feature_flags.md`), step "Our own rules on a thin line". Later parts add the pages.

## Who is shown (the server decides)

**The setting** `online_round.calls_while_puzzling`: `nobody` (every older round), `second_screen`, `everywhere`
(`OnlineCallsWhilePuzzling`; feature_flags.md "ONLINE_CALLS_WHILE_PUZZLING"). `everywhere` is not built: refused by form and
server (`offered()`), and a round that holds it is read as `second_screen` (`asShown()`). Only with the camera, live video and "Participants
see each other", else it falls back to nobody. From the round's start until a Reset it only goes down
(`OnlineCallsWhilePuzzlingLocked`), because people are asked before the start. The phones read it as
`round.settings.callsWhilePuzzling` and `callsSinceMs`, both only when it is on, so other rounds keep their settings hash.

**The answer** is a mark in `consent.given`: `{"puzzlers": true|false, "since": callsSinceMs}`, read by `OnlineCallsAnswers`
into the people directory. Read every 3 s, so they have an index of their own
(`online_entry_event_consent`, only the `consent.given` rows): without it every event of every entry is read.
- No answer = no. A yes counts only if it is newer than every no on the phone's clock and did not reach the server before one.
- `calls_while_puzzling_since` is the moment it was turned on without a break since. A Reset keeps the answers; off and on
  again asks everybody anew (another `since`); second screen to everywhere asks nobody, the same people are shown.
- A pair or team has one answer. Somebody of it withdrew their media consent or is banned: the camera is not shown, and nobody
  is told who (`callsShown: false`, never a reason).
- Taking it back is signalled at once (`online.people`) and never refused for a full entry. A yes sends nothing: the pages
  learn it at their next read, else 150 answers would make 150 pages read 150 times.

**The page reads the mark and fails closed** (`people.js` `isShownWhilePuzzling()`; no page shows anybody by it yet): an answer too
old to trust, a page that was away, a lost live stream = nobody, the own pair or team neither.

**The people answer** marks with `whilePuzzling` whose camera a page may show while people puzzle: the own pair or team, and who
said yes **and** is on the strip by its own rules (this round only, no block either way, not solving another round). Never whose
camera stays off (solved in advance, a round without the box picture).

**Without a yes only the hosts see somebody while they puzzle** - the page promises exactly that. So in a round with the
setting they are missing from the strip (also of those who have finished), the Lounge's wall, the hosts' preview of it, the
Broadcast's Live scene and its count of cameras, even if they agreed to the Broadcast. Before the start and after their Done they
are seen as in every round.

### The question on the page (`calls_consent.js`)

- **Asked once, in Get ready** ("May other puzzlers see your camera while you puzzle?", the row `calls`; in the lobby where there is no
  "I'm ready" step). It holds "I'm ready" back no more than the other rows. Both answers look the same and are equally wide, nothing is
  chosen in advance, and "I understand - continue" of the welcome card is never a yes.
- **Nobody has to show themselves to see the others**: one quiet line under the two answers says so ("Either way you see
  everybody who said yes, on a second device."). Not in a round without the box picture, where nobody is seen.
- **Afterwards one line with one button** (`_calls_line.html.twig`): in Get ready without the row, in the lobby, while puzzling and on
  a second screen. It stands under Finished, so nothing above Finished moves. Not after Done: then they are seen as in every round.
- **Less is one tap** ("Show it only to the hosts"), **more opens the question** with its full words, also in the middle of a
  round: "Hosts and other puzzlers see your camera, also while you puzzle. They see whoever is next to you too. Hosts can show
  it big to everybody." The page itself never asks there.
- **Said only once the server has it**: the answer is sent at once, not through the outbox. Offline: "That did not save"
  beside what was tapped, and the old answer stays.
- **The server's word counts** (`callsAnswered`, `callsShown`): a second device, or the phone of the other one of a pair, may have
  answered. Who joins a pair or team after its yes reads the same line and can take it back.
- A yes that changes nothing (somebody of the pair or team withdrew): the button goes, and nobody is told why.
- At a broadcast event a no also says that the Broadcast does not show the camera then.

## Which pictures (`assets/online/call_plan.js`)

Pure: people and voices in, a plan out. The page draws and subscribes to it.

- **Big**, the first that fits: a shared screen, whom the hosts show to everybody, whom I keep big, who talks (in silence:
  who talked last), the first host. Nobody of them: no big picture. The first two can be tapped away until the hosts show
  somebody anew.
- **A talking host without a camera moves nothing**: the name says who talks, a picture is worth more than initials.
- **The old picture stays until the first picture of the new one is there** - except a puzzler whom the hosts no longer
  show: gone at once.
- **Small**: the other hosts and the guest, then puzzlers. Puzzlers keep their places (a camera gone for less than 10 s
  too), somebody new takes a free one only. Nobody is there twice.
- **Around the start** (`still`) nobody changes place.

## Who talks

`voice_activity.js` tells since when each voice is heard (`stretches()`, gaps up to 0.8 s are gaps between words). Big after
**1 s** of talking, so a cough or a short "yes" changes nothing; stays while talking and at least **5 s**; two at once: the
one who is big stays.

## Steps down

The big picture is asked for with `keep` (venue.md §2.1 "Layers"): the video service no longer lowers it, so the page has to.
A look every 5 s; **two bad looks in a row are one step**.

| Signs (`SIGNS`) | Steps, in this order |
|---|---|
| **Line**: over 5 % of a picture's packets lost, a picture frozen over 2 s, the big one under 12 pictures a second and under half of what the same camera gave before, our own sending is poor | the big one in the small size, 2 small, none small, pause |
| **Device**: late pictures around the finish, a missed time-lapse picture, our camera lowered because of the processor, over 10 % of the pictures dropped | 2 small, none small, the big one in the small size, pause |
| **Danger**: the page hangs over 0.5 s, battery under 15 % without a charger | pause |

A thin line gives back the large size first because it is most of what comes in. After **60 s** without a sign the last step
comes back - each step once: after its second fall it stays for the rest of the round ("Show again" ends the pause only). Time in which nothing
could be judged (page hidden, joining) is neither good nor bad. The limits are first guesses.

**The big picture's rate** counts pictures that arrived, not what changes in them, so somebody who sits still is no thin line. A
camera that sends few itself (little light) is known from its own last minute, small or big. Not covered: a line that is
thin from the first second, there is nothing to compare with yet; lost packets and freezes have to tell it.

**The voices come before every picture.** Every second the page looks at the voices' lost packets (at the pictures' when nobody
talks). Three seconds in a row over 20 %: ALL pictures are let go at once. After 5 clean seconds (5 % at most) the big one and two
others come back small; if it happens again, one step less. The large picture comes back once, after 10 minutes without a fault
(`LARGE_AGAIN_AFTER_HEAVY_MS`), never while somebody in view is finishing; if the voices break after that, it stays small to the
end of the round. Nobody talks while the pictures are gone: they come back after the 5 seconds, no voice can break. A slow thin line with few losses keeps the order of the table.
For it the SDK is asked to close the picture (`setSubscribed(false, { atOnce: true })`): one that is only unsubscribed comes for
another 10-15 s. **In the measured runs this did not work**: the word "at once" was gone when the picture was let go. Asking for the same
person's voice right after took it back (read in the code and shown by a scenario, not seen in the run). Repaired since (the word is kept per picture, not per person) and pinned by a scenario, but not
measured again on a thin line; the SDK's own closing took under 0.1 s.

**A round starts with the big picture small**; `keep` is asked for after 10 clean seconds. So there is a usual rate to compare
with. It does not prove that the line carries the large size: a line that carries only the small ones breaks once when the
large one is asked for.

**Measured** (a computer, one run each, 2300 kbit/s needed, then only 1000, a queue of 0.2 s that drops what does not fit):

| | The voice was broken for |
|---|---|
| As on our pages today: the service steps down, nobody lets a picture go | the whole rest of the run (95 s), 30-80 % lost |
| The steps of the table alone | about 30 s |
| Every picture let go, then five small ones back | 15 s, and 4 s more when the five came back; clean with three |

The runs differ in more than the rule (the second one had a much busier computer and did not close pictures), so read the
seconds as a direction. That three come back at the first time, not five, was changed after the run: only tests prove it.

The time-lapse missed nothing. Between two pictures of the finish there were at most 102 ms, 370 ms and 334 ms in the three
runs (over 300 ms: never, once, three times); the cause of the longer ones is not known. What a round's page hears today
(`connectionQualityChanged`) never said "poor"; the SDK's `mediaScoreUpdate` of each participant told the loss, every 7 s. **The reading every second exists
only on the measuring page** (it has the browser's connections); a round's page needs a way of its own before this rule works there.

**Read signs only from pictures that are wanted.** One that was just let go stands still as well, and each step down would
cause the next one (`SignReader` in `call_measurement_peers.js`).
