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
  - "assets/controllers/settings_*"
  - "assets/controllers/profile_*_controller.js"
  - "assets/photo_position.js"
  - "assets/styles/_settings.scss"
  - "assets/styles/_notification-settings.scss"
  - "tests/Controller/Settings/**"
  - "docs/features/settings.md"
---

# Settings

Design of record: `docs/features/settings.md`. The account menu opens the list `settings`; each topic is its own page
(`templates/settings/_layout.html.twig`: title, way back, on a computer the list beside it). `edit_profile` is the profile
form only. A new setting goes to the page of its topic, never back to Edit profile.

- **Switches are positive**: on = the player has it. Stored opt-outs (`*_opted_out`) are turned around only in
  `FeatureSwitchesFormData`; a switch that is not shown is sent as null = keep. Never "Hide …" / "Disable …".
- **Switches save at once** (`settings_autosave_controller.js` + `SettingsAutosave`, rows from `settings/_rows.html.twig`),
  typed text has a Save; `changed[]` = only the flipped switch changes (Features). One line of help per row, the long text behind ⓘ (`more`).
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
