# Membership page

`/en/membership` (route `membership`, `MembershipController`, `templates/membership.html.twig`). Redesigned
2026-11-03 (mobile first). Draft and the benefit audit behind it: artifact "Membership page redesign".

## The rule: one list of what members get

**`templates/membership/_benefits.html.twig` is THE list of everything a membership unlocks.** Whenever a feature
becomes members-only, gains a members-only part, or stops being members-only, update that list in the same change:

1. Add / change / remove the line in the right group (`understand`, `compete`, `organise`, `yours`), with its link
   (`url`) and, if it is behind a flag, `visible:` (e.g. `xp_system_visible()`).
2. Texts under `membership.benefits.items.<key>.title` / `.text` (+ `.short` when it is a `shortcut` tile) in **all 6
   locales**.
3. Something that stays free for everyone and is worth saying belongs in "Free for everyone, always"
   (`membership.free_forever.items.*`, list in `membership.html.twig`) instead.
4. Never list a feature that is not built ("coming soon" lines were removed on purpose).

The same partial renders the full grouped list on the membership page (`mode: 'groups'`, with "Open" links for
active players) and the shortcut tiles on the free trial's welcome page `free_trial_started` (`mode: 'shortcuts'`,
the lines marked `shortcut: true`). The three-line summary
`templates/membership/_benefit_highlights.html.twig` is shared by the page's hero and the members-only modal
(`#membersExclusiveModal`, `membership/_members_only_window.html.twig`) - keep it to the three strongest reasons.

## Page structure

| Part | Who sees it |
|---|---|
| Hero: eyebrow, headline, lead, three highlights (`_benefit_highlights`) | everyone (members get a thank-you headline, no highlights) |
| Offer / status card `#membership-offer` (`.card-body`, tests read it) | free trial offer (`_free_trial_offer`) or its unlock date · plan picker (`_subscription_plans`) · trial status · member status with plan switch, voucher periods, discount, payment portal · cancelling · lifetime · expired |
| Three highlight cards with small illustrations | not active |
| Everything included (`_benefits` groups) - folded on phones (first open), open from `lg` via `::details-content`; "Open" links for active players | everyone |
| Free for everyone, always | everyone but paying members |
| Closing call (trial button or "Choose a plan") | not active |
| Questions (`<details>`; referral code input `ReferralCodeInput` inside one) | everyone; trial and referral items only for non-members |
| Sticky bottom bar on phones (`.membership-sticky`, `d-lg-none`), its button white: the coral one is the page's own | not active, when there is something to click |

**Gift vouchers** (docs/features/gift-vouchers.md, web only): no banner (the season is announced once by a modal,
gift-vouchers.md "Announcement modal"), a small "Buy a gift voucher" link at the end of the offer card all year, the
"Gift vouchers you bought" card after the hero for buyers (`gift_voucher/_purchased.html.twig`) and an FAQ item.

**Plan picker:** two radio cards (monthly first and preselected - Jan prefers the steadier monthly income; yearly keeps its "2 months free" badge, "Works out at …" = `yearlyPerMonthPrice`
from the controller, discounted prices struck through) and one button; `membership_plan_controller.js` points the
button at the picked plan's checkout URL.

**In the native apps** (docs/features/mobile-apps/README.md D5) `MembershipController` renders
`templates/membership/native.html.twig` instead: the status only ("Your membership is active until …", lifetime, or
"no active membership"), the unlocked benefits with their links for members, "Free for everyone, always" for others -
no prices, plans, checkout, billing portal, plan switch, voucher, free trial, referral or FAQ, and no word about where
to buy. The purchase routes answer 404 to the apps (`#[NotInNativeApp]`), and every link to this page that reads as an
invitation (Become a member, Unlock with membership, the members-only modal's button, Insights locks) is web-only;
`NativeAppPurchaseCanaryTest` pins all of it.

**In-app store billing (2026-12-02, WP4, `docs/features/mobile-apps/STATUS.md` "In-app billing - web").** A binary with
the `store-subscription` component gets the store paywall `membership/native_store.html.twig` instead of the status page
when nothing paid is alive. On the web, a membership billed by the App Store / Google Play
(`PlayerMembership::billingStore()`) shows "billed by …" + the store's management link
(`membership/_store_management.html.twig`) and no billing portal, plan switch, voucher link, plans, closing call or
sticky bar - also while the store retries a payment or a purchase is pending; the FAQ's "cancel" answer names the store.

**One notice above the page** (web: above both columns; apps: right under the title), chosen by
`Results/MembershipNotice::choose()` and printed by `membership/_page_notice.html.twig`: a payment problem of the store that
bills the membership, then a second paid subscription, then a purchase that gives no membership (a discount without a
voucher), then a purchase waiting for approval. When two are true the next one shows once the first is solved, and
"Confirm your e-mail" waits meanwhile (`page_notice_first`). On the web the first three carry the button to that store's
subscriptions, and the card then leaves the same button out. The apps get the words only ("Manage subscription" stays in
the card), another store is never named there, and an app that cannot sell shows none of it (`MembershipNoticeTest`,
`InAppMembershipTest`). How things stand - next payment, active until, a discount, free days - is a quiet line in the card
(`_status_line.html.twig`), never a coloured box.

Styles: `assets/styles/_membership.scss` - icons in coral on a soft coral background (one colour, not one per group), benefit groups as cards with a shadow. Texts: `membership.hero|highlights_list|highlights|benefits|shortcuts|
free_forever|closing|plans|faq|sticky|expired_info`. "Where does the money go?" tells Jan and Simona's story - their
words, keep it that way.

## How a lock looks

Where a feature is missing for somebody without a membership stands "a look through the glass" (Jan 2026-12-23): a blurred made-up
shape, words under it that say what members get, one way on. One template draws all of them:

```twig
{{ include('members_only/_glass.html.twig', {feature: 'puzzle_times', size: 'tall', testid: '…'}, with_context = false) }}
```

- **It takes no data.** The page names a `Value\MembersOnlyFeature`; its words and shape come from the enum. Behind the glass is never
  anybody's data and never a word or a number, not even a made-up one: blurred text is still in the page's source, and Google once showed
  such numbers as facts about every puzzle. The shape (`_preview.html.twig`) is drawn in `_members-only.scss`, is `aria-hidden` and
  stands in `data-nosnippet`. A query for the real thing does not run for somebody without a membership.
- `tall` = centred words and a button, **one per page**; `low` = one line, the whole card is the button. `bare` inside a card (no cards in
  cards), `in_modal` where the page may stand in a modal (a link, no modal over a modal).
- `_action.html.twig` is the only part that asks who is looking: the web opens `#membersExclusiveModal` ("Try it free for 10 days"
  while the trial is there to have, else "See membership"), an app that sells goes to the membership page, an app that does not says
  "What members get" and offers nothing. The trial never starts right on the lock: it can be used once.
- A place too small for the glass and its words (the bars on the player card) includes only the shape, `_preview.html.twig` with
  `preview: 'months'`, and lays its own one-line button over it.
- A row or a word gets the small tag instead (`_tag.html.twig`: a tiny padlock + "Members"), without a preview; `button: true`
  where nothing around it opens the members' window. A library tile has room for the padlock only, "Members" is read by screen readers.
- A new lock = a case in `MembersOnlyFeature` + `members_only.<feature>.title` / `.text` in all 6 locales. The padlock means "for members"
  only, never "private".
- Locks that say the player's own real count in plain text (the Insights page, the lines on the statistics page, "N wait for you") stay as they
  are, and so do other forms and actions, which have nothing to show.
- Lending, borrowing and offering a puzzle show the glass in place of their form, on the page (Cancel under it) and in the window
  (`in_modal`): drawn loans or drawn offers, with the words of the membership page's benefits. "Scan many boxes" shows it in place of
  the scanner; the owner's Achievements page and the field for a comment under a feature request have it too. Passing a borrowed puzzle on is free for
  everybody, on its page as in its window.

`MembersOnlyCanaryTest` pins it: the shape is empty of text and the same for everybody, every include passes literals only, no other
template blurs a lock by hand, and members' values do not reach the pages of others.
