---
paths:
  - "src/Controller/Settings/**"
  - "src/Controller/EditProfileController.php"
  - "src/Controller/EditPlayerCodeController.php"
  - "src/Services/SettingsAutosave.php"
  - "src/Form*/FeatureSwitches*"
  - "src/Form*/EditProfile*"
  - "src/Form*/PlayerVisibility*"
  - "templates/settings/**"
  - "templates/push/settings.html.twig"
  - "templates/push/topic.html.twig"
  - "templates/push/_settings_macros.html.twig"
  - "src/Value/NotificationKind.php"
  - "src/Value/NotificationTopic.php"
  - "src/Value/NotificationWay.php"
  - "src/Controller/PushNotificationSettingsController.php"
  - "src/FormType/MessagingSettingsFormType.php"
  - "assets/controllers/settings_*"
  - "assets/controllers/profile_*_controller.js"
  - "assets/photo_position.js"
  - "assets/styles/_settings.scss"
  - "assets/styles/_notification-settings.scss"
  - "tests/Controller/Settings/**"
  - "docs/features/settings.md"
  - "src/Services/PageAppearance.php"
  - "src/Value/Appearance*"
  - "src/Controller/ChooseAppearanceController.php"
  - "src/Twig/PageAppearanceTwigExtension.php"
  - "templates/_dark_look.html.twig"
  - "templates/native/_appearance.html.twig"
  - "assets/native_appearance.js"
  - "assets/controllers/chosen_look_controller.js"
  - "assets/controllers/dark_notice_controller.js"
  - "templates/_dark_notice.html.twig"
  - "assets/controllers/native_appearance_controller.js"
  - "tests/**/*Appearance*"
  - "docs/features/dark-mode.md"
  - "docs/features/quiet-notices.md"
  - "src/**/*QuietNotice*"
  - "src/**/*WishlistOffer*"
  - "src/**/*MonthReady*"
  - "src/**/*YearAgo*"
  - "src/Value/DayHours.php"
  - "templates/notifications/_quiet_notice_offer.html.twig"
  - "tests/**/*QuietNotice*"
---

# Settings

Design of record: `docs/features/settings.md`. The account menu opens the list `settings`; each topic is its own page
(`templates/settings/_layout.html.twig`: title, way back, on a computer the list beside it). `edit_profile` is the profile
form only. A new setting goes to the page of its topic, never back to Edit profile.

- **Switches are positive**: on = the player has it. Stored opt-outs (`*_opted_out`) are turned around only in
  `FeatureSwitchesFormData`; a switch that is not shown is sent as null = keep. Never "Hide …" / "Disable …".
- **Switches save at once** (`settings_autosave_controller.js` + `SettingsAutosave`, rows from `settings/_rows.html.twig`),
  typed text has a Save; `changed[]` = only the flipped switch changes (Features). One line of help per row, the long text behind ⓘ (`more`).
- **Notifications: topics first** (`docs/features/notifications.md` "Settings"): no switch on the first page, a topic's page has a card per kind with
  bell, phone and e-mail together. A new push category or field of `MessagingSettingsFormType` gets its place in `NotificationKind` (off by default =
  last in its topic); a kind not built yet is not shown. What others may see or do goes to Privacy
  ("Others can start a stopwatch with me": there although it rules a notification).
- **Private profile** asks before it is turned on; after an ended membership it asks before it is turned off (no way back).
  The server never turns it on without a membership, always allows off (`PrivacySettingsController`).
- **Link to a setting with its row's id** (`path('settings_features')#feature-ranking`, `settings_privacy#private-profile`):
  the row is highlighted. Rows' ids are addresses - do not rename them.
- **Old addresses keep working**: the anchors of the old page are forwarded in the browser (`moved` in
  `settings/edit_profile.html.twig`), its old forms are refused with a message, never saved (`EditProfileController`).
- **Edit profile guards typed text** (`profile_form_controller.js`): a script that fills a field dispatches `msp:settled`
  on it, or the page thinks the player changed it. The browser's Back is held by listening to `popstate` before Turbo.
- **The photo saves alone** ("Position your photo", `profile_photo_controller.js` + `assets/photo_position.js` →
  `ChangePlayerAvatarController`): the file field's `input` / `change` never reach the form around it.
- **What waits for the player** (results to check, an address that bounces, else one not confirmed) is a line on top of the list, only while true: a page
  shows one notice at a time, so the list is where none gets lost. A new waiting notice gets its line here.
- A settings route that shows a modal-free page goes into `ResolveAnnouncementModal::QUIET_ROUTES`.
- Tests: `tests/Controller/Settings/`, `SettingsPagesScriptTest`, `SettingsAutosaveScriptTest`.

## Quiet notices

Design of record: `docs/features/quiet-notices.md`. Nice-to-have notifications (an offer of a puzzle from the wishlist, the finished month, a result a year ago): **off until a yes, asked once**.

- One row per player and kind (`QuietNoticeAnswer`; none = never asked) is the bell's switch and the answer to the offer in one. Never a
  second flag or a `HintType`: whoever switched it anywhere is not offered it again. Only what happens after the yes is told.
- The offer is a quiet status line (`_quiet_notice_offer.html.twig`), never a notice in a box, a sheet or a modal.
- `WishlistOfferRules` alone says whether an offer is there for the reader - when told, pushed, listed and counted. It names the reader:
  the services of the viewer (`HiddenPlayers`, `PrivateProfileAccess`) hide nothing in a job or a worker.
- `YearAgoRules` does the same for "A year ago today": never a time, a place or a name in its words, the day is `finished_at` and never `tracked_at`.
- One line and one push a day, 8 to 22 by the player's clock (`DayHours`).
- Tests: `TellWishlistOffersTest`, `TellMonthReadyTest`, `TellYearAgoTest`, `QuietNoticeOfferTest`.

## The dark look

Design of record: `docs/features/dark-mode.md`. Open for everybody (`DARK_MODE`, `feature_flags.md`).

- **`PageAppearance` alone decides** (page never turns → open for this person → the app can → the cookie). Templates ask
  `dark_sheet_media()`; nothing else reads the cookie `msp_look`, the flag or the bridge component.
- **The dark sheet's link is there or not there**, tracked by Turbo. Never `disabled`, never empty, never changed by a script.
- **The page Appearance** (`settings_appearance`) is also for guests and 404 while closed. Whatever shows the choice includes
  `settings/_chosen_look.html.twig` (read again from the cookie; in the apps' menu when the shell says
  `msp:menu-opened`, nothing else tells that page it is shown). The first message: `dark_notice_controller.js`.
- **A colour added to the first-paint `<style>` of `base.html.twig`** gets its dark one in `_dark_look.html.twig`.
- **A new layout with its own `<html>`** includes `native/_appearance.html.twig`, or its address goes into
  `NativePathConfiguration::LIGHT_LAYOUT_ROUTES`, or no app opens it (`AppearanceLayoutsTest`).
