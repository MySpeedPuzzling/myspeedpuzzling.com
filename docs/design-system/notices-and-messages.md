# Notices and messages: what the site tells you

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rules: "The One Notice Rule", "The Message Rule". Why: [decisions](decisions/messages-and-states.md#what-the-site-tells-you).

## Notices on a page

At most one above the content, right under the title; floating messages do not count. The most important first, the next one when
it is done: what doesn't work, what waits for you, tips and offers. The answer to what you just did goes before them for that one
view; "Confirm your e-mail" gives way to a page's own trouble. On Home: one notice, and in its season one card under it (the
month's or Puzzled, never both).

- One look, `_notice.html.twig`: the white card, dark words, only the icon on its round plate has a colour. In a card or a form it
  is `ground` without a shadow. Its button is white; only where it is the screen's one step ("Try again") it is coral (a second
  way beside it: The One Button Rule). On a computer they stand on the right, in a narrow column under the words, below 360 px
  they start under the icon. The icon stays with the first lines, however tall the card gets.
- In a window what does not work or was refused stands first, right under the head: above the buttons a tall window would hide it.
  A hint about one field or choice stays at that field.
- A page only its team can open yet (a draft, a preview) says so in this notice, `waiting` with the crossed-out eye. It stands
  above the trail, not under the title: everything under it is what visitors will see. Publish is its
  coral button, the way on or back the underlined link.
- One that is a part of the page with a name of its own (Marketplace and partners on an event's page) gives its title a level
  (`heading`) and has more words, never a colour or a frame of its own.
- Only a tip or an offer can be closed (×). The others go away when it is done. One exception (`close`): what the page said about
  the last step where one goes on working in the same place without a reload ("Scan many boxes").
- How a page stands right now ("Only the people you chose see this page.") is no notice but a quiet line under its name, with at
  most one underlined way to change it: `_status_line.html.twig`.

## Messages after you did something

- *At the place*, when the thing is on the screen: a line beside or under it ("Saved", what is wrong with a field).
- *Floating*, when it left the screen or can be undone: short, `ink` ground, white words, a green tick or a light coral triangle,
  bottom centre. One at a time, one action at most (`on-dark`). It stays 6 s, 10 s with an action or more
  than 60 characters, and waits while touched. A menu, window or sheet opened after it lies over it: it waits underneath with
  its time standing still and stays 4 s more at least. One that comes while a window is open lies over the window, but always 8 px
  above its buttons, with the keyboard open too. An answer that closes the window closes it first and says it then.
  `_toast_stream.html.twig`, or `say()` in a script; never a second one built by a page.
  - **How it goes:** always with the × at its end (white at 70 %, 44 × 44, 48 in the Android app; Tab reaches it after the action) and
    with a swipe. Without an action also with a tap anywhere on it. With an action a tap beside it does nothing: it may have
    missed Undo.
  - **On a phone** the words come first: where they would get less than about 150 px beside the action, the × stays in their line
    and the action goes under them (`is-stacked`, measured by `toast_controller.js`).
  - Closed with the keys, the focus goes back to where it was.
  - The pages of online events, the Results desk and the participants sheet stay without it until March 2027 (`is-as-before`).
- *A notice on the page*, when it must be read: money, the account, a page that is not there, anything over 120 characters.

### When Turbo loads the page twice

Turbo throws an answer away and loads the page once more when its sheets or scripts (`data-turbo-track="reload"`) are not those of the
page on the screen: from a page that is only light to one that can be dark, to a page with a sheet of its own, after a release. The first
answer had used up the message, so nobody saw it. Now:

- Every request of Turbo for a whole page, a form too, says in eight digits what the page on the screen has (`X-Tracked-Parts`,
  `assets/tracked_parts.js`; Turbo's own signature, no copy of its rule).
- When the finished page used up a message and has other parts (`Value\TrackedParts`), `PageLoadedAgainSubscriber` puts the messages back
  into the session, before it is written, and answers with an almost empty page that Turbo loads again (`no-store`). The full load has
  no such header, so it is the last one.
- All one-time messages of the session go this way, in their kind and order: the notices, Undo, "added to your comparison", a new
  token, new voucher codes. `NotingFlashBag` notes what lay there before the page took the first one; `TakenMessages` forgets it after
  every request (worker mode). They go back into the same session only, so nobody else sees them.
- Without a message, with an unclear header, for a frame, a stream, a refused form (422) or a redirect nothing changes at all.
- Left out: a page fetched early (Turbo's prefetch is switched off for the site; it would use up a message as before) and the apps' refresh
  behind the scenes (`native_page_refresh.js`), which is no visit of Turbo's.

Tests: `PageLoadedAgainSubscriberTest`, `TrackedPartsScriptTest` (fails when a new Turbo compares in another way).

Nothing floats on a page used live during a round (compete, stage, studio, control room, screens, watch):
`FlashMessageTwigExtension::OLD_LOOK_ROUTES`. Trouble floats only as "Couldn't save, try again". Never rely on the colour: the
icon and the words say it.
