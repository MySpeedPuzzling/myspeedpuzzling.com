---
paths:
  - "src/**/Gallery*"
  - "src/**/EventPhoto*"
  - "src/**/PhotoWall*"
  - "src/**/AlbumItemsSource*"
  - "src/Services/Card/**"
  - "src/Controller/Gallery/**"
  - "src/Controller/PhotoWall/**"
  - "templates/gallery/**"
  - "templates/photo_wall/**"
  - "templates/_share_link_button.html.twig"
  - "tests/**/*Gallery*"
  - "tests/**/*EventPhoto*"
  - "docs/features/galleries.md"
---

# Galleries and event photos

Loaded automatically when you read or edit files of this area. Design of record: `docs/features/galleries.md` (Share my
photos = the photo wall, albums, an event's Official and Community photos; phases G0-G4 / E1-E3 in §10.3, each with its
"As built" section at the end of the doc). Update the doc's "As built" and this file when behaviour changes.

- **Flags (all off in production, on in `.env.test`, no `.env` line)**: `GALLERIES` (`GalleriesFeature`),
  `EVENT_PHOTOS` + `EVENT_COMMUNITY_UPLOADS` (`EventPhotosFeature`; Community needs both). Read through the decision
  classes only (`#[Autowire(param:)]`), never a raw `%env()%` (`docs/features/feature_flags.md`).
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
  (24 h grace; its command + lily cron come with E2). `DeletePlayerHandler` deletes the player's galleries, their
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
  marks a pasted gallery address of ours so too. Entry points (all inline `{% if galleries %}` so flag-off bytes stay equal): own profile photo
  row, own `player_photos`, account menu "My galleries", the Edit profile notice. Never kept in the apps:
  `my_galleries`, `photo_wall`. Guards: `GalleryAccessCanaryTest`, `PhotoWallFlowTest`, `GalleryPagesQueryBudgetTest`,
  `GalleriesFlagOffTest`, gallery cases in the Blocklist / PrivateProfile / CopyPhotos canaries.
