# Two-factor sign-in (2026-12-22)

Optional for every player, required for admins. No bundle: RFC 6238 is thirty lines (`Totp`, checked against the RFC's own
test vectors). Built for the admin pages first (#1158), offered to everybody the same day - hence the table
`admin_two_factor`, the audit types `admin_two_factor_*` and the key name in `TwoFactorCrypto`, all kept on purpose.

## How it works

- **Settings → Sign-in and security → Two-factor sign-in** (`settings_two_factor`): QR code or key, the current password
  (when the account has one), the first code, then ten backup codes shown once. Later: new backup codes, or off - each with
  a code. An admin cannot be without it: "off" is "another app", set up at the next step.
- **After signing in on a new device** (`/two-factor`, `two_factor_challenge`): a code of the app or a backup code, after a
  password, an e-mailed code or a link. Once per device every 30 days, counted from
  the code, not prolonged. The device it was turned on with is trusted at once.
- **Signed in through Google, Microsoft, Apple or Facebook: no code** (Jan, 2026-12-22 - they have a second factor of their
  own). `SocialSignInCookie` (`msp_2fa_social_<row id>`, only accounts with two-factor get it) remembers it past the end of
  the session; a sign-out or a sign-in any other way ends it (`SocialSignInSubscriber`). A new
  Google account with the same address is not connected by itself then (`SocialAccountResolver`) - a stolen mailbox would be
  a way around the code; it is connected in Settings. **Not for admins**: they are asked
  however they signed in, as a leaked admin account is the real harm.
- **Admins** without it are sent to set it up before anything under `/admin` opens - by path, so new admin pages are covered
  by themselves. Outside `/admin` they are asked to set up nothing. Community moderators are not asked.
- **The gate is the session, not the login form** (`TwoFactorSubscriber`, right after the firewall). Until the code is given
  the visitor is a guest: `RetrieveLoggedUserProfile` answers null (`TwoFactorPending`) and every page leads to the code,
  except it, signing out, contact, FAQ, terms and privacy. A fetch or poll gets 403, a frame leaves for the whole page.
- **An open form is never lost to the 30 days**: only opening a page asks for the code. What an open page does - saving its
  form, its pickers, frames and polls - is accepted one day longer (`TwoFactorCookie`).
- In the apps the code is a page of the tab, never a sheet: when the 30 days end every open tab asks for it, and Android
  kept the other tabs' sheets after the code was given. A tab's page starts over with the sign-in. No release needed.

## Filling the code in from the phone

- The QR code's `issuer` is the domain (`myspeedpuzzling.com`), the visible name is MySpeedPuzzling: Apple's Passwords
  suggests the login to keep the code with by the domain. A code set up before 2026-12-23 carries the name - set it up
  again, or put the code on the site's login in Passwords by hand.
- The field is the e-mailed code's: digits only, `one-time-code`, no autofocus, sent by itself once filled. Backup codes
  have letters: `/two-factor?backup=1`.
- The apps share the site's saved logins (`webcredentials`, `assetlinks.json`).

## Rules

- A code works once (`lastUsedStep`), checked on a locked row; one step (30 s) around now is accepted.
- 10 tries an hour per account, shared by the sign-in and the settings (`CheckTwoFactorCode`); the last one logs a warning.
- The secret is encrypted and the backup codes are keyed hashes, with keys made of `APP_SECRET`: a database backup is not
  enough. **After changing `APP_SECRET` everybody who has it needs the reset command.**
- `msp_2fa_<row id>` is signed for the row and HttpOnly: turning it off and on again forgets every device, two accounts on
  one device keep theirs. It opens nothing without the session.
- The owner gets an e-mail when it is turned on or off (`NotifyWhenTwoFactorChanged`), an admin's change is a Sentry mail too.
- Set-up never replaces a working one.
- The store reviewers' shared accounts (`StoreReviewAccount`) are not offered it: one reviewer would lock the others out.

## Lost phone

- Backup codes first. Without them the player writes to support **from the e-mail address of the account**; after checking it
  is really them, an admin turns it off at `/admin/two-factor` (menu "Lost two-factor"). The player gets an e-mail.
- An admin's cannot be turned off there: `php bin/console myspeedpuzzling:two-factor:reset <email>`.

## What it does not cover

- API tokens (PAT, OAuth2) and the Android widget's token: made by somebody already signed in, they have firewalls of
  their own.
- An account without a password has nothing to be asked for when turning it on: whoever holds its open session could turn it
  on. The owner's e-mail and support are the answer.
- What an admin may do outside `/admin` needs the code only on a new device.

## Operations

- `TWO_FACTOR_ENABLED`: 1 in `.env`, so production and the sandbox have it without any configuration; 0 in `.env.dev` and
  `.env.test`. Setting it to 0 in the compose file is the emergency switch.
