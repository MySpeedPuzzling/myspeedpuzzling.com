# Player's year of birth

Optional, private year of birth in Edit profile. Decided with Jan on 2026-12-06.

## What it is for
Age groups: filters and statistics "by age group" (for example 40–49), **built later** once enough players have
filled it in. Giving the year is the opt-in to those age groups - the field's note says so up front. The year itself
is never shown nor shared with anyone (other players, organisers, partners); only the group may be visible, inside a
filter.

## Decisions (Jan, 2026-12-06)
- **Year only, not a full date** - enough for age groups (one year off at most), less personal data (GDPR Art. 5(1)(c)
  data minimisation; a full date of birth is a common identity key). Sports often use birth-year categories anyway.
- **Years 1920 … this year − 13** (`Value\BirthYear`: `OLDEST`, `MINIMUM_AGE`, the newest year moves on by itself every
  New Year). The Terms let nobody under 13 have an account; a year telling us that a player is a child would bring the
  duties of COPPA (verifiable parental consent under 13), Art. 8 GDPR (parental consent below the age of digital
  consent) and Google Play's Families policy, plus child safety in chat and the marketplace. The 13-16 band that
  depends on the country is accepted (with a year only, the exact age stays unknown anyway). Opening accounts to all
  ages would be its own project (parental consent, store declarations, limits for minors) - Jan is open to it someday.
- **Not asked at sign-up** - the privacy policy says "We do not ask for age at sign-up" (section 20), so the
  `finish_profile` page builds `EditProfileFormType` with `birth_year: false`; the form data then keeps the stored year
  and `EditProfile` carries it along unchanged.
- **Purpose = the filters, opt-in = filling it in.** Legal basis: consent (Art. 6(1)(a) GDPR), withdrawn by removing
  the year ("Not given"), which deletes it at once; otherwise deleted with the account (the player row goes).

## As built
- `player.birth_year` SMALLINT NULL (`Player::$birthYear`, `Player::changeBirthYear()` refuses a year `BirthYear`
  does not allow).
- Field: `EditProfileFormType` `birthYear`, a plain native `<select>` (newest first, placeholder "Not given",
  `autocomplete="bday-year"`) - the wheel on iOS, the dialog on Android, a select on the web; no TomSelect. A value
  outside the list is a form error; `EditProfileHandler` also ignores a year `BirthYear` does not allow (like an
  unknown time zone) and stores null when removed.
- Reading: only `GetPlayerProfile::byUserId()` (the owner's own row) selects it → `PlayerProfile::$birthYear`;
  `byId()`, public pages and API v1 never see it. The owner's data download lists it in `about` (`birth_year`).
  Not in the sandbox account copy (`SandboxExportAccountConsoleCommand` / `SandboxImportAccountConsoleCommand` do not
  take it). Our code never logs it; Sentry collects the incoming request body (`data_collection.http_bodies`, `config/packages/sentry.php`), so an error report of a failed Edit profile
  POST may hold the submitted form - like the name, city or bio.
- Account deletion: `DeletePlayerHandler` removes the player row, the year goes with it.
- Store privacy answers: `docs/features/mobile-apps/store/privacy-answers.md` (Google "Other info", Apple "Other Data").
- Guard: `BirthYearPrivacyCoverageTest` - every file in `src/`, `templates/`, `config/` that mentions the year is
  listed with its reason, and `GetPlayerProfile` selects it in `byUserId()` only.
- Privacy policy (live `privacy_policy.content_v2`, section 23 "Your own fields, time zone and year of birth") in all
  6 locales.

## Later: the age-group filters
- Derive the group in SQL (`WHERE`/`GROUP BY` on `birth_year`), never select the year into a result - extend
  `BirthYearPrivacyCoverageTest` with the new query and its reason.
- The group bounds are not stored, so they can still be chosen then (10-year groups were the working idea).
- Private profiles stay masked as everywhere (`PrivateProfileAccess`); consider hiding groups with very few players
  where a filter combined with country/city would point at one person.
