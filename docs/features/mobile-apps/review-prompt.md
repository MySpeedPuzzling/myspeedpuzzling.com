# The store's rating window

Ratings decide much of the place in the store's search (Jan 2026-12-14: being found by "Puzzle Tracker"). After a saved
result the apps may ask the store for its own rating window. No text of ours, no question before it, no button.

| Who decides | What |
|---|---|
| Server (`AddedTimeRecapController`) | the recap of a result saved just now, its owner is looking, the shell advertises `review-prompt`, the player's first day in this app (iPhone or Android, `player_app`) was at least 14 days ago (`HasUsedAppSince`), the player has at least 5 results (`CountPlayerSolves`, the website's results count too), their e-mail address is verified (`HasVerifiedEmail`), and the page asks nothing itself ("saved twice?", "Add the next puzzle") |
| Phone (`assets/review_prompt.js`) | the first saved result the server lets through is only remembered; asks with a result saved at least 3 days later, once in 120 days, not within a day of the notifications question |
| Page (`native_review_prompt_controller.js`) | 6 s after the recap opened, the page is visible and nothing is open over it - else the next saved result asks |
| Shell (`ReviewPromptComponent`) | the page is still in front; then `AppStore.requestReview(in:)` / Play `ReviewManager` |
| The store | whether anything shows: iOS at most three times a year and never in TestFlight, Play by its own quota. It never tells |

**Not new users**: they get used to the app first - two weeks (Jan 2026-12-29: a week or more; four weeks before that, since
2026-12-15). The phone's 3 days come on top, so nobody is asked before about their 17th day. `player_app` starts
on 2026-12-13. An app never seen before is a no - its row is written after the answer.

**Never** depend on how the result went (a record, a good prediction): asking only the happy ones is "filtered" feedback
(App Store 5.6.1 / 3.2.2, Google Play's review policy). Never offer anything for a rating.

**Only a verified e-mail address** (Jan 2026-12-29): no window for throwaway accounts and bots. It only decides whom we ask -
anybody can still rate in the store.

**Nobody can know who rated**: neither store tells the app, nor whether the window was shown. So we ask again after 120 days, and
the stores keep it from bothering people: Apple asks somebody who has rated only again after a year, and only in a new version.

Contract: bridge component `review-prompt`, event `ask`, no data, no reply ([native-chrome.md](native-chrome.md)). iOS from
1.1.0 (TestFlight builds named 1.0.1 too); Android from the first build after 2026-12-14. Older shells get no markup. Tests: `ReviewPromptTest`,
`ReviewPromptScriptTest`, `NativeContractTest`.

Trying it: an Xcode debug build always shows the iOS window. To skip the waiting, on the local database set the player's
`player_app.first_seen_at` to three weeks ago, and in the app set `msp-review-first-save-at` in
localStorage to a moment four days ago and remove `msp-review-asked-at`.
