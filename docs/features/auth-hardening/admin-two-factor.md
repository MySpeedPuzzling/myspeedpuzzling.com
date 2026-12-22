# Two-factor sign-in for the admin pages (2026-12-22)

An admin's password, mailbox or social account alone must not open the admin pages. No bundle: RFC 6238 is thirty lines
(`Totp`, checked against the RFC's own test vectors).

## How it works

- `AdminTwoFactorSubscriber` runs right after the firewall on everything under `/admin`. By path, so new admin pages are
  covered by themselves; and not in the login form, because the e-mailed code and link, social sign-in and remember-me go
  around it.
- First visit: `/admin/two-factor/setup` - QR code, first code, then ten backup codes shown once.
- Later: `/admin/two-factor/code` - a code from the app or a backup code, once per device every 30 days (counted from the
  code, not prolonged). A POST stopped by it goes back to the page it came from; the form has to be sent again.
- `/admin/two-factor` - new backup codes, or another authenticator app (every trusted device is forgotten).
- Community moderators, who reach the review queues under `/admin`, are not asked. The internal API has tokens of its own.

## Rules

- A code works once (`lastUsedStep`), checked on a locked row; one step (30 s) around now is accepted.
- 10 tries an hour per admin, the last one logs a warning. Setting up and resetting log a warning too (= a Sentry mail).
- The secret is encrypted and the backup codes are keyed hashes, with keys made of `APP_SECRET`: a database backup is not
  enough. **After changing `APP_SECRET` every admin needs the reset command.**
- `msp_admin_2fa` is signed for the `admin_two_factor` row, HttpOnly, `Path=/admin`. It opens nothing without the session.
- Set-up never replaces a working one. Until an admin has set it up, whoever is signed in as them could - set it up right
  after being made an admin.

## What it does not cover

What an admin may do outside `/admin` (edit any event, series or league, remove comments through the page itself) still
needs only the sign-in.

## Operations

- Lost phone and no backup codes: `php bin/console myspeedpuzzling:admin-two-factor:reset <email>`.
- `ADMIN_TWO_FACTOR_ENABLED`: 1 in `.env`, so production and the sandbox have it without any configuration; 0 in
  `.env.dev` and `.env.test`. Setting it to 0 in the compose file is the emergency switch.
