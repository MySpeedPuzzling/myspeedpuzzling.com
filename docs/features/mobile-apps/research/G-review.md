# G. Adversarial review of research A-F and of what is built (2026-12-02)

Written by the chief reviewer for the v1 plan. It challenges A, B, C, D, E, F and V, checks them against the code on
branch `mobile-apps` (HEAD `ba338e285` plus the other agents' uncommitted work of 2026-12-02), and names what they
missed. The binding outcome is [../V1-PLAN.md](../V1-PLAN.md). This file is the reasoning.

**Jan's decisions of 2026-12-02 that override the research** (recorded here, not argued with):
both apps sell membership through store billing in their **first public release** (F proposed Android without billing);
billing is built **in-house** (F's option B); in-app prices are **the same as on the web** (F proposed about +1 a month);
the **web free trial exists in the apps too**; Jan does not handle VAT on web sales today and would keep the price if
that changes.

**How each verdict was checked** - reading a report is not agreeing with it:

| Tag | Meaning |
|---|---|
| **[R]** | I re-fetched the primary source today (2026-12-02) |
| **[C]** | I checked it in the code or git history today |
| **[V]** | verified by report V on 2026-12-01, not re-fetched by me |
| **[E] [F] …** | stated by that report, **not re-checked** |
| **[J]** | my judgement; no source states it |
| **[U]** | unverified: needs a device, a console, the bot-blocker repo, an accountant or a lawyer |

`H-billing-verification.md` (an independent check of F's billing facts, and the billing build spec) existed only as a
skeleton when this was finished: Jan's decisions and the data model (§0, §10) were written, the verification table,
the sequence and the trial section were still empty. Every billing fact below that carries only **[F]** is waiting for
it; "→ H" marks the ones that matter. Where H's data model differs from F's (`membership.store_subscription_id`
instead of `membership.store`, an account token derived from the player id), H wins.

## 1. The ten findings that change the plan

1. **Billing is now the critical path, not Play's 14 days.** With both stores selling in v1, about 23 agent days of
   billing work (F's 20-22 plus the trial) sit before both submissions. The 14-day clock still has to start at once,
   because it runs for free in the background. **[J]**
2. **The first Android bundle can only carry the billing library, not the billing UI**, and that is the right call:
   Play enables products only after a build with the library is "publish[ed] to any track, including the internal test
   track" **[R]**; the server side does not exist yet; and waiting for it would hold the clock for three weeks. The
   paywall arrives as an update inside the running closed test. The testing-requirements page is **silent** on whether
   new builds affect the 14 days; it only encourages updating during the test **[R]**. Whether production access is tied
   to the tested build is **[U]** (nothing on the page says so).
3. **Everything written for "the apps sell nothing" is now wrong**, and other agents are building to it right now:
   the review notes (`ios/fastlane/metadata/review_information/notes.txt`), `store/privacy-answers.md` (Purchases = No,
   digital purchases = No, "No third-party SDKs"), `store/storyboard.md` ("nothing about buying", "made-up people
   only" - the second also contradicts Jan's production hero accounts), `store/launch-plan.md` (rejection reasoning,
   "nothing about membership"), D's §8 table, the README checklist line "No purchase UI", `releasing.md`. **[C]**
4. **The production bot-blocker is an unverified blocker in four places**, not one. A named the WebView traffic. Also
   exposed: the stores' server-to-server calls (`/webhooks/*` for App Store notifications and Pub/Sub push), Apple's
   CDN and Google fetching `/.well-known/*` (no such file exists yet **[C]**), the reviewers and Play's pre-launch
   crawler coming from Apple/Google address ranges, and the shells' own non-WebView requests. The launch plan already
   saw 403 to plain `curl` on public pages. A challenge inside the app is a 403 that Hotwire turns into its error
   screen **[A]**. All of it **[U]** - the sidecar lives in another repo.
5. **Hotwire iOS #276 is dormant only because the site disables Turbo's snapshot cache** (`base.html.twig` sets
   `turbo-cache-control: no-cache` **[C]**; the bug needs "a cached snapshot" **[R]**). E's S7 ("enable the snapshot
   cache in the apps if Back is slow") would switch the bug on. S7 is forbidden while iOS is pinned to 1.3.1. **[J]**
6. **Hotwire iOS #274 is not harmless here.** It repeats any GET that redirects fast, and the report names "marks a
   notification read, records a click, consumes a one-time token" **[R]**. In our app that is: flash messages (the
   first load of the chain consumes them, the second renders without - a "Saved" that never shows), `GET /logout`,
   the tab start URLs, and the e-mailed sign-in link once universal links route it into the app (single use: the
   repeat would show "link already used" to a player who is in fact signed in). All **[U]** until walked on a device.
7. **Sandbox purchases on production need a scope, not a blanket "accept".** A sandbox-signed transaction for our
   bundle id can only come from a build signed by our team: Jan's development builds, TestFlight builds, App Review
   **[F: P7, P8]**. So "accept" means every TestFlight tester can hold a free membership on production for as long as
   they bother. That is fine for an invited group and a leak for a public TestFlight link. **[J]**
8. **Account deletion has three open ends, not one.** (a) Apple cannot be told to stop billing, so the flow must warn
   and link to the subscription settings **[R]**; F has this. (b) F's rule "a subscription is never moved to another
   MSP account" strands a player who deletes the account, keeps paying Apple, and signs up again: an orphaned ledger
   row (player deleted) should be claimable by "Restore purchases", with ownership proved by the device's verified
   transaction. H's derived account token (H §10.1) differs for the new account, so H §17 has to say how. **[J]** (c) Sign in with Apple token revocation was
   parked because social sign-in was hidden in the apps; D8 is now built and shows the Apple button, so it is live
   again. Apple's wording is "should", not "must" **[R]**.
9. **F's fee table overstates what a web sale nets, so it understates the cost of price parity.** Its web column
   subtracts VAT; Jan remits none on web sales today. With F's own inputs, a €5.99 in-app sale in Germany nets about
   €4.28 against about €5.60 on the web: **roughly 24% less, not 7-12%**. Czechia: about 105 Kč against about 140 Kč.
   USA: about 7% less, as F says. Jan has decided parity; this is the price of it. **[J, arithmetic on F's figures]**
10. **The research is stale against the code in small ways that mislead estimates**: `PlatformDetector::hasBridgeComponent()`
    exists (F calls reading the user agent on the server "new work"); the iOS deployment target is already 17.0; the
    `social-sign-in` component is registered on both shells; Google Analytics is already off in the apps; V row 9 ("no
    Xcode 27 requirement announced") is overtaken by commits `ba338e285` and `a663c7afd` (ITMS-90725: App Store
    Connect wants the iOS 27 SDK, mandatory from April 2027; CI prefers Xcode 27 and falls back with a warning until
    GitHub's runners have it - **[U]**, I did not fetch Apple's notice); E's checklist says "portrait only" while the
    shipped `Info.plist` allows all four orientations; both bundled `path-configuration.json` files hold only the
    default rule and **no CI step refreshes them**, although the code comment says CI does. **[C]**

## 2. Report by report

### A - foundation audit

| Claim | Verdict | Why |
|---|---|---|
| Discard the prototype, keep `PlatformDetector` and the live-entry work | **Agree [C]** | Done on the branch; the fresh shells build and upload |
| Web scanner inside the WebView; a native reader only as a bridge component | **Agree [J]**, quality **[U]** | Whether Android WebView has `BarcodeDetector` decides Android scan quality. First thing to check on the phone on 2026-12-03 |
| Remember-me survives app restarts | **[U]** | Also check Android right after sign-in: force-stop at once, reopen (cookie flush timing) |
| A bot-blocker challenge becomes a native error screen | **Agree, [U]** | Wider than A says: finding 4 |
| `membership.platform` should go | **Superseded** | F replaces it with `membership.store`. Agree with F: the device enum never described who bills **[C]** |
| No offline live entry in the apps | **Agree [E §10]** | Keep the service worker off; "Open in browser" for judges |

### B - shell approach, and V's corrections

| Claim | Verdict | Why |
|---|---|---|
| Hotwire Native on both platforms | **Agree [V]** | Nothing found against it. iOS 1.3.1 is still the newest release, Android 1.4.1 too **[R, gh api]** |
| "Web features need no release" | **Disagree as stated; agree with V's narrowing** | See §4 |
| Tabs are code, path configuration is server-side and applies in the running app | **Agree [V]** | |
| ~100 lines of native code per platform | **Disagree [J]** | True for the skeleton only. v1 adds per platform: store billing, the route handler, error view, localized alerts, buttons, share. Expect 800-1,500 lines each. Still small, but it is an app, with an app's test matrix |
| Magic link through universal links / App Links | **Agree, with three gaps** | §5 |
| `ASWebAuthenticationSession.Callback.https` | Not used | D8 chose the custom scheme plus cookie binding (`social-sign-in.md`). I read the design and agree with its threat model; the device walk against a real provider is still open **[U]** |
| 84 `data-turbo="false"` links to check | **Agree [E]** | Folded into "no dead taps" |

### C - store policy and payments

| Claim | Verdict | Why |
|---|---|---|
| v1 is consumption-only on both stores | **Overridden by Jan** | Both stores sell. C's reading of 3.1.3(b) ("provided those items are also available as in-app purchases") stands **[V]** and is the reason iOS needs IAP anyway |
| Gating must be permanent, never remote-toggled (2.5.19) | **Agree, sharpened** | §4: the rule becomes "server gates only narrow" |
| US link-out later | **Agree: not in v1 [V]** | The US fee is undecided; link-outs double the rule set |
| RevenueCat when store billing is built | **Overridden by Jan** | In-house |
| Account deletion: Apple accepts a link to the web page; billing notice | **Agree [R]** | "include a link directly to the page"; "notify them that billing will continue through Apple" |
| Token revocation is "should" | **Agree [R]** | Do it anyway: finding 8c |
| Report + block on every UGC surface, terms at sign-up | **Agree [V]** | The submission-readiness agent is building `ContentReport` now **[C, uncommitted]**. Check that it also has an admin queue and a response-time promise the notes can state |
| Play closed test: 12 testers, 14 consecutive days, review "usually seven days or less" | **Agree [R]** | Also **[R]**: "At least 12 testers must be opted in … when you apply for production access"; continued testing can be demanded for "fewer than 12 opted-in testers or insufficient tester engagement" - engagement counts, so the testers need things to do |
| EU trader status on both stores | **Agree [V]** | Play's is still open in STATUS |
| Age rating 13+ expected | **[U]** | Needs the console. A minimum age is still undecided (an agent put a placeholder of 15 in `MinimumAge`) |

### D - store marketing, and `store/*`

| Claim | Verdict | Why |
|---|---|---|
| Indexed fields, limits, categories, keyword choices | **Not re-checked [D]** | Nothing in them blocks v1. Low risk: every field can change later |
| Listing must stay silent about membership and prices | **Half stale** | With IAP the listing may describe membership. It still must not name the web as a place to buy (3.1.1(a)) **[V]** nor show prices in metadata (2.3.7) **[D]**. Play requires subscription terms to be clear in the app, not the listing **[F: Q11]** |
| Screenshots: only free features, made-up people, sandbox | **Stale** | Jan: production data with consenting hero accounts. Two gaps nobody covered: (1) a leaderboard or puzzle page shows **other** real players - they need consent too, or the frame must show only consenting accounts; (2) box art is other companies' artwork (the launch plan asks, nobody answered) |
| Review notes: "the app sells nothing" | **Wrong now** | Rewrite: where the paywall is, two demo accounts (non-member, member), restore, web members keep access |
| Privacy answers | **Stale in four rows** | Purchases → Yes; Play "Purchase history" → Yes; digital purchases → Yes; the SDK list gains StoreKit / Play Billing (and Firebase with push). Social sign-in is no longer hidden, so P6 is live |
| Launch plan: Play sets the pace; budget one iOS rejection round | **Half stale** | Billing sets the pace. Keep the rejection-round budget |
| Support URL must work and not be blocked | **Agree [C]** | The agent is rebuilding `contact`. The edge allow-list is part of finding 4 |
| Review prompt later | **Agree** | Not v1 |

### E - native feel

| Claim | Verdict | Why |
|---|---|---|
| The chrome gives a wrapper away; native bar buttons + a More page replace the web header (M1-M3) | **Agree [J]** | The highest-value native-feel work and the main 4.2 argument next to IAP. Gate on the advertised `button` component, as E says |
| PRO bridge components cannot be used in a public repo | **Agree [E]**, not re-read | Write our own small components |
| Add `@joemasilotti/bridge-components` (npm + SPM + JitPack) | **Disagree in part [J]** | Three new supply chains for four small components, and JitPack builds on demand from GitHub. Copy the needed MIT components into the repo with attribution (Button, Share, Haptic; Menu later) or write them: 50-100 lines each. Whether the library's files copy cleanly is **[U]**; the fallback is the pinned dependency |
| Localized error screen and alert buttons (M5), microphone string and camera grant (M6), app-only CSS (M8), forced light (M4) | **Agree [E]** | Cheap, visible, and M6 is a real 2.1 crash risk. All **[U]** until seen on devices |
| Downloads: cookie-carrying native fetch → share sheet; Turbo-less pages → system browser (M7) | **Agree on the problem, simpler fix [J]** | One native mechanism instead of two: a path-configuration property `open_externally` sends the URL to the **system browser**; signed-in downloads get a single-use 60-second ticket in the URL (the hand-off store pattern D8 already has). Safari and Chrome own the download UI. Less native code, no iPad popover and large-file edge cases. Feasibility of reading a path property in a route decision handler on both platforms is **[U]** (E read the sources; I did not) |
| Sentry Cocoa + Sentry Android (M10) | **Disagree for v1 [J]** | Two SDKs, a privacy-label change ("Crash data"), a privacy manifest, for shells that are a few hundred lines. Crashes are visible for free in Xcode Organizer / TestFlight and Play vitals. What is invisible is a **failed visit**; cover that with a 20-line beacon to our own endpoint from the error view. Revisit after launch |
| Stale reload and Mercure reconnect on return (M11), sign-out followed by other tabs (M12) | **Agree [E]** | M12 is being built now (`NativeSignOutSubscriber`, `replace_root`) **[C]** |
| WebView process kill is "handled" by the library | **Agree it reloads [E]; the consequences are [U]** | Two things E does not cover. (1) Up to five tab WebViews plus modal ones raise memory pressure on old iPhones. (2) The classic kill happens **while the camera is open for a file input**: the page reloads and the half-filled add-result form is gone - on the form that must never break. Walk it on the oldest iPhone available; build a draft-restore only if it reproduces |
| Snapshot cache in the apps if Back is slow (S7) | **Disagree** | Finding 5 |
| Push "strongly recommended before the App Store submission" | **Disagree for v1 [J]** | §6 |
| Universal links, quick actions (S1, S2) | **Agree as "should", with a cut line** | §5 |
| Service worker off in both apps | **Agree [E]** | |
| "Portrait only" (checklist item 10) | **Wrong against the build [C]** | All four orientations are declared because upload validation demanded it. Keep rotation (wide tables read better; the site reflows) and add a landscape pass to the device walk |
| v1-must = 9-11 agent days | **Roughly agree** | About 10 with the changes above (no Sentry SDK, simpler downloads, own components) |

### F - in-app purchases

| Claim | Verdict | Why |
|---|---|---|
| iOS v1 needs IAP | **Agree [V for the rule; F for the forum case]** | |
| Android may launch without billing | **Overridden by Jan** | |
| Put the billing library into the first closed-test build | **Agree [R]** | Library only: no `store-subscription` component in that build, so the server never offers it a paywall |
| In-house: a notification is a trigger, the store API is the truth | **Agree; a proposal on top [J]** | Requirement: entitlement is written only after our server has read the subscription from the store's API. Then, **where the API's answer carries an account token equal to the signed-in player's**, the client's JWS and the notification body are only carriers of an id: a forged one triggers a re-read of the truth and nothing else, so F's hand-written x5c chain verifier and the Pub/Sub OIDC check are defence in depth there and can be built last. **Where no matching token comes back** (purchases made outside the app, orphaned rows, restore in general), the device's signed transaction is the only proof of ownership and verification is the trust boundary - it is built with that path. H §12 / §17 decide. Whether the App Store Server API alone settles the environment is **[U]** → H |
| `store_subscription` ledger projecting onto the existing `membership` columns; one writer per row | **Agree [C against `Membership`]** | The read side stays untouched, which is what makes this affordable |
| "Never moved to another account" | **Agree with one exception** | Finding 8b |
| Sandbox purchases on production: accept | **Agree with a scope** | Finding 7 |
| Closed testers "incur actual charges … unless the user is a license tester" | **[F: Q4]** | Add every closed tester to License testing before the paywall build reaches them, and say so in the tester message |
| Google: acknowledge within 3 days or the purchase is refunded | **[F: Q5]** → H | Server-side acknowledgement, as F says |
| Apple: first subscription is submitted with a new app version | **[F: P5]** → H | Fits: both subscriptions go in with 1.0 |
| Apple reviews IAP in the sandbox; TestFlight is always sandbox | **[F: P7, P8]** → H | Drives finding 7 |
| Apple has no cancel API; Google has `subscriptionsv2:cancel` | **[F: P11, Q8]** → H | Check on a real Play test purchase that the paid period still runs out |
| Prices +1 a month | **Overridden by Jan** | Same as the web. Whether Apple's price points contain exactly €6.00 / 150 Kč / $6.00 is **[U]** (console) |
| No store intro offer; the web trial stays web-only | **Overridden by Jan** | The trial must exist in the apps. Mechanism → H; what H must settle is in §7 |
| Fees: Apple 15% only after **enrolling** in the Small Business Program; Google 10% + 5% | **[F]**, rates **[V]** | Enrolment is not recorded as done in STATUS. Do it now: it is not retroactive **[U]** |
| "The stores collect and remit VAT" | **[F: P21, Q13]** → H | P21's URL was not recorded by F |
| Reading the bridge component on the server is new work | **Wrong [C]** | It exists and D8 uses it |
| ~20-22 days, 5-7 calendar weeks | **Agree as the planning figure** | I do not bank the saving from the simpler trust model. With three lanes the calendar is about 4 weeks to both submissions |

## 3. The gaps the brief asked about

**Android without IAP versus "membership must work".** Settled by Jan: Android sells in v1. Sequence in V1-PLAN §2.

**Does adding billing restart or disturb the closed test?** The requirement counts testers and consecutive days, not
builds **[R]**. The page encourages updates and asks in the production application what changed **[R]**. It does not
say a new build resets anything: **silent, so [U]**, and I found no report either way. Real risks: testers who are not
license testers get charged; the paywall build reaches testers on **production**, so the server side, the terms and
the privacy policy must be live before it; and "insufficient tester engagement" is a stated reason to extend the test.

**Sandbox purchases on production.** Finding 7. Rule: accept, store `environment = sandbox`, let the entitlement
follow the sandbox expiry (short by nature **[F]**), exclude from statistics, referral and revenue e-mails, show a
count on `/admin`, and keep a server switch that can only **refuse** them. Once a build with billing exists, external
TestFlight is by invitation, never a public link. Android has no equivalent hole: only accounts listed as license
testers buy for free **[F: Q4]**.

**Deep links, `assetlinks.json`, AASA.** §5.

**Account deletion with store subscriptions.** Finding 8.

**Push versus review risk.** §6.

**WebView process kill on iOS.** E-table row above: reload is handled, the camera-during-upload case is not examined.

**Hotwire iOS #274 / #276.** Findings 5 and 6. STATUS still lists both as unchecked **[C]**.

**Old app versions in the field versus server changes.** Nobody wrote the contract down. From 1.0 on, these are a
public API that must keep working for every version still installed: `/native/tab/{home,puzzles,add,community,profile}`;
`/native/path-configuration/{ios,android}_v1.json` and the meaning of every property in it; the user-agent format
(`MySpeedPuzzling iOS|Android/<version>;` and `bridge-components: [...]`); each bridge component's name and message
shapes (`social-sign-in`, `store-subscription`, `button`, …); the custom scheme `com.myspeedpuzzling.app:/native-auth`;
the store product ids; the purchase-attach and restore endpoints. Rules: a breaking change gets a new name
(`_v2`, `store-subscription-2`), never a changed meaning; a contract test pins the list. A "this version is too old,
please update" page needs **no native code**: the version is in the user agent, so the server can add it any time.
That is the emergency brake, and it means v1 needs nothing compiled in for it. **[J]**

**D5 / D7 with the server-driven path configuration and the `store-subscription` gate.** §4.

**Czech and EU consumer law for subscriptions.** I assert no law here. What the build needs regardless: the paywall
content F lists (price per period, renewal, how to cancel, restore, terms and privacy links) **[F: P4, Q11]**, and
Terms of Service that cover a membership billed by Apple or Google (who bills, how to cancel, where refunds are asked
for). Verdict: **does not block building; the terms update blocks the first build that shows the paywall to anyone.**
Open and for a lawyer, not for an agent **[U]**: who the consumer's contracting party is for a store sale; what
withdrawal and cancellation duties remain with Jan for store sales; the web checkout's own duties (they exist today
and are outside this project); the minimum age.

**VAT and accounting.** Jan's position is recorded (no VAT handling on the web; price parity; the stores remit VAT on
in-app sales **[F]**). Verdict: **does not block building; get the accountant's answers before the first public
sale.** Questions to hand over, none of which I can answer **[U]**: how Apple's and Google's payouts are booked and
invoiced for a Czech individual; whether receiving them triggers any registration or reporting; which legal person
sells on the web (the Stripe account) and whether it matches the **individual** developer accounts that will receive
store proceeds; Apple's and Google's tax forms; the Small Business Program.

**Support load for one developer.** New ticket types from v1: "I paid in the app and I am not a member" (needs an
admin page per player: ledger rows, last sync, a re-sync button; and "Restore purchases" in the app), refunds (the
stores decide; players will still write), paid twice (Stripe and a store - F's manual rule), store reviews in six
languages, policy e-mails from two consoles with deadlines, a public support address (trader disclosure). Mitigations
are in the plan: the admin page, warnings to Sentry for unsynced or doubled subscriptions, a billing section on the
support page that answers by billing source, and one launch day instead of two.

## 4. D5 / D7 against Apple 2.5.19 and 2.3.1(a)

The texts **[V]**: 2.5.19 forbids "hidden, dormant, or undocumented features"; Apple's gloss names "adding features or
functionality that weren't included in the version of the app that was submitted to App Review"; 2.3.1(a) wants new
features described in the Notes for Review. What follows is **[J]** - a reading, not a quote.

The architecture has two server-driven levers, and they are not equally safe:

- **Path configuration** changes *how* an existing screen is presented (push, modal, pull to refresh, open
  externally). That is presentation of behaviour the binary already has. Safe, as long as no property ever *unlocks* a
  capability.
- **Bridge-component gating** decides *whether* a capability is offered. It is bound to the binary (good: an old
  build can never be switched to selling). But it cuts both ways. A binary that carries `store-subscription` while the
  server does not render the paywall for it contains a **dormant feature** - the exact wording of 2.5.19. F's "deployed
  dark" is fine only in one direction: the **server may be ahead of the binaries; a submitted binary may never be ahead
  of the server.**

Rules for the plan (they become D7):

1. **Server gates only narrow.** A server switch may hide or refuse something a reviewed binary showed at review. It
   never turns on a capability or a business behaviour that the binary's review did not see.
2. **A capability and its server side go live together.** Before a binary that advertises a component is submitted or
   given to testers, the server side is on production and reachable by the reviewer.
3. **No behaviour keyed on who is looking.** No reviewer, IP range, date or "version in review" conditions. The only
   keys are the platform and the advertised components.
4. **Ordinary web features ship freely**, including new members-only features: once membership is sold in the app
   through IAP, a new benefit is what a subscription app does. What needs a new binary and Notes for Review: a new
   product or price model, any other way to pay, link-outs, a new native capability.
5. **Android carries the library before the UI** (first closed-test build). Play has no equivalent of 2.5.19 that I
   know of **[U]**; the build is on a test track only.

## 5. Deep links: what the research skipped

- **Neither association file exists** and nothing serves `/.well-known/*` except Microsoft's file **[C]**.
- **Android needs the Play App Signing certificate's SHA-256**, which exists only once the app record does and the
  first bundle is uploaded. So `assetlinks.json` depends on Jan's console work, not only on code. **[J]**
- **Apple fetches the AASA through its CDN, Google verifies from its servers**: both must pass the bot-blocker
  (finding 4), without redirects **[B: 37]**.
- **Scope.** E lists what to exclude. The dangerous part is the purchase side: e-mails may promote the web checkout
  ("communications outside of the app" **[V]**), but if those links open the app, the player lands where the web
  checkout does not exist. Every `#[NotInNativeApp]` route, voucher links and the membership page must stay out of
  both files, pinned by a test that derives the exclusions from the attribute.
- **Android cannot exclude paths in `assetlinks.json`** on most versions; the match list is the manifest's intent
  filter, compiled into the binary **[U - from general knowledge, not re-fetched]**. So Android gets a short
  **allow-list** of path prefixes, frozen per release; iOS can be wider because the AASA is ours to change.
- **The sign-in link plus #274** (finding 6): make the link check idempotent - a request by a browser already signed
  in as that account redirects on instead of failing.
- **Verdict:** "should", with a cut line. It needs entitlements and intent filters, so it is binary-bound: if it is not
  device-verified when the billing end-to-end test finishes, it moves to 1.1 and blocks nothing. The six-digit code
  already signs players in without leaving the app **[A]**.

## 6. Push notifications: v1.1, not v1

E calls push the strongest 4.2 argument and wants it before the App Store submission. Against that **[J]**:

- v1 already has the strongest native surface an app can show a reviewer: StoreKit purchases, native tabs, native bar
  buttons, the camera scanner, share, localized native error and alert screens. 4.2 risk with those is E's
  "medium-low" even without push.
- Push is the largest remaining native subsystem (4-6 days **[E]**) and it adds the first third-party SDK on Android
  (Firebase), an APNs key, a device-token table, a sender, per-type preferences, a permission prompt with its own
  review rules (4.5.4 **[E]**), new privacy-label rows, and tickets ("too many notifications").
- It touches the same hot files as billing in both shells, and Jan's device time is the scarce resource on the
  critical path.
- A 4.2 rejection is answerable; push is then the documented reply and takes about a week. Building it first costs
  that week for certain.

So: build push right after the submissions, ship it as 1.1, and pull it forward only if Apple rejects under 4.2.

## 7. What H (billing verification) must settle

1. **The trial in the apps.** Today `start_free_trial` and `free_trial_started` are behind the D5 guard and in the
   canary **[C]**. Options: (a) the existing server-side trial offered in the apps; (b) a store introductory offer;
   (c) both. To settle: whether a free, time-limited server grant counts as an own unlock mechanism under 3.1.1 (F
   cites HEY's free account as a precedent, secondary); that a store intro offer needs a payment method, converts by
   itself and cannot apply the "account at least 7 days old" rule; whether (a) and (b) together give one player two
   trials; what the paywall must say to a player whose grant is still running.
2. Whether production must accept sandbox transactions for App Review under StoreKit 2, and how the environment is
   told apart.
3. The 3-day acknowledgement, license testers versus real charges, and what `:cancel` does to the paid period.
4. "First subscription with a new app version", and whether both products must be attached to the 1.0 submission.
5. Whether Apple's and Google's price points allow exact web parity in EUR, USD and CZK.
6. VAT: who remits for which storefronts, on which price the commission is taken.
7. Small Business Program: effective date after enrolment.

## 8. Things nobody listed (smaller, all in the plan)

- **iPad.** The app is iPhone-only, but reviewers often run iPhone apps on an iPad **[U]**. One pass on an iPad
  simulator, including the share sheet and the photo picker.
- **Privacy manifest** (`PrivacyInfo.xcprivacy`) for the app's own required-reason APIs. Whether build 1013's upload
  produced a warning is **[U]**; check the App Store Connect e-mail.
- **`NSAllowsLocalNetworking`** is in the Release `Info.plist` too, although the comment says Debug only **[C]**.
  Harmless, but make it true.
- **Android `launchMode="singleInstance"`** on `MainActivity` **[C]**: unusual; verify Auth Tab, the photo picker and
  later the billing sheet all return to the app **[U]**.
- **Bundled path configuration** is only the default rule on both platforms **[C]**: on a first launch without
  network the sign-in funnel is not a sheet. Generate both files from `NativePathConfiguration` and pin them with a
  test.
- **A web-paid member cannot reach the billing portal in the apps** (D5 guard) **[C]**. Correct for the stores; the
  status page should say "this membership is managed where you bought it" without a link, which Play explicitly
  allows and Apple tolerates as neutral status **[V, F]**.
- **Play pre-launch report** crawls the app from Google's test devices: it needs the demo account ("App access") and a
  bot-blocker that lets it in (finding 4).
- **US state app-store age laws** and what they ask of developers: **[U]**, watch the consoles' notices.
- **Demo accounts** must be eligible for the bot-blocker trust cookie (verified e-mail, a solving time) **[C: account
  rule]**.
- **Holidays.** Whether App Review slows down around 24-26 December 2026 is **[U]**; the plan does not rely on it.

## Sources re-fetched for this review (2026-12-02)

- Google Play, "App testing requirements for new personal developer accounts":
  https://support.google.com/googleplay/android-developer/answer/14151465
- Android Developers, "Getting ready" (Play Billing; library 9.1.0, publish to any track):
  https://developer.android.com/google/play/billing/getting-ready
- Apple, "Offering account deletion in your app":
  https://developer.apple.com/support/offering-account-deletion-in-your-app/
- Hotwire Native iOS issues #274 and #276 (both open, no replies) and the release lists of both libraries, via
  `gh api`: https://github.com/hotwired/hotwire-native-ios/issues/274 ,
  https://github.com/hotwired/hotwire-native-ios/issues/276
- Everything else carries the tag of the report it came from; their source lists are in A-F and V.
