# "Your e-mail address was changed": the notice to the old address and its undo

Built 2026-12-29 (Jan: "make it secure and convenient"). Until then the address of an account changed silently: whoever
sat at a signed-in browser could take an account over and its owner heard nothing. For accounts that sign in with Google,
Apple … only there is not even a password to ask for since the same day (`../email-confirmation.md`).

## What happens

1. The address of an account is replaced (`ReplaceAccountEmail`, the only place that does it).
2. The address it had gets a mail in the owner's language: from where to where (the new address masked), when, "If this
   was you, there is nothing else to do", and the button **Put my address back**, for 7 days
   (`AccountEmailChange::UNDO_DAYS`).
3. `/undo-email-change/{token}` asks once more - mail scanners open every link - and its button does it, without a
   sign-in: the owner may be locked out.
4. An account with a password goes straight on to choosing a new one (`password_reset`, which signs in); one without goes
   to the usual sign-in.

## Who is told

| The old address | |
|---|---|
| was confirmed | gets the notice |
| was never confirmed | nothing: it may be a typo and belong to a stranger, who would get a way into the account |
| cannot work: its server said nobody is there, no such domain, blocked by hand | nothing: it would only bounce once more |
| refused our mail for another reason (spam filter, full inbox, no reason given) | gets it: that says nothing about the address (`EmailBounceReason::provesTheAddressWrong()`) |

So the most common reason for a change today, a first address that came back, sends nothing.

## What the undo does (`UndoEmailChangeHandler`)

Somebody else was in the account, so putting the address back is not enough:

- the old address is back and counts as confirmed (the link came to it);
- **every open session ends**: `user_account.session_generation` goes up and `UserAccountProvider::refreshUser()` refuses
  a session opened under another number. A new password alone ends sessions only of accounts that had one. A session from
  before the column holds the default 0, so its release signed nobody out (`UserAccountProviderTest`);
- the remember-me cookies end (`RevokeRememberMeCookies`), the phones get no more notifications;
- the password is replaced by one nobody knows and a link for a new one is made for the person who clicked. An account
  without a password stays so, unless no way to sign in is left;
- links and codes that wait in either mailbox end: new password, sign-in, account deletion. (The sign-in codes and the
  deletion links also end with the change itself, like the password links always did.)
- **every connected app is signed out** (OAuth2 access and refresh tokens), the older ones too: a token somebody got under a
  permission from long ago looks like any other and renews itself for as long as it is used. The permission stays, so
  connecting such an app again takes one tap;
- what was added since one day before the change goes: connected sign-ins, two-factor sign-in, API tokens, permissions of
  apps. Older ones stay. A connected sign-in goes also when it names the old address: `oauth_identity.email_at_link` may be
  one the provider never checked. The owner's own Google or Apple connects again by itself at the next sign-in, on an
  account with two-factor sign-in only in Settings (`SocialAccountResolver`);
- the audit log gets `email_change_undone`, both events are on "Recent activity", and **a warning reaches Sentry**: it is
  rare and somebody should look;
- the address that lost gets a notice too when it was confirmed, without a link: "write to us".

## Rules that keep it safe

- **A later change never voids an earlier undo.** Several can be open; using one ends itself and the later ones. Else
  whoever took the account over would change the address twice, or there and back.
- **The old address is held** as long as it can be put back: no other account can register with it or change to it
  (`AccountEmailChangeRepository::isHeldForAnotherAccount()`, answered like "already registered"). The one exception is a
  sign-up through a provider that vouches for the address: that is its owner. If another account has it by then, the page
  says so and leads to us.
- The token is split like the one for a new password (selector + hashed verifier), never in Sentry or the logs
  (`OnlineTokenRedactor`), and its page has no analytics (`PrivateAddress`) and no referrer to other sites.
- The page goes past both gates (`TwoFactorSubscriber`, `EmailConfirmationGateSubscriber`).
- "Change e-mail" takes 5 new addresses an hour per account (`account_email_change`): each one gets a mail, and "already
  registered" tells who has an account. A wrong password does not count, it has a limit of its own.

## The other side of it

**For 7 days whoever can read the old mailbox can take the account**, also somebody who is not its owner (a former employer,
an ex-partner), and also after the owner changed the address to get away from exactly them. With a password they choose a new
one at once. An account without a password signs nobody in by itself, but it has the old address again, so an e-mailed sign-in
code opens it. That is why links for a new password die with a change. The undo is the opposite trade, chosen on purpose: it
needs an address that was confirmed, it is loud (the new address is told, Sentry too), it ends after 7 days, and two-factor
sign-in turned on more than a day before the change still stands in the way. Turned on in the same sitting as the change it is
removed with the rest: the undo cannot tell the owner's from somebody else's.

Two things live a moment longer than the undo, each used once and only by whoever began it before: the hand-off of a social
sign-in to the apps (2 minutes, `NativeAuthHandoffStore`) and a page the apps open in the system browser (1 minute,
`NativeBrowserTicketStore`). The Android widget's token ends with the remember-me cookies (same signature).

Rows of undos long over go with the next change of any account (`removeOverBefore()`), and with the account.

## Not built

- Adding a password and disconnecting a sign-in are still silent (a connected sign-in, a new password by link and
  two-factor have notices or need the mailbox): `docs/TODO.md`.
- The deletion of an account from the new address: whoever took it over can delete it before the owner reads the notice.

Tests: `UndoEmailChangeHandlerTest`, `SendEmailChangeNoticeHandlerTest`, `UndoEmailChangeControllerTest`.
