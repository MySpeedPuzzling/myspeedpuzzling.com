# Confirming the e-mail address

Built 2026-12-29. Every account has an address; this page is about proving that it works, and about a **new** account whose
very first e-mail comes back. Bounces in general: `mass-mailing/README.md`.

## Why

Jan, 2026-12-29, after a bounce of a brand-new account's confirmation e-mail: is somebody signing up with made-up addresses?
Looked up on production that day (sign-ups with a password since 23 October): 6 of 661 first e-mails came back for good
(0.9 %), nearly all of them typing mistakes, and nobody used them to get several free trials. 207 of 661 (31 %) never
confirmed. So it is not an attack to defend against but people who will never get a sign-in link or a notification and
do not know why.

Decided with Jan:

- **Nobody who has an account today is ever held up.** They see a strip with the real reason, as before.
- **A new account whose first e-mail bounced because the address is wrong corrects it first**: minutes after signing up, with
  the mistake still in sight. Nothing else holds anybody up: a full inbox or a provider that blocks us is not the player's fault.
- **Say the reason when it is known**, and say so when it is not.
- **A code beside the link.** Six digits typed on the page that is open are easier than leaving for the mail app; the link stays
  in the same e-mail.
- **The free trial of a new account starts after the confirmation** (`free-trial/README.md` D9). Buying waits for nothing: the
  membership page only says where the receipts go.

## Who owes a confirmation

`user_account.email_confirmation_due`: set by the two registration handlers when the account starts with an unproven address
(a password, or a provider that did not vouch for it), cleared for good by the first confirmation. The column's default is
false, so every account from before the release owes nothing. A later change of the address does not set it again.

`user_account.email_confirmation_sent_at`: when the newest confirmation e-mail left. Kept on the account because the e-mail
itself is sent by a worker a moment later: "we sent you a code" must be true on the page right after signing up. A new address
clears it.

## Reasons

`Value\EmailBounceReason` reads the receiving server's own words (enhanced status code first, then its text), the SES sub
type second: nearly every hard bounce arrives as sub type `General`, only the words say why. The provider's name in the
sentence is `Value\MailProviderName`.

| Reason | Example | Proves the address wrong |
|---|---|---|
| `NoSuchAddress` | `550-5.1.1 The email account that you tried to reach does not exist` | **yes** |
| `MailboxUnavailable` | Outlook `5.5.0 mailbox unavailable`, GMX `c=r1601`, a disabled account `5.2.1` | **yes** |
| `NoMailServer` | `5.4.4 Invalid domain`, "Unable to lookup DNS" | **yes** |
| `MailboxFull` | `5.2.2` / `4.2.2`, GMX `c=r1503` | no |
| `Blocked` | `5.7.1`, block lists, spam filters | no - also a warning for us (Sentry), only we can solve it |
| `Temporary` | greylisting, "try again later" | no |
| `BouncedBefore` | SES refused it itself (its suppression list) | no |
| `Unknown` | nothing we understand | no - the strip says the server gave no clear reason |

A new wording: add it to `EmailBounceReason::read()` and to `EmailBounceReasonTest`, with the address made up. When in doubt
it stays `Unknown`: a wrong "this address doesn't exist" holds somebody up for nothing.

## Steps

`Results\EmailConfirmation::of()` (on the profile row, `PlayerProfile::$emailConfirmation`, null once confirmed) is the one
place that knows how far it is; every page asks it.

| Step | When | What the player sees |
|---|---|---|
| `AskForCode` | nothing sent in the last 24 h | "Send me the code" |
| `EnterCode` | an e-mail is on its way, or was delivered | the code field |
| `NotAccepted` | full, blocked, temporary, unknown | the reason above the code field, which stays: it may arrive after all |
| `WrongAddress` | the server said the address is wrong | the address to correct (new account) or "Change address" (everybody else) |
| `TryingAgain` | sent again to a wrong address, no answer yet | "Waiting for the answer", 60 seconds at most, then `EnterCode` |

`TryingAgain` is what "This address is right, try again" leads to. A server that refuses does it within a second or two; silence
for a minute means the e-mail was not refused, so nobody waits longer than that.

## Pages

- `/confirm-email` (`ConfirmEmailController`): the code, a new one, or the reason. `?return=` goes back to where the player was.
- `/confirm-email/address` (`CorrectEmailAddressController`): only for a new account in `WrongAddress` / `TryingAgain`. No
  password: there is nobody behind a mistyped address to protect, and a social account has none (`CorrectUndeliverableEmail`,
  which checks all of it again). Everybody else changes the address in Settings, with the password.
- `/confirm-email/status` (JSON): `email_confirmation_controller.js` asks it while a page waits, often in the first half minute,
  never over something typed. That is how the welcome page notices the bounce a second after signing up.
- The welcome page has the same code field above its question; leaving it empty costs nothing.
- `EmailConfirmationGateSubscriber` leads a new account with a wrong address from any page to the correction. **Only opening a
  page**: a form being sent, a frame, a script's request and the API pass, so a result somebody is just saving is saved. Open
  as well: contact, FAQ, legal pages, deleting the account, signing out, and every page of an online event (a clock may be
  running there). A page a held-up player must reach goes into its `OPEN_ROUTES`.

## The code

`Services\EmailConfirmationCode`: nothing is stored, an HMAC of account, address and day like the link's signature. Today's and
yesterday's are right, so it lives 24 to 48 hours. Ten tries a day per account and address (`CheckEmailConfirmationCode`): a
confirmed address is worth guessing for, because a sign-in with Google goes into the account that has the same confirmed one.
The link works on after the tenth.

## A suppressed address gets free again

`EmailSuppression` of a hard bounce or a missing domain is lifted by the first confirmation (link or code), or by the
**delivery of a confirmation e-mail** sent after the bounce. No other delivery lifts it, and nobody but the team lifts a block
by hand.

**SES has a list of its own (not checked yet, 2026-12-29).** The account's suppression list is on for bounces
(mass-mailing/README.md). By Amazon's documentation SES then answers for the server without asking it, unless the
configuration set says otherwise. If that is so for `transactional`, "This address is right, try again" is refused every time,
and somebody whose address does work is stuck on that page. So it is looked up **before this is merged**: "Release" below.

## Release

- [ ] **Before the merge**, SES in eu-north-1, read-only: `aws sesv2 get-account --query SuppressionAttributes`,
      `aws sesv2 get-configuration-set --configuration-set-name transactional`, and `get-suppressed-destination` for an address
      that bounced. Does `transactional` use the list? Then one of two, with Jan's OK (a change on production):
      - the set `transactional` without suppressed reasons: one setting, no code. Every sign-in link to a dead address then
        reaches the real server again and counts as a bounce (a few a month);
      - or the one address is taken off the list when the player presses "try again": narrower, but needs code and one more
        permission for the app's key (`ses:DeleteSuppressedDestination`).
- [ ] After two weeks: how many new accounts were held up, how many corrected the address, how many confirmed at all
      (31 % did not before).

## Platforms

One page for all three: the web, the iOS and the Android app show the same two screens in the look of "Check your email"
(`auth-ux-redesign.md`), without a second Back. No field takes the focus in the apps by itself. The trial and the receipts
line are web only; memberships bought in the apps are not touched.

Looked at on 2026-12-29 in a browser with the apps' user agents, not yet on a phone.

## Tests

`tests/EmailConfirmation/` (`NewAccountTest` is the walk through it), the lifting in `ProcessSesEventHandlerTest`, the strips in
`EmailUnverifiedBannerTest` and `EmailUndeliverableBannerTest`.
