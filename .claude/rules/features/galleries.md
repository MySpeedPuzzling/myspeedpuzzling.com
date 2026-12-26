---
paths:
  - "src/**/Gallery*"
  - "src/**/EventPhoto*"
  - "src/**/PhotoWall*"
  - "src/**/AlbumItemsSource*"
  - "src/Services/Card/**"
  - "src/Controller/Gallery/**"
  - "src/Controller/PhotoWall/**"
  - "src/Controller/GallerySharing/**"
  - "src/Controller/Blocklist/BlockByContentController.php"
  - "src/**/*ResultsPhotosToOthers*"
  - "templates/gallery_sharing/**"
  - "templates/gallery/**"
  - "templates/photo_wall/**"
  - "templates/_share_link_button.html.twig"
  - "src/**/*EventPhotos*"
  - "templates/event_photos/**"
  - "templates/event_parts/_photos_card.html.twig"
  - "assets/styles/_event-photos.scss"
  - "assets/controllers/event_photos_*"
  - "assets/styles/_galleries.scss"
  - "assets/controllers/photo_gallery_*"
  - "tests/photo-gallery-*"
  - "tests/**/*Gallery*"
  - "tests/**/*EventPhoto*"
  - "docs/features/galleries.md"
---

# Galleries and event photos

Loaded automatically when you read or edit files of this area. Design of record: `docs/features/galleries.md` (Share my
photos = the photo wall, albums, an event's Official and Community photos; phases G0-G4 / E1-E3 in §10.3, each with its
"As built" section at the end of the doc). Update the doc's "As built" and this file when behaviour changes.

- **No flags**: `GALLERIES` / `EVENT_PHOTOS` / `EVENT_COMMUNITY_UPLOADS` were removed 2026-12-08 (Jan: shipped for
  everybody) - no gate, no Twig global `galleries` / `event_photos`; the "flag off" notes in the design doc are history.
- **Data (G0)**: `gallery` (owner CASCADE, `source` album | photo_wall, `visibility` only_me | chosen | link | profile,
  `share_token` = `OnlineToken` 22 chars unique, `link_stopped_at`, `cover_solving_time_id` SET NULL,
  `link_shared_while_private`, `hidden_by_moderators_at`; one photo wall per player = `custom_gallery_one_photo_wall`),
  `gallery_item` (unique gallery + result, `sort`), `gallery_viewer` (chosen people, ≤ 200), `event_photo` (Official /
  Community, path under `competitions/<event>/photos|community/<uuid7>.jpg` - `EventPhotoLimits`), `event_hidden_result`
  (an event team's hide of a finish from its Community photos). Entities change only through their named methods
  (`Gallery::changeVisibility()` owns the token / stop / confirmation rules).
- **One photo read model**: `GetSharedResultPhotos`. The grids (`ofPlayer`, `stripOfPlayer`, puzzle photos…) use
  `listedPhotos()` with its defaults - their SQL is byte-identical to before galleries. `ofGallery()` /
  `summaryOfGallery()` take a `GalleryView` + `GalleryResolvedBy` and a candidates CTE from a `GalleryPhotoSource`
  (`AlbumItemsSource`: the items, only results the owner may edit - D3 on read; `PhotoWallSource`: every result of the
  player, `sqlPlayerResults()`); `communityOfCompetition()` / `summaryOfCompetition()` = an event's results with a cover,
  publicly visible event, minus `event_hidden_result`, minus puzzles a round of the event keeps back
  (`RoundPuzzleReveal::sqlCompetitionKeepsPictureJoin`).
- **Visibility inside a gallery**: `ResultPhotosVisibility::sqlShownInOwnersGallery(pst, puzzle, ':ownerId')` = the
  grids' rule except the owner's own privacy is not asked (the gallery's gate decided); every other member of a pair /
  team still goes through `PrivateProfileAccess`. `sqlShownInOwnersGalleryToEveryone()` = the same on raw settings: the
  owner's view, a view reached by id (admin on a report) and the card - never what a viewer's own allow list adds.
- **Access**: `GalleryAccess::canView(GalleryView, GalleryResolvedBy)` decides from the one row, no statement, fails
  closed (owner; hidden or blocked → no; only_me → no; chosen → signed-in chosen viewer, private owner needs the allow
  list; link → by token: public owner or `linkSharedWhilePrivate`, by id: admins only; profile → public owner or the
  allow list). A page that showed a shared gallery calls `noteSharedGalleryShown()`; `SharedGalleryCacheSubscriber`
  then sends `private, no-store`.
- **Clean-ups**: `GetStoredFileReferences` knows `event_photo.path`. `DeleteEventPhotoFiles` (async, after commit, only
  `isEventPhotoPath()` keys, unreferenced) - dispatched by `DeleteCompetitionHandler`; `PruneEventPhotoFilesHandler`
  (24 h grace; `myspeedpuzzling:prune-event-photo-files`, daily lily cron), `DeleteCompetitionSeriesHandler` queues its
  editions' photos too; `ConvertCompetitionToSeries` `keepAsEdition: false` is refused while the event has photos or
  hides (`SeriesConversionBlocker::EventPhotos`). `DeletePlayerHandler` deletes the player's galleries, their
  chosen-viewer rows both ways and their Community uploads (paths into `DeletePlayerStoredFiles::$paths`); Official
  photos stay with a null uploader. `KeepDuplicateCopyHandler` moves album items, covers and event hides of a deleted
  copy to the kept result (`GalleryEntriesOfRemovedCopy`); the automatic removal and the graveyard restore do not.
- **Card infrastructure**: `PhotoCollageCard` (1200×630, collage of ≤ 4 photos + title / lines; text in runs - CJK
  letters in Droid Sans Fallback from the base image, the rest in Rubik, which lack each other's glyphs: `runs()`,
  `width()`, `ResultImageText::drawRun()`), `CardVersion::of()` (xxh128, `DRAWING`), `CardCache` (local disk
  `app.storage.result_images`, `cards/<kind>/<id>/<version>.jpg`, 48 h, pruned by
  `myspeedpuzzling:prune-result-images`). `base.html.twig`: `{% block twitter_card %}` (default `summary`) and an empty
  `{% block og_image_size %}` at the start of the og:url line (Twig drops the newline right after a block tag - at the
  end of a line it would change every page) - a card page fills both.
- **Tokens never leak**: `OnlineTokenRedactor` redacts `/g/<token>` (+ the card), `/galerie/`, `/<locale>/galerie/`,
  `/en/gallery/`, `/es/galeria/`, `/ja/ギャラリー/` (raw and percent-encoded) and the current request's token on the
  `gallery_link` / `gallery` / `gallery_card` routes.
- **Share button**: `templates/_share_link_button.html.twig` (url, title, label, class; link + title only - never an
  image).
- **Share my photos (G1)**: `SharePhotoWall` (`privateOwnerConfirmed`, `reuseOldLink`) / `StopSharingPhotoWall` /
  `ResetPhotoWallLink` (lock `gallery-owner-<id>`): first share creates the one wall (`link`), a private owner first gets
  `PrivateOwnerMustConfirmLink` (the warning modal on `photo_wall`), a stop keeps the token, share again = new token
  unless reused, reset = new token, a Paused confirm keeps it. Routes: `photo_wall` (owner page, preview = guest view),
  `photo_wall_share|_stop|_reset_link` (POST), `my_galleries`, `gallery_link` `/g/{token}` → `gallery`, `gallery_card`
  (`GetGalleryCard`, facts from `GetSharedResultPhotos::cardFactsOfGallery()`, rule `GalleryAccess::isOpenToGuests()` -
  the same bytes for everyone, the owner's language). Every token that does not open = `gallery/link_gone.html.twig`,
  404. `GalleryLinkHeaders`: `no-store, private`, `strict-origin`, `X-Robots-Tag` on `/g/`, the page and the 404s; no
  GA (`no_analytics` - which also drops the layout's feedback `url` / progression `return`, so the token goes into no
  other route's address). On the web token pages carry `turbo-visit-control: reload` and `<body data-turbo="false">`, and every
  link into them `data-turbo="false"` (GA loaded in a Turbo document reports every history change) - `chat_links`
  marks a pasted gallery address of ours so too. Entry points: own profile photo
  row, own `player_photos`, account menu "My galleries", the Edit profile notice. Never kept in the apps:
  `my_galleries`, `photo_wall`. Guards: `GalleryAccessCanaryTest`, `PhotoWallFlowTest`, `GalleryPagesQueryBudgetTest`,
  gallery cases in the Blocklist / PrivateProfile / CopyPhotos canaries.
- **Event Photos page (E1)**: `event_photos` (`/en/events/{slug}/photos`) / `edition_photos`
  (`/en/series/{seriesSlug}/{editionSlug}/photos`; an edition's event path 301s there) and `event_photos_by_id`
  (302 to either - the ⋯ menu and the page editor hint know only the id), `AbstractEventPhotosPageController`.
  Not publicly visible → `DraftNotVisible` except for the team
  (`CompetitionEditVoter::COMPETITION_EDIT`, admins too), whose preview lists no finish (none is public yet). Tabs
  (`EventPhotosView`, `?view=`): Official only with photos (for this viewer - never a held one) or for the team, else
  Community.
  `GetEventPhotos` wraps `communityOfCompetition()` / `summaryOfCompetition()`; `withHidden: true` (the team) lifts
  only the `event_hidden_result` exclusion and marks rows (`SharedResultPhoto::$hiddenFromEvent`) - every other rule
  stays. noindex (meta + header). Hide / Show again: POST `event_result_photos_hide|unhide` + session CSRF
  `event_photos_manage_<id>` → `HideResultFromEventPhotos` / `ShowResultInEventPhotosAgain` (`SerializedByLock`
  `event-photos-<id>`, handler re-checks the team via `EventPhotosManagement`, idempotent). The form returns to the
  very URL it was opened at (`?view=` only when it had one) with `data-turbo-action="replace"` - never a second copy
  of the page in the apps. The team's counts are what others see (`EventPhotosSummary::shownCommunity()`) + "N
  hidden"; its paging counts the hidden too. The edition's 301 forwards only a valid `view` / numeric `page`, the
  route parameters last.
- **Event page card (E1)**: `GetCompetitionEvents::byId(withPhotos: true)` adds `has_photos` (finishes only, everyone's
  view; E2: or an Official photo everybody sees, `EventPhotosHold::sqlShownToEverybody()`) to the event's own statement (+0); `EventPhotosEntry::forEventPage()` shows `event_parts/_photos_card` with
  photos, or as an invitation from the first day until 30 days after the last.
- **Event card (E1)**: `event_photos_card` `/event-photos-card/{id}-{locale}-{version}.jpg` (locale-free route, the
  sharer's language in the path, ja too - CJK runs). Facts = `GetEventPhotos::cardFacts()` (publicly visible only: the
  first Official photos everybody sees in the team's order, else the newest Community covers - `cardCovers()`; count =
  both); the page's og:image version comes from what the page read (the summary's Official covers, the Community page's
  own rows; +0 statements), on page 1 of either tab once Official has photos. Current version → kept card, private max-age ≤ 1 h + ETag; any other → the same
  kept card (never drawn for a made-up address), `no-cache`. Own limiter `event_photos_card`. Old event addresses: `EventUrlRedirectSubscriber` maps photos routes.
- **Official uploads (E2)**: the team (`COMPETITION_EDIT`, re-checked in every handler through `EventPhotosManagement`)
  on the Official tab: `_upload.html.twig` + `event_photos_upload_controller.js` (queue of 3, a place held until the
  attach answers, Retry, the cap / an old page / 429 stop the queue, leave warning via `beforeunload` +
  `turbo:before-visit`; background uploads only - `DIRECT_PHOTO_UPLOADS` off = a note; each photo's `photo_id` = a
  UUIDv7 made once in the browser, so the attach is idempotent: a lost answer's Retry gets 201, never a second photo)
  → `event_photo_attach` (JSON,
  `X-CSRF-Token` = the session token `event_photos_manage_<id>`, limiter `event_photo_upload_official` 300/h, non-team
  = 404 + upload let go) → `AddEventPhoto` (`HandledOutsideTransaction`: restore the stash for this player, always
  `toJpeg()` 2000 px q85, re-read the bytes - one frame, `ImageMetadata::isCarriedBy()` false - else
  `EventPhotoRejected`; write, dispatch `RecordEventPhoto`, delete the object if that throws; discard the stash token)
  → `RecordEventPhoto` (lock `event-photos-<id>`, cap 500 again, `sort` = last + 1, `held_for_reveal` =
  `EventPhotosHold::isOn()`). Rights box once per player and event (`hasOfficialFrom()`). `DeleteEventPhoto` (row now,
  object via async `DeleteEventPhotoFiles`), `ReorderOfficialEventPhotos` (a page's photos swap among their places,
  `event_photos_order_controller.js` + SortableJS, long press on touch). Exceptions of the flow are 422-flavoured (the
  bus unwraps them). Community: E3.
- **The hold (D16, E2)**: `EventPhotosHold` - `sqlIsOn(competition)` = any round puzzle with
  `RoundPuzzleReveal::sqlImageHidden()`; `sqlShownToEverybody(alias)` = not hidden, not removed, not (held AND on). A
  held photo is the team's alone while the hold is on (marked "Shown to everybody once every puzzle is revealed",
  `_organiser_tools.html.twig` names the round with Reveal the puzzles → `manage_round_puzzles` / Publish the results →
  `results_desk`); for everybody else it is in no count, tab, `hasPhotos` or card. Released by the reveal itself (no
  write), never pulled back later (a released held photo is held again if the hold comes back - Jan accepted it
  2026-12-08, no fix). Community uploads (E3): the same, plus their own uploader sees theirs with no mark. Guards: `OfficialEventPhotoHandlersTest`, `OfficialEventPhotosControllerTest`,
  `EventPhotosUploadScriptTest`, `DraftCanaryTest` (draft Official photos).
- **Albums (G2)**: messages `CreateGallery` (lock `gallery-owner-<id>`, the cap) / `EditGallery` / `ChangeGalleryVisibility`
  / `DeleteGallery` (owner lock) / `ResetGalleryLink` / `AddResultsToGallery` (answers `GalleryItemsAdded` - added,
  skipped) / `RemoveResultFromGallery` / `ReorderGallery` / `PickGalleryCover` (lock `gallery-<id>`), all through
  `GalleryRepository::getAlbumOwnedBy()` (somebody else's id and the photo wall = `GalleryNotFound`). Items:
  `GalleryItemsAppender` + `GetGalleryEligibleResults` (the owner's own - tracker or member -, with a cover, not
  imported; D3). Visibility: `GalleryVisibility::offeredForAlbums()` = all four since G3 (the wall: link or nothing). **The cap** (`GalleryMembershipCap`: `capOf()` for the handler, `lockOf()` → `GalleryLock` Open /
  NeverMember / Lapsed = a membership row that ended) is on for everybody (Q 7); the lock
  (`gallery/_lock.html.twig`) links membership only behind `sells_membership()`; the benefit `galleries` in
  `_benefits.html.twig` always shows. Owner routes: `my_gallery` (`GetGalleryManageItems`: every item with a
  `GalleryItemState` - "shown" is exactly the guest listing, `GetGalleryManageItemsTest`), `gallery_pick` /
  `photos_select` (`GetGalleryPickerResults`, `gallery/select.html.twig`, `photo_gallery_select_controller.js`),
  `gallery_new` / `_edit` (modal: as high as its fields, Android `data-modal-fullscreen`), `gallery_add_to` (the modal) +
  `gallery_add_items`, `gallery_visibility` / `_delete` / `_reset_link` / `_remove_item` / `_cover` (POST, CSRF
  `gallery-manage`), `gallery_reorder` (JSON + `X-CSRF-Token`, `photo_gallery_order_controller.js`); every one through
  `GalleryOwnerRequest` (CSRF, limiter `gallery_write` 300/h; the order its own `gallery_reorder` 120/min) and
  `canEdit()` - never `canView()` (an admin
  passes it by id). A modal that saved answers `gallery/_saved_stream.html.twig` (close + refresh, or the custom
  `visit` stream action to the new gallery). The viewer's "Add to gallery": `add_to_gallery` of
  `result_photos/_tiles.html.twig` ('own' tracker / 'all' own grid / 'none' a gallery's pages), `can_add` of
  `_viewer.html.twig`; per-item `data-result-url` / `data-report-url` / `data-add-url` win over the element's values.
  Never kept in the apps / no pull-to-refresh: `my_gallery`, `gallery_pick`, `photos_select`. Guards: `AlbumFlowTest`,
  `GalleryAlbumHandlersTest`, `GetGalleryManageItemsTest`, the three `Photo*ScriptTest`s, album cases in
  `GalleryAccessCanaryTest`, `BlocklistCanaryTest`, `CopyPhotosPrivacyCanaryTest`, `PrivateProfileCanaryTest`,
  `HtmlEscapingCanaryTest`, `NativeAppPurchaseCanaryTest`, `MembershipBenefitsTemplateTest`. New gallery from "Add to gallery":
  a private owner's warning names N (`GetGalleryEligibleResults::countsForNewGallery()`, D5).
- **Chosen people, profile, prompt, reports (G3)**: `ShareGalleryWith` / `StopSharingGalleryWith` (Undo: `PutGalleryViewerBack`, `docs/features/undo.md`; lock `gallery-<id>`,
  ≤ 200, no block check on write) + `GetGalleryViewers` (a person private to the owner = masked row, as in
  `GetCollectionViewers`); `gallery_sharing` `/{_locale}/my-galleries/{id}/people`
  (+ `/people/{playerId}/add|remove|allow-profile`; "X won't see it" + Add to my list = `AllowPrivateProfileViewer`
  behind the allow list's members gate - never an unmask). "Shared with you" = `GetPlayerGalleries::sharedWith()`.
  Profile: `GetPlayerProfile::byId()` `has_profile_galleries` EXISTS (viewer inlined, `GalleryAccess`
  via a service closure - circular otherwise) → only then `GetPlayerGalleries::onProfile()` (+1);
  the row `gallery/_profile_row.html.twig` sits inline on the photo row's `{% endif %}` line (Live Component ids hash
  template lines); `player_galleries` has the profile's gates. Their covers/counts = the guest listing's conditions
  (`ProfileGalleriesParityTest`). Prompt: `ResultPhotosPublicSwitch` is the one writer of "Show to others"
  (`SetResultPhotosPublicHandler` uses it); `ShowResultsPhotosToOthers` switches only group (a) of
  `GalleryShareReadiness` (built from `GetGalleryManageItems` states: OnlyYou / others decide / waiting), read by the
  handler itself; `gallery_show_photos` (GET prompt, POST `decision=show|keep` - keep writes nothing); `?prompt=1` on
  `my_gallery` opens it (`autoshow-modal`). Reports: `ReportedContentType::Gallery` + `?proof=` (`GalleryReportProof`);
  ONE matrix `GalleryAccess::mayReport()` / `canView()` (`opensFor()`), checked before the form renders and in the
  handler, read for the reporter (`GetGallery::byIdFor()`); admin `admin_hide_gallery` (`hide=1|0`) →
  `HideGalleryByModerators` / `ShowGalleryAgainByModerators` (`ModerationActionType::GalleryHidden|GalleryShownAgain`);
  `block_by_content` (`/{_locale}/block/gallery/{id}` + proof, the same rule) → `BlockUser`, home. The blocklist page
  shows a private blocked player as a masked row ("Hidden Puzzler" only - no code; `GetUserBlocks` `blocked_is_private`,
  only with galleries or event photos on); "Unblock" goes by the block's own id (`block_id`), never the player's (E3). Never kept in the apps:
  `gallery_sharing`, `gallery_show_photos`; no pull-to-refresh: `gallery_sharing`. Guards: `GallerySharingHandlersTest`,
  `GallerySharingFlowTest`, `ProfileGalleriesParityTest`, the G3 matrix of `GalleryAccessCanaryTest`, cases in the
  Blocklist / PrivateProfile / CopyPhotos / HtmlEscaping canaries, `PlayerProfileQueryBudgetTest`.
- **Community uploads + moderation (E3)**: any signed-in player on the Community tab while the event is public (not
  public: the attach and both handlers refuse with `EventCommunityUploadsClosed`); always open, no secret-puzzle word (Q 3).
  `_upload.html.twig` `kind: 'community'` → `event_photo_attach_community` (token `event_photos_upload_<id>` =
  `AbstractEventResultPhotosVisibilityController::uploadTokenId()`, limiter `event_photo_upload_community` 30/h) → the E2
  flow, path `…/community/<uuid7>.jpg`, cap 50 per player and event (every row) checked again under the lock.
  **Read**: `GetEventPhotos::community()` = finishes + uploads in ONE statement (`sqlUploads()`; `summary()` folds the
  counts in - guest page still event + 2); a viewer's own upload always (hidden or held: no hold mark), others' only shown
  to everybody and with no `user_block` either way (read in SQL for the viewer id given, never `HiddenPlayers`); the team
  (manage mode) all, marked, a blocked or masked uploader credited "A puzzler"; masking nulls id/name/code/avatar/country
  in SQL (`CommunityEventPhoto::isMasked()`), no id in any `data-*` or path. `seenBy(photoId, viewerId)` = the one rule
  for Report and Block. Tile `_community_upload_tile.html.twig`: own viewer with per-item report URL + a ⋯ dropdown
  (Delete for the uploader, Hide / Show again `event_photo_hide|unhide` for the team, Report photo + Block this player
  for the rest, guests → sign in), forms back to the page with `replace`. **Delete** (`DeleteEventPhotoHandler`):
  uploader or admin; a pending report keeps the row as evidence (`removed_by_uploader_at`, gone for everybody) until
  `ResolveContentReportHandler` resolves the last one. **Reports**: `ReportedContentType::EventPhoto` (Official too, via
  the viewer), `ContentReportReason::Privacy` on every report form, admin
  `admin_remove_event_photo` → `RemoveEventPhotoByModerators` (`ModerationActionType::EventPhotoRemoved`, no purge - Q 8).
  `block_by_content` takes `event_photo`. **Notification**: `EventCommunityPhotosAdded`, target
  `notification.target_competition_id` (partial `custom_notification_fk_target_competition_id`), one unread per
  organiser and event, no actor (`EventPhotoNotifications`), its `GetNotifications` branch reuses the participant link's
  event columns, never pushed (`PushComposer` null). Guards: `CommunityEventPhotoHandlersTest`,
  `CommunityEventPhotosControllerTest`, cases in the Blocklist / PrivateProfile / Draft / CopyPhotos / HtmlEscaping
  canaries, `PushComposerTest`.
- **Who sees it, said to the owner** (DESIGN.md "The One Notice Rule"): a quiet line under the title (`_status_line.html.twig`)
  on `gallery/page` (`gallery/_owner_line.html.twig`, with Manage) and on `gallery_sharing/page`; a notice only for what waits
  or does not work: hidden by moderators, the link Paused, the chosen people of a private owner. Then "Confirm your e-mail"
  gives way (`page_notice_first` in the controllers).
