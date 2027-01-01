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

**Measured once** (a computer, 1000 kbit/s after a good line of 2300, a queue of 0.2 s that drops what does not fit): the first
step came after 10 s, by the lost packets. Until then the big picture all but stood still. The service sends what was lost
again and again, so the line stayed full for 25-30 s after the first step: two more steps came, and the hosts' voices lost half
to three quarters of their packets until then. The page's own pictures of the finish and the time-lapse had no gap.
**To solve before a page of a round asks for `keep`**: get the line free at once, so that the voices come through.

**Read signs only from pictures that are wanted.** One that was just let go stands still as well, and each step down would
cause the next one (`SignReader` in `call_measurement_peers.js`).
