# The store's rating window

Ratings decide much of the place in the store's search (Jan 2026-12-14: being found by "Puzzle Tracker"). After a saved
result the apps may ask the store for its own rating window. No text of ours, no question before it, no button.

| Who decides | What |
|---|---|
| Server (`AddedTimeRecapController`) | the recap of a result saved just now, its owner is looking, the shell advertises `review-prompt`, the player has at least 5 results (`CountPlayerSolves`, the website's results count too) |
| Phone (`assets/review_prompt.js`) | the first result saved in this app is only remembered; asks from 3 days later, once in 120 days, not within a day of the notifications question |
| Page (`native_review_prompt_controller.js`) | 6 s after the recap opened, the page is visible and nothing is open over it - else the next saved result asks |
| Shell (`ReviewPromptComponent`) | the page is still in front; then `AppStore.requestReview(in:)` / Play `ReviewManager` |
| The store | whether anything shows: iOS at most three times a year and never in TestFlight, Play by its own quota. It never tells |

**Never** depend on how the result went (a record, a good prediction): asking only the happy ones is "filtered" feedback
(App Store 5.6.1 / 3.2.2, Google Play's review policy). Never offer anything for a rating.

Contract: bridge component `review-prompt`, event `ask`, no data, no reply ([native-chrome.md](native-chrome.md)). iOS from
1.0.1; Android from the first build after 2026-12-14. Older shells get no markup. Tests: `ReviewPromptTest`,
`ReviewPromptScriptTest`, `NativeContractTest`.

Trying it: an Xcode debug build always shows the iOS window. To skip the waiting, set `msp-review-first-save-at` in
localStorage to a moment four days ago and remove `msp-review-asked-at`.
