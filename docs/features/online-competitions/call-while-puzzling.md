# The puzzlers' call: pictures of others while puzzling

**State: the rules exist, no page of a round uses them yet.** They run on our measuring page only (`/admin/call`,
`docs/features/feature_flags.md`), step "Our own rules on a thin line". Later parts add who may see whom, the consent and
the pages.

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
