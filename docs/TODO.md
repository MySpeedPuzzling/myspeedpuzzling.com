# TODO

Open follow-ups, one place to come back to. Tick an item when it ships, delete a section when it is empty.
Feature-sized plans keep their own checklist in `docs/features/<feature>/` - this file is for the loose ends
that would otherwise be forgotten. Newest section on top.

## Lists that say nothing when they do not load (`docs/design-system/loading.md` "A list that becomes another one", 2027-01-01)

- [ ] The same words still to come: `series_edition_preview`, `report_duplicate_form`, `same_box` (the rows of the choice before stay), `messaging` (older messages), `league_places` (the season)
- [ ] Somebody whose sign-in expired: an answer that led to the sign-in page offers "Sign in" instead of "Try again", which cannot help them - in every loading place together (`loading_place`, `frame_lost`, `askForPart()`)

## The card of a round on the lock screen (`docs/features/mobile-apps/lock-screen.md` "A round", 2026-12-31)

- [ ] On a real iPhone and a real Android phone, against APNs and FCM themselves, before `LIVE_CARD_PUSHES=1`: what the phone does with a start when
  Live Activities are off in its settings (does it still say the alert?), whether the card's token comes with the app closed, the second start at the
  beginning of the round, one round after another, the countdown at 0:00, the count every minute
- [ ] Before `LIVE_CARD_PUSHES=1`, which also brings back the card of one clock on several phones: a change of that clock told to the Android phones
  of everybody in it. `SendStopwatchCardsHandler` asks only for its owner's; an iPhone is found by the card (`lock-screen.md` "One clock on several phones")
- [ ] `own_round` in the apps opens the competition page without what the path configuration says for `compete_page` (no pull to refresh), like
  the personal link `compete_link`. A rule for it, or the app follows the redirect
- [ ] After 28 February 2027: `GetRoundCard::people()` loses its condition with `GetDueEventReminders::ONLINE_EVENTS_FROM`

## Puzzle chess (`docs/features/puzzle-chess.md`, 2026-12-31)

- [ ] A whole game on a real iPhone and a real Android phone, in the browser and in both apps: two hands at once, the locked phone, Back in the app's
  bar, a pull to refresh, large letters
- [ ] Before `everybody`, the whole screen on the iPhone: first a ✕ that asks the page as Back does (Swift, app 1.6.0), then only for apps from that
  version on. The server's list does not know the version: docs/features/puzzle-chess.md "The apps' whole screen"
- [ ] Before `everybody`, the whole screen on a real Android phone, with the three buttons and with gestures: the lower half and "Play" end above
  them, the arrow and Back stop the clocks first
- [ ] Without a signal the apps show their own "no connection" screen instead of the page: they run no service worker
- [ ] Before `everybody`, on the sandbox: the page without a signal on a real iPhone and Android phone (open, play, reload, play on)
- [ ] With the largest letters "Finished, all pieces are in" takes four lines: less room at the button's sides
- [ ] On an Android phone with gestures the empty strip under "Done" in "Time for each side" looks meant, not like a hole
- [ ] Saving, in both apps: "Save" on the whole screen leads to the page of the game, the sign-in and back, and no signal at the finish
- [ ] Before `everybody`, on a real iPhone and Android phone: the people under a name, with the keyboard up
- [x] Before `everybody`, a condition for the switch: whoever picks two other accounts is told before the game that they cannot save it (the server
  answers `not_theirs`): a line under the names, and "Play" still works (2027-01-02, docs/features/puzzle-chess.md "Who plays")
- [ ] On a computer "Keep this game?" covers a part of the winner's line: "Not now" in one row with the two buttons, or the window a little lower
- [ ] The page of a saved game: a quiet "Play again" with the same two names, and "In your solved puzzles" as a link to the result
- [ ] A way to it from the stopwatch, then `PUZZLE_CHESS=everybody`

## One person registers the whole team, the organiser's side (`docs/features/competitions-management/registration.md`, 2027-01-01)

- [ ] The question about a waiting team names its people with "and" before the last one, by the language ("with Mia Frost and Noa Birch")
- [ ] After 28 February 2027: on a phone, in the form without an account, the organiser's own questions lie 5 px over the line under the
  rounds (`templates/guest_registration/form.html.twig`). The card of a pair or team has its room already (`.gr-team`)
- [ ] Check-in: is "Show QR" still needed once somebody is here? In German at 320 px it breaks beside "Undo"
- [ ] Check-in with large letters: the round's name is cut in its field; in a round without the setting a name breaks beside "Undo"

## Reminders of rounds and events (`docs/features/event-reminders.md`, 2026-12-30)

- [ ] After 28 February 2027: online events are reminded of by themselves from 1 March (`GetDueEventReminders::ONLINE_EVENTS_FROM`).
  Take the constant and its condition out (`GetEventsOfPeopleNow` too), and look at the first online event with it.

## The number next to the name (`docs/features/list-of-times.md`, 2026-12-31)

- [ ] After 28 February 2027: an event's lists too (`times-list-event`: a round's results, the latest results, the participants) - the time right after
  the name, as in Records. Then the event's own columns from 560 and 1100 px in `_times.scss` go

## The hint for a start in the early hours (`templates/competition/_start_time_hint.html.twig`, 2026-12-31)

- [ ] On a phone it says "Starting at 12 AM … choose 12 PM" while the field above it may show "00:00". Look on a real iPhone and
  Android phone, set to 12 and to 24 hours, how the field shows the time, then let the hint say it the same way.

## The list under a field on a phone (`docs/design-system/forms.md` "On a phone the list goes down to the keyboard", 2026-12-30)

- [ ] In the dark the small arrow in the field of "Which puzzle is this?" (stopwatch) is almost invisible: look whether it is the shared
  picker's (`_tom-select.scss`), then in all of them
- [ ] Walk the add form with `LISTS_TO_KEYBOARD` on real phones: Safari, Chrome, both apps; Brand → Puzzle → save, the ×, "Done" and Back
  (31 December: walked on the simulator and the emulator; an iPhone's flick of 33 ms at a tap on Minutes with the list open is WebKit's own and stays)
- [ ] The brand field of the scanner's "Puzzle not found" sheet in a real Safari: the list above the keyboard, the page behind back in its place
- [ ] Left as it is: on a very short Android phone (450 px of page) Brand moves a second time in the app, by 27 px, and its × shows for half a second
- [ ] Then `LISTS_TO_KEYBOARD=everybody`, a few weeks later the switch goes
- [ ] After 28 February 2027: the paler letters of a list's marked row on the pages of online events, the Results desk and the participants
  sheet (`:is(.links-as-before, .desk-as-before) .ts-dropdown .active` in `_tom-select.scss`) go
- [ ] After 28 February 2027: rows for a finger (44 px, 48 px in the Android app) and the higher list (236 px, 256 px) on those pages too,
  one condition less in `_tom-select.scss`
- [ ] After 28 February: the pink ground of typed letters on online events' pages (`.links-as-before` in `_tom-select.scss`) and
  `staysAsItIs()` in `ListsToKeyboard` go

## Rows of found players (`docs/design-system/forms.md` "The list under a field", 2026-12-31)

- [ ] After 28 February 2027: the organisers' player search on the pages of online events and their series gets the shared row too:
  `data-player-search-autocomplete-town-value` goes (`edit_competition`, `edit_competition_series`, `competition_referees`,
  `event_wizard/extras`), with it the grey row `person` of `assets/waiting_rows.js` and `text` of `PlayerSearchAutocompleteController` for the list
- [ ] After 28 February 2027: the search for a person in the participants sheet and in the tables of a round (`RoundTableManager`) too

## "Offer a puzzle" from the list beside "Add..." (`docs/features/data-import/unlisted-puzzles.md` "Added by hand", 2026-12-30)

- [ ] "Scan barcode" beside the search: who offers a puzzle often holds its box.
- [ ] A puzzle that is offered already shows only "Remove from Sell/Swap List" there: a link to change the offer.

## A solve on a private puzzle (`docs/features/data-import/unlisted-puzzles.md` "A solve by hand", January 2027)

- [ ] Tell the player who was promised it by e-mail once it is live.
- [ ] The time of a stopwatch on a private puzzle: today its save form refuses "Only me" in Speed and Relax. Solution: a stopwatch can also be finished with an unlisted puzzle (`Stopwatch::finish()` takes only a puzzle of the database), its time goes through `AddUnlistedSolve`, its pages show that puzzle to its owner only, and a match or the puzzle's removal keeps the stopwatch right. Then the notice and `AddFormWhoSeesState::$forCollectionOnly` go.
- [ ] Moderators' import cards: a solve typed by hand and matched later has the source `spreadsheet_import`, so `results_imported` counts it and the "typed" pace (`GetSuspiciousTimeQueue::importPaces()`) leaves it out.

## Data export: what is still missing (`docs/features/data-import/unlisted-puzzles.md`, 2026-12-30)

- [ ] The data export holds neither the puzzles outside the puzzle database (with their own picture) nor the photos of a copy (only
  their number). Both are the player's own data and belong into it.

## Links to a place on the same page (`docs/features/mobile-apps/native-chrome.md` "Links to a place on the same page", 2026-12-30)

- [ ] In the apps these still load the page again (nothing typed is lost): event page ("I'm going", the next round), brands and artists by
  letter, player statistics, the two guides, the moderators' lists. The list with reasons is in `SamePageLinksInTheAppsTest`
- [ ] The same on the organisers' pages of an online event (control room, stage, attendance), after the events of February 2027:
  "Write to everybody" loads a page with a live picture again

## The database refuses at the very end (`docs/features/marketplace/02-messaging.md` "A first message that cannot be sent", 2026-12-29)

- [ ] Forms that catch only `HandlerFailedException` still end on the 500 page when the database refuses at the flush or the commit: that
  error comes after the handler and is not wrapped (`doctrine_transaction`). The first message catches both; one answer for all forms is open.

## Remember my filters (`docs/design-system/filters.md`, 2026-12-29)

- [ ] Both apps: the switch on, the app closed and opened again, the list has its filters from the first picture on
- [ ] A puzzle's times with a filter on: "9 of 40 times", as on one's own lists, instead of "9 times"
- [ ] The partner finder has its own look of filters: move it to the shared parts (`FilterPartsGuardTest`)

## Two puzzles with one barcode (`docs/design-system/puzzles-and-results.md` "Two puzzles to compare", 2026-12-30)

- [ ] "Is it the same picture?" cannot be answered while one of them has no picture: "Is it the same puzzle?" there

## A search that finds nothing, above the keyboard (`docs/design-system/nothing-here.md`, 2026-12-29)

- [ ] iPhone app, a list of one's own with the keyboard up: the player's head and tabs are gone, but the search still leaves their room free, about
  a head's height. With it "Clear the search" and one or two rows more would be in sight. The head comes back when the keyboard goes and would
  then lie over the field (`search_to_top.js`)

## Web base image (`docs/ci-pipeline.md` "Base image", 2026-12-29)

- [ ] Hardening: Dependabot alerts of this repository are off, and no gate looks for known holes in PHP and JavaScript packages
- [ ] Hardening: the web containers run as root with Docker's default capabilities - a user of their own, `cap_drop`
- [ ] Hardening: npm, git and other build tools are in the production image (most findings with a fix are in npm's packages)
- [ ] Hardening: a Content Security Policy (none on the home page)
- [ ] `sentry-cli` in the image (pinned 4.8.0) prints a warning about its v3 syntax at every call, so in every cron run wrapped in
  `sentry-cli monitors run`: take over the v4 syntax in the crontabs (https://cli.sentry.dev/migrating-from-v3/ is what it points to)

## Online rounds without the box picture (`docs/features/online-competitions/venue-parts.md` §7 "A round without the box picture", 2026-12-29)

- [ ] Broadcast of a round without the box picture: say in the studio that the stream shows the puzzle
- [ ] Somebody who still solves an Unboxed round later ("Also after the round") can see finished tables in the lounge, and the
  photos of its results
- [ ] Get ready says "Other puzzlers see it before the start and once they have finished" - in such a round only once it is over
- [ ] A guest of such a round on the Stage is heard, but not named on "Watch the stage" (the phones and the hosts' preview name
  them in a small pill, `stage_heard.js`)
- [ ] Once such a round is over, the camera of a guest already on the Stage waits for their own tap
- [ ] While such a round runs, two texts about the finish photo are not exact: "Others see it too" after adding a photo to the
  result (`added_public`), and "Only me" on it in the album's picker (`gallery.item.only_you`) - others see it once the round is over

## Home feed: the cover of a result with several photos (`docs/features/home-feed/phase-2-feed.md`, 2026-12-29)

- [ ] A finish with more than one photo shows photos 2-5 in the feed and never its cover (`GetHomeFeedRows`, column `photos`: the
  cover comes only when there is no `result_photo` row, but those rows hold photos 2-5). To see it: a result with a cover and one
  more photo, both shown to others, then Home → Photos - only the second one is there

## Online rounds with a camera only for the photos (`docs/features/online-competitions/venue-parts.md` §3 "As built: hosts are heard in every round", 2026-12-31)

- [ ] After 31 January 2027: an own camera and microphone in the Lounge, and coming on the stage, in a round with Live video off - only
  once the round is over for that person. Today its Lounge is a chat and its people only hear and see the hosts.
- [ ] "Watch live" on the event page still asks `hasHall()` (`GetEditionRounds.online_video`), though the Stage of such a round can be
  watched.

## Get ready of an online round (`docs/features/online-competitions/venue-parts.md` §2 "As built: four short things", 2026-12-29)

- [ ] Letters at 200 % on a phone: in German "Ausblenden" of the live results leaves the screen on the right
- [ ] Letters at 200 % on a phone: the words of Get ready stand in a very narrow column beside the tick - under it they would have
  the card's whole width
- [ ] The hosts see who said "I hear it" and who said "I hear nothing" (today the answer stays on the device)
- [ ] On a computer the dashed frame of Get ready stands around the whole camera column, not around the picture in it
- [ ] A phone held sideways while puzzling: the own camera's picture stands in the middle of the whole page's height (`.compete-camera` stretches beside the panels under Finished), so most of what is on the screen is black - keep it as high as the screen (seen in the walk of #2104)

## A player suggests a change of a box (`docs/features/multi-box/README.md` "part 8", 2026-12-29)

- [ ] Every approved merge reads all waiting suggestions and, for each box that has one, the box and its places (about three
  statements a box, `PuzzleBoxChangeRequests::afterMerge()`). Fine for dozens; from about 300 boxes with a waiting suggestion on
  (an estimate, not measured) look first for the boxes and suggestions that hold one of the merged puzzles.

## Suggestions and duplicate reports together (`docs/features/puzzle-approvals.md` "Several proposals at once", 2026-12-29)

- [ ] The internal API files a second report of puzzles whose report waits already (`SubmitPuzzleMergeRequest::$evenIfReported`,
  its contract as it was) - answer with the waiting request instead once every caller is known to be fine with that
- [x] The bell says "Your suggested changes were rejected" in red above the ready reason "Thank you - another suggestion for this
  went in.": hard on somebody who did nothing wrong. With that reason the calm grey look: "Another suggestion was used this time.
  Thank you!"

## Lending a whole box (`docs/features/multi-box/README.md` "part 9", 2026-12-29)

- [ ] Both apps: the window of lending with "The whole box" picked and the keyboard open, a refused form keeps the pick; "Return all"
  in the list behind the three dots, with a note the phone's own box asks first

## Offering a whole box, before anybody can (`docs/features/multi-box/README.md` "Offering a whole box", 2026-12-29)

- [ ] The membership is asked where the window sends `OfferBox`, like in `AddPuzzleToSellSwapListController`
- [ ] `PuzzleIsReserved` has its words (`RefusedOfferWords`), the window that offers a box has to show them
- [ ] A box of more than six puzzles names none on its card: found by a puzzle's name or by "On my wishlist", nothing says why. It
  should say that one puzzle ("With Lanterns on the River"); the query does not know which one it was
- [ ] The puzzle page and the wishlist do not say that an offer of the puzzle is a whole box
- [ ] Accepted: when an offer is gone, a request knows only its first puzzle. Another puzzle of the box that is still secret does not hide
  the box's name from the other side any more. The same kind as the rating of a finished sale and the text in the bell
- [ ] Accepted: the same in a chat whose offer was sold or taken off. The box's name stays, only its first puzzle can still hide it
- [ ] The buyer of a box gets no "Add to collection" in the chat (it adds one puzzle); a window for all of them would need to
  know the puzzles of the sale

## The box to tick on an event's Sell/Swap offers (`docs/features/marketplace/12-listing-requests.md`, 2026-12-29)

- [ ] A player without a membership who came by an event's link (`?event_collection=`) can lose the box to tick on the one row an action
  answers with: the answer does not know the page's address

## "What did you solve?" on a puzzle in bags (`docs/features/bag-question.md`, 2027-01-01)

- [ ] Large letters (200 %) at 320 px: "30000 Teile" breaks inside the number in the row of the picked puzzle, where the words stand
      under the picture. It concerns every puzzle in the form, not only one in bags.
- [ ] "Nächster Beutel" nearly touches the right edge of its button at 320 px and 200 %.
- [ ] The dots of the board on the result page become ovals at 200 %.
- [ ] Remove the switch `BAG_QUESTION` once everybody has had it for a few weeks.
- [ ] Results saved on a whole puzzle that were one bag: their players can move them in Edit time; nobody has told them yet.

## Boxes in the puzzle search (`docs/features/multi-box/README.md` "part 6", 2026-12-28)

- [ ] The name of a box and a brand typed together ("lantern nights ravensburger") find neither the box nor its puzzles: words
  spread over name and brand are looked for in the puzzle's own fields only. The brand filter beside the box's name works.

## Back after a form that leads on, in the apps (`docs/features/mobile-apps/native-chrome.md`, 2026-12-28)

- [ ] Copying an event: Back on the new event shows the copy form again, and sending it once more makes a second copy
  (`DuplicateCompetitionController`; the form could take its own place in the way back, `data-turbo-action="replace"`). The event wizard's `?draft=` does not fit it: the copy opens its rounds, not this form
- [ ] After 28 February 2027: "An online evening" shows an empty form on the way back too, and saving it makes a second evening - the
  event wizard's `?draft=` (`creation-wizard.md` "Back after the first step") fits it, its form carries a `draftId` already
- [ ] The whole site: who signed in on the way to a page and goes Back comes to `/login`, which sends a signed-in person on to their profile
  instead of the page before it
- [ ] The code of a shared stopwatch, opened again by who has joined (`joined_already.html.twig`): once both phones have shown that Back
  leaves after "Join", see whether the second scan may lead straight to the stopwatch again (`docs/features/stopwatch.md`)

## Result window (`docs/features/puzzle-result-detail.md`, 2026-12-28)

- [ ] After 28 February 2027: an unfinished result's PPM in a round's results gets two decimals like everywhere else -
  `decimals: 1` goes from `round_results/_official_row.html.twig` and `round_results/_player_times.html.twig`, then the
  parameter from `_unfinished_result_ppm.html.twig`
- [ ] After 28 February 2027: a narrow list of an online event's round shows the PPM of an unfinished result too, also of somebody who
  kept going - `is-not-narrow` goes from the same two templates and its rule from `assets/styles/_times.scss`
- [ ] After 28 February 2027: "Add a solve" has the plus on the pages of online events (`event_parts/_taking_part.html.twig`) and beside a
  round's puzzle (`round_results/_puzzle_card.html.twig`, with its golden file) too; then the list in `AddASolveWordTest` is empty.
- [ ] After 28 February 2027: "You" goes under one's own name in the standings of an online event too - `you_goes_under` goes from
  `standing.html.twig`, `standing/table_fragment.html.twig` and the two tables, which ask `calm` alone then
- [ ] After 28 February 2027: the standings of an online event name the rounds not published yet on a phone too - `names_waiting`
  goes from `standing/_public_table.html.twig` with `isOnline` of `PublicStandingHead` and `PublicStandingTableView`

## A slow server in the apps (`docs/features/mobile-apps/native-chrome.md` "The reason on the error screen", 2027-01-02)

- [ ] Walk `NoEndlessLoadingTests.testAPageFromALinkOurServerIsSlowWith` on the simulator, and the same once by hand on Android

## Large letters (`docs/features/mobile-apps/native-chrome.md` "Large letters: one place that knows them", 2026-12-28)

- [ ] The stopwatch (`assets/stopwatch_text_zoom.js`) and the app menu (`native_menu_controller.js`) still measure the
  letters themselves: they should read `data-letters` / `--letters` of `<html>`
- [ ] On the iPad (not on the iPhone) a line height with a unit stays while its words grow (`--line-letters`). Done for the lists of times, the
  forecast, the month card on Home, the notifications, the names under "Popular" on `/puzzle`, the medal in the profile's standing, the
  places on the comparison and the answers in forms; the page crumbs, the heads of the fields on a result's page, the day in the history and the sign on a picked
  photo need nothing. Left after 28 February 2027:
  the lists of events (`times-list-event`) and the medal of a public standing (`_event-rounds.scss`, `--medal`)
- [ ] After 28 February 2027: `body:not(.links-as-before)` in the mixin `large-letters` goes, the pages of online events get the same
- [ ] After 28 February 2027: `:where(body:not(.desk-as-before) *)` in `_own-icons.scss` goes: on the Results desk and the participants sheet an
  icon's place is never narrower than its drawing either. The pages of online events get it with the line above
- [ ] After 28 February 2027: the same in the header's own two rules in `assets/styles/app.scss` (the mixin `narrow-phone-header` and
  `@media (max-width: 18.75rem)`), in the number of messages and the bell and in `.navbar-tool-icon-box` below them: until then the header
  of an online event's page is wider than a phone with large letters (an organiser at 320 px from 165 %, up to 390 px at 200 %)
- [ ] The website's page enlarged to 250 % and more in a phone's browser (156 of 390 px and fewer): the header's five buttons have no room in
  one row, not even small ones. It takes another order of the header, not a rule; up to 200 % it fits (`@media (max-width: 299.98px)` in `app.scss`)
- [ ] After 28 February 2027: that rule on the pages of online events too, and `.messages-number-exact` goes (`_own-icons.scss`,
  `messaging/_unread_badge.html.twig`): until then they show the number of messages from 100 on as it is, not "99+"
- [ ] Very long words break without a hyphen with large letters (`hyphens: auto` with the right `lang`, if it is cheap). First the names of rounds
  on "Choose your rounds": "Mannschaftswettbewer / b" at 390 px from 130 % on. Then a puzzle's name on the comparison's cards
  and in its wide table at 200 %: "Schmetterli / ngswiese", "Weihnachts / marktzaube / r" at 390 px. In every language, not only in German
- [ ] "Choose your rounds" in the apps: the tick (`.rr-tick`) stays 22 px while the letters double. It could grow a little with them, as in a
  browser; the whole row stays the place to tap
- [ ] After 28 February 2027: with `--roomy` on the months of every event the month head, the round's words and the bar with "Save" get
  their lines at online events too (`_registration-rounds.scss`), and `data-leave-narrow` goes (`_registration_actions.html.twig`)
- [ ] After 28 February 2027: `online-event-rounds` goes (`_times.scss`, `_event-rounds.scss`, `page_body_class` of five pages): the rows of a round
  and of a standing stand on two storeys with large letters at online events too, and "You" goes under one's own name there
- [ ] A round at 320 px and normal letters: a long word in somebody's name still breaks ("Christophe / r"). The two gaps keep their column
  that wide, though there is room to the left of the time: they could go under both columns there. Tried on 31 December 2026: a column that
  asks for its longest word (`minmax(min-content, 1fr)`) moved rows where nothing was broken, and most of the broken words stayed
- [ ] A public standing with one round, or one finished round, says the missing pieces twice under each other: in the line of rounds ("R1 … • 150 pieces
  missing (4.)") and on a line of its own. Once is enough, in the line of rounds
- [ ] A public standing by stages: "Qualified for …" starts a few pixels further right than "Stage 1: …"
- [ ] After 28 February 2027: `body:not(.links-as-before)` in the mixin `footer-large-letters` (`_footer.scss`) goes: until then the footer
  of an online event's page is wider than a tablet's window with large letters. The same for `footer-by-its-words` beside it, for the phone's
  strip in `app.scss` (`min-width: 18.76rem`) and for the face in the bar (`.desk-word--me` in `_desk-bar.scss`), there also without
  `.desk-as-before`: until then a page of an online event is too wide where only the words are enlarged
- [ ] The footer where only the words are enlarged to twice their size: the logo before "MySpeedPuzzling" shrinks to a dot at 320 px and is gone
  at 1024 and 1440 px (a whole one of 24 px or more, or none); the signs of Instagram and GitHub nearly touch and start left of the text
- [ ] The newsletter's field shows only "Your e-m" there: with large letters its button could stand under it, both as wide as the column
- [ ] The phone's strip there in German is three lines high (390 px): while the page scrolls it could go and only the logo's row stay. Not worth
  much work, the strip goes once the bar at the bottom is there for everybody
- [ ] After 28 February 2027: `body:not(.links-as-before)` around `.btn-xs` in `assets/styles/app.scss` goes: small buttons grow with the
  reader's letters on the pages of online events too
- [ ] After 28 February 2027: `:not(.links-as-before, .desk-as-before)` and `:where(:not(.competitor-list-search *))` in `_search-field.scss` go:
  the search grows with the reader's letters on those pages too. In the participants sheet's list on a phone the glass then stands in the middle of the words again
- [ ] The signs in the filter pills (Filters, Pieces, Brand…) stay small beside large words, as the one in "Message" did
- [ ] Community at 320 px in German at 200 % letters: the grey ground under "Woche, Monat, Nov…" ends before its words, the last one stands
  outside it
- [ ] Somebody else's collection on a wide computer window at 200 % letters: "Ask to borrow" still leaves the puzzle's name little room, the
  page stops growing before the window does (`puzzle-row-without-room` in `_puzzle-row.scss`)
- [ ] After 28 February 2027: `body:not(.links-as-before)` in the mixin `with-the-keyboard` goes, the two pills are away while somebody types
  on the pages of online events too
- [ ] With "reduced motion" on the phone the two pills (Compare, "Your event is live") still slide away and back: there they should only fade
  or be gone at once
- [ ] At 200 % letters on 320 px a merge request's page scrolls sideways: the first line of "Always verify"
      (`templates/admin/_moderation_traps.html.twig`) does not wrap.
- [ ] At 200 % letters the arrow of a long word ("Achievements", German "Bibliothek") stands past the end of its line in the player's
      card (`players/_card_shortcuts.html.twig`, `card-button-line` in `assets/styles/players/_card.scss`): 320 px German, 390 px
      English. No word is cut.
- [ ] The marketplace in German at 200 % letters: the button "Schätzungen für: Du" above the offers breaks its words, at 320 px "Du" stands as
      "D" over "u", at 412 px its first word is broken too. It takes the whole width of the line, and a line ends only between words
      (`templates/insights/line_up/_estimates_for_control.html.twig`).
- [ ] An offer at 320 px and 200 % letters: a short name and the price almost touch ("Puzzle 8", "35 £"). At least 12 px between them, else
      the name goes to a second line (`.offer-top` in `assets/styles/_offer-card.scss`).
- [ ] Letters twice as large on a phone: a window's buttons over the whole width, one under the other, as with normal letters. Every
      window with a form's end in its foot (`form/_end.html.twig`).
- [ ] "Choose your rounds" at 200 % letters: the card with "Save" takes about a quarter of the screen. While nothing is changed yet, the sentence
      alone without the pale button gives more room, but nothing may jump under the finger at the first tick
- [ ] An iPad standing up at 200 %: in a player's results PPM touches the day by 5 px
- [ ] A puzzle's times on a small iPad at 200 %: with two gaps of ten hours or more a pill touches the crown, the room kept for the two signs (`.times-under::before`) does not grow
- [ ] Records in French on an iPad standing up (1024 px) at 130 %: the date and the gap before it overlap by 4 px
- [ ] The rows of results with large letters, on an iPad standing up and lying down alike (`result-phone-rows`): PPM belongs right under the time, today an
      empty line is between them; and the dot before the day has no space at 200 % in the apps ("Ravensburger•16. Sept.")
- [ ] An iPad standing up at 200 %: in a player's results an applause of three digits ("120") touches the bubble beside it (`_result-social.scss`)
- [ ] The iPad app standing up: a filter sheet in the middle of the screen ends above the glass bar with square corners, the strip under it is
      the dimmed page (`filter-sheet-from-the-bottom`, `.bottom-edge`). Round them or let the sheet go on behind the bar: a question of looks
- [ ] A hidden result and a solve of the calendar at 320 px with normal letters: a long word of the puzzle's name breaks beside the time
      (`.result-rows-small`). With large letters the time stands under the name
- [ ] A browser's own large letters (24 px) at 390 px: the applause of a long number touches the date in Recent activity

## The bell: news first, one line for the times (`docs/features/notifications.md` "Two lists", 2026-12-28)
- [ ] Walk in the iPhone app (Android done 2026-12-29): tap the line, then Back - the list stands at the same height, the dot is
      gone, nothing jumps; also with a long list, where the line stands far down.
- [ ] Later step, not decided: those times only in Home. Needs first how often the line and its page are opened.

## Add form - Back finds what was typed (`.claude/rules/features/add-form.md` "Back keeps what was typed", 2026-12-27)

- [ ] The edit form ("Edit result", "Edit hidden result") does not have it: its templates carry no `data-form-set-aside`. Before
  they do, check that what was saved on another page meanwhile is not covered by the older values.
- [ ] Remove the kill switch `ADD_FORM_KEEPS_TYPED` once it has been live a few weeks without trouble.

## The computer's top bar (`docs/design-system/top-bar.md`, 2026-12-27)
- [ ] A guest's language button gets its two letters ("DE") back where a word that moved into More has left room for them, as on a tablet at 820 px
- [ ] After 28 February 2027: also from 576 to 991 px on the pages of online events, the Results desk and the participants sheet (`tablet_bar_is_on()` and `has-tablet-bar` go)
- [ ] Then only letters too large for the shortest bar still get the header of before (`html.desk-off`). Give them another answer and delete it: `.topbar`, `#navbarCollapse`, `desk-off`, the old half of `base.html.twig`, mode `dropdown` of `_account_menu_items.html.twig`

## The website's bar on a phone (`docs/design-system/phone-bar.md`, 2026-12-28)
- [ ] `PHONE_BAR_WEB` to `everybody`, a few weeks later the switch and the old header below 576 px go
- [ ] After 28 February 2027: also on the pages of online events, the Results desk and the participants sheet
- [ ] The website's page enlarged to 250 % and more in the browser: the bar keeps its full height, half of it empty. Its height, the page's room
  above it (`--page-bar`, `--page-end`, `_critical.html.twig`) and the marks would have to shrink together, every place still 44 px high on the glass

## Me after iOS ended the pages (`docs/features/mobile-apps/native-chrome.md` "Me always opens the menu", 2026-12-28)

- [ ] iPhone: a page is open in Me, the app goes to the background, iOS ends its pages, and the player taps Me right after coming
  back. Then Me shows that page, or its menu with that page's Back arrow, instead of the menu. Seen on the simulator in 3 of 10
  tries (iOS 26.1, `MeTabWalkTests`, the two "EndedInTheBackground" tests). Me works again after the next tap. Older than 1.4.0.
  To look at: Hotwire loads the ended page again at the same moment as `MeTab.willOpen` takes it away, and a page that starts
  again has not said yet that nothing is unsaved.

## A long press right after another (`docs/features/mobile-apps/native-chrome.md` "Link menu", 2026-12-28)

- [ ] iPhone: a long press on a puzzle's row opens the menu; after it is closed, the next long press does nothing, the one after it
  works again. On the simulator (iOS 26.1) every time, whichever part of the row is pressed and also after a pause. So
  `LinkMenuWalkTests` fails at its second press. Older than 1.4.0. First try it by hand on a real iPhone: it may be only the
  simulator's own finger.

## The apps' menu under the page (`docs/features/mobile-apps/side-menu.md`, 2026-12-28)

- [ ] Players' reports have no number: neither in the moderators' list (`_admin_menu_items.html.twig` "Reports") nor in "Waiting for a moderator" (`AdminQueueCounts::waitingFor()`). An admin can read that nothing waits while a report does.

## The page "Appearance" (`docs/features/dark-mode.md` "The page", 2026-12-28)
- [ ] After 28 February 2027: on the pages of online events a switch that is off gets its lighter ground in dark too: `$form-switch-bg-old` and its rule in `components/_forms.scss` go
- [ ] Offline page: round "Try again" like the site's buttons, together with the next `CACHE_VERSION` bump that is needed anyway

On both phones with an app 1.4.0:
- [ ] The word before the arrow in the apps' menu after a change and Back (the menu stays loaded behind the page)
- [ ] The message on the first dark page: not in a tab nobody looks at, and above the tab bar
- [ ] "Change" in the message, tapped while a sheet had been open

## Safari 15 (`.claude/rules/frontend.md` "Scripts run in Safari 15", 2026-12-27)
- [ ] A few windows of the organiser pages open with `showModal()`, which Safari before 15.4 does not have (participants sheet, `round_common.js`, `league_puzzle_plan_controller.js`): the window does not open there

## A lock beside every name (`docs/features/list-of-times.md`, 2026-12-26)
- [ ] After 28 February 2027: the rounds of online events still show guests and free players a lock beside every name (`lock_tier` in `round_results/_player_times.html.twig`); take it out as everywhere else

## Notification settings, topics first (`docs/features/notifications.md` "Settings", 2026-12-31)
- [ ] After 28 February 2027: `PushNotificationSettingsController` no longer saves the three forms of the page before (`FORMER_BELL_FORM`, `FORMER_EMAIL_FORM`, the plain `categories[]`), nobody has that page open any more
- [ ] The Android channel "Events und Ergebnisse" (`android/app/src/main/res/values-de/strings.xml`) says "Veranstaltungen" like the website, with app version 1.5.0
- [ ] A walk in both apps: the state row allowed, not asked and forbidden, a topic and Back, the phone's switches after the first permission
- [ ] After 28 February 2027: decide whether an online round's result that goes to the profiles by itself is told on the partners' phones too: the condition with `SolvingTimeSource::OnlineRound` in `NotifyWhenPuzzleSolved` (push-notifications.md "A result added with you")

## Ends of forms made by hand (`docs/design-system/forms.md` "The end of a form", 2026-12-30)
- [ ] After 28 February 2027: the pages of `OTHER_PAGES` in `tests/HandMadeFormEndGuardTest.php` (registration, personal links, online events, leagues, seating) get `form/_end` or `.two-answers`, and leave that list
- [ ] After 28 February 2027: `as_before` of the photo fields goes (`photo_stash/_photo_drop_area.html.twig`, `_drop_message`, `_drop_button`,
  the logo and the round puzzle of an online event). With it "or drop them here" on a tablet in an event's photo upload (`event_photos/_upload.html.twig`):
  that page does not know whether its event is online
- [ ] After 28 February 2027: an event's registration settings (`manage_competition_registration.html.twig`, open for online events too) write four switches as lines with Bootstrap's form theme; they take the shared fields, and the page leaves `FormFieldMarkupTest::testNoFormTakesTheOldThemeInTheApps`
- [ ] The page where an app asks for access (`oauth2/consent.html.twig`) has the device's typeface: it is a document of its own and never loads Rubik (`base.html.twig` does)
- [ ] After 28 February 2027: no Cancel on the apps' pages of online events, the Results desk, the participants sheet, leagues and an event's own registration questions either: `staysAsBefore()` in `CancelOnPages` goes
- [ ] A walk in both apps: a few forms without Cancel (edit a collection, lend, add a round), Back with something typed, "Later" on "Finish your profile"

## A refused form shows its topmost mistake (`docs/design-system/forms.md`, 2026-12-30)
- [ ] A refused field keeps its red edge and the sentence under it while it is being filled in again, until the form is sent once more. The cards
  with an icon in the wizards lose the red as soon as one is chosen: decide it once for every field, in the shared field
- [ ] After 28 February 2027: also on the pages of online events, the Results desk and the participants sheet: `PAGES_AS_BEFORE` in `assets/refused_form.js` goes, with its scenario in `tests/first-mistake-harness.mjs`

## Fields at most 640 px wide (`docs/design-system/forms.md`, 2026-12-30)
- [ ] After 28 February 2027: also on the pages of online events, the Results desk and the participants sheet: `body:not(.links-as-before)` and the two sheets in `assets/styles/_field-width.scss` go

## Back on the web (`.claude/rules/frontend.md` "Turbo Configuration", 2026-12-24)
- [ ] After 28 February 2027: a form that leads to a place on a page opens it there on the pages of online events too: `isAsBefore` in `assets/anchor_after_form.js` and the cases `toOnline`, `fromOnline` in `AnchorAfterFormScriptTest` go
- [ ] After 28 February 2027: Back to and from the pages of online events is still a full page load that starts at the top (`links-as-before`). `loadsInFull`, `address`, `loading` and the `turbo:before-render` listener in `assets/back_in_place.js` go, and `testBackFromAndToAPageOfAnOnlineEventLoadsThePageInFull` in `BackOnTheWebTest`
- [ ] Step 2: keep a copy of the lists for Back like the apps do (`NativeSnapshotPolicy`, `native_page_cache.js`), so nothing waits for the server. Open: the unread counts of the web's header stand outside the `<main>` that is refreshed; copies have to go on signing out, on another account and after a saved form (that code runs in the apps only); no copy after a form or older than 10 minutes
- [ ] Home's feed on the web waits for step 2, on purpose: loaded again it is another page than the one that was left - what came meanwhile stands on top (the open page keeps it behind "N new"), the line "since your last visit" has moved, a session can have become one card. To land at the old card the server would have to give the feed as of the old moment, so a copy like in the apps is the way
- [ ] Two lists still come back with their first rows only: the puzzles of an event collection and the questions about a puzzle (frame in frame, `event_collection/_cards.html.twig`, `puzzle_qa/_list_rows.html.twig`)

## Filters, fine-tuning (`docs/design-system/filters.md`, 2026-12-24)
- [ ] On a computer the box of a filter stays where it opened, although its pill has moved to the front of the row
- [ ] The wishlist: how many puzzles are on the marketplace and ship to me, a number "(62)" beside the filter, is gone - look whether the pills or the sheet should have it

## Design rollout, device walks (`docs/design-system/progress.md`, 2026-12-24)
- [ ] A hasty flick on a sheet in the Android app (`docs/features/mobile-apps/polish.md`, 2026-12-28), on a page at its very top, on a real phone (the
      emulator is done): some flicks without any rest on the handle of a player's card and a result close it, no half circle under the bar. Closed by its
      handle, beside, by Back: a pull on the page refreshes again
- [ ] The small header of a player's pages (`docs/features/player-header.md`, 2026-12-27) on a real iPhone and Android phone, in the browser and in the apps:
      scroll Results and Library slowly and fast, the row stays without a jump or a line above it; phone on its side: it scrolls away; Android app: open a
      whole page from the list, Back - the same place, the bar and the row in the same grey
- [ ] A player's card in the Android app: its upper edge was torn and, drawn without the graphics card, the whole card missing on the emulator, before and
      after the one dim of 2026-12-27. On a real Android phone: tap a name in a puzzle's list, the card stands there whole, with round corners
- [ ] The same header with VoiceOver and TalkBack: name, code, "Member" (also with large letters, where it is not seen), the list behind the dots, the tabs
- [ ] The profile with the small header (2026-12-27) on both phones: from tab to tab nothing in the header moves; Share opens the phone's own sheet; the tier,
      place and karma are easy to hit (48 px on Android)
- [ ] Home's chips row on a real iPhone, best one with a 120 Hz screen (measured in the simulator only): scroll slowly, fling down and back to the top, pull to refresh - the row stands still, no line above it, and the page does not move sideways
- [ ] A real photo upload in both apps, on the add form and on the edit form: the bar on the photo's tile and under the box photo moves, the result is saved with its photo
- [ ] The message after a form that leads back (`docs/features/mobile-apps/native-chrome.md` "A message after a form", 2026-12-28), seen on the simulator and the emulator only: one look on a real iPhone, also on a slow network - change the password, the notice stands there once; does it blink?
- [ ] A lost save in both apps, on the add form with a photo picked (turn on airplane mode, tap Save): the message stands right above Save with everything still filled in, and back online the save goes through once
- [ ] A lost search in both apps (`assets/live_lost_request.js`): turn on airplane mode while a puzzle search waits - one message, never together with the apps' "no connection" page; back online, typing on brings the rows
- [ ] The question about phone notifications in both apps, freshly installed (after a saved time, after a sent message): "Allow notifications" brings the phone's own permission question, "Not now" closes the window and it does not come again; once with the phone's larger text
- [ ] Quiet buttons nobody has seen in a browser yet: Cancel on the sign-in confirmation of the apps, "Maybe later" in the gift voucher window (before Christmas)
- [ ] Filters kept on Back in both apps: an event's participants, the puzzle database, a collection and a profile's results, a filter on, open a row, Back
- [ ] The open tab on Back in both apps (`kept_tab_controller.js`): "Borrowed" of the lent and borrowed list, open a link, Back - the same tab at once, without a blink, also after a puzzle was returned meanwhile
- [x] A filter tapped in both apps on My data, Records, Level and "What should I solve next?", then Back (2026-12-24, iPhone simulator and Android emulator): two filters, one Back leaves the list, the tab's first screen is there and not white
- [x] The same with a piece count of Records and the filter of a player's achievements (2026-12-25, Android emulator): two choices, one Back leaves the page
- [ ] Brand and artist picker on a profile's results (no test presses them in a browser): choose one, take it away with its ×, Back
- [ ] "Position your photo" in both apps (Settings, Edit profile): drag with a finger (neither the window nor the page moves along), pinch, turn the phone while the window is open (the chosen part of the photo stays), once with the phone's larger text - Save photo stays in view
- [ ] Android Back with a window over a window (the time question over the edit form): it closes only the upper one, the form keeps what was typed
- [ ] The windows' step 2, both apps: words typed in another form window than Edit profile's are lost without a question when a name or a link in it leads
  away, and when it is closed. Then every form window asks before typed words go, and never after a save
- [ ] The spreadsheet import on a phone in both apps: lines between the rows and grey examples on "What will be added", the rows that wait and the undo page
- [ ] Scanning several boxes, a new puzzle: the row after its photo was taken (picture, turn, take again) on a small phone
- [ ] The QR code window on a real iPhone and Android, of a puzzle and of a profile: Save, Share, the code read by another phone's camera - also with the phone on its side (the code is smaller there)
- [ ] "Remove" in both apps (`docs/features/undo.md`): a puzzle with a comment leaves a collection - the phone's own box asks with the name first and what goes under it, all of it readable with the phone's larger text; a wish leaves the wishlist - the short tap in the hand on Undo, the card back in its place without a blink; a loan with a note is returned and an offer removed - every sentence of the question readable in the phone's box
- [ ] The QR code window and an entry of "Previously owned" (My data) with the phone's larger text: the buttons stay in view
- [ ] "Scan the barcode" under a puzzle search that found nothing, in both apps as a member: the app's own scanner opens, the code goes into the search field
- [ ] Fields above the keyboard (`docs/features/mobile-apps/keyboard.md`, 2026-12-25): a real iPhone, iOS 27, and the Android app: "My fields", a
      person of the participants sheet, editing a result
- [ ] `popular_strip_controller.js` `scrollByView()`: `scrollBy()` without animation (reduced motion) may move the strip twice in WebKit, as
      `keyboard.md` "Fields above the keyboard" says; its buttons are for a mouse only, so measure it in Safari on a Mac first, then `scrollTo()`

## A very long list on Back in the apps (`docs/design-system/long-lists.md` "The place in a list", 2027-01-01)

Measured in Chrome slowed six times, an invented list of 700 rows: the list comes back after about 8 s, in the Android app, where the rows out of
sight are not drawn, after about 2.5 s. What is left to win:

- [ ] Three scripts write a measure on `<html>` while they connect (`header_height_controller.js`, `slim_header_controller.js`,
      `native_keyboard_fields_controller.js`), and the next one reads a size: each time the styles of the whole page are worked out. Written
      once, and only when the value is another one: about 3 s less. Not a few lines: the last two take their measures away in `disconnect()`
- [ ] One listener for a list instead of a `row-link` and a photo viewer in every row: with the rows out of sight not drawn, connecting the
      rows' scripts is most of the 3 s that stay
- Measured and left: without any `:has()` rule in the sheet the list comes back only about half a second sooner

## A player's Results page (`docs/features/player-results-page.md`, 2026-12-26)

- [ ] After an import of old results the own profile's five are the latest saved, Results (and what others see) starts with the newest solved: two orders on purpose, look at it once with a player who imported a spreadsheet
- [ ] Both apps: Results, a filter on, open a row, Back - same rows, same place, same filter; the row of tabs from Profile and between the tabs
- [x] Phones, own list at 360 px: "Bestzeit … · #32 von 34 · Top 94,2 %" (German) and the best time of a relaxed solve take three lines, two would do: PPM should take room only from the first line of labels, applause and the ⋯ only from the last (`_result-row.scss`)
- [x] Links to a player's Results open in the browser, not in the apps (`NativeAppLinks::ROUTES`): the six addresses need a line in the Android manifest, so an app release (app 1.5.0)
- [ ] `RecentActivity::$showLimit` with "Show more" of its rows has no page any more: take it out
- [ ] From February 2027: take out the order that Back reads from the list's key (`PlayerSolvedPuzzles::openAsItWasLeft()`, `KeptRowsTest`), it is for pages opened before Results were fastest first again
- [ ] The line under the latest results of the profile ends by itself (search and filters after 10 January 2027, the average time after 15 January): then take out `results_have_just_moved()`, `average_time_has_just_moved()` and their words

## Coloured frames (`CardFrameGuardTest`, 2026-12-24)
- [ ] The import's message over the screen (`data_import/_answer_said_message`): decided with the notices

## Labels, the pages of an online event (`docs/design-system/labels.md`, 2026-12-24)
- [ ] `mng-pill` is no leftover: the Results desk, the control room, online round settings, the venue and the hosts' pages keep it until
  they get the shared look, in March at the earliest. Then `.mng-pill` in `_organizer.scss` / `_results-desk.scss` and the `tone` of
  `organizer/_header.html.twig` go

## The organisers' own parts (`templates/organizer/`, 2026-12-25)
- [ ] Notice, empty place, tabs and progress of the organisers stay until March. Then their templates call the shared parts inside,
  so the pages that include them do not change. Until then nothing new is built on them: a new page takes the shared part
- [ ] After 28 February: the pages of online events, the Results desk and the participants sheet get the dim of all others: `assets/native_window_dim.js`,
  `dim-as-before` in `_native-app.scss` (a second window makes those pages darker until then) / `_window.scss` / `native_window_strips.js` and its test go.
  With it `PAGES_AS_BEFORE`, which `assets/give_focus.js` asks too: no ring after a tap on those pages either
- [ ] After 28 February: in Safari on the iPhone the strip behind the browser's bar goes on in the window's colour on those pages too: in `base.html.twig`
  `has_bottom_edge` becomes `not is_android()`, `online_stage/_leave_dialog.html.twig` and `assets/window_html.js` the same, and the cases in `BottomEdgeTest` go
- [ ] After 28 February: a page of an online event that held Back and leaves waits for the iPhone too, else its swipe back can stay dead on the next page:
  `isPageAsBefore()` in `native_leave_guard_controller.js` goes (stage, control room, the panels of the compete page)
- [ ] After 28 February: Back closes what is open on the pages of online events too: `not links_as_before` at `native-leave-guard` in `base.html.twig`
  and `together()` in `native_leave_guard_controller.js` go, the panels' own guards with them (`options_panel.js`, `result_panel.js`).
  With it the apps' Back also asks before typed words are lost on the organiser's forms there, as on every other organiser page since
  31 December 2026: a round's online settings with its cards, the displays' list and a display's settings (`organizer_leave_guard.js`)
- [ ] After 28 February: the Results desk and the participants sheet turn dark with the site: `OnlineEventPages::STAYS_LIGHT` goes, both bundled path
  configurations are written anew; first the light colours typed in `_results-desk.scss` and the sheet move and both pages get a look in the dark
- [ ] After 28 February: the round's name on the displays (`round_badge` in `assets/displays/render.js`, its presets and the editor) is still words
  on the round's colour: a dot and the name, as on the site. Then `RoundBadgeColor::text()`, `textColor` of the round read models and the
  line in `RoundColourGuardTest` go
- [ ] After 28 February: a round's name on the pages of online events and the Results desk gets the dot of every other page: the first branch
  of `event_manage/_round_name.html.twig`, the second answer of `roundLabel()` in `advance_qualified_controller.js`, `.mng-round-name` and its
  lines in `RoundColourGuardTest` go, `online_rounds/_timing_round.html.twig` includes the partial, `editorRoundHtml()` in
  `results_desk_controller.js` looks for `.ev-round-name`. The participants sheet's `.sheet-round-swatch` is that dot already
- [ ] After 28 February: the editor of a display (`edit_competition_display`, `add_competition_display` in the same list) gets its dark colours:
  about 25 light ones are typed in `display_editor.scss`. The stage in it is the display itself and never changes with the look
- [ ] After 28 February: the organisers' empty place (`organizer/_empty.html.twig`, a white card with an icon) gets the look of `_nothing_here.html.twig`:
  no card. Pages of online events use it too
- [ ] Results overview and Results desk (table, folds, filter pills, part titles): after 28 February, together with the pages of
  online events, which share parts with them
- [ ] After 28 February: the pages of online events, the displays, the projector stopwatch and results entry get the one link colour. Then `links_as_before` in
  `base.html.twig`, `links-as-before` on two `<body>`s and in `_links.scss`, and its test in `LinkColourGuardTest` go; once nobody else asks
  them, `OnlineEventPages`, its Twig function and its test too
- [ ] After 28 February: the line of a scrolled window stands .5rem below its title on those pages, the Results desk and the participants
  sheet too: the rule with `--window-title-room: 0px` in `_window.scss` goes
- [ ] After 28 February: the footer's language button and the header's messages have our own signs on those pages too: `links_as_before` in
  `_footer.html.twig` and `messaging/_unread_badge.html.twig` goes, with `in_stream` and its two rules in `_own-icons.scss`
- [ ] After 28 February: check-in gets `checkin` in `event_manage/more`, `event_manage/overview` and `events/_manage_items`, a team in
  `standing/_public_table` and `_stages_table` (the embeds print them) gets `team`, the participants in
  `official_results/_round_tool_links` and `seating/round_seating` get `participants`; the places leave `OwnIconMeaningsTest`
- [ ] After 28 February: the page a competitor opens at an event says "device" as every other page does: `competitor_page.proposal.offline`,
  `.sign_in_again`, `.reload` and `time_proposal.reason.clock_ahead`, 6 languages (translations.md)
- [ ] After 28 February: no grey 0 on the letter of the phone's header on those pages either: `#messages-number` under `links-as-before`
  in `app.scss` goes
- [ ] After 28 February: the pages of online events get the ring in the button too: `body.links-as-before` in `assets/sending.js`, `inMiddle` in
  `assets/question.js` and `assets/button_ring.js` go (`docs/design-system/buttons.md` "While it works")
- [ ] After 28 February: the lists of pickers show grey rows while they load on those pages too: `isAsBefore` in `assets/waiting_rows.js` and the wheel in
  `puzzle_search_picker_controller.js` go. The wheels of the Results desk, the participants sheet, venue and compete: the list in `TurningWheelGuardTest`
- [ ] After 28 February: Start and Stop get the darker green and red of your own stopwatch (`$success-button`, `$danger-button`,
  `components/_stopwatch.scss`) on the pages of an online event and on the organisers' round stopwatch too
- [ ] After 28 February: a picker of one thing keeps its height without the cursor on those pages too: the condition with
  `links-as-before` in `assets/tom_select_cursor_room.js` and its case in `TomSelectCursorRoomScriptTest` go
- [ ] After 28 February: the hint in a field you choose from gets the grey of the other hints on those pages too: the condition with
  `links-as-before` at `::placeholder` in `_tom-select.scss` goes
- [ ] After 28 February: a list with "Add as a new …" takes the room under it on those pages too: the condition with `links-as-before` at
  `--ts-list-height` in `_tom-select.scss` goes, and the one at the puzzle's picture under it
- [ ] On phones and in the apps the rows of the puzzle list still grow when square and tall pictures arrive: the fixed 60 x 48 px of
  `_tom-select.scss` there too, with a look at both phones
- [ ] After 28 February: a floating message gets its × and closes with a tap on the pages of online events, the Results desk and the participants
  sheet too: `is-as-before` in `base.html.twig`, `_floating-message.scss` and `toast_controller.js` goes, `online_event_page_or_desk()` with it,
  and `is-long` in `_floating_message.html.twig`. From then on it also stands above the buttons of an open window there
- [ ] After 28 February: a tap on a puzzle opens its card on those pages too: the condition in `PuzzleCardTwigExtension`, `links-as-before` in
  `players_card_controller.js` and their cases in `PuzzleCardTwigExtensionTest` and `SheetPullScriptTest` go
- [ ] After 28 February: a long list where one thing is chosen opens with that line in sight on those pages too: the condition with
  `links-as-before` in `assets/action_list.js` and its lines in `tests/action-list-harness.mjs` go
- [ ] After 28 February: the pages of online events get the new coming and going of windows and of the player card: `isPageAsBefore()` in
  `assets/sheet_pull.js`, its uses, and the cases `sheetOnlineEvent`, `onlineEvent…` and `cardOfAnOnlineEvent` in the three harnesses,
  and the last lines of 'a phone that draws late…' in `tests/action-list-harness.mjs` go
- [ ] After 28 February: a list's search goes to the top on a phone on those pages too: the condition with `links-as-before` in
  `assets/search_to_top.js`, its scenario in `tests/search-to-top-harness.mjs` and its line in `docs/design-system/filters.md` go
- [ ] After 28 February: the photos of an organiser's gallery section open in the viewer on online events' pages too: `in_viewer` of
  `_page_section.html.twig`, what the three event pages hand it and the second half of its test in `PageSectionsOnPagesTest` go
- [ ] After 28 February: a scanner in a browser without a camera says "Another app may be using it" (`_showCameraProblem(null)`). A text of its own changes
  `_barcode_scanner_viewfinder.html.twig`, which every page with a search has, online events' too
- [ ] After 28 February 2027: the competitors' list (`competitor_page/list.html.twig`), an event without puzzles (`event_parts/_more_puzzles.html.twig`), an empty bracket (`bracket.html.twig`) and an empty ranking in its embed (`league/ranking/_table.html.twig`) say it with `_nothing_here.html.twig`, then off the list in `NothingHereGuardTest`
- [ ] After 28 February 2027: the row of filter pills fades at its edge on the pages of online events too: `body:not(.links-as-before)` in the mixin `filter-bar-fades` and the condition in `revealFocused()` of `scroll_tabs_controller.js` go, and the places of the registration (`_registration_rounds_choice.html.twig`) get `scroll-tabs`, then off the list in `RowFadeGuardTest`
- [ ] After 28 February: the tabs of the organiser pages (`.mng-tabs`) and of the public standings (`data-standing-tabs`) get the smaller, closer
  words of a phone too: the `:not()` in `assets/styles/_tabs.scss` goes
- [ ] After 28 February: the state of a round on a competitor's page ("Running", "Scheduled", "Stopped", "Time's up" in
  `competitor_page/_round.html.twig`, `BADGE_CLASSES` in `competitor_page_controller.js`) becomes the shared label instead of a filled
  colour. Online rounds use the page, and the script changes the state while the clock runs. Then it leaves the list in `LabelGuardTest`
- [ ] After 28 February: "Live" on a filled ground goes from the pages of online events and from the editor of a display:
  `.online-watch-live`, `.online-studio-live-badge`, `.online-stage-badge`, `.mng-pill--live`, `.display-editor__live-chip` and the chip in
  `displays/editor_panel.js` become the shared label with the red dot, where it does not lie on a video
- [ ] After 28 February: the days on the online events' moderation page (`online_moderation/page.html.twig`, Bootstrap's `nav-pills`) become
  the shared pills
- [ ] After the Safari strip of the league puzzle plan (#1463) is merged: the names of people in `league_manage/puzzle_plan/*` get
  `name-link` (dark, no line), today they have the red of a link
- [ ] After 28 February: English dates as on the rest of the site ("8 Oct 2026", "19:30") on the pages of online events, the displays,
  the projector stopwatch, the embeds and analytics studio. `AS_BEFORE` in `DateLocale` and its cases in `EnglishDatesTest` go, and the
  scripts take `dateLocale()` of `date_locale.js`: `displays/render.js`, `online/compete_flow.js`, `online/next_round_panel.js`,
  `online/profile_panel.js`, `online/round_puzzle.js`, `online_control_controller.js`, `online_review_controller.js`,
  `live_results_controller.js`, `live_entry_page.js`, `standing_live_controller.js`, `standing_embed.js`, `analytics-studio/format.js`
- [ ] After 28 February, with the online part: "Start at" in the control room cuts off the seconds. The field and its
  `.date-picker-box` take `width: 18rem; max-width: 100%`, the form `min-width: 0` (without it the form grew out of its card
  at 320 px). It waits because the programme page for OBS takes `online_rounds.scss` in whole. And in the results desk the
  line "Saved: ..." in an open editor may begin or end with its dot when it wraps
- [ ] After 28 February, small words on texts that the pages of online events share: English "Best 33:20" in an event's list of
  participants (`wjpc2024.best`) becomes "Fastest"; pieces placed get the language's one word, Spanish "piezas" instead of "pzs"
  (`official_results.result.pieces_placed`, `…pieces_placed_of`, `competition_toolkit.round_page.pieces_placed`), French "pièces"
  instead of "pcs" (the last of the three)
- [ ] After 28 February: the settings of an online round say "puzzle database" instead of "catalogue" in six languages
  (`online_rounds.settings.reference.catalogue`, `….flash.removed`), then both leave the list in `PuzzleDatabaseWordTest`
- [ ] After 28 February: Spanish says "Reportar" for reporting everywhere but in the lounge of online events and its moderation
  (`compete.lounge.report`, `already_reported`, `online_moderation.*`: "Denunciar", "Denuncias"). Same word there.

## "Registration" is white while nobody can register (`docs/features/competitions-management/registration.md`, 2026-12-26)
- [ ] The series' next date knows only whether registration is open: where people choose their rounds and none is on offer it stays
  coral, the event's own page is white

## Parts that load after the page (`_loading.html.twig`, DESIGN.md "The Loading Rule", 2026-12-24)
- [ ] An answer that stops after its headers: Turbo counts the frame as loaded then, so the words after ten seconds and "Try again" never come, only the shapes stay

## Folds (`_fold.html.twig`, DESIGN.md "The Fold Rule", 2026-12-24)
- [ ] The pages of the results desk, admins, competing, venue and stage still have folds of their own (`FoldGuardTest::OTHER_PAGES`)

## Puzzle page (`docs/features/puzzle-page.md` "My card first", 2026-12-26)
- [ ] `.lb-mine` and `.lb-relax-faces` in `_leaderboard.scss` have no user left, and `.my-attempts-fold` there is undone by `_puzzle-me.scss`: remove all three with the next change of the standings embed (it shares the file)
- [ ] When WebKit has `reading-flow`: put the keyboard's order right on a phone (chips, switch, my card). Until then left on purpose, the doc says what was tried
- [ ] Without a membership a puzzle where only pairs have a time opens on Pair, also when one has a relax or unfinished solo result of one's own: then it should open on
  Solo. `PuzzleTimes::populate()` reads both only after the kind is chosen, so it needs them read once, earlier - not one more statement
- [ ] The row in a list and the puzzle page should say the same as the puzzle's card (`docs/features/puzzle-card.md`): an own best as
  fast as the prediction or faster says "You set the bar high!" on the card, the row still shows the slower range beside it.
- [ ] "Your questions and tips" (`puzzle_qa/mine`) leads to the question, no puzzle's card there: only if somebody misses it

## A country's main time zone (`docs/features/player-timezone.md`, 2026-12-26)
- [ ] `ImportedResult::zoneOf()` and `SantaClausAchievement` ask `CountryCode::defaultTimezone()`, which answers Prague for a country it does not name (Greenland): use `TimezoneIdentifier::mainOf()` as Home does.
- [ ] The week of the activity digest is Prague's and it goes out on Monday at 07:01: a result of a late Sunday evening in Los Angeles, logged after it, and one of a Monday morning in New Zealand, logged before the week began in Prague, are in no digest (`PlayerPeriodActivityReader`).
- [ ] A result without a day counts on UTC's day of its logging (`COALESCE(finished_at, tracked_at)`): weekend, quarters and streak of the achievements, XP, the pace chart, the year of "Puzzled". Around midnight that is another day than the player's. Nothing already given or frozen changes with it.
- [ ] API v1 answers a result's day as midnight in UTC (`2026-12-31T00:00:00+00:00`): a program in America that turns it into local time shows the day before. Say in the API's documentation that it is a day.

## List of times (`docs/features/list-of-times.md`, 2026-12-24)
- [ ] Letters at 200 % on a phone: the tier sign of a name on two lines stands at the right edge, far from it. Right after the name's last word, for every player
- [ ] `.lb-relax-row`, `.lb-relax-extras`, `.lb-relax-more`, `.lb-relax-heading`, `.lb-relax-note` and the `.lb-table` rules inside `.lb-relax` (`_leaderboard.scss`) have
  no user left: remove them together with the next change of the standings embed (it shares the file, so its CSS changes with it)
- [ ] The same for `.lb-table .official-profile-action` and `.lb-table .official-entry-puzzles` there (the results of a round are the list of times now)
- [ ] `.lb-time-date` there has no user either (the date line of the old tables went). Also the `.countdown-…` rules (`components/_countdown.scss`)
  look unused: search for joined names first (`docs/design-system/colour-unification.md`, "Before you delete a class")
- [ ] Pieces placed have two spellings: "702 of 6000 pieces" in official results, "960 / 2000 pcs" on the organiser's sheet and in times puzzlers logged
- [ ] The division and puzzle buttons above a round's results: the chosen one is solid coral, it belongs to the one-of-a-few choice (`_divisions.html.twig`, `_challenge_nav.html.twig`)

## Extra time - leftovers of the polish (`docs/features/online-competitions/extra-time.md` "As built: polish", 2026-12-24)
- [x] The result on the player's profile keeps the time it kept going into the extra time (`kept_going_seconds`,
  extra-time.md "As built: the profile keeps the time kept going", 2026-12-25) - the migration waits for Jan on production
- [ ] Next sandbox walk: a finish in the extra time gets its place within a few seconds (the walk's missing place was
  read as the board answered before the finish arrived, not reproduced); stop → pieces → the "go back" line, then
  "Your result is saved." after 10 s; a pair/team kept going shows its pace over the time solved

## The host stays on air (`docs/features/online-competitions/venue-parts.md` §3 "As built: the host stays on air", 2026-12-22)
- [ ] Real iPhone walk of the stage page hidden and back: the camera muted (not ended) by iOS, the microphone stopped (orange dot gone), back within 50 s by itself, the re-prompt after more than a minute, Control Center, the App Switcher, the silent switch, a call coming in
- [ ] Real Android walk of the same (the camera released, then muted), and the Android app's own tab switch - no `visibilitychange` there, the shell would have to say it
- [ ] Visits the shells start (tab bar, push taps) cannot be asked about: a shell signal, or stay with the 25 s + "Go live again"
- [ ] Once in the walk a camera taken again after the "Go back on air" tap reached nobody (live track, no frames, also after the phone's reload) - not seen in 3 repeats of the same order (the host's frames always went out); watch the sender's statistics when it happens again
- [ ] After a host comes back from a fall-back, the phones see them only with their next stage read (once 8+ s in the walk) - a read at once on that signal?
- [ ] The control room's call microphone is muted, never stopped, while unlatched (the orange dot stays); "Lounge sound" is not kept across a reload
- [x] PR 2: device pickers, the microphone meter, "You're muted", mirror (§3 "As built: choose camera and microphone")
- [ ] The co-host layout; the compete page's `beeps.resume()` on return (after the A2/A3 PR)
- [ ] Real iPhone / Android walk of the bar's ▾: the web views' real camera labels and facings (no camera is marked when a phone does not report its `facingMode`), a Bluetooth headset plugged in and out mid-call

## The Stage (A) (`docs/features/online-competitions/venue-parts.md` §3 "As built: A - Stage", 2026-12-24)
- [ ] "Video can't be reached. Slides and messages still work." stands on the Stage's card for the 3 to 6 s in which a camera round's
      phone is still joining (seen 2027-01-01). Nothing is down then: `stageLayout()` gives the line to every device with a part in the
      video that is not in the hall yet, which `online-stage-harness.mjs` pins on purpose. Wanted: the line only once the server is
      `unreachable` or a try has failed, the logo until then. Changes published events.
- [ ] "The stage is empty" for up to about 8 s after a host went live again (seen once, 2027-01-01, not measured). About 5 s are
      explained by the phones' pacing: a signal is read within 2 s, and never closer than 3 s to the read before (`paced_reader.js`),
      so an answer from just before the host's first beat stays that long. The rest is unknown - measure before changing anything.
- [x] Control room: the camera tiles keep their order when somebody finishes (sandbox walk §12.6 - a click landed on the wrong tile) - held while the host is at the grid, a click on a tile that just moved does nothing (2026-12-25, venue-parts.md §3 "As built: the control room's tiles stand still")
- [ ] Control room's held tiles with phones' cameras going out and an iPad's taps - walked 2026-12-25 in headless Chrome on the dev RealtimeKit app without cameras (finishes put into the page's answers): a mouse resting on a tile held the order through a finish, leaving brought it 3.4 s later, a click on a tile that had just moved did nothing and the same click a second later opened the spotlight
- [x] The Stage's results: the "Extra time" tag and the four groups' order
- [ ] The guest's prompt: "The stage is public…" once Spectators (S) makes the switch work
- [ ] Once Spectators (#1405) is on main: the guest lifecycle (Thank you, Leave, an undone Done, a guest live without a host) calls its service that takes a guest out of the public stage meeting
- [x] A draft event has no Stage (`OnlineStageView`, A0): decided (Jan, 2026-12-25) - an organiser's test run on a draft has the Stage, for the event's team only (`StageDraftTeam`; nobody else is asked onto it, `draft_team_only`); built 2026-12-25 (§3 "As built: A - Stage")
- [x] The guest's "N watching" leaves out the hosts who watch the preview: decided (Jan, 2026-12-25) - it stays so, hosts are not counted (no code change, §3 "As built: A - Stage" `audience`)
- [ ] Real iPhone / Android walk: the prompt over the result sheet (bottom sheet / centred dialog), "Watch the stage here" on a pair's second phone
- [x] The Stage and the Lounge video for simple-timer rounds: the hosts' voices while solving, a talking camera after Done by the person's tap, Bring to the stage (2026-12-24, §3 "As built: A4")
- [ ] Simple-timer rounds (A4): Bring to the stage works only from the Lounge moderation ("Ask to the stage" on a person) - fine for now (coordinator, 2026-12-24); nobody can be brought while the Lounge is closed (no talking camera then), and the control room has no camera tiles for them - decide whether either needs a way
- [ ] "Bring to the stage" in the control room hangs on an open Lounge (`console_invites.js`, `lounge.open`): an event with "No lounge" (`LoungeOpens::Nobody`) can never use it there, any event not before its first round has started - the server would allow it (§4 "As built: when it opens")
- [ ] Simple-timer rounds (A4): a real iPhone and Android walk of the talking camera's permission prompt (Safari asks per page load; the Android app's WebView permission)
- [ ] A guest brought to the Stage before the lounge's hours (after a Reset, or a plan moved later) is hidden until the planned
      moment and comes back by the clock alone, but the Stage's `changesAtMs` does not name that moment: pages show it at their
      next answer. Name it in `OnlineStageView`, with a test

## The puzzler's page in the background (`docs/features/online-competitions/join-link.md` "As built: the puzzler's page in the background", 2026-12-22)
- [ ] Real iPhone (Safari and our app): app switch, lock, Control Center, App Switcher - does the away beat arrive, does
  the camera come back by itself after 10 s / 70 s / 5 min, is the iPhone's prompt asked only by the banner's tap
- [ ] Real iPhone, silent switch on: the 3 beeps, GO and time's up heard (`audioSession` `playback` from 2 s before the
  first beep / for the alarm only), the host's voice silent; the puzzler's own music keeps playing outside those seconds;
  no tone cut by the category switch
- [ ] Android Chrome: the microphone silent or live in the background; the Android app's tab switch (no
  visibilitychange - a hidden signal from the shell, native-chrome.md)

## "Your event is live" pill (`docs/features/live-event-shortcut.md`, 2026-12-21, #1135)
- [ ] Walk it on devices: the real list tap, Esc on the web, system Back closing the list in the Android app, the iOS sheet, above both tab bars
- [ ] An event edited (moved, published, rejected, rounds, a stopwatch started early or late, a new maintainer or team member) reaches the pill only after its 3 minutes - participant changes are forgotten after the commit; forget the event's people on those edits too if it matters

## Password guessing

`docs/features/auth-hardening/README.md` "Password guessing"

- [ ] Walk the login form's Turnstile check in both apps on a real device (it shows after 20 wrong passwords in an hour) -
      Turnstile inside the WebViews is not proven yet; the e-mailed sign-in code is the way in if it does not load
- [ ] Two-factor (`two-factor.md`): walk turning it on inside both apps on a real device (copy the key, switch to the
      authenticator and back)
- [ ] Play Console: the pre-launch report's credentials = `play-review@` (`releasing.md`), or the report turned off

## Find results with you - guest claims (`docs/features/pairs-and-teams/guest-claims.md`, 2026-12-20, #1115)
- [ ] An e-mail plus one reminder for questions and claims nobody answered (48 of 54 open questions on 2026-12-20 were older than 14 days)
- [ ] "Your guest may be X" on the Guests tab (the member's side of the same matching)
- [ ] The data import calling the player back with these candidates
- [x] "Who solved these?" for many results at once (My data, 2026-12-21)
- [ ] "Who solved these?": walk it on a phone and in both apps (ticks, bar above the tab bar, the picker)
- [ ] Puzzle Tracker tags typed together (`#PairsSpeed#SpeedPuzzling`) are read as one tag - split them
- [ ] Widening the teammates' duplicate detection to near copies (1-10 s apart)
- [ ] Look at the entry card, the list and the preview on a phone and in both apps
- [ ] The preview calls an unfinished relay "Relax": `GetGuestClaims` does not read that a result is a relay (unfinished
      results without one are right since 2026-12-25)

## Online venue - pairs and teams at check-in (`docs/features/online-competitions/venue-parts.md` §9 "As built", 2026-12-20)
- [ ] Walk it on two phones and in both apps: a pair by names, the partner later on their own phone, a host's answer, take back
- [ ] A pair confirmed with one tap has no Undo (the answer at the door has one): two buttons can both say "Sam Double". Today: Take back or the participants sheet
- [ ] A POST to `/play/{slug}` from a second tab while the first one waits is answered 200 with the waiting page (part A) - Turbo drops it; make it a redirect
- [ ] A claim link (`/claim/…`) can also meet somebody who came under that name at the venue: it links at once, while an invited account then waits for the organiser. Left as built
- [ ] A solve in advance and a new pair: the host is asked since 2026-12-20 (§9). Left: whose recording was made in a pair they were taken out of since plays the round live in the new pair; that recording then cannot become official and the hosts read why (`AdvanceRunRelease`)
- [ ] 200 forms with a partner's name from one address in 10 minutes still end the naming there (`online_venue_partners_ip`) - people get in alone
- [ ] A bulk answer for a host who is flooded with check-ins: several at once, or all of one device
- [ ] The picker of one's own co-puzzlers shows two people of the same name alike - something that tells them apart
- [ ] "Without a partner" names people only; pairing two of them is done on the participants sheet - a button here if hosts ask
- [ ] The check-in button and links have the brand coral's 2.82:1 - part of the decision in "Hosts' page contrast" below

## Live video without LiveKit (`docs/features/online-competitions/live-video-operations.md`, 2026-12-20)
- [x] Production switched on 2026-12-20 (own RealtimeKit app, keys in Infisical, roles command run, API checked from the container)
- [ ] Production: a try with real cameras on two devices (live-video-operations.md §4 step 5) before the February tests
- [ ] The servers (production, sandbox): remove what LiveKit needed - the list is §5 there
- [ ] One release later, on the servers: `LIVE_VIDEO_PROVIDER` and `LIVEKIT_*`
- [ ] One release later, in the database: rows written with LiveKit's identities (`p:{participant id}`, 36 characters) in
      `live_video_voice` and `online_lounge_camera` - nobody can be matched to them; the only column to drop is
      `live_video_member.name_hash` (below). No table belonged to LiveKit alone
- [ ] Store declarations that lean on "our own server" for live video (`docs/features/mobile-apps/store/privacy-answers.md`
      P7, C3, C9) - Jan to look at them again before RealtimeKit is on in production: the sound
      and picture pass Cloudflare now, and Cloudflare keeps call statistics for 6 months (venue.md §2.7, §2.8)

## Online venue - setting an event up (`docs/features/online-competitions/venue.md` §3, 2026-12-20)

- [ ] "Keep every puzzle secret" of a round with online timing: propose "When I start the round's stopwatch" instead of 10 minutes after the planned start. It reveals only with the tick "Reveal the puzzles" at the start, which is unticked on every load on purpose (a test run must reveal nothing - toolkit/A-round-formats.md §4.3), so a forgotten tick would leave the puzzle hidden. Jan decides whether the tick may be preset for online rounds first (decided 2026-12-21, B3 of the February plan: preset on the control room and the Round Stopwatch of rounds with online timing, beside a "Test start" button - §4.3; the proposal itself is still open)
- [x] Puzzle search understands a brand and a piece count ("ravensburger 500" finds nothing): one place, `PuzzleSearchQuery` / `SearchPuzzle`, for every picker - with ranking and performance tests (2026-12-23, `docs/features/puzzle-names/README.md` "Word by word")
- [ ] A guest's "taken out for the rest of the event" record (`LiveVideoBan`) stays as long as the event: delete it some time after the event's end, then shorten the sentence in the privacy policy
- [ ] A round added by hand to an event of an organisation with a venue starts as "Simple timer", without camera and live video - the wizard's rounds get the venue's settings (`OnlineRoundSettingsFormData::proposed()`)

## Online venue - a whole season (`docs/features/online-competitions/venue-parts.md` §10 "As built: season", 2026-12-20)

- [x] "All set" of an online series in the wizard leads to "Online timing for all dates"
- [ ] Change the settings of rounds that already use online timing for all dates at once (today: round by round)
- [ ] Walk the page in both apps on a phone (checked in a browser at 390 px only)

## Online venue - a solve in advance (`docs/features/online-competitions/venue-parts.md` §7 "As built", 2026-12-20)
- [ ] Walk one full solve (hours, not minutes) in a browser and in both apps: screen stays on, the charger row, a page closed and opened again, network lost at Done
- [x] The sandbox's own bucket (R2) has no lifecycle rule that deletes by age, only the default one for unfinished uploads (checked 2026-12-20)
- [x] **Before the first recording on production**: its own bucket must get no rule that deletes by age: these pictures are kept from the end of the round, which can be months later - `myspeedpuzzling-online` (EU) has only Cloudflare's default multipart-abort rule (checked 2026-12-28)
- [ ] Two devices of one solve: no pairing code as in the live round (the second one opens the same personal link and shows the clock and Done)
- [ ] A reminder for a recording that was never sent (today: the hosts see "Not sent", the person sees it on their page)
- [ ] The hosts' list refreshes by reload only
- [ ] The join page names no puzzle, also not where a round is only open to whoever solves it offline: show its name when it is public and no other round keeps the same puzzle secret
- [ ] After 28 February 2027: the results desk's orange "1 time missing" while somebody may still solve the round offline (its days after the round run) - it is not missing yet
- [ ] Czech on the competition pages: the older ones say "vy" (`online_rounds`, `online_join`, `online_devices`, `online_venue`, most of `compete`), the newer ones "ty" (`online_advance`, `online_profile`, `online_timelapse`) - Jan picks one form, then one pass over all of them (German is "Sie", French "vous" everywhere there since 2026-12-20)
- [ ] Who solved a round in advance has only the chat in the lounge while their link is about that round: no microphone (no camera anyway until the round has ended, §7 "The camera") (`LiveVideoKeys::mayBeInTheHall()` asks for an entry of the round). Letting them in means a hall key without an entry - decide with the first organiser who asks
- [ ] `AdvanceCards` reads fresh with every state of a personal link: the shared-cache helper of #1053 belongs there if it ever shows up in the traces

## Online venue - hosts hear the lounge (`docs/features/online-competitions/venue-parts.md` §4 "Hosts hear the lounge", 2026-12-20)

- [ ] The lounge's sound in the control room: it has audio code and an identity of its own (`…call`) and its answer carries no `heard`
- [ ] Somebody entered into a round that already runs with a microphone open: it is on again by itself after their Done (`LoungeAccess::openedBeforeTheirRound()` knows only the round's start, not the entry's)
- [ ] Try it in Safari and in the apps (Web Locks, "Tap to hear"), and loudspeaker + microphone without headphones

## Online venue - stage and studio (`docs/features/online-competitions/venue-parts.md` §3 "As built: E" + "As built: E2", 2026-12-19/20)
- [x] Slides of an event without rounds and dates are never deleted - since 2026-12-21 such an event ends when its stage was last touched (newest slide added, stage last changed), its deck goes 30 days later (`GetExpiredOnlineSlides`; the anchor is Jan's to confirm: a deck uploaded to a not-yet-dated event goes 30 days after its last upload, sorting or holding slides is no touch)
- [ ] When `ONLINE_TIMELAPSE` or the own bucket (`ONLINE_MEDIA_PRIMARY_*`) is switched on at production: move
  `PrivacyPolicyController::UPDATED_ON` in the same change, the privacy policy says more from then on (venue.md §7)
- [ ] Before one of them is ever switched **off** again: its passage of the privacy policy must stay until its data is gone -
  `LegalTextTwigExtension` cannot do that yet (venue.md §7 "A part stays visible until its data is gone")
- [x] "Ask to the stage": spotlight writes + `StudioInvite` with `place = stage`, at most 4 beside the hosts (As built: E2, PR #1114 - not released before 24 Dec)
- [ ] `online_stage/_call_bar.html.twig` asks `camera|default(true)`, which turns a passed `false` into true: `camera ?? true`, then take it off the list of `PassedFalseGuardTest` (after 28 February)
- [ ] People on the stage: the guest's phone shows no countdown of the 2-minute invitation - As built: E2 "Known limits"
- [x] The control room's camera tile brings people to the stage, "Stage" in its top bar (2026-12-24, §3 "As built: Bring to the stage")
- [ ] Once the spectators' page (part B) replaces the studio page as what "Watch live" shows, and not before 28 Feb 2027:
  remove `studio.html.twig` + `studio_texts`, `online_studio_controller.js`, `StudioInvites` / `console_studio.js` /
  `studioRefusal()`, `OnlineStudioController`, `OnlineStudioInviteController` (409 `studio_retired`), `online_studio_end`,
  `InviteToStudio`, the phone's studio code, `online_rounds.console.studio.*` + the tile's `in_studio` key (§3 "As built:
  Bring to the stage")
- [x] Stage foundation A0: a Stage and a Broadcast per day, the three switches, the stage meeting's keys (2026-12-24, venue-parts.md §3 "As built: A0")
- [x] Until B1 the hosts' Stage page has no Live (puzzle wall), Results, Break, Go live / Off air - B1 brought them back on the Broadcast's director page `online_broadcast` (2026-12-24, §3 "As built: B")
- [x] "Allow spectators" on the Online timing card does what it says: "Watch the stage" (2026-12-24, venue-parts.md §3 "As built: S")
- [x] The Stage page's second tab says "Broadcast" and links `online_broadcast`, shown only while the switch is on; `online_studio` is a 302 to it (2026-12-24, §3 "As built: B" B2)
- [ ] The venue's and the moderation pages say "Back to ..." in words beside a trail (`online_moderation/page`, `online_venue/attendance`,
  `event_door`, `settings`): only the round Back in front of the trail (`_breadcrumb.html.twig` `way_back: true`), not before March 2027
- [ ] Cleanup after "Watch the stage" (§3 "As built: S"), not before 28 Feb 2027: remove the studio's old watch page
  (`online_rounds/watch.html.twig`, `watch_texts`, `watch_unavailable`, `online_watch_controller.js`,
  `OnlineWatchController::youtubeLink()`), `OnlineWatchTokenController` (404 `watch_moved`) and point the compete page's
  "Watch live" straight at `online_stage_watch` (today through the 302)
- [x] A guest's Thank you / Leave / round start: deleted from the public stage meeting by the server too (2026-12-24, `StageMeetingRemoval`, §3 "As built: S")
- [ ] Two paired devices of one guest on the stage both publish with the same `p:` id into the stage meeting - decide which one does (§3 "As built: S")
- [x] The phones' consent line sends `broadcast: true` - the program's Live wall shows who agreed with the line on the card (2026-12-24, §3 "As built: B" B2)
- [ ] Jan: the privacy policy's new YouTube bullet and closing line of the online section (LEGAL_TEXTS_V2, `UPDATED_ON` 2026-12-24)
- [x] "Watch the broadcast": YouTube's still + Play, the player only after a tap, only while the Broadcast is on with a link (2026-12-24, §3 "As built: B" B2)
- [ ] "Watch the broadcast" inline playback in both apps (YouTube's player in Hotwire Native's WebView) - not walked yet
- [x] "Watch the broadcast": a stream whose owner turned off "Allow embedding" shows YouTube's "Video unavailable" in our player (walked 2026-12-24, desktop Chrome: an embeddable video plays inline from `youtube-nocookie`) - the director's card says to allow it (2026-12-24); check the link with YouTube's oEmbed when it is saved (2026-12-26: checked on save, embedding off = the watch page links out to YouTube, §3 "As built: B" B2)
- [x] A "Watch the broadcast" link on the event page while it exists, next to "Watch live" (2026-12-24, §3 "As built: B" B2)
- [x] Jan decided "Don't ask again": an agreement without the broadcast line keeps the person off the program's wall, no new card (2026-12-24, §3 "As built: B" B2)
- [x] Commentator seats: up to four a day, a host's or by link, on / off air by the director, removed = gone from the hall (2026-12-24, §3 "As built: B" B3)
- [ ] Commentator seats: walk two real seats on RealtimeKit (echo with speakers, the seat's own tile on the program) - the harness and the endpoint tests only so far
- [ ] Walk the hosts' Stage page with the branch's own JS build (A0 ran "Back to the call", the Share rule and `joinPublicRoom` only in the stage harness)
- [x] People on the stage in a simple-timer round: traced 2026-12-21 - such a round has no live video (`OnlineRound::changeSettings()`), the E2 walk had forced it on by SQL; nobody of it is asked (`not_in_room`). Whether a simple-timer person should ever have a camera in the lounge is a product question, not a bug - answered by A4 (2026-12-24): a talking camera by their own tap (venue-parts.md §3 "As built: A4")
- [x] Walk a guest's picture on the stage in a camera round (hosts' preview and finished phones) - walked 2026-12-21 on RealtimeKit: 0 bytes of the guest's (or anybody's) picture on the solving phone, "Participants see each other" off and on - venue-parts.md §3 "As built: E" "Walk of a camera round"
- [x] Held slides: free on a day once its first online round started (2026-12-21, back from "every round of the event"); one line in the Slides section for events of several days
- [ ] Held slides: a slide tied to one day or round (today the hosts upload the next day's slides on that day; on a day of several rounds the first start frees every held slide) - only if an organiser asks
- [x] The studio's own "Remove from video" and "Let speak" buttons (2026-12-21; a removal ends the person's stage and studio invitations - `RemovedGuestsLeave`)
- [ ] The moderation page's Ban (`TakePersonOutOfVenue`) leaves the person's stage and studio invitations `joined` until a page notices - call `RemovedGuestsLeave` there too (part F's handler)
- [x] A studio guest left alone when the host's page is gone: ended like a "Thank you" after 3 minutes without the host's studio page (2026-12-21, venue.md §2.6 "A host who is gone") - the threshold and "end, or only say it louder" are Jan's to confirm
- [x] "Use only this device" ends the old device's studio key (2026-12-21, `StudioGuestTakenOver`: any move of the entry to another device deletes the studio participant, the invitation stays for "Go back to the studio")
- [ ] Built last by §3: side by side, winner, the "Next" preview, the puzzle wall the host picks by hand (the automatic one = scene Live, 2026-12-21), PDF → pictures (pdf.js)
- [ ] Scene Live: order the puzzle cameras by progress ("closest to the end") once a cheap fact for it exists - today the directory's order (venue-parts.md §3 "As built: Live")
- [x] Counts (ready, solving, finished) and the hosts' message form on the Stage tab (2026-12-21)
- [x] "Duplicate" copies the slide deck (2026-12-21, `DuplicateCompetitionHandler::copySlides()`: own files, order and "Not before the start" kept, the stage itself not)
- [ ] Slides move to the venue's own store (R2, `ONLINE_MEDIA_PRIMARY_*`) from the site's bucket - Jan 2026-12-19: later
- [ ] Failed photo uploads count towards an entry's evidence photo limit (`GetOnlineEntryUsage::media()` counts abandoned rows of the evidence, not of the time-lapse) - walk of #1069
- [ ] "Live results" switched off: a result a host enters at the desk reaches somebody still solving only with their next state, as the board is not read (`board_panel.js` tellOwnResult()); one taken back again is seen within 20 s (`deskPollMs()`)
- [ ] The stage's hosts' page has the brand colours' contrast gap too: coral `btn-primary` 2.82:1, Off air (`btn-danger`) 3.53:1, active breadcrumb 3.61:1 (walk of #1069) - part of the decision in "Hosts' page contrast" below
- [ ] Browser walk: two hosts (computer + phone) and one puzzler, iPhone Safari 27 screen sharing, both apps
- [ ] Stage and Public broadcast are two tabs of one place but look like two pages (walk of #1146): tabs above the h1 vs below it, h1 "Public broadcast" vs the event's name, crumbs "Rounds > Control room > Public broadcast" vs "Lounge moderation > Stage", and different words without live video - give both one head, one crumb trail and one no-video line

## Inherited event logos (`docs/features/organizations/README.md` "Logos", 2026-12-19)
- [ ] A league in an organization without a series has no logo of its own (its nights show the organization's) - give it one only if an organiser asks (would need a series)
- [ ] `DraftCanaryTest` covers the page headers, JSON-LD and the add form's picker for a draft organization's logo; the other lists (partner finder, popular strips, displays, API) share `EventLogo::sql()` but have no canary of their own

## Online venue - giveaways (`docs/features/online-competitions/venue-parts.md` §6 "As built: I", 2026-12-19)
- [ ] Rolling names on the stage when a host draws (part E) - built last by §6
- [ ] Prize pictures (`online_giveaway_prize` has no picture yet) - built last by §6
- [x] Choosing on the round results page - a signed-in winner with a proven row (venue-parts.md §6 "As built: choosing on the results page"); guests still choose on the personal link
- [ ] Results page choice: walk it in both apps (iOS Apple sentence under the buttons, Android) - the web was walked 2026-12-23
- [ ] Hosts' page: say under "unofficial too" that a sender who is not on the list is never drawn and how to add them (participants sheet first) - Jan, 2026-12-19
- [ ] Hosts' page refreshes by reload only - a live refresh (another host's draw) if hosts ask
- [ ] **Before 24 Feb 2027**: check the Apple 5.3 sentence on the iOS winner's card (`compete.winner.apple`) against the App Review Guidelines - Jan, 2026-12-19
- [ ] Walk it in a browser and both apps: hosts' page at 390 px, the winner's card (light + dark), the welcome back line
- [ ] Moderation page: its theme colours reach only 2.8-3.6:1 (walk 3 of #1053) - part of the brand colours decision in the line below
- [ ] Hosts' page contrast: the mailto links and `btn-primary` reach 2.82:1 with the site's brand colours (browser walk of #1047) - needs a site-wide decision on the brand colours, not a giveaways fix

## Online venue - the result to the profile and player cards (`docs/features/online-competitions/venue-parts.md` §1 "As built: B", 2026-12-18)
- [ ] `OfficialResultPublished` says "Your result is on your profile" when `online_profile_result` has it (reads it in the notification query)
- [ ] Online timing settings: "Results appear on profiles right after Done" / "… from <reveal>" beside the puzzle's setting
- [ ] The switch on the connect / claim pages, and `AddOnlineResultToProfile` right after a later sign-in or claim
- [ ] A photo that arrives after the add (for a day, unless removed); "Choose another" (other stills, an upload)
- [ ] Desk results that only clear an official result after publishing, and unfinished desk results, queue no add/follow
      (`RecordRoundResultsHandler` dispatches `OfficialRoundResultsPublished` for finished results only) - the next
      publish / trigger catches up
- [ ] Jan to confirm: with "never answered = on" a camera still goes onto the profile of a proven player who never
      opened the window, shown to others when their "Show new photos to others" default is on
- [ ] Badges on the card (`GetBadges`, up to 5); Report / "Hide this person" from a camera or chat (part F)
- [ ] An event made public after its round: nothing queues the add until the results are published (publishing catches up)
- [ ] Walk it on real phones: Get ready switch, the window's first try + photo, a card from the board (web, iOS, Android)

## Stopwatch: names, the puzzle, several at once (`docs/features/stopwatch.md`, 2026-12-18)

- [ ] Walk "Which puzzle is this?" inside both apps with the keyboard up (iOS: the app's own bottom sheet; Android: the
      full-screen dialog, system Back closes it) - walked only in the iOS simulator's Safari and as Android markup in
      desktop Chrome.

- [ ] After a few quiet weeks with `STOPWATCH_TOGETHER=everybody` (on since 2027-01-01): remove the switch, and with it the audience check of the
      invitation (`StopwatchTogether::isOnFor()` in `InviteToStopwatchHandler` and `PushOnNotificationCreated`). Until then one line goes back to `admins`.
- [ ] After 28 February 2027: the pages of online events name the stopwatches' live topic too (`mercure_subscribe_topics()` in `base.html.twig`).
- [x] Each at their own pace (docs "Its pages"): the code's page walked inside both apps (1.6.0 and 1.5.0, 2027-01-01: join, wait, start, leave).
- [ ] Each at their own pace: a countdown with the phone locked in its four seconds.
- [ ] After its first weeks of real use: measure the statements that read `stopwatch_person` once more (`GetStopwatch`,
      `GetStopwatchParty`, `GetStopwatchToJoin`). They were measured while the table was empty, so their joins are proven by shape only.
- [ ] One clock on several phones, for admins since 2027-01-02. Before `STOPWATCH_SAME_CLOCK` is on for everybody: the joining page walked inside both apps, about 20 taps on two real
      phones (the line for admins under the names), and the statements that read its people measured again. Then the line goes (`assets/stopwatch_tap_lag.js`).
- Decided 2026-12-31: a prepared stopwatch that is never started is not cleared away. It is the owner's, there are few, and the
  list of the other stopwatches shows it.

## Online control room for 150 people (`docs/features/organizer-pages.md` "The online pages", reviews of #1038)

- [ ] The live-video console's grid the problems-first way: with live video the control room keeps its card grid in
  the console's order (finished first, the newest on top, then by name - held while the host is at the grid since
  2026-12-25; no problems first, no fold) - the CJPA round runs with video, so that is the page its host uses
- [ ] Copy link / QR code in an opened row ("I lost my link" in the last ten minutes) - needs the personal link in
  `online_live`, not drawing only
- [ ] Counts as filters and a search over the people (plan P2): the counts line under "Puzzlers" becomes the filters

## Online venue - the lounge (`docs/features/online-competitions/venue-parts.md` §4 "As built: F1" / "As built: F2", 2026-12-18/19)
- [x] F2: cameras in the lounge - Everyone, Puzzle wall, Speaker, pages of 16 / 4 tiles, only the shown page received (`venue-lounge-cameras`)
- [ ] F2 left: the tile's time, "Paused" while iOS holds the camera in the background, the stage tile once Part E exists
- [ ] F2: in §2.5 watch that 16 small tiles stay on the small layer (measured with 5: venue.md §2.1 "Layers") and the burst of a page turn (4 new per 400 ms)
- [ ] The first joins of a new event get a burst of 503s from `video-token` while the room is made: create the room ahead of time (with the 300-connection test, §2.5)
- [ ] "Reopen the lounge" before the day's first round answers "Done.", but the lounge stays closed until that round starts: say so, or open it
- [ ] `video-token` answers 503 while a host page is open before the first round of the day
- [ ] `/join?round=` for somebody already in the event shows their old round instead of offering the new one
- [ ] F2: on iOS Safari and the iOS / Android shells, check that `limitCamera()` (640 × 360 on the clone) leaves the page's own track at its size (`getSettings()`, the evidence's frames)
- [ ] F2: walk it on two phones + a computer: Camera on/off, host Stop/Allow, block, a later round's secret
- [ ] Provider-level camera permissions on RealtimeKit (per-round meetings or presets) — investigate before events with secret puzzles in later rounds of the same day, or with a round somebody solved in advance (venue-parts.md §7 "The camera")
- [ ] F2: a phone says "Your camera is on your other device - turn it on or off there" while the laptop still stands on the checklist, which has no such button (walk 5 of #1053)
- [ ] F2, load test: the host's stage picture flips between 720p and 180p about every 30 s for all viewers, stepped down by Cloudflare itself (`priorityOrdering: asciibetical` allows it) - check it on separate lines (walk 5 of #1053)
- [ ] The hosts' microphone in the control room is gone (2026-12-29, venue-parts.md §3 "As built: one live sign"): after the next release drop the puzzlers' side of a call too (`h:…call` in `host_voices.js`)
- [ ] Load test: 150 pages, a host goes live and off three times, during the round - each time every page reads `/stage` within 2 s, about 75 requests a second (venue-parts.md §2 "As built: hearing the hosts")
- [x] F3: tables (`online_table`, `table:{id}` scope, knock, Visit, Call tables back) - PR #1113, venue-parts.md §4 "As built: F3"
- [ ] After January 2027: a tablet turned with the lounge or the stage open keeps the number of cameras of the width before until the next draw
  (`wide()` in `assets/online/lounge_panel.js` and `stage_panel.js` is asked only then): draw again on the query's `change`
- [ ] F3: Report / Hide on a table's chat lines and on knock names (the hall chat has both; at a table only Leave and the hosts' Delete)
- [ ] F3: the device's own "Hide" set of the hall (`hidden`) is not applied to a table's seats, knocks and lines
- [ ] F3: a host's visit needs live video for the day (the visit card stands under `canListen`); on a day without it the visit is shown to the table, but closing the page does not end it - only Leave the table does
- [ ] F3: the phone tab row (Lounge / Results / Tables / Chat) of the design - tables are a section of the lounge card until F1/F2 get tabs
- [ ] F3: a lounge camera at a table shows to the others there ~9 s after they sit down (F2's camera rule: only while the hall answer shows it) - measure on phones, shorten if it matters
- [ ] F3: walk it in the iOS and Android shells (table microphone, Back while at a table, the keyboard of the table chat)
- [ ] Apps: the shells already grant the microphone (iOS `UIController`, Android manifest `RECORD_AUDIO`); iOS's
      `NSMicrophoneUsageDescription` names only the live studio - add the lounge with the next binary; walk it on phones
- [ ] Walk it in a browser: 12 voices + hands, host mute heard as silence at once, chat on two phones, report → admins
- [ ] The participant's messages panel shows a host's reply like a message to everybody - mark it "Reply to you"

## Online venue - unofficial results (`docs/features/online-competitions/venue-parts.md` §5 "As built", 2026-12-18)
- [x] lily cron: `myspeedpuzzling:prune-unofficial-results` daily 03:58, production and sandbox (since 2026-12-19)
- [ ] Unofficial results desk at 390 px: the table scrolls sideways, Accept/Refuse sit off-screen; stack the row on phones
- [x] Dark look: the public section turns with the site (the shared list of times); the send page and the desk's section stay light until after 28 February 2027 (`OnlineEventPages`)
- [ ] "Send your time" on the personal link too (compete page panel) - decided yes, build it with part B
- [ ] Accepted unofficial results on the board's full list once the round is published (part D's `OnlineBoard`) - decided: later
- [ ] Walk it in a browser and both apps: the send page (photo picker, 390 px), the desk's Correct form, the results page
- [x] Accepted rows kept like official ones (Jan, 2026-12-20): `PrivacyPolicyController::UPDATED_ON` is 2026-12-22, the
      merge day (#1116)
- [ ] The first prune after that merge trims the accepted rows older than 90 days (photo, note, browser key) - check its
      answer (`kept`) once on production

## Online venue - the round's screens (`docs/features/online-competitions/venue-parts.md` §2 "As built: screens", 2026-12-18)
- [x] Get ready: "Add my result to my profile" switch and the window's photo row (part B, `venue-profile`)
- [x] "Hear the talk": wired to the lounge's voices (part F1, `venue-lounge-voices`: one key, `hearTheTalk()`)
- [x] The window after Done: "Join the talk" / "Go to the lounge" row (part F, 2026-12-23)
- [ ] "Join the talk" on real phones: iPhone (Safari + app: the tap unlocks the sound, the microphone prompt in the lounge), Android app
- [x] iOS `NSMicrophoneUsageDescription`: mention the microphone test and the lounge (today: studio + photo picker only) - next app release (done, seen 2026-12-30)
- [ ] Real phones: the microphone test while the camera films (iOS may mute the camera track while the mic opens), the window's
  Back on Android and the back swipe in the iOS app, 390 px and desktop in light and dark mode
- [ ] The board itself still shows the server's rows only - an offline Finished is in the window (context `result()`), not on the board

## Online venue - messages (`docs/features/online-competitions/venue-parts.md` §2 "As built: messages", 2026-12-18)
- [x] lily cron for `myspeedpuzzling:prune-online-messages` (daily 03:52, production and sandbox, since 2026-12-18)
- [x] Reply to one person and the Moderation page including `online_rounds/_messages.html.twig` (part F1, `venue-lounge-voices`)
- [ ] Drop Doctrine's plain `round_id` index of `online_message` (its `(round_id, channel, received_at)` index covers it)
- [ ] Walk it on real phones: overlay + sound on two devices (camera-only quiet), "Use this time" into review and desk

## Organization collections (`docs/features/collections/organization-collections.md`, 2026-12-18)
- [ ] Lent, returned and lent again within one process that never clears Doctrine breaks on the first loan's hand-over (`LentPuzzleTransfer` still points at the deleted loan: "A new entity was found through the relationship"). No page does it today, every step is a request of its own; whoever writes one that does (a batch, a command) clears the hand-overs in memory when a loan is deleted (`LoansReturning`)
- [ ] A club without a member with a membership can not create its first collection (open question for Jan)
- [ ] The team can not take a yes back (the asker can): today a puzzle that turned out to be lost or damaged stays under "To hand over"
      on the page "Lending" until the ask expires
- [ ] Club loans send no notifications (O18): "lent to you" / "returned" in the organization's name
- [ ] The selection bar on an organization's collection for the team (Move to… / Remove / Lend to… several at once) -
      today one puzzle at a time from its card
- [ ] The tab "History" of "Lending" has no search by puzzle and person, as "Lent out" has (60 rows a page)
- [ ] A request to borrow in the bell of somebody who is no longer on the team, or no longer a librarian (O30), stays and leads to a 404:
      say "This request is no longer yours to answer" there, the same for whoever never was one
- [ ] Scanning into an organization's collection from multiscan (today: the adding page's scanner)
- [ ] API v1: `organization` on the holder's collections (O19), the team's writes through the API
- [ ] Lend/borrow history: a club loan's transfers show no owner name - "from <organization>" there too (Borrowed list and export have it)
- [ ] A new librarian gets no notification (the page says so); "Add to collection" on a puzzle does not list the collections they look after
- [ ] Old club loans of a puzzle in no collection are listed on every collection of the organization - one with no collection left has
      no page for them, and they block deleting it
- [ ] A puzzle that a competition makes secret later keeps its name on the cards of every collection (players' own ones too)
- [ ] The label of "Returned" ("... is back") does not contain the visible word, so voice control does not find the button

## Online venue: two devices (`docs/features/online-competitions/venue.md` §4 "As built")

- [ ] The control room's tap column (`GetOnlineLiveParticipants`) through `OnlineFinishRule` - today the last tap not
  undone or continued by its own id (with two devices the later tap of one finish, or a tap taken back through its partner)
- [ ] Prune expired `online_pairing_code` rows nobody used (small; a daily prune with the online media one) - never the
  used ones: they say which devices are paired
- [ ] Walk it on real phones: two phones, notebook + phone, a pair's two phones, a dead camera phone mid-round, iOS
  and Android apps (portrait)
- [ ] Detection `on` with two devices: the suggestion still takes the first tap, not the finish rule's
- [ ] A let-go camera phone reloaded: for ~3 s, until its first heartbeat names the other device, it shows "Camera on" and
  Finished and may upload one periodic photo before "Opened on another device" - film and upload nothing before the
  server said this device holds the entry
- [ ] A let-go Done phone reloaded no longer names its own saved tap ("Saved: 07:27"): `unpaired` is learned only from
  the change between two states (`unpairedElsewhere()`), not from a fresh page - the state would need to say it
- [ ] "Automatic (online)" label (`src/Query/OnlineAutomaticResult.php`): the rule for rows written before 2026-12
  (entered by the player who turned online timing on, within a minute of the automatic record) also reads a NEW row the
  organiser confirmed within that minute as automatic - desk, sheet and export say "Automatic (online)" and typing the same
  value sends again. The result is safe (`decidedByPerson()` reads who entered it); limit the rule to rows before the date
  automatic writes started leaving `result_entered_by_id` empty (walk of #1003, 2026-12-18)

## Store visibility (`docs/features/activity-analytics.md` "Official store badges", 2026-12-18)
- [ ] App Store keywords: about two weeks after 1.5.0 is out, measure the places again and compare them with those of
      2026-12-30 (`docs/features/mobile-apps/research/D-store-marketing.md` §13); "puzzle tracker" matters more to Jan than
      "speed puzzling"
- [ ] Early January: is the app found by Google for "myspeedpuzzling" (store pages) and by Google Play search for "puzzle tracker" /
      "speed puzzling"? If not, the Play title is the next lever ("puzzle tracker" first)

## The online pages (`docs/features/organizer-pages.md` "The online pages", 2026-12-17)
- [ ] The organizer guide (`templates/organizer_guide.html.twig`): its texts follow the new pages, its pictures of Online
      timing, the settings and the join link (`settings-top.jpg`, `join-card.jpg`…) still show the old ones - take them again
      with their pins once the control room and the review have moved too
- [ ] Rounds and Results offer "Control room" for every online round; Online timing names the real next step (Start timer, Review).
      Let them take it over with the control room's pages
- [ ] Settings: turning the join link on with unsaved settings asks "Leave anyway?" - better: save the settings first
- [ ] Settings: "Joining closes" stays active while the round is not offered on the join link; the three lines about participants
      would read better as rows
- [ ] "Needs a look" in Timing accuracy and the review is "to confirm" on Online timing - one name, with the review's pages
- [ ] German: the detection help and the expired-page messages of the settings still say "Sie"

## Event administration (`docs/features/organizer-pages.md`, 2026-12-17)
- [ ] A round of which only the day is known, in an event of several days: its form has day and time in one field, so a start that
  really is 12:00 cannot be told from "not known" and stays not known
- [ ] The public event page counts a round without a time limit as over the moment it starts (`EditionRoundDetail::isOverAt()`)
- [ ] Registration: "Close now" beside "Open" (today: set the closing time to now)
- [ ] "Manage events": drafts whose day is long over fold with the past ones
- [ ] "Manage events": a search field from about 30 rows
- [ ] The delete question of an event, a date or a round that counts in a league does not say that it leaves the league too
- [ ] An event's Photos page: "Share" and "Choose photos" in the darker coral of the other buttons, 44 px high on a phone
- [ ] Searchable selects are 48 px high, the fields beside them 46-50 px - the same height
- [ ] Turn into an organization: the country field takes a third of the row - half, so that the longest name fits
- [ ] The Sponsors form on a phone: the bin stands between the link and the logo - at the end of the entry
- [ ] Table plan on screen: two icons beside each person (× take off this place, bin delete place) - only × beside a person, the bin on an empty place or in the table's ⋯
- [ ] Table plan on screen: the grey "manual" pill on almost every person - only where it tells something
- [ ] Enter times, "saved meanwhile": "Result" ends the first line and the sentence goes on below in lower case - "Piece Keepers: 0:25:00 was saved meanwhile (06:39). Yours: 0:25:21.", naming who saved it if it was somebody else
- [ ] Enter times, "Unsent results": the switches (scan the next tag, open a table, My tables) belong to the settings, not under a problem; at 1280 the sheet could be 560 px wide
- [ ] Enter times at 375: "Week 4 Division / B" leaves the letter alone beside the pill - a space that does not break before the last word
- [ ] Seating at 320: a very long pair name ("The Extraordinarily Patient ...") breaks inside a word
- [x] (2026-12-26, #1848; a try on a real phone is left) Puzzle picker: after a brand only, or after a puzzle chosen with a mouse, the field shrinks 22-24 px when it loses the focus; in Chromium at 375 px the first tap on the field below can be lost (needs a second tap, nothing saved wrong). Also before the redesign (21ceb5d0f). Check on a real phone before touching the shared picker.

## Event day (`docs/features/organizer-pages.md` "The event day", PR #992, 2026-12-17)
- [ ] German and Czech still say "Sie" / "vy" in the stopwatch's reveal texts, round formats, the desk's puzzle errors and the
  round page (`competition_toolkit.reveal_stopwatch.*`, `round_format.*`, `desk_puzzles.*`, `round_page.*`, `reveal_missed.*`) -
  du / ty as the hall tools got it (2026-12-17)
- [ ] Check-in by pairs: one tap for both partners, and "Partner missing" that goes from here to the pair. The check-in is a list
  of people; a pair belongs to a round, so it needs the round of the day and what one absent partner means for the result
- [ ] Name tags "only those without one yet": the site does not know whose tag was printed (a date on the participant)
- [ ] "Start in 10 s" is coral on the stopwatch page and green in the online rounds' control room - one look, with the toolkit pages
- [ ] Secret puzzles "10 minutes after the start" count from the planned start, not from the stopwatch: with a late start the names
  come out before the pairs begin. Say so where the rule is chosen, or let a late start move it
- [ ] Results: after publishing with one time missing, the solid button goes to the next division before that one time
- [ ] Results before the start: "Enter times" is solid, the jobs are the tables and the stopwatch
- [ ] Stop the stopwatch: its question could name the pairs without a time, as the publish question does
- [ ] Import, "Full sync": "nothing - everything on the site is in the file" is said also when people stay only because they have
  results
- [ ] "Advance the qualified": the dialog's old look (filled badges with small text, 20 px ticks)
- [ ] Enter times: one card for one Save that clashed or was refused (now one per change: the time and its puzzle). Tried and taken
  out: Discard would have to remove both, and the partner of a clash comes back as `group_refused` or, a time whose puzzle
  clashed, as `puzzles_mismatch`
- [ ] Enter times: a Save the server refused still says "Saved: ..." for its 8 seconds, beside "1 needs you"
- [ ] Participants sheet: "1 without a partner" could lead to that pair; its search's placeholder is cut at 320 px
- [ ] Small: check-in's "Not here yet" tick (16 px, its label 44 px) and division chips (36 px); "Table 21" beside a puzzle name of
  three lines; "Prüfen und veröffentlichen" on two lines in the Results list at 1280

## The hall tools (`docs/features/organizer-pages.md` "The toolkit", PR #1005, 2026-12-17)
- [ ] Live control: an old message stays under "Show one again" - a way to take one out of the list
- [ ] A step of who advances: the steps list's sentence ("Top 4 of each round go to Semifinal.") above Save, following what is chosen

## League organiser pages - after the final design reviews (`docs/features/organizer-pages.md`, PR #984, 2026-12-17)
- [ ] Ticket preview on phones: four lines of facts per team - the ticket number could go, once Edit shows it
- [ ] Puzzle plan, "Copies on the tables": a long puzzle name wraps under its letter (cell as flex, the letter `flex: none`)
- [ ] Puzzle plan on phones: the line under "Pair" sits about 10 px higher than the one under the week

## App icon with the Santa hat (`tools/store-assets/README.md`, 2026-12-16)

- [x] The normal icon again in both apps, for 1.5.0 (Jan, 2026-12-30: no need to wait for January)
- [x] With the release of 1.5.0: the normal Play icon by hand in the Console (`android/fastlane/metadata/android/en-US/images/icon.png`)

## Apps 1.2.1: one release for both stores (docs/features/mobile-apps/releasing.md)

- [ ] iOS build and Android build from the same commit of main, sent to Apple and Google together. The iPhone's 1.2.0 (TestFlight build
  1476) is never sent; a 1.2.0 version already prepared in App Store Connect is renamed to 1.2.1
- [ ] What's New on Google Play is still the launch text of build 1577: write one for 1.2.1 before the release. The iPhone's text
  (faster sharing, month pictures) stays, it gets them with 1.2.1

## Apps 1.2.0: pictures straight to the app (docs/features/mobile-apps/share-studio.md)

- [ ] After the test builds of 1.2.0 are out: set `INSTAGRAM_STORIES_APP_ID` on production to the ID of our Facebook sign-in app - the
  "Story" button is hidden until then
- [ ] Then, seen by a player who shares anyway (we publish nothing on Instagram ourselves, not even a test): does the story open with
  the photo and the label as two layers, and does iOS ask about pasting
- [ ] Look at the "Clear" style in a real Instagram story the same way: white text without its shade, on a bright photo
- [ ] A month of 10 pages on an older real phone: how long between the tap and the share window
- [ ] When nobody uses an app before 1.2.0 any more: the temporary address (`SharedPictures` and its routes) can go

## Result picture editor (docs/features/result-picture.md)

- [ ] Watch the uploads: the added photo goes through PHP (made smaller first); move it to the add form's direct upload if it
  ever holds workers (docs/features/photo-uploads/README.md)
- [ ] Walk it on a real iPhone and a real Android phone, in the browser and in the app - also several photos picked at once
  (iPhone Safari, Android Chrome, later the Android app's own chooser)
- [ ] Look at "Full picture" with real photos in a story: how often a table counts as one (`emptyFoot()` was tuned on drawn
  puzzles laid on free wood textures, about 6 in 10 count; rough boards do not)

## Month recap (docs/features/month-recap.md)

- [ ] 1 January 2027: look at Home with the card (Sentry, the share of the card's answers), and again on the 11th
- [ ] Jan decides: a notification "Your month is ready" (and an e-mail) - nothing is built
- [ ] A result without a finish date (2 % in November 2026) counts by its saved day here and in Puzzled, but not in Statistics
- [ ] Walk it on a real iPhone and a real Android phone: Instagram with several pictures from the share window
- [ ] Statistics on a computer: "Share your December" at the right end of the period's row - a row less above the numbers, and nothing moves when the month changes
- [ ] Activity calendar at 320 px: the second row of a day's small signs is cut off - let the cells grow with it (at 390 px a day with four signs is tight already)
- [ ] The editor in the dark look: the grey dots under the pages are almost invisible beside the purple one

## Friendly prediction zones (`docs/features/insights/prediction-feel.md`, 2026-12-14)

- [ ] After two weeks: do the zones hold on live cards (Wow ≈ 10 %, Great ≈ 15 %, Our prediction ≈ 50 %)? The methodology page says so.
- [ ] The Insights page still quotes odds ("the window promises half") - Jan decides whether it stays the place for numbers.
- [ ] French "tu" is on the recap and the estimates only; the rest of the site says "vous": Jan decides whether they follow.
- [ ] "Your best here" (decision 13) for a pair's or team's repeat on the same puzzle: the card still leads with our range there.
- [ ] Ideas not built: a time to beat as something a player switches on, a "did you like this?" on the messages.
- [ ] Puzzle page: a filter that leaves the table empty hides the whole row of numbers, the player's own best time with it. Since the card says the best time only where it leads (decision 13), the time is then nowhere on the page.

## WJPF connections only with consent (`docs/features/wjpf-pairing/README.md`, 2026-12-14)

- [ ] Jan decides about the rows of the one-off comparison of August 2026 (2,289 connected, 8,067 "not found"): keep the connections until a player asks, or delete them here and ask WJPF to delete theirs. The "not found" rows have no use any more.
- [ ] Remove `WJPF_API_URL` from production's settings (nothing reads it).

## Flaky test: sandbox simulation (2026-12-13)

- [ ] `SandboxSimulatedResultsTest::testEveryPlannedResultIsSaved` fails now and then ("This result is already saved"): the player ids are new in every run and feed `SandboxTimeModel`, so two of the 25 planned results can come out identical in spite of the fixed seed. The cron itself tolerates a refused result.

## App analytics (`docs/features/activity-analytics.md`, 2026-12-13)

- [ ] 2026-12-14: is `also_web` of Android app players no longer everybody (first clean day after #840)?
- [x] Store numbers, set up 2026-12-14: Apple's reports ordered, the "Sales and Reports" key and the Google bucket in Infisical
- [ ] Store numbers: Google answered 403 right after the permission was given (it may take a day) - does the 09:18 import read both stores by 2026-12-16? Then compare one day with both consoles
- [x] iOS launch day 2026-12-14: `APP_PUBLIC_SINCE_IOS` on lily, the iPhone link leads to the App Store, buttons on the Puzzle Tracker App page
- [x] Android launch day 2026-12-17: `APP_PUBLIC_SINCE_ANDROID` + `STREAK_WIDGET_PUBLIC=1` + `STORE_BILLING_DISCOUNTS_ANDROID` on lily, `/get-app` leads to Google Play
- [ ] Android: one test purchase with a percentage voucher (sold since 2026-12-17, none checked yet)
- [ ] "Puzzle Tracker" in the App Store search: our place in us, gb, cz, de once a week (2026-12-14, release day: cz 58th, others not in the list yet); App Store 1.1.0 carries the new names
- [ ] Once App Analytics has data: `APP_STORE_PROVIDER_TOKEN` (App Store Connect → App Analytics → Campaigns)
- [ ] 28 days after launch: is "Before and after the app" filled, do the numbers make sense?

## Dark theme (tester idea, Jan 2026-12-12; in the apps from 1.4.0, Jan 2026-12-27)

- [x] A dark theme on purpose, web + both apps, following the system setting (`prefers-color-scheme`; Android "Dark theme", iOS Appearance). Some iPhone players already get an accidental one through Smart Invert / high contrast. Plan per platform: the shells' bars and the Android drawer, the site's `--cz-*` colours and white cards with shadows, charts, puzzle pictures and the e-mail PNGs. Design first, then decide whether it needs a manual switch
- [ ] After the colours got their names by job (`docs/design-system/colours-by-job.md`): the places in `tests/colours-left-for-a-person.json`,
  and what reads a grey while the page runs (`var(--cz-gray-…)`, `var(--cz-white)` in styles and templates)
- [ ] When no app with coral bars is left (those that send `appearance` without `appearance-purple`): `dark-coral.scss`, its entry, `DarkSheet` and
  the second word go, and with them the `!default` and the `@if` in `dark.scss` ([dark.md](design-system/dark.md#two-dark-sheets))

## Apps - memory, idle cost and the live stream (`docs/features/mobile-apps/performance.md`, 2026-12-12)

- [ ] Events page (`/events`) in the Android app: parts of the list stay blank or are drawn twice after a jump far down (seen 2026-12-14 on the
  emulator, WebView 133; logcat "tile memory limits exceeded, some content may not draw", the page itself is correct). Check on a real phone;
  suspects: one drawing layer per row in a list of hundreds (`_event-parts.scss`), the blur in `_events-page.scss`.
- [ ] Pause the live stream in hidden tabs (4 of 5 WebViews keep a Mercure connection and its ~40 s heartbeat) - only
  with a replay of what was missed (`lastEventID` on reopen; check that the production hub keeps history) or a refresh
  of every page with a live part when shown again (the chat page is not refreshed today)
- [ ] Measure on a real iPhone and Android phone (Safari Web Inspector / chrome://inspect): heap and nodes over a
  session of visits, idle CPU of Events and Recent activity - headless Chromium on a Mac was the only measurement
- [ ] The Christmas voucher modal's snow animates `top` (layout every frame while open) - `transform` if it comes back
- [ ] First real reports of IOS-3 / ANDROID-3 after this ships: still only background reclaim?

## Online venue - live video on RealtimeKit (`docs/features/online-competitions/venue.md` §2.6, branch `venue-video`, 2026-12-17)

- [ ] Push the hall's voices list to connected pages (`session.setVoices()`) - today a page reads it with its key only.
- [ ] A ban button in the control room (`online_live_video_ban` exists; `failed` > 0 = say that they may still be in the
  room and offer it again) and a text for a banned participant's page.
- [ ] Walk the console, the studio and the watch page in a browser against a RealtimeKit test app (only the adapter was). In the
      same walk read every request to `*.realtime.cloudflare.com`: no name, no personal link (venue.md §2.7).
- [ ] Every new version of `@cloudflare/realtimekit`: check again that its log sender stays off and what its statistics carry
      (venue.md §2.7; `OnlineRealtimeKitSdkScriptTest` fails until its version is changed on purpose), and measure
      the layers again (§2.1 "Layers": our calls inside the SDK; the build stops when they no longer fit).
- [x] lily.srv: the daily cron of `myspeedpuzzling:prune-live-video-people` runs on production and the sandbox (does nothing
  while `REALTIMEKIT_*` is empty). With production's keys the messenger consumer needs `REALTIMEKIT_*` too (deleted events, a
  removal that is tried again: `RetryLiveVideoRemoval`).
- [ ] The cache pools' Redis connection (`cache.app`, framework config) is given up for good after a longer silence of the
  cache Redis, like redis-state's was (`LostRedisConnections` covers redis-state and the rate limits): each FrankenPHP
  worker then runs without its cache until it is restarted. Measured for redis-state on 2026-12-20.
- [x] `venue-devices`: "Use only this device" moves the camera - it should also end the studio key of the old device, which
      otherwise stays "On air" in the studio (browser walk of #1014, 2026-12-18). Built 2026-12-21 (`StudioGuestTakenOver`).
- [ ] `venue-studio`: buttons for "Remove from video" and "Let speak" in the studio itself - the lounge's Moderation page
      has them since F1 (`venue-lounge-voices`).
- [ ] One release after `venue-names`: drop `live_video_member.name_hash` (written with a constant, read by nobody).
- [ ] Production: its own RealtimeKit app, `REALTIMEKIT_*` only with the privacy texts (#1006), then
  `myspeedpuzzling:live-video:roles` and a check with two devices - `live-video-operations.md` §4 "The switch on
  production". The sandbox has its app and keys.
- [x] A host whose page is gone leaves a guest alone in the studio: ended after 3 minutes (2026-12-21,
  `StudioGuestsLeftAlone`, venue.md §2.6 "A host who is gone")

## Online venue - live results (`docs/features/online-competitions/venue-parts.md` §2 "As built: live results and publishing", 2026-12-18)
- [ ] RealtimeKit: a camera of the control room appears only once `people` names it - `console_video.js` `roomChanged()`
      keeps entries with a participant id, and a RealtimeKit number carries none until the answer came. To place it at once: keep unnamed entries by video identity, let `console_grid.js` draw them as
      "Unnamed camera" tiles after the list (no studio, spotlight or paging by id) and merge each into its participant's
      tile when `people` names it. Larger than this pull request (the grid, its order and paging are by participant id).
- [ ] Live results per division (the board ranks the whole round today).
- [ ] The puzzler's page has no words for a Done held by a wrong phone clock (`OnlineWaitsForHost::CLOCK`): the board shows
      "waiting for the host", the page keeps "saved" - a text of its own beside `late.waiting` and `waitsForPictures`.
- [ ] A Done on a clock never synced (`clock_unsure` without seconds, `docs/features/online-competitions/ready-step.md`)
      is never confirmed by itself, but `OnlineWaitsForHost` does not know it (it reads finish events only, no `rtt_ms`
      nor the device's ready): the board says "just now", the page "saved", until a host decides. Fold it in.
- [ ] A paired device's "Not complete" after the other device's Done is never recorded by itself (the automatic tap is
      none), but the board shows that finish "just now" with a place until the pieces or a host decide - the board does
      not know the pairing (`OnlineDevicePairs`); fold it into `OnlineWaitsForHost` when it does.
- [ ] `CompetitionRound::fillMinutesLimitFromResult()` gives a limit to a round without one and plans nothing - harmless
      while online timing needs a limit; plan the safety net there too if that ever changes.
- [ ] The offline Finished on the board (§2 "Open question for the board panel") - Jan to decide.
- [ ] Move the "Live results" switch to "Get ready" once that screen is built.
- [ ] Browser walk of the board on a phone and a computer, both stream states, before merge.

## Online timing - everybody starts at the same instant (`docs/features/online-competitions/start-precision.md`, 2026-12-16)

- [ ] Jan decides: while a round a person is not entered in runs, their page stays on it, so they can't get ready for their
  own round until its countdown begins. Show their own waiting round instead?
- [ ] No automated test covers the pages' wiring (the press sent as `clicked_at`, a heartbeat's clock adopted behind a
  silent stream) - only the sandbox measurement did.
- [ ] Real phones, and a load run of 150 phones on one address: the burst at GO against the edge's limit is calculated only.
- [ ] A page left open after its round beats every 3 s while the event has another online round, even a finished one - the
  state could say whether another start may come.

## Online timing - links from a page view, automatic results' "entered by" (`docs/features/online-competitions/join-link.md` "As built: no links from a page view, automatic results entered by nobody", 2026-12-12)

- [ ] Production, ask Jan first: join-link partners (typed in or picked) who got a personal link when the organiser
  opened the links page before 2026-12-12 still hold it - their team's compete page says "Any of you can open your
  own link". Count them (`source = 'join_link'`, `online_token IS NOT NULL`, a non-captain member of a team, no
  `online_entry` on their row) and, if Jan agrees, clear those tokens (nothing competed through them).
- [ ] Optional backfill, ask Jan first: `result_entered_by_id` of automatic online results written before 2026-12-12
  still names the organiser who turned online timing on. Every reader already shows them as "Automatic (online)"
  (`OnlineAutomaticResult`), so a backfill (set it NULL where the rule holds) is only for tidiness.
- [ ] The participant claim links have the same GET-that-writes pattern: opening the claim links page / its CSV /
  claim slips dispatches `GenerateParticipantClaimTokens` (`ParticipantClaimLinkList`). Same fix as the personal links
  (give them at the add, plus an explicit "Create the missing claim links").

## Comparison launcher out of the way (`docs/features/player-comparison.md` "Launcher out of the way", 2026-12-12)

- [ ] Walk it on a real Android phone (3-button and gesture navigation) and an iPhone: the pill 12 px above the tab bar, slips away on scroll down, aside tab + back, remembered across tabs; the web on a phone and a desktop
- [ ] The `is-android-app` workaround of the launcher can go once no Android build up to 1473 is in use; the shell passes no bottom inset since 2026-12-16 (android-quality.md "The bottom inset")
- [ ] Confirm the inferred cause with a probe page (`env(safe-area-inset-bottom)` printed) on a 3-button-navigation phone

## Pair/team model v3 - v2 corrected by explicit terms, side by side (`docs/features/pair-team-predictions/README.md` "Model v3", 2026-12-13)

- [ ] Production: deploy; run `myspeedpuzzling:fit-group-prediction-model` by hand once (same command as the cron, `SENTRY_DSN=`) - the v3 first fill writes ~84k `group` rows of model_version 3 (reconstructed); note seconds, `resident_peak_mb`, `v3_correction_*` in the summary.
- [ ] Check the rows: `SELECT model_version, source, count(*) FROM solving_time_prediction WHERE predictor = 'group' GROUP BY 1, 2` (v3 ≈ v2's count, no `group_baseline` of version 3) and that `group_shown` / the puzzle page still read v2 (`group_prediction_fit` row 2 untouched, forward state version 2).
- [ ] Evaluate on a fresh copy: `evaluate-group-predictions --fit-before=2026-09-01,2026-10-01 --v3-ablation --compare`, and after two weeks the paired live comparison of the v3 and v2 `group` rows (`myspeedpuzzling:evaluate-prediction-candidate --candidate=group:3 --reference=group:2`) before any flip - flip rule in the README (proposed, Jan decides).

## Pair/team predictions - Insights "How you do together" + methodology (`docs/features/pair-team-predictions/README.md` "As built (step 6)", 2026-12-12)

- [ ] Methodology: quote the share of pair/team results inside the "likely" windows only once live `group_shown` rows confirm them (STATUS.md "Gate verdict") - the section says "will be shown once enough real results are in" until then.
- [ ] Synergy list ignores the page's period / pieces filters (the note says so); decide whether a filtered synergy is wanted (it would need the faded sums per filter - not stored).
- [ ] Watch the first week on production: how many members see a number (≥ 5 compared results, known paces) vs "Not sure yet" / "No solo pace"; the 3 % "as expected" band and the "early read" (< κ) wording.

## Solo repeats v8 - skill change and forgetting (`docs/features/puzzle-intelligence/README.md` "Candidate v8", 2026-12-12)

- [x] After the deploy: `myspeedpuzzling:fit-candidate-prediction-model` (its fit then carries `repeat_skill`), then
  `myspeedpuzzling:backfill-solving-time-predictions` until it lists nobody (the v8 rows of every repeat) - done 2026-12-12: fit 138 s
  (98,316 repeats), backfill 42 min over 2,669 players, 175,867 v8 rows, no shown prediction changed
- [x] Decide the flip to `PREDICTION_SHOWN_MODEL=v8` (Jan) - Jan: yes, 2026-12-12 (lily 533fec4): repeats' error -13 %, but the 1-2 year 50 % window holds only
  44-45 % and the median bias is ~0.5 points higher (README "Candidate v8", the misses)
- [ ] Two weeks after the deploy: the paired live comparison of the `candidate` v8 and v7 rows on the repeats solved
  since (both written live for every add, predicted before it happened) - keep v8 or flip back to v7
- [x] v9 candidate repeat terms from the AI residual lab - built as candidate v9, section "Solo repeats v9" below
- [ ] The pair/team own-repeat = earlier time × 0.90 has the same flaw (no skill change / forgetting); test the same
  term on the group model

## v12 - the player's own record (`docs/features/puzzle-intelligence/README.md` "Candidate v12", 2026-12-15)

Shown on production since 2026-12-15 18:23 (lily 45760bb, after #886). Roll back with `PREDICTION_SHOWN_MODEL=v11` only.

- [x] The fit by hand, then the backfill of the v12 rows - done 2026-12-15: fit 3 min, backfill 6.5 min, 475,807 times of 5,520
  players, none failed
- [ ] Around 2026-12-29: v12 against v11 / v7 on live rows: repeats 60+ days after the puzzle, ranges after a break from puzzling
- [x] `PREDICTION_SHOWN_MODEL=v12` with the card's line about a break from puzzling (`recap_prediction.away.*`) - shown under Jan's
  standing go-ahead to deliver improvements
- [ ] Around 2027-04: players who are almost never slower on a second try, on live v12 rows (10-gap-experiments.md E13)
- [x] The direction-split "usual change" term on the other repeats (E13) - tested in E14, part of candidate v13
- [x] Show players the model's record with them - the dots inside "Why?" since 2026-12-15 (prediction-feel.md, decision 14)

## v13 - how a player's times usually change (`docs/features/puzzle-intelligence/README.md` "Candidate v13", 2026-12-15)

Shown since 2026-12-15 22:39 (lily adc67b5). Roll back to `v12` by the setting only, never by an older image.

- [x] The fit by hand, then the backfill of the v13 rows (prediction-history.md "Production run for v13")
- [ ] Around 2026-12-29: v13 against v12 on live rows; hard puzzles (difficulty 1.4+) again, E14's term E; repeats after 6-9 and 10+ solves
- [ ] Walk the puzzle page, a list and the recap card (with a break, too) at `v13` in a browser
- [x] `PREDICTION_SHOWN_MODEL=v13` - under Jan's standing go-ahead

## Solo repeats v11 - terms per gap group (`docs/features/puzzle-intelligence/README.md` "Candidate v11", 2026-12-15)

Shown 2026-12-15 15:44 to 18:23 (lily a36891e), now v12's base and its rollback. Production steps: prediction-history.md "Production run for v11".

- [x] The candidate's fit by hand (`repeat_refinement`), right after the deploy
- [x] The backfill of the v11 rows (~177,000), before a cron picks it up
- [ ] v11 against v10 on live repeats, above all several close solves followed by a break of 3-12 months
- [x] Jan decides about `PREDICTION_SHOWN_MODEL=v11`
- [ ] The fit's `memory_peak_mb` covers only what follows the last step (`CandidateFitProgress::lap()` resets the counter): make it the run's peak

## Solo repeats v10 - each player's own bias and after-break miss (`docs/features/puzzle-intelligence/README.md` "Candidate v10", 2026-12-15)

Shown 2026-12-15 until 15:44 (lily 295f522), now v11's base. Production steps: prediction-history.md "Production run for v10".

- [x] The candidate's fit by hand: bias +0.186, long +0.183; `memory_peak_mb` 334 (only the end of the run, not its peak), the v10 correction 11 s, the stored fit 23.6 kB
- [x] The backfill of the v10 rows - the 07:34 cron run wrote them all (176,767 rows, 86 minutes)
- [x] `PREDICTION_SHOWN_MODEL=v10` on every service (Jan asked for model improvements to go live, 2026-12-15)
- [ ] Check one new repeat's stored version (12 now) and its recap card
- [ ] Around 2026-12-29: v10 against v9 on the repeats added since, long breaks apart
- [ ] The remaining headroom after breaks (the flexible model's −5 %, 10-gap-experiments.md E9)

## Solo repeats v9 - v8 corrected by explicit terms (`docs/features/puzzle-intelligence/README.md` "Candidate v9", 2026-12-12)

Shown 2026-12-12 evening to 2026-12-15. Production steps (prediction-history.md "Production run for v9"):

- [x] After the deploy: `myspeedpuzzling:fit-candidate-prediction-model` by hand (2026-12-12: 143 s, peak 334 MB, terms as on the copy)
- [x] Evaluate on a scratch copy, two cuts (2026-12-12: −1.5 / −1.2 %, 2 years+ worse → the long-gap fade, then −1.5 / −1.4 % with 2 years+ = v8; every part helps on both cuts, recency neutral) (`--fit-before=2026-09-01` and `2026-10-01`): `evaluate-predictions --candidate`
  ("Repeats: v9 against v8") and `--ablation=v9_bucket,v9_attempts,v9_days,v9_volume,v9_brand,v9_recency`; a part without a
  gain on both cuts goes to `CandidateFeatures::NOT_KEPT` (`v9_days` first: collinear with v8's gap term); flat vs decayed
  weights from the `v9_recency` row
- [x] `myspeedpuzzling:backfill-solving-time-predictions` until it lists nobody (the v9 rows of every past repeat) - after the fade's deploy: refit (143.5 s / 342 MB), then `--recompute-reconstructed`: 7,430 players, 409,029 times, 0 failed (2026-12-13)
- [x] Decide the flip to `PREDICTION_SHOWN_MODEL=v9` (Jan) - Jan: yes, 2026-12-12 (lily e538b8a) after the long-gap fade:
  beats v8 on both cuts (−1.5 / −1.4 %), no gap bucket worse, windows 49 / 80
- [ ] Two weeks after: the paired live comparison of the `candidate` v9 and v8 rows on the repeats solved since

## Apps - Q&A and comments device walk fixes (`docs/features/mobile-apps/keyboard.md` "2026-12-12", phase-5 "As built: the done state on a fresh Home", 2026-12-12)

- [x] Device re-check 2026-12-12 (iOS 27.2 simulator + Android 36 emulator, local dev at e7b46cd06): iOS composers, edit, answer, ask and tip clear the accessory bar (18-39 pt, no spacer left); the done line after answering + Back (both); the bell's Q&A row opens from its text (both); Android keeps the keyboard up after Post with the composer in view
- [x] iOS: keep the keyboard up after posting a comment - `keep()` counted the iOS pan twice (`visualViewport.offsetTop` on top of boxes already measured from the panned top); fixed 2026-12-19, web only (keyboard.md "After Post")
- [x] Next app build (Android): the bell's badge no longer cut by the screen's edge (`ToolbarBadge` toolbar offset; #787, #811, walked on the emulator, in the apps since then)
- [x] iOS: the result detail's web modal scrolled its ✕ off the top while typing - every web modal is sized to what is left above the keyboard (keyboard.md "Sheets above the keyboard", 2026-12-15)
- [ ] iOS 26: in the New gallery sheet the keyboard bar's ↑ no longer goes from the description to the title (it did before the sheets were sized to the keyboard; keyboard.md "What it costs")
- [ ] iOS, pickers (keyboard.md "Seen on the add form", 2026-12-25), not checked yet: iOS 27.2, a real iPhone, the Android app itself, the add form's event and collection pickers
- [ ] Autofocus cannot raise the keyboard in either app (platform limit, keyboard.md) - only revisit with a bridge component if players ask
- [ ] Device walk, both apps: a refused organiser form comes back with the focus in its first wrong field - does the keyboard open by itself, and are the field and the message then still seen (`assets/first_wrong_field.js`)

## Pair/team predictions - frozen prediction on add + recap card (`docs/features/pair-team-predictions/README.md` "As built (step 3)", 2026-12-12)

- [ ] After a week live: count `group_shown` rows per day vs pair/team adds solved today/yesterday (expect most; the
  gaps = no member with a pace, secret puzzles, blocks between members) and grep Sentry for "Could not predict an added
  pair/team time" (should be zero)
- [ ] Live v2 hit rates of `group_shown` rows (`evaluate-prediction-candidate` with `group_shown:2`) before any "1 in 2" is
  quoted on the recap or the methodology page (gate verdict after step 1)
- [ ] Decide whether the result detail (`puzzle_result_detail`) shows predictions at all - solo shows none there today, so
  step 3 kept parity (recap only)

## Personal home-screen widget (`docs/features/mobile-apps/widget.md` "Personal widget", 2026-12-12)

- [ ] Walk it on an Android phone with a real signed-in page (the emulator walk of 2026-12-12 used an injected token:
  placement, Back, modes, sizes, Reconfigure and the tap are done): the token arrives from a page, sign out in the app
  (personal widgets ask to sign in within seconds), sign in as another account (no numbers of the first one), airplane
  mode (last numbers stay), dark mode
- [x] iOS: the player's own numbers - the "My puzzling" widget (1.1.0, widget.md "My puzzling on iOS"; a shared Keychain
  group, no App Group needed)
- [x] iOS: "Puzzlers I follow" as a widget (app 1.3.0, widget.md "Puzzlers I follow on iOS")
- [ ] iOS, first TestFlight build with "My puzzling": both entitlements list the shared Keychain group (widget.md "My
  puzzling on iOS") and the widget shows the numbers on a real iPhone, also after an update over 1.0.0
- [ ] After a week live: count `me_v1.json` requests and 401s in Loki (a high 401 share = tokens dropped too often)
- [ ] My puzzling (2026-12-15, widget.md "My puzzling"), Android built for 1.1.0: the same walk on a real phone with a
  release build - place it, Reconfigure, the upgrade from 1.0.0 with a widget placed, one night offline

## Insights - fair comparisons (`docs/features/insights/computation.md` §5 and §4c.5, 2026-12-12)

- [ ] The puzzle median every ratio divides by (`puzzle_statistics.median_time_solo`) holds repeat times too, so a
      puzzle many people repeat looks easier than it is (a first try there reads slower than it was). A stored first-try solo median would be the cleaner yardstick - schema change + the
      statistics recalculation; measure how many puzzles it moves first.
- [ ] Measure the improvement frame's "on an average puzzle" line on production (the largest pace histories) and note
      it in computation.md §4c table.
- [ ] A tester asked for an "only puzzles used at a competition" filter on the curve - the average-puzzle line answers
      the difficulty skew; revisit if more players ask.

## Pair and team estimates - UI (`docs/features/pair-team-predictions/README.md` "As built: steps 4-5", PR #760, 2026-12-11)

- [ ] Somebody in no pair or team yet sees no "Estimates for" on the lists: after "Choose people…" on a puzzle's page, offer to
      use the same people for the lists
- [ ] Puzzle page, a team of three or more: the card's head cuts the names ("with Alexandra Wintersberger-La…"), the last ones are
      not named at all; let it take two lines, as "Estimates for" on the lists does
- [ ] "Choose people…", several people ticked: the sheet is scrolled by the lines their chips took; back to its top when somebody
      starts to type in the search field
- [ ] On a real Android phone: the system's Back from "Choose people…" and from "Show all your pairs and teams" leads to the list
      first, a second Back closes the sheet; the same in the puzzle page's sheet
- [ ] Walk the chooser and "Estimates for" in the real apps (iOS medium-detent sheet, Android modal sheet, the
      `replace` visit from a sheet row and the 303 to `/refresh_historical_location`) - only emulated user agents so far
- [ ] Look at the card and the chooser with real estimates (a v2 fit + its forward state) - walked only with the
      test fake so far

## Pair/team predictions - forward path (`docs/features/puzzle-intelligence/README.md` "the forward path", step 2, 2026-12-12)

- [ ] After the deploy: run `fit-group-prediction-model` once by hand (1G, `SENTRY_DSN=`) so the forward state tables
  are filled before step 4 reads them (until then every estimate is missing: the statement needs the fit's state)
- [ ] Production check of `check-group-forward-parity` after the first nightly run (expect 0 above 1e-6 apart from a
  difficulty the 15-minute batch moved), and the statement's time for 50 puzzles and for 8 line-ups on lily (dev
  copy: 3.7 ms / 4.4 ms median, 18.5 ms for 50 on a loaded host)
- [ ] Re-measure the daily job's wall time on a quiet host or on lily (the dev copy's runs were on a host with load
  10-19: 114-214 s; in one process the fit costs +3-12 % and the replay ×1.3-2 against main's code)
- [ ] Decide the first-try rule (open question in the step 2 PR): the forward path says "first" when no member has any
  result of the puzzle; the stored flag disagrees on 575 first tries (somebody knew) and 6,057 repeats (nobody had
  logged it) of 68k predictable results
- [ ] Puzzle Picker's time budget with a line-up (`GetPuzzlePickerSuggestions::budgetPredictionSql()`, #760): the
  estimate is PHP (`predictRow()`), so the budget filter needs either a two-phase pick (candidates → one forward
  statement → filter in PHP) or a per-line-up constants table in SQL - never a second calculator

## Search-query log (`docs/features/search-query-log.md`, 2026-12-11)

- [x] lily.srv cron `29 3 * * *` `myspeedpuzzling:prune-search-query-log` (lily.srv 10d8392, 2026-12-12; 03:47 was taken)
- [x] Privacy policy §12 + §16 name the search log (and the copies for our own models), 6 locales, 2026-12-13; store answers
  in `docs/features/mobile-apps/store/privacy-answers.md` "Audit before the iOS submission"
- [ ] Set the two console rows of that audit (S1): Apple App Privacy "Search History" (Analytics, not linked), Play Data
  safety "In-app search history"
- [ ] myspeedpuzzling/ai keeps monthly snapshots for 12 months - searches past their 90 days and rows of deleted accounts
  (internal ids) included; the privacy policy says so. Shorter retention (e.g. the 14 daily ones only) = shorten the policy too

## Hidden results P1 (`docs/features/hidden-results.md` §15, 2026-12-11)

- [x] lily cron `4-59/15 * * * *` `myspeedpuzzling:release-hidden-results` (lily.srv f6de5e2, 2026-12-12; 9-59/15 was taken)
- [x] Browser walk on the web (2026-12-12): switch on/off (off = the normal add), a round, a set time + zone, a refused submit (422 keeps everything), Change time (round → set time), Show now (released with the stored id, bell row)
- [x] Delete walked on the web (2026-12-12, P4 walk): the row goes, no result, no tombstone
- [ ] Still to walk: a photo + photos 2-5, a pair (co-puzzler read-only row), and the iOS / Android shells
- [x] P2 API v1 (§4, §16) - built 2026-12-12
- [x] P3 secret puzzles (§8) - built 2026-12-12
- [x] P4 owner polish (§17, 2026-12-12): "My attempts" row on the puzzle page + "Edit" of a waiting result's values (web)
- [ ] PATCH /me/hidden-results/{id}: change the values too (P4 did the web)
- [x] P4 walked on the web (2026-12-12, desktop + 390 px): the owner's "My attempts" row (badge, "Your best time stays faster" → after an edit "Would be #2 of 4"), the Edit page of a finished result, a refused edit (too fast: 422 keeps what was typed), saved edit (303 + flash, profile + puzzle page updated)
- [ ] Still to walk for P4: the co-puzzler's read-only row, editing an unfinished and a relax result, the iOS / Android shells
- [x] Decided (P4, Jan 2026-12-12): every action from the puzzle page's row comes back to the puzzle page; Show now and Delete ask first everywhere (§17)
- [x] Decided (P4 x P3, Jan 2026-12-12): an organiser's waiting result of a still-secret round puzzle stays in the block only, no "My attempts" row
- [x] Decided (P2, Jan 2026-12-12): a hidden create without an Idempotency-Key sent twice makes two waiting rows - accepted (§16)
- [ ] P3: walk it in a browser - an organiser's secret round puzzle: the offer, save hidden with "When the round starts", the badge, Show now, release after "Reveal now" (also `/save-stopwatch/{id}` and the apps)
- [x] P3 + P2: API v1 saves a secret puzzle's result hidden for its organisers (404 for anybody else); the list tells `waits_for_reveal` / `reveals_at`, never on a masked row (`HiddenResultResponse::fromRow`)
- [ ] Decide: extras that could not be replayed at the release are only logged - tell the owner?
- [ ] Decide: `SolvingTimeIdReused` at the release drops the row (another entry of the same player holds the id)

## Filtering by own fields (`docs/features/own-field-filters.md`, 2026-12-11)

- [ ] Walk My data, the own profile's filters ("My fields" in their sheet) and the statistics "My fields" card in the iOS and Android apps
- [x] Reply to Riley (F266) once deployed - drafted as MSP #630, Jan sends
- [ ] Profile list: number / date ranges if anybody asks (today only the counted kinds, the rest via the link to My data)

## First tries and duplicates - results on another tab (`docs/features/first-try-integrity.md`, 2026-12-11)

- [ ] Puzzle page "My attempts": say when the viewer also has results of the puzzle on another tab (e.g. on Solo:
  "Also 1× in a team, relax, 17 Jan 2025 → Team") - a player looked for her team result without a time under her
  solo time and did not find it (mail of 2026-12-10). The review page and the form now name and link it.
- [ ] "Which one was your first try?" sends its answer to an address with the puzzle's id, also for a secret puzzle (only
  somebody who solved it sees the form) - address the conflict by one of its results instead, if it ever matters
- [ ] A result's own pages still lead to a puzzle whose picture is kept secret (`hide_image_until`): `/result/{id}` links it from the
  picture's box and the name, and its id stands in the canonical and Back addresses (`puzzle_result/_puzzle`, `detail`);
  `/time-added/{id}` links it from the name and "What next" (`result_page/_hero`, `_next`). Neither shows the picture, and the
  puzzle page hides it by itself. "Check your results" links only the kept result.

## Player statistics (`docs/features/player-statistics.md`, 2026-12-11)

- [ ] The apps: the filters as a native sheet (today the in-page Bootstrap sheet, fullscreen on phones) - part of
      "Modals and sheets: one approach per kind of screen" below
- [ ] Compare filter from D5 (members: this period next to another one or another line-up) - agreed 2026-12-11, not built
- [ ] Known to the year only: the Statistics tile for January and the apps' widget count it, the Me page does not (date ranges read the
      stored first day, `docs/features/data-import/date-precision.md` "Counting")
- [ ] Remove `statistics_page_is_new()` (three uses) and `insights_page_is_new()` (four uses), i.e. `NewPageBadgeTwigExtension`, after 2027-01-11

## Modals and sheets: one approach per kind of screen (Jan 2026-12-12)

The same kind of screen is built several ways today (in-page Bootstrap modals, `modal-frame` Turbo Frame modals,
fullscreen-on-phone sheets, native sheets in the apps via path configuration, popovers, bottom sheets). Go through
every modal and sheet on the site and in the apps and unify:
- [ ] Inventory every modal/sheet/popover (template, how it opens, web vs iOS vs Android look, what it holds: filters,
      a picker, a form, a confirm, info)
- [ ] One pattern per kind (filters sheet, picker/chooser, small form, confirm, info/"why?"), per platform: web modal or
      bottom sheet, iOS native sheet (medium/large detent), Android Material bottom sheet / full-screen dialog
- [ ] Filter sheets as native sheets in the apps everywhere (statistics, Insights, comparison, records, puzzle search,
      marketplace...) - their own routes like `players_scope`, a native modal in `NativePathConfiguration`
- [ ] Migrate the outliers, then write the rules into `.claude/rules/frontend.md` + `mobile-apps.md` so new screens follow them

## Date fields: the device's picker on phones, our calendar with a mouse (#809, 2026-12-12, `.claude/rules/frontend.md`)

- [ ] Walk the real pickers in the shells (iOS + Android builds) and on a phone browser: the add form's date, "Don't show
      this result yet" (date + time, earliest allowed), statistics / Insights / profile results ranges after a change
      (box rebuilt, still the device input), organiser round start (seconds) and the event wizard's day / time fields.
      Only Selenium iPhone emulation was walked before the merge.
- [ ] Decide if an iPad (desktop user agent, so the calendar today) should get the device picker too

## Apps - Android navigation drawer + shared axis (`docs/features/mobile-apps/native-chrome.md` "Navigation drawer and screen transitions", 2026-12-11)

- [ ] Walk the drawer on a device with a dev server on this branch: the real `.native-menu-drawer` markup, the current page marked, the ripple, the tile still marked after a language switch (`?under=`), a signed-in player (the emulator walks used main's server: injected CSS, and signed-in pages failed on main's pending dev migrations)
- [ ] Sign-in / sign-out start-over and profile sub-tab replaces with the new motion (unit-tested only: replace has no motion, clear_all is untouched)
- [ ] Back with "Remove animations" on an API 33 device (the drawer then cancels at once instead of the sheet's scroller slide; walked on API 36 only)
- [ ] Same-URL visit, then Back: the replacement screen keeps its Back motion (settled from Hotwire 1.4.1's sources, not walked)
- [ ] RTL on a device (the forced-RTL developer setting needs a reboot)
- [ ] TalkBack: the drawer is announced by the page's title, ☰ as "Open navigation menu" (the emulator image has no TalkBack)
- [ ] Predictive back preview for pushed screens: Hotwire's activity Back callback takes no progress - needs a Hotwire Native Android change (or our own callback driving the fragment transition)

## Gift vouchers (`docs/features/gift-vouchers.md`, 2026-12-09)

- [ ] Sandbox: run `myspeedpuzzling:stripe:sync-gift-voucher-prices`, add the 4 events to the sandbox webhook, buy (card + SEPA), refund, dispute
- [x] Production 2026-12-10: prices created (`price_1Ukut…`, product tax code copied), webhook `we_1TsUZOAR0XvmV1UJe0FZNKpe` now 11 events; live Checkout sessions (EUR for a CZK subscriber, CZK) created through `GiftVoucherCheckout` and expired
- [x] Jan buys one voucher on production (2026-12-10, works; refund in the Dashboard still untried)
- [x] Admin: `/admin/vouchers` filters All / Bought / Issued, a bought row shows price per voucher, buyer, date, refund; revoked ones sit under "Expired / revoked" (2026-12-10)
- [ ] Note which invoice events a gift purchase emits (CZK subscriber paying EUR verified on production 2026-12-10)
- [x] Announcement modal released: `GIFT_VOUCHER_ANNOUNCEMENT=everyone` on production (Jan 2026-12-10, after the sandbox check with the Christmas header)
- [x] Switch `GIFT_VOUCHER_ANNOUNCEMENT` removed (2026-12-10): the rule asks only the season
- [ ] Maybe: a gift announcement for Mother's/Father's day (a new `AnnouncementModal` case - each case is once per player ever)
- [x] Santa Claus achievement backfill on production (2026-12-10, after the #736 deploy): 3 purchases → 3 badges, unrevealed, dated at the payment

## Apps - crash and freeze reporting (#707, #708, `docs/features/mobile-apps/keyboard.md` §2, 2026-12-09)
- [x] `RouteWhenReady` (#707, closed 2026-12-10) in the closed test since build 1327; a recurrence would show in
  Sentry `android` / Play vitals
- [x] Reported upstream: hotwired/hotwire-native-android#230 (2026-12-10; also the blank restored tab) - when a release
  fixes it, drop `RouteWhenReady` / `WebViewHandOver` after a walk of the restore steps (keyboard.md §2)
- [x] Sentry in both shells + stuck-screen watchdog (#708, `docs/features/mobile-apps/crash-reporting.md`) - Android
  #711 (build 1338), iOS #712 + #720 (TestFlight build 1306, 2026-12-10)
- [x] Store privacy answers C11 (Apple Crash Data) + C12 (Play Crash logs, sent for review) and Sentry "Prevent storing
  of IP addresses" - 2026-12-09
- [ ] First real reports from 1338 / the TestFlight build: Android frames deobfuscated (R8 mapping uploaded), iOS frames
  symbolicated (dSYMs uploaded by the TestFlight 1302 run), release + environment right, `user` = installation id only, `user.geo` null
- [ ] Not verified yet: Android ANR end to end, iOS watchdog / out-of-memory terminations (need real devices)
- [x] iOS: App Store Connect warned "Upload Symbols Failed … no dSYM for Sentry.framework" (TestFlight 1302) - fixed
  by the `Sentry-Dynamic` product, which ships its dSYM (crash-reporting.md "As built", iOS)
- [x] "Page does not scroll" (tester reports 2026-12-09/10, crash-reporting.md "Page does not scroll"): a picture
  viewer left open when its page went kept `html.lg-on` on the tab's document - fixed in the web code (all platforms),
  Android signal `DeadScroll` added (needs a new build)
- [ ] After the web fix deploys: ask the two testers whether the page still freezes; after the next Android build, look
  for `Page does not scroll` in Sentry `android` (a report means another lock: its tags say page-made or shell-made)
- [ ] With the next Android change: `DeadScroll.kt` still asks for the class `ev-sheet-open`, which no page has any more
  (that window is an ordinary `.modal`): the line can go

## Home feed (`docs/features/home-feed/phase-2-feed.md`, 2026-12-09)

- [ ] On a phone "Show more" is as wide as its words; every other "Show more" is as wide as its list (`.show-more-button`)
- [ ] After the deploy (Claude): the prune crontab line on lily (`47 3 * * *`; no system-cards cron in v1), then
  `myspeedpuzzling:feed:backfill --days=1` at night (timed), then `--days=30`; read-only `EXPLAIN` of the feed
  statements on production before the flag goes on
- [x] Switch on (Jan): `HOME_FEED=1` after a look as admin on web, iOS and Android - on 2026-12-09, flag removed the
  same day (feature_flags.md "Retired: `HOME_FEED`")
- [ ] Achievements in the feed: `BadgeEarned` with the `announce` flag on `RecalculateBadgesForPlayer` (bulk callers
  `false`), the achievement card + group card, members only, re-dated badges hidden (D4, D-badge) - not built in v1
- [ ] System cards: new puzzles, events this weekend + the "Live now" line, day in numbers, their discovery cards (D10,
  D22) - not built; their Customize switches are not shown until they are
- [ ] Seller group card on the Market chip; busy player over 6 hours (v1: within the hour)
- [x] The beat query: rewritten instead of cached (4-12 ms on production, `ranking.md`); a signed-in viewer's rows are
  read live (Jan 2026-12-09: no feed cache for signed-in players)
- [ ] The round results card's podium (v1: event, round, number of results)
- [ ] Desktop right rail: "This weekend: N events · N online" and "Trending puzzles" (from GetPopularPuzzles' chart),
  each cached 5 min - v1 shows "Today in the community" only
- [ ] Look at the finish photo strip (phones) and grid (desktop) with real photos before the switch-on - the preview had
  no photo files
- [ ] Apps: Android Back returning to All before leaving the tab (overlay bridge), page recycling after ~8 pages, the
  pill as the Home tab's re-tap target (`data-native-tab-retap`, which no page carries now - `NativeContractTest`), a
  settings-version check when the Customize sheet is swiped away (v1: Done reloads Home)
- [ ] Phone web: Customize as a bottom offcanvas instead of the site modal; a no-JS save of the switches
- [ ] "Since" words by the viewer's time zone (last night / this morning) - v1 says "Since your last visit"; the seen
  beacon's 5-minute throttle
- [x] Production measurement of the weights and the 60-120 cards a day (build step 0) - `ranking.md` (replay 82-115)
- [ ] `EXPLAIN` on a synthetic 150k log
- [ ] The shared personal-best SQL builder with `PlayerMomentDetector` and a parity test
- [ ] Me → Settings row "Customize feed" (after the navigation phase #688)
- [ ] The "new achievement released" card; the M3 bottom sheet for Customize on Android if the walk asks for it
- [ ] Big moments (2026-12-23): rows written before the `record_previous` fact have no "faster than the old record", and an
  older slower repeat of a record holder may still be called a record - `myspeedpuzzling:feed:recalculate-places` over
  the days people still scroll to (a production write, Jan decides)
- [ ] Big moments: an 800 px picture preset - a 2x or 3x phone takes the 1200 px file for a picture shown 272 px wide

## Home feed phase 5: puzzle Q&A (`docs/features/home-feed/phase-5-puzzle-qa.md`, 2026-12-10)

- [x] Jan 2026-12-11: guests read tips and answered questions without names (D-guests reversed) - built, phase doc "As built: the guest view"
- [x] The privacy policy section "Questions and tips about puzzles" - live since 2026-12-11 (6 locales, no `/my-questions` named)
- [x] The data download's `puzzle_qa` + `puzzle_qa_helpful` sections (the policy's "part of your data download") - 2026-12-11, docs/features/data-export.md
- [x] Decided 2026-12-12 (Claude, Jan delegated "do it for me"): noindex **stays** on the guest Q&A page and question page - the puzzle page already shows guests the tips and answered questions, so separate indexed pages would only duplicate it; revisit if one puzzle ever has more Q&A than its section shows ("As built: the guest view")
- [ ] Sandbox walk of the routing loop with `FEED_QA=1` (the 8 steps in the plan's "Rollout")
- [ ] Device walk: the native-modal ask / tip forms with the keyboard, swipe down / Back with the draft restored, the pushed question page, Android Back closing ⋯ first, the feed card's done state (step 5) - walked 2026-12-12 (iOS 27.2 simulator + Android 36 emulator); its findings fixed in the section "Apps - Q&A and comments device walk fixes" above, the re-checks listed there; no other bug reported from it
- [x] Step 0 weighted by page views - superseded 2026-12-12: Q&A is live, the week check below counts the real share of questions that hit the nobody line, and the 60 / 120-day window is decided with that
- [x] "Your questions and tips" (`/my-questions`, D-mine) - 2026-12-12, phase doc "As built: Your questions and tips, the private help"
- [x] The `private_profile_help` variant (D-private-help) - 2026-12-12, same section
- [ ] Not built in v1 of the build: the desktop "Ask" in the modal for the question page's composer on iOS Safari (phone web uses the page)
- [x] Android channel `questions` in `PushNotifications.kt` (2026-12-12, default importance like comments; next app build) - `AndroidPushChannelsTest` pins a channel for every push category
- [x] Planned tests not built (phase doc "As built"): `PuzzleQaNotificationsTest`, `GetPuzzleQaTest`, `PuzzleQaPluralsTest`, the `NativePathConfiguration` / push category cases, the push body and report e-mail in `HtmlEscapingCanaryTest`, the secret-puzzle push - built 2026-12-12 (phase doc "The planned tests left out of the build")
- [x] Routing cost: production `EXPLAIN ANALYZE` 2026-12-12 (read-only, empty ask log) on the two most-solved puzzles (6,207 / 6,125 results, 2,115 solvers, 1,474 active): **134-153 ms**, all buffers hit - no pre-limit needed (phase doc "Statement budget")
- [x] The Q&A list's statements: 10 → 8 (the page's own 9 → 7 + Puzzled's layout row), guest 4 → 3 - the open check and the viewer's "solved" ride on the counts statement (2026-12-12, phase doc "Statement budget")
- [ ] Watch after a week (from 2026-12-18): questions a day, answered within 24 h, asks per receiver, fatigue skips, "Stop asking me" switch-offs, reports per entry, tips a day, askers who never opened an answered question (an opt-out e-mail is the first follow-up)
- [x] `FeedSettings::reset()` still turns "Someone was faster than you" back on (pre-existing, ungated - D-reset) - fixed 2026-12-12: Reset keeps every notification-switch kind (`FeedCardKind::isNotificationSwitch()`: `beat_your_time`, `questions`), `tests/Entity/FeedSettingsTest.php`
- [ ] Replies under answers (D-follow-ups), photos in questions (D-question-photos), community moderators removing Q&A (D-moderators) - later, with the numbers

## Home feed phase 4: comments, opt-outs of comments and of applause (`docs/features/home-feed/phase-4-comments.md`, 2026-12-09)
- [x] Live bell (Jan 2026-12-10: "would be awesome to see it in realtime"): the unread count on the reader's own
  Mercure topic after every commit that writes or reads bell rows, the web bell and the apps' top bar badge follow it
  (`docs/features/notifications.md` "Live badge", 2026-12-11)

- [x] Jan 2026-12-10, D-optout-reach + D-pairs: an opt-out only hides comments / applause from the player and stops their
  notifications - their results stay open to others (phase doc "Follow-ups after the merge"); Hidden Puzzler masking
  and admin-only removal kept as built (moderators deferred)
- [x] The remaining questions of PR #716, decided 2026-12-12 (Claude, Jan delegated): D-private-results **kept as built** -
  the allow list may comment, matching Jan's approved proposal ("private profiles only for their allowed people"; the
  computed brief's "nobody" had no user authority); D-retention **kept** - deleted text 30 days for admins, already in the
  live privacy policy
- [x] Privacy policy lines for comments (D-legal): live 2026-12-10 in `privacy_policy.content_v2`, 6 locales, a section
  "Comments on results" (phase doc "Follow-ups after the merge")
- [x] lily crontab: `myspeedpuzzling:prune-deleted-comments` daily at 03:37 (lily f602683, installed 2026-12-10)
- [ ] Device walk of the in-flow composer in the apps' web modal (D-prototype: iOS simulator / Android emulator or
  Jan's phones) - not run in the build
- [x] Build step 0 before the switch-on: production `EXPLAIN`s of every new read (2026-12-10, phase doc "Production
  EXPLAINs and the tests left out"); `socialRowsShown()`'s reader checks bound to `:playerId` (a hashed seq scan of
  `player` otherwise), no index needed
- [ ] After a week on: EXPLAIN the thread, the summaries and the badge again with real `result_comment` /
  `result_reaction` rows (the badge's applause check is a hashed SubPlan over all applause rows)
- [ ] Not built in v1 (phase doc "As built"): the phones' ⋯ action sheet with Android Back (a dropdown everywhere),
  scroll-before-show, "Show N more replies" (all replies render), unsent drafts in `sessionStorage`, the guest summaries
  cache, compact counts over 999, the moderation dashboard's 30-day comment list of a reported player, the "Caption"
  relabel (D-caption) and the `private_profile_help` change
- [x] Docs: the mobile-apps UGC [1.2] checklist - comments and puzzle Q&A added 2026-12-12 (README, App Review notes,
  `store/privacy-answers.md`)
- [x] Tests the plan listed and the build left out (phase doc "Deviations"): `GetResultCommentsTest`, the
  `GetReactableResult` vs `GetPuzzleResultDetail` comparison (`GetReactableResultAgreementTest` - it found brandless
  puzzles, fixed), the moderation dashboard with a reported comment, `EditFeaturesOptionsHandlerTest` null = keep for
  the opt-outs, the `push_comments_*` limiters and the comment rate limits at their limit - written 2026-12-10
- [x] Switch on: `FEED_COMMENTS=1` on production for everybody 2026-12-11 (Jan; lily `0c1fdf1`); the flag removed the
  same day (`feature_flags.md` "Retired") - only the "Hide comments" opt-out stays
- [ ] Unread mark (phase doc "Unread mark (2026-12-11)"): after the deploy, EXPLAIN `summariesFor()` on production
  for a signed-in owner of a busy page (the mark joined by `result_comment_read_unique`, the own-comment `MAX … FILTER`
  by `solving_time_id`) - only checked on synthetic rows in a test database; walk "2 new" in the apps
  (looked at in a render at 320 px 2026-12-11, 6 locales, the beacon clearing the feed card under the modal); the mark is "now", so a comment arriving
  between the render and the beacon (or behind "Show earlier") counts as read - revisit if people miss replies

## Home feed phase 3: reactions, story card, "faster than you" (`docs/features/home-feed/phase-3-reactions-share.md`, 2026-12-09)

- [x] Privacy policy lines for reactions (Jan, D-legal): in `privacy_policy.content_v2`, 6 locales, applause only
  (phase doc "Follow-ups after the merge")
- [x] Remove ♡ "Want it", release 1 (code, 2026-12-09): the kind, the wishlist path, the toggle, `want_only`, the push
  title, the translations; every reader asks for `kind = 'applause'` (phase doc "As built: the post's footer")
- [x] Remove ♡ "Want it", release 2 (2026-12-09): production and the sandbox held no want rows, so no delete; the
  migration `Version20261209211239` drops `result_reaction.puzzle_id` (+ FK and index), with the entity field, the merge
  handler's rewrite and the FK coverage entry
- [x] Switch `FEED_REACTIONS` on for everybody together with phase 4 (comments) - 2026-12-11: the post footer's comment bubble only
  opens the result detail until the thread exists there (`result_social/_comments_entry.html.twig`)
- [x] The post footer on the profile (Jan 2026-12-10: "on player profile i would add comments and applause here
  too"): the footer on the profile's Recent activity rows, counts only on Solved puzzles (phase doc "On the profile");
  the puzzle page and its leaderboards get nothing (Jan's call)
- [x] Switch on: `FEED_REACTIONS=1` on production for everybody 2026-12-11 (Jan); the flag removed the same day
  (`feature_flags.md` "Retired") - was: after trying it as admin on production (web, iOS, Android) - applaud between
  admin accounts, share a card to Instagram Stories from both apps
- [x] `EXPLAIN` of the counts statement (25 ids) and the two notification branches with the heaviest reader -
  2026-12-10, phase-4-comments.md "Production EXPLAINs and the tests left out"
- [x] Step 0 measured 2026-12-10 (read-only, 7 days, 5,966 finishes): receivers per finish p50 7 / p90 150 / p99 579;
  with the caps ~18,100 bell rows a week to 3,500 people (p90 16 each) → "faster" now goes only to followers of the
  finisher (~2,100 a week to 676, p90 7)
- [x] Android channels `reactions`, `comments` and `faster` in `PushNotifications.kt` (2026-12-10, next tester build)
- [ ] Batched app build: the `share` bridge component sending the image **and** the link
- [ ] Record cards (country record, piece-count record) as their own feed item; the new-puzzler card ships with the
  smart ranking (D-q1)
- [ ] Reference images for the drawn card (`tests/fixtures/result-story/`: photo, small box image, Japanese, long German
  name, 2-line puzzle name, relax, pair with a private member) and the node harness test `ReactionsScriptTest` - not written in the build (the share page's controller has
  `ResultShareScriptTest` since the share sheet, 2026-12-11)
- [ ] After a week on: reaction and notification numbers, the "faster" fan-out against step 0, push opt-outs, how many
  turned the `faster` push on
- [x] Revisit with phase 4's "allow comments": reactions off on one's own results (D-optout) - built as "Hide applause" (phase-4-comments.md)

## Puzzled 2026 (`docs/features/puzzled-2026.md`, 2026-12-08)

- [x] Launched for everybody 2026-12-11: the flag `PUZZLED_2026` removed (feature_flags.md "Retired")
- [ ] Real-phone tests before the launch: Instagram (Stories) as a share target of the Story card from the system share
  sheet on iOS 26 and Android; the native `share` bridge in both apps (the shell downloads the signed card URL without
  cookies); the story as the full-screen modal (close / system Back, no white flash)
- [ ] Native "share straight to Instagram Stories" button - needs new app builds (2027), would use the existing
  `FACEBOOK_APP_ID`; v1 shares through the system share sheet / the `share` bridge
- [ ] Share cards, the image reviewer's open notes: a single-cover og upscales one cover (soft), a private player's
  `#CODE` reads like a hashtag (the community card's top line naming the player: fixed 2026-12-19)
- [ ] The intro's crash loop in the iPhone app (IOS-3, 2026-12-17; doc "The intro's background"): the live blur is gone -
  check after about 70 more iPhone app visitors of the story that none crashed; if some did, the blur was not the reason,
  look at the twelve flying pieces next
- [ ] The intro's background in the covers' colours again: one small picture blurred on the server (like
  `PuzzledMosaic`: the same gate, a version hash, secret pictures left out), never a live CSS blur
- [ ] Cut: sound in the story (WebAudio ticks)
- [x] The opt-in public page `/puzzled/2026/{code}` with its og card (docs/features/puzzled-2026.md "The public page",
  2026-12-09)
- [x] Public page: a private owner's og/Story card shows `#CODE` while the page shows their name - the card follows
  the confirmed opt-in (2026-12-09)
- [x] Public page: the middle slides said "you" under the bar "The year of NAME" - they speak about the owner by name
  (`puzzled.visitor.*`, 2026-12-09)
- [x] The Polisher (`perfectionist`) dropped - it rested on the "1st try" box many never tick (2026-12-09)
- [ ] Public page in the apps: walk the full-screen modal on iOS and Android; add `/{locale}/puzzled/2026/{code}` to
  the apps' universal links (`NativeAppLinks`) if a shared link should open in the app
- [ ] Cut: the share variants Collectible card, Receipt and Colour poster (`PuzzledCardVariant` has Story + og only)
- [ ] The colour mosaic as a share image - a 5th style "Mosaic" on the share step (Story 1080×1920 with the year and the
  name around `PuzzledMosaicRenderer`'s piece; needs the style, its chip label in 6 locales, an og layout) - Jan's
  extension of 2026-12-09, left out of the slide's PR
- [ ] The colour mosaic's first drawing of a busy year (600 covers) is ~3 s in dev (fetch 1.7 s cold + drawing 1.2 s) -
  check it on lily; if slow, draw it in the background when the recap is computed (the slide's striped fallback until
  then)
- [ ] Personality names in cs/de/es/fr are generic masculine (like the site's badge names) - decide whether to use
  gender-neutral wording instead
- [x] The community tier's share card (a year without a solve yet, a guest) - **offered since 2026-12-19** (Jan): nobody's
  card, "Puzzlers around the world" where a name stood, unsigned route `puzzled_community_card` (doc "The community's
  card"); the reviewer's note (its top line named the player) fixed with it
- [x] The community card: an independent blind review of its rendered images (doc "The image quality gate") - round 1
  failed the og with 3 covers (geometry 2: a plain circle knob on a straight seam), the og got its own podium (plate +
  square tiles); round 2 PASSED 2026-12-19, every score ≥ 4
- [ ] Players' own og card with 3 covers has the same circle knob without a neck (`ogMosaic()` → `jigsawMosaic()`), and the
  Story's numbers panel sits high (height reserved for the unshrunk figure size) - shared code, fixing it changes every
  player card (`PuzzledCardRenderer::VERSION` bump = every shared card URL 404s); left as is until the cards go after 15 January
- [ ] Facts computed and stored but shown by no slide: `themes` (the theme stickers), `brands`, `distinctPuzzles`,
  `firstTries` - add slides or drop them from the payload (with a `RecapFacts::VERSION` bump)
- [ ] Code comments cite the build plan and prototype, which are not in the repo ("PLAN §6.1 / §6.4 / §7.1",
  "prototype round 2", "(M4)"): `PuzzledCardRenderer`, `JigsawGeometry`, `PuzzledCardVariant`,
  `_share_buttons.html.twig`, `puzzled_share_controller.js`, `PuzzledCardRendererTest`, `JigsawGeometryTest` -
  point them at sections of the feature doc
- [ ] `GetYearRecap` decodes the whole community snapshot (with its habit distributions) on every story and card
  request - watch the traces after the launch; split the distributions out if it shows
- [ ] A Puzzled 2027 reuses the code - the year is `YEAR = 2026` in `PuzzledStoryController` / `PuzzledCardController`
  and in the route paths

## Worktrees and the Docker VM (`docs/worktrees.md`, 2026-12-09)

- [ ] Docker Desktop: 12 CPUs / 16 GB memory (Jan, Settings → Resources; restarts Docker). Today 8 / 8 = 1 slot for
      heavy jobs; 12 / 16 = 3. CPUs are not reserved, memory is held until Docker restarts.
- [ ] Seed a new worktree's test database from the main checkout's template (`CREATE DATABASE … TEMPLATE`) while the
      migrations and fixtures are the same, instead of building it on the first test run.

## Names in public results (`docs/features/competitions-management/participant-names-privacy.md`, 2026-12-08)

- [ ] Imported sheet results (`event_imported_result.name`, event results import) still show the sheet's full names on events that shorten names.
- [ ] League team names typed by organisers are shown as typed (often built from members' last names) - decide whether to offer a hint on the league teams page.
- [ ] JSON surfaces (competitor state, standings JSON, studio) carry the shortened name but not the linked profile's name - add it if a client asks.

## Hidden names (`docs/features/competitions-management/hidden-names.md`, 2026-12-31)

- [ ] A quiet "Don't want your name here?" under public results that says who to write to.
- [ ] Names of people removed from an event: erase them after a while (90 days, like the sheet's change trail)?
- [ ] An organiser's text for the registration that says results are public, and by what name.

## Home feed ordering (`docs/features/home-feed/ranking.md`, 2026-12-09)

- [ ] Most recent first (Jan reverted "Balanced" the same day): a week of `feed_daily_stats` (pages read, cards by kind)
  before any new ordering idea; the replay command prints cards per day
- [ ] First page under 150 ms total / 60 ms DB (measured 163 ms TTFB p50 with "Balanced"; re-measure most recent first)
- [x] Earlier days: complete, most recent first, grouped like the 24 hours (Jan 2026-12-09, `ranking.md` "Earlier days
  complete"); the web loads a week of them by itself, then "Show more"
- [x] Group rows load on open (busy cards, puzzle groups of 4+ - `ranking.md` "Group rows load on open")
- [ ] Drop the partial index `custom_feed_event_big` (`weight >= 2`): only the earlier days' highlights read it (a
  migration, Jan's call; also `docs/database-indexes.md` and `tests/bootstrap.php`)
- [ ] A signed-in first-page measurement on production (Jan's browser, 25 runs) after most recent first + lazy group rows

## Home feed + Community (`docs/features/home-feed/README.md`, decided 2026-12-08)

- [ ] Phase 1 - Community: the state of the puzzling world (`phase-1-community.md`, branch `home-feed-p1-community`)
- [ ] Phase 1, before the PR leaves draft: time the cron (`myspeedpuzzling:recalculate-community-stats`, budget +1.5 s
  over today's 2.8 s) and the Community page's statements (median of 15, warm) on a production copy; walk the scope
  changes (push / replace / pop back, the scope sheet) on both shells; Search Console queries for the `<title>` change
- [ ] Phase 1, one release after it shipped: drop `custom_pst_finished_at_solo` (hand-written custom-index migration
  with Jan's OK, `.claude/rules/database.md`) and the `community_scope_stats` columns nothing reads any more
  (`median_best500_seconds`, `puzzlers_with500`, `new_faces14d`, scope-level `monthly_solves`) with their computation -
  `registered_players`, `solves_prev30d` and `active30d` stay (the country tiles, Rising, the Cup and the picker read
  them)
- [ ] Community page speed, after the person lists' cache (`phase-1-community.md` "Caching and rollout timing",
  2026-12-09): (1) re-measure production straight to a web container (guest World was 55 ms, a country 32-40 ms);
  (2) Suggested for you loads in a frame after the page now; its statement still costs 25-45 ms
  (`GetSuggestedPlayers`: `pool` ~10 ms, `via_co_puzzler` ~9 ms, the `similar_time` seq scan ~6 ms, `in_common` ~6 ms) -
  SQL work if the frame feels slow, never a shared cache (blocks both ways, favorites, privacy are live); (3) the country tiles are 80 KB of the World page's
  264 KB HTML (all countries in three orders + the full list)
- [ ] Phase 2 - Feed v1 on a `feed_event` log · Phase 3 - reactions + share card · Phase 4 - comments · Phase 5 -
  puzzle Q&A · later: community posts, challenges (plans in the README)

## Puzzle database starting view, direction A (`docs/features/puzzle-overview/popular-puzzles.md`, 2026-12-07)

- [x] Long press on a row in the apps: Open, Add solving, Start solving, Copy link, Share (the `link-menu` of #668 +
  the row's `data-native-link-menu-actions`, 2026-12-08; needs new builds - the ⋯ button stays)
- [x] Production cost of the previous-window ranking: measured on production 2026-12-08 - month's previous ranking
  84 ms of a 372-392 ms refresh, run by the 10-min cron, never by a request

## Homepage redesign (`docs/features/homepage.md`, 2026-12-07)

- [ ] Search Console a few weeks after the release: the query "speed puzzling" (670 clicks, position 2.5 before) - the
  H1 no longer carries it, the page title and the "What Is Speed Puzzling?" section do
- [x] The old scoreboard's leftovers are gone: `/homepage-stats` and `count_up_controller.js` (2026-12-25)
- [ ] The old hero art `public/img/homepage/hero-illustration.*` is unused and stays for now: external links or caches may
  still ask for it
- [ ] The footer is 1,433 px on a phone - its own round (proposal page "Phone, 390 px")

## Flaky tests

- [ ] `ParticipantsSheetPublicPagesTest::testThePageIsTheSameWithTeamSizesAndReceipts` ("event page, organiser with
  data", `/en/events/results-cup`) failed once on main CI ("the page is the same, byte for byte") and passed on a
  re-run without changes (run 47931824260, 2026-12-07) - probably a time-dependent part of the page

## Missed scans (`docs/features/barcode-scanner/scan-misses.md`, 2026-12-07)

- [ ] After ~4 weeks of data: answer the question it was built for - how many misses are boxes we do not have vs
      editions/codes of puzzles we have vs misreads (Android vs iOS) - and decide the next growth step from it.
- [ ] Retention: prune or anonymise `ean_scan_miss` rows older than a year (a cron + console command dispatching a
      message), once the table is big enough to matter.
- [ ] The moderator guide (`templates/moderators/guide.html.twig`) does not mention "Unknown barcodes" yet.
- [ ] Typed codes in the search screens are not recorded (only the scanner reports) - fine while the question is about
      scans; revisit if moderators want typed EAN searches too.

## Account deletion inside the apps (`docs/features/account-deletion.md` "In the apps, and a link of another account", 2026-12-07)

- [ ] Real phone: the deletion link from Mail / Gmail opens the app (iOS after the AASA refresh; Android from the next build)
- [x] Android lands at Home within 2 s of the goodbye page (`TabStartOver.plan` `landAtHome`) - Jan 2026-12-07 "the
  recommended way": the shell stays as it is, the guest Home says "Your account has been deleted"
  (`AccountDeletedNoticeCookie`, a 10 s grace after the first show, account-deletion.md "In the apps"); server side, so
  every build with `auth-state` gets it with no new binary
- [x] Walk it on the Android emulator (2026-12-07, debug build against a local stack, two runs): deleting the signed-in
  account in the app lands at the guest Home with "Your account has been deleted"; a pull-to-refresh after 10 s and a
  re-launch no longer show it; Back on Home / Puzzles / Me leaves the app - the pages opened before (puzzle detail, You
  page, Edit profile) are gone from every tab
- [ ] A deletion that fails after the sign-out (`ConfirmAccountDeletionController` signs out first, then dispatches) is
  hidden in the apps: the sign-out restarts the tabs, so the "failed" page never shows and the account still exists.
  Rare (the error reaches Sentry); seen in the emulator walk with a missing Stripe key
- [ ] Note how many `native_welcome` GETs one landing makes in the server log (not recorded in the walk above)
- [ ] Only if the review asks or players read mail on another device: confirm with the e-mail's 6-digit code in the app
  (needs columns on `account_deletion_request` + a migration - account-deletion.md "Not built")

## Result photos - after phase 1 (`docs/features/result-photos.md` "As built: phase 1", 2026-12-06)

- [ ] Phase 4 (video) - the doc's §8 (phase 2 "Show to others" and phase 3 "photo links + See all grids" built 2026-12-07)
- [ ] A private player sees no "N photos" link on their own profile and no own photos in a puzzle's grid (the grids are
  what others are shown - their allow list sees them): fine for Jan? (result-photos.md "As built: phase 3")
- [ ] Photo links: the leaderboard camera counts what the result detail shows (the viewer's own private photos too),
  the links and grids only what is shown to others - check with Jan that the difference reads well
- [ ] Photo grids: the planner reads `result_media` as one hashed scan (~2 ms with 25k rows on the measuring copy; its
  primary key is there for lookups) - re-check the plans once players have switched on far more rows (result-photos.md
  "As built: phase 3" Performance)
- [ ] A removed photo stays reachable by its exact URL for up to a year (images cache on lily `proxy_cache_valid 200
  365d`, `immutable` for Cloudflare and browsers) - purge on "Remove photo" (Cloudflare purge by URL + the lily cache
  key) or accept it (result-photos.md "As built: phase 2"); `docs/features/account-deletion.md` still says
  `inactive=30d` for the images cache - check and correct
- [ ] Report per photo: a second "Report photo" on another photo of the same result by the same player is dropped
  while the first report waits (the per-result rule) - fine for now, revisit if moderators miss photos
- [ ] Results added through multiscan or the API (v1) have no "Show to others" switch - their photos stay private
  until edited in the form or shown by the Edit profile button
- [x] Store answers cover photos shown to others (privacy-answers.md G1/G2); the policy's date is bumped with every change
- [ ] Decide whether players are told about privacy policy changes (Jan)
- [ ] Undo of a removed result (graveyard restore, duplicates' auto-removal Undo) brings back the cover only, not photos 2-5
- [ ] Duplicate merge (`takeOverFrom()`) takes over the cover only - photos 2-5 of the removed copy go with it
- [ ] Objects of photos 2-5 of a deleted result stay in the bucket (rows go by the cascade) - add them to the
  deletion path's file cleanup
- [ ] Real iPhone: Take Photo from the Add tile with `multiple`, and 5 fresh 24 MP photos picked at once on an older
  iPhone (the Simulator has no camera and no memory limits; the row shrinks one photo at a time since the review round)
- [ ] Firefox: drag to reorder in the row (the tile body is a `div` so Firefox can start the drag - not walked, no Firefox)
- [ ] Crop / turn is offered only for photos picked in this visit, not for stored or kept ones, and not in the edit modal
  (as the single photo field before) - decide whether stored photos should be editable
- [x] Android shell: a working camera in the photo picker - `PhotoCamera.kt` asks for the `CAMERA` permission first,
  `capture` opens the camera at once; the add form's "Take photo" tile for shells advertising `photo-camera` and for
  Chrome on Android (result-photos.md "Camera on Android", 2026-12-12)
- [ ] "Take photo" on real phones: Chrome on Android (camera at once, photo joins the row, the gallery tile = the
  system photo picker), the Android app's next binary (permission prompt, allowed / refused / "don't ask again",
  the camera at once, other pages' image inputs: copy photos, event photos, multiscan, the box of a new puzzle) -
  result-photos.md "Camera on Android"
- [ ] After 28 February 2027: the photo fields of an online event's organiser (`as_before` in
  `photo_stash/_photo_drop_area.html.twig`) offer the Android app's camera as all others do

## Multiscan quick-add (`docs/features/multiscan/README.md`)

- [ ] "Add puzzle" tapped while a field's own update is still on its way answers "Take a photo of the box first" although the photo is there (found 2026-12-22, a slow connection and a photo that was not uploaded in the background; the next tap works). `component.files('photo', …)` goes with the request already waiting - wait for it before attaching the file

## Borrowing from a favorite's collection (`docs/features/wishlist-availability.md`, 2026-12-22)

- [ ] Several puzzles in one ask from the collection page (today one card = one request, one e-mail to the owner and one of the asker's 10 sends an hour; the wishlist's selection bar already sends several at once)

## Edit your puzzle collection (2026-12-30)

- [ ] "You pick the people after saving." stands under "Who can see it?" whatever is chosen; it belongs only to "Only people I choose".

## Home collection (`docs/features/collections/home-collection/README.md`, `STATUS.md`, 2026-12-06)

- [x] The Panther suite (not run by CI) had drifted red on `main` (found 2026-12-07, fixed the same day, test drift only): the preselected default collection's × sat where WebDriver clicks (`openTomSelect()`/`chooseInTomSelect()`), the brand list now loads after the page, and the co-puzzler picker counts days on the browser's real clock (`browserClockAtTestClock()`).

- [ ] The sort's idle DOM catch-up waits while the focus stays inside the list (a keyboard user tabbing through cards
  keeps the CSS `order` until they leave it) - fine for now, revisit if it shows
- [ ] "Solved by <owner>" (README "Owner tools", "Solved by the owner", #754): friends see the owner's solves only
  once her Solved puzzles list is public to everybody - the list has no "only people I choose". Jan to decide whether
  it should (a chosen viewer of a shared collection would then see them without the list going public), and whether
  the owner's quiet "Show others which ones you solved" link on every non-private collection stays

## Year of birth - age groups (`docs/features/player-birth-year.md`, 2026-12-06)

- [ ] Age-group filters/statistics once enough players gave a year (group bounds, small-group hiding, SQL-only derivation, extend `BirthYearPrivacyCoverageTest`)

## Puzzles needing improvement - smart order + "Check the picture" (`docs/features/puzzles-needing-improvement.md`, 2026-12-06)
- [ ] The image pipeline's `notThePicture` (artwork kind `other`) is mostly wrong on photographed artwork (food, flowers,
      pins - nearly all of the 40 most-solved of 171 marks, 2026-12-06); right on packaging photos (tubes, tins, pouches,
      cube boxes). Moderators clear false alarms one by one ("Picture is fine") - the real fix is in the pipeline's kind
      check (tools/puzzle-vision `artwork_refine.py`), and the same mark sets `crop_trust.estimateLowConfidence` for the
      difficulty estimates
- [ ] Jan's call: "Picture is fine" earns no karma (one click) - change in `KarmaDerivation` if it should
- [ ] The wanted size (700 px on the longer side) is only in the image badge's `title` - phones never show it
- [ ] Pages shift under a helper as their suggestions move rows to the end (page 2 may skip a few) - a "from where I
      was" cursor if it bothers people

## Apps - glass top bar (`docs/features/mobile-apps/native-chrome.md` "Glass top bar", Jan's F14, 2026-12-05)
- [ ] Jan tries the new builds and says good or not (no kill switch - a revert is the way back)
- [ ] Walk iOS 17-18 (the solid bar, no runtime here) and a real iPhone / Android phone
- [x] Android: the events page's month header docked under the lifted grey bar takes its grey (`markDockedMonthHeader()`,
      native-chrome.md "Glass top bar"), 2026-12-06 - Jan's look on a device still open
- [ ] A native screen pushed onto a tab's stack (none today) must call `GlassTopBar.apply` and run under the bar

## Site search (`docs/features/site-search.md`, F12, 2026-12-05)
- [ ] Ship the app builds with the `search` bridge component (iOS + Android); until then the store builds keep the old overlay
- [ ] Remove the old overlay (`GlobalSearch` Live Component, `global_search_controller.js`, `.global-search*`, `_native-flows.scss` search rules) once `NATIVE_APP_MIN_BUILD_*` leaves no build without `search`
- [ ] Measure the results endpoint on production (Loki/Tempo): events + organizers fold in PHP per keystroke (`SiteSearchFolds` keeps the folds in a cache pool); move to a precomputed folded column if p95 grows
- [ ] Words standing in for punctuation are not matched: `rock and roll` does not find "Rock & Roll" (#635 matches
      punctuation typed, spaced or dropped, not words) - a small synonym list (`&` = and/und/et/y) if players ask
- [ ] The people you follow under the empty search field end with "See all" (`site_search.favorites.see_all`); every other
      list says "Show all" - the same word here, in all six languages

## Events page - past events in the index (`docs/features/events-page/README.md` "Performance and privacy", 2026-12-31)

- [ ] The page's index (`EventsIndexFactory`, `data-events-index`) carries every past event, though only the search, the archive
      and past months of the calendar read them, and it grows with every year. Fetch them when one of these needs them
- Tried and left out: the browser lays the far months out only after the page is ready (`content-visibility`, then month by month).
  It works, but it pays only once the list is several times longer than today - then the saving is worth a second look.
  Branch `events-far-rows` (2026-12-31, local, not pushed)

## Events page - organizers (`docs/features/events-page/README.md` "Organizers", 2026-12-05)
- [ ] "by {organization}" on past lines of one-time events (archive, the search's Past) - `event_parts/_archive_line.html.twig` and the browser's `fillArchiveLine()` were owned by a parallel change
- [ ] Browser walk: the "Organizers (N)" chip at the end of the phone's scrolling chip row and next to Online on desktop; the organizer card's look (jsdom covers only the behaviour)
- [ ] The chip counts organizations with a public event or series - check on production whether any public organization has none (then it is in the directory but not in N)

## Apps - loading logo without a blip (`docs/features/mobile-apps/native-chrome.md` "Loading state", point 4, Jan's F13, 2026-12-05)
- [ ] Walk on an Android device (the emulator draws the logo's fade-in in coarse steps): push at ~1 s (the logo held its 0.4 s), push at 2 s, Back at 2 s
- [ ] Walk Reduce Motion (iOS) and "Remove animations" (Android): the still logo after 0.8 s, 0.4 s on screen, no fades
- [ ] Walk a sheet on both (menu, sign-in) on a slow load, and a failed Back then "Try again" on iOS (white with the logo again)
- [ ] Re-read the waits (`native_timing`) once real players are on the new builds: the share of pushes over 0.86 s (logo) and in 0.86-1.26 s (page held under it) per platform and region; move the delay if it is far off

## Apps - open RC issues, leftovers (`docs/features/mobile-apps/native-chrome.md` "Open RC issues #8, #9, #11", 2026-12-07)
- [ ] Android, Known issue #8 for an Auth0-legacy account (no own password): its e-mailed link goes through "Set a
      fresh password?" and ends on `my_profile` - by the code still pushed over the link page and the gate (the
      `/native/signed-in` landing covers accounts with a password only). Walk it, then a shell-side drop of the guest
      pages under a page that reported a sign-in, or a landing that renders the Me tab's root itself
- [ ] A password reset saved in the sheet over the Me tab's gate pushes the profile over the gate (both platforms; Back
      reloads the gate as the You page). A Turbo form submission proposes the redirect's final URL, so the server-side
      `/native/signed-in` landing cannot catch it - a shell change (drop the guest gate under a page that reported a
      sign-in) or a reset landing that renders the Me tab's root itself
- [ ] On phones: "No connection" trying again by itself after airplane mode off / Wi-Fi back (iOS `NWPathMonitor` is
      not walkable on the simulator; Android walked on the emulator only)
- [ ] Android: walk an account switch by the e-mailed link (signed in as A, B's link) with the `/native/signed-in`
      landing - expected B's You page as the Me tab's only screen, one start-over per other tab (not walked: the local
      mail server stopped answering)
- [ ] Android emulator (Android 16, guest, local server): Start solving on a puzzle row - from the ⋯ menu as well as
      from the long-press menu, against the normal dev server too - opens the sign-in sheet that stays blank and leaves
      a pushed copy of the puzzle list with ← under it (iOS: the sign-in sheet, nothing pushed). Seen 2026-12-08
      while walking #673; check on a phone and against production before digging in

## Apps - auth state: the reporting tab (`docs/features/mobile-apps/native-chrome.md` "Auth state: the reporting tab", #594/#595, 2026-12-05)
- [ ] Coverage beyond the pure functions: the mark set/clear, `TabStartOver.tab(of:in:)` (sheets), the sheet wait with its kept reporter and Android `pollFrontStartOver` are only walked, not tested
- [ ] Walk an iOS front start-over that lands exactly during a running push (the 2026-12-05 walk's link push came just after the restart)
- [ ] iOS (F19b leftover): after a sign-in or sign-out the hidden tabs start over, and their start redirects are routed
      0.3-3 s later - Hotwire's route of those still dismisses a search screen or sheet opened in that window (the launch
      preload waits since 2026-12-06, `TabPreload.step`); make the start-over's routes wait the same way
- [ ] iOS: walk an account switch by the e-mailed link on a device (the simulator opens production's links in Safari, so
      the 2026-12-06 change - the reporting tab drops the previous account's pages, `TabStartOver.keptAfterAccountSwitch` -
      is unit-tested only; Android walked in #621)

## iOS top bar pre-fill + one surface (`docs/features/mobile-apps/native-chrome.md` "iOS top bar", Jan's F3 + F4, 2026-12-05)
- [ ] Walk the two pre-fill drops on a device: an error screen after a push (the buttons go), and a page without the `button` component (they go after 1.5 s)
- [ ] iOS 17-18 (no simulator runtime here): check the bar on a real device - the opaque white bar has no hairline there now, and the sheet backdrop
- [ ] Jan on TestFlight: push / Back / swipe-back on a slow connection, the ☰ and sign-in sheets

## Apps: page cache, after stage B (`docs/features/mobile-apps/native-chrome.md` "Page cache, stage B")
- [x] The puzzle list (Puzzles tab root) as B - 2026-12-06 (native-chrome.md "The puzzle list as B")
- [x] Ladders as B: the overview (`ladder`, `ladder_country`) - 2026-12-06 (native-chrome.md "Times boards as B")
- [x] The full Times boards as B with the puzzle list's hold: `times_board_controller.js` marks the board when a reveal is
      sent (`data-msp-refresh-hold`); the reveal's stream GET drops no copy, the announcer is not in the copy - 2026-12-07
      (native-chrome.md "Times boards as B")
- [x] Messages list as B with the optimistic read on tap (proposal section 6) - 2026-12-06
- [x] Rows without an id are morphed by position: every list row of a B page has a stable id (native-chrome.md "Page
      cache, after stage B") - 2026-12-06
- [x] Rows that arrive above during the player's fling stay unanchored (F16, #611) - walked 2026-12-06: a `scrollBy`
      during iOS momentum stops the fling dead, so the skip stays (native-chrome.md "Page cache, after stage B")
- [ ] Tempo after the deploy: `/_components/*` requests per app page view on B pages must not rise (a component with the
      fresh page's props re-renders from that markup); compare a week before / after - also the `/en/puzzle` GETs: a list
      with appended pages is held (not re-rendered) but every Back / showing again still sends the page's GET
- [ ] Forward previews (`content="cache"` instead of `no-preview`) need an app build first: iOS `LoadingState` fades in
      every render on a screen without a page screenshot - walked: the preview fades in, then the fresh page flashes
      white and fades in again
- [x] Mark-read GETs (notifications, the dropdown, a conversation) skip marking when `Sec-Purpose: prefetch` arrives, with
      a test - `Value\PrefetchRequest` (also Turbo's `X-Sec-Purpose` and `Purpose`), 2026-12-06
- [ ] A prefetched or prerendered page is shown without a second request (Chrome prerenders some typed URLs today), so
      those pages (and the two "write a message" ones) need a mark-read POST once shown - before any prefetch or preload of ours is switched on
      (native-chrome.md "Considered and not done")

## Ladder Times boards - "Show more" (`docs/performance-optimizations.md` "Server time of the lazy parts", 2026-12-05)
- [x] "Show more" and the gap row re-rendered and re-sent the whole full board on every tap (~2.9 KB of HTML per row) -
  now only the new rows (`LadderRowsController`, Turbo Stream), 2026-12-06
- [ ] Tempo after the deploy: `ladder_rows` p50/p90 per tap against the old `/_components/LadderTable/*` numbers
- [ ] The MSP Rating ladder's "Show more" / gap row are the same pattern (Tempo 2026-12: p50 174-231 ms, p90 0.5-1.2 s):
  the same append-only answer would fit (`MspRatingLadder`, `GetPlayerRatingRanking::window()`)

## Replacing saved results (`docs/features/competitions-management/live-results.md` "Replacing a saved result", 2026-12-16)
- [ ] Online competitions review: confirming a video over an official result the reviewer was shown replaces it without old → new
      (a result entered meanwhile is already refused as a conflict) - add the summary to the confirm step
- [ ] `PUT /internal-api/rounds/{id}/results` (admin tool) overwrites without saying how many published results it replaces -
      answer a `replaced` count, or ask for a confirm flag on a published round
- [ ] The live entry's question and "Enter into … instead" were walked in desktop Chrome and its phone emulation only - look at
      them once in the iOS and Android apps

## League managers (`docs/features/leagues/managers.md`, 2026-12-23, #1178)

- [ ] A new league manager gets no message - the organiser tells them where the league is ("Your leagues and rankings"); a notification would do it
- [ ] The event's Referees page (`GetCompetitionReferees`) names a player with a private profile once they are added - mask it like "Who manages this league"
- [ ] The APIs (internal, v1) neither list nor change a league's managers

## Leagues (`docs/features/leagues/README.md`, `STATUS.md`, delivery 2026-12)
- [ ] Who played (`README.md` "Who played", 2026-12-18): who exactly was missing is not stored, so a marked pair/team
      result offers "Add to my profile" to nobody - store the person if players ask for it
- [ ] Who played: "Puzzles this season" lists a team's time from a night played with a substitute also when the league does
      not count such nights (it is a puzzle time, not a score) - decide whether it should drop out there too
- [ ] Who played: the public round page of the event says nothing about the mark (desk, sheet, judge card, export, league
      tables do) - add a quiet note if organisers ask
- [ ] Settings of a running league: "All points are calculated again" shows for another answer to "Points for each division", not when the way to score itself changes - say it there too
- [ ] "First attempt counts" as a count option (plan Q20): J7 keeps a team's best result of the week, so a make-up re-solve of the week's puzzle can improve it
- [ ] `LeagueSnapshots::key()` reads one standings generation per member event; a league over dozens of one-night events wants a batched read in `PublicStandingSnapshots`
- [ ] Batched organiser reads (the organiser view is 5 statements flat today; the teams page 8) once a real season is large
- [ ] robots + sitemap per division: the sitemap lists a league once any week counts publicly, a division without a counted week is still on the page
- [ ] Plain participant import of ONE ticketing export (not recognised beyond doubt) keeps today's path, so the whole file (phone, address) sits in `tmp-imports/` for up to 24 h like any upload - decide whether a single export should be refused or reduced to the roster whitelist (review-roster, `RosterUpload::isRoster()`)
- [ ] Solo leagues say "team" in the organiser's words (2026-12-19 browser walk): the rules texts (every strategy's help
      and explain, e.g. "Teams with the same result share a place", `league.rules.*`, `league_round.*` twins), the
      divisions page's `teams_stay` / `in_no_table` / `side_teams_stay`, the Teams page and its refusals. The counts in
      the head, the leagues list, the divisions page and the delete warning follow the category since
      (`league_public.facts.<solo|duo|team>`); the rest wants a noun per category (as `missedWeek(…, RoundCategory)`) - a
      wider change across the twins, not a quick swap
- [ ] Round leagues (`moving-divisions.md` "As built: P4"): "(as a missed week)" on event pages (`line_up.not_counted_in`) and `LeagueNightName` still say/strip week; the wizard makes week leagues only
- [ ] Comparing two separate leagues (J12 is sides inside one league); a display/overlay element for a league table; an auto-height embed (postMessage)
- [ ] Event and series delete warnings do not mention that the event's rounds are in a league (the rows cascade; the league keeps its weeks without those rounds)
- [ ] Participant import preview: "stays in team \"\"" for a pair or team without a name (`PlanBuilder` `team_kept`, also on main) - name the people instead
- [ ] After 28 February 2027: the league embed gets the one pixel its pinned columns lie over their neighbours, as on our own page
  (`_league-calm.scss`): at 110, 125 and 150 % the weeks show through a slit there.
- [ ] Dark standings embed (`?theme=dark`, `standing_embed.scss`): the title, headings and podium numbers have no contrast on a dark host page; the league embed patches its own parts inline (`templates/league/embed.html.twig`) - fix it once in the shared stylesheet
- [ ] The public league page ends its dates with the last week's first day and does not show the awards night (the wizard stores it as a last week that does not count) - show both
- [ ] "Puzzles this season" (README "Puzzles per division") is on the page and the fragment only - add it to the embed, the public JSON and API v1
- [ ] Puzzle plan (`leagues/puzzle-plan.md`): a set takes puzzles of the league's nights only - add any catalogue puzzle right there
- [ ] Ranking over time: API v1 and the internal API list seasons only - add rankings (lines, people) once somebody asks
- [ ] Ranking over time (`leagues/ranking.md` "One event from two sources"): two different events of one day with mostly the same people (≥ 2 and ≥ half) both count until the organiser answers - measure on real lists whether this asks too often, and lower or raise the share in `RankingDoubles`
- [x] Ranking over time: "It starts at the door" (venue-parts §8) - the host adds what tells two people of one name apart, the guest is never asked (`venue-teams-check-in`)
- [ ] Clearer words (2026-12-18, cr4-d): "To make up a missed night, enter its result in that week's night" was left out of the rules sentences - the make-up words belong to the make-up nights work; say it there next to "A missed week is the first one dropped"
- [ ] An event per place (`EventLeaguePlacesNotes`): a league built from events without a place on their nights (place NULL = the event is the place) says nothing on its events - name the other events there too
- [ ] Puzzle plan, "Who sees the plan": the internal API neither reads nor sets it; an open league page shows "Your puzzle" on its next load, not at the night's start by itself; the competitor page (QR tag) does not show it
- [ ] Roster page copy still names only the three ticketing exports: `league_roster.intro`, `join.not_recognised`,
      `join.no_orders` ("no order numbers") and `whitelist` ("the e-mail from the questionnaire") - mention the
      participant list (`ParticipantListFormat`, roster-import.md) in all 6 locales
- [ ] A ticket is stored trimmed + lower-cased, so the teams page shows `t-1001` for the organiser's `T-1001` - keeping the typed spelling needs a schema change (the unique index `league_entrant_ticket_unique` on `league_id, external_id` becomes a functional `lower(external_id)` index, or a second display column), and the ticket queries match on the stored value

## Mobile apps - the Profile tab's "You" page (`docs/features/mobile-apps/native-chrome.md` "You page", 2026-12-05)
- [ ] Slim the ☰ further: move the puzzle items (Scanning, Brands, Improve puzzles, Puzzle artists, What next? for
      guests) to the Puzzles tab, Events / Leaderboards / Latest times to Community - after Jan's feedback round on
      the "You" page
- [ ] The lines of the menu and of the Me page (`_side-menu.scss`, `.menu-lines`) at 320 px with the browser's largest letters: the
      icon stands above the words there, the thin line between two rows still starts in the middle of the card. It should start
      where the words start
- [x] Profile tab's label → "Me" (F9, PR #599; needs new app builds) - re-tap on the You page opens the own profile

## Mobile apps - Jan's decisions 2026-12-04 (morning after the night's review round)
- [x] Portrait only on phones, iOS + Android, everywhere (also the online competition page) - #570
- [x] Add form pickers: real matches before "Add as a new puzzle / brand", the first match highlighted (web + apps)
- [ ] Pending-proposal badge hidden from guests (web + apps) - in progress
- [ ] Launch screen background white on iOS and Android - #571
- [ ] Ban page pre-fill "Hi," instead of "Hi Jan," - done (lily.srv b79f759); **apps and the ban page** (Jan: option b,
      no bypass): a native "blocked" screen with Verify / Try again / Contact support - #574
      (native-chrome.md "Blocked by the site's protection"); the `X-MSP-Remediation` header is live (lily.srv D115,
      2026-12-04); the real Turnstile inside the plain Verify view is proven only after launch
- [x] ☰ menu rework (Jan: "the nav is a disaster"): links smaller and closer, 2 columns, better layout, "what is mine"
      grouped - Jan picked Variant 1 (profile header in ☰) from the mockups (#572), built in #575
      (native-chrome.md "Menu sheet")
- [ ] Signed-in Home (apps): **the latest activity feed stays on Home** (a loved feature, hub-like); personalisation
      (a "You" card) is welcome but belongs to the bigger hub rework later - not now

## Mobile apps - release QA fixes left open (`docs/features/mobile-apps/native-chrome.md` "QA fixes", 2026-12-04)
- [ ] iOS sign-out landing (`animated: false`): walk on 27.2, from Profile, with a page pushed on Home, and with the pre-#563 TestFlight build
- [ ] Walk Back on a scrolled list after `native_scroll_restoration.js` (both shells; it should keep its place - Turbo restore visit)

## Mobile apps - in-app flows left from the UX walk (`docs/features/mobile-apps/polish.md` "Night 2026-12-04", 2026-12-04)
- [x] R4-2: typing right after choosing a brand landed in Brand while the puzzles load (decisions/controls-and-forms.md "The cursor after a brand")
- [ ] R4-8: the search keyboard on open (iOS needs a tap) - native search field, new binary
- [x] R4-10: one line of "why" before the first camera prompt of the barcode reader (polish.md "Left over from R4")
- [ ] R4-10 on a device: the "why" line under the real camera prompt (Android system dialog, iOS) - walked only in a browser
- [x] R4-18: Community shows "World" twice for a guest; long country names cut in the chip
- [ ] R4-23: guest puzzle detail shows the "Pending proposal" badge - product call (it links the public page on purpose)
- [x] R4-7 on the mobile web: the same small "Add time" next to Reset after Stop (the apps have the new order)

## Confirming the e-mail address (`docs/features/email-confirmation.md`, 2026-12-29)

- [ ] A walk on an iPhone and an Android phone: the welcome screen's code field with the keyboard up, the code offered from the
      notification, the page for correcting the address
- [ ] The first real "try again" to an address that bounced, on production read-only (`email_audit_log`): it is really sent
- [ ] Two weeks after the release, on production read-only: new accounts held up, addresses corrected, share confirmed (31 % did
      not before), and trials started by new accounts against the weeks before

## "Your e-mail address was changed" (`docs/features/auth-hardening/email-change-notice.md`, 2026-12-29)

- [ ] The first real change on production (live since 2026-12-29 20:52 UTC, none by then): an `email_changed` row in
      `email_audit_log`, nothing in the failure transport. The worker has not sent one yet, only tests and a local walk
- [ ] Jan decides: two-factor sign-in turned on less than a day before a change goes with the undo - also the owner's own, when
      they secure the account and leave an old mailbox in one sitting
- [ ] Notices for the other silent changes: a password added to an account that had none, a sign-in method disconnected
- [ ] Jan decides: hold an account deletion back while an undo of its address is open (whoever took the account over can delete
      it before the owner reads the notice)

## Free trial without a waiting period (`docs/features/free-trial/README.md`, 2026-12-02)

Jan dropped the 7-day account age on 2026-12-02 (`FreeTrial::MINIMUM_ACCOUNT_AGE_DAYS = 0`); brand-new accounts get the
trial and the one-time offer modal at once. Watch for trial abuse for a month:

- [ ] Weekly, until 2027-01-06 (9, 16, 23, 30 Dec, 6 Jan), on production read-only: trials started by accounts younger
      than 7 days at the start, against all trials of the week - how many, by `trial_source`, and how many of those
      accounts have a verified e-mail, a logged time, or a subscription since (`trial_converted_at`):
      (new accounts confirm their e-mail first since 2026-12-29, email-confirmation.md)
      `SELECT count(*) FILTER (WHERE m.trial_started_at < p.registered_at + INTERVAL '7 days') AS young, count(*) AS all_trials
      FROM membership m JOIN player p ON p.id = m.player_id WHERE m.trial_started_at >= now() - INTERVAL '7 days';`
      Look at `/admin/free-trial` too (offer modal impressions vs. starts)
- [ ] Bring a waiting period back (raise the constant - the "from {date}" sentence and its tests come back with it) if
      any of these shows: several trials from accounts that look like one person (same e-mail pattern / provider
      alias, registered minutes apart); a week where most young-account trials come from unverified accounts with no
      logged time; trial starts jumping well above the pre-change weekly rate without a matching rise in
      registrations. Otherwise, after the month: close this section and note "no abuse seen" in the free-trial doc

## Apps - a page load repeated by the shell uses up a flash message (`docs/features/mobile-apps/native-chrome.md` "Choosing the language", 2026-12-16)

- [ ] Hotwire Android repeats an interrupted page load with its own HTTP client (`PlatformDetector::isAppHttpClient()`),
  and that copy consumes the session's flash messages: a warning after a save, or the new personal access token on the
  edit-profile page, could be lost unseen. Found by reading, not seen happening. Needs one central solution (keep the flash
  bag for such a request), not a check per template.

## Mobile apps (`docs/features/mobile-apps/README.md`, 2026-12-02)

- [x] Widget variants (Jan 2026-12-03, after testing the iOS widget on his iPhone: "works perfectly, looks very nice"):
      let the player pick what the widget shows - e.g. recent times of the players they follow (favorites) only, next to
      today's community view. Android: done - Puzzlers I follow (2026-12-12) and My puzzling (2026-12-15) are widgets of
      their own in its picker from 1.1.0 on (`widget.md`). iOS: My puzzling in 1.1.0, Puzzlers I follow in 1.3.0.
- [ ] Launch checklist from the production purchase test (2026-12-03, `billing-runbook.md`; all store paths passed:
      Android test + real charge with refund, iOS TestFlight): ~~untick the "MSP closed testers" list in
      Play Console → License testing~~ (done 2026-12-17 after the release, "MSP team" stays for our own free test purchases); delete the three purchase-test accounts on production (Jan's +aliases / company
      address, Jan agreed to keep them until then); after the App Store release drop `--store=google_play`
      from the lily reconcile cron row (the marker is `.on` again since 2026-12-04, Google Play only), re-run the Apple production test
      notification and turn Streamlined Purchasing off once an approved binary has the purchase-intent APIs. Selling
      (`STORE_BILLING_ENABLED_*`) and the trial stay on in production until launch (Jan 2026-12-03).
- [ ] iOS SDK: App Store Connect warns (ITMS-90725) that builds need the iOS 27 SDK (Xcode 27) from April 2027; the
      GitHub macOS runners have Xcode 26.6. Check the runner image in February; if it still lacks Xcode 27 by March,
      build and upload the release from Jan's Mac (Xcode 27 installed).
- [x] App version in the apps' menu shows only "1.0.0" (every build); show the build number too (iOS
      `CFBundleVersion`, Android `versionCode`) so testers can tell builds apart (tester guide `testers.md`) - the
      shells send `; build/<n>;` after the version, the menu shows "1.0.0 (1123)" (STATUS "Stream: build-number").
- [ ] Later (after launch, with data): a no-card trial in the apps like the web's (Apple allows a zero-price
      non-consumable "1-week trial"; Play: research) - Jan asked 2026-12-03; 1.0 keeps the store's intro trial.

- [ ] 1.1: lower the age rating (Jan 2026-12-03; 1.0 ships Apple 13+, Play target audience 13-15 / 16-17 / 18+ -
      `store/privacy-answers.md` "Age rating"). First the safeguards: Apple's Declared Age Range API and Google Play
      Age Signals in the shells, then child safeguards for messaging and contact sharing (e.g. no chat or contact
      details with strangers below the age of digital consent). Then Apple 9+ (social media off for under-13s) and Play
      adds the 9-12 group (check the Families policy first).
- [ ] Store listing uploads (`store/updating-listings.md` "Setup"): a Play CI service account with the store
      listing permission, its JSON as `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` in the `play` environment (the bundle upload
      reads `PLAY_SERVICE_ACCOUNT_JSON` - one account can serve both); optional `APP_REVIEW_DEMO_USER` /
      `APP_REVIEW_DEMO_PASSWORD` in `app-store`. First real runs of `store-listings.yml` (dry-run, then upload) on
      both stores - never exercised against the stores yet.
- [ ] Links + verified sign-in callback (`links-and-quick-actions.md`, branch `mobile-links`): device walk on a real
      iPhone and Android phone (links from Mail / Messages / WhatsApp, `pm get-app-links` verified, the social sign-in
      through the https callback on iOS 17.4+ and Chrome 137+, quick actions on the home screen); add the Play App
      Signing SHA-256 to `ANDROID_APP_CERT_SHA256` after the first upload.
- [ ] The apps' social sign-in switches after the device walk (feature_flags.md): https on per platform, then
      `NATIVE_AUTH_SCHEME_FALLBACK_IOS=0`; measure Android's Auth Tab coverage (`native_auth` log, `begin` `offered`)
      before deciding `_ANDROID`. Open the two `.well-known` paths on lily first.
- [ ] Security follow-up (review of #530/#533, 2026-12-02): sign-out is a plain `GET /logout` without CSRF, on the
      web and in the apps (the menu sheet's Sign out) - a third-party page could sign a player out. Behaviour unchanged
      for now; move to a POST with a token (web header, More page / menu sheet, `NativeSignOutSubscriber`).
- [ ] iOS CI on Xcode 27+: GitHub's `macos-26` image has no Xcode 27 yet, so `ios.yml` falls back to the newest Xcode
      26.x with a warning. Apple refuses uploads built with an older SDK than iOS 27 from **April 2027** (ITMS-90725).
      Switch the runner label (`macos-27`) or install Xcode 27 in the job before March 2027
- [x] Store review, website side: Jan approved the privacy policy + Terms V2 on 2026-12-03, `LEGAL_TEXTS_V2=1` is live on
      production and sandbox (lily.srv `33bc1e9`); the iOS listings' `support_url.txt` point to the Help and support page
      (`contact`, every locale) since 2026-12-06 - they reach App Store Connect with the next version upload
- [ ] `LEGAL_TEXTS_V2` cleanup PR (`docs/features/feature_flags.md` "Remove when"): the `*_v2` keys become the texts in
      force, the old `content` keys, the parameter, the flag-off test and the `StoreBillingSettings` gate go; then drop
      the three `LEGAL_TEXTS_V2: "1"` lines from lily.srv `apps/myspeedpuzzling/compose.yaml`
- [ ] Legal review follow-ups after privacy sections 21-23 (`feature_flags.md` `LEGAL_TEXTS_V2`): the code side of a
      withdrawn photo consent (delete the entry's online photos on request - the texts promise it), clearing names on
      account deletion, iOS usage strings and the store privacy answers (another stream); whether the photos' basis moves
      from consent to legitimate interest (Jan's call); the e-mail audit cleanup (90 days) runs from a lily cron the
      repository cannot confirm
- [ ] Reports (`docs/features/content-reports.md` "Open"): an admin action that clears an avatar / bio / result comment;
      report on ratings, partner-finder listings, pair/team names, organisation pages; a queue for feature-request
      comment reports; a key-menu badge for pending reports
- [ ] Before the store submissions (branch review 2026-12-02, S5): ~~Sign in with Apple token
      revocation on account deletion (WP15)~~ done in #524 (best effort - identities whose last Apple sign-in predates it
      have no token; disconnecting Apple in settings does not revoke); guideline 4.8 - check which providers production has configured (Google on
      without Apple = rejection); tabs keep signed-in pages after sign-out - fixed for builds with the `auth-state`
      component (native-chrome.md WP14)
- [ ] Native chrome leftovers (`docs/features/mobile-apps/native-chrome.md`, 2026-12-02): a native share button on
      pushed puzzle / player / result pages (E §9 "Pushed screens"); the "≡" row menus as a native menu (E S9); hide the
      tab roots' H1 that repeats the native title; ~~the moderators' admin tools on the More page~~ done 2026-12-06 (the
      ☰ sheet's Admin section, one list with the web's key menu); the chat's typing indicator EventSource reopens after the background (the message stream does); a
      signed-in analytics studio in the system browser asks for a sign-in there (the ticket covers one request)
- [ ] WP16 (links stream): keep `/native/` out of the AASA / assetlinks paths - the system-browser hand-off URLs
      (`/native/browser/...`) must never open the app - and the `open_externally` content routes too
      (`NativePathConfiguration::EXTERNAL_ROUTES` / `DOWNLOAD_ROUTES`): without a ticket the shell opens their own URL
- [ ] Native chrome, from the PR #522 review: redeem a browser ticket atomically (`GETDEL` / a `SET NX` marker - two
      requests in the same millisecond both pass today, as in `NativeAuthHandoffStore`); a language change on the More
      page restarts no other tab; the bar's bell / messages icons update only on page load (no stream with the header
      gone) and the moderators' queue counts are not on the More page; a ticket whose page redirects sends the browser
      on without a session; Hotwire's outdated-WebView dialog (`webview_error_*`) is English only; `accept="image/*"`
      on the photo fields outside the add form (iOS would stop offering video - browser-test each), then the add form;
      one line for the Notes for Review about the microphone (the photo picker offers video)
- [ ] The apps' top bar: Jan picks variant 1 / 2 / 3 (`NATIVE_TOP_BAR_VARIANT`, docs/features/feature_flags.md), then
      the other two leave the template and the shells
- [ ] Social sign-in on a device (STATUS.md): one real provider round trip incl. the confirmation page's POST → 303 →
      custom scheme hop (iOS ASWebAuthenticationSession, Android Auth Tab + Custom Tab fallback); the claimed https
      callback (WP16) as the proper fix of the client-impersonation risk
- [ ] Push notifications (`docs/features/mobile-apps/push-notifications.md`): the offer "after the first saved time"
      (today: notifications page + Push notifications page); app icon badge count; team chat of competitions and
      comments have no notification type yet; a dedicated `push` queue if pushes ever wait behind e-mails on `async`;
      a "sign out everywhere" (when it comes) must call `PushDeviceRevocation`; after #525 merges, push taps go through
      its tab-settle router (PR #521 body "Merge notes")
- [ ] In-app store billing: drop the dead `membership.platform` column in the release after the billing server ships
      (kept one release for the blue-green swap - `Membership::$platform`, STATUS.md "In-app billing - server")
- [ ] In-app store billing leftovers: STATUS.md "Stream: billing" - admin assign / Google refund / cancel buttons,
      voucher defer for store subscribers, member statistics by billing source, 400-day prune of `store_notification`
      and deleted players' ledger rows, the store trial-ending reminder e-mail, README D5 / D6 text
- [ ] In-app store billing, App Store Connect (`billing-runbook.md` "As configured"): turn **Streamlined Purchasing
      off** after the 1.0 approval - the approved binary carries the `PurchaseIntent` listener (Apple step 12)
- [ ] In-app store billing: **re-run the Apple production test notification after the release** (billing-runbook.md
      Apple step 10 - the one sent before the app was live was answered 401) and check the `store_notification` row
- [x] In-app store billing: after `touch /var/lib/myspeedpuzzling/store-reconcile.on` on lily, **verify the store
      reconcile makes no Sentry noise** (hourly at :46 - no warnings while there is nothing to reconcile) - Google-only
      runs 2026-12-04 04:46 + 05:46 UTC: exit 0, synced 2, 0 warnings
- [x] Apps: `ChunkLoadError` from the JS error beacon (its first catch 2026-12-04, WEB-HJ/HK/HM) - not a page left open
      across a deploy but Google Play's pre-launch robot leaving `native_welcome` mid-load (the chunks were never
      requested). The beacon is quiet while a page is left or hidden, a reported chunk load is info (Loki only), and
      build hashes and chunk numbers are dropped from the message so one kind is one issue (native-chrome.md "JS error
      beacon")
- [ ] Store reconcile per store (architecture review R3-1, #561): **live 2026-12-04** - lily 426c49b runs
      `myspeedpuzzling:store:reconcile --store=google_play` hourly at :46, marker renamed back to `.on`, a manual run
      synced 2 Google rows with no warnings; after the App Store release drop `--store` so both stores are reconciled
      (billing-runbook.md "Cron")
- [ ] JS error beacon follow-ups (native-chrome.md "JS error beacon", R3-3): a Loki/Grafana alert on `native_app` lines
      per `app_build` per 15 minutes above a baseline; the bridge controllers reporting a missing shell reply after N
      seconds (`kind: bridge_timeout`, component + event names)
- [ ] "Please update" gate (R3-4): walk the update page once on both RC builds against the sandbox
      (`NATIVE_APP_MIN_VERSION_*=9.9.9` there, tap the store button - Android's `market://` routing is unverified, then
      clear it); give `android.yml`'s dispatch a required `version_name` input so a release cannot ship as "1.0.0" again

## Artists (`docs/features/artists/README.md`, P1 2026-12-01)

- [ ] Re-measure the artist tier of the puzzle text search (`PuzzleTextSearch::artistTest()`, docs/features/artists/README.md
      "P5") once a backfill fills `puzzle_artist` (> ~10k links): a 3-letter query matching most artists cost ~190 ms on
      12k synthetic links - then consider a word-start match or a cap
- [ ] Offer imported artist values as change proposals: the Puzzle Tracker `artist` column (not imported since P1) and
      the two players' private "Artist" fields - a player's value becomes a proposal the moderators review, never public
      by itself
- [ ] Backfill suggestions (Jan: not now): the image pipeline's `describe.artistSignature` on 6,432 of 44,956 analysed
      pictures (4,024 distinct values, noisy), and titles naming the artist (Jan van Haasteren 384, Kinkade 116) - as
      change proposals through the internal API

## St. Paul Winter Carnival 2027 demo (`docs/features/sandbox/README.md` "Demo events", `toolkit/STATUS.md` row CW, 2026-11-24)
- [ ] The organisers' answers to the open questions of their guide (sent with the demo) → adjust the definition / the sandbox event (Solo vs Family time, counts, divisions, missing-piece rule, tables)
- [ ] One ranking across rounds with different entrants (all teams of CHALLENGE / OPEN #1 / OPEN #2 on their shared puzzle) does not exist - a sum standing keys on the exact line-up; build only if they ask
- [ ] Participants sheet: typing a substitute over a team member leaves the replaced person in the round's "without a team" tray (+ a "1 without a team" warning) - offer "take them out of the round" right there
- [ ] Display leaderboard with columns `rank, name, table, result` renders the table after the time ("01:38 27") - check the column order
- [ ] Demo pair names from first names repeat with "(2)" at 60 pairs - cosmetic
- [ ] Rehearsal leftovers on the sandbox event: OPEN #2 tables 27-29 have results (finished, didn't finish, did not start), table 5 has the made-up substitute "Robin Example" (the replaced member in the tray)

## SPWS fast time entry (`docs/features/competitions-management/toolkit/fast-time-entry.md`, 2026-11-24)

- [ ] Real phones: iPhone Safari (numeric pad without Return - Review stays visible above it; a tap on minutes selects
      them after iOS placed its caret; the Copy/Paste callout over a selected part), Android Chrome with Gboard and a
      Samsung keyboard (composition on `inputmode=numeric`, no doubled digits after `compositionend`). Selenium cannot
      show the OS keyboard.
- [ ] Watch the first real judges: do they find "tap a part to fix it", or do they retype the whole time (5 digits)?
      If nobody uses it, the part edit could go (≈1.5 KB of the judge bundle).

## SPWS demo UX walk (`toolkit/STATUS.md` "SPWS 1:1 demo" row UX, `toolkit/spws-demo-guide.md`, 2026-11-24)

- [x] Event page: a signed-in competitor gets no "Your competitor page" link - they go through Competitors and find
      their name (alphabetical, 350+ rows at SPWS). A link on the event page / their own rows first on the list.
      → "Your competitor page" in Taking part + next to Competitors (`spws-demo-ux-leftovers.md` §1).
- [x] Judge, "Didn't finish" on a block before any puzzle is tapped asks "Pieces placed" (of what?) - preselect the
      puzzles in their order when the round solves all of them (K = N), or say "tap the puzzles first". → preselected
      in the round's order (`solveAllOrder()`, §3).
- [ ] Judge + desk: an unfinished block still reads as pieces placed ("1960 / 2000 pcs"); the judge typed the pieces
      missing (40) - show "40 missing" where the count was typed that way. Desk chips show "960 pcs" per puzzle.
- [x] Judge card "Which 2 puzzles? Tap them in solving order." + "Save puzzle choice" on a K = N block whose order is
      fixed by the rules - jargon for a nervous judge; say "Order solved" and hide the choice button when K = N.
      → "Order solved" + "Save order" (kept: it fixes a "Puzzle missing" entry), §3.
- [ ] Live control and displays follow the earliest upcoming round when none runs - before a block starts the hall
      screen shows the previous day's round ("Not started · 29 / 29 finished").
- [x] Displays (demo design data): leaderboard names truncated ("Hanna…") in the overlay sidebar and the hall top 10;
      empty overlay panels (leaderboard, "Just finished") cover a quarter of the camera picture at a round's start.
      → leaderboard `nameLines`, visibility "When results are in" (`has_rows`), demo designs use both (§4).
- [ ] Displays: the "--:--" idle timer reads as broken glyphs; overlay boxes sit 30 px from the edge (title-safe is ~5 %).
- [x] Stopwatch reveal list: an unboxed puzzle says "its picture on this event" although its picture waits for the
      results to be published. → `scope_unboxed.*` (§7).
- [x] Analytics studio row: "Line-up 0×" and "#3 1:00:19" wrap in their narrow columns → `as-list--teams` columns (§7).
- [ ] Analytics studio: the live list shows no "+1 piece missing".
- [x] Judge: typing `a1` highlights A1 but needs a tap or Enter (A10 … also match); opening an exact label at once
      would open A1 while the judge is still typing "a10" - an exact match could open after a short pause instead.
      → opens after 700 ms (`live_entry_table_pause.js`, §2).
- [ ] Standings: a substitute in a team splits its standing row into two line-ups, and with the no-show rule both rows
      get penalties (`lineupsInSomeRounds()` only warns) - decide how a substitute counts before the event.
- [x] Hub "When somebody picks a name": "Automatic" is selected while its note says "Now: Ask me first" - correct
      (automatic = ask while time proposals are on) but reads as a contradiction; say "Automatic (now: Ask me first)".
- [ ] Standings on a phone label rounds "R1 R2 R3" (Pairs R3 = Challenge 5) with no legend.
- [x] Results desk at 375 px on a teams round: four flags stack above the team name and the table scrolls sideways
      (Country column) - fold the flags into the row like the Pairs desk. → a named team's flags only on its members
      line (§7); the sideways scroll that is left: below.
- [x] Wizard start times: every day field starts empty - prefill the event's first day. → a picked day fills the empty
      rows below it (no made-up starts, creation-wizard.md; §7).

- [ ] An early stopwatch start beats the schedule on the event/edition timeline and the round results page
      (`EditionRoundDetail::startedAt()`), not yet on the events agenda (`/en/events` "Live"), the series page and
      "Manage events" - they read the schedule only (`spws-demo-ux-leftovers.md` §8.4).
      A published round ahead of its schedule is done everywhere "next / current" is decided (§9); those three pages
      have no "next round" and date by the schedule.
- [ ] Results desk at 375 px: the Pairs/Teams table still scrolls ~20-100 px sideways (the Qualified column and the
      per-challenge chips) - the teams' flags no longer stack above the name.

## SPWS 1:1 demo - unboxed per puzzle + wizard (`spws-unboxed-per-puzzle.md`, `spws-wizard.md`, 2026-11-24)

- [x] `DuplicateCompetition` copies no round puzzles, so per-puzzle "Unboxed" flags are lost on a copy (the round switch
      is copied) - said on the duplicate form + flash since package D (with puzzle labels and what each round keeps).
- [ ] Wizard (spws-wizard.md R10): a "Get ready" item "Same tables for the whole championship" once entries exist (the
      checklist's 2 statements are pinned - from the existing facts only); today a Review line says it.
- [x] Wizard: a Challenges block left "Decide later" loses its prefill on resume - package D reads the plan from the
      round's generated name (any locale); a renamed round still gets none.
- [ ] Wizard: labels / Unboxed of puzzles already saved are edited on the round puzzles page, not on the grid.
- [x] Internal API has no unboxed field - package D: `PUT /internal-api/rounds/{id}/unboxed`, `…/arrangement`, round
      `PATCH` `puzzleFormat`, reads `unboxed` / `tableLabels`.

## No barcode on the box (`docs/features/puzzle-approvals.md` "No barcode on the box", 2026-11-23)

- [ ] A merge keeps the survivor's confirmation only - a merged puzzle's "no barcode" is not carried over (any EAN of
      either clears it anyway). Carry it in `ApprovePuzzleMergeRequestHandler` + its revert if moderators ask.
- [ ] API v1 does not expose it (`PuzzleResponse` / `PuzzleDetailResponse` have `ean` only) - add a camelCase
      `eanAbsent` there if an app wants to stop asking players to scan such boxes.
- [ ] The scanner's audit change request (`LinkEanToPuzzleHandler`) records `originalEanAbsent = false` even when the
      scan cleared a confirmation - the history line shows the EAN only.
- [ ] Ask Vroni (or the moderators) for the list of known boxes without a barcode and confirm them in one go
      (internal API `eanAbsent: true` + approve), instead of waiting for players' proposals.

## Embeddable standing (`docs/features/competitions-management/standings.md` "Embeddable standing", real events L3, 2026-11-18)

- [ ] Browser walk: the embed in an `<iframe>` on another origin (a local HTML file / codepen), light + `?theme=dark`, phone width, a publish while it is open (the signal → refetch → "Updated at")
- [ ] Production: check that lily's nginx / bot-blocker adds no `X-Frame-Options` of its own to `/embed/` (it would block the frame) and does not challenge a framed request; decide whether the rest of the site should send `X-Frame-Options: SAMEORIGIN` (not done - could break pages framed today)
- [ ] Maybe: auto-height through `postMessage` (the organiser sets the height today)

## Participant import - team rows (`docs/features/competitions-management/participant-import-preview.md` "As built: team rows", 2026-11-18)
- [ ] Check the real Ticket Tailor export of St. Paul (column names, how an unanswered question is written - "", "-", "N/A") against the made-up one in `tests/Services/ParticipantImport/fixtures/`
- [ ] Per-member references (`member N msp` / `member N email`) - today members are matched by name (+ the row's country) only
- [ ] "Do not import" ticket types block full sync - decide whether their people should rather be kept on the event

## Divisions - after D1/D2 (`docs/features/competitions-management/shared-puzzles-and-divisions.md` "As built: D1 + D2", 2026-11-17)
- [ ] Results desk: a "Division" cell to put an entry into a division in place (A11 - today: the divisions page's internal API `PUT /internal-api/rounds/{id}/entry-divisions`, the sheet column comes with D3)
- [ ] The desk renders the Division column only when the round had divisions at page load - divisions added while it is open show after a reload
- [ ] Registration (managed) does not ask for a division (design §5 q8) - organisers assign them

## Competition toolkit v2 (`docs/features/competitions-management/README.md` "Competition toolkit", `toolkit/STATUS.md`, deferred list = `toolkit/R-review-and-plan.md` §3, 2026-11-17)

Ops steps of the rollout:
- [ ] After merging to main: `docker compose restart js-watch` on every dev checkout - new Encore entries `live_entry`, `live_entry_native`, `display` (the watcher does not pick up new entries)
- [x] Deploy: the reveal mode `stopwatch` is read by the new release only - nobody may choose it before the release is fully out (#406 is out; every organiser is offered it since 2026-11-17)
- [x] Measure time proposals on prod-like hardware: 40 simultaneous proposals had p95 ≈ 0.8 s on Docker-on-Mac (≈ 19 ms each under the event lock) → 100 ≈ 1.9 s vs the 500 ms goal; a per-round lock key needs Jan's OK (`official-results.md` "Time proposals") - **done by reliability T4: production mode, 100 proposals within 1 s p95 106 ms, the event lock held ~20 ms per save - no per-round lock needed**
- [ ] Real-device walks (no native apps exist - PWA only): iPhone Safari offline (airplane-mode reload → shell → save → synced), camera scan of every tag kind, an overlay in OBS 30+ over a colour source (transparent), a 1 h display soak with live results (memory flat), 300 competitor pages on one stopwatch start
- [ ] Browser walk of display live signals (D5) - the dev hub's origin blocked it
- [x] Displays: the `display_public` rate limiter of D §9.1 - **done in G3 (token + IP, 1200/min, 429 + Retry-After, the display waits it out keeping its picture - `displays.md`)**
- [x] Open the toolkit to every organiser - the organiser flag was retired on 2026-11-17 (`feature_flags.md` "Retired")

Analytics studio v2 (`competitions-management/analytics-studio.md` R3, R10, §11):
- [x] A prediction column / sort in the entrant list - **done in v2 V2/V3 (#426, #430, #434: warm on its own `analytics_studio` queue + lily `studio-consumer`)**
- [x] A public data-free signal on results and "Reveal now" instead of the 10 s poll (§11 Q4) - **done in v2 V1 (#424)**
- [ ] S3 walk gaps: a stopwatch push through Mercure reaching the page in a browser (the walk relied on the polls and the reveal timer), real phones/tablets, a 300-entrant round on screen

Open from the hardening list (`toolkit/STATUS.md` "Hardening list"):
- [x] Duplicate: rounds are copied without puzzles, so a `pick` round's copy is `total` - **said on the copy in G3 (form notice + flash; copying puzzles not built - secret reveal moments, `round-formats.md` "Known edges")**
- [x] C8 edges: a waitlisted member makes the line-up hash differ between phone and server (`live_entry_tag.js` vs `CompetitionLineupId`); "Open their round" from a tag URL asks "leave?" (`linkNavigation()` one-liner) - **done in H1 (line-up id from the server; tag links stay in the tool)**
- [ ] Panther `tests/Panther/LiveEntryOfflineTest.php` (R §4.4 step 4, C §7.4) does not exist - the offline flows were walked by hand only; write it or drop it from the plan
- [ ] Judge page leftovers: `?entries=0` is served but no client asks for it (C §1.3) - the conditional `entriesKnown` (v2 J2) replaced its purpose; `SnapshotStore.wipe()` has no production caller (`judge-offline.md` "Design vs build"). ~~`scanAfterSave` / `myTables` unused~~ - **used since v2 J3/J4**
- [x] A3 review: loop `testEveryNewReasonIsTranslated` over all 6 locales - **done in G3 (also `TimeProposalResolverTest`)**
- [ ] A3 review leftovers: ~~the JS twin `official_results_puzzles.js` lacks the PHP shape rules~~ (follow-ups FU-M #468: `shapeRefusal()` mirrors `RoundEntryPuzzles::fromWire()`, parity test; server-only edges in `round-formats.md`); a catalogue `pieces_count` change can make a stored unfinished record inconsistent - a clearer path than "Clear per-puzzle record" on the desk
- [x] C9 polish: proposer name on solo cards too (only pair/team today); document/decide "undo of a confirmation clears the result, the proposal stays confirmed" - **done in H1 (name on pair/team cards only) + H3 (an undone confirmation supersedes the proposal)**
- [x] B8 polish: pending/sending boxes in a neutral style (not `$primary` pink) - **done in H1**
- [x] Standings: drop the category badge when the standing's name already says it - **done in H1**
- [x] Decision "public pages never show Did not start" (STATUS): the competitor page still shows "Did not start" on published rounds (`GetCompetitorPage::entry()`, pinned by `CompetitorPageControllerTest`) and in the live/own states - drop it there (code + test) or revise the decision - **done in H1 (only the competitor themself sees it)**
- [x] Competitor page after a judge's undo of a confirmed proposal: the result is cleared, the proposal stays `confirmed`, and `proposalPanel()` (`assets/competitor_proposals_view.js`) keeps showing "Confirmed" with no result and no Stop button - the competitor cannot propose again (`competitor-pages.md` "Proposals end to end") - **done in H3 (superseded `result_cleared`, Stop shown again)**
- [ ] Local paratest workers: `PluralMessagesTest` / `XlsxSafetyTest` run out of memory (CI fine); `SandboxSimulatedResultsTest` failed once in CI - watch
- [ ] Not browser-tried yet: reveal while a judge's card is open, an offline group save (C10); the reveal checkbox end to end (A1, checkpoint 1)

From A1 (reveal at the stopwatch start):
- [x] Results desk: "Still hidden: the stopwatch was never started with Reveal" once the round's time is over (A §4.4) - **done in G3**
- [x] `PublishRoundResults` on a round with such hidden rows: "reveal them now?" checkbox after the publish (A §4.4, R §2.1.5) - **done in G3 (`RevealPuzzlesTheStopwatchMissed`, all rows or none under the round's locks, confirmed hash)**

v2 leftovers (`toolkit/STATUS.md` "v2", 2026-11-18):
- [ ] Tell Stop from Pause: a round paused overnight should stay "Now" on the competitor's page. In person "Stop" is always
  stored as a pause (`CompetitionRound::stopStopwatch()`), so a round that ended early looks the same. More than 12 hours after
  its start such a round is not even the current one: `LiveResultsCurrentRound` picks another, which live results and the
  displays follow too (2026-12-25)
- [ ] API: a secret puzzle that two rounds hold, both revealed by hand: the organiser's page asks about the other round before
  "Reveal now", the API says `held_by_another_round = false` and asks nothing. Left on purpose: a new 409 would break clients
  before the January events (2026-12-29)
- [ ] Real phones: continuous scanning on iPhone Safari + Android Chrome (camera stays warm, 90 s idle release, Low Power Mode, lock/unlock - `judge-device-checklist.md` 6a-6d); proposal puzzle chips on a phone (C3)
- [ ] OBS walk: standings, bracket, message + spotlight elements over a colour source (transparent); browser walk of C3 + S6
- [ ] Load: 500 viewers on one live standings page (`tools/competition-load/`, goal fragment p95 < 50 ms); a 300-entrant studio warm on production
- [x] chaos `s14_puzzle_splits` fails on a scenario race (reads the card once before the waiting split renders) - fixed in follow-ups FU-M #468 (`tap_split()` waits for an enabled "Finished now", the second tap for split 1)
- [ ] v3 list in `toolkit/STATUS.md` "v2" (table ranges per referee, typed splits, sheet per-puzzle editing, studio pair/team predictions, editor copy/paste/groups, per-display message overrides, live control for referees)

Deferred by design (R §3):
- [ ] Round formats: `every` as its own mode (= pick K = N today); ~~judge-side split times~~ (done 2026-11-17, real events W5 - round-formats.md "Judge split times"); ~~the participants sheet's per-puzzle popover~~ (done v2 C5 #439, read-only + desk deep link); ~~internal API **writes** of format/labels~~ (SPWS package D)
- [ ] Standings: ~~the `stages` classification and `numbered_across_stages`~~ (v2 S5 #447/#450); ~~`missing_rule = as_zero_pieces`~~ (real events W1); ~~a standings Mercure topic~~ (v2 S4 #428); ~~public `public_standing_state` JSON~~ (v2 S1); ~~"drop worst round"~~ (leagues S1: standings.md "Count the best N"); ~~season standings~~ (leagues, `docs/features/leagues/`)
- [ ] QR / competitor pages: the `cards` layout (tags + tents ship); ~~a `competitor_list` page~~ (v2 C1 #429/#437); ~~proposal puzzle choice (`ChangeTimeProposalPuzzles`)~~ (v2 C2 #436 + C3 #459); a per-entry private Mercure topic (polling today); ~~a 90-day prune of decided proposals~~ (follow-ups FU-M #468: `myspeedpuzzling:prune-decided-time-proposals`, lily cron daily 03:27, lily.srv 6851a4f)
- [ ] Judge page: ~~ETag/304 on the round state~~ (v2 J2: conditional entries instead of a 304); ~~continuous scanning with a warm camera~~ (v2 J4 #440); ~~a "My tables" filter~~ (v2 J3 #435); ~~a referees-page activity column~~ (v2 J1); organiser-assigned table ranges (v3); the one-tap proposal sweep (ruled out by Jan)
- [ ] Displays: ~~the standings/bracket overlay element~~ (v2 S2 #423, S6 #460); ~~multi-select / align / distribute; snapping to siblings~~ (v2 E1 #449); ~~live control (spotlight + message elements and page)~~ (v2 L1+L2 #451); ~~"Copy from another event"~~ ("Use a display from another event", 2026-12-30); "Add several dates" could take the last date's displays along; ticker `marquee`; more fonts; scenes, animations, 4:3/portrait, a series library

Event creation wizard (`docs/features/competitions-management/creation-wizard.md`, built 2026-11-17, W1-W6 + WF on main):
- [x] W4: Duplicate asks for the new date; editing an event's date moves its rounds
- [ ] Validate with 2-3 organisers (research §7) now that it is live - adjust from their findings
- [x] Extras all or nothing (`SaveEventWizardExtras`), a series' "When it happens" from the Dates rule (`SeriesScheduleText`), rounds added later join the full-category standings (`StandingsJoiningNewRounds`; steps offered, never guessed), cross-brand puzzle search (`puzzle_search_autocomplete`) - **done in G2**; the "Were you there? Link my results" entry on event/edition pages + the waiting-link note on result detail / My data - **done in G1**
- [ ] Open: "try" checklist items are tips without a tick (would need timestamps)
- [x] W9: the wizard is every player's "Add event" since WF (2026-11-17, no flag) - Jan decides when to retire the classic forms it still links (`add_competition?classic=1` "Use the classic form", "Add several dates" on the series page). Retired 2026-11-18 (follow-ups FU-W #471): `add_competition` / `add_edition` / `add_editions` redirect to the wizard (POST 303, nothing created), calendar path for "Something else", the classic form is the edit form only

## Bot-blocker trust cookie (`BotTrustCookieSubscriber`, `GetBotTrustEligibility`, 2026-11-16)

The app now mints `__bb_trust` only for eligible accounts, for 90 days, and expires the cookie of an ineligible account
and on logout - but expiring only reaches honest browsers. A copied cookie value is judged by the sidecar alone
(`server.js`: `issuedAt + TRUST_COOKIE_TTL_MS`, default 365 days, no issued-at cutoff).

- [ ] Box (lily.srv): set `TRUST_COOKIE_TTL_DAYS=90` for the bot-blocker, matching `BotTrustCookieSigner::LIFETIME_DAYS`
- [ ] Bot-blocker: reject a trust cookie issued before `BotTrustCookieSigner::TRUST_REVALIDATE_ISSUED_BEFORE`
  (`1794828600000`, 2026-11-16T11:30:00Z) - or rotate the trust secret on both sides at once - so cookies minted for
  throwaway accounts before the eligibility rule stop working

## Unfinished results - after step 1, isolation (`docs/features/competitions-management/unfinished-results-plan.md`, 2026-11-16)

Step 1 made an unfinished result (pieces placed, no time) no solve on the read side (`CountsAsSolve`). Readers that
list or show results were left for step 2 (display), the write-side ones for steps 3-4:

- [x] Step 2 (#397): the profile list's "only relax" filter is `SolvedPuzzle::isRelax()`; its tab counts stay the listed
      puzzles (a puzzle with only an unfinished result is a row of the list - the count says what the list shows);
      `SolvedPuzzle::$solvedTimes` is rendered nowhere, so "Solved 0×" never shows.
- [x] Step 2 (#397): the digest and "Your week" label an unfinished highlight (pieces placed + "Didn't finish within the
      time limit"); a part with no solve reads "N pieces", never "0 puzzles".
- [x] Step 2 (#397): the Players page's pieces milestone chip says "N pieces placed" - never a solve; no change needed.
- [x] Step 2 (#397): API v1/v0 results and the export carry `pieces_placed` + `finished_later_seconds`; v0
      `is_relax_mode` is false for an unfinished result.
- [x] Step 3: no edit surface destroys an unfinished result any more - `EditPuzzleSolvingTimeHandler` refuses it without
      `endsUnfinishedResult`. Step 4 (#400): the edit form edits it through `EditUnfinishedPuzzleSolvingTime` and ends it
      through `EditPuzzleSolvingTime(endsUnfinishedResult: true)`; API v1 `piecesPlaced` on create/update - the edit
      page's "coming soon" and the PUT refusal are gone.
- [ ] Step 4: My data's row sheet and cells still never ask for pieces placed (they keep the stored pieces and total) -
      decide with Jan whether My data edits them or links to the edit form.
- [ ] Step 4: the round hint uses the add form's rule for the edit form too - an edited result whose event is no longer
      publicly visible (or a series no longer public) shows no switch unless the result is unfinished already (then the
      switch stays, the save follows `forEditedResult()`). Revisit if an organiser hides an event with results.
- [ ] Step 4: the form tells nothing live when the switch is on and the typed total is within the limit - the save refuses
      it on the time field (422, "0:50:00 is within the 60 min limit"). An inline hint before saving is cheap if players
      trip over it.
- [x] Step 3: My data's row sheet and in-place cells save an unfinished result through `EditUnfinishedPuzzleSolvingTime`
      with its stored pieces and total - the pieces stay. Its time cells stay empty (a time typed there is ignored, as for
      a relax row) until step 4 decides whether My data edits pieces placed.
- [ ] Import: undated results of a sheet that is no known export are still refused row by row (`needs_exact_day`) - ask `undated_solves` there too (`UndatedSolvesCount`)
- [ ] Import: words of Puzzle Tracker's folders export in further languages, as real files show them (Sentry: "An export of Puzzle Tracker was not recognised")
- [ ] Re-importing our own results export (`KnownExportLayout`: a header it does not list is not imported) ignores the
      `pieces_placed` column - an unfinished row of a file comes back as a result without a time (into the same
      profile it should be recognised as the result that is there - `ImportNeverTwice::equal()` with no time on either
      side - not tested for this case). Writing an
      unfinished result needs its round with a limit, which a file does not name: decide with Jan whether such a row is
      left out with a reason or kept as a relax result.
- [x] Step 3: the claim screens (`event_result_claim/_result_summary`) show "412 / 500 pcs" for an imported unfinished
      team.
- [x] Step 3: the data import's "nothing to wish for" (`ImportNeverTwice::hasSolved()` + `GetImportAddScreen` `can_wish`)
      counts solves only - a puzzle with only an unfinished result is still something to wish for.
- [x] Step 3: an unfinished result's finished-puzzle photo is out of the image pipeline (`GetFinishedPhotosForAnalysis`,
      `PuzzleSolvingTimeRepository::findWithFinishedPhotoOfPuzzles()`, which stores the analyses). Lists that show a
      result's own photo (its row, the result detail) keep showing it - it is the player's photo of that result.
- [ ] An organiser changing a round after unfinished results were recorded (its limit removed, the puzzle taken out, a
      series edition re-matched by `SeriesEditionReconciler`): the stored rows keep their pieces and time spent, the round
      link follows `RoundResultsReconciler` as for any time. Nothing re-validates them; a My data save of such a result is
      refused with `unfinished_result.round_changed`. Revisit if it ever happens.
- [ ] Typed time limit (#506 PR 3): choosing a round for an unfinished result ("This was my round" -
      `ChooseSolvingTimeRoundHandler`) still refuses a round without a limit, though the result may carry a typed one -
      it could fill the round by `RoundTimeLimitFromResult`. Revisit when it happens.
- [ ] Typed time limit (#506 PR 3) - Jan's call: with an unknown limit the switch is offered for every event pick,
      whatever time is typed (a time within an unknown limit cannot be told). Keep, or show it only while the time is
      empty? *Since #506 PR 1 a changed (not removed)
      limit moves them (`UnfinishedResultsFollowRoundLimit`); one whose later total the new limit would cover keeps its
      old limit - logged (info), nothing else.*

## Event results import - claiming (`docs/features/event-results-import/README.md`, 2026-11-16)

- [x] "Not on our team" in the organizer's ⋯ menu (today only the links on the result detail)
- [x] Admin screen to lift a claim block (`Player::unblockEventClaims()` has no UI)
- [x] Profiles show "+N" for unclaimed teammates, like the puzzle page
- [x] Claims checked against blocks between the claimers of one result
- [ ] Jan to confirm: after "Allow claiming again" the old removals still count, so the next removal blocks again
  (`RemoveEventResultClaimHandler` counts every removal ever) - counting only removals after the unblock needs a column
- [ ] Later: venue series (D8), per-team claim codes, start time on organizer pages
- [x] Relay events (organizer, 2026-11-16): a team solves two 500-piece puzzles at the same time and only the total time is known - built 2026-11-17 as two linked results ranked by the total on the event, off the puzzle's pages (README "Relays", [solo-and-relays.md](features/event-results-import/solo-and-relays.md) §2). No combined catalogue entry
- [x] Relays: a claimed relay result read as a relax solve on the recent activity (Hub, profile, `/recent-activity`), the team page and API v1 - labelled "Relay · 2 puzzles · total" since 2026-11-17 (recent activity links the round, the team page the result detail = the round; API v1 result lists carry `relay_total_seconds`, additive)
- [ ] Relays: the results export (`export_puzzler_data_download`) still has an empty `seconds_to_solve` for a relay result, like a relax one - an additive `relay_total_seconds` column is allowed (data-export.md) but moves the pinned last columns of three format tests and My fields' header; and API v0 `/players/{id}/results` says `is_relax_mode: true` (deprecated API, left as is). Do it when an exporting player asks (Jan)
- [x] Recent activity offered Edit / Delete on every claimed imported result (`RecentActivityItem::isEditableBy()` did not know imported results) - since 2026-11-17 only "Remove from my profile", like the profile's ⋯ menu
- [x] Results import page wording: "2 teams" on a Solo event - since 2026-11-17 the list, the preview, the confirmation and the import's result count "results"; a relay's list line says "Relay · 2 puzzles"; the import's result names the round's category ("Solo results - new: 2")
- [ ] Relays: unfinished relay teams (time ran out) are a `problem` (`relay_needs_time`) - import them once an organizer asks
- [ ] Relays: "N results" of an event (`CountCompetitionResults`) counts a relay team once per puzzle

## Event results import - smaller teams (`docs/features/event-results-import/README.md` D10, 2026-11-16)

- [x] A single person (Team Size 1) at a Teams or Pairs event, and Solo events - built 2026-11-17 (README "A single
  person (Team Size 1) and Solo events", [solo-and-relays.md](features/event-results-import/solo-and-relays.md) §1)
- [ ] A round puzzle changed by hand on an imported event: its results keep the round (never reconciled), the next apply
  says `puzzle_changed_after_import` - fine while the sheet is the source

## Results import page (`docs/features/event-results-import/results-import-page.md`, 2026-11-16)

- [x] Sandbox for Sarah (delivery step 4): copy her account and organization, register her source there (done 2026-11-16)
- [ ] "Check sheet" has no rate limit (only the organization's team can press it) - add one if anybody hammers Google
- [ ] An admin's sync run after a check makes that check's events stale on the page ("check again") - fine while the
  page is the only way; revisit if the weekly sync comes
- [ ] Unclaimed teams' names are the only "who" on the preview; a claimer is never named - keep it so if claimers are
  ever shown there (blocklist, private profiles)

## Dependency upgrade leftovers (composer upgrade, 2026-11-16)

Majors and deprecations the upgrade left on purpose - each is its own change:

- [x] `league/oauth2-server-bundle` 2.0 (2026-11-16): secrets hashed on save, existing ones hashed by migration
  `Version20261116140000`, bundle on ^2.0 ([api/README.md](features/api/README.md#client-secrets-are-stored-hashed-since-2026-11-16-bundle-20))
- [x] Mercure protocol 1.0: hub 1.1.6 on lily (production + sandbox), the app on `protocol_version: 1.0` (`match=`,
  RFC 9068 tokens, `__Secure-mercure_access_token`, `turbo_stream_from()` in the messaging modals)
- [x] Mercure hub: `protocol_version_compatibility 8` dropped from both hubs on 2026-11-16 (lily.srv `e71bf3e`) - tabs
  still running the pre-1.0 JS lose live updates until reloaded
- [x] Mercure publishes are time-limited (2026-11-16): the hub's `http_client` is the scoped client `mercure_hub.client`
  (2 s silence / 3 s total, `config/packages/mercure.php`), so a hub that hangs costs a request 2-3 s instead of 60 s
  (every publish is fail-open); pinned by `MercureHubTimeoutTest`
- [ ] Doctrine ORM 3.8 / DBAL 4.6 deprecations: `orderBy()`/`addOrderBy()` with string directions (~50 calls) and
  `#[OrderBy(['position' => 'ASC'])]` on `TableRow`/`RoundTable` → `SortDirection`; `options: ['jsonb' => true]`
  (~37 columns) → `type: Types::JSONB` (same SQL - `migrations:diff` must stay empty; phpstan-doctrine needs a
  descriptor for `JsonbType`); schema editor API (`use_schema_editor_api`) only if a scratch-DB diff stays empty
- [ ] intervention/image: the Imagick `decodeAnimation: false` bug was fixed in 4.2.1 - decide whether to go back to
  `false` (`config/packages/intervention_image.php`), with a check of uploads on the sandbox
- [ ] Stripe webhook endpoint API version: move it from `2026-06-24.dahlia` to `2026-10-28.endive` (stripe-php 23's
  pin) in the dashboard, then send a test `customer.subscription.updated` and `invoice.payment_succeeded`
- [ ] Check `TerminateMembershipDueToDisputeHandler`: it reads `Charge.invoice`, which Stripe removed in API
  `2025-03-31.basil` - a lost dispute may never be traced to its subscription (look the invoice up through
  Invoice Payments by `payment_intent`)

## Ideas from players' spreadsheets (`docs/features/data-import/research.md` "What players track that MySpeedPuzzling does not", 2026-11-14)

Candidates for work of their own - none is part of the import. What each is and where it was seen:
[research.md](features/data-import/research.md#what-players-track-that-myspeedpuzzling-does-not).

- [ ] Players' ratings of puzzles and brands (how they liked it, how hard it felt, the cut and print) - the ready-made
  rating fields collect them privately; a shared rating is its own design
- [ ] "Where would my time have placed" at the event that used the puzzle
- [ ] The difference against my previous best on a repeat, and a history of my records on a puzzle
- [ ] My rank on a puzzle at the time I logged it (only the live rank exists)
- [ ] My own times in bands per piece count, and the same for pace
- [ ] Monthly average: all runs against first tries only
- [ ] "Days on the shelf" - solved minus bought (needs the ready-made "Bought on")
- [ ] What my to-do pile is made of: totals per brand and per piece count of the unsolved list
- [ ] Personal goals
- [ ] A puzzle solved over and over as a "project" with its curve
- [ ] The life of a copy: ordered → owned → passed on (wishlist, collection and sold/swapped are separate lists today)
- [ ] Facts the catalogue lacks, once enough players agree per puzzle: artist, year of release, material, piece style,
  shape

## Custom fields (`docs/features/custom-fields.md`, 2026-11-14)

- [ ] The values of a collection item go with the item when the puzzle is marked as sold or swapped - carry them
  onto the sold/swapped history and its export section (`sold_swapped`); then the ready-made field "Sold for" (taken
  out in the review of 1b: it would promise what the app drops) can come back
- [ ] One message for the comment, the copies and the fields of "Your copy" (today: a check, then
  `EditCollectionItemComment`, `ChangeCollectionItemCopies`, then `SetCollectionItemCustomValues` - up to three
  transactions)
- [ ] A rollback to an image from before the `rating` type breaks the manage page (and the forms) for a player who
  made a rating field - `CustomFieldType::from()` on an unknown type. Fail open there: skip a field of a type the
  code does not know
- [ ] In a real browser (1b, 2026-11-14): the rating's star buttons - in the add form's block, the values form of a
  result (page and modal) and "Your copy" of a collection puzzle: tap targets, the lit stars, "No rating", keyboard
- [ ] The `collections.edit_comment.*` keys are unused since "Your copy" replaced the "Edit comment" page (home
  collection S1) - remove them from the 6 locales with the locales pass
- [ ] `competition_teams.name_too_long` and `competition_teams.too_many` in `validators.*.yml` are unused since the
  participants spreadsheet replaced the pasted list of teams (#248) - remove them from the 6 locales with the locales pass
- [ ] In a real browser again after the review round (2026-11-14): the values form saved from the modal over the
  full-page result (the modal closes, the page refreshes with the flash) and from inside the result detail's own
  modal (the detail comes back with the new values); the 44 px button of the result block
- [ ] Reorder double-tap race: two quick taps on up/down post two forms built from the same list - the second swaps
  against an order that is already gone (the result is a valid order, just not the one tapped). Fix with the order the
  page showed in the form, or one request at a time
- [ ] Browsers without `:has()` (before Safari 15.4 / Chrome 105 / Firefox 121) show the "My fields" block of the add
  form in collection mode too - harmless (values posted from there are ignored), but it should hide: a target of the
  form's controller, when that controller is touched for another reason
- [ ] The edit-result form has no link to "My fields" (on purpose - nothing was added to it); add one if players miss it

## PhotoStash descriptions in Postgres (`docs/features/photo-uploads/README.md` "Where the stash keeps what", 2026-11-09)

- [ ] After release 2: one daily prune later, no `tmp-uploads/**/*.json` objects remain (the prune removes them by age)

## Recap settles XP itself (`docs/features/xp-levels/README.md` §Surfaces)

- [ ] A week after the deploy: share of `XpRecapCelebration` `settle` Live requests against `POST puzzle_add` saves in Sentry. Above ~20 % the consumer lags behind (one queue for e-mails, notifications, XP) - give progression its own queue/consumer
- [ ] Several `messenger-consumer` processes would break "XP lines exist, so the achievements were evaluated" on the queue path - settle regardless of lines on a fresh recap if that ever happens

## Result share image (`docs/features/result-share-image.md`, 2026-11-10)

- [ ] After a week of the `result_image` spans: draw the card in the background after the save if the `photo read` and
  `draw` spans still make the recap wait

## Activity feed statements (`docs/features/live-activity-feed.md` "Statement shape", 2026-11-09)

- [ ] `GetRecentActivity::ofPlayerFavorites()` in the `listed` + `selectFromListed()` shape like `forPlayer()` /
  `latest()` (1.65 ms planning, 8 relations), with a reference-SQL parity test for every column. It still joins
  `player_skill` without the pieces count - the day a second pieces count is computed it lists every time twice.

## Shown prediction model switch v3 → v7 (`docs/features/puzzle-intelligence/README.md` "The shown model switch", 2026-10-31)

- [x] Flip `PREDICTION_SHOWN_MODEL=v7` on lily.srv, then `backfill-solving-time-predictions --recompute-reconstructed`
  (prediction-history.md "Production run for the shown v7") - done ~2026-10-31 (every service of lily.srv's compose.yaml
  says `v7`, checked 2026-12-09). Since 2026-12-09 the recompute no longer touches shown predictions (frozen,
  prediction-history.md "A shown prediction is frozen")
- [ ] After the rollback window (proposed: 30 days without a flip back) remove the switch and the v3 shown path:
  `ShownPredictionModel` (keep `statisticalVersionSql()` / `RepeatResiduals::storedPersonalSql()` while v7-labelled
  shown rows exist - the time verification and the repeats' residuals read the statistical side row through them),
  the v3 branches of `GetPlayerPrediction::forPuzzle()`, `GetPlayerPredictions`, `GetPersonalEstimates`,
  `GetPuzzlePickerSuggestions` (`StatisticalInputsSql::centreSql()` then only for the time verification? - it has no
  other reader), the `$shownModel` constructor arguments, `.env` / feature_flags.md, `ShownModelV7Test`'s v3 halves;
  `PREDICTION_CANDIDATE_ROWS` then too (the candidate's rows are always written while it is shown)
- [ ] Decide whether the time verification moves onto the candidate (a `SuspiciousTimeClassifier::VERSION` bump and a
  dry run of its own - today it keeps the statistical model's expectations on purpose, suspicious-time-review.md)
- [x] Insights texts that describe the statistical model (methodology page, `puzzle_intelligence.methodology.*`) -
  rewritten for v7 (pace × difficulty × taste × context, the picture prior, the window's parts) with the estimate and
  expected texts (2026-12-09, insights-launch-prep)

## Finished-puzzle photos as a second view (`docs/features/insights/finished-photos.md`, 2026-10-27)

- [ ] lily.srv cron `0 4 * * * … myspeedpuzzling:prune-finished-photo-analyses`
- [ ] First production `puzzle-vision finished-photos --profile m3-solo` run after the deploy (~34k photos, ~12-15 h,
  GPU - when `describe` is done); then the nightly derive records difficulty_prior 1.3.0 and the gates re-measure it
- [ ] Re-measure on the gate record: 500 box / assembled with a view, and the k = 1-4 blend with the new shrinkage target
- [ ] The seam-grid (cut) numbers for new brands without a brand × size offset, and as a taste-model input

## Sell/swap requests (`docs/features/marketplace/12-listing-requests.md`, 2026-10-27)

- [ ] Bulk *add* to the own sell/swap list (feature request 019d1fda, Mathew N's comment): an "Add to sell/swap list…" action in the collection pages' selection bar - one type and condition for all, a price per puzzle. Bulk remove shipped in 26e7f64bd
- [ ] "Mark all agreed as sold to {buyer}" on the request page, if sellers ask for it (today one button per listing)

## Profile results by placing (`docs/features/profile-results-placing.md`, 2026-10-27)
- [ ] Placing on the pairs and teams tabs: rank of the exact pair/team (`puzzling_team_id`) on the puzzle's pair/team board, then the same sorts, chips and median line as solo. Pair/team rows show no rank today, so the rank chip comes first; the solo LATERAL count in `GetRanking::rankings()` is the pattern (feature request #292 asked for solo only)

## Candidate prediction model v7 (`docs/features/puzzle-intelligence/README.md` "Candidate v7", 2026-10-27)

- [ ] After the deploy: the candidate fit once by hand (creates the v7 fit and `candidate_pace_offset`), then the
  backfill with `--candidate` for the v7 rows (prediction-history.md "Production run for v7")
- [ ] 1500+ pieces at k = 0: +2.6 % on the June split (37 rows), -2.4 % on April (54) - bias -2.7 → +2.2 %; the k = 0
  centre offset falls back to the size group's below 200 first tries. Check on the live rows; a pooled k = 0 offset for
  1500+ and odd sizes if it holds (odd sizes at k = 0: +1.5 / +1.0 % on 133 / 173 rows)
- [ ] The image estimates are trained on the shown (raw-pace) indices; the candidate's adjusted indices sit 0.035 log
  below them on average (the mean offset) (the centre offsets absorb it). When the labels move to the candidate's indices (review P6),
  train them on the adjusted ones

## Candidate prediction model v6 (`docs/features/puzzle-intelligence/README.md` "Candidate v6", 2026-10-27)

- [ ] After the deploy: the candidate fit once by hand (writes the v6 fit), then the backfill with `--candidate` for the
  v6 rows (prediction-history.md "Production run for v6")
- [ ] Unboxed first tries after April 2026 scatter more than the window's: the April split's unboxed 80 % window held
  75.9 % (80.1 % in the window) - fit the unboxed variance on a longer lookback (all unboxed first tries of the last 24
  months, their predictions as of each) once the live rows confirm the drift
- [ ] 1500+ pieces at k = 0: the image interval widened their windows on the June split (173 rows, 78 → 82 % in the 80 %
  window, interval score +1.4 %) - check on the live rows; a size-group reference for the interval if it holds

## Candidate prediction model v5 - the taste factor (`docs/features/puzzle-intelligence/README.md` "The taste factor (v5)", 2026-10-27)

- [ ] After the deploy: the candidate fit once by hand (writes the v5 fit and `candidate_player_taste`), then the
  backfill with `--candidate` for the v5 rows (prediction-history.md "Production run for the taste factor (v5)")
- [x] Unboxed first tries read their taste state from the served W (not cross-fitted): their 80 % window held 75.9 %
  on the April split (v4 78.3 %). Measured with v6: cross-fitted states pick the same window on both splits - not the
  cause (README "Candidate v6"); the rest moved to the v6 section
- [ ] A first try enters the player's taste state only with the next daily fit - fold new first tries in between (the
  15-minute refresh) if the live rows show the lag matters
- [ ] Launch (Jan): taste explanations ("you are quicker at photos") only for players with ≥ 30 first tries and a
  split-half stable sign (time-model review §4.5 step 4); the Picker's `centreSql()` twin needs the state + factors

## Candidate prediction model v4 (`docs/features/puzzle-intelligence/README.md` "The candidate model (v4)", 2026-10-27)

- [ ] After the deploy: the two cron rows (`fit-candidate-prediction-model` 04:41, `refresh-candidate-prediction-evidence`
  every 15 min), the candidate fit once, the backfill with `--candidate`, then `PREDICTION_CANDIDATE_ROWS=1`
  (prediction-history.md "Production run for the candidate")
- [x] The shown fit (`fit-prediction-model`) peaks at 434 MB resident in the 512 MB container: the candidate's levers
  (`CursorRows` for the qualifying first attempts, releasing what later steps do not read) would take it under 350 -
  a change to the shown path, so its own PR with the fit compared before / after. Done 2026-10-27 (branch
  `v3-fit-memory`): 348-386 → 265-268 MB VmHWM on the production copy, every output the same to the bit
  (README "Memory of the daily fit", `ShownModelParityTest`)
- [x] The 15-minute batch's peak is its derived metrics step, not the prediction model: ~420 MB resident on the
  production copy (`DerivedMetricsCalculator::preloadAllData()` keeps one array per solo solve, ~200 MB in PHP, and
  reads the statement buffered, ~100 MB more in the client library) - a cursor plus columns would take it to the
  ~230 MB of the difficulty and prediction model steps; check the `web` container's limit first (README "Memory of
  the daily fit"). Done 2026-10-27 (branch `batch-derived-metrics-memory`): improvement ratios, derived metrics,
  skills, ratings and baselines were at 300-429 MB too; the whole batch 428-429 → 228-229 MB VmHWM on the production
  copy (its peak is now the difficulty step), every table the same to the bit (README "Memory of the 15-minute
  batch", `InsightsBatchParityTest`)
- [x] Puzzles players disagree about most (dispersion ≥ 0.02): the weighted mean is 2.9 % worse than the shown median
  there - a robust index weight measured with v6 and left out (README "Candidate v6": −2.4 % there, ±0 overall, odd
  sizes worse, O(k²) per as-of moment)
- [x] k = 0 dispersion from the picture's look-alike numbers (F8) - built in v6 (the picture term)
- [x] Launch - done another way: v7 shown through `PREDICTION_SHOWN_MODEL` since 2026-10-31, no bump. The plan was: one `MODEL_VERSION` bump making v4 the shown model - shown difficulty / tiers stay the median until
  decided; the Picker's `centreSql()` twin then needs the candidate's evidence columns

## Background batch queries (`docs/database-indexes.md` `custom_pst_qualifying_first_attempt`, 2026-10-27)

Measured on production 2026-10-26 (`log_min_duration_statement = 500`) and a local copy; what was left as it is:

- [ ] `puzzle_solving_time` autovacuums every ~20 % of changed rows: last vacuum 2026-10-19, 73.5 % of the heap
  pages all-visible on 2026-10-26 - but the new index's scan fetched 307,796 of 465,662 rows (66 %) from the heap on
  production right after the deploy (the active players' pages are the ones changed), so it gained ~14 % there instead
  of ~35-50 % on a vacuumed copy; `custom_pst_solo_board` of the Times boards is in the same position. Now: a manual
  `VACUUM (ANALYZE) puzzle_solving_time` (no blocking, ~228 MB heap). Lasting: a per-table setting like notification's
  (`Version20261026235000`) - ~58k row updates a day, so e.g. 2 % - measure the boards and the batch before / after
  (analyze alone is every ~1 % since `Version20261111130000`, for the month lists' estimates - vacuum is still 20 %)
  - [x] The lasting setting: vacuum and insert-vacuum every ~2 % instead of the server's 5 % (`Version20261117170000`, analyze stays 1 %)
  - [ ] After its deploy: `last_autovacuum` of `puzzle_solving_time` every few days, and the Heap Fetches of the
    insights batch's first-attempts scan and the solo boards against the numbers above
- [ ] `recalculate-community-stats` (~3 s a run on production): the `community_player_stats` upsert (1.2-1.45 s) and
  the moments' running totals (1.4 s) aggregate every result of every (candidate) player, pairs and teams expanded from
  JSON - no index helps a full aggregate. Splitting the moments' windows at `:since` (results before it only counted)
  gives identical moments but only ~15 % locally, as reading and expanding the results is the cost. The real fix is
  incremental stats (only players whose results changed, plus the rolling 7 / 30 day and month windows) - a redesign,
  only if the run time ever matters
- [ ] `reconcile-round-results`' series pick statement (0.4-0.55 s): one lateral answer per pick over every edition
  (6,552 picks x 349 editions on 2026-10-26, ~0.06 ms each) - it grows with picks x editions. Fine for now; if it
  passes a few seconds, evaluate the rule per (series, puzzle, category, day) once instead of per pick

## Notifications (`docs/features/notifications.md`, 2026-10-26)

- [ ] lily.srv cron: `myspeedpuzzling:prune-read-notifications` daily. Run it once by hand after the deploy (~2.95M
  rows, 1–3 min), then `VACUUM (ANALYZE) notification` from the infra session
- [ ] Unread notifications of players not seen for a long time (488k rows, 1,097 players): prune them too?
- [ ] Index `(player_id, notified_at DESC)` if the heaviest readers' 40 ms (a top-N sort of their rows) still matters
  after the prune
- [ ] A fold counts only the rows that were read (20 in the dropdown, 30 a page): somebody's 25 finishes of one day say
  "20 puzzles" in the dropdown and are split by "Show more" on the page - only if it turns out to matter
- [ ] A player without a name shows as the bare code (`lxtxpk`) on bell rows and their pushes, the chat header and
  the conversation list (`GetNotifications` / `PlayerNotification::fromDatabaseRow()` / `GetConversations` fall back
  to `code`); the rest of the site and the chat/followed pushes show `#LXTXPK`.

## Wishlist availability and ask to borrow (`docs/features/wishlist-availability.md`, 2026-10-26)

- [x] lily.srv cron: `myspeedpuzzling:expire-borrow-requests` daily, 05:41 (lily.srv 2c1c5b5, installed 2026-10-26)
- [ ] Look at the numbers after a few weeks (requests sent, answered, lent) - widen "who can be asked" beyond favorites?

## Partner finder (`docs/features/partner-finder.md`, 2026-10-22)

- [ ] Look at the page with ~100 real listings on a phone once there are some (details panel)
- [ ] The filters into the address, so Back brings them again as on the other lists filtered in the browser (`docs/design-system/filters.md`)

## Wasgij, multipacks and reverting merges (`docs/features/wasgij-and-multipacks.md`, 2026-10-22)

- [x] Boxes with several puzzles: decided 2026-12-22 and built in five parts (`docs/features/multi-box/README.md`) - all
      five done (boxes exist, linking + moderators, scanning + adding, collections, the picture of the box)
- [ ] Maybe: cut the puzzles' pictures out of one photo of the box - only after a read-only trial on real photos
- [ ] "More from this box?" comes only after a saved time or tracking - adding a new puzzle straight to a collection has no such page
- [x] Walk the box strip in both app shells (2026-12-23): a puzzle opened by a deep link on Android has the puzzle list under it, so a tap that replaces the page and then Back never shows an empty tab
- [x] A shared link to a box page (`/en/box/{id}`) opens in the browser, not in the apps: add the route to `NativeAppLinks::ROUTES` + the Android manifest filter with the next app version (app 1.5.0)
- [ ] Known and accepted: a box split between a merge and its revert - the puzzle returns to the original box, a moderator edits it
- [ ] Decide Wasgij (the image is not the puzzle, solution picture = spoiler) - open questions in the doc
- [x] Duplicate checks (merge review, `duplicate_puzzle_signal`, approval queue) must not offer merging puzzles of one box
- [x] Production cron for `myspeedpuzzling:detect-puzzle-boxes` (daily 07:48, `lily.srv`, since 2026-12-23)
- [ ] **"Revert merge"** on an approved merge request - **admins only, never moderators** (own access rule above the
      moderators' `^/admin/puzzle(s/|-((change|merge)-requests…` rule): recreate the deleted puzzles with their ids,
      restore the survivor's fields, move back every migrated row still on the survivor (report the rest), delete the
      redirects, reject the request with a reason for the reporter, record a `merge_reverted` decision, recalculate
      statistics/karma/XP. First extend `puzzle_merge_audit` to snapshot every puzzle column (`approved_at`,
      `approved_by_id`, `names_changed_at`, `image_upload_metadata`, …) and the full rows dropped as duplicates (today
      only their ids - not recoverable). The 2026-10-19 Christmas 10 merge was reverted by hand (steps in the doc)
- [x] Christmas 10 + 16 labelled "… - box image" / "… - non box image" (4 proposals approved 2026-10-22)
- [ ] Reject Rozebeest's pending proposal `01a1607a-f950-7189-ab13-b68a0150f541` - it puts "- BOX IMAGE" on the
      Wasgij entry `0191be5d…` (now "non box image"); approving it would overwrite the correct name
- [ ] Second look at the six "Look out Below!" advent calendar merges of 2026-10-16 (day numbers differ: 1→19, 2→7,
      6→12, 6→10, 9→15, 3→9) - one puzzle per day, so possibly wrong merges
- [x] Interim naming convention ("… - box image" / "… - non box image") into the moderators' guide (situation `s-multipack`, 2026-12-04)
- [ ] Label the other existing box image / Wasgij pairs with that convention

## What an uploaded picture's file carried (`docs/features/upload-image-metadata.md`, 2026-10-21)

- [x] The browser shrinks photos over 500 KB before upload (add/edit-time form, multiscan) and the canvas re-encode
      drops all EXIF - read in the browser first (`assets/photo_metadata.js`), sent with the upload start / form,
      stored with `source: browser` when the server sees no EXIF itself (2026-10-21, "Read in the browser")
- [ ] Time verification / duplicate results: read `finished_puzzle_photo_upload_metadata.capturedAt` next to `finished_at`
- [ ] Image pipeline: use `uploadMetadata` of the work list as the photo-vs-artwork prior

## Puzzles needing improvement (`docs/features/puzzles-needing-improvement.md`, 2026-10-21)

- [x] Add puzzles whose picture needs replacing (own badge, same row + "Suggest a change"), not by priority yet -
      promised to Laëtitia for the week of 2026-10-26 (mail #351, follow-up F164: tell her when it is live)
      Built in PR `improvement-page-images` (2026-11-23): `crop_trust` `resolution` badge for everybody, wrong picture
      for moderators - mail her once it is live

## MSP Rating history (`docs/features/msp-rating-history.md`, 2026-10-20)

- [x] After the deploy: `myspeedpuzzling:rerank-rating-snapshots` once on production, before the next weekly digest (run 2026-10-20; re-run 2026-10-21 wrote 0 places, cleared 0 - history matches the ladder)
- [ ] "Why did my place move" on the own rating card - store the portfolio entries per day (or the day's points per entry) first
- [ ] Ladder milestones (top 100, best place ever) as player moments on the Players page / future Hub feed
- [ ] Rating lines side by side on Compare's Charts tab
- [ ] Season 1: formula, rules (only times after the start), the season switch on the ladder - newsletter first

## Moderator invitations + guide (`docs/features/community-moderators.md`, 2026-10-20)

- [ ] Simona's day-to-day routine into the guide: the "TODO, sorry :-)" notice in section `#day-to-day` of `templates/moderators/guide.html.twig` (order of the queues, how she checks a box - which sites/searches, typical cases and their answers)
- [ ] Screenshots of the queues in the guide (the red TODO box under "Your tools") - once the routine is written, so they show what it describes

## Photo uploads on slow connections (`docs/features/photo-uploads/README.md`)

- [ ] **2026-10-25** (a week live, Claude does it): read the `photo_upload` channel in Loki - `event=save outcome=failed`
      per day (should be ~0), `event=upload outcome=failed` by `reason`, how often `photos_in_form > 0` (the plain path
      still used), p95 upload `duration_ms` - tune the backoff / stall numbers and the Loki alert thresholds below.
      Between reviews the Loki alerts (lily.srv `log-alerts.yml`, group `myspeedpuzzling-photo-uploads`, 2026-10-18)
      e-mail on: ≥ 3 failed saves in 6h, > 30 % of saves falling back to photos in the form, > 15 % of uploads failing.
- [ ] The alert MspPhotoSavesFailing counts events, not clients - one player tapping Save 11 times fires it (count
      distinct clients). Found 2026-11-14 (README "A photo the phone cannot read"); the rule lives in lily.srv.
- [ ] A week after "A photo the phone cannot read" is live: count `event=photo_dropped` by `detected_on` and `reason`,
      and `event=save` with `failure=photo|either` - does `unreadable` (a photo with bytes the browser cannot read)
      ever happen, and is the "Save without the photo" offer used (`dropped_on=save_without`)? Still unknown: why the
      browser aborts a request carrying an empty file - read the `error` texts.
- [x] lily.srv: deny `tmp-uploads/` in the images nginx like `online/` (kept and background-uploaded photos are private
      for 24 h; the tokens are unguessable, but nothing needs to serve them publicly).
- [x] lily.srv: Traefik `readTimeout` 180 s (applied 2026-10-18; already planned for the maintenance window) - the plain form path still
      exists as the fallback.
- [ ] The other photo forms (moderators' puzzle forms, "Suggest a change", a round's new puzzle, event / series logos)
      still send photos with the form - GitHub issue #266 (full context) - give them the background upload when one of them shows up in the telemetry
      (`submit_prevention_controller.js` takes the same `upload-url` values; FormPhotoStash already restores tokens).
- [ ] Nothing typed survives closing the tab or the phone killing the browser while the camera is open - a draft of the
      add form in sessionStorage (like multiscan's tray) would cover it; the photos are already server-side by token.

## Online competitions - join link and simple timer (`docs/features/online-competitions/join-link.md`)

- [ ] Real-phone pass in the iOS and Android apps (join page, You're in, compete page with the simple timer, Finished
      and undo) - walked in a desktop Chrome with phone emulation on dev 2026-12-10 only.
- [ ] The `scheduling_unavailable` texts (see the round clock section) - drop them with the next texts pass.

## Online competitions (`docs/features/online-competitions/`, round clock - stream D)

- [x] Open the scheduled start ("Start in 10 s", "Start at a set time", "Cancel the start") to every organiser: done
      2026-12-09 with the retired flag `ONLINE_ROUNDS_FOR_ORGANISERS` (join-link.md D1). The `scheduling_unavailable`
      texts (`competition.stopwatch.flash.*`, `online_rounds.control.error.*`) are no longer produced - drop them with
      the next texts pass.
- [ ] The acting player of a scheduled start and of a cancel is carried by the messages but not stored anywhere yet
      (no column) - add it when the control room or the review needs to say who started a round.
- [x] A stopwatch page left open across the deploy that added the CSRF token fails its first action (Start, Stop,
      Reset: "the page was open too long") - a reload fixes it. Fine, but never deploy during a live event. Gone: that was the one deploy that introduced the token; the Test Cup #1 rehearsal (stream RH, 2026-10-14) restarted the app twice mid-round and pages opened before worked on their first action (End now, Stop).

## Online competitions - participant API and evidence storage (`docs/features/online-competitions/`, stream A)

- [x] lily.srv: a daily cron row for `myspeedpuzzling:prune-online-media` (periodic photos after 30 days, the rest - added 2026-10-13 (lily.srv a1f9fb6), the command verified on production
      after 365, then the orphan sweep of `online/`) - the orchestrator adds it with the deploy.
- [x] Before Test Cup #1, with Jan's OK: `myspeedpuzzling:online-media:cors --apply` on production (the bucket CORS
      rule for the phones' PUT + the review's GET from the site's origin; keeps the bucket's other rules - run it
      without `--apply` first to see the rule). Done 2026-10-14 (Jan's OK): applied; a preflight from the site's origin answers 200 with the headers, another origin 403.
- [x] The images proxy (`img.*/original/<key>` through imgproxy) can fetch ANY key of the bucket, `online/…` evidence
      included. The keys are unguessable (UUIDv7 in the path), but before any public use deny the `online/` prefix in
      the images nginx (lily.srv) - or move the evidence to a bucket of its own. Done 2026-10-14 (lily.srv `2b90668`): `online/` refused under `/original/`, `/puzzle/` and any `plain/` source, and only `plain/` sources accepted (the base64 form would bypass a path rule) - verified on production (404). 2026-12-06 (lily.srv `5ef6806`): that check passed a base64 source with a segment reading "plain" - now an allow-list of `/preset:<name>/plain/`, `/original/`, `/puzzle/`.
- [x] Spike S5 (`spikes.md`): does Hetzner Object Storage enforce a signed `Content-Length` / `Content-Type` in a
      presigned PUT (MinIO does: another length or type is 403 SignatureDoesNotMatch)? If not, VerifyOnlineMedia's
      size/type check is the only guard - it deletes what was not declared. **Yes** (production bucket, 2026-10-14): a presigned PUT signed for 100 B `image/jpeg` accepts exactly that (200); 200 B or `text/html` → 403 SignatureDoesNotMatch. VerifyOnlineMedia's check is the second guard, not the only one.
- [ ] Ops note for the test cups: `VerifyOnlineMedia` (a HEAD per uploaded object) runs on the shared `async` transport
      with e-mails, XP and badges. It no longer holds a phone up - the pending-upload cap counts only what the phone has
      not uploaded (stream P1F) - but a backlog delays the review's checked sizes and the deletion of objects that are
      not as declared. Expect ~3.3 checks/s per 100 participants (a periodic photo every 30 s), ~10/s in the 3 minutes
      before GO; watch the `async` queue depth during the cup and add a consumer (or a transport of its own) if it lags.
- [x] Traefik's access log (lily.srv) writes the full path, so the personal links' tokens of `/api/compete/<token>`
      and `/<locale>/compete/<token>` (`/soutezit/<token>`) land there - redact them in the access log config (the app
      redacts its own logs and Sentry: OnlineTokenRedactor). Done 2026-10-14 for Loki (lily.srv Alloy `stage.replace` - verified `/api/compete/[redacted]/state`); the raw access-log file on the box keeps paths (CrowdSec reads it) and is not rotated - lily.srv backlog.

## Online competitions - control room and review (`docs/features/online-competitions/`, stream C2)

- [ ] Referees can't review online rounds yet (evidence photos stay with organisers: the review needs
      ONLINE_ROUNDS_MANAGE besides COMPETITION_RESULTS_ENTRY) - decide before public use; letting them in is one
      condition in `OnlineOrganiserApi` and the review pages' voters.

## Online competitions - load and storage failover (`tools/online-load/README.md`, `spikes.md` S5, stream LT)

- [x] lily.srv (Jan's yes): route `/api/compete/*` and `/-/time` like `/api/v` - past the bot-blocker (90/min per IP +
      browser) and out of CrowdSec's captcha, before the first online event (a club on one Wi-Fi would be blocked). Done 2026-10-14 (lily.srv `2b90668`, router `myspeedpuzzling-compete-api`, `myspeedpuzzling-api-edge`, on the web service): 120 × `/-/time` in < 1 min from one IP + iPhone UA = 120 × 200.
- [x] A timeout on the phone's upload request (a hanging store took 41 s to switch to the second store - each phone
      waited for its connection timeout). Done (stream P1G): `media_outbox.js` aborts a PUT after 15 s + its body at
      32 KB/s and reports it like "no answer" with a fresh URL at once - a hanging store is left in ~17 s (harness).
- [x] Mark upload rows abandoned after a failure, so the review doesn't show them as pending. Done (stream P1G):
      `online_entry_media.abandoned_at` - set by the presign that names the given-up upload, else by the daily prune
      (nothing in the store 30 min after); the review says "never arrived". Run `myspeedpuzzling:prune-online-media`
      after an event's round if its review should say so before the night's run (safe at any time).
- [x] Probe the primary store before the circuit breaker closes again (now it closes after 60 s and one round of
      uploads fails before it reopens). Done (stream P1G): a HEAD of a key nobody writes, one request at a time; no
      answer = open another 60 s.
- [ ] The production load run at a quiet hour (Tue/Wed 05-07 Prague) with Jan's OK - plan in the README.
- [ ] At ~1,000 open phones a settings save makes every phone fetch its state within ~1 s (the `online.settings` push only carries the hash) - put the phone's settings into the push itself before a large event (Phase 4).

## Online competitions - live video on the participant page (stream VP)

- [x] Changing "Live video" / "Participants see each other" / the detection mode on the online timing page reaches a phone only at its next state fetch (start, return to the page, reload) - bump the round's state hash / publish on the stopwatch topic when the settings change. Detection also needs its parts on the page: a page rendered with detection `off` stays button-only until reloaded - tell the participant to reload (before GO) or render the detection parts for every online round. *Done (stream SP, 2026-10-14): a `settingsHash` in the state and the heartbeat + an `online.settings` push after every save - open phones apply video / see each other / the studio / the time's-up measure within a second (README §5.3); the detection mode is fixed from GO until a Reset, a page loaded with it `off` offers "reload to use it" before the start.*
- [ ] Real phones (`device-test.md` steps 25-37): the host's voice on iOS Safari waits for "Tap here once", the ducking around the beeps, the studio microphone added while the camera is open (earpiece vs speaker), mobile data + strict networks (TURN).

## Online competitions - hands-up detection on the participant page (stream P2I, README §5.7)

- [x] Serve the detector's files ourselves before the cup that turns detection on (Jan: open source **and self-hosted**) - stream MH, 2026-10-14: the production image carries `/online-detector/1.1.0-pose-lite-1-gesture-1/` (the npm tarball + the models, checksums verified at build, immutable, brotli), `ONLINE_DETECTOR_BASE_URL` switches (README §5.7 "Downloads").
- [x] Not online-specific (found by stream MH, 2026-10-14): the production image carries npm's download cache (`/root/.npm`, ~113 MB) from the asset build - `npm install` + `npm run build` then `npm cache clean --force` in the same `RUN` (or a cache mount) would drop it (`docs/ci-pipeline.md`, image tuning). Done 2026-10-14: `npm cache clean --force` in the install's `RUN`.
- [ ] The detector's Caddy rule is a site block for a path (`:8080/online-detector/*`), because the base image imports `Caddyfile.d` outside its `:8080` block - Caddy calls a path in a site address deprecated. Move the import inside the block in MySpeedPuzzling/Docker, then make the rule a `handle` (`OnlineDetectorCaddyRuleTest` catches a Caddy that drops it).
- [x] The reviewer's "G - the photo shows a gap" is not stored: keep it per candidate (a participant's premature raise vs a detector's false raise) - the accuracy report's "false raises" count both today, and the Phase 3.5 dataset needs the verdicts. Done 2026-10-14 (stream RG): `online_review_moment_verdict` per moment (raise or tap), "Gap" in the review's moments list, "Not a gap"; the accuracy report splits premature raises from false detections and counts premature taps (README §5.9).
- [ ] Older iPhones: the worker keeps both models (pose + gesture) loaded all session so "Test again" works - measure memory / reloads on the real-device pass (`device-test.md` 38-52); load only the chosen view's model if it hurts.
- [x] A phone that reloads for finish detection (the banner of stream SP) after "I'm ready" lands on the waiting screen and detects untested with the default `angled` view - offer the set-up test ("raise both hands") on the waiting screen while the round has not started. Done 2026-10-14 (stream RP): the waiting screen shows the checklist's "Finish detection" row with **Test** for a device that never passed (untested / failed - a skip stays the participant's choice) while the round has not started and the test fits before the countdown; never started by itself, never blocking; the countdown or a practice ends a test untested (`compete_detection.js` `waitingOffer()`).
- [ ] The set-up test keeps the first view whose hold completes - an incidental raise during the automatic test can pick `topDown` for an angled phone. Revisit with the footage.

## Online competitions - the completeness check (stream P3, README §5.8, `tools/online-cv/`)

- [x] Production: the CV worker on lily.srv (Jan's yes - a box change): the `online-cv` image built from `tools/online-cv/` (CI or the box), a service with **no published port**, `read_only`, `mem_limit` (~1 GB per `ONLINE_CV_WORKERS` + headroom - 1.5 GB for one; three 50 MP photos peak at 0.88 GB, `tools/online-cv/README.md` "Memory"), `cap_drop: [ALL]` and `no-new-privileges` (as compose runs it), on the app's network, `ONLINE_CV_ALLOWED_HOSTS` = the stores' hosts as the app names them (`myspeedpuzzling:online-cv:check-round` prints them - the Hetzner endpoint, and the Garage one once it exists), `ONLINE_CV_THREADS` / `ONLINE_CV_WORKERS` sized so an event's finishes never compete with the site, the service in `deploy.sh`'s list; then `ONLINE_CV_URL=http://online-cv:8000` in the app's env. Until then the check is off and the review is as before. Done 2026-10-14 (Jan's yes, lily.srv `2b90668`): `ghcr.io/myspeedpuzzling/online-cv:sha-7c03b5f` (this repo's `.github/workflows/online-cv.yml`), `ONLINE_CV_URL` on web / api / messenger-consumer - the check is ON in production; a new worker = bump the sha tag in lily.srv `apps/myspeedpuzzling/compose.yaml`.
- [x] An organiser-uploaded reference image per round (a clean motif - box photos carry borders, logos and text, and a HEIC catalogue image is not read by OpenCV at all: the check then runs without its grid half). Done (stream RF, 2026-10-14): the card on the round's online timing page, stored as a JPEG under `online/…/reference/`, used by `OnlineCvInputs` before the catalogue image, "Check the finish photos again" - README §5.8 "Built (stream RF)".
- [ ] WP 3.5 - the dataset: a consented export of the finish photos + bursts + the reviewer's verdicts (incl. the `G` per candidate - see the detection section) + the check's verdicts (`online_media_check`, every worker version), outside the repository, for training our own model.
- [ ] Tune the checks on real photos (spikes.md S1 footage, the first test cups): the thresholds of `tools/online-cv/completeness.py`; whether a grid check that cannot place a box-photo reference should leave the holes check to decide alone (today both must say complete); the expected shape of the puzzle (unplaced pieces kept out of the frame leave a smaller clean rectangle the holes check passes - the loose-pieces rule covers only pieces lying next to it); objects put on the mat after its empty photo make every check `unsure`; a catalogue piece count far too low scales the hole thresholds up (a single hole could fall below the doubt line) - check the count against the outline. The accuracy report could also count a finish's earlier photos (before the confirmed moment) as "incomplete" samples - more data on false completes. A changed rule bumps `completeness.VERSION` and `check-round --force` adds the new verdicts next to the old ones.
- [ ] `VerifyOnlineMediaHandler` asks the store (HEAD) inside its transaction - ~200 ms idle in transaction per uploaded photo (seen in P3F's end-to-end run); at event scale make it `HandledOutsideTransaction` like `CheckOnlineFinishPhoto` (read + HEAD outside, the write a message of its own).
- [ ] `online_entry_media.verdict` (jsonb, reserved by Phase 1 for this) stays unused - the verdicts are rows of `online_media_check` (one per worker version). Drop the column in a later migration.

## Plural texts without a form for 0 (found 2026-10-13 by the online translations' render check)

- [x] About 55 plural messages per locale outside the online pages are written `{1}…|]1,Inf[…` (or with too few
      standard forms) and have no form for 0: Symfony throws `InvalidArgumentException` (a 500) and the browser's
      `translation_choice.js` shows the bare number. English has them too (e.g. `live_results.sync.waiting`,
      `badges.reveals.invite`, `multiscan.recap.*`, `competition.participants.import.plan.blocker.*`). Most call sites
      never pass 0 (checked: `free_trial.status.days_left` rounds up while the trial runs) - go through each call site,
      add a `{0}` / `[0,Inf[` part where 0 can reach it, then widen `tests/OnlinePluralMessagesTest.php` (stream TX,
      online roots only) to every root with an allowlist of the keys whose callers never pass 0.
      Done 2026-10-14 (stream PL): a form for 0 in 382 messages (messages cs 55 / de 54 / en 56 / es 55 / fr 53 / ja 36,
      emails cs + en 12 / others 8, time cs 17), other counts unchanged; live only as races: `official_results.delete_round.intro`
      (own `{0}`) and `activity_digest.preheader.numbers`; guard `tests/PluralMessagesTest.php` (every domain and root).

## Mass mailing on Amazon SES (`docs/features/mass-mailing/README.md`, built switched off 2026-10-12)

- [x] Rollout done 2026-10-14: notifications, Listmonk and transactional on SES (failover to Seznam), test mode off.
- [ ] Delete the deactivated old access key of IAM user `ses-smtp-app` after a clean day (rotated 2026-10-14) - and
      once the app has run a week on the SES API (`ses-api-app`, 2026-10-19), the whole `ses-smtp-app` user (only
      the `MAILER_SES_SMTP_DSN` rollback key uses it).
- [x] Monday 2026-10-19: the first weekly digest - stopped at 468 / 1,915: SES dropped idle SMTP connections, the
      sticky `failover()` moved the digest to Seznam, Seznam refused the account (README "Reliability"). Fixed: SES
      API + `MailStreamRouting` retry/pause/fallback, Listmonk idle_timeout 5 s.
- [ ] Watch a week after the SES API switch (2026-10-19): `email_audit_log` failures per transport, the "Amazon SES
      failed twice in a row" warning in Sentry (should never appear), no Seznam rows at all (SES only since 2026-10-19).
- [x] Seznam blocked `notify@` ("bulk unsolicited mail") after the 2026-10-19 digest - Jan is asking them to unblock
      it. Production sends SES only; the Seznam rollback was removed 2026-10-19 (`MAILER_DSN_SEZNAM` deleted, Listmonk's
      Seznam server + POP mailbox removed, subdomain SPF `-all`). Inbound mail decided 2026-10-19: MX stays on Seznam Email Profi for the apex and all three
      subdomains - Seznam blocked only the one `notify@` mailbox, the domain catch-all ("Doménový koš" →
      jan@myspeedpuzzling.com) receives fine. Remove the `notify@notify` mailbox once its contents are not needed, so
      its mail falls into the catch-all too (a blocked mailbox does not). Fallback if Seznam ever blocks a whole
      domain: SES receiving in eu-north-1 (receipt rule per subdomain = catch-all, S3 + forwarding Lambda).
- [x] Privacy policy: AWS listed (0a01bd8d, 2026-10-14).
- [x] Google Postmaster Tools: the three domains were already there (Jan, 2026-10-14).
- [x] CloudWatch alarms bounce rate >= 4 % / complaint rate >= 0.08 % → e-mail to Jan (`aws-setup.sh alarms`,
      2026-10-14); hard bounces and complaints are Sentry warnings (30d1f880).
- [ ] Research first-party open/click tracking (links on our own domain, e.g. a redirect on myspeedpuzzling.com)
      - SES tracking was left off on purpose: `awstrack.me` links are a spam signal (Jan: no spam-score cost).
- [ ] Metrics per stream (sent / delivered / bounced / complained a day) - the alarms per stream exist since
      2026-10-19 (README "Alerts"), a dashboard/page with the numbers does not; a paused
      Listmonk campaign alert that does not go by e-mail.
- [ ] Un-suppress an address (admin action + removal from the SES suppression list) for "my mailbox works again".
- [x] Delete the deactivated old access key of IAM user `ses-api-app` (`…AC3MYBX7`, leaked in a transcript,
      rotated and deleted 2026-10-19; failure transport empty, no failed attempts after the swap).
- [x] Rotate/delete the Seznam `newsletter@news` mailbox password - the mailbox itself was deleted 2026-10-19
      (catch-all to jan@ instead). Was: rotate/delete the Seznam `newsletter@news` mailbox password (it was printed in a session transcript on
      2026-10-12) - Listmonk no longer uses it (SMTP disabled, POP scanner off 2026-10-14); keep the mailbox itself,
      it receives replies.

## Anti-farming (`docs/features/xp-levels/README.md` §Anti-farming, workstream G 2026-10-11)

- [x] lily.srv: add the `verify-progression --repair` cron row (README §Cron) with the deploy; watch its first warnings
      (drift found = a write path that is not wired - name the check, fix the path). Running nightly; first drift
      2026-11-24/25 (WEB-GJ, `deleted_solve_not_compensated`) = the event-result claim deleting the player's own copy
      without compensation, fixed 2026-11-30.
- [ ] Karma loops that the rule itself pays for (path independent, but repeatable): a moderator may file trivial
      proposals and approve them (+1 each, no cap), and two colluding accounts can farm the merge reporter's +1 by
      adding duplicates of one puzzle and reporting them (the adder loses the copy's credit, the reporter keeps +1 per
      merge). Candidates: count a self-decided proposal only when another moderator could not have decided it, one
      reporter credit per (reporter, merged puzzle adder) pair a month - Jan to decide; the admins' accept/decline split
      above would show both.
- [ ] Merging a puzzle whose sell/swap listing has a conversation fails ("A new entity was found through the
      relationship Conversation#sellSwapListItem") - reproduced in the test fixtures (PUZZLE_500_01 into PUZZLE_500_02),
      not caused by the progression work; check `ApprovePuzzleMergeRequestHandler::migrateRecordsToSurvivor()`.
- [ ] The nightly check cannot tell a missing weekly boost on a solve whose base part is below 1 XP (the moving
      difficulty tier decides) - only too many boosts there. Fine for farming; a full rebuild of such a player fixes it.
- [ ] Two concurrent karma recalculations may write the older aggregate (set-based UPDATE from a snapshot taken
      before the other commit) - healed by the daily run; a per-player lock would close it if it ever shows.

## Progression pages (`docs/features/xp-levels/launch-2026-10.md` §3, workstream D)

- [x] Paging past the top 100 on the XP / AP leaderboard - replaced by the "where am I" window on every board (2026-10-11)
- [ ] XP leaderboard default "people you follow" (draft D6) - not decided, the board still opens on the world
- [ ] Karma deep page replaces the `karma_explainer` placeholder (workstream F) and the karma board joins `ProgressLeaderboardTab`
- [ ] Visual check of the hub, catalogue and XP history at 320/375 px on the integrated branch (not done in the workstream)
## Progression UX polish (`docs/features/xp-levels/ux-polish/design-spec.md`, 2026-10-11)

- [ ] Real-device pass of the bottom sheet and the holo medal (iPhone Safari, Android Chrome): swipe to close vs the content's
      scroll, the Android back gesture (`CloseWatcher`), tilt only with a mouse/pen, haptics, the 92dvh cap with the toolbar
- [ ] /ladder overview: each table now ends with "Full board, around you" next to the old "Top 10" badge and "Show more" link -
      decide which stays
- [ ] Sheet skeleton dropped (the spinner only shows after 150 ms and the sheet renders fast); revisit if phones show it often
- [ ] The P1 badge cabinet stays a possible later "trophy room" view on the same data (decided not now, §1)
- [ ] Site-wide contrast: the coral `#fe696a` on white is 2.8:1 - the leaderboard table header (white on coral, from #222),
      and plain links (the second button has dark words since the design rollout). The new progression controls use the coral ink `#c7393b` (5.2:1); the site-wide
      fix is a brand decision (QA 2026-10-11)
- [ ] MSP Rating on the recap (asked 2026-10-11): only an estimate is possible (batch every 15 min, no rating history,
      the place depends on everyone's times) - cheapest honest version first: "This result doesn't count toward MSP
      Rating (pair/team · not 500 pieces · fewer than 20 solvers)" + "the ladder updates within 15 minutes"; a "+N"
      estimate needs MspRatingCalculator's puzzle rankings scoped to the player's puzzles. Waiting for Jan
- [ ] Real-device pass of the reveal sound: always on, no toggle (2026-10-11) - iPhone silent switch (ambient audio
      session), the first tap after a full page load, Android Chrome; the reveal page's first card opened from the modal's
      "Reveal my achievements" plays its sound without a tap of its own (the modal's AudioContext carried over the Turbo
      visit, `assets/last_piece_reveal/sfx.js`)
- [ ] Profile results after deploy: measure production (dev still spends ~250-300 ms of PHP over the whole history -
      filters/sorts/grouping of every result); the ranking now leaves 0-second solo times out (custom_pst_solo_board
      covers `> 0`; the web form stores 0 as "no time", the API's "00:00" can still store one - none exist)
- [ ] Rework the art of the launch share card (`XpShareCardController`, variant `launch`) - Jan 2026-10-12: "I do not
      like it". "Share my level" is hidden on the reveal page meanwhile (`xp/_launch_reveal_actions.html.twig`); the
      route and the `xp.reveal.share_*` texts stay, the button comes back with the new card
- [ ] Hub cards don't carry `?return=` (their pages go back to the hub anyway, and it would turn the hub's main links into
      nofollow ones) - only Leaderboards and Fair play do

## Recap progress card (`docs/features/xp-levels/README.md` §Surfaces, launch 2026-10)

- [ ] "Earned with this time" is a 10-minute window after `tracked_at`, cut at the player's next time
      (`GetBadges::earnedWithSolve()`), because a badge row does not point at the solve that earned it. If a cron run of the badge evaluation lands in that window, its tiers are credited to the time. A `badge.solving_time_id` written by `RecalculateBadgesForPlayer` (dispatched with the time id) would make it exact.
- [ ] Real-device pass of the recap reveal (88/144 px stages inside the card) and the milestone sheet on iPhone Safari + Android Chrome.

## Karma (`docs/features/karma.md`)

- [ ] **v2: events** - approved events, series and organizations could count once the events catalogue is part of
  "the database" (Jan, 2026-10-10: not in v1).
- [ ] **Trusted contributors** - high karma and >= 95 % accepted: small fixes applied at once, still listed for review
  afterwards. Moderator invitations suggested from karma (appointing stays a human decision).
- [ ] **Admins: each moderator's accept/decline split** (the guard against rubber-stamping now that decisions have no cap) -
  in the drafts, not built.
- [ ] Review queues sorted by the proposer's acceptance (drafts) - only shown, not sorted, in v1.
- [ ] If the filtered karma list (a kind or the last 12 months, ~110 ms on the dev copy) gets slow on production, store
  per-kind totals next to `player.karma` instead of deriving them per request.
- [ ] lily.srv: add the `recalculate-karma` cron row (in `docs/features/karma.md`).
## Progression on the profile and in the navbar (`docs/features/player-header.md`, workstream C 2026-10-10)

- [ ] Point the tier under the profile's tabs, the ring's visitor link and the cards' "?" links to the "How it works" hub once it exists
  (today `methodology` / `xp_explainer`)
- [ ] Pinning achievements in the showcase (today: highest tier first, newest first within a tier)
- [ ] Player profile at 320 px: the page is 5 px too wide - measured on a static render (no JS), the chart card's
  row, not the header; check on a real device
## Activity digest + "Your week" (`docs/features/content-digest/README.md`, progression launch WS-E)

- [ ] Karma: workstream F wires karma gained in a period into `GetContentDigestRecipients::activitySql()` (karma = activity) and `PlayerPeriodActivityReader::karmaGained()` (the thanks line, linking F's karma history)
- [x] Launch badge backfill vs the first digest: tiers earned before the launch switch went on are never counted (`PlayerPeriodActivityReader::achievementsEarned()` starts at `XpLaunchReadiness::readyAt()`), whenever the backfill runs
- [ ] "We miss you" waves by hand (README wave plan): Tue 27 Oct 28d-3m + visitors with an older result, Tue 3 Nov 3-9m; Tuesday cron row from 10 Nov
- [ ] Holdout comparison (README §Holdout SQL) once the first spells are 8 weeks old (late December)
- [ ] Link the page (`my_activity`) from the app: user menu / own profile / the recap ("See your week") - nothing links it yet besides the e-mail
- [ ] Visual check of the page and both e-mails at 375 / 320 px and in a long locale (not done in WS-E: no isolated browser run)
- [ ] Admin line with per-run counts (`content_digest_run`) on the e-mail audit page
- [x] Seznam Email Profi daily ceiling (README §17.1) - obsolete: every stream on SES since 2026-10-19 (50k/day)

## Event types (`docs/features/events-page/event-types.md`, 2026-10-19)

- [ ] Filter by kind on the events page (chips next to the scope: Competitions / Workshops / Casual puzzling / Swaps /
      Marathons), in the browser over the index like the scope - needs the kinds in the index entries (a new key,
      `EventsIndexFactory::DEFAULTS` + `expandEventsIndex()`) and the URL state in `events_page_controller.js`
- [ ] More kinds when organisers ask (Michelle of Virginia JPA asked in MSP #334) - a new `EventType` case at the end
      + `event_type.*` in all 6 locales

## High-frequency series (`docs/features/events-page/high-frequency-series.md`, PR #253)

- [ ] **The converted weekly online series (2026-10-09)**: tell its organiser about the change (Jan, by mail - drafts
  are Jan's), and ask for (a) the exact start time of each past contest - the backfill gave every round 19:00 Central
  European Time - and (b) the official number/name of contests whose official results were not published at conversion
  time (one contest is named by its date only). Fix both through the internal API (round `PATCH`, edition `PATCH`).
  Result of the conversion: 169 contests created from the organiser's published results (dates and categories
  checked against the logged results), 5,152 results → 5,026 matched by puzzle, 12 by date, **114 series-level** -
  110 of them are one team's weekly team-format runs (May-Aug) on the puzzles of a teams-marathon contest that was
  **not created** (its published sheet carries no puzzle list; creating it would pull all those runs onto it by
  puzzle). Decide with the organiser whether to add that contest. The pre-conversion snapshot (JSON) and the rollback
  notes are in `/root` on lily, dated 2026-10-09.
- [ ] **Importing upcoming contests** of a high-frequency series (e.g. from the organiser's shop listing or a feed):
  not built - editions are added by hand / through the internal API. Decide with the organiser whether they maintain
  them on MySpeedPuzzling themselves (organization team, "Add several dates").
- [ ] An organiser view of their series' **series-level results** ("N results not matched to a date yet") with a way to
  assign them to an edition.
- [ ] API v1: a way to **remove** a time's event link on `PUT` (today omitted/null keeps it - P17).
- [ ] Picker cards: `SeriesEditionDays` dates an edition without `date_from`/`date_to` by the UTC day of its first round
  (the matching rule uses the round's local day) - only the card label can differ by a day for far-zone evening rounds.
- [ ] Picker: a series card whose only current edition is live shows the live badge and "1 date" but no date
  (one-time live events show theirs) - show the live edition's day (`SeriesEditionDays` would need it).
- [ ] Puzzle page "Used at": round lines are capped at 10 + "and N more", tag lines are not (harmless today).
- [ ] Performance: a flush touching rounds of N editions of one series runs N series reconciles
  (`CompetitionRoundsChanged` deduplicates per competition). Nothing does this today; if a bulk path appears, key the
  event by the series. If one series' reconcile ever exceeds ~1 s, scope it to picks near the changed edition.
- [ ] Other undated one-time "umbrella" events holding results of many separate contests: candidates for
  `convert-to-series` with `keepAsEdition: false` + an edition backfill (survey production first).
- [ ] Post-launch (~2026-11-09): how often players use S1 (typing an edition), the open short list and "change";
  how many new series-level times stay unmatched per series.

## Organizations and drafts (`docs/features/organizations/README.md`, PR #252)

Replaces "Format chips / an 'Organisation' level above series" - the level is built (one series per format).

- [ ] Co-hosts: several organizations on one event (today one organization per series or one-time event).
- [ ] Notifications for followed organizations (a new date, registration opens) - with the followed-series ones.
- [ ] A casual/competitive flag on series and events (an event without rounds already shows no results).
- [ ] Season rankings - only on demand (the motivating organiser does not want them).
- [ ] Outreach to organisers matching the README's patterns ("Organiser patterns seen in production" - patterns, no
      names here): one series holding several formats, two series of one brand, a duplicate series, events of one
      organiser not grouped.
- [ ] Merging duplicate series of other organisers (a merge tool, or moves + delete through the internal API).
- [ ] Moving participants (round entries, pairs/teams) with a round - `MoveRoundToCompetition` refuses a round with
      entries today.
- [ ] Page sections on organization pages (and an organization's own event calendar export).
- [ ] The restructuring pages (`move_edition`, `move_competition_round`) load every series / event
      (`GetRestructureChoices`) and narrow them in PHP to what the actor may edit (admins: all) - fine at today's
      size; page it or make it an autocomplete once it grows.
- [ ] The events page's own month calendar still starts on Monday (the date pickers follow the visitor's locale since
      2026-10-08, `assets/datepicker_locale.js`).
- [ ] The profile results date filter still shows dd.mm.yyyy.
- [ ] The site's flash colours fail WCAG AA contrast (success and warning about 2.2:1 on their backgrounds) - older
      than this feature, but its key messages use them ("Saved as a draft", "cannot go back to draft").
- [ ] Header action buttons and social icons of the event family are 40 px (`ev-action-button`), not the 44 px target.
- [ ] Browser review leftovers (2026-10-09, all minor): the series page's facts strip (".ev-facts-strip": "2 editions
      · since … · …") still starts a wrapped line with "·" at 360 px (older than this feature - the byline, the
      organization facts and the cards were fixed); "Save as draft" stays enabled on "Add several dates" while no date is
      checked (the server refuses); on "Move to another series" the address prefix sits above the label and the
      taken-address error still says "type another one" while a free suggestion is filled in; the "by <organization>"
      link on series directory lines is 14 px tall.
- [ ] The `competitionId` branch of `AddPuzzleSolvingTimeHandler` does not re-check visibility (the forms validate the
      picker's set and API v1 checks rounds, but the handler itself would link a time to a draft).
- [ ] Anonymous pages are shared-cached for 60 s, so an unpublished (or newly hidden) item can linger that long on
      guests' pages.

## Series, edition and event pages (`docs/features/events-page/detail-pages.md`)

- [ ] The "Photos" card (`event_parts/_photos_card.html.twig`) in German at 320 px breaks "Veranstaltu / ng" without a
      hyphen: its button should go under the text there.
- [ ] An organiser-only hint on long spans without rounds ("add a round per night"), so a month-long online event
      stops reading as "Ongoing" with no dates.
- [ ] BreadcrumbList JSON-LD for the crumbs of the three pages (the crumbs are plain links today).
- [ ] A live leaderboard link for spectators while a round runs (Live entry / round results), next to the "Live" round.
- [ ] `EXPLAIN ANALYZE` of `GetEventOccurrences::all()` and `forSeries()` on a copy of production data with the per-round
      `has_results` join (`OccurrenceRounds::sqlJoinWithResults()`) - before/after numbers into the PR; if the events page
      statement grows by more than 5 ms, keep the flag on the series page only.

## Events page (`docs/features/events-page/README.md`, shipped 2026-10-08)

- [ ] Post-launch measurement ~2026-11-05: `?view=calendar` loads (Tempo) and the GA events `events_scope` / `events_view` / `events_search` / `events_calendar_day` / `events_calendar_month` vs the README baseline (7 days before launch: 1,004 views from 404 IPs, filters from 115, calendar from 32)
- [ ] Phase 2 ideas: "N sellers bringing puzzles" tag from Marketplace at events (`docs/features/marketplace/11-events.md`), "Live results" tag on events happening now
- [ ] Notifications for followed series (new edition announced, registration opens); "N of your favourite puzzlers are going" (then add the page to the blocklist/private-profile canaries)
- [ ] Data clean-up (via the internal API / organisers): series without editions or duplicated, undated editions duplicating dated ones, online one-time events with no dates that are really series (`ConvertCompetitionToSeriesController`)
- [ ] An index endpoint instead of the embedded index once the page passes ~1,000 occurrences
- [ ] `CountryRegion` could replace the region grouping copies in `MarketplaceListing` / `ManageCompetitionParticipants`
- [ ] Admin approve/reject routes have no CSRF check (admin-only POST, unchanged) - separate hardening

## Puzzle picker - feedback from a puzzler (`docs/features/puzzle-picker/README.md`, e-mail 2026-09-20)

A second puzzler asked for much the same, so it is not a one-off wish.

- [ ] The whole result list, not just 5 more: the page shows the total of matches, but "Show more" only reveals the
      over-fetched rows (README "Show 5 more"). Wanted most when the results are sorted (e.g. by the gap to the
      prediction). The README's way out: chained Turbo Frames `?seed=…&offset=6&limit=5`, the seeded order already
      makes paging stable (`GetPuzzlePickerSuggestions` takes `LIMIT :limit OFFSET :offset`).
- [ ] A short explanation of what each preset ("Surprise me", "Quick one", "Rating grind", …) and each filter does,
      next to it - for accessibility, not only for newcomers.
- [x] Pick from the puzzles people bring to a meetup: "Pick one for us" on an event's collection (2026-12-17,
      docs/features/collections/event-collections.md).
- [ ] "Similar puzzles" (more like a puzzle I liked / want to improve on): needs image/category classification
      (small models, embeddings) - not before the more important backlog items. Same person offered help with
      embedding models (no training, existing models only).

## Outdated puzzle requests (`docs/features/puzzle-approvals.md`, "Outdated requests", PR #247)

- [ ] `GetPendingPuzzleProposals` (the puzzle page's "pending proposal" badge, `locks()`, the pending list)
      and `GetPuzzleMergeRequests::sqlNoSecretPuzzle()` still match a merge request by its reported ids only. A pending
      request naming a puzzle merged into this one since (resolved through `puzzle_redirect` everywhere else -
      `MergeRequestPuzzles`) is not shown on this puzzle's page and does not block a new suggestion there.
- [ ] The history line of an outdated merge request names a puzzle deleted by a merge as "Puzzle 018d…" -
      `GetPuzzleHistory::knownNames()` reads `puzzle_name` only, not a merge's `details.mergedPuzzleNames`.

## Inbox promises (simona@ backlog, 2026-10-07)

What a reply to a player promised to build. Each has an MSP Mailer follow-up: tell the player when it ships.

- [x] First tries (and unboxed) filter for pairs and teams, on the profile and the puzzle leaderboard, kept across
      tabs (2026-10-08, `docs/features/pairs-and-teams/README.md` "Filters"). With it Allison's other report: the
      "with…" pair/team filter no longer hides the Solo tab. Promised to Gav (MSP #90, follow-up F45) and Allison
      (MSP #107, F46) - tell them once it is deployed.
- [x] Move several puzzles at once on a collection page (select, then "Move to collection"), not only one by one or
      through multiscan. Promised to Allison (MSP #107, follow-up F50). Shipped 2026-10-08 with Copy and Remove,
      members only (`docs/features/collections/bulk-actions.md`).
- [ ] Rename the default ("system") collection - Allison asked in the same mail (MSP #107), answered "noted", not promised.
- [x] Select several puzzles on the other lists too (wishlist, sell/swap, unsolved, lend/borrow) - shipped 2026-10-08,
      members only (`docs/features/collections/bulk-actions.md` "Other lists").
- [x] Profile results sort 'Slowest' should order puzzles by the player's best (fastest) time per puzzle, not by their
      slowest attempt (usually the first try). Promised to Šárka (MSP #194, follow-up F60). Shipped 2026-10-27 (also
      pairs/teams and "Slowest PPM"; under first tries / unboxed the row's attempt decides), told in MSP #360.
- [ ] A player setting to hide other puzzlers' skill tiers / rating shields across the site (ladder, leaderboards,
      profiles) - today ranking opt-out hides only your own. Promised to Martine (MSP #125, follow-up F66).
- [x] Brand doughnut chart on player statistics: with 7+ brands the legend overflows and the last line is cut off.
      Promised to Fredrik (MSP #216, follow-up F77). Fixed by the statistics redesign 2026-12-11: brands are bars now,
      no doughnut (docs/features/player-statistics.md) - tell Fredrik.
- [x] Add-time/edit-time event picker: make it clear that picking a series (e.g. Euro Jigsaw Jam) is enough - one entry
      covers every edition and both LIVE and FLEX runs, and MySpeedPuzzling matches the right edition by puzzle/date
      automatically, also when the edition is added later (a player saved a FLEX jam time without any event because the
      edition looked like the LIVE jam only). Promised to Carsten (MSP #257, follow-up F104). The sentence stands
      under the field (`series_picker.hint`).
- [ ] Public API v1: endpoints to create and edit competitions/events (POST/PATCH, today /api/v1/competitions is GET
      only), so an organiser like Puzzle Rush can sync events from their own site instead of setting them up twice in
      MSP. Promised to Rob (MSP #261, follow-up F107).
- [ ] Image search: find a puzzle from a photo of its box (titles on the box often differ from the listed/translated
      names, and some brands print no barcode) - possibly building on the image work of Puzzle Cousins
      (jacobpilawa.github.io/puzzlecousins). Promised to Jessica (MSP #267, follow-up F112).
- [ ] MSP Rating progress on the own profile (PlayerRatingProfile): 'Total solves' really counts different 500-piece
      puzzles solved solo with a time in the last 2 years (MspRatingCalculator::getProgress) - rename it (e.g.
      'Different puzzles') and explain what counts (repeats, other piece counts and pair/team results don't), all 6
      locales. Promised to Destanie (MSP #268, follow-up F113).
- [x] Canadian Speed Puzzlers follow-up: the event picker while typing - keep the server's date order (live, recent
      past, upcoming) instead of TomSelect's text score, and fix the option row that breaks when the highlighted name
      wraps. Promised to Allison (MSP #270, follow-up F115; its other two points shipped 2026-12-15). The row was the series'
      name above its dates, whole since 2026-12-19 (#1063); the order 2026-12-27.
- [x] Never refuse a new puzzle whose EAN is already in the database (multiscan quick-add, add form, collection mode):
      show the existing puzzle(s) and ask, and keep the EAN for a different puzzle. Multiscan 2026-12-09, the add form
      2026-12-19 (`docs/features/barcode-scanner/shared-barcodes.md`). Promised to Lior (MSP #282, follow-up F124) and
      Kristof (MSP #718, follow-up F361).
- [x] Saving the add/edit time form with photos survives slow and dropping mobile connections (background photo upload
      with progress and retry; the photo-upload hardening PR, docs/features/photo-uploads/). Promised to Gal (MSP #300,
      follow-up F129).
- [ ] Organization collections: an organization page can have its own puzzle collection, managed (incl. lending) by
      members of the organization's team; then move the asking club's collection from the member's account under their
      organization. Promised to the club (MSP #307, follow-up F134).
- [ ] Puzzle page: make Puzzle Insights easier to reach - the side-panel dropdown needs scrolling to see all data;
      consider opening the insights in a full-screen popup/modal. Promised to HighMansWith_An_S (MSP #312, follow-up
      F139).
- [ ] Results stay secret while their round puzzle is secret: a solving time linked to a round whose puzzle has not
      been revealed yet is shown only to its people (tracker + registered pair/team members), the event's team and
      admins - nowhere else (leaderboards, feeds, profiles, puzzle page, stats, API) until the reveal moment
      (`RoundPuzzleReveal`), so an organiser running the same puzzles at several venues on different days can keep them
      secret until e.g. Friday. Idea: stored `puzzle_solving_time.hidden_until` kept in sync by the add/edit handlers,
      round/series reconcilers and the reveal handlers, one read fragment like `HiddenPlayers` + a coverage test like
      `SuspiciousTimeQueryCoverageTest` + a canary. **Needs a proper plan first** (Jan, 2026-10-19): who exactly sees it,
      times not linked to the event, official results, notifications/e-mails, achievements/XP and stats recomputation.
      Promised to Dakota (MSP #331, follow-up F149).
- [x] Add/edit event form: when 'recurring series' is ticked, make Location optional for the series and explain in the
      help text that every edition has its own location, dates, rounds, participants and results (an organiser read
      'series' as 'same place every time') - CompetitionFormData, add_competition.html.twig, all 6 locales. Promised to
      Dakota (MSP #331, follow-up F150).
- [ ] Unify event tags with rounds: when an organiser sets an event's (or edition's) round puzzles, create the event's
      tag if missing and keep its puzzles in sync with the rounds (today only the internal API's SetCompetitionPuzzles
      creates/fills tags), so the puzzle badge and the puzzle database's 'Competition / event' filter work without
      asking us. Promised to Stefan (MSP #333, follow-up F152).
- [ ] Tell who asked that a player can correct their own pending puzzle change suggestion (e.g. a typo in the EAN they
      suggested): "Take it back" under the field and send it again, or just send another one (puzzle-approvals.md
      "Several proposals at once"). Promised in MSP #340, follow-up F160.
- [ ] Report / suggest a change on event, edition and series pages (e.g. 'this is a duplicate of …', wrong date or
      details) so players can flag event listings without the feedback form - today there is no way to report or propose
      edits to an event they don't manage. Promised to SickHippie (MSP #342, follow-up F161).
- [x] Profile results: with the 'first tries only' filter on, the rank chips (#X of Y, top %), placing sorts, placing
      chips and the median placing line should come from the first-try leaderboard (everyone's first attempts), not from
      the best-time board (GetRanking always ranks best times). Promised to Šárka (MSP #360, follow-up F169).
- [ ] Practice tracking for partial puzzles: let a player log timed practice sessions on part of a puzzle (e.g. a
      section of trees) and see their progress over time in one place, instead of 'relax time' notes scattered over the
      activity calendar. Promised to MarieR (MSP #366, follow-up F172).
- [ ] Marathon results: link several puzzles solved in one marathon session into one entry, showing the total marathon
      time, each puzzle's own time and the list of puzzles (feedback form 2026-10-25, sent from the karma page).
      Promised to Kotte (MSP #397, follow-up F190).
- [x] Support multipack puzzles (one box holding several puzzles, see docs/features/wasgij-and-multipacks.md) -
      Rozebeest asked for it from a Trefl multipack puzzle page. Promised to Rozebeest (MSP #411, follow-up F197).
      Live 2026-12-23 (docs/features/multi-box/README.md), told in MSP #765.
- [x] Puzzles needing improvement page: also list puzzles whose image needs improvement (from the image pipeline data),
      next to the missing-EAN ones. Promised to Vroni (MSP #426, follow-up F206).
      Built in PR `improvement-page-images` (2026-11-23) with her other wishes (phone layout, "In my collection" filter,
      hint on the puzzle page) - mail her once it is live.
- [x] API v1: add the owner's time zone (player.timezone, IANA id, null when unknown) to GET /api/v1/me
      (CurrentUserResponse, scope profile:read); update docs/features/player-timezone.md, which says API v1 never sees
      it. Promised to Greg (MSP #439, follow-up F214). Shipped 2026-11-22 (0397b35de), delivery mail MSP #441.
- [ ] Let players add and mark a relay result themselves (two players, two puzzles, swapping every few minutes, e.g. NY
      competition relays) to keep the time in their records; any pair of puzzles, no comparison needed. Promised to Amy
      (MSP #518, follow-up F237).
- [x] Player statistics: relax solves count everywhere (Jan 2026-12-03). Pieces chart from every solve (matches Total
      pieces; Solo/Pair/Team and Overall), a card per puzzle size counting all solves - fastest/average from the timed
      ones plus "+ N relax (no time)", a relax-only size "Relax only · no time" - and a note under Time spent solving
      when the period has relax solves; all 6 locales. Pair/team pieces stay full (not divided). Reply to Feifei waits
      as draft MSP #519 - it says the fix is live, approve it once shipped.
      Shipped in PR #557 (2026-12-04, `docs/features/relax-solves.md`) with Riley's wishes (timed / relax split under
      Puzzle solved, own relax solves in My attempts); reply to Riley = MSP #527. NB: #519 was sent before it shipped.
- [ ] Puzzle page (Insights): show the time this puzzle would take at the player's next skill tier (e.g. Proficient →
      Advanced), so they know what to aim for. Promised to Brittany (MSP #524, follow-up F239).
- [ ] Event results page: an imported team keeps its sheet team name after members claim it (name badge + claimed
      members + '+N'), read from event_imported_result.name with fallback to puzzling_team.name; backfill rows with no
      stored name. Promised to Sarah (MSP #544, follow-up F257).
- [x] Registration: an optional phone number field and a short part that says who gets a person's data, with room for the
      organiser's own text. Promised to an organiser (MSP #809, follow-up F419).
- [ ] Events page: visible 'Organizers' entry to the organizations directory, organizations as first results in the
      events search, organizer name on one-time event rows. Promised to Sarah (MSP #544, follow-up F258).
- [x] Filter results and collection puzzles by the player's own fields and tags (My fields), e.g. to count puzzles
      bought vs. traded for in a year. Promised to Riley (MSP #548, follow-up F266).
- [x] Apps: Bootstrap modals as bottom sheets (the edit-time form, Suggest changes) look more like a pop-up - a visible
      strip of dimmed page above a tall sheet and larger top corners (Material 3: 28 dp), scoped per platform; Allison's
      screenshot. Promised to Allison (MSP #602, follow-up F278).
- [x] Puzzle database "At events this week" = events that took place this week and the puzzles they used, never a past
      event backfilled now (dated events by their days, undated ones by this week's results, 2 players per puzzle) -
      `docs/features/puzzle-overview/popular-puzzles.md` "Events that took place in the window". Promised to Allison
      (MSP #616, follow-up F291) - tell her once it is deployed.
- [x] Add form "When was it?": the event's earlier day for the puzzle offered under the event picker, in the player's
      time zone (`docs/features/event-day-hint.md`). Same promise (F291).
- [x] Share a result with more options (recap, result detail, feed ⋯): offer the square result card besides the 9:16
      story card, Copy image / Save image where the platform allows, done natively per platform - built 2026-12-11 as
      the share sheet (phase-3-reactions-share.md "The share sheet"; corner button removed). Copy / Save image in the
      apps need the next Android + iOS builds (`image-actions`). Promised to Feifei (MSP #617, follow-up F292).
- [ ] The share sheet, later phase (Jan 2026-12-11): the photo the card is drawn over (one of up to 5) and
      Puzzled-like styles, under the Square / Story control.
- [ ] The share sheet on real phones once the builds with `image-actions` are out: Copy image into Notes / a chat,
      Save image (iOS add-only Photos prompt, Android `Pictures/MySpeedPuzzling`), Android 9 without Save.
- [ ] Android app: the ☰ menu becomes a real navigation drawer from the left (Material SideSheetDialog, scrim, closed by
      Back / tap outside / drag, no ✕; ☰ on the left of tab-root screens), and native motion - Material shared-axis
      screen transitions instead of Hotwire's 500 ms tweens, 'Remove animations' honoured in the shell and in the pages
      (prefers-reduced-motion) - research 2026-12-11. Promised to Fredrik (MSP #618, follow-up F293).
- [x] Artists can have several names (aliases/other spellings, no language): one main name shown everywhere, the others
      found by the artist picker, artist search, site search and admin tools. Shipped #758 (2026-12-11); Vroni's
      reply is MSP #623 (F296 cancelled - the mail delivers it).
- [x] Solo repeat predictions account for the player's skill change since the last attempt and for forgetting (v7
      ignored both) - built as v8, shown since 2026-12-12 (section "Solo repeats v8" above).
      Promised to Allison (MSP #632, follow-up F300).
- [x] A puzzle typed as new while saving a "Don't show this result yet" result stays secret (unapproved + hide_until,
      secret file name, only its adder sees it) until the result is shown; deleting the waiting result keeps it secret
      to its date. Shipped #805 (2026-12-12). Allison's mail #638 went out before it shipped and does not mention it
      (F303 cancelled) - tell her in a later mail if wanted.
- [x] Online events with a country show its flag next to "Online" (events page, organization/series pages, event search)
      - an organisation's virtual events for one country only. Promised to the organiser (MSP #644, follow-up F305). Built in #829
      (2026-12-12).
- [x] Predictions for repeats learn each player's own miss after a long break - v10 (PR #873), shown since 2026-12-15:
      ~0.55 % closer on all repeats, ~1.7 % after 3-12 month breaks (10-gap-experiments.md E9). The player who
      asked was told it is live (MSP #657, 2026-12-15).
- [x] Share a puzzle from its page (apps: the system share sheet; web: share or copy the link), plus Share on event
      pages and the list pages' old copy-link dropdowns. Promised to Ciara (MSP #653, follow-up F310) - built 2026-12-15,
      [sharing.md](features/sharing.md); tell Ciara once deployed.
- [x] Image editor (add form photo crop): keep the crop box corners away from the screen edges (Android back gesture /
      iOS edge swipe) and make the handles easier to grab on touch; a landscape photo fills the width with autoCropArea
      1. Promised to Simmie (MSP #654, follow-up F311). Shipped #876 (2026-12-15).
- [x] Quick-add home-screen widget on Android and iOS: a small widget (Add time, maybe Stopwatch + Scan) opening
      /native/shortcut/*, separate from the 2x2 stats widget. Promised to Simmie (MSP #654, follow-up F312). **Built
      2026-12-15** for 1.1.0 ([widget.md](features/mobile-apps/widget.md) "Quick-add widget") - reply to Simmie once the
      Android build is out.
- [x] iPhone app: the tab bar is easier to see for people with impaired sight - a coral border around the active tab and a
      whiter bar (Jan's pick 2026-12-15, for 1.1.0: [native-chrome.md](features/mobile-apps/native-chrome.md) "Tab bar
      look"; since 1.4.0 for whoever has Increase Contrast or Reduce Transparency on). Asked for by Carine; the answer (MSP #661) names the version, no further mail promised.
- [ ] iPhone app, iOS 26.1 with Reduce Motion: the selected tab's coral is missing for up to four frames when the page under the
      bar jumps from dark to white during a tap ([native-chrome.md](features/mobile-apps/native-chrome.md) "Tab bar look";
      iOS 27.2 does not do it). Also there: a look at the bar on a real iPhone, and with VoiceOver's own voice.
- [ ] Both apps, after 1.5.0: after a switch between the light and the dark look, a page kept open in another tab shows the old look
      for a moment when it is first opened again (seen on a real phone with a 1.5.0 test build, 2026-12-31; far better than
      1.4.0, accepted for 1.5.0). To find out: can the kept page be repainted before it is shown.
- [ ] Android app: the same question for its tab bar - the pink tile behind the active tab has 1.2:1 against the white bar
      (Jan 2026-12-15: separately, it does not block iOS).
- [x] Moderators earn karma for time verifications (a decision on a suspicious time), like for other moderator
      decisions; done 2026-12-15 (`docs/features/karma.md`). Promised to Vroni (MSP #664, follow-up F317).
- [x] Puzzle catalogue: a separate box picture field and more pictures per puzzle, so a moderator does not have to
      choose between the box and the artwork; update the moderator guide's picture advice too. Promised to Vroni (MSP
      #664, follow-up F318). Built 2026-12-29 ([puzzle-pictures.md](features/puzzle-pictures.md), steps 1 to 2b).
- [x] Players send a picture of the box with "Suggest a change" (step 3a, 2026-12-29).
- [x] "This picture is wrong" under the box picture (step 3b, 2026-12-29).
- [ ] The box in the puzzle card's large picture ([puzzle-pictures.md](features/puzzle-pictures.md), step 3c).
- [ ] Apps: no blank white page and no endless loading. Done: a tab whose web process iOS ended loads itself again; a
      hanging connection ends in the error screen with Try again (iOS, and pages opened inside the Android app). The
      error screen names the reason and loads the page by itself (both). A page that stays white is reported, and loaded
      again when there is nothing in it (Android, iOS from 1.1.1). Open: read the first `Page stays empty` reports, the blank page on Android is unexplained.
      Promised to Allison (MSP #670, follow-up F321).
- [ ] iPhone app: the page in front first when all tabs load again after a long break - after 1.1.0 is out and measured on a
      real iPhone ([performance.md](features/mobile-apps/performance.md) "iOS: the tab in front after a long break").
- [x] Puzzles needing improvement: wrong "Small in the photo" / "Low resolution" badges on clean pictures - `crop_trust`
      1.1 takes 37 of them back by itself (Classroom Kitten and Pac-Man of the 3 reported), moderators clear the rest
      (1960 Mickey Anniversary) with "Picture is fine". Promised to Allison (MSP #685, follow-up F330).
- [ ] Wrong crops and the difficulty estimate: for `assembled` crops with trust < 0.6 under 60 % of the photo (467 puzzles)
      the whole picture estimates better (28 puzzles: MAE 0.142 → 0.083). Decide after the predictions v13 check
      (~2026-12-29), measured again with the puzzles that got results since - `docs/features/insights/estimates.md`
      "Wrong crops".
- [ ] Online rounds: a time-lapse per participant, rendered after the round from pictures the phone sends straight to S3
      - event timer in the corner stopping at the official time, organiser + MSP logo, download for the puzzler,
      optional short-lived viewing on the results page (wanted for an organiser's test events in February 2027). Promised to
      them (MSP #689, follow-up F333).
- [ ] Online rounds: an after-room for finished puzzlers - video, voice and chat, muted by default with raised hands,
      optional small rooms, host mute/kick/ban, and a switch to hear the conversation or not while still puzzling
      (wanted for an organiser's test events in February 2027). Promised to them (MSP #689, follow-up F334).
- [ ] Collection types: the types, the form and the Wishlist type (a part of the wishlist for chosen people, with "Ask to
      borrow"), the library page with its own order and adding together are built. Left: tell the member who asked (MSP
      #691, follow-up F336). Design + delivery record: `docs/features/collections/types-and-look.md`.
- [ ] Reordering collections in the apps, two things seen on 2026-12-17 and not explained or not fixed:
      - iOS simulator on a very busy computer: 4 handle drags in the first three runs left the row where it was, all 10
        in the last runs landed. Cause unknown (a save that failed would look the same; not reproduced in Chromium with
        a 20x slower CPU). Try it on a real iPhone, with swipe back while the handles are hidden (not walked to the end).
      - Android emulator: the very first drag of a handle at the very top of the page was cancelled once in about 20
        (pull-to-refresh took the touch before the page had answered it). Nothing was saved, the next try worked.
- [ ] Android app: the confirm before a removal shows the plain WebView dialog (Cancel / OK) - the app ignores
      `data-native-confirm-button`, so all 24 such confirms lack the named red button iOS shows ("Remove"). Seen in the
      adding-together walk (#1030, 2026-12-18), older than that. Needs an Android release (`docs/features/mobile-apps/`).
- [ ] German: "Verlassen" at an event (`competition.join.leave` and the question `leave_question`) may read better as "Absagen". The word is
  shared with the online events, so not before March 2027.
- [x] Pair/team photos on a profile: a teammate decides themselves whether photos of results another player added show
      on their own profile (today only the tracker's Show to others decides and every registered member's profile shows
      them; the default is Jan's to pick). Promised to Ana-Maria (MSP #694, follow-up F338).
- [x] Photo tiles overlap on profiles and have card padding in every photo grid: the result page's .rp-tile
      (_result-page.scss, #945) collides with the photo tiles' .rp-tile (components/_result-photos.scss) - rename or
      scope the result page's one. Promised to Ana-Maria (MSP #694, follow-up F339).
- [ ] "Hide from my profile" (docs/features/result-photos.md): also in the photo viewer's ⋯ menu; while "Show my partners' photos on
      my profile" (Settings → Privacy, #1176) is off, there is no way to show just one of them
- [x] Android app: the barcode scanner sometimes freezes on an empty 'Barcode reader' sheet (no camera) - the add form
      kept the sheet open until the code's lookup answered, and hers never did; docs/features/barcode-scanner/README.md
      §5.11. Reply to Asma about it is a separate mail (Jan).
- [ ] Asma's scanner: why did "only a restart" help? (§5.11 - none of her WebView requests reached us until the cold
      start; inferred a stuck request/network, not proven). Watch for another such report after the fix ships.
- [x] Android app: a scanner left open in another tab kept the camera running - the tab shown tells the others
      (docs/features/barcode-scanner/README.md §5.12).
- [ ] Make Notification settings easier to find on desktop: the cog straight in the bell's dropdown, not only after Show
      all. Promised to Sarah (MSP #721, follow-up F362).
- [x] Home feed: the place on a finish card ("5th of 17") counts players with a private profile, the puzzle page does
      not - leave them out in FeedFactsCalculator (a pair/team only when every member is private) and recompute the
      stored rows. Promised to Šárka (MSP #737, follow-up F378).
- [x] Insights → Pairs and teams: the latest line-ups first, 5 pairs and 5 teams and the rest under "Show 10 more", find
      someone / set up a team, the comparison with the solo paces behind a switch that is off. Tell Allison once it is
      live (MSP #753, follow-up F393).
- [x] Typing a barcode by hand in the add form, next to the scan button (check digit checked, then the same steps as a
      scan; a code no puzzle has can go to an existing puzzle without one). Promised to #M7ZVXH (MSP #761, follow-up
      F397).
- [x] Android widgets after the beta feedback (GitHub #1179, part 3): "Puzzlers I follow" fills a tall widget instead of
      leaving white space under 4 rows (app 1.4.0). Promised to an Android beta tester (MSP #764, follow-up F398).
- [ ] The rest of that promise (GitHub #1179, part 3; MSP #764, F398): a larger widget builds on what the smaller one
      shows, and a stopwatch shortcut that starts with scanning the puzzle.
- [ ] A library with many puzzles (1,500 and more) opens and scrolls fast, and the window for moving puzzles stands still.
      Promised to a player (MSP #808, follow-up F418): the window ships with this change, the short lists follow.

## Participants spreadsheet (`docs/features/competitions-management/participants-spreadsheet.md` §13)

- [ ] Pilot: the Wisconsin organiser tries the sheet on their next event (D14) - e-mail drafted in MSP Mailer for Jan.
- [ ] Manual pass the automated checks could not do: Safari macOS + iOS (clipboard through the hidden textarea, Cmd+D,
      the sticky table), a real Android phone, Windows + Excel, VoiceOver and NVDA on the grid (selection, checkbox
      names, the hidden textarea briefly focused), a Japanese IME's first keystroke on a cell (Enter/F2 first is the
      documented path). Clipboard samples from real Excel (Mac/Windows), Numbers and Google Sheets: paste them into the
      spike's `capture.html` (kept in the delivery notes) and add them to `tests/participants-sheet-core/tsv_fixtures.mjs`.
- [ ] Export / print of the current tab (pairs with members, tables and results) - today the participants export and the
      results desk export per round.
- [ ] A change log with restore (D11): `participant_sheet_change_receipt` already keeps who sent what (90 days) - a
      "what changed today, by whom" panel when organisers ask.
- [ ] Highlight rows another organiser changed (they update live today, with an announcement only).
- [ ] People tab: "Make a pair/team ▾ → existing", "Split → Move to a new pair/team" (§5), hiding single round columns
      (15 rounds at WJPC); phone chips: "Replace with…" after a no-show.
- [ ] Registration actions are sent at once, not kept offline like the sheet's edits; and merging a self-joined row into
      an imported row of the same person.
- [ ] The import confirm, the check-in page and self join/leave do not publish the sheet's live topic - open sheets
      catch up within 30 s (version check); publish from them if organisers notice.

- [ ] Typing partners into pairs that exist already: Enter after the second person goes to the new row at the bottom (made
      for entering new pairs). When the next pair below misses somebody too, going there would suit an imported list of
      captains better - the next name typed then never becomes a new pair by accident.
- [ ] "Copy people to other rounds" works within one event; a league whose nights are separate events cannot use it yet.

## Managed registration (`docs/features/competitions-management/registration.md`)

- [ ] After 28 February 2027: online events get the ticked round's 12 px and "Change my name" too: `.rr-months--roomy` with `is_online` in
  `_registration_rounds_choice.html.twig`, and `EventRegistration::$isOnline` with the words "Change name" in `_registration_actions.html.twig`.
- [x] Registration status / paid / checked-in as optional columns of the participants spreadsheet's People tab
      (participants-spreadsheet.md D10) - the import reads nothing from the export's registration columns today.
- [ ] Notify maintainers about a new registration, a cancelled *paid* registration (refund talk) and a listed name
      picked on a managed event ("connected by …" in the participants sheet - review 2 A-F10, documented trade-off);
      optional daily digest.
- [ ] Payment deadline / automatic release of unpaid spots; a response deadline for a spot offered from the waitlist.
- [ ] A verified e-mail before registering (throwaway accounts can fill a capacity).
- [ ] "Who gets my data?": only the moment of the tick is kept, not which version of the organiser's text it was - add it if the
      lawyer's answers ask for it.
- [ ] The phone number of somebody registered with an account at an event without a choice of rounds can be changed by the organisers only
      (the form says to write to them): give these people a page for it, like "Your rounds". And an organiser who disconnects an
      account from an entry in the sheet and takes that back gets the entry without its number and tick: disconnecting deletes them.
- [ ] A "Call" link at the phone number in the person's panel of the participants sheet: on the day organisers call from a phone.
- [ ] Check-in tolerant of venue Wi-Fi (client-side search, optimistic taps) - it is a Live component today.
- [ ] Event JSON-LD `offers` pointing at the event page with availability (sold out / waitlist) while managed.
- [ ] Series edition cards: an internal "Register" button for a managed edition (the external link is hidden).
- [ ] API v1 (`CompetitionDetailResponseProvider`, `CompetitionListResponseProvider`) returns `registrationLink: null`
      for a managed event - clients cannot tell registration happens on MSP. Additive field, e.g. `registrationManaged`
      plus the event page URL (no BC break); left unchanged in the port on purpose.

## Own questions in the registration (`docs/features/competitions-management/registration.md` "Own questions")

Built: tables, rules, messages, the forms with "I don't know yet", "Your registration", the organiser's pages for every kind, and the privacy policy.

- [ ] After the events of January 2027 are over: delete `namedTeammatesToldSince` (`TellNamedTeammates`), no answer from before it is left then

"Put them together", in this order:

- [x] Whether the organisers get a line in the bell or an e-mail when somebody is asked for on a free place ("Add"): neither, the number stands on the event's Overview and on the round's tab
- [x] "Put together" for pairs and teams from the names people gave
- [x] One person registers the whole pair or team: the data, the rules, the counts, the payment of the team
- [x] One person registers the whole pair or team: the captain's pages (the form with and without an account, a link for each teammate, leaving, handing the team over)
- [x] One person registers the whole pair or team: the organiser's side (the setting, the round's page, the check-in, the sheet with its questions, the export, the organiser guide)
- [x] In the sheet and in the counts somebody the organisers put in a pair or team already is not "Not answered yet", and a name the organisers change there is the one in the question's column too
- [x] In the sheet's column whom somebody wants to puzzle with is empty once they are in the pair or team of that round; on "Your registration" it may stay
- [x] The dashed frame of "Use “Sar” as written" is hardly visible: the grey of the field's frame

The rest:

- [x] The forms ask: with an account, at the choice of rounds, without an account; a refused form keeps every answer, also after the session ended
- [x] "Your registration": the person sees where they stand and changes their answers, with and without an account
- [x] The organiser's settings: add, change, order, put aside, delete a short or longer text question; the last day for changes
- [x] The organiser's settings: a list of ready-made questions to start from, and "See the form as people see it"
- [x] The organiser's settings: a list to choose from, yes or no, numbers with a highest one; ready-made questions with their kinds
- [x] The organiser's settings: names of people, "Pair or team" ("Name of your team or partner" stays where no round is for pairs or teams)
- [x] The participants sheet and its export: a column per question, the filter with counts; an event without questions stays the same to the byte
- [x] The organiser corrects an answer in the sheet
- [ ] The organiser corrects the names of people, and a pair or team, in the sheet: today only read
- [ ] "Changed answers" under Tools of the sheet, with all of them: after a visit (an hour) the list is empty, and whoever looks in the evening and orders in the morning may miss one
- [x] The sheet calls an option put aside "no longer offered" in its lists; an undo back to it is refused
- [ ] After 28 February 2027: the participants sheet of online events gets the table's new ways too (an open edit comes into view and stays the only one, its reason as wide as its words, a note about a cell goes when the panel opens): `asBefore` in `ParticipantsSheetCompetition`, `sheet_grid.js` and `participants_sheet_controller.js`, `.sheet-scroller-notes` in `_core.scss`
- [x] The question before an option is renamed: "Please choose one." in red right under its two marks, no red frame around the name and no red line at the end of the list; "Show me" at the top of the page lands at the marks
- [x] The counts: an option no longer offered that only somebody on the waitlist chose stands with a 0 among those who have a place; it belongs to the waitlist's line alone
- [x] The counts: the number of "28 answers" bold like the others. "Answers already given stay." under the highest number only when there are answers
- [x] The sheet's panel: a question no longer asked stands after those still asked
- [x] The counts under each question in the settings (how many of which size, how many are missing)
- [ ] The sheet: "Not asked" as hidden words in the empty cell of a question that is not about the person
- [x] Whoever is in a pair or team sees it on "Your registration" and changes its name
- [ ] A named player gets a line in the bell with "This is not me"
- [ ] One e-mail to people registered before a question was added, sent by the organiser
- [x] One person registers the whole pair or team at once (the captain), with names still to be filled in
- [x] "Your registration" is linked at every event that manages registration
- [ ] After 28 February 2027: also at online events that ask no questions of their own - `RegistrationPageIsLinked` goes, with its four uses (one is the bell's line about somebody who left a pair or team) and the "online" cases of `testWhereTheCardYourEventsAndTheMailLeadToThePage`
- [x] Somebody leaves a pair or team: the others read it in the bell, and the personal link shows the pair or team
- [ ] "Kim named you as a teammate" in the bell, once people can name their pair or team in the registration
- [ ] "Your registration" with an account could change the phone number too; now it is below the rounds, and nowhere at an event without them
- [ ] A round moved to another event leaves its questions behind: they stay with the old event, and one that was only about this round asks nobody any more. Taking them along would need the answers to move too

## Registration per round (`docs/features/competitions-management/registration.md` "Per round")

- [ ] The participants export has no payment and no check-in per round, only the person's "paid" as a whole.
- [ ] The organiser cannot end one person's wait for one round - only give the place, or remove the person from the event.
- [ ] The online join link after somebody cancelled a round that holds an online record of theirs: decide what it should do.

## Event page content sections (`docs/features/competitions-management/public-page.md`)

- [ ] Prune unreferenced `competition-pages/<owner>/` and `competition-displays/<competitionId>/` objects: uploads of a
      section form / display editor that was never saved, and the pictures of a deleted competition/series (its
      sections cascade, the files stay; display pictures of a deleted event are deleted already - D7). `GetStoredFileReferences` already
      knows section pictures; a daily cron like `myspeedpuzzling:prune-photo-stash`, with an age threshold - needs a cron
      row on lily. Until then the per-player upload limit (60/h) and the 40-picture cap per section bound the leftovers.
- [ ] A gallery photo also embedded by URL in a rich-text `<img>` is not seen by `GetStoredFileReferences`: removing it
      from the gallery deletes the file and the rich text image breaks (edge case, review 2).
- [ ] Contact section publishes the e-mail address in clear text - obfuscate it or offer "message the organiser" via MSP
      chat instead.
- [ ] If organisers ask: order/hide the page's own parts (puzzles, participants, ...) - deliberately not built
      (the PR's `page_layout` was dropped in the port).
- [ ] The section form's other repeatable rows (photo caption, sponsor name/URL, link label/URL) have an `aria-label`
      and a placeholder but no visible label - the FAQ rows got real labels after the browser verification; the same
      pattern there if organisers find the rows unclear once something is typed.

## Official round results (`docs/features/competitions-management/official-results.md`)

- [ ] Your official times: pairs and teams in the ticks too, after a count (step 3), the card on a league's public page across its
  events (step 4)
- [ ] "Add to my profile" on a round whose day is not known fills in the first day of its week as the day of the solve
  (`OfficialEntryTimePrefill`): the form could leave the day empty and ask
- [ ] After 28 February 2027: "Your official times" (card, list, landing, the line at the top of a round's page) at online events too: the
  online checks of `OwnOfficialTimes` and `online_event` of the two round results controllers go
- [ ] After 28 February 2027: "Hidden for now" in the place of "Add to my profile" on the rounds of online events too: `is_online` in
  `OfficialEntryProfileStates::timesInRounds()` goes, with its case in `HiddenResultOnOfficialResultsTest`
- [ ] Unfinished (pieces placed) and did-not-start results onto players' profiles - after phase 1b of
      `unfinished-results-plan.md` (today only finished results are offered as "Add to my profile").
- [ ] Rounds with several puzzles: one total result per entry today - a result per puzzle when organisers ask.
- [ ] Derive table numbers from the table layout tool (`table_spot`) instead of typing them.
- [ ] Results from timing devices without the round stopwatch (import of a device's export).
- [x] Cron row on lily.srv for `myspeedpuzzling:prune-round-result-change-receipts` - daily at 03:23 (lily.srv 3cf56d0, 2026-10-07).
- [ ] Live entry quick add: the event's people come with the page (`GetLiveResultsEventPeople`) - somebody added to
      the event by another device during the session is not offered until a reload (rare; typing the name in creates a
      second person, as before).
- [x] The participants spreadsheet (`participants-spreadsheet.md`, its own PR): its result / table / qualified cells
      send `RecordRoundResults` changes (the live entry's and the desk's write path), not a separate changeset type.
- [ ] Advance with the country rule: entries sharing the K-th place of a country across groups are ordered by the
      advancement seed (relative result, round order, name) - highlight such ties for the organiser like the desk's
      per-round helper does, if organisers ask.
- [ ] "Take out of this round" exists on the results desk only - the live entry (a referee quick-added the wrong
      person) could offer it too.
- [ ] The live entry's seating recommendation follows the one rule (`tablesReadiness`) but keeps its own wording
      (`live_results.tables.*`) - switch it to `seating.readiness.*` with the live page's next change.
- [ ] An event that never numbers tables: "none of this event's rounds use table numbers" in one click (today per round
      on the seating page; past rounds never show the step any more).
- [ ] An event-wide results export (every round of the event in one file) - today the results desk exports one round.
- [ ] A "disqualified" result (with a reason) - today the organiser clears the result or marks "did not start".
- [ ] Check-in → "did not start": when a round starts, offer to mark its entrants who were not checked in (managed
      registration) as did not start - the organiser decides, nothing automatic.
- [ ] `result_entered_at` is `TIMESTAMP(0)` and the results desk's late-answer guard compares with a strict `<`: two
      saves of one entry within the same second can briefly show the older one (the 1.5 s own-write resync puts it
      right) - harmless; compare with `<=` plus the result value, or store milliseconds, if it ever confuses anybody.

## Referees (`docs/features/competitions-management/live-results.md` "Referees")

- [ ] A newly added referee is not told (no notification/e-mail) - the organiser hands them the link.
- [ ] Referees on the results desk (read-only ranking) if events want referees to check what others entered.
- [ ] A referee's live updates withhold every private player (the update has no viewer); a referee on a private
      player's allow list keeps her code from the page's own state (`keepWithheldPlayers()`), but an entry they first
      see through an update (a quick add on another device) shows her code only after the next state fetch (≤ 60 s).

## Seating (`docs/features/competitions-management/seating.md`)

- [ ] Two rounds running at once in one hall (WJPC semifinals): table numbers are unique per round only - the
      organiser gives the second round "First table number 101"; a shared check across simultaneous rounds if asked.
- [ ] Pairs/teams seated by MySpeedPuzzling times: a pair's own pair time beats the mean of its members' solo times, so
      pairs that puzzled together come first - calibrate (e.g. scale members' solo times by the typical pair speed-up)
      if organisers notice.
- [ ] Seat-by-drag on phones works through Move up / Move down only (SortableJS touch drag is there, but small screens
      make it awkward) - a "Move to table…" action if organisers seat on phones.

## Time verification (`docs/features/suspicious-time-review.md`)

- [ ] Result detail of a private player's queued time: the queue card links no result detail for a private player
      (the detail 404s for anybody the player hides from). Settled decision 1 allows a moderator to see that one time
      while it is queued - open the detail for `REVIEW_SUSPICIOUS_TIMES` + a case in the queue, or show what is needed
      on the card.
- [ ] Admin funnel: `/admin/duplicate-results` ("Your results" e-mails in numbers, `GetResultReviewContactsOverview`)
      counts every contact, but nothing tells the e-mails with verification content apart and "all resolved" knows
      duplicate cases only - count the e-mails that carried notices (`suspicious_notice_ids`) and the reactions to
      them (fixed / says correct / left it), or link the queue's Numbers tab.
- [ ] Undo of an automatic duplicate removal (`result_auto_removal`, docs/features/duplicate-results.md) restores a
      flagged time with the same id but without its `suspicious_time_case` / notices (they cascaded with the deleted
      copy): the next scan's flag reconciliation gives it a new manual case and the notice run tells its players again,
      although they were told about the mark before. Rare (a marked time that was also an automatically removed copy);
      restore the case and notices from the removal snapshot, or record the restored notices as already told.
- [ ] After a few weeks of decisions: read Numbers (precision per reason, what players did) and decide the thresholds of
      `SuspiciousTimeClassifier::VERSION` 2 (`--dry-run` first).
- [ ] Repeats of a far too fast attempt look normal: a personal prediction built on it is far too low (one big puzzle
      entered several times at the time of a part of it - only the first one is raised). A prediction built on a far too
      *slow* attempt is already left out (`predictionBuiltOnSlowAttempt()`), the mirror is missing. An earlier attempt with
      a pending or marked fast case → judge by the baseline or pace (pairs/teams: by the `group_baseline` row). Two things
      make it more than a line: attempts imported together are checked in the same run, before the first one has its
      case, and it raises the repeats of real record attempts too - with a solo `VERSION` bump and a dry run.

## Round reveal delay (`docs/features/competitions-management/README.md` "Automatic reveal delay")

- [ ] Deploy it by the checklist in README "Deploying and rolling back": nothing pending in the next 24 hours (the
      `+ interval '10 minutes'` form of the query), every web/api/consumer container on the new image, then the delay
      query - re-sync each round it lists with `PATCH /internal-api/rounds/{id}` and `{}`.
- [ ] Once deployed, tell the organiser who asked for it (she added 5 minutes to her round starts to get 15 minutes
      before the reveal). She can put each start back to the real one and set the delay to 15. An earlier start with
      a longer delay that keeps the moment asks for no confirmation.
- [ ] The internal API's `"confirmReveal": true` is a blanket yes (as since PR #240): a list of revealed puzzles that
      grew between the 409 and the resend is applied unseen. Bind it to the list like the web form does: the 409
      answers the list's `SecretRevealPreview::hash()`, the resend sends it back (`confirmedRevealHash`).
- [ ] API v1 competition detail does not expose a round's reveal delay or its puzzles' reveal moments - add them
      (additive) if an API client ever needs to show when a secret puzzle comes out.

## Participant import (`docs/features/competitions-management/participant-import-preview.md`)

- [ ] `.xls` / `.ods` uploads; localized header aliases ("Jméno", "Nom", …); a header row chosen by hand; remembering
      the mapping per event.
- [ ] While the file storage does not answer, an uploaded spreadsheet is told "The photo could not be uploaded right now"
      (`UploadFailureFlashSubscriber`) - the import goes on from the local copy, so say nothing or name the file.
- [ ] A team renamed in the file (all its members under a new name) is planned as move + delete, not as a rename.
- [ ] Clearing field values (country, external id) from empty cells in full sync - empty cells never clear today (D14).
- [ ] A connected player the file wants to change for a participant who has one is refused with a row message (never
      taken over) - offer a way to change it on purpose (the participants sheet's profile column, or an explicit mapping). External ids are
      updated unless another participant of the event has the file's one.
- [ ] Code page guess: names that defeat the neighbour rule (Norwegian "Øystein", French "Anaïs" next to vowels) can tip
      a small Western file to Windows-1250 - the Encoding select fixes it; watch for reports.

## API usage statistics (`docs/features/api/usage-statistics.md`)

- [ ] API-wide rate limiting: one Redis Lua script (GCRA / sliding window) on `kernel.request` in `redis-state`, keyed by `ApiCaller`, limits chosen from `api_caller_day.peak_requests_per_minute` once there are a few weeks of data; fold `api_puzzle_search` into it (design in the doc, "Later: rate limiting").
- [ ] Look at the busiest-minute numbers on `/admin/api-usage` around mid-November 2026 and decide the limits.

## Participant management after the edit-form bug (`docs/features/competitions-management/participants.md`)

- [ ] Wisconsin 2026 participant data repair: pending organiser's answer, script kept privately by Jan.
- [x] Import reads `round_names` (what the template/export write) and still `round_name`; rows of the same person add
      up; unknown rounds and columns are reported; the export carries `participant_id` and one `team_name: <round>`
      column per pair/team round, so an export imported back changes nothing; same-named people are never merged.
- [x] Import accepts `.xlsx` only - CSV/TSV/TXT, a sheet chooser, column mapping, a preview and full sync shipped
      (`participant-import-preview.md`).
- [x] Bulk editor (spreadsheet-like grid of all participants: name, country, external id, player, one checkbox per
      round, team per round) - proposal in PR #241.
- [x] `RoundTableManager` Live actions check `CompetitionEditVoter` on every request and only touch rows, tables
      and spots of their own round.
- [ ] Re-import behaviours that predate the rework (review of PR #242):
      - [x] a matched soft-deleted participant is restored unless its row says `status = deleted` - now shown on the
        preview as "Restore (removed on …)" before anything is written;
      - [ ] a matched self-joined participant becomes `imported` (`markAsImported()`), so leaving the event later only
        disconnects them - re-importing an export does this to every self-joined participant on it;
      - [x] a player who left (their self-joined row is soft-deleted and never matched) was signed up again by an old
        file - such a row is now skipped with a message.

## Organiser fixes 2026-10-07 (Ou La La Puzzles report, `docs/features/competitions-management/README.md`)

- [ ] Prod: "Ou La La SPC No. 17" exists twice - the duplicate (slug `ou-la-la-spc-no-17`, no date, no rounds) was
      invisible on the series page; it is now listed as "Date not set". Jan asks the organiser which one to keep - no
      data was changed.
- [ ] Two saves taking the same slug at the same moment: the handler re-check catches a save that finished in between,
      a truly simultaneous one fails at flush with a unique violation (series, editions) = 500. Standalone events have
      no DB constraint at all (`series_id` NULL) - consider a partial unique index `custom_competition_standalone_slug`
      on `competition (slug) WHERE series_id IS NULL` after checking prod for duplicates.
- [ ] `AddEditionHandler` still generates its own slug unique only within the series (could equal a standalone event's
      - harmless since `/en/events/{slug}` prefers the standalone event, but `CompetitionSlugGenerator` should do it).
- [ ] Missing translation keys seen on the way (not competition pages): `collections.no_move_target_member`
      (`collections/move.html.twig`), `wish_list.remove.title` and `wish_list.already_in_wishlist`
      (`wishlist/add_item.html.twig`).

## Round time zones and secret-puzzle reveal (`docs/features/competitions-management/README.md`)

- [ ] With the deploy, right after it: `myspeedpuzzling:backfill-round-puzzle-reveals` (dry run), read the list, then
      `--write` - until then old rows have `hides_everywhere = false` and a round move moves only the event page.
- [ ] Wisconsin State Jigsaw Puzzle Championship 2026: confirm the 4 round times with the organiser, set the
      rounds' `timezone` to `America/Chicago`, re-sync the 2 Team Relay secret puzzles (SQL in the PR description).
- [ ] Rename the random (hex) image names of secret puzzles to SEO names once revealed or approved.
- [ ] Existence signals of secret puzzles still open (nothing of the puzzle itself, but they tell that something is
      there): `MergeUnapprovedPuzzleController`
      `puzzleExists`, results counts and the edition's `puzzle_count`, the image aspect ratio while hidden, `/me`
      predicted time answering 200, the add-time EAN lookup no longer finding an image-only secret puzzle (a player may
      add a duplicate).
- [ ] Prague-formatted dates still in `events.html.twig:68` and the edition/event detail meta descriptions.
- [ ] Deleting a whole event or series does not ask before revealing secret puzzles other events hold (round deletion
      and puzzle removal do - `SecretRevealPreview`).
- [ ] `GetCompetitionEditions` is dead code - remove.
- [ ] `SecretPuzzleHides::isStoredFor()` runs one query per row - fine at today's sizes.
- [ ] The images cache (nginx in front of imgproxy, 365 days) still serves thumbnails requested under a secret
      puzzle's old guessable image name after the backfill moved it - there is no purge endpoint; delete the cache
      files of those keys on the box if they were requested.
- [ ] A puzzle removed from its round while on a manual reveal stays hidden with no end - its adder finds it in the round
      picker again, otherwise an admin clears `puzzle.hide_until` / `hide_image_until` on request.
- [ ] Nothing new is recorded on a secret puzzle before its reveal (`SecretPuzzleAccess::assertWritableBy()`), but
      records made before it became secret stay - a puzzle taken over by "Keep it hidden everywhere" or by the backfill
      may already have times, collection items or listings, and feeds, profiles and the marketplace show its name with
      them. Hide those records (or the puzzle in them) while it is secret, if one ever turns up.
- [ ] The add-time form and the stopwatch tell an organiser up front that a secret puzzle takes no time yet; the
      collection / wishlist / sell-swap / lend buttons on its page still say it only on submit (flash or modal).
- [ ] With the deploy: purge the old guessable image names the backfill prints from the images-cache and Cloudflare
      (commands in the PR's production plan). Later renames (a puzzle becoming secret) are rare - same commands by hand.
- [x] "Something went wrong" in multiscan for a row whose puzzle became secret meanwhile - say "no longer available".
      Shipped 2026-10-08: taken out of the tray with "no longer available"; a puzzle merged away meanwhile becomes the
      survivor, a deleted one an unknown code (`docs/features/multiscan/README.md` §5).
- [ ] Multiscan answers a code only a hidden puzzle carries with its generic "could not be added / linking failed" (since
      2026-10, no more "already assigned" - that told a secret box has the code). A player may retry in vain; once the
      puzzle is revealed it resolves normally.
- [x] A guessable picture name a change request's snapshot (`puzzle_change_request.original_image` / `proposed_image`)
      still references was kept when its puzzle became secret. Shipped 2026-12-29: the requests follow to the new name in
      the same transaction (`PuzzleChangeRequest::puzzleImageMoved()`), so the old object goes.
- [ ] By hand when a puzzle becomes secret: purge the old name from the images-cache and Cloudflare (above). And when the
      log warns "Old guessable picture of a secret puzzle kept", another puzzle has the same file: give that one a file of
      its own, then delete the old object. Puzzles that became secret before 2026-12-29 were not repaired.
- [ ] Only the picture the puzzle has at that moment gets a new name. An earlier, replaced one keeps its own - it has a
      random part since 2026-10-07; older names do not.
- [ ] "Shown by another surface" for turning a non-secret round puzzle secret is read as "another round shows it now"
      (`RoundPuzzleOwnership::sqlShownByAnotherRound()`) - a public catalogue puzzle may still be hidden on the event
      page before its round starts, as when adding it. Revisit if that should be refused too.
- [ ] Not in the internal API: changing a reveal, Reveal now, "Keep it hidden everywhere", attaching a secret puzzle
      (refused - its reveal is chosen on the round's page).
- [ ] The coordinator saw America/Chicago twice at the end of the zone select; the server renders it once and TomSelect
      moves the selected option to the end of the native select - not reproduced in Chrome 2026-10-06, re-check on a phone.

## Large photo uploads (Sentry WEB-D4, 2026-10-06)

A 54 MB phone photo on the add form went over PHP's `post_max_size` (50M): the whole request was dropped and the
player lost the form. Shipped: limit 128M (`web-base-php85/php.ini`), photos up to 60 MB accepted and shrunk by
`ImageOptimizer` (`PhotoUploadLimits`), and `submit_prevention_controller` takes out a photo still above the limit
(with a note) instead of sending a request PHP would drop.

- [ ] Find out why the browser did not shrink the photo (Samsung Internet, Chrome 143 base): `compressImage()` decodes
      the full image into an `<img>` first - a 200 MP shot may be too big to decode on a phone, a HEIC cannot be
      decoded outside Safari. Try `createImageBitmap(file, {resizeWidth, resizeHeight})`, and a beacon when
      compression fails, to see how often it happens.
- [x] Traefik's default `readTimeout` is 60 s for the whole request, body included (lily's `traefik.yml` sets none):
      a 60 MB photo that the browser could not shrink needs ~8 Mbit/s upload to make it. Raise it on `websecure`
      (shared edge, all apps) or accept that the fallback only works on a fast connection.
- [ ] The other photo forms (Suggest a change, puzzle record, avatar, competition logo) have no submit-time
      compression or guard yet (part of GitHub issue #266) - they only take small files, but the same body-limit loss applies above 128M.

## Events through the internal API (`docs/features/internal-api.md` §Competitions and events)

- [ ] Shared tags: a competition whose tag other competitions/series carry too answers `PUT …/puzzles` with 409. If
      that happens on production (e.g. one "WJPC" tag for several editions), decide: give each competition its own tag
      (and keep the old one for the badge), or let the endpoint fork the tag.
- [ ] Not in the API yet: the competition logo (upload), series and editions (`AddCompetitionSeries`, `AddEdition`),
      rejecting a competition, a round puzzle's "hide until the round starts" setting (new ones are attached
      unhidden), maintainers by player code instead of id.
- [ ] Puzzle search leaves out secret competition puzzles (`hide_until` in the future), like the site - an admin
      entering a future round with a secret puzzle has to know its id.
- [ ] `AddCompetitionHandler` still calls `flush()` itself (older than the flush rule) - drop it once nothing depends
      on the competition being flushed before the e-mail.

## Barcode scanner (`docs/features/barcode-scanner/README.md`)

- [x] Step 0 (2026-10-06): the browser's own detector is back on Android. zbar alone had cost about half of the Android
      scans (add-form lookups 169 → 92 a day, iOS flat). The plan with Steps 1-4 is in the README.
- [x] Vanja's test (2026-10-18, Galaxy S25 + Samsung Internet, Christmas Town `4005555017585`, MSP #293 / F128):
      both readers read it; Google's still saw the parity misread ×6 and `4005555017479` ×1, zbar nothing wrong
      (README §5.7). Led to both readers side by side.
- [x] 2026-10-13: camera fixes in one release (README §5.6): 1080p, main lens on Android, 1.5× default zoom, focus
      kicks, torch, cropped zbar decoding, `?scan-debug=1`; the zoom pill no longer hides behind the video.
- [x] Stephanie (Galaxy S24, Chrome, multiscan): both readers read her Ravensburger `4005556173501` after the fix,
      the right puzzle every time we could reconstruct (Tempo body sizes), nothing misread stored. Her screenshot lost
      the panel's end under the pinned action bar → read lines first + a Copy button (2026-10-18).
- [x] Tempo recount 2026-10-18 (`/puzzle-by-ean-search/` per UTC day, requests / IPs): Android 79/52 on 10-05 →
      150-210/75-86 after Step 0 (back above the old 169), 160-230/84-95 after the camera fixes (no regression, no clear
      second jump; 10-17's 422 includes one IP with 159). iOS flat at 113-226. Tempo cannot tell what was read in
      multiscan (the code is in the Live POST body) - the beacon (Step 1) is still the only way to measure reads.
- [x] Step 1 (2026-10-18): misread correction in the scanner lookups + `/-/scan-session` reports (README §5.1).
- [x] 2026-10-19: Google's reader and zbar side by side on Android (README §5.7, `assets/barcode_acceptance.js`);
      the same night zbar became a helper with a time budget after a Galaxy A33 slowed from 83 to 418 ms a frame.
- [ ] In the reports: phones where `zbar.max_backoff` reaches 16-32 (zbar practically off - they read like before,
      without the misread guard) - candidates for zbar in a Web Worker (README §5.3), which takes it off the main thread.
- [ ] After ~5 days of `/-/scan-session` reports: read rate, time to first read and the models that never read, per
      platform (Android Chrome, Samsung Internet, iOS) - Loki, log channel `barcode_scanner` (on lily also
      `docker logs` of the web/api containers). The reports of 2026-10-18 evening are Google-only on Android, from
      2026-10-19 both readers.
- [ ] ~2026-11-02, from two weeks of side-by-side reports (README §5.7 "Decision"): in how many Android sessions that
      read did zbar see the accepted code (`zbar.first_seen_ms` not null), how much later than Google's reader, which
      phone models only Google's reader read, and how often Google's reader saw another code (`seen`). Then decide:
      Android drops Google's reader (one path everywhere), or both stay until Step 4.
      Also compare before/after a58edf419 (2026-10-19 ~17:30 UTC, zbar's budget allows milliseconds on top of the
      ratio): `zbar.max_backoff` per phone and the time from `native.first_seen_ms` to `first_read_ms` - before it,
      0.8 s at backoff ≤ 2 vs 2.1 s at 16-32x (261 sessions). Fast phones should now sit at ≤ 2 while Google's reader
      keeps its `decode_ms`; a mid-range phone whose `native.decode_ms` grew against its `baseline_ms` means too loose.
- [x] 2026-10-19: zbar from our own server, jsdelivr as the fallback (README §5.9). Check `zbar_source` in the
      reports: practically all `self`; `zbar_failures` = `self` would mean our copy fails somewhere.
- [x] Scanner heat (Allison, iPhone Pro, multiscan, 2026-10-18 - MSP #321 / F143): every session decoded every frame
      nonstop; 2026-10-19 the scanner rests at ≤ 10 decodes/s while no code is in view (README §5.8).
- [ ] Check the rest mode in the reports (`frames` / `duration_ms` of long iOS sessions, ~10/s idle) and ask Allison
      whether her phone stays cooler - if it still gets hot, the 1080p camera itself is next (a lower resolution while
      resting would need a camera restart - measure first).
- [ ] When no zbar source loads (8 s each since README §5.9), iOS shows a camera that never reads - say so in the
      scanner and point to "Type a code" (texts in 6 locales).
- [ ] A camera that fails to open (permission denied, no camera) sends no `/-/scan-session` report - count them too
      (outcome `camera-error` + the error name).
- [x] 2026-10-19: zbar is no longer held up by its own one-off misreads (a competitor must be read twice in 2 s) -
      Allison's Anatolian Route 66 was read from 0.8 s but accepted after 3.6-11.6 s, up to a minute before.
- [ ] Angled barcodes on iPhone (Allison, 2026-10-20: "3-9 s from the red box to the puzzle, instant when lined up";
      her 8 multiscan sessions: 35 boxes, 0 wrong codes, first sight -> acceptance 0.1-7.4 s). The red box is drawn
      for every zbar read, but only reads with quality >= 3 (scanlines) count, and a slanted code crosses few
      scanlines. Ideas, each to measure first: report how many reads had quality < 3 (now `seen` keeps only the last
      quality); a "hold it straight" hint when a code keeps being seen at quality < 3; zbar on a rotated copy of the
      band now and then. Not the threshold itself - it is what keeps zbar's one-off misreads out.
- [ ] The debug panel's "Copy" text arrives URL-encoded from Chrome on iOS (Allison's paste, 2026-10-19: `engine:%20zbar…`)
      - check `navigator.clipboard.writeText` there; readable after decoding, so low priority.
- [x] Global search scanner layout on iPhone (Jan, 2026-10-19 screenshot): the video is narrower than the box and
      centred while the guide corners sit at the box's edges - make the video fill the width (`object-fit: cover` on
      a full-width video, as in multiscan) so picture, guide and decoded band line up.
- [ ] Real-device check, iPhone and Android: the small words of the add form with a thumb ("What is it?", "+ name in another
      language", the line below the puzzle field, "Remove" of a kept photo), and the field beside each still opens.
- [ ] Real-device check, iPhone and Android: light and zoom over the camera picture and the round buttons of "Scan many
      boxes", each hit with a thumb (the test camera has neither light nor zoom).
- [x] The scanner HUD's zoom − / + buttons are not round on iPhone (`_barcode_scanner_hud.html.twig`) - 32×32 now. Every scanner shares `_barcode_scanner_viewfinder.html.twig` (multiscan `compact`), global search with `data-live-ignore` (2026-10-19).
- [ ] When the browser's own reader hangs, zbar never gets its turn: a test session on a busy Mac (2026-12-25) showed 62
      pictures of the camera, the browser's reader took 3 s for each of the 2 it finished (30 ms as a rule) and zbar
      had 0, so nothing was accepted in 22 s. `HelperBudget` waits for the first reader's pace; decide whether zbar may
      start alone when the first answer is late.
- [ ] Labels without a quiet zone: Anatolian boxes (white label tight around the bars on a black box, e.g.
      `8698543136342`, `8698543135796`) barely read or not at all - zbar needs the white margin to find the start.
      A test case for Step 4's decoder (it fits geometry, needs no quiet zone); her photo is in MSP inbox:8800.
- [ ] Step 4's shadow mode can reuse the side-by-side frame loop (`scanLoop()` runs any number of readers).
- [ ] *The World of Trolls* (`01947b9c-24c6-7359-972a-54f6a6d86402`) stores `045570100330`, most likely a misread of
      Ravensburger `4005556100330`. Check a box or a shop listing, then file a change proposal.

## Codes in the forms (`docs/features/puzzle-names/README.md`, phase 5)

- [x] `myspeedpuzzling:canonicalize-puzzle-codes` on production (2026-10-05): 1,175 EAN + 157 brand-code fields
      written, search keys unchanged, undo file `/root/codes-20261005T084536Z/codes-undo-20261005T084536Z.csv` on the
      box (`\N` = NULL); 304 of the report's 316 puzzles with a fix filed as change proposals (one per puzzle, both
      lists). Jan's call: the technical, certain ones approved by Claude right away (94, + 4 a moderator approved
      first); the other 165 (plain numbers, Amazon codes - Jan: moderators decide -, unknown formats) wait in the
      queue.
- [ ] File the other 12 once their pending merge / change request is decided (the API answered 409):
      `.claude/worktrees/pn-delivery-state/codes-cleanup/file/refile-409.json` (local to Jan's Mac) - re-read each
      puzzle first, the proposal replaces both whole lists.
- [ ] The 126 puzzles the report has no fix for wait for a person with the box (`codes-cleanup/file/nofix.json` next
      to it): 65 barcode lengths with a wrong check digit, 60 brand codes with words in them, 1 comma between digits.
- [x] One release after phase 5: `CodeListType::acceptLegacyFields()` and its five calls removed (2026-10-05).

## Codes help and check-digit aliases (`docs/features/puzzle-names/codes-help-and-check-digit.md`)

- [x] Release runbook on production (2026-10-05): dry run 8,944 keys gain an alias (only added `c:` lines, report
      `/root/search-key-aliases-20261005.csv` on lily), the run 5.5 s, a second dry run 0; "Finding Concentration"
      found by `120020288`, `12 002 028 8` and `12002028`, the barcode lookup still exact. Nightly
      `rebuild-puzzle-search-keys --alert-on-drift` at 05:16 (lily.srv bc00ef5).
- [ ] The "What is it?" help also on "add puzzle to a round" and "Suggest a change" (`puzzle/_code_inputs.html.twig`).
- [ ] A puzzle without a valid EAN gets no alias: `120020288` does not find a stored `12002028` there (an unchecked
      fallback would hit near-miss codes).
- [ ] Global search highlights nothing when an alias matched (`components/GlobalSearch.html.twig`, the shown code
      differs by a digit).

## Puzzle names - catalogue cleanup (`docs/features/puzzle-names/README.md`, phase 4)

- [x] All filed on 2026-10-05 (Jan: everything at once, approve right away what is certain): wave 1 (45 merges,
      54 splits, 3 swaps - in the queue), 401 high-confidence language tags (397 read by hand and approved, 4 spelled
      alike in another language left to moderators), 128 medium/low-confidence ones for moderators (19 had no
      language to propose). Tool, research and logs local to Jan's Mac: `.claude/worktrees/pn-delivery-state/phase4/`.

## Puzzle names on pages and in search (`docs/features/puzzle-names/README.md`, phase 2)

- [ ] 6-8 weeks after phase 2 shipped (2026-10-05, so 2026-11-16 to 2026-11-30): Search Console index coverage per
      language (`/puzzle/…` cs, `/de/puzzle/…`, `/fr/…`, `/es/…`, `/ja/…`) - do the locale copies of puzzles with a
      name in that language leave "crawled - currently not indexed" more than the others? Compare with the numbers
      before the deploy (`docs/features/seo/research-2026-09.md` §4.1, §9).

## EAN codes in the catalogue (2026-10-04)

- [x] "Suggest a change" refuses codes that are not EAN/UPC codes, each one of a comma-separated list
      (`Value\EanList`); codes the puzzle already carries pass, so legacy junk never blocks another change.
      Ravensburger `4005555…`/`4005556…` typed without its two zeros (`45555…`) is refused with the full code suggested.
- [x] Same check on the add-puzzle form, for a new puzzle only, with a Clear button; the photo stays (2026-10-04).
- [x] 7 of the 11 stored `45555…` codes: change proposals filed via the internal API (`puzzle-change-proposal` skill,
      `01a106fe-…`, 2026-10-04) - waiting for review.
- [ ] The other 4 need a person: *Library at St. Florian* (Barb's proposal `019e9cfd-de9e-7176-a416-f46f467ad92a` pending
      since June - fix the EAN while deciding it); *Star wars the man* (pending merge into The Mandalorian and Grogu
      `019ea35e-e36f-7026-be51-c6ce7b24739e` - drop `45555018124` from the merged EAN); *Have dog, will travel #1* (merge
      `01a08232-606a-7187-884c-36dc111b9382` misses a third record `019fc37a-0a6c-722b-b07c-344caf3a7d72` holding the
      full code); *Extinct Giants* (`045556130443` - its full code is on *By the River* `01934f99-de98-71e9-91e4-232499596903`).
- [x] The 12 pending change requests that changed only the EAN, to an invalid code, rejected via the internal API
      ("The proposed EAN is not valid EAN barcode", 2026-10-04).
- [ ] 4 pending ones carry an invalid code but change other fields too - manual review
      (`019df4f1-d64d-7179-b8ef-0e5ab1f77b56`, `019e4530-f7ca-72a3-b365-c2df422784e1`, `019e98f1-dc2a-7225-9842-257ab9cd377e`,
      `019ea2a3-e359-724c-9327-76f86c03c125`).
- [x] Where the `45555…` form comes from: Android's built-in barcode detector misreads `4005555…` as `0045555…`
      (a valid code, stored without leading zeros). Vanja reproduced it on her box, 8 of the 9 players scan on Android.
      The scanner used our zbar on every platform from 2026-10-04 (`docs/features/multiscan/README.md` "Decoder"). It
      went back to the browser's detector on Android on 2026-10-06, see the Barcode scanner section.
      Matilda's Aurore `778649925052` is the same misread of `3770039925052` - not a real code.
- [x] Ask Vanja or Matilda to scan one of those boxes again after the deploy (Android) to confirm the fix. Vanja
      (2026-10-05): with zbar her phone read nothing ("the camera couldn't focus properly").

## Players page (`docs/features/players-page/README.md`)

- [x] Cron row for `myspeedpuzzling:recalculate-community-stats` in `~/www/lily.srv` (`14-59/15`, lily.srv b3ea25c);
      first run by hand right after the deploy: 3.37 s, 11,493 players, 85 scopes, 1,334 moments (2026-10-03).
- [x] Translations of `players.*` into cs, de, es, fr, ja; the dead keys of the old page removed (2026-10-03).
- [ ] Leaderboard "Where you stand": best-time distribution per country with your marker (line for every signed-in
      player, chart for members, like the puzzle page).
- [ ] Hub rework (Jan, 2026-10-03: catch-up + trending + recent activity of all sorts, digests of other sections,
      likes/comments later): "See all" from Hub people widgets into Players, `player_moment` rows as feed items.
- [ ] Player card on leaderboards, the feed and puzzle pages (avatar/name taps; a puzzle leaderboard row tap stays the
      result detail).
- [ ] Measure after a few weeks: Players visitors per day against the 53 baseline (Tempo), Favorite/Compare started
      from the card, the share of new sign-ups with a country.
- [ ] Remove the "New" badges from the menu and footer Players links once the page is not new any more.

## Marketplace card (`docs/features/marketplace/01-marketplace.md` "Listing Card Content")

- [ ] `MarketplaceListing::loadMore()` and `showAllRows()` are only for tabs opened before "Show more" brought the next offers alone
      (2026-12-31): remove them after January 2027
- [ ] The same for `PlayerSolvedPuzzles::showMore()` and `showAllRows()` (a player's results)
- [ ] Country names in the "Seller country" picker and in the chosen filter's pill are English in every language.
- [ ] A seller who once typed a currency of their own and later chose one from the list still has the typed text (saving the
      settings does not clear it). The marketplace and the list show the typed one first, the home feed and the export the
      chosen one - clear the text when a currency is chosen, then one order everywhere.
- [ ] The reserve / remove reservation streams answer under `/en/…` only: on a page in another language the card comes back in
      English (words, price, date) and without the viewer's heart until reload.
- [ ] "Not packed yet · …" between the two halves under an event is as wide as one card on a computer instead of the whole row
      (`.row-cols-*` wins over `.col-12`).

## Marketplace at events (`docs/features/marketplace/11-events.md`)

- [ ] Phase 2 (#228): "Going to events" panel on sell/swap lists (own: edit per event; visitors: read-only, links to the
      filtered marketplace) and a bag icon next to sellers in an event's participant list.
- [ ] Phase 3 (#229): notify a buyer when a puzzle from their wishlist is coming to an event they go to; tell a seller how many
      people going have one of their listed puzzles on the wishlist (count only); e-mail 3 days before the event.
- [ ] Links are kept after the event (decision) - nothing reads them yet ("Brought to WJPC 2026" history is an idea).
- [ ] Measure after the spring 2027 season: sellers marking per event vs sellers going, "Ask to bring it" conversations,
      listings sold to a buyer who went to the same event (`sold_swapped_item` + participants).
- [x] Event pages still format dates with `_event_date_range.html.twig` ("10.-11.10."); the new labels use the
      locale-aware `event_dates()` - unify the event pages one day. (Done by the detail pages redesign: the event,
      edition and series pages use `events_date` / `events_date_range()`; only the manage pages keep the partial.)
- [ ] Marketplace filter panel: the Sort select is squeezed to ~90 px ("Ne…" for "Newest") on desktop - pre-existing,
      seen during the review (also on `main`).
- [ ] German pre-filled buyer message uses the site's formal "Sie" - between hobbyists "du" may read warmer; Jan to decide.

## Compare line-ups (`docs/features/player-comparison.md`)

- [ ] Guests can't open a shared comparison link (sign-in first). Consider a public read-only view if members share
      links outside the site.
- [x] Caps are not race-proof: two simultaneous adds can exceed a cap by one - `AddComparisonSubject` is
      `SerializedByLock` per owner now.
- [ ] Scatter chart scale follows the longest time; one marathon solve squeezes the rest - consider clipping at p95.
- [ ] "Puzzles they solved that you haven't" (show = all) could link to the wishlist - idea from the review.
- [ ] Measure usage after a few weeks (line-up sizes per kind, views, similar-speed rolls, share links opened).
- [ ] Charts tab at 320 px: the head-to-head grid card pushes the page ~60 px sideways with 7 subjects (measured
      2026-10-03; `.cmp-chart` / `.cmp-h2h-wrap`). Also `.cmp-h2h` is two things: the head-to-head card
      (`_comparison.scss`) and the charts' grid table (`_comparison-charts.scss`) - the card's padding lands on the table.
- [ ] Site topbar at 320 px: the language/feedback row overflows by 15-35 px in de/fr/es/ja on every page (not
      compare-specific; measured on the homepage 2026-10-03).
- [x] Panther suite red (found 2026-10-03, fixed the same day, 62/62 green). Only one test was about the launcher,
      and it was test-only: WebDriver scrolls an element just to the window's edge, under the pill (or the sticky
      header at the top) - people scroll it clear, every page has room for the pill under the footer. Cards are now
      opened through `AbstractPantherTestCase::openCardMenu()` (card in the middle of the window, real click). The
      SystemCollection failure was a **real bug**: "Borrow from player" on a collection page answered 500 after
      saving the borrow (stream rendered without the card) - fixed, `BorrowPuzzleControllerTest`. PuzzlesTest raced
      the debounced Live search (`searchPuzzles()` waits for the whole query's render).
- [x] Panther suite red again (6 of 65, found and fixed 2026-12-25, 65/65 green, test drift only): four removals now
      ask first (`acceptQuestion()`, `clickMenuItem()`), two tests looked for style classes that are gone. The fixed
      waits of 1.5-2 s, too short on a busy Mac, are conditions now (`waitForDoneMessage()`). How to run it in a
      worktree: `docs/worktrees.md` "Panther tests".

## Player header (#224)

Shipped: [`features/player-header.md`](features/player-header.md).

- [ ] **API vs web (Jan's call):** `/api/v1/me/followers` (`GetPlayerConnections`) still lists private followers the
      viewer may not see, masked but by `#CODE`; the favorites page only counts them (`GetFavoritePlayers::followersOf`).
      Align the API (count only) or accept the difference
- [ ] The favorite toggle is still a GET link (`ToggleFavoritePlayerController`, `rel="nofollow"`, no CSRF) - a POST
      button would be the honest form now that it is a primary action on 12 pages
- [x] Found while screenshotting, not caused by #224: `onboarding.checklist.progress` was overwritten by the free trial
      (`cf819693`) with `%logged%`/`%required%` in en, cs, de - restored, guarded by `HubControllerTest`
- [ ] Found while screenshotting, not caused by #224: the site topbar (`.topbar-text.text-nowrap`) is wider than
      320 px in German and for admins - the page scrolls sideways there

## Transactional e-mails

Shipped: [`features/transactional-emails.md`](features/transactional-emails.md).

- [ ] **Reply-To (Jan's decision):** the footer invites questions, but replies to `robot@mail.` / `notify@notify.`
      go nowhere anybody reads - pick the mailbox (e.g. simona@ or jan@) and set `Reply-To` on the transactional and
      notification e-mails (the newsletter already sets `Reply-To: jan@myspeedpuzzling.com` per campaign)
- [ ] Inky `<spacer size-sm>` never shows anywhere (its `hide-for-large` class inlines `display:none` and the mobile
      rule that would show it is not in `email_document`); spacing relies on paddings - replace them with `size` or a
      plain spacer table when touching a template

## Duplicate results (#221)

Plan: [`features/duplicate-results.md`](features/duplicate-results.md).

- [ ] "Possibly saved twice" marker in the player's results list (`PlayerSolvedPuzzles`) for results with an open
      case - left out of P4 while those templates are being reworked
- [ ] "Your results" backlog (491 planned 2026-10-02, sending since ~16:00, one e-mail a minute around the clock,
      crons live in lily.srv) - after the first day
      watch bounces/complaints, the reaction rate and the folder at Gmail / iCloud / Seznam (admin "Contacts"); lower
      `RESULT_REVIEW_EMAILS_PER_RUN` or raise `RESULT_REVIEW_EMAIL_SPACING_SECONDS` on the box if it goes badly
- [ ] Admin overview: prevented saves (re-sends caught, "saved anyway" after the warning) next to the monthly trend -
      the doc's success measure; no query reads `result_duplicate_prevention` yet (left out of the 2026-10-08 redesign,
      which was presentation only)

## Live activity feed (Hub + Recent activity)

Shipped: [`features/live-activity-feed.md`](features/live-activity-feed.md).

- [ ] A week after deploy: compare `RecentActivity` re-renders in Tempo with the baseline in §1.2 (7,281 polls
      Thu 12–24 UTC, 91 % from tabs open 3+ hours)
- [ ] Once Live Components end a request whose `fetch` rejected by themselves (symfony/ux#1986, open in 3.9.1): remove
      `assets/live_lost_request.js` and the workarounds in `live_refresh_controller.js`, `recap_settle_controller.js` and
      `loading_place_controller.js`; `LiveLostRequestScriptTest` fails when that day comes
- [ ] `mercure_hub_controller.js` (unread counts, chat) has no recovery: on iOS 18 the stream can stay "open" but dead
      after resume, a non-200 answer closes it for good, and the open stream keeps signed-in pages out of Chrome's
      back/forward cache - close on `pagehide`, reopen on `pageshow` / visible, reconnect with backoff (§10 of the doc)
- [ ] Before a competition with thousands watching: push rows rendered once per locale through Mercure instead of
      per-viewer refreshes, after a load test through Traefik (§6.1 of the doc)

## Result detail modal + unified ranking rows (#222)

Shipped: [`features/puzzle-result-detail.md`](features/puzzle-result-detail.md),
[`features/puzzle-leaderboard-chart.md`](features/puzzle-leaderboard-chart.md) §"Row layout".

- [ ] Translate the new `puzzle_result.*` and `puzzle_times.leaderboard.*` keys (English only so far) + the `loading`
      spinner label (English only from before)
- [ ] Real-device check after deploy: the phone sheet, iOS swipe-back and the Android back button closing the modal
- [ ] Click through the signed-in edit-time and feedback modals after the `dynamic_modal_controller.js` rewrite
- [ ] Editing a time from the result detail opened on the profile lands on the puzzle page afterwards, not back on the
      profile (edit context `puzzle-detail`)
- [ ] The modal's rank is always the unfiltered leaderboard rank - with a country / first-try filter on the puzzle
      page it can differ from the row's rank
- [ ] After a link out of the modal, the page shows up twice in history (Back from the next page, then once more on
      the same page) - accepted trade-off of pausing Turbo's history, see the hotwire guide
- [ ] Profile pair/team tabs count distinct puzzles while their rows are per puzzle *and* pair - "Pair (1)" can have 2
      rows; decide whether the tab should count rows
- [ ] Older, found on the way: `templates/puzzle/brand_hub.html.twig` uses `column-gap-*`, which Bootstrap 5.2 does
      not have (no-op)

## Leaderboard chart switch (distribution / rankings)

Shipped: [`features/puzzle-leaderboard-chart.md`](features/puzzle-leaderboard-chart.md) §"Chart switch".

- [ ] Click the switch as a member in a real browser (dev is not signed in as one): both ways on London Postcard, zoom +
      reset in the rankings, tooltips in the distribution, no console errors. Both views and a short board were checked
      on screenshots of rendered pages (375 px + 1,280 px, 2026-10-02); the Live switch itself was not clicked yet
- [ ] Rankings on big boards ship 118 KB of chart JSON with every re-render (London Postcard); if members use it a lot,
      send a `firstAttempt` flag array and map colours in JS (~ -40 KB)

## First-try integrity (#217)

Shipped: [`features/first-try-integrity.md`](features/first-try-integrity.md).

- [x] Hub banner for players with first-try conflicts - part of the "Review your results" banner since duplicate
      results P4
- [ ] Remind about unresolved first-try conflicts in the digest e-mail
- [ ] A few weeks after the deploy: how many of the 3,170 duplicate pairs (2026-09-30) got resolved - decide whether
      the rest needs another nudge
- [ ] Object-storage lifecycle rule for `tmp-uploads/` (24 h) as a second safety net next to the
      `myspeedpuzzling:prune-photo-stash` cron, if Hetzner Object Storage supports one

## FrankenPHP worker restarts (found 2026-09-30, session research)

- [ ] The `max_requests 500` guard against memory leaks probably never fires: FrankenPHP 1.12.7 resets its request
      counter every time the Symfony worker script restarts, and that script restarts every 500 requests too (locally,
      both limits at 10: 100 requests → 0 thread restarts; script limit 1000 → 9). If the guard matters, set
      `FRANKENPHP_LOOP_MAX` above `max_requests`. Never pair it with a persistent PDO connection: FrankenPHP does not
      close those on a thread restart (reproduced: 2 threads, 9 restarts, 11 connections left) - the session handler
      deliberately uses the worker's Doctrine connection instead.

## Insights page (`docs/features/insights/page.md`, Phase 6)

- [ ] "Expected for you / Prediction as shown" switch from the prototype (6a built only the calibrated view)
- [ ] Median histogram: median and "your usual" marker lines (6a colours the bars faster / slower instead)
- [ ] Sticky filter bar - collides with the player header's compact bar today; needs one shared sticky stack
- [ ] `_insights.scss` (~1,100 lines) lives in the global `app.scss`; move it to its own Encore entry via
      `page_stylesheets` once the page is public (needs `docker compose restart js-watch` on dev)
- [ ] `recalculate-puzzle-intelligence` on production is 25.4-25.8 s (2026-10-19, after 3a + 4a + 3b; was 16-18 s
      before Insights, plan budget ~+8 s): profile the steps and trim before more is added to the batch
- [ ] Personal estimates (`docs/features/insights/estimates.md`, 6c): estimated tiers on the other thumbnail corners
      (profile results, recent activity, ladders, most solved, round results, result detail, calendar) - only the
      marketplace cards carry them; `ResolveDifficultyTiers` needs its own estimated-tier read
- [ ] Personal estimates: no line on the solved, sell/swap and lend/borrow lists (not in the plan's list) - decide
- [ ] Personal estimates: a list row whose puzzle has a tier but no time (no pace at that size) shows no line and so no
      estimated tier
- [x] Personal estimates at the launch (§8): the "while hidden" branches removed with `INSIGHTS_PUBLIC` (#728) -
      the Insights panel's prediction block, the Picker card's prediction row and the `GetPlayerPrediction(s)` calls
      they needed
- [x] The collections "+ predictions" display mode is retired (Jan 2026-12-10): the menu is Off / My times; a stored
      `times_predictions` reads as `times` (`CollectionDisplayMode::effective()`, no migration). Optional later: a
      data migration of the stored value, then drop the enum case
- [ ] Decide whether the Picker's budget / gap filters read picture estimates at k = 0 (measure the Picker then) (premise superseded: the candidate
      has been the shown model since 2026-10-31)
- [x] `SkillMapBuilder::IMAGE_TRAITS_ARE_PREVIEW` flipped to `false` on 2026-12-11 (Jan; `describe` at 98.1 %, the
      rest lands within hours): image traits can now be strengths / weak spots
- [ ] `_insights.scss` into its own Encore entry now that the page is public (see above)
- [ ] Jan: an announcement modal for the Insights launch? (`docs/features/announcement-modals.md`, plan §8.4)

## Insights recalculation writes only what changed

Shipped 2026-09-30: [`features/puzzle-intelligence/README.md`](features/puzzle-intelligence/README.md) §"Writes: only what changed".

- [ ] After the deploy: WAL per day on lily and `n_tup_upd` of the eight insights tables, against the 2026-09-30
      research (~13 GB/day, 43 % of all WAL, ~111k row updates per run)
- [ ] `player_rating_snapshot` has no reader, grows by 17.5k rows a day (575 MB on the 2026-09-25 copy) and is now most
      of the recalculation's WAL (2.2 GB on a replayed day): the first run of every day inserts 17.5k rows into four
      indexes of a 2.7M-row table (82-151 MB), and every run updates the snapshots of the players whose rating or skill
      moved. Decide: keep as is, one row per day written once, room for HOT updates (fillfactor), or drop the table
- [ ] `ImprovementRatioCalculator` orders a player's solves of one puzzle by `COALESCE(finished_at, tracked_at),
      tracked_at` only, so equal timestamps come back in plan order and a few "4+" ratios differ between any two runs
      (now: rewritten, before: invisible). `pst.id` as the last tie-breaker (also `buildTransitionsCte()` and
      `PredictionReconstructor`) makes it deterministic, changing those few ratios once
- [ ] `myspeedpuzzling:recalculate-puzzle-intelligence --player=UUID` removes every other player's baselines, skills,
      ratings and improvement ratios (and so most difficulty scores) until the next full run - its cleanups delete what
      the run did not produce, as they did before 2026-09-30. Scope the cleanups to that player, or drop the option

## Database indexes (2026-09-30 review)

Registry and how the numbers were taken: [`database-indexes.md`](database-indexes.md). Shipped: `custom_notification_unread`,
`custom_player_search_trgm`, two unused `puzzle_solving_time` indexes dropped. What an index could not fix radically:

- [ ] After the deploy: `pg_stat_user_indexes.idx_scan` of `custom_notification_unread` and `custom_player_search_trgm`
      is growing, and the `pg_stat_statements` mean of the unread count and the player search dropped
- [ ] `GetRanking::allForPlayer()` (profile ranking) is the web statement with the most total time: 114-128 ms mean, ~13k
      calls a day, 0.3-0.7 s for players with 100+ puzzles on production. A covering `(puzzle_id, player_id,
      seconds_to_solve)` index only gets 1.7-1.9x - the aggregate and the two window functions over every player's
      best time on those puzzles are the cost. Rewrite to "players with a better best time + 1" per puzzle, or cache
- [x] `MostActiveSoloPlayers` this/last month: 64-80 ms, ~2.4k calls a day - resolved by deletion (Home feed +
      Community, Phase 1: Most active reads the precomputed `community_player_stats`)
- [ ] Notifications page (`GetNotifications::forPlayer()`): 112 ms mean, 58k buffers a call for players with thousands
      of notifications - every branch reads all of them before `LIMIT 200`; limit inside the branches first
- [ ] `SearchPuzzle::byUserInput()`: 53 ms mean, ~13.5k calls a day. A term of 3+ characters is index-served (0.5-12 ms
      locally); the mean comes from calls without a term (library pages, filters, API: ~110 ms locally - `ILIKE '%%'`
      and the `match_score` CASE with the non-inlinable `immutable_unaccent()` run on all 41k puzzles) and 1-2
      characters (~70 ms). Skip the search conditions when the term is empty; plain `unaccent()` for short terms
      (as `SearchPlayers` does)
- [ ] Two hand-made indexes exist only on production (`custom_puzzlers_gin`, `custom_seconds_to_solve_order_asc`, both
      used): put them into a migration + `tests/bootstrap.php` with the query they serve, or drop them

## Hidden puzzles asked with `NOT IN` (`SecretPuzzlesOnLists::sqlNotHidden()`, 2026-12-29)

The planner counts the set into every row it looks up (the reason stands at `sqlNoneHidden()`; offers read it once as an array).
Counted once per collection, so worth measuring:

- [ ] `GetCollectionsSharedWithViewer` (the number of puzzles of each collection shared with somebody)
- [ ] `GetOrganization` (the number of puzzles of each collection of an organization)

## Speed check of the autumn SEO round

Measured 2026-09-30: [`features/seo/performance-2026-10.md`](features/seo/performance-2026-10.md).

- [ ] Decide on JIT for web requests: `PGOPTIONS='-c jit=off'` on the web + api containers (lily.srv), or
      `ALTER DATABASE speedpuzzling SET jit = off` - it cost 34 ms of the 83 ms London Postcard pairs query, and a query
      estimated above 500k pays another 150-400 ms (numbers in the doc)
- [ ] After the deploy: Sentry p95 of `GET puzzle_detail` for the biggest boards (London / New York Postcard),
      `GET ladder`, `GET ladder_solo_500_pieces`, `GET sitemap_players`, and the brand hubs for signed-in players
- [ ] Tracker page: take `GetStatistics::globally()` (a sum over all solving times on every request) from the
      homepage's 60 s snapshot (`HomepageStatistics`)

## Prediction history

Design: [`features/puzzle-intelligence/prediction-history.md`](features/puzzle-intelligence/prediction-history.md) (2026-09-30).
First delivery = store + backfill; the UI comes after it.

- [x] Build it: columns + live recording on add/edit + backfill command (2026-09-30)
- [x] Recap page and API `POST /api/v1/me/solving-times` read the stored prediction (fallback to computing it only
      while a back-dated time is still pending)
- [x] Backfill on production 2026-09-30: 393,074 times of 6,977 players in 27 min (first attempt OOM-killed by Sentry
      console tracing - command excluded since 7581129d)
- [x] Cron `34 1,7,13,19 * * *` Prague in lily.srv (c32e756), Sentry monitor `backfill-solving-time-predictions`
- [x] Calibration check (first numbers after the backfill): personal predictions 74 % inside their range, median
      -0.3 % (well centred); statistical only 32 % inside the p25-p75 range and players a median 9.8 % faster than
      predicted - fixed by prediction model v3 (Insights 3b, 2026-10): on a time split first tries 50.8 % inside the
      50 % window, bias -0.2 % (README "Step 8", Accuracy)
- [x] `--recompute-reconstructed` on the backfill command (Insights 3b): selects the shown predictions reconstructed by
      an older model version (no bulk reset to NULL); `live` rows stay. Production run: prediction-history.md "Production
      run for v3"
- [ ] Model v3 rollout on lily.srv (after the deploy): run `myspeedpuzzling:fit-prediction-model` once, then the
      detached `backfill-solving-time-predictions --recompute-reconstructed` (~1 h, resumable, prediction-history.md
      "Production run for v3"); cron rows `11 4 * * * myspeedpuzzling:fit-prediction-model` and
      `51 4 * * * myspeedpuzzling:report-prediction-calibration` (Prague; the report after the fit)
- [ ] Time verification on shrunk and 500-scaled predictions (model v3): the scan and the form check ignore first-try
      predictions of puzzles with 1-4 indices and those resting on the 500-piece pace scaled to a thin size
      (`pace_source = 'scaled_500'`) - they keep the expectations they had; using them would cover more first tries -
      decide, and bump `SuspiciousTimeClassifier::VERSION` with it
- [ ] Stale leave-one-out prior after a piece-count fix or a brand merge, until the next daily fit: the puzzle's own
      share (`difficulty_prior_puzzle`) is subtracted from a group it was never part of (or no longer is) - bounded
      by a day; refit on such catalogue changes or keep the share per group (review of Insights 3b)
- [ ] The fit's centre uses the pace-history row's baseline (as of the attempt), the live prediction today's
      `player_baseline` - equal for a direct baseline, an interpolated one can differ slightly; measure whether it
      matters for the window calibration (review of Insights 3b)
- [ ] `RepeatHistory` (the repeat window's fit and evaluation) does not leave out repeats of the same moment the way
      `RepeatResiduals::beforeEverySolve()` does for live/reconstructed windows (review of Insights 3b)
- [ ] Live predictions before the first fit (the minutes between the deploy and `fit-prediction-model`) still write a
      v3 side row from the defaults (only the backfill waits for the fit) - a live row is history and stays; run the
      fit right after the deploy
- [ ] Prior-only predictions (k = 0) are stored side by side only (`SolvingTimePrediction::forDisplay()`); showing them is
      Insights Phase 6 (estimates, marked as estimated)
- [ ] Live drift / spread lag the batch by up to 15 minutes (only the batch writes pace-history rows): a live prediction
      right after another solve of the same piece count misses that solve's residual; the reconstruction later has it
- [ ] `solving_time_prediction` keeps one row per solo time per predictor and model version (~460k per version): prune
      the rows of versions nobody compares any more (after Phase 5's evaluation)
- [ ] Calibration buckets of repeats and of odd / 1500+ sizes are thin: revisit `PredictionModelFitter::MINIMUM_BUCKET_SAMPLES`
      and the fallbacks after a few months of live rows (`report-prediction-calibration`)
- [ ] Per-time outcome in the player's history (puzzle page "my times", profile): range, "12 % faster than predicted", inside/outside the range, members-only, hidden for players who opted out of predictions (stored anyway), decide for unboxed/suspicious times
- [ ] Mark `reconstructed` predictions in the UI ("reconstructed from your earlier solves") vs `live`
- [ ] Player-level accuracy: how often inside the range, average beat, trend over time (Insights section)
- [ ] Ideas for later: "beat the prediction" streaks/badges, API fields on result rows (additive: `prediction`, `faster_than_predicted_percent`)

## Pair/team predictions (`features/puzzle-intelligence/README.md` "Pair and team predictions")

- [x] After the deploy: cron row `56 4 * * *` for `myspeedpuzzling:fit-group-prediction-model`, first fill with
      `--rows`, then `PREDICTION_GROUP_ROWS=1` (prediction-history.md "Production run for the pair/team rows") - live on
      lily (checked 2026-12-11: cron installed, flag on, 84,207 rows, last fit 2026-12-11 04:56)
- [x] Once a few thousand live rows exist: read the live slice - done 2026-12-11 (5,233 live rows,
      `features/pair-team-predictions/README.md` "Research facts"); v2 and showing them: `features/pair-team-predictions/`
- [ ] Windows still too narrow out of period for picture-only difficulty (44-45 / 74-76 %, bias +2 %) and at events
      (45 / 74-75 %); puzzles with no difficulty at all are now scaled like picture-only ones - re-measure on a split
- [ ] The difficulty is the shown rule as of the solve; try the candidate v4 posterior when v4 is shown (expected small:
      a few thousandths against a pair's/team's 0.11-0.18 error) (premise superseded: the candidate
      has been the shown model since 2026-10-31)
- [x] Pair/team predictions are shown since 2026-12-12 (`features/pair-team-predictions/`)
- [ ] Model v2 (`features/pair-team-predictions/evaluation.md`): Jan - keep H3 (the puzzle offset, −2.7 … −4.2 % on
      first tries, killed by one slice of 70 results +1.9 %; at 10-27 repeats +1.0 %, experienced pairs' repeats
      +2.3 %)? one constant, `GroupPredictionModel::KILLED_PARTS`
- [ ] Model v2: H4 (members' shown v7 predictions as the base) killed on cost (300 ms per member × result through
      `reconstructUnsaved()`) - retry only with a batch as-of query in `CandidateModelFitter` and a refit per cut
- [ ] Model v2: first tries of a puzzle without any difficulty 35-39 % / 61-64 % in the windows (16 % of the recent
      first tries, new puzzles waiting for their picture estimate) - estimate a new puzzle's picture soon after it is added
- [ ] Model v2: the loader reads every member's earliest solve of each puzzle (H2's knowers, ~5 s of the daily job)
      although `knowers` is killed - skip it while it is
- [ ] Production: after the v2 deploy the first daily run writes all v2 rows as reconstructed (84k, ~30-50 s, ~400 MB
      of `messenger-consumer`'s 512 MB) - run it once by hand with `--rows` and `SENTRY_DSN=` before the cron does

## Image estimates in the predictions (Insights 5d, `features/insights/image-estimate-gates.md`)

- [x] lily.srv: a daily cron row for `myspeedpuzzling:evaluate-image-estimates` (`23 8 * * *` in
      `/etc/cron.d/myspeedpuzzling`, after the 4×-daily prediction backfill)
- [x] Before the launch decision: final derive → `backfill-solving-time-predictions --recompute-image` (detached, ~1 h)
      → `evaluate-image-estimates` (prediction-history.md "Production run for the image rows") - done 2026-12-10:
      gate v3 record, every group closed (500 box / 500 flat / ≤ 300 flat miss only the honesty rule's ± 3 points on
      the interval; point hits ≈ 0.49 / 0.81). Jan: keep the gate as it is, groups open as data grows
- [ ] The image predictor's window = the estimate's interval as the puzzle term with the statistical k = 0 quantiles; if
      the window gate fails on the real backfill, fit a calibration table of the image rows' own (like
      `PredictionModelFitter`'s first-try buckets) rather than loosening the gate
- [ ] Gate v2 (2026-10-27): honesty is the binding rule on production (500 flat 50 % window 0.478 out of period, 500 box
      80 % 0.837) - the picture-only window's hit rate drifts ± 5 points between periods. Levers, side by side first:
      a recency-weighted image scale fit, heteroscedastic estimate intervals (image review P4)
- [ ] Jan (plan B1): show the tier as a range? The 80 % interval's tier range holds the measured tier 93 % but spans
      2.55 tiers on average - a coverage rule joins the gate only if the range is what members see
- [ ] Gate a candidate time model with `myspeedpuzzling:evaluate-prediction-candidate --candidate=statistical:4
      --reference=statistical:3` once its side rows exist (the launch `MODEL_VERSION` bump's proof) (premise superseded: the candidate
      has been the shown model since 2026-10-31)
- [ ] No estimate history: a reconstruction uses the out-of-fold estimate current when it runs (the derive re-pushes
      nightly). Store estimate history only if a gate decision ever needs "the estimate as of the solve"
- [ ] `puzzle_difficulty.blend_prior_log` / `difficulty_prior_puzzle.blend_prior_log` have no reader yet - the Picker and
      bulk readers of Phase 6c; and `ShelfPicks::estimates()` (computation.md §4c.7) is 6c's seam for picture-only shelf picks (premise superseded: the candidate
      has been the shown model since 2026-10-31)
- [ ] Whether the shown statistical prediction should shrink toward the image prior at k = 1-4 once the gates pass
      (research: 0.133 → 0.124 at k = 1-2) - a model change: bump `TimePredictionCalculator::MODEL_VERSION`, never
      switch it by the gate record (premise superseded: the candidate
      has been the shown model since 2026-10-31)
- [ ] Root cause of stale side rows: a duplicate merge (`migrateToPuzzle()` keeps the prediction), `moveToPuzzle()` and a
      solve back-dated in front of others never re-evaluate the later times of the same puzzle - their stored statistical
      row still says "first try" (or a stale personal prediction). The image work list now closes such times with
      "not predictable" rows (143 on the dev copy); re-evaluating the affected later times on merge / move / back-dated
      add would fix the statistical rows too
- [ ] The backfill work list's image condition costs ~1.2 s over 523k times with an estimate for every puzzle (the
      "nothing to do" cron ~0.7 → ~2 s); watch the Sentry monitor of `backfill-solving-time-predictions`

## SEO site-wide links (WS-F2)

Shipped with WS-F2 of [`features/seo/implementation-plan-2026-10.md`](features/seo/implementation-plan-2026-10.md).

- [ ] The footer "Popular searches" are hand-picked, hardcoded links (5 brand × pieces pages, 4 brand hubs, the WJPC
      2022-2026 event slugs, the hardest 1000-piece list) - all checked live on the production copy 2026-09-30.
      Renaming one of those brand or event slugs breaks a link on every guest page; revisit the picks yearly (new WJPC)
- [ ] The "how long" guides are English-only: their links on the pieces hubs, brand × pieces pages, `/puzzle` and in
      the footer say "(in English)" in the other five languages - drop that when the guides get localised (plan, open decisions)

## Sign-in / sign-up UX redesign

Phase 1 shipped 2026-09-29: [`features/auth-ux-redesign.md`](features/auth-ux-redesign.md) §8. Phase 2 (6-digit code) shipped 2026-09-29: §9.

- [x] Phase 2: 6-digit code in the sign-in e-mail + code input on `/login-link/sent`, attempt cap, audit, e-mail subject with the code (§9)
- [ ] Real-device check of the code: iOS Mail / Gmail "one-time-code" autofill from the e-mail subject, paste from the notification, Instagram in-app browser end to end (request -> mail app -> back -> code)
- [ ] After a month: `auth_audit_log` `sign_in_code_used` vs `sign_in_link_used`, and `sign_in_code_failed` by `metadata.code` (lots of `locked_out`/`throttled` from one IP = somebody guessing - then add a `warning` log for clustered lock-outs, spec §6.4)
- [ ] Test the redesigned forms with 1Password, Bitwarden, iCloud Keychain and Chrome on Android (save on register/reset, fill on login) - §6.4
- [ ] Real-device check of the in-app notice: Instagram + Facebook on iOS and Android (UA tokens drift; "Open in Chrome" intent, copy link)
- [ ] Watch `auth_audit_log` sign-in-link use rate before demoting "Email me a sign-in link instead" to a text link (D7)
- [ ] 16px inputs site-wide, then drop `maximum-scale=1` - [#216](https://github.com/MySpeedPuzzling/myspeedpuzzling.com/issues/216)
- [ ] `/welcome?return=` (spec §5.4) - not built; registration still ends on the welcome page
- [ ] Apps: a guest on a German page gets "Sign in to continue" in German, but the sign-in sheet opened from it follows the phone's language (its `return` is `/native/after-sign-in`, which carries none; `docs/features/return-url.md` D3). Needs a device walk: the shells match that address

## Difficulty on puzzle lists and thumbnails

Shipped with #214, thumbnails + profile/marketplace filters 2026-10-03 (d8b3183d, b39d8e30). Design: [`features/list-difficulty-and-my-list-filter.md`](features/list-difficulty-and-my-list-filter.md).

- [x] Turbo-stream re-renders of a library card (move, lend, wish, ...) keep the difficulty, solve count and `data-difficulty-tier`: the card asks for its one puzzle (2026-12-23)
- [x] ... the sell/swap list's own card too, and a streamed library card has its estimate, "My times", Practice line, offers and box to tick (`Services\ResolveReplacedRow`, 2026-12-30)
- [ ] A borrowed puzzle on the unsolved page gets no row back after a wish (`GetUnsolvedPuzzles::byPuzzleIdAndPlayerId()` knows only the player's own ones), so its mark comes with the next reload; by the code "Remove from …" there takes the card off although the loan goes on (`CollectionRemovalResponder`) - to check
- [ ] Same for the marketplace card re-rendered by the reserve / unreserve streams (`sell-swap/_mark_reserved_stream`, `_remove_reservation_stream`): no corner until reload - resolve the one puzzle's tier with `ResolveDifficultyTiers` there
- [ ] Round results show no tier for a puzzle without any picture either (the gate is "picture is out", the cheap proxy for "revealed") - expose the hide state from `GetEditionRounds` if that ever matters
- [ ] Sort by difficulty on the profile results and the marketplace (the comparison has it) - not asked for yet
- [ ] Costs were measured on the dev copy only - check the Hub, `/ladder` and the marketplace in Tempo a week after the deploy
- [x] `templates/_most_solved_puzzle.html.twig` deleted - unused since the Hub's Most solved became a component (efc8b2b4)

## Social login hardening

Shipped 2026-09-29; Google + Apple public 2026-09-29, Facebook 2026-09-30 (Meta app published, flag removed). Design: [`features/auth-hardening/README.md`](features/auth-hardening/README.md) §Hardening 2026-09-29.

- [ ] Stripe mails to Apple relay addresses: Stripe customers carry the account e-mail, so receipts to `@privaterelay.appleid.com` come from Stripe's domain and are likely dropped by the relay - Stripe custom e-mail domain + register it with Apple, or accept ([`setup-apple.md`](features/auth-hardening/setup-apple.md) §Open questions)
- [x] Translate the interstitial strings `auth.social.confirm.sign_in_and_connect` / `duplicate_accounts_help` and re-translate `auth.social.confirm.have_account` in cs/de/es/fr/ja (2026-09-29)
- [ ] Deliberately NOT done: Gmail dot/plus normalisation of provider emails when matching accounts (rule 2/3 compare the canonicalised address as-is)
- [ ] True account merge (two accounts, two players) stays a manual admin operation - write the runbook when the first request comes in
- [x] "Continue with Microsoft" (personal accounts, ~13 % of players have a Microsoft mailbox) - code shipped dark 2026-09-30 ([`microsoft-plan.md`](features/auth-hardening/microsoft-plan.md))
- [ ] Microsoft go-live: Jan's console work per [`setup-microsoft.md`](features/auth-hardening/setup-microsoft.md) (prod + `MySpeedPuzzling Local` registrations) → local test with the local values in `.env.local` → prod values to Infisical (`MICROSOFT_CLIENT_ID`, `MICROSOFT_CLIENT_SECRET`, `MICROSOFT_CLIENT_SECRET_EXPIRES_AT`) + deploy = public → verify the publisher domain (`/.well-known/microsoft-identity-association.json`) → smoke test
- [ ] Box: `docker compose pull bot-blocker && docker compose up -d bot-blocker` so bot-blocker `7effa7c` (Microsoft's verifier always passes on `/.well-known/microsoft-identity-association.json`) is live before the publisher-domain verification
- [ ] Microsoft client secret rotation due: _fill in when the prod secret is created (creation + 23 months)_ - runbook in [`setup-microsoft.md`](features/auth-hardening/setup-microsoft.md) §Secret rotation; Sentry warns daily from 30 days before `MICROSOFT_CLIENT_SECRET_EXPIRES_AT`
- [ ] Upgrade path at the first rotation: certificate credential (`private_key_jwt`) instead of a client secret ([`microsoft-plan.md`](features/auth-hardening/microsoft-plan.md) §6)

## Puzzle approvals

Shipped 2026-09-25. Design: [`features/puzzle-approvals.md`](features/puzzle-approvals.md).

- [ ] Tell the adder when their puzzle is approved or merged (notification type + `GetNotifications` branch)
- [ ] Count approvals in `GetModerators` (reads `reviewed_by_id` today; `puzzle_moderation_decision` has everything)
- [ ] A read-only history page over `puzzle_moderation_decision` (who decided what, filter by player)
- [ ] Unapproved brands on production: 57 after the 2026-10-03 cleanup (was 213), 10 of them without a pending puzzle, so the queue never shows them - see [Duplicate brands](#duplicate-brands)

## Duplicate brands

Design + survey: [`features/brand-duplicates.md`](features/brand-duplicates.md). Merge API shipped 2026-10-03.

- [x] Cleanup 2026-10-03 (report: `~/Downloads/msp-brand-duplicates-2026-10-03/cleanup-report-2026-10-03.md`): 2,277 → 2,057 brands, 217 merged, 3 empty deleted, 35 approved; no two brands share a name ignoring case/spacing any more
- [ ] Community review of the 137 puzzle merge requests filed by the cleanup (`/admin/puzzle-merge-requests`)
- [ ] Jan's calls from the report: D-Toys/Roovi display name, Big Ben, generic "Jigsaw puzzle" names, Miniwan, Valo, Zdeko, Canadian Art Prints, Whitman Guild, Boynton, Britto/Scenic; 4 Renoir puzzles to re-brand to MarMa
- [ ] Approve or merge the 10 unapproved brands that have no pending puzzle
- [x] Hardening: one brand resolver for `AddPuzzleHandler` (incl. multiscan quick-add) / `AddPuzzleToCompetitionRoundHandler` - `ManufacturerResolver`, case + spacing only (2026-10-03)
- [ ] Hardening: unique index on the normalised brand name (race-safe insert) - possible now: zero collisions since the 2026-10-03 cleanup
- [x] Hardening: every brand picker lists unapproved brands too (2026-10-03)
- [ ] Hardening: approval queue suggests unapproved twins and refuses "approve" for a same-key approved brand
- [x] Hardening: brand picker's client-side match compares the plain name (exact, else a single prefix match), not `includes()` on the option HTML (2026-10-03)
- [x] Brand pickers find a brand typed with other punctuation, and do not add it again (2026-12-28)
- [ ] Hardening: no brand may sit unapproved without anyone being asked (queue shows brands without a pending puzzle)
- [x] Internal API: delete an empty brand (`POST /internal-api/manufacturers/{id}/delete`, 2026-10-03)

## Image storage (bucket audit 2026-09-22)

Full scan of the bucket against every DB image column; fixes shipped in lily.srv (imgproxy source limit 30 → 60 MP,
images-cache re-resolves imgproxy on Docker DNS). Lists in `~/Downloads/msp-image-audit-2026-09-22/` on Jan's Mac,
raw scan on the box in `/root/bucket-scan.csv` + `/root/db-image-refs.tsv`.

- [x] New result share images live on local disk for 48 hours, never in the bucket (2026-10-18, `ResultImageCache`):
      lily.srv volume `result-images` shared by web/api/cron, hourly `myspeedpuzzling:prune-result-images`, ~1.3 GB in
      use; a deleted player's cards go with `DeletePlayerStoredFilesHandler`. Replaces steps 2-3 of the plan below
- [x] Deleted the cards still in the bucket (2026-10-18): 490k `players/<id>/results/<id>.png` ≈ 420 GB, with the
      ~23k of them that still carried EXIF/GPS; nothing referenced them (checked every DB image column). rclone on
      lily, log in `/root/prune-bucket-result-images.log`; a second pass found nothing left
- [ ] Handlers never delete the previous object when a finished photo / logo is replaced or the time is deleted - delete
      the old key in the handler. **Not for puzzle pictures: a replaced one is kept on purpose** ("Restore this picture",
      taking a merge back, a box picture later - `docs/features/puzzle-approvals.md` "Restoring a picture")
- [ ] One-off: delete the existing orphans after a spot check - 6,862 ≈ 16 GB in the audit, a list made before the rule
      below, so **never delete from it as it is**. A new list leaves out every puzzle picture (the files at the top of the
      bucket), the archive `originals/` and whatever the decision log or the merge records name
      (`GetStoredFileReferences::neededByHistoryAmong()`). Avatars: `myspeedpuzzling:storage:delete-orphaned-avatars`,
      #213 - see [`features/account-deletion.md`](features/account-deletion.md); a deleted account's files now go automatically
- [ ] Optional: downscale the 84 pre-`ImageOptimizer` originals above 30 MP to 2,000 px like today's uploads
      (`2-oversized-originals-over-30mp.csv`); not needed for serving since the limit covers them
- [x] A large imgproxy preset - shipped 2026-09-30: `puzzle_large=rs:fit:1200:1200/f:jpg` (lily.srv
      `IMGPROXY_PRESETS` + local `compose.yml`; JPEG pinned so every link previewer takes it and the bytes never
      depend on `Accept`; its `eth:0` went with `IMGPROXY_ENFORCE_THUMBNAIL` on 2026-10-19). Used by the image
      sitemap, the puzzle `og:image` + Product JSON-LD, the event/edition/series JSON-LD `image` and the photo
      links (puzzle page, own finished photos) - no public page links a raw original (`/original/…`) any more;
      admin review pages still do on purpose
- [x] Stored originals with EXIF/GPS - stripped 2026-09-30: `/original/<key>` serves the raw file to anyone who
      knows the key (it is in every thumbnail URL), and 21,658 of 112,548 originals carried a GPS position. Lossless
      strip job (scripts removed afterwards, in git history at `ad0ddbf2`, `tools/image-metadata-strip/`): 66,710 objects stripped
      under the same keys + 308 already clean, every one verified (stored checksum, pixel compare of backup vs
      object, rendering of 3,002 keys through imgproxy). Work dir `/root/msp-exif-2026-09-30/` on the box
- [x] Backups deleted 2026-09-30 after the full verification plus an independent spot check (Jan: "check all photos
      are ok, then delete the backup") - no rollback any more; the per-object audit CSVs went too (camera/date details)
- [x] ~~Cloudflare prefix purge of `img.myspeedpuzzling.com/original/` + `img.myspeedpuzzling.com/puzzle/`~~ - skipped
      (Jan, 2026-09-30): old cached copies expire on their own (1-year TTL, rarely requested files are evicted much
      sooner, and no public page links an original any more); `cdn.*` and every imgproxy render are clean
- [x] `puzzle_medium` and every crop/resize of a HEIC source were drawn from its embedded ~240×320 preview
      (`IMGPROXY_ENFORCE_THUMBNAIL=true`) - setting removed 2026-10-19 (lily.srv `616bfc3`, journal `2be5d17`,
      681 cached HEIC/AVIF renders deleted). AVIF was never affected (no embedded preview)

## Multiscan

Shipped 2026-09-22. Design and plan: [`features/multiscan/README.md`](features/multiscan/README.md).

- [ ] Aggregated lending notification ("Anna lent you 6 puzzles") instead of one per puzzle
- [x] Tray persistence across a reload (`sessionStorage` mirror + `restore()` action) - shipped 2026-09-28 with the required quick-add photo
- [ ] Native apps: a multi-mode scanner in the iOS/Android shells (today the single-shot native scanner is re-opened per code)
- [x] More actions: mark solved without a time (shared date) - shipped 2026-12-09 as "Mark as solved" (also on the
      collection and unsolved selection bars, [`features/collections/bulk-actions.md`](features/collections/bulk-actions.md) "Mark as solved")
- [ ] More actions: list for swap/free, remove from library
- [ ] "Undo last batch" for lend/return
- [ ] Watch the numbers after a few weeks: not-found rate, links created (`puzzle_change_request` rows with `proposed_ean` only), quick-adds
- [ ] Recognise the box from a photo (2026-12-09 inventory feedback: small brands without barcodes, names in an
      alphabet the player cannot read - she used Google Lens): in the resolve sheet "Take a photo of the box" → read
      its text (name, brand, pieces) and translate the name, then search the catalogue with it and prefill quick-add.
      The image pipeline's `box_text` analysis (`tools/puzzle-vision`, `/admin/box-text-mismatches`) already reads box
      text offline; a live path needs an on-device or hosted OCR + translation within a request, and a visual match
      against catalogue images (the pipeline's fingerprints) would cover boxes with no text worth reading

## Getting started / newcomer onboarding

Shipped 2026-09-20 (`1f59d530`). Design, research and rules: [`features/getting-started-guide.md`](features/getting-started-guide.md).
Mirrored in [#212](https://github.com/MySpeedPuzzling/myspeedpuzzling.com/issues/212).

**Not built yet**

- [ ] First-time celebration: after the very first saved time, a small "Nice!" moment (reuse the picker's confetti) with
      links to *My statistics*, *Leaderboard* and *Finish my profile* - the best moment to introduce those features
- [ ] Empty states with one sentence + one button on the owner's own empty profile, collections and wishlist
      (only empty statistics has one today); link to the guide's anchors `#track`, `#library`
- [ ] Welcome e-mail with the same first steps + the guide link (today only the verification mail goes out)
- [ ] `membership.full_description` is out of date: no Insights / picker filters, "coming soon" items that shipped

**Verify / decide**

- [ ] One real registration on production end to end: name → welcome screen → Hub card at "1 of 5" → guide, click
      *My statistics* and check the step gets its tick (the `mark-seen` beacon was never clicked in a real browser)
- [ ] Native-speaker read of the es / fr / de / ja texts (`onboarding.*`), Japanese first
- [ ] Should Statistics / Leaderboard ticks also count visits through the menu, not only a click from the guide?
      (costs a check on every view of those pages)
- [ ] Remove the NEW badges on "Getting started" and "Pairs & Teams" when they stop being new (no expiry built in)

**Measure**

- [ ] Compare activation (share of registrations with a solving time within 7 days) before vs after 2026-09-20 -
      SQL in the feature doc. If people stall at the fifth checklist step, drop "Add a favorite puzzler"

## Badge UI fine-tuning (`docs/features/badges-ui-handoff.md`, art: `tools/badge-art/README.md`)

- [ ] Real-device pass of the badge reveal page + XP launch reveal (iPhone Safari, Android Chrome): haptics, sound
      toggle, tap targets, hover space above the stage, locked look on OLED
- [ ] Holo tilt + medal back in the achievement modal (prototype P3; precompute the bitmap analysis in tools/badge-art;
      own code, not the GPL pokemon-cards-css); needs rarity + serial numbers
- [ ] Self-animating T4/T5 SVG shine as an extra tools/badge-art output (prototype P5; loop only in modal/reveal)
- [ ] Badge cabinet as a jigsaw board on the profile (prototype P1) - decide yearly reset / picture / 40 types on phones
- [ ] Event passport for one-off event badges (prototype P6), spinning medal for the reveal (prototype P4) - optional
- [ ] Check the 48 px e-mail PNGs in Gmail/Outlook dark mode
- [ ] `EligibilityScheduleTest::testTheEventPageAndTheEventsPageRows` fails on origin/main too (2026-10-10): its two
      events 22 and 50 days out both fall in November and merge into one events-page row - make it date-proof

## Player search (`SearchPlayers::fulltext`)

- [ ] One-letter and two-letter searches read every player and run `unaccent()` per row (`a` 27 ms, `ja` 13 ms on a
      copy of production): stored folded `player.search_name` / `search_code` like the puzzle keys would bring it to
      ~8 / ~4 ms, but `SearchText::fold()` is not Postgres' `unaccent()` (ł, ø, ß), so what is found changes - Jan's call.
      `ORDER BY match_score DESC LIMIT 10` has no tiebreak either (which 10 show for a short search is not stable)

## XP launch - after the switch is on (`docs/features/xp-levels/launch-2026-10.md`, `feature_flags.md` `xp-launch`)

- [ ] Remove `XpFeatureGate`, the `{% if xp_system_visible() %}` wrappers and the readiness check in `XpLaunchRevealRule`
      once the launch is settled; `XpLaunchReadiness` + `xp_settings.launch_ready_at` go with them
- [ ] Add `xp_leaderboard` (both tabs) and `achievement_detail` to `BlocklistCanaryTest` + `PrivateProfileCanaryTest`
      (needs fixture players with XP / achievements as positive controls)
- [ ] Query budgets of signed-in pages carry +1 for the header XP ring (`GetXpProfile`) since the gate opened for
      everybody - gone once the level rides on the viewer's profile row
- [ ] Re-run `myspeedpuzzling:xp-distribution` after the launch backfill: without achievement XP a local copy gave 112
      players at Level 50 and median level 10 (the curve was calibrated to a median of 13-14 with achievement XP) -
      decide whether the curve needs a touch

## Data import - answers in place (`docs/features/data-import/pairing-screens.md` "Answers in place")

- [ ] "Matched like last time": after an Untick the counts line under the title still says "Puzzles: N · Nothing waits for you" above cards that offer "Pick" (seen on the sandbox 2026-11-16, #388) - the line should follow the answer like the cards do.
- [ ] Nothing of the in-place answers has been tried on a real phone - only at 390 px in a frame on the branch and at desktop width on the sandbox.

Built without a browser: the server's streams and the script (in jsdom) are tested, the screen itself was never
looked at. To try on a phone (390 px) and a desktop, with an import that has all three piles:

- [ ] `…/import/{id}/puzzles/probably?part=differs`: "Yes, this is it" on several cards in a row - the card leaves,
      the next one is under the thumb, the page does not move, pictures do not flicker (the morph), "Undo the last
      one" brings the card back; the line at the bottom does not cover the card's buttons.
- [ ] `…/puzzles/probably` (the grid): "Yes, these N are right" - the next twenty appear from their beginning; the
      grid's own sticky bar and the line at the bottom do not overlap.
- [ ] `…/puzzles/not-found` and `…/puzzles/choose`: "Continue" / "Keep the others just for me" - small pile in
      place; a pile large enough for the worker (the working line appears and the page follows it).
- [ ] The chooser's round (`…/puzzles/choose` → "Do the next 20"): a tap shows the next puzzle from its top, the
      address changes, the browser's Back leaves the round sensibly; "Undo the last one"; another piece count asked
      in place; the search results' taps.
- [ ] `…/import/{id}/people`: save / "That is me" / a wrong code - the card changes where it stands.
- [ ] `…/add/list`: "Don't import this sheet" keeps the page where it is.
- [ ] Offline (DevTools) and a slow network: the button turns, a second tap does nothing, "That did not save…"
      appears under the card and the next tap works.
- [ ] A keyboard and VoiceOver: where focus lands after each answer, and that the line at the bottom is read.
- [ ] "Undo the last one" after one answer for several (the grid, a pile) - not built: it needs a handler that
      takes a set back without remembering "not this puzzle" (pairing-screens.md). Decide whether it is wanted.
- [ ] The grid: untick two tiles, send a set that is refused - the two stay unticked, the button's number is right,
      the warning is in view. A pile: pick "Don't import them", take a card back in the folded list - still picked.
- [ ] After answers on a pile's screen, reload: the same screen (`after=` in the address).
- [ ] `add/list` rows: the waiting state and the "did not save" line of the script (they use the frame, with
      Turbo's own waiting state only).

## Data import - recognising and parsing (stage 4b-1, `docs/features/data-import/columns.md`)

- [ ] Two tables standing side by side on one sheet can not both be imported: a stored row is one spreadsheet row,
  one table per sheet is its data. Needs rows per region when a real file asks for it.
- [ ] "Forget the spreadsheet's content" (README Q9) must also clear the questions' `examples` in
  `data_import_sheet.mapping` (up to three values of the file per question) and the `value` of row problems.
- [ ] Our own export's `.json`, `.xml` and the library export's ZIP are not read (the reader takes `.xlsx`, `.csv`);
  `custom:own:<name>` columns of the results export are unknown columns until the screen can make a new field.
- [ ] Puzzle Tracker's picture hosts (`KnownExportLayout::$pictureHosts`) are empty - fill them from the real export
  before stage 7 fetches a picture.
- [ ] `ImportSheetOptions::BY_MOST_ROWS` is no longer written (a mixed date column is asked); drop the constant
  once no stored sheet has it.
- [ ] Times and dates are settled from the first 5,000 rows of a table; a shape first seen further down is a row
  problem (`time_two_readings`), not a question. Fine for the real files (the largest sheet has 1,392 rows).
- [ ] The import's page does not update by itself while sheets are recognised and parsed (a refresh link); the
  "Sheets and columns" screen should listen to `sheetsParsed` / `sheetsWaiting` of the progress payload.
- [ ] A row that is a result **and** an owned puzzle is linked to its twin on another sheet by its result key only
  (`data_import_row.source_key` holds one key; both are in `parsed.keys`): the same owned puzzle on a second sheet
  is not linked to it. Needs a second key column or a keys table when collections are added (stage 6).
- [ ] `source_row_id` is stored but not used yet: reading a newer version of a file must match rows by it first
  (README "Keys, exactly") - the versions stage.
- [ ] A puzzle name in a second "Name" column loses to the first one and is not offered as "solved with".
- [ ] A ready-made "one of a list" field takes only our own stored words (`new`, `wood` ...): "Brand new" of Puzzle
  Tracker's `Puzzle type`, or "Wooden" of a `Material` column, is counted as left out and the player gets an empty field
  (`WriteImportRowCustomValuesHandler`). Read the words seen in real files; then `Material` can be taken from Puzzle Tracker too.
- [ ] `unlisted_result` has no column for "without the box" (read from the row when it is paired): add one with the next
  migration there, before "Forget the spreadsheet's content" can clear `data_import_row.parsed`.

## Data import - reading the file (stage 3b, `docs/features/data-import/reading.md`)

- [ ] lily.srv: the `imports` consumer needs the Mercure publisher settings (`MERCURE_URL`, `MERCURE_PUBLIC_URL`,
  `MERCURE_JWT_SECRET`) and object storage like the web container, a writable temporary folder with room for a
  25 MB file plus the reader's shared strings, and a cron row for `myspeedpuzzling:read-waiting-imports` (every 5
  minutes).
- [ ] Merged cells are not stored (a second pass over every sheet); decide in stage 4 whether the mapping needs them.
- [ ] "Your file is ready" in the bell: a notification type of its own (entity field, the `GetNotifications` UNION
  branch, template, 6 locales) - with the e-mail, once an import can add something.

## Data import - Google Sheets link (stage 3c, `docs/features/data-import/google-sheets.md`)

- [ ] lily.srv: the `imports` consumer needs outbound HTTPS to `docs.google.com` and `*.googleusercontent.com`
  (production and sandbox); then one real sheet pasted on the sandbox - no real Google fetch ran through the handler
  before the merge.
- [ ] Watch for the warning "A redirect to … - not a host a Google sheet's export comes from": Google downloads from
  a host outside `GoogleSheetFile::DOWNLOAD_HOST_PATTERN` - widen the pattern knowingly.
- [ ] "The same Google sheet again" / "Look for new rows" (README "Bring the file"): with versions in stage 4. Until
  then the same link pasted again is a new import.
- [ ] "Published to the web" links (`/spreadsheets/d/e/2PACX-…/pub?output=xlsx`) are refused with a sentence of
  their own - take them if players paste them often.
- [ ] A Google sheet whose fetch failed and that is never tried again or discarded keeps its place of the three
  forever (like a file whose reading failed) - decide with the prune of abandoned imports.

## Data import: the progress statement while a sheet is read

- [ ] `GetDataImports::progress()` counts `data_import_row` rows with `parsed_version = sheet.mapping_version` for
  the sheets being read, on every poll (4 s) and every publish (≤ 1/s): a scan of the sheet's rows through
  `(sheet_id, row_number)` - up to 50,000 rows, a few ms each time, only while a parse runs. If it shows up, either
  an index `(sheet_id, parsed_version)` on `data_import_row` (generated; it is written with every parsed batch) or a
  counter on the sheet moved by `RecordParsedImportRows`. See `docs/features/data-import/columns-screen.md`
  "Performance".

## Data import - the row's editor after the first tester (2026-11-15, `docs/features/data-import/pairing-screens.md` "The way back", "No time")

- [ ] Check in a real browser (nothing of it was): the tick "No time" switching the time's input off, the editor's
  buttons switched off once sent (Save / "Save and fix the next one" / "Don't import" still arriving as `action`,
  and on again after the browser's Back), the Turbo
  Stream answers on "Rows we could not read" (confirmation in place, the 422 card, "Don't import them" with its
  confirm), and the anchors after a save (`#group-<key>`, `#row-<id>`).
- [ ] A row that is in two groups of "Rows we could not read" and is left out through one still counts in the other
  group's card until the page is loaded again (the stream replaces the answered group only).
- [ ] "Save and fix the next one" walks the rows in the file's order; the groups' order of the list (largest first)
  might suit better once players use it.
- [ ] The puzzles / people / "What will be added" screens return to the top of the list when the screen has no
  anchor for the row (only `add_list` has `#row-<id>`).

## Data import - reading an import again (`docs/features/data-import/layouts.md` "Read before we knew it")

- [ ] Read again **in place** (nothing was added as "owned"), a waiting row whose brand is seen only now does not find the
  puzzle another row put on the player's own (unlisted) list without it: the puzzle may stand there twice. A re-read as
  a new import does find it. Matching by name and pieces alone would merge puzzles of two brands.
- [ ] The same when the row that made the own-list puzzle is left out in the new import: a left-out row has no puzzle, so
  the other rows of it do not find it (`DataImportRowRepository::ownListPuzzleOfAnotherRow()`).
- [ ] A copy whose **parse** was given up (`parse_failed`) still answers `nothing_better` (`ImportReadBetterNow::neverSetUp()`
  knows only sheets without a mapping): discard it, then read again.

## Data import - a guessed sheet is checked first (docs/features/data-import/guided-flow.md "As built - a guessed sheet is checked first")

- [ ] Look at it in a real browser at 390 px: the notice and "Yes, this is right" on a sheet's page, the "Our guess"
  badges, the brand hint, the primary "Check how we read your file" on "Where you are" and on step 2's summary.
- [ ] No "one brand for the whole sheet" setting: a sheet without a brand column can only be told a column.
- [ ] Check in a browser: "Check and add" loading itself again when a re-read ends (a whole-page reload by
  `data_import_setup_controller.js`), and the "Saved…" flash going when the reading was over at the first look.

## Data import - rows that are on the profile already (docs/features/data-import/adding-screens.md "Already on your profile")

- [ ] Look at it in a real browser: "Check and add" and "What will be added" of a file that is on the profile
  already, and `…/add/already-on` opened by itself.
- [ ] Look at it in a real browser: "Check and add" loading itself again while puzzles are still matched after a
  save, also with `/.well-known/mercure` unavailable (it asks the progress endpoint every 4 s; watched 2 minutes
  while nothing is ready).
- [ ] The batch page after an "Add" of new rows and already-yours rows together still says the latter only inside
  a fold ("On your profile already: N") - say it in the headline's sentence too.
- [ ] Look at it in a real browser (2026-11-16, leftovers): Imports home with an import whose rows are all on the
  profile ("N rows are already on your profile - nothing to add", **Open**) and a mixed one (the number of "Check
  and add"); the overview after "Undo everything" ("Nothing of this file is on your profile now - the rows are
  ready to add again." under "I'm done with this import"); a header-less CSV of thousands of rows made of a few
  puzzles - held for the check with its name column guessed.
- [ ] Imports home's statement now judges the ready rows of every open import (what each would make): measure it
  with `EXPLAIN ANALYZE` on the largest production player before trusting it at size.
- [ ] Header-less sheets: a column of long comments that all differ and stands on (nearly) every row, beside names
  that repeat, is still taken for the name by the older by-values rule (≥ 50 % different values, ≥ 8 characters).
  The sheet is held for the check either way.
- [ ] A header-less sheet read as "not puzzles" (no text column at all, or nothing of a puzzle list beside its
  texts) is still left out without a question - holding it would need a check for a sheet whose rows are not
  imported (`ImportCheckFirst` holds parsed rows of imported sheets only).

## Data import - after the first real runs (2026-11-15, docs/features/data-import/STATUS.md)

- [ ] 13 of 21 "Probably" puzzles of Puzzle Tracker's export carried "Another brand" - look at them: a re-release, or
  the file writing a brand the catalogue spells differently (then `ImportBrandResolver` needs the alias; a player's
  own brand shorthand "MB" is not remembered yet).
- [ ] The import pages follow a pairing by polling every 4 s (no Mercure for pairing); the progress statement counts
  rows on every poll (docs/features/data-import/columns-screen.md "Performance").
- [ ] "Keep all not-found puzzles as unlisted" in one go; "one result or two?" exists only before the Add.
- [ ] "Add to the catalogue" of an unlisted puzzle (`docs/features/data-import/unlisted-puzzles.md`): the photo has
  no background upload / shrinking in the browser as on the add form; one puzzle at a time (no adding of several); other names of the box are not asked; Check the modal on a real phone (file picker,
  camera, the stream replacing the row).
- [ ] XP awards of an import sit on the `imports` transport, which has no retries - a failed award is in `failed`.
- [ ] An owned row always goes to the main collection; a "both" row (result + owned) carries one key.
- [ ] Cron rows on lily take effect when pushed: push them AFTER the release that brings the command (three Sentry
  issues on 2026-11-15 came from the other order), and a 5-minute cron can run on a new image before its migration.
- [ ] The moderators' import card (`/admin/time-verification`) was never looked at in a browser - do it with the
  first real import, on the sandbox as an admin.
- [ ] The 0.6 similar-name threshold is unchecked against 200 labelled rows; a searched puzzle is not searched
  again when the catalogue grows.
- [ ] Reader: the 60 s CPU / 300 s wall budget and the blank-run cap are in; `too_slow` wording says "try again".
  (The two older reader items above are done by #351.)

## Results import page - PR 4 (change sheet, no duplicates)

See `docs/features/event-results-import/results-import-page.md` "As built: PR 4".

- [ ] Browser walk of "Your sheet" / "Change sheet" and an import after a change (desktop + 390 px) - built with Docker off, CI only
- [ ] Jan: a durable record of who changed the sheet and when (a column, or a history line) - today an info log + the check's byline

## Participant linking (`docs/features/competitions-management/participant-linking.md`)

- [ ] After 28 February 2027: at online events too the place in a begun round goes along to the new name, and the pages say what is given back
      (`EventIsOnline` in `GetRoundsUnderAnotherName`), and the claim link gets its way out, "Stay …" (`isOnline` of `ParticipantClaimPage`)
- [ ] "Not on the list?" on "Change name" makes a row of their own: a begun round stays with the old name there, and nothing is said about it
- [ ] An organiser removes a person from the sheet while a time they sent waits for the judge (time proposals): neither the
      sheet nor the judge's page says that a time was waiting. "Restore" brings the person and the time back - say it at the
      removal.
- [x] lily.srv Alloy `stage.replace` (Loki): redact claim tokens like the compete ones - `/claim/<token>`,
      `/<locale>/claim/<token>` and the encoded `%2Fclaim%2F<token>` in the sign-in page's `?return=` (the app's own logs
      and Sentry are redacted by `OnlineTokenRedactor`, R4). Done 2026-11-18 (lily.srv `bb0e6bf`, journal) - verified in
      Loki: `/claim/[redacted]`, `/en/claim/[redacted]`, `?return=%2Fen%2Fclaim%2F[redacted]`.
- [x] Link suggestions (L5): `EXPLAIN ANALYZE` of `GetParticipantLinkSuggestions` on lily (read-only) for the biggest
      event list - target < 150 ms for 800 people (§8.4); it also runs inside the toolkit hub's summary statement. Check
      the plan uses `custom_player_name_key` for the "Name and country" tier. Done 2026-11-18 on production
      (read-only): WJPC 2024 (812 without a profile) 7.9 ms, WJPC 2026 (702) 16.7 ms, the hub's count 6-7 ms; tier 3
      = `custom_player_name_key` index scan per person (702 loops, all buffer hits).
- [x] Link suggestions on the phone list and in the person editor (L5 built them on the desktop People grid only). Follow-ups FU-L #470.
- [x] The sheet's setup checklist row "Help people link their profiles" (§7.5) - built as a "Get ready" tip on the edit page (`ParticipantLinksTip`, ≤ 14 days, someone not linked, → hub card `#participant-links`), follow-ups FU-L #470.

## Shared puzzles - explicit round (S3)
See `docs/features/competitions-management/shared-puzzles-and-divisions.md` "As built: S3".
- [ ] Browser walk before merge (no-Docker mode): Add to my profile from two rounds sharing a puzzle, the round page's "This is my time - link it", the result detail's "Choose the round" in the modal and on the full page, an unfinished entry from Add to my profile
- [ ] Pick rounds: no "link it" for a time no round holds (only one-puzzle rounds have it)

## SPWS table names + name plates (`docs/features/competitions-management/table-labels-and-plates.md`)
- [x] Creation wizard Extras: an optional "Table names (hall plan)" row - package D ("Name the tables like your hall
      plan", places per table per category)
- [ ] SPWS's answer on how the two places at a table are named - regenerate with that style (default "A1 L / A1 R")
- [x] Toolkit hub card line "Table names: A1 L … H21 R" linking the seating page - package D ("Round formats" card)
- [ ] Plates printed on real A4 and folded once (box sizes, the judge's pen on a standing tent)

## "Not sure" - moderators pass a review to the team (docs/features/moderation-escalation.md)
- [ ] Look at "Passed to the team" after a few weeks: do moderators use it, do they miss a notification when the team decides (no notifications by default - Jan's call pending)?
- [ ] Internal API work lists (change / merge requests): say when an item is with the team (`GetModerationEscalations::latestFor()`), so a script does not decide it unknowingly
- [ ] A moderator's direct edit can close an escalated change request as "Already done" - accepted for now, see the doc's "Known ways around the lock"

## Galleries and event photos (`docs/features/galleries.md`, "As built (G0)", "As built (G1)", "As built (E2)", "As built (E3)")
- [x] The card's fonts: CJK runs are drawn in Droid Sans Fallback from the base image (G1, `PhotoCollageCard::runs()`) -
      if the base image ever drops `fonts-droid-fallback`, Japanese letters draw boxes again (`GalleryCardControllerTest` then skips the runs check)
- [x] `ConvertCompetitionForeignKeyCoverageTest`: `event_photo.competition_id` / `event_hidden_result.competition_id` are
      REFUSED (`SeriesConversionBlocker::EventPhotos`, E2)
- [x] `DeleteCompetitionSeriesHandler` queues `DeleteEventPhotoFiles` for its editions' photos (E2)
- [x] `PruneEventPhotoFilesHandler`: console command `myspeedpuzzling:prune-event-photo-files` (E2)
- [x] The daily lily cron of `myspeedpuzzling:prune-event-photo-files` - on lily since 2026-12-08 (04:48 Europe/Prague,
      `apps/myspeedpuzzling/cron.d/myspeedpuzzling`; the line is in galleries.md "As built (E2)")
- [x] Event photos go public only once the event-photo lines are in the legal texts in force (galleries.md §7, §10.3):
      Jan approved the lines on 2026-12-08, in the 6 locales of `privacy_policy.content_v2` /
      `terms_of_service.general_v2` (#675); switched on in production the same day, and the flags were removed (#676)
- [ ] Gallery items and event hides of a result removed by `AutoRemoveCertainDuplicateHandler` (or brought back by its Undo
      or the graveyard restore) do not come back - only "Keep this one" moves them (accepted, §4.7)
- [ ] Purge by URL on removal for result and event photos (Q 8: cache expiry accepted for v1; `ImageCachePurgeList`) -
      E3's admin Remove photo and the uploader's delete deleted the object only ("As built (E3)")
- [ ] App share sheets: link and card together need a new binary (iOS `[url, file]`, Android `EXTRA_TEXT` + `EXTRA_STREAM`)
- [ ] "Add to gallery" when none of the chosen results can go in: say first what is the case, then what helps, e.g. "None of these can go into a
      gallery" and "Only your own finishes with a photo can." (`gallery/_add_to_gallery_body.html.twig`, 6 languages; today only the rule stands there)
- [ ] The bar's Share (top-bar) on the gallery and `photo_wall` pages waits for the next app binary (Q 2) - G1 has the in-page Share only
- [x] G3 (moderator hiding): `SharePhotoWallHandler` counts a hidden wall that is still `link` as "already works" and
      returns, so `photo_wall` would flash "Your photos are shared by link." while the link 404s - decide what sharing a
      hidden wall answers ("As built (G1)", review fixes) - G3: nothing changes, the flash and a banner on `photo_wall` say
      "Moderators hid the page with your photos. Only you can see it for now." ("As built (G3)")
- [x] "Report gallery" and the owner's readiness count on the gallery page come with G3 (G1: no report on a photo wall,
      a masked private owner's wall offers no "Report photo" either - "As built (G1)")
- [ ] The card's texts are not in `CardVersion`: a reworded `gallery.card.*` translation shows only on cards drawn after
      the facts change (or after the 48 h cache) - bump `CardVersion::DRAWING` with such a change
- [ ] App Links / Universal Links for `/g/{token}` (`NativeAppLinks::TOKEN_PARAMETERS` takes lower-case hex only)
- [ ] A finish of a round-only secret puzzle shows outside its event on the existing grids (`player_photos`, puzzle pages)
      and so in albums and the wall - a pre-existing gap of those grids
- [ ] Five foreign-key indexes of `Version20261207180810` are redundant (their column leads another index of the same table,
      `.claude/rules/database.md`): `gallery (owner_id)`, `event_photo (competition_id)`, `gallery_item (gallery_id)`,
      `gallery_viewer (gallery_id)`, `event_hidden_result (competition_id)` - drop them (and mirror in `tests/bootstrap.php`)
      once the tables grow; harmless while they are small
- [ ] "Add photos from the event" for organisers - there is no after-the-event checklist to put it in
      (`GetReadyChecklist` ends with the event); E2 points the ⋯ menu's "Photos" at the Official tab, where the upload is
      (galleries.md "As built (E1)", "As built (E2)")
- [x] The event Photos card draws Japanese in its own language (E2: `GetEventPhotosCard::locale()` keeps `ja`)
- [ ] Official photos: arranging moves photos within one page of the tab (30) - a photo cannot be dragged to another page
      (galleries.md "As built (E2)"); a "Move to the start" action if organisers with hundreds of photos ask
- [x] Official photos have no "Report photo" in the viewer until E3 adds `ReportedContentType::EventPhoto` - E3: "Report
      photo" in the viewer for every signed-in viewer off the team ("As built (E3)")
- [x] A held photo that was released is held again when the hold comes back after a reveal (a secret or unboxed round
      added later, a reveal set back to manual) - `held_for_reveal` is never cleared. **Jan accepted it on 2026-12-08**:
      no fix; revisited only if an organiser hits it (then: record the release - `released_at` - or the rounds that held
      it at upload). Official and Community uploads alike (galleries.md §3.3, "As built (E2)", "As built (E3)")
- [x] G3: chosen people and the profile for albums - widen `GalleryVisibility::offeredForAlbums()` (the handlers refuse
      the rest until then), the "Show these photos to others?" prompt after adding private finishes to a shared album
      and the readiness count on the owner's bar ("As built (G2)") - built in G3 ("As built (G3)")
- [x] The privacy policy and terms lines for galleries (photo link, the four visibilities, chosen people, the profile,
      reports and the moderators' hide) - Jan approved them on 2026-12-08, in the V2 texts (6 locales, PR "Legal
      texts: galleries and event photos", galleries.md §7)
- [x] `docs/features/mobile-apps/store/privacy-answers.md`: row P3 gains galleries ("Report gallery", "Report photo",
      "Block this player" from a gallery) and the Notes for Review of the first submission since galleries shipped
      (2026-12-08) name the 3-gallery cap and the gallery report / block / hide - done 2026-12-08 (privacy-answers.md
      "Galleries and event photos": no console change; the App Review notes name the reports, blocks and hides)
- [ ] "Show these photos to others?" (`ShowResultsPhotosToOthers`) holds the gallery's lock, not each result's
      `result-photos-<id>`: answering it while saving that result's edit form elsewhere could race on `result_media`
      ("As built (G3)")
- [x] The blocklist page's unblock form of a masked private player carried their id, and the row their code - E3's
      review: "Unblock" goes by the block's own id and a masked row shows "Hidden Puzzler" only (galleries.md "As
      built (E3)")
- [x] `NativeTitlesTest` opens `gallery_sharing` (an album of the signed-in member, review 2026-12-08)
- [x] The private allow list page (`private_profile_viewers`, `GetPrivateProfileViewers`) masks a private player added
      by their code, like `GetGalleryViewers` / `GetCollectionViewers` (`PrivateProfileCanaryTest`, 2026-12-08)
- [x] `docs/features/mobile-apps/store/privacy-answers.md` P3 gains Community uploads to events (uploaded by players,
      shown to everybody, report / block / hide on every photo) - done 2026-12-08 (P3 and "Galleries and event photos")
- [x] The E3 privacy-policy sentence about a deleted photo kept while its report is reviewed - approved with the
      event-photo lines and in force since #675 (section 23, 6 locales)
- [ ] A Community upload's ⋯ menu offers Report / Block to the team too only for uploaders not in a block relation with
      the team member (manage mode lists those masked, with Hide only) - fine for v1 ("As built (E3)")
- [ ] The Community tab's paging is per photo over finishes and uploads together (30): a finish whose photos cross a page
      boundary has a tile on both pages, as in E1 ("As built (E1)")
- [ ] `photos_select` / `gallery_pick` keep a selection per page (60 finishes): picks on another page are not carried
      over - a selection across pages needs the ids kept client-side ("As built (G2)")
- [ ] Android: long-press to start the selection on `photos_select` (G2 shows the checks at once, on every platform)
- [ ] iOS: New / Edit gallery with Cancel / Create in the sheet header and the visibility as a checkmark list (§6.7) - G2
      has × in the header, Cancel / Create in the footer and radio rows ("As built (G2)")
- [ ] The viewer's "Add to gallery" on other people's grids (a puzzle's photos) is offered for results the viewer tracked
      only - a pair/team result a member did not track has it on the own grid, the result and `photos_select`
      (`SharedResultPhoto` carries no team; "As built (G2)")

## Apps' guest Home (docs/features/mobile-apps/guest-home.md)

- [ ] The cover wall's licensed-art filter is best effort (`GetShowcaseCovers::LICENSED_NAME_PATTERNS`, names and file
  names): a moderator's "licensed art" flag on the puzzle would be the real fix, before the web homepage hero shows the wall
- [ ] "Today in the community" refreshes on a Home tap only, not when the app comes back to the foreground (the page is
  never kept, so no `REVISIT_ROUTES` refresh) - accepted 2026-12-07

## API v1 competition management (docs/features/api/README.md "Competition management")
- [x] PATs carry no scopes on purpose (Jan, 2026-12-12): a personal token may do what its player can do on the website and nothing more - `ManagedCompetitionAccess` uses the organiser pages' `canEditCompetition()` (admin rights are never carried by a token)
- [ ] A rate limit for the management actions (none today, like every v1 write) - only if a client misbehaves
- [ ] The client confirms the puzzle ids, not the reveal scope (how far each comes out) nor the stopwatch state the website's hash covers - add a `reveal_confirmation` echo of `stopwatchStartHash()` if an organiser needs the exact website semantics
- [ ] Existing OAuth2 clients need `competitions:write` granted (admin) before they can ask for it

## Event and league wizards (`docs/features/competitions-management/creation-wizard.md`, 2026-12-17)
- [ ] After 28 February 2027: the league wizard's first step shows an empty form on the way back and saving it makes a second league,
  as the event wizard did (read in `LeagueWizardBasicsController`, not tried). An id in the address of the chooser's card fits it too.
- [ ] The organiser guide's picture of "What do you want to add?" (`organizer-guide/img/wizard-start.jpg`) shows the page before 2026-12-30 (circles, Continue): take a new one, with its three numbers.
- [ ] "An event you took part in" takes a day in the future without a word - ask back as Basics does for a past day.
- [ ] Country in the events' "Where" card: a line of its own, as in the league wizard (three lines at 1280 now).
- [ ] "All set" of a league kept as a draft says "Publish it when it is ready" without a button for it; the events' page has "Review and publish".
- [ ] Review on a phone: "Edit" falls under the name and leaves an empty line in the card's head.
- [ ] "7 rounds created." / "4 dates added" above the breadcrumb push the page down - put them under the title.
- [ ] "All set" on a phone: the long name stands in the breadcrumb and again in the card - drop it from the breadcrumb as on the steps.
- [ ] "Save and back to review" wraps on a phone - "Save to review" would fit.
- [ ] One word for one thing: "Continue" / "Save & continue", "Keep as draft" / "Keep it as a draft", "Check and publish" / "Review and publish".
- [ ] `event_wizard/_puzzle_search.html.twig` line 8 and `own` in `_puzzle_picker.html.twig`: nobody asks for the old name any more, so `own` can go.
- [ ] The names of a puzzle for moderators (`puzzle/_names_editor.html.twig`, lines 55-109) keep the old names above the fields: move them with the moderators' pages.
- [ ] British spelling: "Organization" on the events' Basics, "Organisation" in the league wizard.
- [ ] German: "Awards night" is English in the league's review; "* Required" is English on the whole site.
- [ ] Structure and Challenges: "Top N of each round go on" and "Challenges back to back" wrap, the labels of one row are of unequal height.
- [ ] Past event, "Link my results" with no results: "Link the ticked results" has nothing to link - "Continue" would be honest.
- [ ] "Find the puzzle": a typed name that was not picked is dropped without a word on "Save & continue" and "Finish later" - say "Choose it from the list or add it as new".
- [ ] "All set" after several rounds: "Add puzzle" opens the first round only - open the list of rounds.
- [ ] Past event on a phone: with five events like it the screen ends at "Continue", which only shows the list again; "None of these - add it" is just below the edge.
- [ ] "Finish later" lands on the draft's public page with "Kindly ask the event organizer…", read by the organizer.
- [ ] The red error text and border stay after the field is filled (league step 2), and the error sign cuts "Monday" to "Monda".
- [ ] A brand chosen without a puzzle says "This field is required!" - say "Choose the puzzle".
- [ ] A pairs league still says "team" in places ("team's time", "fastest team").
- [ ] Step list at 1280: "Extras later" although the step was passed with nothing switched on.
- [ ] One time zone has two names: "Central European Time" on the dates step, "Czechia Time" on the series' Review.
- [ ] League puzzles: a puzzle every night already offers cannot be made secret any more (another night shows it) - the step says to add it as secret on its night instead; a "secret" tick in the step itself would be shorter.

## League organiser pages - after the final design reviews (`docs/features/organizer-pages.md`, PR #984, 2026-12-17)

- [ ] Adding the first division takes every night out of the weeks (a message and the overview show the way back): keep
  them in their weeks and ask for each night's division instead
- [ ] Two nights of one week with the same teams: the ticket import enters a team into every night of its division when
  neither a weekday in the ticket's title nor a place tells them apart, so the puzzle plan has one cell for two nights (it names them) - ask at the import which night a
  ticket is for
- [ ] "Add several nights": "Untick all", the button at the top too, and a mark on a night that is in another league
- [ ] A night named "Make-up night" comes with "make-up" ticked
- [ ] "Weeks that count" takes 1-60 in a league of 10 weeks: say "The league has 10 weeks"
- [ ] The breadcrumb says "Your leagues" here and "Manage events" elsewhere - one way back
- [ ] Teams: choose the division of several teams at once
- [ ] "Who sees the plan" (after PR #991):
  - [ ] The public page says "Your puzzle(s)": a small line under that heading "Only your team sees this."
  - [ ] The list says "picked their own name" although some were linked earlier and nobody knows by whom: "4 players to
    check", with the reason in each row as now
  - [ ] "Confirm all 3" stands under four rows: "Confirm the 3 you can see"
  - [ ] On a phone the people to check are far down and folded: while somebody waits, a card at the top of the plan says
    "1 thing to check"
  - [ ] "1 player confirmed." names the player and says it can be undone on the participants sheet; the league's name in
    every row only when the event has several leagues

## Results that read right (organiser asks 2026-12-17, package A)
Doc: `docs/features/competitions-management/results-desk.md` "Didn't finish", `round-results.md` "Divisions".
- [ ] The participants sheet's result cell still takes pieces *placed* (`480p`, `480/500`) - the Missing reading of the
  desk and the live entry could come there too.
- [ ] The desk's "counts as … in the league" is said only where the pieces missing are known exactly - a pick entry
  without its full choice and a "solve all" round of several puzzles say nothing yet.

## Add puzzle (moderators)

docs/features/puzzle-approvals.md "Adding a puzzle directly"

- [ ] A hidden puzzle's "Hidden until" cannot be changed later (only by SQL) - add it to "Edit puzzle" when somebody needs it.
- [ ] Walk the page in the iOS and Android apps (camera, photo, date field).

## Long lists (`docs/features/collections/bulk-actions.md`, `docs/design-system/action-lists.md` "In a long list", 2026-12-29)
- [ ] Then somebody else's collection
- [ ] A reload in the browser after "Show all" of a list opened in steps can end below the list, at the page's foot: the browser scrolls
  before the rows are open again. Any length, older than the big lists; not in the apps
- [ ] A gallery saved, "My fields" values saved and a Partner Finder listing saved still load the page again from its top (a plain
  `<turbo-stream action="refresh">`): `_refresh_in_place_stream.html.twig`, as after every other save in a window
- [ ] A big collection with VoiceOver on a real iPhone (a simulator has none): "Show all", then row by row past the rows that were in
      the page, down and up. What a screen reader finds was checked: every row in its order, none left out
- [ ] "Print the list" of a collection: "Lent to …" at the end of a puzzle's grey line (tells why a box is not on the shelf; the page does
      not ask for loans today, so it costs new statements), and the chosen filters in words under the name (only the browser knows them)
- [ ] Shelf labels page (`collections/labels.html.twig`): its "Print" is still square and red. Our round coral button as on "Print the
      list", together with the square size switch and page numbers beside it
- [ ] With it: right after a note was added in "Your copy" the row's "Remove from …" does not ask first, only after a reload
      (nothing is lost, the server refuses)
- [ ] iPhone app, "Move to…" with three ticked puzzles: at the tap into the field the page behind scrolls by about 100 points and the
      window bounces once. Probably iOS itself; scrolling the page back while the keyboard is up was tried and dropped
      (`docs/features/mobile-apps/keyboard.md`). Try on the simulator.
- [ ] One puzzle's times (`docs/features/puzzle-leaderboard-chart.md` "Update 2026-12-30"): at most about 150 rows in the page at a time, as in the
      big collections. Not now, on purpose: this list has no search of its own, so the browser's own search would stop finding rows the
      reader has opened, and the page grows only by what they tap for. Worth it once the list has a search, or if long lists still
      feel heavy on phones with rows in steps
- [ ] The same list: after "Show all" with a gap still open the focus goes to the sixth new row, not the first (`show_more_controller.js`
      counts rows, the gap fills above the viewer's own). As before the steps
- [ ] The same list draws the ring of a waiting gap button in `_times.scss`, because an element put in styles the whole page anew in Chrome.
      The site's `:has()` rules no longer do that (`docs/design-system/long-lists.md` "What a change costs"), so `showRing()`
      (`button_ring.js`) can take over again

## Lists behind ⋯ (DESIGN.md "The List Rule", `assets/action_list.js`, 2026-12-24)

- [ ] Walk on real devices: Android's Back closes the open list first; on an iPhone nothing under the open list moves or bounces.
- [ ] The apps' own menu and sheet (1.5.0) on real phones: VoiceOver and TalkBack say "members only" and come back to ⋯; Android's Back closes the sheet.
- [ ] March 2027: the organiser pages' two lists of `ActionListsInTheAppsTest` can become the phone's own.
- [ ] Android Chrome: Community, the country button, "Another country…": the list stands on the keyboard and shows the countries it finds.

## Forms that are a window and a page (`tests/WindowStreamGuardTest.php`, 2026-12-24)

- [ ] "Add to collection" from the page after a saved result, opened in a new tab: the page still gets the stream (context `recap`) and stays on its form.
- [ ] Read the answers of OrganizationCollectionReturn, SendBorrowRequests, SetFieldOnSelectedPuzzles, AddSelectedPuzzlesToEvent, AbstractEventResultClaim, Feedback, LinkScannedBarcode and SendListingRequests: a stream only for the window, the page redirects.

## Questions still in the browser's box (DESIGN.md "The Question Rule", 2026-12-24)

After 28 February 2027 (a live online event uses these pages until then), with `ask()` of `assets/question.js`:

- [ ] Round stopwatch: "show the puzzle at the start" (`round_stopwatch_reveal_controller.js`).
- [ ] Display editor: leave without saving (`display_editor_controller.js`).
- [ ] Live results entry (`live_results_controller.js`, three places).
- [ ] Control room: the test start, the puzzle at the start (`online_control_controller.js`). Results desk: take an entry out, leave (`results_desk_controller.js`).
- [ ] The host's stage: remove a slide (`online_stage_controller.js`). The studio: remove somebody (`online_studio_controller.js`).
- [ ] "Replace a saved result?" (`replace_results_dialog.js`) in the order of the other windows: "Enter into … instead", "Replace", "Go back" last, on a phone as plain text. Not before: the hosts know where the buttons are.
- [ ] Solid red buttons (`btn-danger`) in the control room (end the round), the host's video console, the live results entry, "Leave" in the question before one leaves an online page (`assets/online/leave_question.js`) and "Sign in" on the results desk: white with red words where something is lost (`.btn-delete`), else the main button.
- [ ] The admin pages (approvals, merge and change requests, reports, imports) still have solid red buttons, too; no hurry.
- [ ] Participants sheet: the row "All / Not in any round / Not linked" is a dark chip; it becomes the pale coral pill of the players' pages (`.filter-pill` with `aria-pressed`).
- [ ] Participants sheet: when phones get the ticks too, Stop in "3 of 12 done" (`runInDialog()`) becomes a white button with its frame there; now it stands in the place of Cancel, as plain words.
- [ ] Leaving an organiser page with unsaved changes (`organizer_leave_guard.js`, `sheet_save_queue.js`, `round_seating_controller.js`): all together, `turbo:before-visit` needs its answer at once, so the visit is stopped first and goes on after "yes", as `event_photos_upload_controller.js` does. The apps' own Back
  (`askBeforeAppsBack()`) can wait for the window already: it leaves with `detail.leave()`.
- [ ] After 28 February 2027: the apps' own Back (the arrow, the iPhone's swipe) leaves these at once, though a link asks: the results desk, the participants
  sheet, the editor of a display, the order of a round's seating and an event's photos on their way. Each `held` as in `organizer_leave_guard.js`.
- [ ] A code at the check-in desk that could not be claimed (`claim_qr_controller.js`): an `alert()`, it becomes `say()` of `assets/floating_message.js`.

What goes is taken off the list in `BrowserBoxGuardTest`.

## The list behind ⋯ on the organiser pages (`docs/features/organizer-pages.md`, DESIGN.md "The List Rule", 2026-12-24)

- [ ] After 28 February 2027 (a live online event uses these pages until then): on a phone from the bottom, for all organiser lists together (`organizer/_menu.html.twig`, the results desk's rows, `mng-pop`), with arrow keys inside the list (today only Tab and Escape) and what removes always last, in red ("Clear all marks" under "Qualified" is grey and third, "Clear all" of the seating is red and last).
- [ ] After 28 February 2027: the ⋯ of a row on the results desk (`results_desk_controller.js`) with `moreIcon()` of `assets/more_icon.js`, then off the list in `MoreIconGuardTest`.
- [ ] March 2027: the online rounds' settings get the shared end of a form, too: take `old_end` out of `organizer/_edit_row.html.twig` and out of the embeds in `online_rounds/` and `online_advance/`.
- [ ] After 28 February 2027: the one keyboard ring (DESIGN.md "The Focus Rule") also on the pages of a live online round, the displays, the Results desk and the participants sheet: `$focus-kept-pages` in `components/_buttons.scss` goes, with the rules for `$focus-kept`, `$mng-as-before` in `_organizer.scss` and the class `desk-as-before`.
- [ ] After 28 February 2027: `ink` for the headings and names of fields on the pages of online events too, and the one grey while they load: the two blocks `.links-as-before` in `app.scss` and `$shape-bar-as-before` go, and the typed colour in `_live-event-pill.scss`.
- [ ] When the menu is decided: the apps' menu (`_native-app.scss`: tiles, words, language row) takes `$gray-200` and `$gray-900` along, and the site's top bar with it.
- [ ] After 28 February 2027: the thin line of a flag also there: the grey shadow for `$focus-kept` in `.shadow-custom` (`app.scss`) goes, and what the rule for every flag above it leaves out; then the class goes from all flags (`FlagLineGuardTest` counts them).
- [ ] After 28 February 2027: the coral lift of the outline buttons on the pages of a live round (`$soft-lift` in `components/_buttons.scss`) goes.

## Lines from the site in a conversation (`templates/messaging/_system_message_bubble.html.twig`, 2026-12-25)

- [ ] "Rate transaction" is missing on a "sold" line that arrives live, until the page is loaded again: `MercureNotifier::notifySystemMessage()` does not know the sale (`rating_info`). The same for older messages loaded on scrolling (`ConversationOlderMessagesController`).

## What a tap opens (`docs/features/puzzle-card.md` "One tap, one meaning", 2026-12-30)
- [ ] A guard for people like `PuzzleLinksOpenTheCardTest` for puzzles: a link to a profile says `player_card()` or stands in a list with its reason. The site search, the ways back and a card's own links lead to the profile on purpose.
- [ ] March 2027: a competitor's page (behind the QR code) opens the puzzle's page, not its card (`competitor_page/_puzzle.html.twig`).
  Online rounds use it, and its script changes the puzzle during a round. Then it leaves the list in `PuzzleLinksOpenTheCardTest`.
- [ ] "Your official times": a time that is on the profile leads to the puzzle's page. `OwnOfficialTime` needs the result's id first, then
  the row takes the split of Results.

## Words not sent yet (`assets/kept_words.js`, `docs/features/feedback-screenshots.md` "Words not sent yet", 2026-12-28)
- [x] Keep the words here as well, in one change, each per thing it is about (`kept-words` on the field):
  - [x] a new feature request (title and description)
  - [x] Report, per reported thing. Strict: gone after sending and after signing out, never shown to another player or for another thing
  - [x] the artist page: a claim and a request
  - [x] the note to a seller, per seller (`listing_requests/ask_sheet_modal.html.twig`)
  - [x] the text of a transaction's rating, without the stars
  - [x] "The time is correct": the message, per result
- [x] Forms over a saved text ask before leaving instead (`_leave_question.html.twig`, [windows.md](design-system/windows.md#leaving-with-something-not-saved)): a listing and the list's settings, a result and a hidden result, the artist page, since 2027-01-01 a question, answer or tip about a puzzle, "Suggest a change" of a puzzle, a feature request, the sheet of one result in My data, the own fields' values of a result, an own field, a partner finder listing, a collection, a gallery, "Your copy" of a puzzle, a comment edited in its place
- As they are, on purpose: the short notes (asking to borrow, the partner finder; a refusal leaves them in the open window), a collection, a gallery, lending, the moderators' notes. The add form has its own way, organiser pages and the profile ask already. The online events' own pages: not before 28 February 2027

## Ask only when something is lost (`docs/features/undo.md`, 2026-12-26)

- [x] The words of the questions that stay: an offer, a time, a loan with a note.
- [x] The address `remove_puzzle_from_collection` (`RemovePuzzleFromCollectionController` in `src/Controller/`) has no link on the site any more: remove it (the handler stays, the ⋯ list uses it).
- [x] The Undo of an *added* wish removes the wish of that puzzle, not the one it was made for: the same after it was taken out and wished for again.

## Revenue, net (`docs/features/revenue.md` "The rules", 2026-12-29)

- [ ] Are we in Apple's Small Business Program? The page counts with 15 %. If not, correct `StoreShare::PERCENT`, then run `myspeedpuzzling:revenue:sync --full`.
- [ ] Exact amounts for Google Play (`orders.batchget`: tax and our share per payment) in place of the estimate; it also settles whether the price holds the tax.
- [ ] Exact amounts for the App Store: needs a key for the sales reports.
- [ ] Look at the first real second payment of a store subscription and the first Google plan change: both rules have made-up cases only.

## My months (`docs/features/my-months.md`, a trial, 2026-12-27)

- [x] Include the block on the own profile (`activity_calendar/_my_months.html.twig` with `GetPlayerMonths::latest()`), for its owner only. The Calendar's list does not wait for it.
- [ ] Four weeks after the block is live: how often is it opened? Few: only the row "Calendar" stays, how to take the block out stands in its doc.

## `:has()` rules every page pays for (`HasRulesGuardTest`, 2026-12-29)

- [ ] The 32 rules (41 when they were measured) that look for "anything" inside `:has()` (`:has(> *)`, `:has(:checked)`; the list: `node assets/build/has-rules.js`) cost up to 28 ms of a page with 150 puzzles on a Mac: name what is looked for when such a place is touched anyway.

## Warnings of the assets' build (2026-12-29)

- [ ] `encore production` prints two warnings of postcss-calc ("Parse error … unexpected RPAREN", `online_rounds` and `online_program`): it cannot read a `calc()` in the fallback of a `var()` (`--online-stage-bar-room` in `online_rounds.scss`). Harmless, the rule comes out whole. Write it without the inner `calc()` when these styles may change (after 28 February 2027).

## Ideas of Jan's for later (2026-12-30)

Nothing here is promised or drawn yet. Each one starts with a proposal in the design lab.

- [ ] People you follow, split in two: following and friends (2026-12-25)
- [ ] More pictures of a puzzle on its page: moderators can add them, no page shows them yet ([puzzle-pictures.md](features/puzzle-pictures.md))
- [ ] A place for people who want to write about puzzling: their own articles on the site (2026-12-29)
- [ ] Apps: "Add" comes up from the bottom, over the page ([mobile-apps](features/mobile-apps/CHANGELOG.md) "Planned versions")
- [ ] Tablets held upright: puzzles in two columns from about 720 px, then the header, profile, puzzle page and events, each drawn first
- [ ] One page in the repository or the lab that shows every shared component (optional)
