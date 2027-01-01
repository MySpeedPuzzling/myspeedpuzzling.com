# Settings

Since 2026-12-17. Before that one page, "Edit profile", held everything: the profile, privacy, seven switches, the sign-in,
developer tokens and the deletion of the account - about nine phone screens with four Save buttons.

## The pages

| Page | Route | What it holds | How it saves |
|---|---|---|---|
| Settings | `settings` | the list: you (→ Edit profile), only while true "Results to check" with their number (→ the review page) and "Our e-mails don't reach you" (→ change the e-mail) or "Confirm your e-mail" (→ Sign-in and security, where the link is sent again), Privacy, Features, Notifications, Sign-in and security, My fields, For developers, Help and legal, Delete account | - |
| Edit profile | `edit_profile` | photo, profile link, what everyone sees, "Just for you" (time zone, year of birth) | one Save |
| Privacy | `settings_privacy` | private profile and who still sees you, messages, "Others can start a stopwatch with me" (for everybody, switch `STOPWATCH_TOGETHER`), blocked players, photos of results, your questions and tips | at once |
| Features | `settings_features` | streak, rating and skill, XP, achievements, karma, predictions · applause, comments | at once |
| Notifications | `push_notification_settings`, a topic: `notification_settings_topic` | what arrives where, a line per topic; the switches on the topic's page: `docs/features/notifications.md` "Settings" | at once |
| Sign-in and security | `settings_security` | e-mail, password, two-factor sign-in (`settings_two_factor`), Google / Apple / …, connected apps (`settings_connected_apps`), recent activity | own pages |
| Appearance | `settings_appearance` | automatic, light or dark, for this phone or browser ([dark-mode.md](dark-mode.md)); the one page also for people without an account. Only while `DARK_MODE` is open for the person | at once |
| My fields | `my_fields` | `docs/features/custom-fields.md` | per field |
| For developers | `settings_developers` | API policy, tokens, applications, usage | own forms |
| Delete account | `settings_delete_account` | export, the e-mailed link | e-mail |

The account menu leads to the list; "Edit profile" on the player's own header leads straight to the profile form. On a
computer (from lg) the list stands beside every page (`settings/_nav.html.twig`); on a phone's web "‹ Settings" leads back;
the apps have their own Back (`web-back`).

## Rules

- **A switch is on when the feature is on.** The database keeps the opt-out columns (`streak_opted_out`, …);
  `FeatureSwitchesFormData` is the one place that turns them around. Never a label with "Hide" or "Disable".
- **A switch saves at once, typed text waits for Save.** Switches and choices: `settings_autosave_controller.js` +
  `Services/SettingsAutosave` (header `X-Settings-Autosave` → `{"saved": true}`; without JavaScript the same form posts and
  redirects). `changed[]` names what was flipped: Features changes only that and keeps the rest as stored, so a page opened
  before a change on the phone does not undo it; the kinds of phone
  notifications do the same (`PushSettings::change()`: a kind that is missing stays as it is). "✓ Saved" stands
  behind the name; where that leaves no room only the ✓, right before the switch, in a place every switch row keeps free - so no row
  ever moves. A failure
  puts the switch back and says so under it until a save works. Screen readers hear both from an invisible line
  (`settings/_saved_line.html.twig`). A control without a row says "Saved" in the page's floating message, its failure stands at the end
  of the form, because that message leaves by itself.
- **Every row says what it does in one short line.** The line may depend on the switch (`data-ns-when="on|off"`); the long
  explanation is behind ⓘ.
- **A feature the player is not shown keeps its stored value**: a switch that is not on the page (XP before its launch) is
  sent as null = keep, never as off (`FeatureSwitchesFormData::toMessage()`).
- **Making the profile private asks first** and says what changes; making it public does not - except after a membership has
  ended, when there is no way back (`settings_ask_controller.js`). Private needs a membership: the server refuses to turn it
  on without one, turning it off is always allowed.
- **Edit profile never loses typed text in silence**: Save sticks to the bottom with "Not saved yet" and Discard, a link and
  the browser's Back ask "Leave without saving?", a reload asks the browser's own question (`profile_form_controller.js`;
  other forms: `docs/design-system/windows.md` "Leaving with something not saved").
  Back changes the address before anybody is asked: the script listens before Turbo does (browsers call the window's
  listeners in the order they were added, capture or not), puts the address back and then asks. The apps' own Back asks
  from 1.2.1 (`leave-guard`, `docs/features/mobile-apps/native-chrome.md` "Back over unsaved text").
- **The photo** has its own step and its own Save: a chosen photo opens "Position your photo" (`profile_photo_controller.js`,
  geometry in `assets/photo_position.js`): round frame, drag, pinch / wheel / slider up to 4x, quarter turns, arrow keys.
  It is a window like the others (the Window Rule: × in the head, Save and Cancel in the foot); only a tap beside it does
  not close it. A finger on the photo moves the photo, never the window, so everything has to fit: the photo gets smaller in
  a low window, and beside a phone held sideways the words and tools stand next to it.
  "Save photo" sends the cut-out square (at most 800 px) to `change_player_avatar` → `ChangePlayerAvatar`, always stored as a
  JPEG without metadata; "Photo saved" stands beside it. It never touches the form: unsaved text stays, the choice is no
  change of the page. A photo the browser cannot show (a HEIC outside Safari) is sent whole after the window says so.
  Without a script (and on `finish_profile`) the file goes with the profile's form, stored the same way
  (`PlayerAvatarStorage`); an unreadable one is said at the field and nothing is saved. No 2 MB limit any more (the site's photo rule, 60 MB).
- The profile link (player code) saves in its own dialog: it is a members' feature and changes an address, not a text.

## Old addresses

- `edit_profile` is the old page's address and stays the profile form: links to it are in e-mails and installed apps.
- `#danger-zone`, `#result-photos`, `#blocked-players`, `#custom-fields`, `#notification-settings` on it go to the new place
  in the browser (`settings_page_controller.js`, `moved`) - a fragment never reaches the server.
- A page opened before the change still posts the old forms there. They are **not** saved (the features' form meant the
  opposite: ticked = hidden), the player lands on the new page with a message (`EditProfileController::MOVED_FORMS`).
- `?social_link_result=` (a sign-in started before the change) is passed on to Sign-in and security.
- A link to one setting ends with the id of its row (`settings_features#feature-ranking`); the row is highlighted.

## Platforms

One markup, the look decided on the server (`.ns-ios` / `.ns-android` / `.ns-web`; `_notification-settings.scss` = groups and
rows, `_settings.scss` = the rest). iOS: inset groups, a field's name on the left and its value on the right, the action of a
row as a coloured word. Android: full-width rows without chevrons, outlined fields with the label on the border. Web: white
cards with the soft shadow. Nothing needs a new app release.

Sign-in and security lists the providers with a plain "Connect" button, not the branded "Continue with …" ones - here the
player is already signed in.

## Tests

`tests/Controller/Settings/*`, `SettingsPagesScriptTest` and `SettingsAutosaveScriptTest` (node),
`NativeBackLinkTest`, `NativeTitlesTest`, and the privacy canaries for Privacy.
