# Galleries: shareable photo walls, albums and event photos

Status: **G0, G1, E1, E2, G2, G3 and E3 built** (2026-12-07/08, "As built" sections at the end); later phases planned, Jan's answers folded in (section 11), revised after three reviews (privacy, architecture, platforms; see "Review log" at the end). This is the design of record; each phase updates it as built. Its basis is Jan's decisions from 2026-12-07, the brainstorm canvas "Galleries that people can share" (claude.ai artifact `XGnSLqT4MoSTQnD5MSiDHF`, artboards `Main`, `ShareCard`, `Album-Web`, `Album-iOS`, `Album-Android`, `New-iOS`) and four research briefs read against `main` at `375332d57` (claims re-checked at `c463385bb`).

The feature extends result photos (`docs/features/result-photos.md`, phases 1-3 built) and changes none of its rules. A result's photos are still shown to others only while the result's "Show to others" switch is on.

Section 11 records Jan's answers to the eleven open questions (asked interactively on 2026-12-07). The body follows them. Three answers differ from the recommendation: Community uploads are **always open with no warning** (Q 3), the 3-gallery cap is **on from day one** with no flag of its own (Q 7), and removed event photos **expire from the caches on their own** (Q 8). One answer is wider than asked: the hold before a reveal covers Official **and** Community uploads, which the team and the uploader see while everybody else does not (Q 11).

---

## 1. Summary and decisions

The feature has three parts. All three share one read model (`GetSharedResultPhotos`), one link mechanism, one preview card and one set of access rules.

- **A. Share my photos.** The player's photo wall (every photo they show to others, today's "See all" grid `player_photos`) can be shared by an unguessable link `/g/{token}` with a preview card drawn on the server (og:image). The player starts from "Share my photos" (on the own photo row and grid, in "My galleries" and on the You page, so a private player can reach it too). They can reset the link or stop sharing at any time.
- **B. Galleries (albums).** A player curates galleries of their **own** finishes. Each gallery has a title, an optional description, a cover, its own order, and a visibility of **Only me / Only people I choose / Anyone with the link / On my profile**. "Add to gallery" works from the photo viewer, from the grid in bulk and from the result. Players get 3 galleries free; members get unlimited, from the day galleries switch on (Q 7).
- **C. Event photos.** Every publicly visible event and edition gets a **Photos** page with two tabs:
  - **Official**: uploaded by the event's organisers and maintainers.
  - **Community**: photos any signed-in player uploads to the event, plus the shared finish photos of the event's results.

  Community photos show at once. The organiser can hide one from the event, and every signed-in player can report one (Q 10).

  While any round of the event still keeps a puzzle's picture back, new uploads of either tab are seen only by the organiser team and the uploader. Nothing on the page tells anyone else that something waits (Q 3, Q 11).

| # | Topic | Decision | Who | Why / note |
|---|---|---|---|---|
| D1 | Scope | A + B + C; collection galleries (D) are not part of it | Jan | D adds little over a gallery called "my Wasgij finishes" |
| D2 | Who creates | Players (A, B) and organisers (C, Official); any signed-in player (C, Community) | Jan | community face of events |
| D3 | Album content | The player's **own** results only (tracker or pair/team member), checked when added **and** when read | Jan | no curation of other people's photos; a player edited out of a team result loses the item for others (3.2) |
| D4 | Consent | One switch per result stays the only consent. Adding private photos to a shared gallery prompts "Show these photos to others?", and the prompt says the switch shows them everywhere, not only in this gallery | Jan | the switch is per result (`result_media.photos_public`) |
| D5 | Private players | May share a gallery or their photo wall by **Anyone with the link**, only after a clear warning that names how many photos go out and says later photos join the link (Q 5: wall and galleries) | Jan | the link is their own consent for their own photos; a private teammate stays masked |
| D6 | Indexing | Every gallery page, event photo page, card and owner page is `noindex` | Jan | the photos belong to the players and can be switched off |
| D7 | Membership | 3 galleries free, unlimited for members, **on from day one**: no flag of its own, the cap is part of galleries whenever `GALLERIES` is on (Q 7). Photo wall sharing and event photos are free. The benefits page is updated in 6 locales in G2. The Notes for Review of the first submission after `GALLERIES` is on in production mention the cap | Jan | `ComparisonLimits` precedent; a lapsed member keeps every gallery but cannot create a new one |
| D8 | Year in puzzles | Not built. The domain keeps a place for galleries defined by a query | Jan | separate later feature |
| D9 | Platforms | Web: `navigator.share` / Copy link. iOS: share via the bridge, native share sheet, sheets. Android: share icon, Sharesheet, full-screen dialog, Back closes overlays first. Share is an in-page button now; the bar Share comes with the next binary, whose prefill keeps a page-specific slot (Q 2) | Jan | see section 6 |
| D10 | UI words | "Gallery" / "galleries" for B (Jan's word, as on the canvas), "Photos" for the event tab, "Share my photos" for A (also as the button label, so it never reads like the profile's own "Share") | plan | the organiser page-section type "Gallery" keeps its name; it lives only in the page editor, with a hint pointing to Photos (Q 6) |
| D11 | Event photo rights | Official = `CompetitionEditVoter::COMPETITION_EDIT` (organisers, maintainers, series/organisation team, admins). **Referees are excluded** | plan | consistent with every other organiser action; referees enter results only |
| D12 | Reports by guests | Every **signed-in** player reports; a guest's "Report" leads to sign-in and names the support e-mail for people without an account (Q 10) | Jan | `report_content` is `IS_AUTHENTICATED_REMEMBERED`; anonymous reports would be spam; Jan said "everybody" |
| D13 | Gallery item | One item = one **result** (a finish). It shows that result's shown photos, cover first (Q 1) | Jan | photo positions are not stable (see 2.3); the canvas tile "1/3" already shows a finish with 3 photos |
| D14 | Store review | The feature flags are **off in production** by default; none turns on between an iOS/Android submission and its approval | plan | `docs/features/mobile-apps/README.md` submission day: "Nothing new that shows players' content to others … is switched on while the review runs" |
| D16 | Before a reveal | Community uploads are open whenever the event is publicly visible, with no warning about secret puzzles (Q 3). While any round of the event keeps a puzzle's picture back, every event upload (Official and Community) is seen only by the organiser team and its uploader, the uploader with no hint; it appears to everybody once nothing is kept back (Q 11) | Jan | "hidden puzzles = no one should find out": a warning or a closed form would itself say that a secret exists |
| D15 | The token | The share token appears only on the share surfaces (`/g/`, the gallery page, the card). Every owner and management route is keyed by the gallery id. Entering "Anyone with the link" issues a new token unless the owner explicitly reuses the old one after a stop | plan | a reset never breaks the owner's pages; a token once shown on the profile is never silently turned into a link |

---

## 2. Domain and data model

### 2.1 Kinds of gallery

| Kind | Stored as | Photos come from | Link |
|---|---|---|---|
| Photo wall (A) | a `gallery` row with `source = photo_wall`, created the first time the player shares (at most one per player) | every result of the player (tracked or as a team member), the `GetSharedResultPhotos::playerResults()` candidates | `/g/{token}` |
| Album (B) | a `gallery` row with `source = album` + `gallery_item` rows | the items (result ids, ordered) | `/g/{token}` |
| Event Official (C) | no gallery row; the event itself | `event_photo` rows with `kind = official` | the event's Photos page URL |
| Event Community (C) | no gallery row | `event_photo` rows with `kind = community` + shared finish photos of results with `pst.competition_id = event` | the event's Photos page URL (`?view=community`) |
| *Year in puzzles (later)* | a `gallery` row with `source = player_year` and its parameters in a later, additive column | a query over the player's results in the year | `/g/{token}` |

Event photos have no gallery row because they belong to the event. Their visibility follows the event's (draft or approved), and their URL is the event's. Only player-owned galleries need a token, a visibility setting and chosen people.

**Future-proof shape.** There is one photo read model: `GetSharedResultPhotos`. In G0 it is parameterised by a visibility fragment (`sqlShownToOthers` for today's grids, `sqlShownInOwnersGallery(owner)` for galleries) and an order, and gains `ofGallery()`, `summaryOfGallery()`, `communityOfCompetition()` and `summaryOfCompetition()` on top of the same `listedPhotos()`. An interface `SpeedPuzzling\Web\Services\Gallery\GalleryPhotoSource` returns only the **candidates CTE** of `puzzle_solving_time` ids for a `GalleryView`; it has two implementations now, `AlbumItemsSource` and `PhotoWallSource` (which uses `playerResults()`, made reusable), picked by `GallerySource`. Sharing, the token, noindex, the card, the viewer and reports do not depend on the source. A later `PlayerYearSource` adds an enum case, a nullable `source_year` column (additive migration) and one class. No column is added now for it.

### 2.2 Entities (migrations are generated, never written by hand)

All ids are `Uuid::uuid7()`. Every entity is plain Doctrine with `#[Immutable]` where it fits, and every repository is a `readonly final` class wrapping `EntityManagerInterface`.

**`Gallery`** (`src/Entity/Gallery.php`, table `gallery`)

| Column | Type | Notes |
|---|---|---|
| `id` | uuid | PK |
| `owner_id` | uuid FK `player` | `ON DELETE CASCADE`, not null |
| `source` | varchar(20), enum `Value\GallerySource` (`album`, `photo_wall`) | `#[Immutable]` |
| `title` | varchar(80) null | required for `album` (validated in the handler), null for `photo_wall` |
| `description` | varchar(500) null | plain text, rendered escaped with `nl2br` |
| `visibility` | varchar(20), enum `Value\GalleryVisibility` (`only_me`, `chosen`, `link`, `profile`) | `photo_wall` is only ever `link` or `only_me` (stopped) |
| `share_token` | varchar(22), unique | `OnlineToken::generate()` at creation; `Immutable::PRIVATE_WRITE_SCOPE`, changed only through `resetLink()` / `changeVisibility()` |
| `link_stopped_at` | datetime null | set when the gallery goes from `link` to `only_me`; kept while it stays `only_me` (a second "Stop sharing"), cleared by any other change and by a reset. Only while it is set may the owner "Use the old link again" (D15) |
| `cover_solving_time_id` | uuid FK `puzzle_solving_time` null | `ON DELETE SET NULL`; null = the first item |
| `link_shared_while_private` | bool, default false | set when a private owner confirms the warning; cleared when visibility leaves `link` |
| `hidden_by_moderators_at` | datetime null | admin "Hide gallery" |
| `created_at`, `updated_at` | datetime | `updated_at` feeds the card version |

- Indexes: `(owner_id, source)`.
- Partial unique index `custom_gallery_one_photo_wall` on `(owner_id) WHERE source = 'photo_wall'`. It is written by hand in the generated migration, mirrored in `tests/bootstrap.php` and registered in `docs/database-indexes.md`. Handlers that create the wall hold a per-owner lock (4.1), so a double tap never reaches the index as a 500.
- Named methods:
  - `rename(title, description, now)`
  - `changeVisibility(GalleryVisibility, bool $privateOwnerConfirmed, ?string $newToken, now)`: entering `link` takes a new token unless the owner reuses the old one while `link_stopped_at` is set
  - `resetLink(token, now)`
  - `pickCover(?PuzzleSolvingTime, now)`
  - `hideByModerators(now)` / `showAgainByModerators(now)`
  - `touch(now)`, which sets `updated_at` when items change

**`GalleryItem`** (table `gallery_item`)

| Column | Type | Notes |
|---|---|---|
| `id` | uuid | PK |
| `gallery_id` | uuid FK `gallery` | `ON DELETE CASCADE` |
| `puzzle_solving_time_id` | uuid FK `puzzle_solving_time` | `ON DELETE CASCADE` |
| `sort` | int | 1..n; appended items take `max + 1` under the gallery lock; a reorder renumbers every row (the owner page posts the full list, ≤ `MAX_ITEMS`) |
| `added_at` | datetime | |

`#[UniqueConstraint(gallery_id, puzzle_solving_time_id)]`, `#[Index(gallery_id, sort)]`, `#[Index(puzzle_solving_time_id)]`. Method `movedToResult(PuzzleSolvingTime)` for the duplicate merge (4.7). The table has no puzzle FK, so `PuzzleMergeForeignKeyCoverageTest` is unaffected.

**`GalleryViewer`** (table `gallery_viewer`) mirrors `CollectionViewer`:
- columns: `owner_id` FK CASCADE, `gallery_id` FK CASCADE (not null), `viewer_id` FK CASCADE, `added_at`;
- `#[UniqueConstraint(gallery_id, viewer_id)]`, `#[Index(viewer_id)]`, `MAX_PER_GALLERY = 200`;
- rows survive a visibility switch, and blocks never delete rows.

**`EventPhoto`** (table `event_photo`)

| Column | Type | Notes |
|---|---|---|
| `id` | uuid | PK |
| `competition_id` | uuid FK `competition` | `ON DELETE CASCADE` (the files are deleted through `DeleteEventPhotoFiles`, see 4.6) |
| `kind` | varchar(20), enum `Value\EventPhotoKind` (`official`, `community`) | `#[Immutable]` |
| `community_uploader_id` | uuid FK `player` null | `ON DELETE CASCADE`; set only for `community`. A community row can never outlive its uploader, even if the explicit delete in 4.7 misses one (the prune in 4.6 then catches the file) |
| `official_uploader_id` | uuid FK `player` null | `ON DELETE SET NULL`; set only for `official` (audit; official photos carry no player credit and survive their uploader) |
| `path` | varchar(255), unique | official `competitions/<competitionId>/photos/<uuid7>.jpg`; community `competitions/<competitionId>/community/<uuid7>.jpg`. **No player id in any path**, so a masked uploader is never identified by an image URL |
| `upload_metadata` | jsonb | `UploadedImageMetadata` (privacy-safe summary) |
| `sort` | int null | official order (organiser drag, renumbered 1..n); community uses `created_at` |
| `rights_confirmed_at` | datetime | when the uploader ticked "I may publish these photos" (4.4); evidence kept with the row |
| `created_at` | datetime | |
| `held_for_reveal` | bool, default false | `#[Immutable]`; set by `RecordEventPhoto` when `EventPhotosHold` is on at upload time (3.3, D16) |
| `hidden_at` | datetime null | organiser "Hide from the event" (community only) |
| `hidden_by_id` | uuid FK `player` null | `ON DELETE SET NULL` |
| `removed_by_uploader_at` | datetime null | the uploader deleted it while a pending report names it: the row is gone for everyone, the object stays until the report is resolved (4.2) |

The constructor takes the kind and the matching uploader, so exactly one uploader column is set. Indexes: `(competition_id, kind, created_at)`, `(community_uploader_id)`, `(official_uploader_id)`. Methods: `hideFromEvent(Player, now)`, `showOnEventAgain()`, `moveTo(int $sort)`, `removedByUploaderPendingReport(now)`.

**`EventHiddenResult`** (table `event_hidden_result`) is the organiser's hide of a shared finish from the event's Community tab:
- columns: `id`, `competition_id` FK CASCADE, `puzzle_solving_time_id` FK CASCADE, `hidden_by_id` FK SET NULL, `hidden_at`;
- unique `(competition_id, puzzle_solving_time_id)`; method `movedToResult(PuzzleSolvingTime)`.

It is keyed by the result, like gallery items (2.3). Hiding never touches the result or its switch.

**`Notification`** gets `target_competition_id`, a ManyToOne `Competition` with `onDelete CASCADE`, for `NotificationType::EventCommunityPhotosAdded` (Q 9), in **E3** (not G0). The column is nearly always NULL, so the generated migration is hand-edited to a partial `custom_notification_fk_target_competition_id … WHERE target_competition_id IS NOT NULL` in place of Doctrine's full `IDX_` (`.claude/rules/database.md` "Foreign keys that are nearly always NULL", precedent `migrations/Version20261118000200.php`), mirrored in `tests/bootstrap.php`. If such a column already exists for another kind, the plan reuses it.

**`ContentReport`**: no schema change. `subject_type` stays varchar(20); `ReportedContentType` gains `Gallery = 'gallery'` (G3) and `EventPhoto = 'event_photo'` (E3). `ContentReportReason` gains `Privacy = 'privacy'` ("Shows me without my consent"), offered on every report form (E3, earlier if convenient).

**`ModerationActionType`** gains `GalleryHidden`, `GalleryShownAgain` (G3) and `EventPhotoRemoved` (E3).

### 2.3 How a gallery references photos

- A gallery stores **result ids** (`gallery_item.puzzle_solving_time_id`) and their order (`sort`). It never stores a photo path or a photo position.
- The reason: photo identity is unstable. `ArrangeResultPhotos` and `TakeResultPhotoOff` move a photo between `puzzle_solving_time.finished_puzzle_photo` and `result_photo`, delete the row of a photo that becomes the cover, and renumber positions. A stored path or position would point at the wrong photo, or at nothing, after a reorder or a moderator removal.
- An item shows the result's current photos that the viewer may see, cover first. They are read live through the `ResultPhotoPaths::sqlColumn('pst')` / `fromJson()` cover+extras shape.
- Deleting a result removes its items through the FK cascade. Removing a photo just shows the result's remaining photos.
- Whether the result is still the owner's is re-checked on every read for others (3.2): editing a pair/team group can take the owner out of a result after it was added.
- The cover is `gallery.cover_solving_time_id`, meaning that result's current cover photo.
- Uploaded event photos have their own table with their own path (2.2), because they belong to no result.
- (Q 1, later if ever) If single-photo picks are wanted, the item gets a nullable `photo_path` "focus" that is used only to order that result's photos first and is ignored when the path no longer exists. It is additive and not in v1.

### 2.4 Value objects and constants

- `Value\GallerySource`, `Value\GalleryVisibility` (with `isShared(): bool`; per the `CollectionVisibility` comment, gates always ask "shared to this viewer", never `=== OnlyMe`), `Value\EventPhotoKind`, `Value\GalleryResolvedBy` (`Token`, `Id`: how the page or handler reached the gallery, see 3.2).
- `Value\GalleryLimits`:
  - `FREE = 3`;
  - `forMembership(bool $member): ?int` (null = unlimited; Q 7: no flag of its own);
  - `MAX_ITEMS = 500`;
  - `TITLE_MAX = 80`, `DESCRIPTION_MAX = 500`.
- `Value\EventPhotoLimits`:
  - `COMMUNITY_PER_PLAYER_PER_EVENT = 50`;
  - `OFFICIAL_PER_EVENT = 500`;
  - `pathForOfficial()`, `pathForCommunity()`, `isEventPhotoPath()` (a prefix guard that matches both kinds and nothing else under `competitions/`).
- `Services\Gallery\GalleryReportProof::of(galleryId, shareToken)`: a short HMAC (`APP_SECRET`) that lets a report reach a `link` gallery by id without carrying the token (4.3). A reset changes it.
- Domain exceptions:
  - `GalleryNotFound` (404, also used for "not yours", blocked, stopped, hidden, unconfirmed private link: one page, 5.4);
  - `GalleryLimitReached($cap)`;
  - `GalleryFull`;
  - `GalleryViewersLimitReached`;
  - `PrivateOwnerMustConfirmLink`;
  - `EventPhotoNotFound`;
  - `EventPhotoLimitReached`;
  - `EventPhotoRejected` (the stored file would keep metadata, 4.2).

---

## 3. Access rules

### 3.1 The services

| Service | Role |
|---|---|
| `Services\Gallery\GalleryAccess` (new, `ResetInterface`, memoised per request) | `canView(GalleryView, GalleryResolvedBy): bool` and `canEdit(...)`. Fails closed. Decides from the one `GetGallery` row with **no further statement** (the chosen `EXISTS` is folded into it). Also `noteSharedGalleryShown()` / `hasShownSharedGallery()` for `SharedGalleryCacheSubscriber` (the `SharedCollectionCacheSubscriber` pattern: a second lock for the pages that list chosen galleries, the profile row and "Shared with you" in `my_galleries`) |
| `ResultPhotosVisibility` (extended, never loosened) | **`sqlShownInOwnersGallery(string $pst, string $puzzle, string $ownerExpr, string $now = ':now')`**: the same as `sqlShownToOthers()` except that the **gallery owner's own** privacy is not checked. The gallery-level gate (3.2) already decided whether this viewer may see the owner. Every *other* member of a pair/team still goes through `PrivateProfileAccess::sqlIsPrivate()`, and `photos_public`, not imported and puzzle not hidden all stay. **`static sqlShownInOwnersGalleryToEveryone(...)`**: the same with every other member's raw `is_private` and nothing that depends on the viewer, for the share card (the `sqlShownToEveryone()` precedent). The existing fragments are untouched, so the canaries that pin them still hold |
| `HiddenPlayers` | gallery level: viewer↔owner blocked either way → `GalleryNotFound`. Item level: `sqlExclude('pst.player_id')` **and** `sqlExcludeTeam('pst.team')`, as `listedPhotos()`. Community uploads: `sqlExclude('ep.community_uploader_id')` for everyone **except the organiser team in manage mode** (3.3) |
| `PrivateProfileAccess` | gallery gate for `chosen` / `profile`; the uploader's credit on Community photos (also for the organiser team) |
| `IsCompetitionPubliclyVisible` | `SQL_CONDITION` in every event photo read; `check()` in controllers |
| `RoundPuzzleReveal::sqlCompetitionKeepsPictureJoin()` | every read of an event's photos (Community finishes, `hasPhotos`; uploads use `EventPhotosHold`, 3.3), with `kept IS NOT TRUE` |
| `CompetitionEditVoter::COMPETITION_EDIT` | Official upload/remove/reorder, Community hide/unhide, result hide |

### 3.2 Who sees a player gallery (album or photo wall)

"Owner" means `gallery.owner_id`. "Blocked" means `user_block` in either direction, by the player or by an admin. The matrix is for a gallery reached **by its token** (`/g/`, the gallery page, the card).

| Visibility → / viewer ↓ | Owner | Chosen person | Other signed-in | Guest with link |
|---|---|---|---|---|
| `only_me` | everything | 404 | 404 | 404 |
| `chosen` | everything | the gallery **if** not blocked either way **and** (owner public **or** viewer on `private_profile_viewer`) | 404 | 404 (the same page, with "If someone shared it with you, sign in") |
| `link` | everything | the gallery unless blocked | the gallery unless blocked | the gallery |
| `profile` | everything | as "other signed-in" | the gallery if the owner's profile is unmasked for them (public, or on the allow list) and not blocked | the gallery if the owner is public |
| any, `hidden_by_moderators_at` set | everything + a banner "Hidden by moderators", no sharing but "Stop sharing" | 404 | 404 | 404 |

Further rules:
- **Reached by id** (`GalleryResolvedBy::Id`: the owner routes, a report): a `link` gallery is visible to its owner and admins only. `chosen` and `profile` follow the matrix. A report of a `link` gallery carries `GalleryReportProof` instead (4.3), so knowing the uuid never opens it and a reset closes it too.
- **One 404 page.** Unknown token, reset token, blocked, `only_me`, `chosen` for a non-chosen viewer, moderator-hidden and an unconfirmed private link all answer the same page "This link doesn't work", status 404, `no-store`. A guest additionally sees "If someone shared it with you, sign in". Nothing of the gallery (title, owner, cover) is shown, so a blocked person cannot tell a block from a reset.
- **Private owner + `link`.** Allowed only with `link_shared_while_private = true`, which is set by the warning's confirm (6.6). If the owner turns private *after* sharing, the link answers 404 until they confirm or stop. The private switch in Edit profile stays one plain action, with one added line when links exist: "N links you share stop working until you confirm them in My galleries". `my_galleries` and the photo wall page show such galleries with a "Paused" badge and Confirm / Stop. The handler for `ChangeProfileVisibility` / `EditProfile` never flips galleries itself.
- **Chosen people and a private owner.** The sharing page warns for each chosen person not on the owner's allow list: "X won't see it: your profile is private and X is not on your list", with "Add to my list" (the existing allow-list action).
- **Photos inside a visible gallery**, for anybody but the owner:
  - `sqlShownInOwnersGallery()`;
  - `pst.suspicious = false`;
  - `pst.player_id IS NOT NULL`;
  - `HiddenPlayers::sqlExclude('pst.player_id')` and `sqlExcludeTeam('pst.team')`;
  - albums only: `ResultPhotosVisibility::sqlEditableBy('pst', ':ownerId')` (D3 re-checked when read).

  **Two owner views, never mixed.** On the token page the owner sees exactly what a guest with the link sees (`sqlShownInOwnersGalleryToEveryone()`), plus the owner bar (5.4). Only the management page `my_gallery` shows every item. There, an item whose photos are not shown to others is greyed, with a badge: "Only you" (tracker, switch off), "The player who added this result decides" (pair/team result tracked by someone else), "Needs verification", "Hidden until the puzzle is revealed" or "No longer your result" (the owner was edited out of the group; Remove).
- **Secret or unboxed puzzles.** The puzzle-level `hide_until` / `hide_image_until` in the future hides the item for others; `sqlShownToOthers()` already checks them. Those dates cover only round puzzles with `hidesEverywhere` (a puzzle that was not public when the round made it secret). A catalogue puzzle that is secret or unboxed in a round is hidden **on that event's pages only** (`CompetitionRoundPuzzle`, `SecretPuzzleHides`), so the event's own Photos page applies `RoundPuzzleReveal::sqlCompetitionKeepsPictureJoin()` (3.3). Albums and the wall follow the existing photo grids (puzzle-level dates, and since 2026-12-29 a running online round without the box picture - `UnboxedRoundPhotosHold`, result-photos.md phase 2; the owner's page then says "Hidden until the puzzle is revealed"), as `player_photos` does.
- **Imported results** (`created_via = event_import`) have no photos and cannot be added.
- **The share card** follows the guest column for access: only `link` galleries, or `profile` galleries of a public owner; any other gallery gets the 404 for the card. Which photos it shows is **independent of the viewer** (`sqlShownInOwnersGalleryToEveryone()`), for the owner and an allow-listed viewer too, so a cached card never carries an owner-only or allow-list-only photo.
- **The photo wall** is `link` or `only_me` (stopped). Its photo set is live: the player's results (`playerResults()`, tracked plus team containment) under `sqlShownInOwnersGallery()`. Every photo the player shows to others later joins the link; the warning and the share page say so (6.6). For a public owner this matches `player_photos`. The existing `player_photos` page keeps its rules, so a private player's grid stays owner-only and empty for them (an owner is never in their own revealed ids); a private owner previews the wall on the photo wall page (`photo_wall`), which shows exactly what a guest with the link sees (`PhotoWallSource` under `sqlShownInOwnersGalleryToEveryone()`), never on `player_photos`.
- **`player_galleries`** (`/player-profile/{playerId}/galleries`) has the profile's gates: a private owner the viewer may not see and a blocked owner answer 404 exactly as `PlayerPhotosController` does, before anything is read.

### 3.3 Event photos

| Viewer | Draft / unapproved event | Public event, Official | Public event, Community |
|---|---|---|---|
| Organiser team (`COMPETITION_EDIT`) | the Photos page works (preview, a banner "Shown once the event is approved"); may upload Official | all + manage; held photos marked "Shown to everybody once every puzzle is revealed" | **manage mode**: every upload including hidden ones and those of a player in a block relation with the viewer, + hide/unhide |
| Uploader of a community photo | `DraftNotVisible` | as everyone | their own photo stays visible to them: a held one with no mark or hint (D16), a hidden one marked |
| Signed-in player | `DraftNotVisible` | all not held (3.3 hold) | uploads not hidden and not held, uploader not blocked either way; finishes as in the next bullets |
| Guest | `DraftNotVisible` | all (held as above) | as signed-in, without upload |

- **Community finishes:**
  - candidates `pst.competition_id = :competitionId AND pst.finished_puzzle_photo IS NOT NULL`;
  - then `GetSharedResultPhotos::listedPhotos()` (`sqlShownToOthers`, not suspicious, `player_id IS NOT NULL`, `HiddenPlayers` - the players the viewer blocked, as on every grid and as 3.1 says; "both ways" is open for Jan, see "As built (E1)");
  - minus the round-picture rule: `RoundPuzzleReveal::sqlCompetitionKeepsPictureJoin('puzzle', ':competitionId', 'rp')` with `rp.kept IS NOT TRUE`, so a finish of a puzzle that a round of **this** event still keeps back (secret before the reveal, unboxed before the first publish) is absent;
  - minus `event_hidden_result`.

  Series-level picks (`competition_id` null) appear in no edition's tab. Imported results are excluded by the rule.
- **Community uploader credit:**
  - a public uploader shows avatar and name;
  - a private uploader the viewer may not see shows the photo credited "A puzzler", with no name, no id and no player link in the DOM, and no id in any image URL (the path carries none, 2.2) (`project_masked_rows_leak_ids`) (Q 4; the upload form tells a private uploader so);
  - a blocked uploader, either way, is excluded, except in the organiser team's manage mode, where the upload is listed credited "A puzzler" with no id so the organiser can still hide it;
  - the organiser team is not an admin: private uploaders are masked for them by the same rule.
- **Official photos** carry no player credit, only the event's name.
- **The hold before a reveal (D16, Q 11).** `Services\EventPhotos\EventPhotosHold` answers one question: does any round of this event still keep a puzzle's picture back (`RoundPuzzleReveal::sqlImageHidden()` true for any of its round puzzles, one EXISTS; secret before the reveal, `Manual`/`Stopwatch` reveal not yet pressed, unboxed before the first publish)? An upload made while it does is stored with `held_for_reveal = true` and is read only for the organiser team and its own uploader **while the hold is still on** (`held_for_reveal AND <hold EXISTS>`), so it appears to everybody the moment nothing is kept back. An upload made with no hold on is never pulled back later, even if a secret round is added afterwards (photos vanishing would itself be a hint). (A held upload that was released, however, is held again when the hold comes back after the reveal - **Jan accepted this on 2026-12-08**: no fix, revisited only if an organiser hits it; Official and Community uploads alike, "As built (E2)" review fixes, "As built (E3)".) Counts, `hasPhotos`, the card and the tab summary for everybody else leave held uploads out. The uploader sees their own held photo as normal, with no mark. The team sees the mark "Shown to everybody once every puzzle is revealed", and the organiser tools line names the round that holds them, with links to Reveal now / Publish results (an event that never reveals would otherwise hold them for ever).
- **Draft rule:** event photo pages throw `DraftNotVisible` before any redirect. The partner-finder precedent orders this check before the edition 301. The team sees a preview, but nothing an organiser uploads is published before the event is approved (`public-page.md` A-F7).
- **Unpublishing** hides the photos automatically, through the same rule. Photos never block Unpublish (`UnpublishBlockers` unchanged).

### 3.4 noindex, caching and the token, everywhere

- **Gallery pages, the owner's pages, the card, the picker, the sharing page and the event Photos pages** all get:
  - `{% block robots %}<meta name="robots" content="noindex, follow">{% endblock %}`, or `noindex, nofollow` on token pages;
  - an `X-Robots-Tag` header.
- **Token pages** (`/g/`, the localised `gallery` page, the card) also get:
  - `Cache-Control: private, no-store` and `NO_AUTO_CACHE_CONTROL_HEADER`, so `AnonymousCacheHeadersSubscriber` cannot make a revoked link edge-cacheable for 60 s;
  - `Referrer-Policy: strict-origin`: the next page (ours or anyone's) never receives the token in `Referer` or `document.referrer`, and POST forms keep their `Origin` header. Not `no-referrer`, because `Origin: null` breaks stateless CSRF on old Safari. **Verify when building** that Symfony's same-origin CSRF check accepts an origin-only `Referer` where `Origin` is missing;
  - empty `canonical` / `hreflang` / `json_ld` blocks, as `compete/page.html.twig` does;
  - `load_analytics` off, so the token never reaches GA.
- **Owner routes carry no token** (D15, 6.1), so they need no redactor pattern and may keep GA.
- **The `OnlineTokenRedactor`** learns `/g/{token}`, every localised `gallery` path (the Japanese one both raw and percent-encoded, `/ja/%E3%82%AE%E3%83%A3%E3%83%A9%E3%83%AA%E3%83%BC/`) and the card path. A unit test pins each.
- **A guest's "Report gallery"** goes to sign-in with `?return=` set to the report URL with `GalleryReportProof`, never to the gallery URL, so the token never reaches the login page or GA.
- **Event Photos pages** may keep the guest `s-maxage=60`. They are public pages, and a hide reaching guests up to 60 s later is acceptable.
- **Out of every sitemap**: `SitemapImagesController` and `SitemapEventsController` are untouched.
- **`robots.txt` is unchanged.** Disallowing `/g/` would stop crawlers seeing the noindex and may block link-preview fetchers. This is an inference and has not been tested.

### 3.5 Image URLs: the honest limit

- Image URLs are not access-controlled. A gallery page serves imgproxy presets (`puzzle_medium` miniatures, `puzzle_large` in the viewer) of paths under `players/<trackerId>/…` (result photos) and `competitions/<id>/…` (event photos, no player id).
- Resetting a link stops the page and the card. A photo URL someone already opened stays valid while the photo exists, and copies stay in the images cache (`proxy_cache_valid 200 365d` per `docs/TODO.md`; production's lily config not re-read here) and at Cloudflare (`immutable`). No purge runs, neither for result photos (`docs/TODO.md`) nor for removed event photos: Jan accepted cache expiry for v1 (Q 8), and "purge by URL on removal" stays a TODO for both.
- Pages use presets only, never `uploaded_asset()` / `/original/`.
- The warning text (6.6) and the privacy policy say this plainly.

---

## 4. Write path

All state changes go through Messenger handlers. Controllers and console commands only dispatch. Handlers validate before they change anything, because an EntityManager is not cleared after a rollback. Repositories persist only. Messages are `readonly final` classes in `src/Message/` with string ids. Every message that checks a cap or appends implements `SerializedByLock` (precedent `AddComparisonSubject`, `lockKey 'comparison-line-up-<player>'`).

### 4.1 Galleries

| Message | Lock | Handler rules |
|---|---|---|
| `CreateGallery(galleryId, ownerId, title, description, visibility, privateOwnerConfirmed, ?resultIds[])` | `gallery-owner-<ownerId>` | `GalleryLimits::forMembership(GetPlayerMembership->byId()->isActive(now))`; counts `source = album` rows; throws `GalleryLimitReached`. Visibility `link` by a private owner requires `privateOwnerConfirmed`. Optional initial items go through the same rules as `AddResultsToGallery`. Token = `OnlineToken::generate()` |
| `EditGallery(galleryId, ownerId, title, description)` | `gallery-<galleryId>` | `GalleryRepository::getOwnedBy()` (throws `GalleryNotFound`) |
| `ChangeGalleryVisibility(galleryId, ownerId, visibility, privateOwnerConfirmed, reuseOldLink)` | `gallery-<galleryId>` | private owner + `link` without confirmation → `PrivateOwnerMustConfirmLink` (the form shows the warning). Entering `link` from any other state issues a new token, unless `reuseOldLink` and `link_stopped_at` is set. Leaving `link` clears `link_shared_while_private`; leaving it for `only_me` sets `link_stopped_at` |
| `DeleteGallery(galleryId, ownerId)` | `gallery-owner-<ownerId>` | delete; items and viewers cascade. Photos are untouched |
| `ResetGalleryLink(galleryId, ownerId)` | `gallery-<galleryId>` | `resetLink(OnlineToken::generate(), now)`, the `RegenerateCompetitionDisplayToken` pattern |
| `AddResultsToGallery(galleryId, ownerId, list<resultId>)` | `gallery-<galleryId>` | each result must be editable by the owner (`ResultPhotosVisibility::sqlEditableBy` semantics: tracker or team member, read in one statement), have a cover photo and not be imported. Results that fail are skipped (the response says how many). Duplicates are skipped. `MAX_ITEMS` → `GalleryFull`. Appends at `max(sort) + 1…` in the order given (newest finish first when it comes from the grid) |
| `RemoveResultFromGallery(galleryId, ownerId, resultId)` | `gallery-<galleryId>` | delete the item; if it was the cover, set cover to null |
| `ReorderGallery(galleryId, ownerId, list<resultId> $order)` | `gallery-<galleryId>` | the full order from the owner page (which lists every item); ids not in the gallery are ignored, items missing from the list keep their relative order at the end; renumbers every `sort` 1..n |
| `PickGalleryCover(galleryId, ownerId, ?resultId)` | `gallery-<galleryId>` | must be an item |
| `ShareGalleryWith(galleryId, ownerId, list<viewerId>)` / `StopSharingGalleryWith(galleryId, ownerId, viewerId)` | `gallery-<galleryId>` | mirror `ShareCollectionWith`: self and duplicates do nothing, `GalleryViewersLimitReached` signals the cap, **no block check on write** (refusing would reveal an admin block) |
| `ShowResultsPhotosToOthers(playerId, galleryId)` | `gallery-<galleryId>` | the "Show these photos to others?" confirm. The handler derives the switchable results itself (`GalleryShareReadiness` group a: items of this gallery tracked by the player with the switch off), never from client ids. It switches them through `ResultPhotosPublicSwitch`, a service extracted from `SetResultPhotosPublicHandler` (tracker-only check, create the `ResultMedia` row, drop a row whose result has no photo) and used by both handlers, so there is one `ResultMedia` writer. At most `MAX_ITEMS` entities, loaded one by one |
| `SharePhotoWall(playerId, privateOwnerConfirmed, reuseOldLink)` | `gallery-owner-<playerId>` | creates the `photo_wall` gallery, or switches it back to `link` (new token unless `reuseOldLink` and `link_stopped_at` is set); the same private-owner rule |
| `StopSharingPhotoWall(playerId)` | `gallery-owner-<playerId>` | visibility `only_me`, `link_stopped_at` = now (the row and token are kept; only an explicit "Use the old link again" revives that link) |
| `ResetPhotoWallLink(playerId)` | `gallery-owner-<playerId>` | as `ResetGalleryLink` |

**The prompt.**
- `GalleryShareReadiness::of(galleryId, ownerId)` is one statement. It counts the items whose photos are not shown to others, split into:
  - (a) tracked by the owner with the switch off → can be switched;
  - (b) team results tracked by someone else → cannot;
  - (c) hidden puzzle or needs verification → wait.
- When a gallery becomes shared, or private results are added to a shared gallery, the response shows a sheet with two keys (the project uses plain `%count%` plurals, and Czech has three forms, so one sentence cannot carry two counts):
  - `gallery.show_photos.title` "Show these photos to others?"
  - `gallery.show_photos.counts` "%count% photos · %finishes% finishes" (two keys in practice: `…photos` and `…finishes`, each with its own plural);
  - `gallery.show_photos.everywhere` "This shows them to others everywhere: your profile, the puzzles' pages and the events' photos. Not only in this gallery.";
  - buttons **Show them** and **Keep them only mine**. (b) and (c) are explained in one line each, never counted.
- "Keep them only mine" leaves the items in the gallery, greyed for the owner and absent for everyone else.
- Every count in every locale is pinned in the style of `OnlinePluralMessagesTest`.

### 4.2 Event photos

| Message | Rules |
|---|---|
| `AddEventPhoto(photoId, competitionId, playerId, kind, stashToken, rightsConfirmed, ?browserMetadataJson)` | `HandledOutsideTransaction` (object storage I/O). Validates first: kind `official` needs `COMPETITION_EDIT`, checked in the controller *and* re-checked here via `GetCompetitionPermissions` / admin; `community` needs the event publicly visible and the per-player cap (always open, 4.5); `rightsConfirmed` must be true. Then `PhotoStash::restore($token, $playerId)` → `FinishedPuzzlePhoto::constraint()` → **always** `ImageOptimizer::toJpeg()` (whatever the input; `optimize()` returns early with metadata kept for a fitting multi-frame file such as an MPO JPEG, and keeps the original on an `ImagickException`) → check the final bytes with `ImageMetadata::isCarriedBy() === false`, else throw `EventPhotoRejected` → `writeStream` to the path → dispatch `RecordEventPhoto` (its own transaction). If that dispatch throws, the handler deletes the object it wrote, then rethrows → `PhotoStash::discard()` |
| `RecordEventPhoto(...)` | `SerializedByLock` on `event-photos-<competitionId>` for **every** kind. Re-checks inside the lock: the cap (per player for community, per event for official), and the event still publicly visible (community). Persists the row (official `sort` = max + 1); for community, records `EventCommunityPhotosAdded` (4.8) |
| `DeleteEventPhoto(photoId, playerId)` | uploader (community) or organiser team (official) or admin. If a pending `content_report` names the photo: `removedByUploaderPendingReport(now)` (gone for everyone, the object kept as evidence until the report is resolved, then deleted by the resolution). Otherwise deletes the row and dispatches `DeleteEventPhotoFiles([$path])` |
| `DeleteEventPhotoFiles(list<path>)` | new **async** message (the `DeleteCompetitionDisplayImages` pattern, routed async so it is consumed after the commit). Its handler keeps only `EventPhotoLimits::isEventPhotoPath()` paths, then calls the `DeleteUnreferencedStoredFiles` service (a service, not a message). No cache purge (Q 8) |
| `ReorderOfficialEventPhotos(competitionId, playerId, list<photoId>)` | organiser team; lock per competition; renumbers 1..n |
| `HideEventPhoto(photoId, playerId)` / `ShowEventPhotoAgain(photoId, playerId)` | organiser team; community only |
| `HideResultFromEventPhotos(competitionId, playerId, resultId)` / `ShowResultInEventPhotosAgain(...)` | organiser team; the result must belong to the event |
| `RemoveEventPhotoByModerators(photoId, adminId, ?reportId)` | admin; deletes the row, writes `moderation_action` (`EventPhotoRemoved`, snapshot path + event + uploader), dispatches `DeleteEventPhotoFiles`, resolves the report if given. Applies also to a row the uploader already removed pending the report |

A daily prune (`PruneEventPhotoFilesHandler`, the `PruneCopyPhotosHandler` pattern with a grace period of a day) deletes objects under the two event-photo prefixes that no row references: the leftovers of a crash between the write and `RecordEventPhoto`, and of any cascade that skipped the explicit clean-up. Its cron runs on lily (added with E2).

### 4.3 Moderation and reports

- **`ReportContent`** gains subjects `gallery` (G3) and `event_photo` (E3), each added together with its route requirement, its `ReportContentHandler::subject()` arm, its `ContentReportFormType` handling and its `GetContentReports` rendering (not earlier, so no exhaustive `match` needs a placeholder arm). Branches:
  - **gallery**: the snapshot is the title, description, owner name and visibility; `reported_player_id` is the owner. Self-report → `ReportedContentNotFound`. The reporter must be able to see the gallery: `chosen` / `profile` by the matrix; a `link` gallery only with a valid `GalleryReportProof` (`?proof=`, rendered on the gallery page), so the uuid alone never opens a report form, and a reset closes it. The form renders nothing of the gallery before that check.
  - **event_photo**: the snapshot is the event name and kind (the uploader's name only in the admin view); `photo_path` is the path; `reported_player_id` is the community uploader, null for official. The reporter must be able to see it (event visibility, the blocked-uploader rule), else `ReportedContentNotFound`.
  - Existing subjects are unchanged; that broader gap is noted in TODO.
- **`ContentReportReason::Privacy`** "Shows me without my consent" is offered on every report form; admins handle it with the same 24 h promise.
- **Album photos** are reported as `type=result` with `?photo=N`. N is computed at render time per viewer item (6.5). The route and controller are unchanged.
- **People without an account** (someone photographed at an event): the guest "Report" page and the event Photos footer name the support e-mail ("Are you in a photo and have no account? Write to …").
- **Block from content.** The ⋯ menu of a gallery and of each Community upload has "Block this player". It POSTs the gallery id or photo id (`block_by_content`); the server finds the player and blocks them without naming them. The blocklist page shows such an entry masked per `PrivateProfileAccess` (verify the blocklist page's masking when building). Needed by App Store 1.2 for a masked uploader or a private owner, who have no profile to block from.
- **`HideGalleryByModerators(galleryId, adminId, ?reportId)`** / **`ShowGalleryAgainByModerators`** handle a gallery's words. There is no deletion: the owner keeps it and can edit the words. A new edit does **not** unhide it; an admin does.
- **Rate limiters** (`config/packages/rate_limiter.php`):
  - `event_photo_upload_community`: 30 per hour per player;
  - `event_photo_upload_official`: 300 per hour per player;
  - `gallery_write`: 300 per hour per player, for add/reorder/visibility spam.

  `photo_upload` (2000/h) remains the outer ceiling.

### 4.4 Upload pipeline reuse for event photos

Browser:
- `image_compression.js` shrinks to 2000 px / JPEG 0.85, never smaller.
- `photo_metadata.js` and `photo_readability.js` run before upload.
- `PhotoUpload` uses `startUrl = photo_upload_start` and a `field` value of `event_official` / `event_community` for telemetry.
- **Rights confirmation**: before a player's first upload to an event, one checkbox: "I may publish these photos, and the people in them know (organisers: participants were told that photos are taken)". Asked once per player per event; every row stores `rights_confirmed_at`.

Attach: as soon as **each** file's PUT finishes, POST the token to the attach route, which dispatches `AddEventPhoto` and discards the token. This is required because `PhotoStash::MAX_PER_PLAYER = 50` evicts the oldest tokens, so an organiser's 200-photo upload must never hold more than a few tokens at once.

The client controller is `event_photos_upload_controller.js`, modelled on `copy_photos_controller.js:445-470`:
- a queue with concurrency 3;
- per-tile progress, Waiting and Retry;
- a summary line "38 of 40 uploaded, 2 failed: Retry";
- the page asks before leaving while the queue runs: a link with the site's own question, a reload or a closed tab with the browser's (`beforeunload`). When the last photo is up while the question is open, it closes and the tapped page opens; when one failed, the page stays; in the apps with the system's box, and pull-to-refresh is off on the page (6.7).

There is no multipart fallback. Without `DIRECT_PHOTO_UPLOADS` the upload button is hidden and replaced with a one-line note.

### 4.5 When Community uploads open (secret puzzles)

Community uploads are **always open** while the event is publicly visible: before, during and after it, with **no warning about secret puzzles** on the form (Q 3, Jan: "hidden puzzles = no one should find out", so a warning or a closed form would itself tell people that something is hidden). There is no `EventPhotosOpen` service and no closed state. Official uploads are open whenever the team wants, also with no secret-puzzle warning.

What protects a reveal is the hold of 3.3 (D16): while any round of the event keeps a puzzle's picture back, each new upload is seen only by the team and its uploader, and it appears to everybody once nothing is kept back. `_organiser_tools.html.twig` shows the team "N photos wait for the reveal of round X" with links to Reveal now / Publish results, so an event that never reveals does not hold them for ever.

### 4.6 Event lifecycle hooks

| Hook | Behaviour |
|---|---|
| `DeleteCompetitionHandler` | collects the `event_photo.path`s before delete (rows cascade); dispatches `DeleteEventPhotoFiles($paths)` next to `DeleteCompetitionDisplayImages` |
| `DuplicateCompetition` | copies **no** photos (Official and Community both stay with the original) |
| `MoveRoundToCompetition` | Community finishes follow `pst.competition_id` by themselves; uploads stay on their event |
| `MoveEventToSeries`, `CreateOrganizationFromSeries` | nothing (rows hang on the competition id) |
| `ConvertCompetitionToSeries` | `keepAsEdition: true`: photos stay on the same competition row (now an edition). `keepAsEdition: false`: **REFUSED while event photos exist** (the organiser deletes them or keeps it as an edition). Classified in `ConvertCompetitionForeignKeyCoverageTest` for `event_photo.competition_id`, `event_hidden_result.competition_id` (E1/E2) and `notification.target_competition_id` (E3) (verify the handler's exact options when building) |
| `UnpublishBlockers` | unchanged (photos never block) |
| `EventUrlRedirectSubscriber::ROUTES` + `EventUrlPath` | add `event_photos` / `edition_photos`, so old slugs 301 |
| `GetStoredFileReferences::referencedAmong()` | gains `event_photo.path` (otherwise clean-ups delete live files) |
| Prune | `PruneEventPhotoFilesHandler` (4.2) |

### 4.7 Account deletion, result deletion, data export

**Player deletion** (`DeletePlayerHandler`):
- Galleries, items and viewers cascade through the owner FK.
- `gallery_viewer` rows naming the deleted player as viewer cascade too.
- **Community uploads are deleted**: the handler reads the player's community `event_photo.path`s, deletes the rows before the player row, and passes the paths in `DeletePlayerStoredFiles::$paths` (that async message already takes explicit paths; its own sweep covers only `players/<id>/`). The `community_uploader_id` CASCADE is the backstop, and the prune catches a missed file.
- **Official photos stay**: `official_uploader_id` becomes null through the FK, and they are stored under `competitions/`.
- `event_hidden_result.hidden_by_id` and `event_photo.hidden_by_id` become null.
- Reports about the player are kept, as today.
- `docs/features/account-deletion.md` "Files in object storage" gets the two lines.

**Results:**
- **Result deletion**: items and hides cascade.
- **Duplicate merge**: `takeOverFrom()` is called only from `KeepDuplicateCopyHandler`. Before it deletes the copies, it loads their `GalleryItem` and `EventHiddenResult` rows through repository methods and moves them with `movedToResult()`; an item is dropped when the kept result is already in that gallery, or when the kept result is not editable by the gallery's owner (D3). A gallery whose cover was a deleted copy gets `pickCover(kept)`. No set-based SQL: a result sits in a handful of galleries at most.
- **Automatic duplicate removal** (`AutoRemoveCertainDuplicateHandler`) and its Undo, and the **graveyard restore**: gallery items and hides of a removed result do not come back (accepted, noted in TODO).
- These go into `SolvingTimeDeletionCoverageTest`.

**Data export:**
- The results export appends **one column at the end**, `galleries`: the titles of the player's galleries holding that result, separated by `; `. The column set is otherwise frozen.
- The library export (multi-sheet) gains two sheets:
  - `galleries`: id, title, description, visibility, created_at, the ordered result ids;
  - `event_photos`: the player's own community uploads (event name, uploaded_at, the `/original/` URL, which is their own file).
- `docs/features/data-export.md` is updated.

### 4.8 Organiser notification (Q 9) (E3)

- `NotificationType::EventCommunityPhotosAdded` targets the competition and carries **no actor** (`actor_player_id` null). So it names no uploader (a private uploader stays unnamed to organisers), and the actor block filter in `GetNotifications` (`sqlExclude('actor.id')`) never drops the row for an organiser in a block relation with one uploader.
- `Services\EventPhotos\EventPhotoNotifications::added()` follows `ParticipantLinkNotifications::requested()`: every `GetCompetitionOrganisers::playerIds()` player except the uploader, **at most one unread per event** (`NotificationRepository::hasUnreadEventCommunityPhotosAdded(playerId, competitionId)`), in-app only, persisted in `RecordEventPhoto`'s transaction under its per-competition lock.
- The row reads "New community photos at {event}" and links to `?view=community`.
- It touches:
  - `Results\PlayerNotification`;
  - a `GetNotifications::forPlayer()` UNION branch (`FROM page notification`);
  - `templates/notifications/_event.html.twig`;
  - `Value\PushCategory::ofNotificationType()` (exhaustive on purpose): mapped to `PushCategory::Events`;
  - `PushComposer::forNotification()` returns null for it: every `Notification` records `NotificationCreated` → `PushOnNotificationCreated`, and a null composition is the only lever for "no push in v1";
  - async handlers check `GetUserBlocks::blockersOf()`.

---

## 5. Read side

### 5.1 Queries (one statement where possible)

| Query | Statements | Notes |
|---|---|---|
| `Query\GetGallery::byToken(token)` / `::byId(id)` | 1 | gallery + owner (name, code, avatar, `is_private`) + `EXISTS` block either way for the viewer + `EXISTS` allow list + `EXISTS` chosen, one row → `Results\GalleryView`. `GalleryAccess::canView()` decides from it with no further statement |
| `GetSharedResultPhotos::ofGallery(GalleryView, GalleryResolvedBy, int $limit, int $offset)` | 1 | the source's candidates CTE → `listedPhotos()` with the gallery fragment (`my_gallery`: every item with a flag `shown_to_others` and the badge reason; the token page: 3.2, for the owner the guest view) → LATERAL photo union (cover position 1, `result_photo` 2-5) → `COUNT(*) OVER ()` for results and `SUM(photo count) OVER ()`. Order: albums `gi.sort`, photo wall `solved_at DESC, tracked_at DESC, id DESC`. Returns `SharedResultPhoto`s so `SharedResultPhotoGroup::group()` and the tiles partial are reused |
| `Query\GetGalleryCardFacts::of(galleryId)` | 1 | viewer-independent (`sqlShownInOwnersGalleryToEveryone()`, no `HiddenPlayers`): the 4 card photos (cover first) + photo/puzzle counts + pieces sum + the owner's locale + `updated_at`. The page computes the card version from it, and the card controller draws only from it |
| `Query\GetPlayerGalleries::ownedBy(ownerId)` | 1 | the owner's list with counts, cover path, visibility, "Paused" state; plus the photo wall row if any |
| `Query\GetPlayerGalleries::sharedWith(viewerId)` | 1 | `chosen` galleries naming the viewer, visible by the matrix ("Shared with you" in `my_galleries`) |
| `Query\GetPlayerGalleries::onProfile(ownerId)` | 1 | `visibility = 'profile'` plus `chosen` galleries naming the viewer, not hidden, counts of photos shown to others; only called when `PlayerProfile::$hasProfileGalleries` (an `EXISTS` folded into the statement `GetPlayerProfile::byId()` already runs, the `artistPages` subselect precedent) |
| `Query\GetGalleryPickerResults::ofOwner(ownerId, ?galleryId, page)` | 1 | the owner's results with a cover, newest first, with `in_gallery` and `shown_to_others` flags, 30 per page |
| `Query\GalleryShareReadiness::of(galleryId, ownerId)` | 1 | the three counts of 4.1 |
| `Query\GetEventPhotos::summary(competitionId)` | 1 | counts of Official, Community uploads and Community finishes for this viewer (with all filters, the round-picture rule included) |
| `Query\GetEventPhotos::official(competitionId, limit, offset)` | 1 | `IsCompetitionPubliclyVisible::SQL_CONDITION` and the hold of 3.3 (both skipped for the team via a parameter) |
| `Query\GetEventPhotos::community(competitionId, limit, offset)` | 1 | `UNION ALL` of uploads (`hidden_at IS NULL`, `removed_by_uploader_at IS NULL` and the hold of 3.3 unless team/uploader, `sqlExclude(community_uploader_id)` unless manage mode, uploader masking columns from `PrivateProfileAccess::sqlIsPrivate`) and finishes (`GetSharedResultPhotos::communityOfCompetition()`, round-picture rule, `NOT EXISTS event_hidden_result`), ordered `taken_at DESC` (upload `created_at` / `solved_at`) |
| `GetCompetitionEvents::byId(id, withPhotos: true)` | +0 | only the event and edition detail controllers pass `withPhotos`; the other ~40 callers pay nothing. Adds `hasPhotos` next to the `hasPageSections` EXISTS: `EXISTS event_photo` (not hidden, not removed, not held) OR `EXISTS` a shown finish (the cheap part: `pst.competition_id = c.id AND finished_puzzle_photo IS NOT NULL AND EXISTS result_media photos_public` and the round-picture rule). The card may show "Photos" on an event whose only finishes are later filtered out for one viewer; the page then shows its empty state. Accepted |

`GetSharedResultPhotos` is parameterised in G0 (2.1), so every grid, gallery and event tab shares one `listedPhotos()` and cannot drift.

### 5.2 Statement budgets (pinned in `tests/Controller/GalleryPagesQueryBudgetTest.php` with measured numbers)

Targets:

| Page | Guest | Signed-in other | Owner |
|---|---|---|---|
| `/g/{token}` redirect | 1 | 1 | 1 |
| `gallery` (album or wall, by token) | 3 (gallery, photos, card facts for the og:image version) | baseline + 3 (chosen included) | baseline + 4 (+ readiness for the owner bar) |
| `my_gallery` (owner page, every item) | — | — | baseline + 3 (gallery, items, readiness) |
| `my_galleries` | — | — | baseline + 2 (owned, shared with you) |
| `photo_wall` | — | — | baseline + 2 |
| `gallery_pick` / `photos_select` | — | — | baseline + 2 |
| `event_photos` | event + 2 (summary, one tab) | baseline + 3 (+ permissions, cached) | — |

- `PlayerProfileQueryBudgetTest`: +0 for a player without profile galleries and +1 with them, with a dated comment.
- `DetailPagesQueryBudgetTest`: +0 (the `hasPhotos` EXISTS).

### 5.3 The preview card

- **Routes:**
  - `gallery_card` `GET /g/{token}/card-{version}.jpg`, locale-free;
  - `event_photos_card` `GET /event-photos-card/{competitionId}-{version}.jpg`.
- **Services** (the drawing infrastructure lands in G0, the gallery and event layouts in G1 and E1):
  - `Services\Card\PhotoCollageCard` draws 1200×630 with Intervention.
  - Layout: left, a collage of square crops of up to 4 photos (cover first): 4 → 2×2; 3 → one large + two small; 2 → two halves; 1 → one square; 0 → the MySpeedPuzzling pattern. Right: the MySpeedPuzzling mark, the title (wrapped to two lines, then ellipsis), "by {display name}" (`PlayerDisplayName::of()`), and "N photos · M puzzles · P pieces".
  - The text is drawn in the **owner's locale** (the person who shares: `player.locale`, English when it is null; `GetGalleryCardFacts` reads it), and the locale is part of the version.
  - It reuses `ResultImageText` (fonts and wrapping, CJK included) and `ResultImageJpeg` (progressive, q88, sRGB, `ImageMetadata::strip()`), with Sentry spans of op `gallery_card`.
  - Photos are loaded the way `GetResultImage` loads a result photo (the same stripped source).
  - `GetGalleryCard::forGallery(GalleryCardFacts)` / `GetEventPhotosCard::forEvent(...)` (event logo + name + dates + "N photos").
- **Version:**
  - `CardVersion::of(...)` = `xxh128` of token, title, owner display name, the owner's locale, the 4 paths, the counts and a `DRAWING = 1` constant;
  - it is put in the URL by the page's `og:image`;
  - a link reset, rename, switch-off or removal changes the URL.
- **Cache:**
  - `CardCache`: local disk like `ResultImageCache`, `KEEP_HOURS = 48`, pruned by the existing `myspeedpuzzling:prune-result-images` command (extended to the new directory);
  - safe to cache because the drawing never depends on the viewer;
  - a cache failure never fails the image.
- **Controller:**
  - runs the guest access rule (3.2);
  - an unknown or stale version is drawn for the current facts and sent `no-cache`;
  - a matching one is `private`, `max-age=min(3600, kept)`, strong ETag, `Last-Modified`, `NO_AUTO_CACHE_CONTROL_HEADER`, `isNotModified()`;
  - `Referrer-Policy: strict-origin`, noindex;
  - it has its own rate limit `gallery_card` (600/min sliding) checked before reading.
- **`base.html.twig`** (G0; the default output is unchanged):
  - new block `twitter_card` (default `summary`; gallery and event photos pages use `summary_large_image`);
  - new `og:image:width/height` meta inside `og_image` overrides.
- **Story size** (1080×1920, "Save card to Photos") is **out of v1** (the iOS canvas shows it; a later phase).
- **The card is not sent to the app share sheets in v1** (6.7): both native share components share either an image or a link, never both. The chat app draws the preview from og:image.

### 5.4 The link

- **`GalleryLinkController`**, `gallery_link`, `GET /g/{token}`:
  - locale-free, on the main firewall (not `stateless`: it needs the viewer for blocks, chosen people and Report);
  - token requirement `[1-9A-HJ-NP-Za-km-z]{22}`;
  - 302 to the localised `gallery` route by `PreferredLocale` (the `CompeteLinkController` pattern; `UserLocaleListener::KEEPS_PLAYER_LOCALE` default);
  - anything the viewer may not see gets the one 404 page (3.2), "This link doesn't work", with `no-store`.
- **`GalleryController`**, `gallery`, the page:

  | Locale | Path |
  |---|---|
  | cs | `/galerie/{token}` |
  | en | `/en/gallery/{token}` |
  | es | `/es/galeria/{token}` |
  | ja | `/ja/ギャラリー/{token}` |
  | fr | `/fr/galerie/{token}` |
  | de | `/de/galerie/{token}` |

  The owner sees the page as a guest with the link does, plus a bar (its count from `GalleryShareReadiness`) "Anyone with the link can open this gallery. 2 photos are only yours and stay out of it." with **Manage** (→ `my_gallery`).
- **The shared URL** is always the short `/g/{token}` (`absolute_url(path('gallery_link', …))`).
- **App Links / Universal Links are out of v1.** `NativeAppLinks::TOKEN_PARAMETERS` accepts lower-case hex only, and a new link needs a new Android binary. Inside the apps a `/g/` link opens in the WebView like any same-site link; a signed-out chosen viewer gets the sign-in modal and returns. TODO.

---

## 6. Pages and UI per platform

Route paths follow the existing six-locale pattern. Translation prefixes:
- `gallery.*` (pages, forms, prompts, warnings, empty states);
- `gallery.card.*`;
- `event_photos.*`;
- `photo_wall.*`;
- `gallery_sharing.*`;
- `membership.benefits.items.galleries.*`;
- `membership.free_forever.items.photo_sharing`;
- `content_report.reason.privacy`;
- `native_chrome.buttons.share` (exists).

Report reasons reuse `content_report.*`.

### 6.1 Routes

Only the first three rows carry the token (D15). Every owner route is keyed by `{galleryId}` and loads through `GalleryRepository::getOwnedBy()`.

| Route | Paths (en; the other 5 mirror `player_photos` / `collection_sharing`) | Method | Controller |
|---|---|---|---|
| `gallery_link` | `/g/{token}` | GET | `Gallery\GalleryLinkController` |
| `gallery` | `/en/gallery/{token}` | GET | `Gallery\GalleryController` |
| `gallery_card`, `event_photos_card` | see 5.3 | GET | `Gallery\GalleryCardController`, `EventPhotos\EventPhotosCardController` |
| `my_galleries` | `/en/my-galleries` (cs `/moje-galerie`) | GET | `Gallery\MyGalleriesController` (own galleries, the photo wall, "Shared with you") |
| `my_gallery` | `/en/my-galleries/{galleryId}` | GET | `Gallery\MyGalleryController` (owner page: every item, arrange, cover, share controls) |
| `player_galleries` | `/en/player-profile/{playerId}/galleries` | GET | `Gallery\PlayerGalleriesController` (profile gates, 3.2) |
| `gallery_new` | `/en/my-galleries/new` | GET+POST (modal-frame, explicit `action:`) | `Gallery\NewGalleryController` |
| `gallery_edit` | `/en/my-galleries/{galleryId}/edit` | GET+POST (modal) | `Gallery\EditGalleryController` |
| `gallery_visibility` | `/en/my-galleries/{galleryId}/visibility` | GET (modal) + POST | `Gallery\GalleryVisibilityController` (private warning, "Use the old link again") |
| `gallery_delete` | `/en/my-galleries/{galleryId}/delete` | POST | `Gallery\DeleteGalleryController` |
| `gallery_reset_link` | `/en/my-galleries/{galleryId}/reset-link` | POST | `Gallery\ResetGalleryLinkController` |
| `gallery_pick` | `/en/my-galleries/{galleryId}/add-photos` | GET | `Gallery\GalleryPickController` (bulk picker for one gallery) |
| `photos_select` | `/en/my-photos/select` | GET | `Gallery\PhotosSelectController` (bulk select from the own grid, then "Add to gallery") |
| `gallery_add_items` | `/en/my-galleries/{galleryId}/add` | POST | `Gallery\AddToGalleryController` |
| `gallery_add_to` | `/en/add-to-gallery/{resultId}` (+ `?results=` from `photos_select`) | GET (modal: list of galleries + New) | `Gallery\AddToGalleryPickerController` |
| `gallery_remove_item` | `/en/my-galleries/{galleryId}/remove/{resultId}` | POST | `Gallery\RemoveFromGalleryController` |
| `gallery_reorder` | `/en/my-galleries/{galleryId}/order` | POST JSON | `Gallery\ReorderGalleryController` |
| `gallery_cover` | `/en/my-galleries/{galleryId}/cover/{resultId}` | POST | `Gallery\PickGalleryCoverController` |
| `gallery_show_photos` | `/en/my-galleries/{galleryId}/show-photos` | GET (modal) + POST | `Gallery\ShowGalleryPhotosController` |
| `gallery_sharing` (+ `_add`, `_remove`) | `/en/who-can-see-gallery/{galleryId}` | GET+POST | `GallerySharing\*Controller` (mirror `collection_sharing`, CSRF `gallery-sharing`) |
| `photo_wall` | `/en/share-my-photos` | GET | `PhotoWall\PhotoWallController` (owner preview of the wall, count, Share / Stop / Reset / Use the old link again) |
| `photo_wall_share` / `_stop` / `_reset_link` | `…/share`, `…/stop`, `…/reset-link` | POST | `PhotoWall\*Controller` |
| `block_by_content` | `/en/block/{type}/{subjectId}` (`gallery\|event_photo`) | POST | `Blocklist\BlockByContentController` |
| `event_photos` | cs `/eventy/{slug}/fotky`, en `/en/events/{slug}/photos`, es `/es/eventos/{slug}/fotos`, ja `/ja/イベント/{slug}/写真`, fr `/fr/evenements/{slug}/photos`, de `/de/veranstaltungen/{slug}/fotos` | GET | `EventPhotos\EventPhotosController` |
| `edition_photos` | `/en/series/{seriesSlug}/{editionSlug}/photos` (+5, mirroring `edition_partners`) | GET | `EventPhotos\EditionPhotosController` (shared `AbstractEventPhotosPageController`, `#[Required]` setters, as `AbstractPartnerFinderPageController`) |
| `event_photo_attach` | `/en/event-photos/{competitionId}/attach` | POST JSON (`X-CSRF-Token`) | `EventPhotos\AttachEventPhotoController` |
| `event_photo_delete` / `_hide` / `_unhide` | `/en/event-photos/photo/{photoId}/…` | POST | `EventPhotos\*Controller` |
| `event_result_photos_hide` / `_unhide` | `/en/event-photos/{competitionId}/result/{resultId}/…` | POST | `EventPhotos\*Controller` |
| `event_photos_order` | `/en/event-photos/{competitionId}/order` | POST JSON | `EventPhotos\ReorderOfficialPhotosController` |
| `admin_hide_gallery`, `admin_remove_event_photo` | `/admin/moderation/gallery/{id}/hide`, `/admin/moderation/event-photo/{id}/remove` | POST, `ADMIN_ACCESS` | `Admin\*Controller` |
| `report_content` | requirement widened to `…\|gallery` (G3) and `…\|event_photo` (E3); `?proof=` for galleries | | existing |

Every state change is a POST; `StateChangingGetRoutesTest` stays green. The single-photo upload attach is POST JSON. Every `?return=` goes through `ReturnUrl::tryFrom()` / `safe_return_url()`.

### 6.2 Templates and states

- `templates/gallery/`:
  - `page.html.twig` (token page): header with title, "by {owner}", description, counts and a Share button (who sees it: 6.7); the owner bar with Manage; the grid via the **`gallery` variant** of `result_photos/_tiles.html.twig`; the footer line "Photos are shown by the players who took them and can be switched off any time.", "Report gallery" and "Block this player".
  - `manage.html.twig` (`my_gallery`): every item, greyed items with badges, drag to arrange, cover, Add photos, Share / visibility, "Shared by link · Stop · Reset link", Delete.
  - `_form.html.twig`: title, description, visibility as four radio rows with hints (canvas `New-iOS`): Only me (no hint); Only people I choose "Players you pick, like a shared collection"; Anyone with the link "Not on your profile, not in search"; On my profile "Shown with your Photos row".
  - `_private_link_warning.html.twig`, `_show_photos_prompt.html.twig`, `_picker_tiles.html.twig`, `_profile_row.html.twig`, `my_galleries.html.twig`, `player_galleries.html.twig`, `link_gone.html.twig`, `_add_to_gallery_modal.html.twig`, `_lapsed_line.html.twig`.
- **The `gallery` variant of the tiles partial.** Today's partial assumes "no masked row, so no player id to hide" and always emits the `puzzle_result_detail` URL and the profile link. The variant emits neither when the result or the credited player is masked for the viewer (a private owner's link gallery seen by a guest, a private teammate), and the alt text then carries no code. `data-*` carry no player id for masked items.
- `templates/gallery_sharing/page.html.twig` reuses the collection picker partials (`ShareGalleryFormType`, TomSelect + favourite chips), plus the "won't see it" line per chosen person (3.2).
- `templates/photo_wall/page.html.twig` (`photo_wall`) and `_share_sheet.html.twig`.
- `templates/event_photos/`:
  - `page.html.twig` (crumbs `event_parts/_crumbs.html.twig`, tabs);
  - `_tabs.html.twig` (`nav nav-pills` + `aria-current`, `?view=official|community`, the `standing.html.twig` precedent, with `data-turbo-action="replace"` under `is_native_app()` so tabs replace each other in the apps);
  - `_upload.html.twig` (rights checkbox, closed reason);
  - `_organiser_tools.html.twig` (closed reason + Reveal now / Publish results links);
  - `_card_link.html.twig` (event page card).
- Shared: `templates/_share_link_button.html.twig`, a generic version of `player/_share_profile_button.html.twig` on `share_link_controller.js` (G0).

**Empty and edge states** (each with its copy in 6 locales and a walk item in its phase):

| State | Owner / team sees | Others see | Phase |
|---|---|---|---|
| empty gallery | "Add photos" → `gallery_pick` | the title, "No photos here yet" | G2 |
| shared gallery whose items are all greyed | the readiness line + "Show them" | the title, "No photos here yet"; the card draws title + pattern | G2/G3 |
| empty `my_galleries` | a first-run explainer (what a gallery is, the 4 visibilities, "New gallery", "Share my photos") | — | G2 |
| `gallery_pick` / `photos_select` with no finish with a photo | "Add a photo to a result first" → own results | — | G2 |
| photo wall with 0 photos shown to others | Share disabled with "None of your photos is shown to others yet" | — | G1 |
| lapsed member at or above the free limit | "5 galleries · free players make up to 3. Your galleries stay as they are" (`_lapsed_line`) | — | G2 |
| Paused link (owner turned private) | "Paused" badge, Confirm / Stop | the one 404 page | G1/G3 |
| event Photos, Official empty | — | the page opens on **Community** (Official opens only when it has photos, or for the team) | E1 |
| uploads held before a reveal (3.3) | the mark "Shown to everybody once every puzzle is revealed" + the organiser tools line | the uploader: their photo as normal; everybody else: nothing of it, no hint | E2/E3 |
| uploader's hidden photo | "Hidden from the event by the organiser. It stays in your uploads." | — | E3 |
| a gallery or tab with only masked/blocked items for this viewer | — | "No photos here yet" | G1/E1 |

### 6.3 Placement

- **Profile** (`player_profile.html.twig`, right under the photo row at lines 170-181, before the tabs):
  - "Galleries · N · See all": a horizontal strip of gallery cards (cover, title, count), shown for `profile` galleries visible to the viewer and `chosen` galleries naming the viewer.
  - The owner additionally sees their own row with "New gallery" and "My galleries". A `chosen` gallery reads "Shared with 3" there and on its cards, "Shared with nobody yet" without anybody; `GalleryOverview::$sharedWith` is null for every other viewer.
  - The owner's photo row gains **"Share my photos"** (→ `photo_wall`) when it has photos (A); the header keeps "Share profile".
  - A private owner's own profile shows the galleries row to themselves, so they can reach and share galleries even though the photo row stays hidden for them today.
- **`my_galleries`**: the photo wall as the first card ("My photos · Shared by link / Not shared"), the player's galleries, and "Shared with you".
- **"You" page** (apps, `native_you`) and **user menu** (web): one entry "My galleries" through the `item()` macro of `_account_menu_items.html.twig` (the one file both include; `NativeAccountMenuParityTest`).
- **`player_photos` (own)**: "Share my photos" (→ `photo_wall`) and "Select" (→ `photos_select`, the grid in bulk selection). Both are plain links, so the page keeps its snapshot class (6.7).
- **Event and edition pages**: a "Photos" card in the main column after `_rounds_timeline` (`event_parts/_photos_card.html.twig`). It shows when `hasPhotos`; it shows with the upload call-to-action "Photos from the event: see them and add yours" only from `date_from` until 30 days after the event's last day. Old events without photos show no card. Its button stands beside the words while they keep 8.5rem, else under them (`.ep-card-main`): on a narrow phone "Veranstaltung" broke inside the word.
- **Organiser ⋯ menu** (`events/_manage_items.html.twig`, the competition block): "Photos", linking to `?view=official` in manage mode. The organiser's "after the event" checklist gains "Add photos from the event".
- **Page editor**: the "Gallery" section form gains a hint "For photos from the event, use Photos" with a link (Q 6).

### 6.4 Add to gallery

- **From the viewer.** `photo_viewer_controller.js` gets per-item values: `data-result-url`, `data-report-url`, `data-add-url` on each item target, falling back to the element values. The ⋯ / ⋮ menu gains "Add to gallery" only when the viewer may edit that result. It opens `gallery_add_to/{resultId}` in `modal-frame`. Share stays out of the viewer menu.
- **From the result** (`puzzle_result/_menu.html.twig`, editable results with a photo): "Add to gallery" behind its ⋯, the same modal.
- **From the grid** (bulk): "Select" on the own `player_photos` and in `my_galleries` opens `photos_select`, a page of the owner's finishes in selection mode (`photo_gallery_select_controller.js`: checkboxes, a sticky bar "N selected · Add to gallery"). It also lists private finishes, marked "Only you". `gallery_pick` is the same page with the target gallery fixed. Both are their own screens, so Back (system, swipe or the browser's) leaves the selection, the native way to cancel it; no overlay marker is needed.
- **The modal:**
  - lists the player's galleries (with a check where the result already is) and "New gallery";
  - at the limit, "New gallery" turns into the lock: "Members have unlimited galleries" (never-member) or the lapsed line, plus a link to membership only behind `sells_membership()` (the web, or an app that sells in-app); otherwise the plain text (Q 7: whenever galleries are on);
  - after adding to a shared gallery, a private result triggers the prompt sheet (4.1).

### 6.5 Viewer per item

- Album and event pages mix results and uploads, so each viewer item carries its own report URL:
  - a result photo: `report_content` `type=result&subjectId={timeId}&photo={N}`, where N is its index in that result's list as rendered;
  - an upload: `type=event_photo&subjectId={photoId}`.
- "Open the result" applies only to result photos whose result is not masked for the viewer.
- Masked uploader items carry no player id in `data-*` or in any URL.

### 6.6 The private-player warning and the share texts (en source; 6 locales)

Gallery, private owner:

> **Your profile is private. Share this gallery by link anyway?**
> Anyone who has the link (also people without an account and people not on your list) will see these **N** photos, your name and your profile picture. They can pass the link on. You can reset the link at any time, and the old one stops working, but a photo someone already saved or opened can stay with them.
> [Share by link] [Cancel]

Photo wall, private owner (`photo_wall.private_warning.*`):

> **Your profile is private. Share your photos by link anyway?**
> Anyone who has the link will see your **N** photos, **and every photo you show to others later**, with your name and your profile picture. … (the rest as above, with a "Preview" link to `photo_wall`)

Photo wall, public owner (`photo_wall.public_note`): "Your photos stay on your profile as they are; this only controls the link. Every photo you show to others later joins it too."

It is shown in a sheet or dialog, never inline, and needs an explicit tap. The confirm POSTs `privateOwnerConfirmed=1`. N is the count a guest with the link would see at that moment (`GetSharedResultPhotos::summaryOfGallery` with the everyone fragment), and the Preview shows the same set.

### 6.7 Per platform

| | Web | iOS app | Android app |
|---|---|---|---|
| Share | a "Share" button in the gallery header → `share_link_controller.js`: `navigator.share({url,title})` where available, else copy + "Link copied" toast | `sendToNative('share','share',{url,title})` → native share sheet with the link (the chat app draws the card from og:image). Entry point: the in-page Share button (Q 2) | the same payload → Android Sharesheet with the link. Entry point: the in-page Share button (Q 2) |
| Bar | n/a | Q 2: an in-page Share button now; the bar Share arrives with the binary whose `NavBarPrefill` keeps a page-specific slot. Shells without `top-bar` always keep the in-page button (`not native_bridge_component('top-bar')`) | same |
| New / Edit gallery | modal-frame modal | sheet, as high as its fields (until 2026-12-24 `data-modal-sheet`; no detents, no drag-to-dismiss exist), visibility as an inset grouped list with a checkmark row, Cancel / Create in the sheet header | **full-screen dialog** (Material 3): a new `data-modal-fullscreen` marker in `dynamic_modal_controller.js` `setLayout()` toggles `.modal-fullscreen` under `is_android()`; a top bar with ×, title and Save, visibility as radio rows; system Back closes it first (`native_overlay_controller.js` already watches `.modal.show`). The native top bar stays above it and tappable (accepted, walked) |
| Warning / prompt | modal | sheet | dialog (non-full-screen alert style) |
| Viewer | lightGallery | swipe down / round × closes | Back closes first (`lg-on`, existing) |
| Grid select | `photos_select` page, checkbox overlay + sticky bar | `photos_select`, visible "Select"-style circular checks, bottom toolbar "Add to gallery" above the iOS 26 glass tab bar inset | `photos_select`, visible checks (long-press also starts selection), contextual bar look in-page; Back leaves the page |
| Reorder | drag (SortableJS as in the result photo form) on `my_gallery` | long-press drag | long-press drag |
| Upload (event) | multi-file input + dropzone | `accept="image/*" multiple` (Photo Library multi-select) | `multiple` (`FileChooserDelegate`) |

**The share flow, by state:**
- **Owner, no link yet** (gallery not `link`, or the wall not shared): Share opens the sharing sheet (visibility, the private warning when needed). After the POST the sheet shows the link with **Share** and **Copy**, so the system share runs from a second, live tap (`navigator.share` needs one; after a round trip Safari refuses it).
- **Owner, link active**: Share opens the system sheet directly. A visible line "Shared by link · Manage" on the page, `my_gallery` and `my_galleries` holds Stop and Reset link.
- **Non-owner**: Share only on `link` galleries and on `profile` galleries of a public owner. Never on `chosen` (a chosen viewer gets no Share).
- **The photo wall** is listed in `my_galleries` as one more link the player shares.

**Native wiring:**
- **App share components** share either an image or a link (iOS `ShareComponent.swift`: `imageUrl` wins over `url`; Android `ShareComponent.kt`: the image branch sends only `EXTRA_STREAM` and returns). So v1 sends `{url, title}` only. Sharing link and card together needs a new binary (iOS `[url, file]`; Android `EXTRA_TEXT` + `EXTRA_STREAM`): TODO next to the story card.
- `NativeSnapshotPolicy`: `player_photos` stays in class B ("as `puzzle_photos`: no form, no Live Component"): it gains only two links, re-audited, with a `NativeSnapshotPolicyTest` note. Nothing else is added to class A or B. `gallery`, `event_photos` and `edition_photos` carry forms and sheets, so they stay default FRESH. `my_gallery`, `gallery_pick`, `photos_select`, `my_galleries`, `photo_wall` and `gallery_sharing` go into `NEVER_KEPT_ROUTES` with reasons (owner editing, selection state).
- `NativePathConfiguration::NO_PULL_TO_REFRESH_EXACT_ROUTES` ("a new typed-form page goes there; iOS 1.3.1 reads only this list"): `event_photos`, `edition_photos` (a pull during an upload throws the queue away), `my_gallery` (arranging), `gallery_pick`, `photos_select`, `gallery_sharing`.
- `NativeTitlesTest`: `native_title` blocks for:

  | Page | Title key |
  |---|---|
  | `gallery` | the gallery title / `photo_wall.native_title` |
  | `my_gallery` | the gallery title |
  | `my_galleries` | `gallery.my.native_title` |
  | `player_galleries` | `gallery.profile.native_title` |
  | `gallery_pick` / `photos_select` | `gallery.pick.native_title` |
  | `photo_wall` | `photo_wall.native_title` |
  | `gallery_sharing` | `gallery_sharing.native_title` |
  | `event_photos` / `edition_photos` | `event_photos.native_title` |

  These go in `ONE_TAP_FURTHER` where they apply.
- No `#[NotInNativeApp]` on gallery controllers; only the membership link sits behind `sells_membership()`. `NativeAppPurchaseCanaryTest` scans the new templates.
- `NativeContractTest`: the `share` contract is unchanged (`{url, title, imageUrl}`; `imageUrl` simply not sent here).
- No new binary is needed for the A/B/C screens in v1; the bar Share (Q 2) waits for one.

---

## 7. Moderation

- **Report surfaces:**
  - each result photo in a gallery or Community tab (`type=result`, `?photo=N`);
  - each upload (`type=event_photo`);
  - each gallery's words (`type=gallery` with `?proof=`, "Report gallery" in the footer and the ⋯ menu).
- **Reasons** include `privacy` "Shows me without my consent" (4.3).
- **Guests** see "Report" leading to sign-in with the report URL as `?return=`, and the support e-mail for people without an account (Q 10).
- **Block from content**: "Block this player" on galleries and uploads (4.3).
- **Organiser hide** (Community uploads and finishes) is not moderation. It hides from the event only, and the photo stays on the player's result and galleries. In manage mode the organiser sees uploads of players in a block relation with them too (3.3).
- **Uploaders** delete their own community photos; while a report is pending the object stays as evidence (4.2).
- **Admin** (`/admin/moderation`, `GetContentReports` extended):
  - `gallery` rows show the title, description, owner and a link, plus "Hide gallery";
  - `event_photo` rows show the photo (preset), event, uploader and kind, plus "Remove photo" → `RemoveEventPhotoByModerators` (deletes the row, writes `ModerationActionType::EventPhotoRemoved`, dispatches `DeleteEventPhotoFiles`);
  - result photos in galleries keep the existing `AdminRemoveResultPhotoController`.
- **Cached copies** (Q 8, Jan: accept cache expiry): removal deletes the stored object, but the images-cache (`proxy_cache_valid 200 365d`, `docs/TODO.md`) and Cloudflare (`immutable`) can keep serving it to someone who has its URL. v1 runs no purge; the docs, `content-reports.md` and the privacy texts say so plainly, and "purge by URL on removal" (`ImageCachePurgeList::publicUrls()` / `nginxCacheFiles()` already build the lists) goes to `docs/TODO.md` for result and event photos together.
- **App Store 1.2 / Play UGC.** The requirements are met by:
  - report on every item;
  - blocking (`HiddenPlayers` hides a blocked player's uploads and galleries; "Block this player" works on masked authors);
  - organiser hide;
  - admin removal within 24 h (existing support e-mail);
  - the existing contact.

  Update `docs/features/mobile-apps/store/privacy-answers.md` row P3 (photos now also uploaded to events and shared by link) and the Notes for Review (the 3-gallery cap, Q 7).
- **Privacy policy and terms** ("Photos you upload", the V2 texts, which are **in force on production since 2026-12-03** via `LEGAL_TEXTS_V2`; 6 locales) get lines for:
  - galleries and their four visibilities;
  - link sharing (anyone with the link; reset; copies already opened);
  - event photos (Official by organisers; Community visible to everyone; organisers can hide; uploads deleted with the account, Official photos stay with the event; the uploader confirms they may publish the photos; people in a photo can ask for removal, also without an account).

  Galleries (G1-G3) do not wait for these texts, as with result photos. **E2 and E3 ship only once the event-photo lines are in the texts in force.**

  **In the V2 texts since 2026-12-08** (Jan approved the lines that day, PR "Legal texts: galleries and event photos"; 6 locales): privacy section 21 "Event photos" bullet (Official / Community, the uploader's confirmation, metadata removed, "A puzzler" for a masked uploader, held while a puzzle is secret, organiser removal and hide, report, removal on request without an account); section 23 "Photos you upload" (gallery report + block + moderators' hide, a paragraph on the photo link and galleries - four visibilities, pairs/teams, links without an account, the private-profile warning, stop/reset, chosen people under "Shared with you", noindex - and one on event photos and removal - cached copies, a deleted Community photo kept while its report is reviewed); section 16 (Official photos stay with the event, Community uploads deleted with the account) and the ungated `data_deletion.content` (Official photos stay); section 19 (photos from an event); section 23's legal basis (Art. 6(1)(b)); Terms "Organising events" and "Your content". The policy quotes the masked uploader exactly as the Community tab shows it, `event_photos.community.by_puzzler` (en "A puzzler", cs "Puzzler", de "Ein Puzzler", es "Un puzzler", fr "Un puzzleur", ja "パズラー") - a change of that key changes the policy too.

---

## 8. Membership, flags

- **Limits:**
  - `GalleryLimits::FREE = 3` albums; the photo wall does not count;
  - members get unlimited;
  - when a membership ends: every gallery stays, keeps its visibility and can be edited and filled; only `CreateGallery` refuses while the count is at or above 3 (the `ComparisonLimits` / `AddComparisonSubjectHandler` rule); `my_galleries` shows the lapsed line (6.2), the `badges.shelf.explainer.lapsed` precedent;
  - the cap is on from day one wherever galleries are on (Q 7), the same on every platform (never gated on the app user agent).
- **Benefits** (`templates/membership/_benefits.html.twig`, group `yours`), **in G2 with the cap**: new item `galleries`, with texts in all 6 locales:
  - `membership.benefits.items.galleries.title` "Unlimited galleries";
  - `.text` "Instead of 3, make as many galleries of your finishes as you like";
  - `.short` "Unlimited galleries";
  - `url: path('my_galleries')`, `new: true`.

  It rendered only while `GALLERIES` was on (never list a benefit that is not live right now); since the flags were
  removed (2026-12-08) it always renders (`MembershipBenefitsTemplateTest`).
- **Free-for-everyone list:** `membership.free_forever.items.photo_sharing` "Share your photos and event galleries". It is hardcoded in `membership.html.twig:253`, `membership/native.html.twig:123` and `membership/native_store.html.twig:175`, and all three are edited (G1).
- **Flags removed 2026-12-08** (Jan: galleries and event photos ship for everybody). `GALLERIES`, `EVENT_PHOTOS` and
  `EVENT_COMMUNITY_UPLOADS`, their decision classes, parameters and Twig globals are gone - no gate is left
  (`docs/features/feature_flags.md` "Retired"); Community uploads still need a publicly visible event. The plan below
  is history.
- **Feature flags (until 2026-12-08)** (`docs/features/feature_flags.md` entries: Feature / Flag / Default / Gated files / Remove when). Code default **`0`** (the parameter default `env(...)` with no `.env` line, the `LEGAL_TEXTS_V2` precedent, so production without the variable stays off); `.env.test` sets `1`; dev turns them on in its local environment (`.env.local` or the compose environment, settle when building); production is switched on by Jan (lily), and **never between a store submission and its approval** (D14; added to the submission-day checklist in `docs/features/mobile-apps/README.md`):

  | Flag | Gates | Twig global |
  |---|---|---|
  | `GALLERIES` | albums, photo wall sharing, `/g/`, the card | `galleries` |
  | `EVENT_PHOTOS` | the event Photos card and pages, Official uploads | `event_photos` |
  | `EVENT_COMMUNITY_UPLOADS` | Community uploads only (a UGC brake that keeps finishes and Official) | not needed |

  Each is wired as `config/services.php` param + bind, with one decision class (`Services\Gallery\GalleriesFeature::isEnabled()`, `Services\EventPhotos\EventPhotosFeature`). "Remove when": three months after it is on in production with no incident.

---

## 9. Tests

**Handler tests** (`tests/MessageHandler/…`, `KernelTestCase`, dispatched through the bus, asserted through read queries; fixtures `PLAYER_REGULAR` free, `PLAYER_WITH_STRIPE` member, `PLAYER_PRIVATE`, `PLAYER_ADMIN`):
- `CreateGalleryHandlerTest`:
  - free fourth refused (cap on);
  - member unlimited;
  - lapsed member keeps 5 and is refused the 6th;
  - private `link` without confirmation refused;
  - two creates under the lock never pass the cap.
- `AddResultsToGalleryHandlerTest`:
  - foreign result skipped;
  - imported skipped;
  - no cover skipped;
  - team member allowed;
  - duplicate;
  - `MAX_ITEMS`.
- `RemoveResultFromGallery…`, `ReorderGalleryHandlerTest` (renumbers 1..n, missing ids kept at the end), `PickGalleryCover…`.
- `ChangeGalleryVisibilityHandlerTest` (entering `link` issues a new token; `profile` → `link` never keeps the old one; reuse only after a stop), `ResetGalleryLinkHandlerTest` (the old token is gone).
- `ShareGalleryWithHandlerTest` (cap, self, no block check).
- `ShowResultsPhotosToOthersHandlerTest` (only group a of this gallery, tracker only, others untouched, client ids ignored; the extracted `ResultPhotosPublicSwitch` keeps `SetResultPhotosPublicHandlerTest` green).
- Photo wall: `SharePhotoWall…` (double dispatch → one row), `StopSharing…`, `ResetPhotoWallLink…`, reuse of the old link.
- `AddEventPhotoHandlerTest`:
  - official needs edit;
  - community always accepted (before, during and after the event; no closed state);
  - `EventPhotosHold`: held while a puzzle is kept back (secret before the reveal, manual reveal not pressed, unboxed unpublished), for Official and Community alike; the uploader and the team see the photo, a stranger, a guest and another participant do not (counts, `hasPhotos` and the card included); released at the reveal / first publish; the uploader's view carries no hint (no mark, no count difference text);
  - draft refused for community;
  - per-player cap;
  - rights not confirmed refused;
  - JPEG with GPS, an MPO-like multi-frame JPEG, HEIC and animated WebP: every stored file is a single-frame JPEG without metadata, or the upload is refused;
  - a failing `RecordEventPhoto` deletes the written object;
  - stash token discarded.
- `RecordEventPhotoHandlerTest` (cap re-checked under the lock).
- `DeleteEventPhoto…` (pending report keeps the object), `DeleteEventPhotoFilesHandlerTest` (prefix filter), `PruneEventPhotoFilesHandlerTest`, `Hide/ShowEventPhoto…`, `HideResultFromEventPhotos…`, `RemoveEventPhotoByModerators…` (row + `moderation_action` + files message).
- `HideGalleryByModerators…`, `BlockByContent…` (blocks the right player, reveals nothing).
- `ReportContentHandlerTest` cases for `gallery` / `event_photo` (self-report, invisible subject, `link` gallery by id without proof refused, after reset refused).
- `DeletePlayerHandlerTest` (galleries gone, community rows and their paths in `DeletePlayerStoredFiles`, official kept with null uploader).
- `DeleteCompetitionHandlerTest` (event photo files queued).
- `KeepDuplicateCopyHandlerTest`: items and hides move, a duplicate item is dropped, the cover follows.
- D3 on read: the owner is edited out of a team result and the item disappears from the link (and shows "No longer your result" to the owner).
- E3: one unread notification per event under concurrent uploads; no actor; `PushComposer` returns null.

**Controller tests:**
- `GalleryControllerTest`: the 3.2 matrix, with a positive control per negative; the same 404 body for unknown, reset, blocked, `only_me` and hidden.
- `GalleryLinkControllerTest` (redirect, unknown token 404 `no-store`).
- `GalleryCardControllerTest` (version, 404 for chosen/only_me, ETag; the card URL and bytes are the same for owner, allow-listed viewer and guest; an owner's switched-off item is not on it).
- `MyGalleryControllerTest` (owner only by id; another player 404).
- `PlayerGalleriesControllerTest` (private and blocked owners 404).
- `EventPhotosControllerTest` (draft → `DraftNotVisible` for guest and non-team; team preview; edition redirect; tabs; default tab Community when Official is empty).
- `AttachEventPhotoControllerTest`.
- The headers test: `X-Robots-Tag`, `private, no-store` and `Referrer-Policy: strict-origin` on token pages, no GA, empty canonical.
- `OnlineTokenRedactorTest`: every token path, the encoded Japanese one included.
- `StateChangingGetRoutesTest` (new POSTs).
- `NativeTitlesTest`, `NativeSnapshotPolicyTest` and `NativePathConfigurationTest` entries.
- `NativeAccountMenuParityTest` stays green with the new item.

**Canaries to extend (by name):**
- `BlocklistCanaryTest`:
  - `providePlayerListingPages()` adds a gallery link page, `event_photos?view=community` (a blocked uploader and a blocked finisher) and `player_galleries`;
  - new `testABlockedPlayersGalleryIsNotFoundForTheBlocker()` covers both directions.
- `PrivateProfileCanaryTest`:
  - a private owner's `profile` gallery visible to the allow list only;
  - a private owner's `link` gallery visible to anyone **only** after confirmation;
  - a private teammate's pair result inside a public owner's gallery hidden from strangers;
  - a masked Community uploader whose id is nowhere in the HTML, **image URLs included**, also in the organiser team's manage mode;
  - `player_galleries` and the gallery page added to `testHerIdIsNowhereForStrangers()`.
- `DraftCanaryTest`: `event_photos` / `edition_photos` / `event_photos_card` of a draft and an unapproved event, for a guest and a non-team player.
- `TrackerlessTimeCanaryTest`: an imported result of the event never appears in Community.
- `SharedCollectionCanaryTest` pattern → **new `GalleryAccessCanaryTest`**:
  - cast OWNER / CHOSEN / STRANGER;
  - guest, stranger, chosen, chosen-but-blocked both ways, private owner with and without allow list;
  - chosen row after a switch to `only_me`;
  - reset link → 404;
  - `link` gallery by id (report) without proof → 404;
  - moderator-hidden;
  - `no-store` on every view; the shared-gallery cache lock on the profile row and "Shared with you".
- `CopyPhotosPrivacyCanaryTest`: `provideViewers()` adds gallery and event photo pages (no `private/copies` keys).
- `HtmlEscapingCanaryTest`: gallery title and description (a `<script>` title on page, card alt, modal, profile row, report e-mail).
- `SecretPuzzleRouteCanaryTest` / `ImageEstimateSecretPuzzleCanaryTest`: a result on a hidden puzzle inside a shared gallery and in Community is absent for others; **a catalogue puzzle that is secret in a round (before the reveal) and an unboxed round before its first publish are absent from that event's Community tab, `hasPhotos` and the event card**.
- `NativeAppPurchaseCanaryTest`: the new templates (lock link only behind `sells_membership()`).

**Coverage classifications:**
- `BlocklistQueryCoverageTest`, `PrivateProfileQueryCoverageTest` (each new reader with its reason; `sqlShownInOwnersGallery` and the static card fragment documented), `SuspiciousTimeQueryCoverageTest`, `TrackerlessTimeQueryCoverageTest`, `SolvingTimeReadersAreClassifiedTest`, `DraftVisibilityCoverageTest`, `SeriesPickQueryCoverageTest` (community reads `competition_id` only: classified "edition only, series-level picks excluded on purpose").
- `ConvertCompetitionForeignKeyCoverageTest`, `SolvingTimeDeletionCoverageTest`, `CopyPhotosCoverageTest`.
- `SqlCreatedIdsCoverageTest`, `SystemClockCoverageTest`.

**Budgets:**
- new `GalleryPagesQueryBudgetTest`;
- `PlayerProfileQueryBudgetTest` and `DetailPagesQueryBudgetTest` updated with dated comments.

**JS harness tests** (`tests/*-harness.mjs` + `*ScriptTest.php`):
- `photo-gallery-select-harness.mjs`: select, count, the bar, the add URL carries the ids.
- `photo-gallery-order-harness.mjs`: reorder posts the full order and rolls back on failure.
- `event-photos-upload-harness.mjs`: queue of 3, attach + discard per file, retry, never more than 3 tokens held, leave warning while running.
- `event-photos-order-harness.mjs`: an order that is not saved puts the photos back, on a touch screen too.
- `photo-viewer-items-harness.mjs`: per-item report, open and add URLs, no player id for masked items.
- `share-link-harness.mjs`: native → `navigator.share` → clipboard order; the native payload has no `imageUrl`; the two-tap flow after a POST.

---

## 10. Delivery

### 10.1 Rules for every phase

- Generate migrations with `doctrine:migrations:diff` against a `*_migcheck` scratch DB built from committed migrations (`project_migration_diff_local_drift`). Read them line by line; they are purely additive for the blue-green deploy. Hand-written `custom_*` indexes only, mirrored in `tests/bootstrap.php` and `docs/database-indexes.md`.
- Never run `doctrine:migrations:migrate` on the dev DB; test DBs are built by the bootstrap.
- All state changes go through handlers, repositories never flush, controllers are single-action, and `ClockInterface` is used everywhere.
- All 6 locales before a PR (the `missing-translations` skill). Every new surface is in its canaries in the same PR.
- Quality gates per PR: phpstan, cs-fix, paratest, `doctrine:schema:validate`, `cache:warmup`.
- **Store review**: the flags stay off in production until Jan switches them on, never during a review window (D14).
- Feature summary goes in a **new** `.claude/rules/features/galleries.md`:
  - `paths:` covering `src/**/Gallery*`, `src/**/EventPhoto*`, `src/**/PhotoWall*`, `templates/gallery*/**`, `templates/event_photos/**`, `templates/photo_wall/**`, `assets/controllers/photo_gallery_*`, `assets/controllers/event_photos_*`, `docs/features/galleries.md` (the `photo_gallery_` prefix avoids the existing lightGallery `assets/controllers/gallery_controller.js` of page sections);
  - plus a row in the CLAUDE.md table;
  - plus a row in `.claude/rules/queries.md`: "A shared gallery shows only to its owner, the people chosen, anyone with the current link, or the profile's audience (`GalleryAccess`, `GalleryAccessCanaryTest`)", next to the shared-collection row.

  `results.md`, `events.md` and `mobile-apps.md` are at their 35,000-character cap, so they get at most a one-line pointer each, and only if a line can be trimmed.
- Each phase appends its "As built" section to this doc and its loose ends to `docs/TODO.md`.

### 10.2 Hot files (serialise edits; the orchestrator rebases in this order)

`GetSharedResultPhotos`, `ResultPhotosVisibility`, `GetStoredFileReferences`, `ReportedContentType` + `ReportContentController` route requirement + `ReportContentHandler` + `ContentReportFormType` + `ContentReportReason` + `GetContentReports`, `ModerationActionType`, `NotificationType` + `PushCategory` + `PushComposer` + `GetNotifications`, `NativeSnapshotPolicy` + `NativeTitlesTest`, `NativePathConfiguration`, `templates/native/_nav_buttons.html.twig`, `templates/_account_menu_items.html.twig`, `photo_viewer_controller.js`, `dynamic_modal_controller.js`, `messages.*.yml` (each phase appends its own prefix block at a fixed anchor: `gallery:`, `photo_wall:`, `event_photos:`), the canary and coverage tests, `ConvertCompetitionForeignKeyCoverageTest`, `DeleteCompetitionHandler`, `DeletePlayerHandler`, `KeepDuplicateCopyHandler`, `SetResultPhotosPublicHandler`, `GetCompetitionEvents`, `GetPlayerProfile`, `config/services.php`, `config/packages/twig.php`, `.env*`, `config/packages/rate_limiter.php`, `base.html.twig`, `player_profile.html.twig`, `templates/membership/*`, `.claude/rules/queries.md`, `docs/features/mobile-apps/README.md`.

### 10.3 Phases

**G0: Foundation** (one PR; blocks everything)
- **Scope:**
  - all entities of 2.2 except the notification column, one generated migration;
  - enums and value objects of 2.4 (without the report and notification cases);
  - repositories;
  - `GalleryAccess` (+ `SharedGalleryCacheSubscriber`);
  - `ResultPhotosVisibility::sqlShownInOwnersGallery()` and `sqlShownInOwnersGalleryToEveryone()` with unit tests;
  - `GetSharedResultPhotos` parameterised (visibility fragment, order) with `ofGallery()` / `summaryOfGallery()` / `communityOfCompetition()` / `summaryOfCompetition()`; `GalleryPhotoSource` + `AlbumItemsSource` + `PhotoWallSource` as candidate CTEs; the existing grids' output unchanged;
  - `GetStoredFileReferences` + `event_photo.path`; `DeleteEventPhotoFiles` message + handler; `PruneEventPhotoFilesHandler` (cron added with E2);
  - `DeleteCompetitionHandler` file clean-up, `DeletePlayerHandler` rules, `KeepDuplicateCopyHandler` moves;
  - FK coverage classifications;
  - the three feature flags (code default `0` with no `.env` line, on in tests; nothing reads them yet besides the decision classes);
  - `OnlineTokenRedactor` patterns;
  - the card infrastructure: `PhotoCollageCard`, `CardCache`, `CardVersion`, the prune extension, with unit tests (no route yet);
  - `base.html.twig` `twitter_card` block + og size meta (default output unchanged);
  - `templates/_share_link_button.html.twig` on `share_link_controller.js` (the payload without `imageUrl`);
  - the rule file + CLAUDE.md row + `queries.md` row + this doc.
- **Acceptance:**
  - `doctrine:schema:validate` green;
  - the migration is additive;
  - every coverage test green with reasons;
  - `GalleryAccess` unit tests cover the 3.2 matrix (both resolutions) on hand-built rows;
  - every existing page renders byte-identical HTML (photo grids, `base.html.twig` defaults).
- **Browser walk:** none (no UI). Check that `/en/player-profile/<id>/photos` still renders the same grid.

After G0, two lanes run in parallel worktrees. Both depend only on G0.

**Lane G (players):**

**G1: Share my photos** (A)
- **Scope:**
  - `SharePhotoWall` / `Stop` / `Reset` handlers and controllers; `photo_wall` owner page (the preview is the guest view, so a private player sees exactly what goes out);
  - `/g/{token}` + `gallery` page for `photo_wall`; the one 404 page;
  - `GetSharedResultPhotos::ofGallery` for the wall source;
  - the gallery card (`GetGalleryCardFacts`, `GetGalleryCard`, controller);
  - "Share my photos" on own `player_photos` and on the profile photo row; `my_galleries` (the wall card only) and the "My galleries" menu/You entry;
  - private warning (with N and "every photo you show to others later"), public note, Paused state;
  - the in-page Share with the two-tap flow (the bar Share waits for the next binary, Q 2);
  - headers (3.4);
  - budget test;
  - canaries (Blocklist, PrivateProfile, GalleryAccess, CopyPhotos, SecretPuzzle);
  - `free_forever.items.photo_sharing` (3 templates).
- **Acceptance:**
  - the link opens for a guest;
  - a reset makes the old link 404 with `no-store`; a stop + share again gives a new link unless "Use the old link again" is chosen;
  - a private owner can share only after the warning, reached from `my_galleries` / You;
  - the card is the same for every viewer and changes URL after a switch-off;
  - noindex header and meta present; `strict-origin`; no GA on token pages.
- **Browser walk:**
  - web: Chrome desktop share → copy toast; Safari iOS `navigator.share` on the first share (two taps) and on an existing link (one tap);
  - paste the link into a chat preview checker (or `curl` as a bot UA against dev) → card; a long Japanese / German owner name on the card;
  - iOS Simulator and Android emulator `msp_pixel`: the share sheet carries the `/g/` link; pasting it into Messages / WhatsApp shows the card;
  - an older shell without `top-bar`: the in-page Share is there;
  - private profile flow from the You page; turning private with a live link (notice, Paused); reset link.

**G2: Galleries core** (B, depends on G1 for the page shell)
- **Scope:**
  - create/edit/delete/add/remove/reorder/cover handlers + controllers (by gallery id, with locks);
  - `my_gallery` owner page (every item, arrange, cover), `my_galleries` (own galleries), `gallery_new`/`_edit`/`_visibility` modals (iOS sheet, Android full-screen dialog via `data-modal-fullscreen`);
  - `gallery_pick` and `photos_select`;
  - "Add to gallery" from viewer (per-item values), result and grid select;
  - `my_gallery` with greyed items + badges, D3 on read;
  - the `gallery` tiles variant;
  - `GalleryLimits` with the 3 / unlimited rule (on from day one, Q 7), lock texts (never-member, lapsed; link behind `sells_membership()`);
  - **the benefits item `galleries`** (6 locales, the templates that render `_benefits`), shown while `GALLERIES` is on; `NativeAppPurchaseCanaryTest` on the lock;
  - visibility `only_me` and `link` only (chosen/profile hidden until G3);
  - the empty states of 6.2 for G2;
  - JS harnesses (select, order, viewer items);
  - `HtmlEscapingCanaryTest`.
- **Acceptance:**
  - a free player's 4th gallery refused with the lock; a member's allowed;
  - a lapsed member keeps theirs and sees the lapsed line;
  - reorder survives reload;
  - deleting a result removes its item;
  - a moderator photo removal leaves the item with its other photos;
  - the owner edited out of a team result: the item disappears for others.
- **Browser walk:**
  - create, add 12 from `photos_select`, reorder, pick cover, share by link, open as guest;
  - a lapsed member account; an empty gallery; an empty `my_galleries`;
  - on iOS: sheet (keyboard over the title field), drag, the select toolbar above the glass tab bar, swipe back with a sheet open;
  - on Android: full-screen dialog (keyboard), Back closes the dialog first, then leaves `photos_select`; the viewer;
  - pull-to-refresh is off on `my_gallery` and `photos_select`.

**G3: Sharing to chosen people, profile, prompt, reports** (B, depends on G2)
- **Scope:**
  - `chosen` (+ `gallery_sharing` pages with the "won't see it" line, `GalleryViewer` writes, "Shared with you" in `my_galleries`);
  - `profile` (+ profile row incl. chosen galleries for chosen viewers, `player_galleries` with the profile gates, `hasProfileGalleries` EXISTS in `GetPlayerProfile`, profile budget comment);
  - `ShowResultsPhotosToOthers` (via `ResultPhotosPublicSwitch`) + prompt sheet + `GalleryShareReadiness`;
  - `ReportedContentType::Gallery` + route requirement + `ReportContentHandler` `gallery` branch with `GalleryReportProof` + "Report gallery" + admin hide + `GetContentReports` + `ModerationActionType` gallery cases;
  - "Block this player" for galleries (`block_by_content`);
  - privacy policy lines (galleries);
  - `content-reports.md`, `privacy-answers.md`.
- **Acceptance:** the full `GalleryAccessCanaryTest` matrix; the prompt switches only tracked results of this gallery; the report lands in admin and refuses an id without proof; a hidden gallery 404s for others and shows a banner to the owner.
- **Browser walk:**
  - choose a friend, sign in as them, find it in "Shared with you" and on the owner's profile;
  - a private owner choosing someone not on the list (the warning, "Add to my list");
  - a chosen viewer opening the link signed out inside the app (login modal, then return);
  - block → 404;
  - profile row on public and private owners;
  - prompt with 2 private + 1 teammate-tracked result;
  - report as another player; hide as admin.

**Lane E (events):**

**E1: Event Photos page with Community finishes** (depends on G0)
- **Scope:**
  - `event_photos` / `edition_photos` (abstract base, `DraftNotVisible`, noindex, crumbs);
  - `GetEventPhotos` (finishes only yet) on `communityOfCompetition()` with the round-picture rule;
  - tabs (`replace` in the apps; Community opens when Official is empty; Official shown empty only for the team);
  - organiser result hide/unhide;
  - `hasPhotos` via `GetCompetitionEvents::byId(withPhotos: true)` + `_photos_card` on event/edition pages (the date window);
  - ⋯ menu link, the after-event checklist item, the page editor hint;
  - `EventUrlRedirectSubscriber` routes;
  - event card (`event_photos_card`) + the in-page Share (Q 2);
  - `NO_PULL_TO_REFRESH_EXACT_ROUTES` entries;
  - `DraftCanaryTest`, `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `TrackerlessTimeCanaryTest`, `SecretPuzzleRouteCanaryTest`, `SeriesPickQueryCoverageTest`;
  - `DetailPagesQueryBudgetTest` +0.
- **Acceptance:**
  - a draft event's photos 404 for guests;
  - a series-level pick is absent from editions;
  - a finish of a round's secret catalogue puzzle is absent until the reveal; an unboxed round's finishes until the first publish;
  - a hidden result is gone for guests and shown marked to the team;
  - the event page budget is unchanged; an old event without photos shows no card.
- **Browser walk:** event and edition with shared finishes (real-shaped fixture data, never real event data in the repo); hide/unhide as organiser; tabs on iOS and Android (Back leaves the page, not the tab); share on each platform.

**E2: Official uploads** (depends on E1; ships only with the event-photo lines in the texts in force)
- **Scope:**
  - `AddEventPhoto` / `RecordEventPhoto` (official, with the per-competition lock);
  - rights checkbox;
  - attach controller;
  - `event_photos_upload_controller.js` (queue, attach-and-discard, leave warning);
  - reorder, delete; `DeleteEventPhotoFiles`; the prune cron on lily;
  - `EventPhotosHold` and the hold of 3.3 for Official uploads (team-only with the mark, the organiser tools line) (Q 11);
  - rate limiter;
  - `ConvertCompetitionToSeries` refusal;
  - `DuplicateCompetition` no-copy test;
  - account-deletion doc line;
  - library export `event_photos` sheet;
  - privacy policy lines (event photos);
  - upload harness.
- **Acceptance:**
  - 120 photos uploaded in one go with no stash eviction;
  - every stored file is a single-frame JPEG without metadata (GPS, MPO, HEIC, animated WebP inputs);
  - a non-team player gets 404 on attach;
  - deleting the event queues the files.
- **Browser walk:** organiser bulk upload on desktop (slow-network throttling, one failure + retry); iOS and Android multi-select; the app sent to the background and the screen locked during a 100+ photo upload; a pull during upload does nothing; reorder, delete.

**E3: Community uploads + moderation** (depends on E2 and G3: shared report files)
- **Scope:**
  - community kind;
  - always open (Q 3), no secret-puzzle warning; the hold of 3.3 extended to Community uploads (team + uploader, no hint for the uploader) (Q 11);
  - upload UI on the Community tab (guests: sign in);
  - uploader credit with masking, manage mode (Q 4);
  - organiser hide/unhide;
  - uploader delete (evidence kept while reported);
  - `ReportedContentType::EventPhoto` + route requirement + branch; `ContentReportReason::Privacy`; the support e-mail line for people without an account;
  - "Block this player" for uploads;
  - admin remove + `ModerationActionType::EventPhotoRemoved`;
  - the `docs/TODO.md` line "purge by URL on removal" (Q 8: no purge in v1);
  - notification (Q 9): `NotificationType` case, `notification.target_competition_id` with its partial index, `PushCategory`/`PushComposer` arms, coverage classification;
  - `EVENT_COMMUNITY_UPLOADS` kill switch;
  - `privacy-answers.md` P3;
  - `content-reports.md`.
- **Acceptance:**
  - an upload while a puzzle is hidden is seen by its uploader (no hint) and the team (marked) only, and by everybody right after the reveal;
  - a blocked uploader is invisible both ways for players and visible, masked, to the organiser in manage mode;
  - a masked uploader's id is absent from the HTML and from image URLs;
  - the organiser gets one unread notification per event, naming no uploader;
  - admin removal deletes the object (the cached copy expires on its own, Q 8).
- **Browser walk:**
  - a player uploads 3 photos on a phone (iOS and Android);
  - an event with an unboxed round whose results are not published (uploads held; the uploader's, a stranger's and the organiser's view; publish, and they appear);
  - an organiser hides one;
  - another player reports one with "Shows me without my consent";
  - an admin removes it; it is gone from every page;
  - a private uploader's view vs a stranger's vs the organiser's.

**Dependency graph:**
- G0 → (G1 → G2 → G3) ∥ (E1 → E2) → E3.
- E3 waits for G3 (shared report files).
- G0 owns the shared plumbing (schema, read model, card infrastructure, `base.html.twig` blocks, the share partial), so G1 and E1 do not edit the same files and neither touches `_nav_buttons.html.twig` (Q 2: in-page Share).
- Timing against the apps' launch (2027-01-12): G1-G3 can land before, flags off in production until Jan switches them on outside the review window. E3 (UGC) is not switched on in the week of a store review.

---

## 11. Jan's answers (2026-12-07, asked interactively)

| # | Question | Answer | Recommended? | What follows |
|---|---|---|---|---|
| Q 1 | What is one gallery item? | A finish (result), its shown photos, cover first | yes | D13; single-photo picks only later, as an additive "focus" path (2.3) |
| Q 2 | How does Share reach the app bar? | An in-page Share button now (native share sheet, no blip); the bar Share with the next binary, whose prefill keeps a page-specific slot | yes | 6.7; `_nav_buttons.html.twig` untouched in v1 |
| Q 3 | When do Community uploads open? | **Always, with no warning**: "hidden puzzles = no one should find out so i would go for always and even without warning" | no (rec.: from day 1 while no puzzle is hidden) | 4.5, D16; a reveal is protected by the hold (Q 11), not by closing |
| Q 4 | A private player uploads to Community | Shown, credited "A puzzler" to people not on their list; no name, no id, also not in the image URL | yes | 3.3 |
| Q 5 | May a private player share the whole wall by link? | Both wall and galleries, with a warning that names the count and says later photos join | yes | D5, 6.6 |
| Q 6 | The existing page-section "Gallery" | Both stay; the new tab is "Photos"; a hint in the page editor | yes | D10, 6.3 |
| Q 7 | The 3-gallery cap and store review | **Cap from day one**, no flag of its own | no (rec.: behind `GALLERY_FREE_LIMIT`) | D7, 2.4, 8; the cap is on wherever `GALLERIES` is on; the Notes for Review of the first submission after that mention it |
| Q 8 | Removed event photos in caches | **Accept cache expiry**, no purge in v1 | no (rec.: purge before E3) | 3.5, 7; TODO "purge by URL on removal" for result and event photos |
| Q 9 | Tell organisers about new Community photos? | One in-app notification per event while unread, naming no uploader | yes | 4.8 |
| Q 10 | Who can report? | Signed-in players; a guest goes through sign-in; the support e-mail for people without an account | yes | D12, 4.3, 7 |
| Q 11 | Photos before a reveal | Asked for Official **and** Community: seen by the team and the uploader only until the reveal, the uploader with no hint | yes | 3.3, D16, 5.1, E2, E3 |

---

## 12. Risks

- **Image URLs are not access-controlled** (3.5). A reset link cannot pull back photos already opened. Mitigated by the warning text, presets only, unguessable paths for new uploads (uuid7, no player id) No purge in v1 (Q 8): a removed photo can be served from a cache to someone who has its URL until the copy expires.
- **Hot-file collisions between the lanes** (10.2): mitigated by G0 owning schema, read model and card infrastructure, and by the rebase order.
- **The profile budget and event page budget** are pinned. The EXISTS folding keeps them at +0; any regression needs a dated comment.
- **UGC volume at big events** (Community): rate limits, per-player cap under a lock, the kill switch, organiser hide, notification.
- **The images-cache `inactive` value and preset list on production are not verified** (lily repo); the card reuses the result image loader.
- **`ImageOptimizer` keeps metadata** for a fitting multi-frame file and on an `ImagickException`. Event photos always go through `toJpeg()` and a final metadata check, with tests (4.2).
- **Android full-screen dialogs** sit under the tappable native top bar; walked on `msp_pixel`.
- **Store review**: every flag is off in production by default; switching one on during a review would break the submission-day rule (D14).
- **`strict-origin` and CSRF**: verify the same-origin check with an origin-only `Referer` before G1 merges.
- **Time:** the apps launch on 2027-01-12. G1-G2 can land before; E3 (UGC) is not switched on in the week of a store review.

## 13. Out of scope

- Collection galleries (D).
- Year in puzzles (E): only the `GallerySource` / `GalleryPhotoSource` shape is prepared.
- Other players' photos in a player's gallery.
- Captions on photos.
- Story-size card (1080×1920, "Save card to Photos").
- Sharing the link and the card image together from the apps (needs a new binary).
- App Links / Universal Links for `/g/` (needs `NativeAppLinks` base58 support + a new Android binary).
- API v1 endpoints for galleries (noted in TODO: camelCase DTOs, scope, `ApiViewerRelations`).
- XP or karma for galleries or uploads (path independence; a later `AchievementDrops` drop could count Community uploads).
- Indexing any gallery.
- Cache purge for removed result **and** event photos (Q 8: accepted expiry for v1; TODO).
- Push or e-mail notifications.
- A series-level Photos page (`/series/{slug}/photos` would collide with an edition slug).
- Organiser "pin a cover" for the event card (newest Official photo is used).
- Retiring the page-section Gallery (Q 6).
- Report visibility checks for the existing `player` / `result` / `listing` subjects (a separate TODO).
- Restoring gallery items after an automatic duplicate removal's Undo or a graveyard restore (TODO).
- A finish of a round-only secret puzzle shown outside its event on the existing grids (`player_photos`, puzzle pages) and so in albums and the wall: a pre-existing gap of those grids, noted in TODO.

---

## Review log

Lens: P = privacy, A = architecture, F = platforms. Severity: B = blocker, I = important, M = minor.

| # | Lens | Sev | Finding | Resolution |
|---|---|---|---|---|
| 1 | P | B | Community finishes skip the event's round-level secret/unboxed picture rule | Applied: `sqlCompetitionKeepsPictureJoin` in community, summary and `hasPhotos` (signature verified); 3.2 sentence corrected; SecretPuzzle canary cases |
| 2 | P | B | Masked uploader's id is in every community image URL | Applied: community path `competitions/<id>/community/<uuid7>.jpg`; explicit path clean-up on deletion; canary checks image URLs |
| 3 | P | I | Card facts depend on the viewer and are disk-cached | Applied: static `sqlShownInOwnersGalleryToEveryone()` for facts, version and drawing; same-bytes test |
| 4 | P | I | Album items not re-checked against D3 when read | Applied: `sqlEditableBy(owner)` for non-owners, "No longer your result" badge, merge keeps only editable; test |
| 5 | P | I | Flags default on, against the store-review rule | Applied: code default 0 (parameter default, no `.env` line), on in tests, D14, submission-day checklist (rule verified in README) |
| 6 | P | I | "Always a stripped JPEG" does not hold in `ImageOptimizer` | Applied (verified early returns and fallback): always `toJpeg()` + final `isCarriedBy()` check, refuse otherwise; 4 input tests |
| 7 | P | I | No removal path for people in photos; removed images served a year | Applied: `ContentReportReason::Privacy`, support e-mail for people without an account; Q 8 recommendation changed to purge (merged with A15) |
| 8 | P | I | Consent texts do not say what is agreed to; private owner sees an empty grid | Applied: N + "later photos join" in the wall warning, "everywhere" line in the prompt, owner preview on `photo_wall` (empty grid verified in `PlayerPhotosController`) |
| 9 | P | I | Token over-exposed; revoking not lasting | Applied: owner routes by id, new token on entering `link` (old one only on explicit reuse after a stop), `strict-origin` (CSRF to verify), redactor incl. encoded ja path, report return URL without token |
| 10 | P | I | Organisers cannot see blocked players' uploads; notification names uploader | Applied: manage mode lists them masked, private uploaders masked for the team, notification without actor |
| 11 | P | I | Gallery reports by uuid and distinct 404s fail open | Applied: `GalleryResolvedBy`, `GalleryReportProof`, one 404 page, chosen sign-in page shows nothing |
| 12 | P | I | Privacy policy too late; no rights confirmation for uploads | Applied in part: "V2 is off" is wrong (`LEGAL_TEXTS_V2` ON in production since 2026-12-03, verified); E2/E3 gated on the lines being in force; rights checkbox + `rights_confirmed_at` |
| 13 | P | M | `_tiles.html.twig` reuse leaks links/ids; item filter misses `sqlExclude(player_id)` | Applied: `gallery` tiles variant; both HiddenPlayers fragments at item level (verified in `listedPhotos()`) |
| 14 | P | M | No way to block a masked uploader or private owner (App Store 1.2) | Applied: `block_by_content` action; blocklist masking to verify when building |
| 15 | P | M | Official photos can show a secret puzzle before its reveal | Turned into Q 11 (changes Jan's "organisers upload Official"); body follows the hold recommendation |
| 16 | P | M | `player_galleries` needs the profile gates | Applied: 404 like `PlayerPhotosController`; added to both canaries |
| 17 | P | M | Community rows could survive account deletion | Applied: separate `community_uploader_id` (CASCADE) and `official_uploader_id` (SET NULL) columns + prune backstop |
| 18 | P | M | Uploader delete destroys report evidence | Applied: `removed_by_uploader_at`, object kept until the pending report is resolved |
| 19 | A | B | Community path carries the uploader id | Applied with P2; paths passed in `DeletePlayerStoredFiles::$paths`; `isEventPhotoPath()` covers both kinds |
| 20 | A | I | Card facts in the viewer's context, cached by version | Applied with P3; also no `imageUrl` to the native sheet (F1) |
| 21 | A | I | `DeleteUnreferencedStoredFiles` is a service; orphaned uploads | Applied (verified service): async `DeleteEventPhotoFiles` with prefix filter everywhere; delete on record failure; daily prune |
| 22 | A | I | Duplicate merge in the wrong handler, bulk SQL, cover lost | Applied (verified `KeepDuplicateCopyHandler:94`): entity moves via `movedToResult()`, cover repointed; auto-removal/Undo to TODO |
| 23 | A | I | Notification column index, exhaustive push match, G0 scope | Applied (verified `PushCategory`): moved to E3, partial index, `PushCategory::Events` + `PushComposer` null, `hasUnread…` |
| 24 | A | I | Races on caps, sort and the wall's unique index | Applied: `SerializedByLock` per owner, per gallery, per competition; cap re-check in `RecordEventPhoto` |
| 25 | A | I | `GetGalleryPhotos` duplicates `GetSharedResultPhotos` | Applied: parameterised `GetSharedResultPhotos` in G0; sources become candidate CTEs |
| 26 | A | I | E1 really depends on G1's card stack | Applied: card infrastructure, share partial and `base.html.twig` blocks moved to G0; E1 depends on G0 |
| 27 | A | I | Owner routes keyed by token | Applied: every owner route by `{galleryId}`; token only on `/g/`, page, card |
| 28 | A | I | `ShowResultsPhotosToOthers` duplicates `SetResultPhotosPublic` | Applied (variant): ids derived on the server; shared `ResultPhotosPublicSwitch` service instead of nested dispatch |
| 29 | A | M | Paging vs reorder; gap scheme useless | Applied: arranging on `my_gallery` with every item; renumber 1..n; gaps dropped |
| 30 | A | M | Statement counts contradict; cache subscriber protects nothing | Applied in part: chosen folded (+0 everywhere); subscriber kept because chosen galleries now appear on the profile row and in "Shared with you" (F9) |
| 31 | A | M | Misattributed precedents; `hasPhotos` weighs on ~41 callers | Applied: `artistPages` precedent named; `byId(withPhotos: true)` only on detail pages |
| 32 | A | M | No `queries.md` row; `gallery_*` JS names clash | Applied: queries.md row; `photo_gallery_*` prefix (existing `gallery_controller.js` verified) |
| 33 | A | M | Existing purge code not reused | Applied: `ImageCachePurgeList` (verified, only a backfill command uses it) in the Q 8 recommendation |
| 34 | A | M | Report types arrive before their handlers | Applied: `gallery` in G3, `event_photo` in E3, each with requirement and branch |
| 35 | F | B | App share sheets send the card image without the link | Applied (verified both components): payload `{url, title}`; "no binary" corrected; link+card in TODO; walk checks the link |
| 36 | F | B | Private player cannot reach "Share my photos" | Applied: `photo_wall` page from `my_galleries` and You, owner preview, warning with N |
| 37 | F | I | Search→Share swap blips the bar | Applied (swap verified in `native-chrome.md` R2-2 and the iOS `NavBarPrefill` note: items kept only when identical, else replaced) as amended Q 2 with the trade-off; recommendation in-page now, bar with the next binary; older shells keep the in-page button |
| 38 | F | I | Members-only cap may reach reviewed binaries | Applied: `GALLERY_FREE_LIMIT` flag, Q 7 rewritten with both timings |
| 39 | F | I | Benefits line one phase after the cap | Applied: benefits item moved to G2, shown only while the cap is on |
| 40 | F | I | `.msp-selecting` marker cannot work for Android Back | Applied (observer verified on body/html class only): selection moved to the dedicated `photos_select` page; the grid keeps "Select" as its bulk entry |
| 41 | F | I | `player_photos` is snapshot class B | Applied: only two links added there; re-audit note in `NativeSnapshotPolicyTest` |
| 42 | F | I | Share flow undefined in most states | Applied: share flow by state, two-tap after POST, manage line, non-owner rule |
| 43 | F | I | Chosen people cannot see or find the gallery | Applied: "won't see it" warning + "Add to my list"; "Shared with you"; profile row for chosen viewers |
| 44 | F | I | Community uploads can stay closed for ever | Applied: Q 3 states it; reasons and moments on the page; organiser tools line; walk item |
| 45 | F | I | Empty and edge states unspecified | Applied: state table in 6.2 with phases and walk items |
| 46 | F | I | Tabs push new screens in the apps | Applied: `data-turbo-action="replace"` under `is_native_app()`; default tab rule |
| 47 | F | I | Private switch silently kills links; wall stop confuses | Applied: notice on the private switch, Paused badge, public-player note |
| 48 | F | I | Lapsed member UI missing | Applied: lapsed line, never-member vs lapsed lock texts, G2 walk |
| 49 | F | I | Pull-to-refresh not switched off | Applied: six routes in `NO_PULL_TO_REFRESH_EXACT_ROUTES` (verified list) + walk |
| 50 | F | M | Planned dialog shapes do not exist in the modal frame | Applied (verified `setLayout()`): iOS `data-modal-sheet` without detents; Android new `data-modal-fullscreen` marker, native bar accepted and walked |
| 51 | F | M | Card language undefined | Applied: owner's locale, part of the version |
| 52 | F | M | Two-count plural cannot be one key | Applied: split keys, plural test |
| 53 | F | M | Photos card on every past event | Applied: CTA window date_from..+30 days; otherwise only with `hasPhotos` |
| 54 | F | M | Organisers get two photo areas | Applied: page editor hint and after-event item; Q 6 option text updated |
| 55 | F | M | Android long-press selection not discoverable | Applied: visible checks on Android too (long-press as well) |
| 56 | F | M | Two Share buttons on the own profile | Applied: "Share my photos" label |
| 57 | F | M | Account menu file missing from hot files | Applied: one `item()` entry; `_account_menu_items.html.twig` in 10.2; parity test |
| 58 | F | M | D12 narrows Jan's "everybody can report" | Applied: new Q 10 |
| 59 | F | M | Walk checklists miss cases | Applied: lapsed, older shell, background/lock, link in sheet, swipe back with sheet, empty states, long titles, signed-out chosen viewer in the app |

**Jan's answers (2026-12-07, section 11)** superseded three applied recommendations: #38 (`GALLERY_FREE_LIMIT` dropped, the cap is on from day one), the Q 8 purge of #7 and #33 (no purge in v1, a TODO), and the closed Community state of 4.5 (always open, protected by the hold of 3.3 / D16, which now covers Community uploads too).

## As built (G0, 2026-12-07)

Foundation only: no route, no page, no translation. The three flags are off in production and nothing reads them yet
besides `GalleriesFeature` / `EventPhotosFeature`.

**Built:**
- Schema: `gallery`, `gallery_item`, `gallery_viewer`, `event_photo`, `event_hidden_result` (2.2, no notification
  column) in `Version20261207180810` - generated against a `*_migcheck` scratch DB, purely additive; the one hand-written
  addition is `custom_gallery_one_photo_wall` (one photo wall per player, mirrored in `tests/bootstrap.php` and
  `docs/database-indexes.md`). Entities with their named methods (`Gallery::changeVisibility()` owns the token, stop and
  private-owner confirmation rules), plain repositories, the enums and value objects of 2.4 (no report or notification
  cases), `GalleryReportProof`.
- Read model: `ResultPhotosVisibility::sqlShownInOwnersGallery()` / `sqlShownInOwnersGalleryToEveryone()`;
  `GetSharedResultPhotos` with `listedPhotos(candidates, shown, notHidden, joins, where, columns)` whose defaults are the
  grids' statement, plus `ofGallery()` / `summaryOfGallery()` / `communityOfCompetition()` / `summaryOfCompetition()`;
  `GalleryPhotoSource` + `AlbumItemsSource` + `PhotoWallSource` (`GalleryPhotoSources::of()`); `GalleryView` (the row
  `GetGallery` will read in G1); `GalleryAccess` + `SharedGalleryCacheSubscriber`.
- Clean-ups: `GetStoredFileReferences` + `event_photo.path`; `DeleteEventPhotoFiles` (async) + handler;
  `PruneEventPhotoFiles` + handler; `DeleteCompetitionHandler`, `DeletePlayerHandler` and `KeepDuplicateCopyHandler`
  (through `GalleryEntriesOfRemovedCopy`, the `CustomValuesOfRemovedCopy` pattern) per 4.6 / 4.7.
- Card infrastructure: `Services\Card\PhotoCollageCard`, `CardVersion`, `CardCache` (+ `Value\CardKind`),
  `PruneResultImagesHandler` prunes the cards too; `base.html.twig` blocks; `templates/_share_link_button.html.twig`;
  `OnlineTokenRedactor` gallery patterns.
- Docs: `.claude/rules/features/galleries.md`, its CLAUDE.md row, the `queries.md` row, `account-deletion.md`,
  `feature_flags.md`, `docs/TODO.md` "Galleries and event photos".

**Verified:**
- The grids' output is byte-identical: every page that lists result photos (the profile row, "See all" of a public and
  a private player, the puzzle page and its photos page, the Czech grid, the home page), rendered for a guest, the
  owner, a teammate and an admin before and after the change on the same database, compared after normalising
  per-request values (CSP nonce, CSRF tokens, render time) - all 33 identical; the visibility fragments' SQL is pinned
  word for word (`ResultPhotosVisibilityGalleryTest`).
- `ConvertCompetitionToSeries` has `keepAsEdition` as 4.6 says.
- 3.4's CSRF question: `SameOriginCsrfTokenManager::isValidOrigin()` (symfony/security-csrf) trusts `Sec-Fetch-Site`
  when sent, else `Origin`, else `Referer`, accepting a source that starts with the request's scheme + host + `/`. An
  origin-only `Referer` (`https://myspeedpuzzling.com/`, what `strict-origin` sends) passes - token pages may use
  `Referrer-Policy: strict-origin` (G1).
- `share_link_controller.js` already sends `{url, title}` only - no JS change was needed.

**Deviations from this doc (the code wins):**
- `ConvertCompetitionForeignKeyCoverageTest` classifies `event_photo.competition_id` and `event_hidden_result.competition_id`
  as "cascades", not REFUSED: no upload route exists before E2, which adds the refusal and flips the classification (TODO).
- 5.3 says `ResultImageText` covers CJK: it does not - `assets/fonts` has no CJK font, so a Japanese card draws boxes. No
  font was added in G0 (TODO before G1 ships the card).
- The og size meta is a separate, empty `{% block og_image_size %}`, not inside `og_image`: `og_image` is also printed
  inside `twitter:image`'s `content` attribute, where a meta tag would break it. It opens the og:url line, because Twig
  drops the newline right after a block tag - placed at the end of the og:image line it changed every page's HTML
  (caught by the byte-identical comparison, pinned by `BaseLayoutShareMetaTest`).
- Reached by id (`GalleryResolvedBy::Id`, an admin on a report), `ofGallery()` lists what the gallery shows to everybody
  (the everyone fragment), never what the viewer's own allow list adds; the viewer's blocks still apply.
- The owner's view in G0 is the guest view with the link (as 3.2 says for the token page); the owner's `my_gallery` mode
  (every item with the reason one is not shown) comes with G2.
- `CardCache` keeps a card under the gallery's (event's) **id** - `cards/<galleries|events>/<id>/<version>.jpg` - never
  under the token, which must not sit in file names; the token is part of the version, so a reset is a new file and URL.
- The collage crops each photo to cover its tile: 1 → the square, 2 → two 315×630 halves, 3 → 420×630 + two 210×315,
  4 → 2×2 - not square crops for 2 and 3.
- The rule file's `paths:` leaves out the globs of templates and controllers that do not exist yet
  (`ClaudeInstructionsTest` requires every glob to match a file); each phase adds its own.
- `EventPhotoLimits::STORAGE_ROOT` (not `STORAGE_PREFIX`): that name is a needle of `CopyPhotosCoverageTest`.
- `PruneEventPhotoFiles` has no console command yet (it comes with its cron in E2).
- Not covered yet (no event photo can exist before E2): `DeleteCompetitionSeriesHandler` deletes its editions with one
  statement and `ConvertCompetitionToSeriesHandler` (`keepAsEdition: false`) removes the competition row - their
  `event_photo` rows would cascade without a `DeleteEventPhotoFiles`. E2 queues the editions' files in the series
  deletion and refuses the conversion (TODO).
- The `queries.md` row names `GalleryAccessTest` until `GalleryAccessCanaryTest` arrives with the first page (G1).
- One existing pinned number changed: `StopwatchRevealRemovalTest` counts 18 statements for deleting an event (was 17) -
  the read of the event's photo paths before the rows cascade (4.6), with a dated comment.

## As built (G1, 2026-12-07)

*Flags removed 2026-12-08 (§8): every flag and flag-off check below is history - the feature runs for everybody.*

"Share my photos" (A) behind `GALLERIES`: with the flag off, every route answers 404 and every page is byte-identical to
before (walked, see Verified).

**Built:**
- Write side: `SharePhotoWall` (`privateOwnerConfirmed`, `reuseOldLink`), `StopSharingPhotoWall`, `ResetPhotoWallLink`
  and their handlers (`SerializedByLock`, key `gallery-owner-<id>`). The first share creates the one `photo_wall` row
  (`link`); a double tap changes nothing; a private owner gets `PrivateOwnerMustConfirmLink` until they confirm; a stop
  keeps the row and token (`only_me` + `link_stopped_at`); sharing again = a new token unless `reuseOldLink`; a reset = a
  new token (no wall → `GalleryNotFound`, a 404 through `UnwrapHttpExceptionMiddleware`); a stop without a wall is nothing.
- Read side: `GetGallery` (`byTokenForGuests()`, `photoWallOf()` - one row, the owner's columns and locale, no
  statement in `GalleryAccess`); `GetSharedResultPhotos::pageOfGallery()` (a page of photos + their count) and
  `cardFactsOfGallery()` (`GalleryCardFacts`: up to 4 cover paths, photos, puzzles, pieces - the everyone fragment);
  `GalleryView::photoWallNotSharedYet()` + `linkWorks()` / `linkPaused()` / `linkStopped()`;
  `GalleryAccess::isOpenToGuests()` (the card's rule, nothing of the viewer).
- Pages (`src/Controller/Gallery/`, `src/Controller/PhotoWall/`, `templates/gallery/`, `templates/photo_wall/`):
  `gallery_link` `/g/{token}` → 302 to `gallery` (`/en/gallery/{token}`, 6 locales); `gallery_card`
  `/g/{token}/card-{version}.jpg`; `photo_wall` (`/en/share-my-photos`: state, link field, Share / Copy / Open / Stop /
  Reset, the public note or the private text, the preview = the guest view); `photo_wall_share` / `_stop` /
  `_reset_link` (POST, CSRF, flash, back to `photo_wall`); `my_galleries` (the wall card with its state badge); the one
  404 page `gallery/link_gone.html.twig` for every token that does not open.
- Headers (3.4, `GalleryLinkHeaders`): token pages and their 404s send `no-store, private`, `Referrer-Policy:
  strict-origin`, `X-Robots-Tag: noindex, nofollow`; the page has `<meta name="robots" content="noindex, nofollow">`, no
  canonical and no Google Analytics (`{% set no_analytics = true %}`, a new opt-out in `base.html.twig`). The card on its
  current version: `private, max-age=3600` + ETag (304); an old version still answers once with `no-cache, private`;
  rate limiter `gallery_card` (600/min per address).
- Card: `GetGalleryCard` draws `PhotoCollageCard` in the owner's language - title `gallery.card.photo_wall_title`
  ("Puzzle photos"), then three lines: "by <name>", "N photos · M puzzles", "P pieces". CJK text is drawn in runs: its
  Chinese / Japanese / Korean letters in Droid Sans Fallback (`fonts-droid-fallback` in the base image), the rest in
  Rubik, every run on Rubik's baseline (`PhotoCollageCard::runs()` / `width()`, `ResultImageText::drawRun()`).
- Entry points: "Share my photos" on the owner's own profile photo row and own `player_photos` grid; "My galleries" in
  the account menu (web dropdown and the You page list, one partial); a notice on Edit profile when a shared link is
  paused or would pause ("1 link you share is paused until you confirm it." / "If your profile turns private, …").
- `free_forever.items.photo_sharing` on the three membership templates; translations (`gallery.*`, `photo_wall.*`) in
  all 6 locales.
- Native: `gallery_card` is in `NativePathConfiguration::DOWNLOAD_ROUTES` (it answers an image; the bundled
  `path-configuration.json` of both apps regenerated); `my_galleries` and `photo_wall` are never kept (`NativeSnapshotPolicy`); `player_photos` stays class B with a
  plain link (`NativeSnapshotPolicyTest`); `photo_wall` is one tap further (`NativeTitlesTest`).
- Tests: `PhotoWallSharingHandlersTest`, `PhotoWallFlowTest`, `GalleryCardControllerTest`, `GalleryAccessCanaryTest`
  (reset / stopped / hidden by moderators / paused → the one 404 with `no-store` on `/g/`, the page and the card; a
  secret puzzle and results needing verification or imported are not in the wall, the card counts nothing of them),
  `GalleryPagesQueryBudgetTest`, `GalleriesFlagOffTest`, and new cases in `BlocklistCanaryTest`,
  `PrivateProfileCanaryTest`, `CopyPhotosPrivacyCanaryTest`.

**Verified (web walk on a clone of the dev data; the screenshots are listed in the PR):**
- Chrome desktop: Share on `photo_wall` and on the gallery page falls back to copying the link ("Link copied", the
  clipboard holds the `/g/` URL); headless macOS Chrome has `navigator.share` but it fails there, so the fallback ran.
- Bot UA (`facebookexternalhit`): `/g/` = 302 with the three headers; the page has noindex meta, `og:image` = the card
  with its size, `twitter:card` `summary_large_image`, no canonical, no analytics; the card = 200 `image/jpeg` 1200×630,
  `private, max-age=3600`, ETag, `strict-origin`, noindex.
- Cards with a long Japanese name, a mixed "Anna 田中" and a long German name: digits, Latin and Japanese all drawn, the
  name cut with an ellipsis (not dropped).
- A private player: My galleries → Share my photos → the warning with the count (2 photos) → Share by link → the link.
  Turning private with a live link: Paused on My galleries and the page, the Edit profile notice, `/g/` and the page 404
  with `no-store`; Confirm keeps the same token; Reset link gives a new one and the old answers 404 `no-store`.
- Flag off: the same database served by the base commit (`ea73b8fb4`) and by this branch with `GALLERIES=0`, guest and
  signed in (hub, own profile, own photos, edit profile, a paused link of a private owner), compared after normalising
  per-request values (CSRF, nonces, render time) - identical, Live component ids and checksums included (they hash the
  template line, so `share_url` shares the `see_all_url` line in `player_profile.html.twig`); every gallery route 404s
  on both. The membership pages answer 500 on both in this dev (no Stripe key), so they were not compared.
- 3.4's `strict-origin` + the CSRF check (G0) holds: the share / stop / reset forms post from the token-free owner page.

**Deviations from this doc (the code wins):**
- `GetSharedResultPhotos::cardFactsOfGallery()` / `pageOfGallery()` instead of a separate `GetGalleryCardFacts` and
  `ofGallery()` for the page: the page needs a page of photos with their count in one statement.
- The card's texts are not part of `CardVersion` (token, title, owner name, locale, paths, counts, `DRAWING` are): a
  changed translation shows on the next version of the facts. The title no longer carries the name - "Puzzle photos" +
  "by <name>" on its own line (the 470 px column did not fit "N photos · M puzzles · P pieces" on one line either, so it
  is two).
- The private warning is a static Bootstrap modal inside `photo_wall`, not a `modal-frame` page (Android Back on it is
  in the native walk list); the Paused "Confirm" opens the same modal and keeps the token.
- The viewer's native title is "Photos" (`gallery.page.photo_wall_native_title`), the web title "Puzzle photos by
  <name>".
- The owner's bar on the gallery page has no readiness count (G3).
- A private owner's wall seen by somebody their profile is masked for: the viewer offers neither "Open the result" nor
  "Report photo" (`open_results: false` in `result_photos/_tiles.html.twig`) - a result page would 404 for them.
- The Edit profile notice sits under the profile visibility section for a private player or a member (the only ones
  who can be or turn private), not inside the privacy form (members only).
- The owner opens their own stopped or hidden page (`GalleryAccess` lets the owner see everything); their own card
  still 404s (the guests' rule). A reset token is nobody's, the owner's included.
- `/g/{token}` carries the token headers on its 302 too.
- French plurals use the interval form (`{1}…|[0,Inf[…`): French counts 0 as singular.
- `og:url` is the localized page (`/en/gallery/{token}`), not `/g/`.
- `free_forever.items.photo_sharing` names only sharing photos by link (no event galleries before E1-E3).
- `PhotoCollageCard::fit()` (shared with E1): the last allowed line now runs on with the text that did not fit and is
  cut letter by letter before the ellipsis - "by" + a name without spaces kept no name at all; a long title now ends
  mid-word too.
- `OfficialRoundResultsGoldenTest`'s signed-in golden file has "My galleries" in the account menu (`GALLERIES` is on in
  `.env.test`) - rewritten on purpose.
- Walk on port 18093 (18091 was taken by another project); the private player walked in a second Chrome profile.

**Not walked here (native, for the orchestrator):** iOS Simulator and Android `msp_pixel` share sheet with the `/g/`
link and the card when pasted into Messages / WhatsApp; Safari iOS `navigator.share` (two taps on the first share, one
on an existing link); an older shell without `top-bar` (the in-page Share is there); the private flow from the You
page; the warning modal and Android Back; My galleries on the You page and the native titles.

**Review fixes (PR #665, 2026-12-07):**
- On the web a token page is never part of a Turbo document that loads GA: gtag, once loaded, stays in the document,
  and GA4's history-change page views would report the gallery address. Every link into a gallery (`photo_wall`'s
  Open) carries `data-turbo="false"`; the gallery page and the 404 page carry `<meta name="turbo-visit-control"
  content="reload">`, and `no_analytics` puts `data-turbo="false"` on their `<body>` (a Turbo visit out to the hub,
  GA loading there, then Back would bring the token into that document - walked: Back now loads a fresh document).
  All three only where `is_web()`: the apps load no GA, and a reload there would blink
  (`PhotoWallFlowTest::testEveryLinkIntoAGalleryLoadsTheWholeDocument`). A `/g/` or gallery address of ours pasted
  into a chat message gets `data-turbo="false"` from `chat_links` (`ChatLinksTwigExtensionTest`). On the token pages
  the modal links (Feedback for the signed-in, the photo viewer's "Open the result" / "Report photo") open as whole
  pages - walked: each a working page, Back a fresh gallery document without GA.
- Since 2026-12-20 every page with a token in its address loads no GA and puts the address into no layout link, told by its
  route (`.claude/rules/frontend.md` "Private addresses"); the galleries' `no_analytics` stays for Turbo Drive off.
- A page with `no_analytics` puts its own address into no other link of the layout: the topbar, footer and apps' menu
  Feedback links lose `url`, the account menu's progression link loses `return` (flag-off bytes unchanged - the pages
  without `no_analytics` render as before). `PhotoWallFlowTest` asserts the token appears only in the gallery's own
  addresses (the page in every language, `/g/`, the card), for a guest, a signed-in viewer and on the 404 page.
- A private owner's id on her shared page: photos are stored as `players/<the player who added it>/…` and avatars as
  `avatars/<player id>-…`, and the image URLs carry the path - so her id is in the addresses of the photos and the
  avatar she chose to share. Accepted (§3.5: she shares her name and picture; her profile and results stay masked, no
  link, no `data-*`, no text carries the id). `PrivateProfileCanaryTest` and `PhotoWallFlowTest` seed production-shaped
  paths and assert the id appears nowhere outside `/plain/players/<id>/` and `/plain/avatars/<id>-`.
- `BlocklistCanaryTest::testABystandersPhotoWallHidesTheirPairWithTheBlockedPlayerFromTheBlocker`: inside a third
  player's wall, their pair with the blocked player is gone for the blocker, present for others.
- The owner's bar on their own stopped or Paused page says so ("The link doesn't work right now, so only you see this
  page." / the Paused text) instead of "Anyone with the link sees this page just as you do."
- For G3 (`docs/TODO.md`): `SharePhotoWallHandler` treats a moderator-hidden wall that is still `link` as "already
  works" and returns, so the controller would flash success while the link 404s - G3 (which adds hiding) decides what
  sharing a hidden wall answers.
## As built (E1, 2026-12-07)

*Flags removed 2026-12-08 (§8): every flag and flag-off check below is history - the feature runs for everybody.*

An event's Photos page with the Community finishes, behind `EVENT_PHOTOS` (off = every new route 404s before anything is
read, the event pages, the ⋯ menu and the page editor are unchanged). **Keep `EVENT_PHOTOS` off in production until E2**:
E1 alone is a page of shared finishes with an Official tab nobody can fill yet.

**Built:**
- Routes and controllers (`src/Controller/EventPhotos/`): `event_photos` / `edition_photos` (6.1 paths) on
  `AbstractEventPhotosPageController`; `event_photos_by_id`; `event_result_photos_hide` / `_unhide`;
  `event_photos_card`. Order on the page: flag, the event by slug, team (`COMPETITION_EDIT`, asked only of a signed-in
  viewer), `DraftNotVisible` unless publicly visible or the team, then the edition's 301 - the partner-finder order.
- `Query\GetEventPhotos` (`summary`, `community`, `cardFacts`) on `GetSharedResultPhotos`: `communityOfCompetition()` /
  `summaryOfCompetition()` gained `withHidden` (the team: the `event_hidden_result` exclusion lifted, rows marked
  `SharedResultPhoto::$hiddenFromEvent`) and `cardOfCompetition()` (covers + count on the everyone fragment,
  `sqlShownToEveryone`, no viewer).
- Hide / Show again: `HideResultFromEventPhotos` / `ShowResultInEventPhotosAgain` (+ handlers, `EventPhotosManagement`,
  `EventPhotosNotManageable`), `SerializedByLock` on `event-photos-<id>` (the 4.2 key), idempotent.
- Event and edition pages: `GetCompetitionEvents::byId(withPhotos: true)` adds `has_photos` to the event's own statement;
  `EventPhotosEntry` + `event_parts/_photos_card.html.twig`. ⋯ menu "Photos" (`events/_manage_items.html.twig`), the page
  editor's Gallery hint (`page_section_form.html.twig`), Twig global `event_photos`.
- Event card: `Services\EventPhotos\GetEventPhotosCard` on G0's `PhotoCollageCard` / `CardVersion` / `CardCache`
  (`CardKind::EventPhotos`); limiter `event_photos_card` (600/min per IP).
- `EventUrlRedirectSubscriber`: the photos routes follow an event's redirect row to the target's photos page (a target
  that is a series or an organization: still 404). `NO_PULL_TO_REFRESH_EXACT_ROUTES`: `event_photos`, `edition_photos`.
  The card is in `NativeNoDeadTapsTest::FILES_NOT_LINKED_IN_THE_APPS` (an og:image, no page links it); the apps' bundled
  path configuration regenerated (`BundledPathConfigurationTest`).
- Templates `templates/event_photos/` (`page`, `_tabs`, `_pagination`, `_team_tiles`), `assets/styles/_event-photos.scss`,
  translations `event_photos.*` in 6 locales.
- Tests: `EventPhotosControllerTest` (incl. a card drawn from a real JPEG beside an undecodable cover),
  `EventPhotosVisibilityHandlersTest`, `GetEventPhotosTest` (incl. `hasPhotos` agreeing with the listing for a hidden,
  switched-off, private, needs-verification and kept-back finish), `PageSectionEditorTest` (the hint), plus
  `DraftCanaryTest` (draft page + card, secret / hidden-image puzzle), `BlocklistCanaryTest`, `PrivateProfileCanaryTest`,
  `TrackerlessTimeCanaryTest`, `EventUrlRedirectSubscriberTest`, `NativeTitlesTest` (`event_photos`).

**Verified:**
- Statements: a guest's Photos page = the event + 2 (pinned, `EventPhotosControllerTest`); the event / edition pages
  +0 with the flag on (`DetailPagesQueryBudgetTest` unchanged); flag off reads neither `result_media` nor
  `event_hidden_result`.
- The guest view equals the everyone view (`HiddenPlayers::sqlExclude()` is empty for a guest,
  `PrivateProfileAccess::sqlIsPrivate()` is the raw setting), so the og:image version computed from the guest page's rows
  is the card's current version (asserted: the guest's card URL answers the kept, cacheable card).
- Acceptance: a draft / unapproved event's page and card 404 for guests and players off the team; a series-level pick
  is on no edition's page (`GetEventPhotosTest`); a finish of a secret / hidden-image puzzle is absent until the reveal
  and an unboxed round's until the first publish (G0 + `DraftCanaryTest`); a hidden finish is gone for guests and shown
  marked to the team; an old event without photos shows no card.
- §9 names `SecretPuzzleRouteCanaryTest` for the event-scoped secret puzzle, but that canary only lists routes taking a
  puzzle id (no new one) - so the §9 / §10.3 acceptance is pinned at page level instead (a deviation in where, not what): `DraftCanaryTest::testAPuzzleARoundOfTheEventKeepsSecretIsNotOnItsPhotosPage`
  (a catalogue puzzle kept secret by a round of the event only - manual reveal not made yet, `hides_everywhere` off, no
  `puzzle.hide_until` - is absent from the guest's and the team's Community tab, `hasPhotos` and the card's facts, and
  back once revealed) and a matching case in `GetEventPhotosTest`'s `hasPhotos` agreement.
- `NativeSnapshotPolicy`: the pages stay default FRESH (no entry), as 6.7 says.

**Deviations from this doc (the code wins):**
- No "Add photos from the event" checklist item: the organiser checklist (`GetReadyChecklist`) is a pure before-the-event
  list and returns nothing once the event is over - there is no after-event checklist to extend. It comes with E2's
  uploads (TODO).
- Official is always 0 in E1 (no `event_photo` row can exist before E2): non-team viewers get no tabs, the team an
  empty Official tab. `hasPhotos` and `summary()` count finishes only; uploads join in E2 / E3.
- The ⋯ menu links `?view=community` (not `official`, empty until E2) through a new `event_photos_by_id` route (302 to
  the slug page): the menu and the page editor know only the id.
- The team's Community tab lifts only the hide exclusion: every other rule (shown to others for this viewer, the
  viewer's own blocks - `HiddenPlayers` is the blocker's side only, as on every grid -, masking, the round-picture
  rule, a publicly visible event) stays - so a draft's preview lists no finish, and a team member never sees a finish
  of a player they blocked or may not see. Manage mode over uploads (3.3) is E3's.
- The team tile is one per finish (cover + every photo in the viewer) with Hide / Show again; the public grid keeps
  `result_photos/_tiles.html.twig` (a square per photo). Paging is per photo (30), as the grids - so on the team's tab a
  finish whose photos cross a page boundary has a tile on both pages (the second starts on a photo that is not its
  cover, with a partial count and its own Hide). Accepted for E1 (a finish has at most 5 photos; Hide on either tile
  hides the whole finish); paging the team's view per finish would need its own count and window over results.
- The team's counts (the Community tab, "N photos players shared") are what others see, plus "N photos hidden" when it
  hid any (one more statement, the team only); its pages still count the hidden ones it lists.
- Card route `/event-photos-card/{competitionId}-{locale}-{version}.jpg` (5.3 has no locale): the card is drawn in the
  sharer's page language; `ja` draws English (no CJK font, G0's TODO). No event logo: `PhotoCollageCard` draws the MSP
  logo, the event's name, its dates and "N photos". `GetEventPhotosCard::card()` / `version()`, not `forEvent()`.
- The og:image card is linked from Community page 1 only; any other tab or page keeps the default image. A signed-in
  viewer's own version may differ from the card's: their link then answers the kept card of the current facts with
  `no-cache` - any version that is not the current one reads that kept card, never a drawing of its own (a made-up
  version cannot make the server draw again).
- Hide / Show again use a session CSRF token (`event_photos_manage_<id>`, the page is the team's, signed in), checked in
  the controller after the team check; the handler re-checks the team (`GetCompetitionPermissions` / admin, the
  `RemoveEventResultClaimHandler` precedent) and that the result is the event's.
- The photos pages use the full `Competition::isPubliclyVisible()` (draft, approval, series, organization), stricter than
  `EventDetailController`'s draft-only check - the read side's `SQL_CONDITION` would show nothing anyway.
- The card limiter is named `event_photos_card` (G1 adds `gallery_card`).
- 3.3 says the finishes exclude blocked players "both ways". The read model (`GetSharedResultPhotos::listedPhotos()`,
  `HiddenPlayers`, as on every result-photo grid) hides only the players the **viewer** blocked: a player John blocked
  still sees John's finish. E1 follows the grids; the other direction would need `HiddenPlayers` to read
  `blocked_id = viewer` too (a change for every grid) - for Jan / a later phase to decide.
- Hide / Show again come back to the URL the page was opened at (`?view=` only when it had one: the event page's card
  links the bare page) and the form carries `data-turbo-action="replace"`: the 303 never pushes a second copy of the
  page (a new screen in the apps, whose Back would show the finish still un-hidden).
- The edition's old event address 301s with only `view` (official | community) and a numeric `page`, the route
  parameters last - a crafted `?seriesSlug=` / `?_locale=` neither moves the redirect nor answers 500.
- `event_photos_by_id` checks the event's visibility before it redirects (a draft's or an unapproved event's address is
  never named in a `Location` to anybody but its team).
- The card's dates are the event's own `date_from` / `date_to` (one statement, no rounds read); the event page's header
  shows its rounds' timeline, which can start a day later when the rounds do (seen on a real-shaped event in the walk).

**Browser walk (web, 2026-12-07, a clone of the dev database with migrations run on the clone only):** a one-time event
and a series edition with shared finishes (switched on in the clone), the event page's Photos card (desktop and a 390 px
phone - the card's button overflowed on a phone and was fixed), the guest page in en and cs, the empty state, the
card in en and cs, the team's Community tab with Hide and Show again (a test organiser created in the clone) and its
empty Official tab. The clone's photo files are not in the dev storage: tiles and cards show the placeholder. The
native walks (tabs replacing each other with Back leaving the page, the share sheet, no pull-to-refresh) are left to
the orchestrator.

**After the review (2026-12-07):** the team's Hide labels wrap under their own tile at 390 px (de "Für die Veranstaltung
ausblenden" ran over the next tile - the theme's `$btn-white-space: nowrap`), checked in de, fr and en; Hide from the
bare page comes back to it (303 to the same URL, the form `replace`); the team's counts read "54 … · 1 photo hidden"
against the guest's 54; a crafted `?seriesSlug=` / `?_locale=` on an edition's event address 301s to the right page;
a made-up card version answers the kept card's bytes with `no-cache`. Native to walk: Hide from the event page card's
bare `/photos` address (the screen stack, what Back shows), and the team grid in German on an iPhone-width screen.

## As built (E2, 2026-12-08)

*Flags removed 2026-12-08 (§8): every flag and flag-off check below is history - the feature runs for everybody.*

Official uploads, behind `EVENT_PHOTOS`. **Keep `EVENT_PHOTOS` off in production until the event-photo lines are in the
legal texts in force** (§7, §10.3): the E2 session wrote the proposal for Jan (English, where each line goes) - the PR
names it; this PR changes no legal text.

**Built:**
- Write side: `AddEventPhoto` (`HandledOutsideTransaction`) → `RecordEventPhoto` (`SerializedByLock` on
  `event-photos-<id>`, the E1 key), `DeleteEventPhoto`, `ReorderOfficialEventPhotos` + handlers. `AddEventPhotoHandler`
  validates first (Official only - Community is refused until E3; the team via `EventPhotosManagement`; the rights;
  the cap as a cheap count), restores the stash for this player, checks the file (`FinishedPuzzlePhoto::constraint()`),
  **always** converts it (`ImageOptimizer::toJpeg()`, 2000 px, q85, first frame, upright), re-reads the bytes it will
  store (one frame, JPEG, `ImageMetadata::isCarriedBy() === false`) or throws `EventPhotoRejected`, writes
  `competitions/<event>/photos/<uuid7>.jpg`, dispatches `RecordEventPhoto` (deleting the object if that throws) and
  lets the stash token go. The summary of what the file carried (`UploadedImageSummariser`, the browser's reading when
  the shrunk file has none) goes on the row. `RecordEventPhoto` checks the cap again under the lock, takes `sort` = last
  + 1 and decides `held_for_reveal` with `EventPhotosHold::isOn()`.
- The hold (§3.3, D16): `Services\EventPhotos\EventPhotosHold` - `sqlIsOn(competition)` (one EXISTS over the event's
  round puzzles with `RoundPuzzleReveal::sqlImageHidden()`), `sqlShownToEverybody(alias)` (not hidden, not removed,
  not held while the hold is on), `isOn()`, `holdingRounds()` (the rounds keeping a picture back, `unboxed` when only the
  first publish lets them out). Released by the reveal itself (nothing is written then); never pulled back later.
- Read side: `GetEventPhotos::summary()` folds the Official counts into the Community statement (one statement: the
  viewer's Official count - for anybody but the team only what everybody sees -, the held count, what everybody sees
  and its first 4 paths for the card); `GetEventPhotos::official()` (a page in the team's order; the team gets every
  photo, a held one marked). `GetCompetitionEvents` `has_photos` gains "or an Official photo everybody sees" (+0).
  `GetEventPhotos::cardFacts()` + `cardCovers()`: the card shows the first Official photos everybody sees, else the
  newest Community covers; its count is both tabs.
- Pages: the Official tab - the team's `_organiser_tools.html.twig` (only while photos wait: "N photos wait until the
  puzzles of <rounds> are out", a link per round to its puzzles page - "Reveal now" is there - or, for an unboxed
  round, its results desk), `_upload.html.twig` (the rights box once per player and event, the file input with
  `multiple`, a drop zone on the web, summary / Retry / Show the new photos; without `DIRECT_PHOTO_UPLOADS` one line
  instead), `_official_team_tiles.html.twig` (drag to arrange, Delete with a confirm, `replace`, the held mark),
  `_official_tiles.html.twig` for everybody else (one viewer over the page, no player credit, no player id). The bare
  page opens on Official once it has photos for this viewer; the og:image card is linked from page 1 of either tab
  once Official has photos (Community page 1 otherwise, as in E1).
- Routes (all 404 with the flag off, before any read): `event_photo_attach` (`/en/event-photos/{competitionId}/attach`,
  JSON, `X-CSRF-Token` = the page's session token `event_photos_manage_<id>`), `event_photo_delete`
  (`/en/event-photos/photo/{photoId}/delete`, form POST), `event_photos_order` (`/en/event-photos/{competitionId}/order`,
  JSON). Rate limiter `event_photo_upload_official` (300/h per player).
- `assets/controllers/event_photos_upload_controller.js` (lazy): a queue of 3 where a place is held from the start of a
  photo until its attach is answered - so the stash never holds more than 3 of these tokens -, per-tile state, one
  summary line, Retry (an attach not saved sends the same token again; an upload that gave up starts anew), the cap /
  an old page / 429 stop the queue (what waited is set aside for Retry), `beforeunload` + `turbo:before-visit` ask
  while it runs, all added = the page read again in place (`Turbo.visit(…, replace)`).
  `event_photos_order_controller.js` (lazy): SortableJS, a long press on touch (`delay: 250`, touch only), rolls back
  and says so when the order is not saved.
- Loose ends of G0: `DeleteCompetitionSeriesHandler` queues `DeleteEventPhotoFiles` for its editions' photos
  (`EventPhotoRepository::pathsOfSeries()`, read before the editions go); `ConvertCompetitionToSeries`
  `keepAsEdition: false` is refused while the event has an Official photo or a hide (`SeriesConversionBlocker::EventPhotos`;
  `ConvertCompetitionForeignKeyCoverageTest`: both REFUSED); `myspeedpuzzling:prune-event-photo-files`
  (`PruneEventPhotoFilesCommand`, dispatches `PruneEventPhotoFiles`).
- Data export: the library's `event_photos` section (the player's own Community uploads - empty until E3;
  `GetExportableEventPhotos`, `docs/features/data-export.md` #11). The ⋯ menu's "Photos" opens the Official tab.
- Japanese card: `GetEventPhotosCard::locale()` keeps `ja` - `PhotoCollageCard` draws CJK runs since G1.
- The library export's `event_photos` section is emitted only while `EVENT_PHOTOS` is on or the player has rows (off =
  the export as before, `PuzzleLibraryExportBuilderTest`). Since 2026-12-08 (flags removed) it is always emitted.
- Tests: `OfficialEventPhotoHandlersTest` (the team / not, rights, another player's token, Community refused, six inputs
  stored as one frame of JPEG without metadata - JPEG with GPS + camera + comment, an MPO-like pair of EXIF JPEGs, PNG
  with eXIf, WebP with EXIF, HEIC, animated WebP -, a file that is no picture, the cap at 500 and a failed record that
  deletes its object, 120 photos through the real stash never holding more than 3 entries, the hold before and after
  the reveal and never pulled back, delete queues the object, arranging a page), `OfficialEventPhotosControllerTest`
  (attach + rights once, 403 / 422 answers, non-team 404 with the upload let go, flag off, no background uploads, the
  guest's tab credited to nobody and its statement count, the guest page's og:image = the current card on either tab
  while Official has photos (a held one on no card), delete + arrange + nobody else, the held photo on the page for
  a guest, a stranger, a participant and the team, a draft's Official tab), `EventPhotosUploadScriptTest` +
  `tests/event-photos-upload-harness.mjs`, `DraftCanaryTest` (a draft's Official photos), cases in
  `ConvertCompetitionToSeriesHandlerTest`, `DeleteCompetitionSeriesHandlerTest`, `DuplicateCompetitionHandlerTest`
  (a copy has no photos), `PuzzleLibraryExportBuilderTest`; `DraftVisibilityCoverageTest` lists the export query.

**Cron (the orchestrator adds it on lily after the merge; 04:48 is free):**

```
48 4 * * * root lily-cron-run myspeedpuzzling prune-event-photo-files -- docker compose --file /srv/myspeedpuzzling/compose.yaml run --rm --no-deps messenger-consumer sentry-cli monitors run --schedule "48 4 * * *" --timezone "Europe/Prague" prune-event-photo-files -- php bin/console myspeedpuzzling:prune-event-photo-files >> /var/log/lily/myspeedpuzzling-cron.log 2>&1
```

**Verified:**
- Statements: a guest's Photos page is still the event + 2, now with the Official count in the summary
  (`OfficialEventPhotosControllerTest`, E1's pin unchanged); `DetailPagesQueryBudgetTest` unchanged (`has_photos` +0).
- `ConvertCompetitionToSeries` has `keepAsEdition` / `dropParticipants` as 4.6 says (verified in G0, again here); its
  blockers are read in one statement - the new blocker is one more column of it.
- §4.2's "the handler restores the stash" holds: the attach controller only checks the team, the token and the limiter;
  `PhotoStash::discard()` frees the stash row synchronously (`ForgetStashedPhoto`), so attach-then-discard keeps the
  stash at the running uploads (120-photo test through the real stash).

**Browser walk (web, 2026-12-08, a clone of the dev database, migrations run on the clone only; a made-up organiser and
stranger seeded in the clone; Riverside Puzzle Open, the fixture-made event of the dev data):**
- Organiser, desktop: the empty Official tab with the upload; a photo picked before the rights box is ticked starts
  nothing and the box says so; 12 photos (1600×1200 JPEGs carrying camera + GPS EXIF) on a throttled connection
  (120 kB/s up, 150 ms) - three at a time, the rest Waiting; one attach failed on purpose (the connection reset) →
  "11 of 12 uploaded, 1 failed" + Retry → the same token attached again → the page read again in place with 12
  photos. A stored file fetched back: JPEG 1600×1200, no `Exif`/GPS in it; the row's summary says the original had
  camera EXIF (`make: Apple`).
- §10.3 acceptance "120 photos in one go with no stash eviction": 120 photos picked at once through the real controller
  and the real start endpoint - all 120 added (the tab then 133), the organiser's `photo_stash_entry` rows sampled
  every ~0.5 s during the run: never more than 3.
- Arranged by dragging the 12th photo to the first place (kept after a reload), deleted one (the confirm, back to the
  same address).
- With a round puzzle kept secret (a manual reveal, in the clone): 2 more uploads (the rights box not asked again) are
  held - marked "Shown to everybody once every puzzle is revealed", the line "2 photos wait until the puzzles of Pairs
  are out …" with "Reveal the puzzles of Pairs"; a guest and a signed-in stranger see 11 photos, no mark, no upload, no
  Delete; the event page's Photos card says "Photos from this event: from its team and the finish photos players
  shared" (the review made it neutral since: "Photos from this event."); after the reveal the guest sees all 13 (nothing written).
- The card in English and Japanese (`/event-photos-card/<id>-ja-<version>.jpg`): the first Official photos in the team's
  order, "2026年12月5日", "写真 11 枚" drawn in Japanese.
- Phone width (390 px): the team's tab in English and German (Delete labels under each tile); "or drop them here"
  shows from `md` up only (fixed in the walk).
- **Not like production:** the dev Garage bucket's CORS allows the origin `http://localhost:8080` only, so the walk's
  Chrome ran with `--disable-web-security` for the presigned PUT (the app's own requests are unchanged). Production's
  bucket CORS was not verified here (the add-time form's background uploads use the same presigned PUT there) - the
  native walk checks the real thing.
- Left in the dev storage: the walk's objects under `competitions/0de70000-0000-7000-8000-000000000001/photos/` and the
  stash's `tmp-uploads/<walk organiser>/` (no consumer of the clone's async queue ran; the stash prune takes its part).

**Deviations from this doc (the code wins):**
- `ReorderOfficialEventPhotos` gets one page's photos (the tab pages by 30): they swap among the places they held, the
  others keep theirs, then the tab is numbered 1..n (4.2: "the full order"). A photo cannot be dragged to another page
  (TODO).
- The card's photos are the first Official photos **in the team's order** (13 says "newest Official photo"): the team
  arranges what a shared link shows by dragging (the arrange note says so).
- The exceptions of the upload flow (`EventPhotoLimitReached`, `EventPhotoRejected`, new `EventPhotoRightsNotConfirmed`,
  `EventPhotoUploadNotFound`) extend `UnprocessableEntityHttpException`, so the bus hands them to the controller as
  themselves (`UnwrapHttpExceptionMiddleware`).
- `DeleteEventPhoto` takes Official photos only; the uploader's delete of a Community photo and the evidence kept while
  a report names it come with E3 (a Community id is "not found" until then).
- The organiser tools line sits on the team's Official tab (6.2 `_organiser_tools.html.twig`); it links to the round's
  puzzles page ("Reveal now" is a POST there) or results desk (Publish is a JSON POST there), not to the actions.
- The rights box text for organisers is the organiser variant only ("… the participants were told that photos are taken
  at the event"); E3 adds the player variant. "Asked once" = the player has an Official photo of the event
  (`EventPhotoRepository::hasOfficialFrom()`, one statement on the team's Official tab); every row stores its own
  `rights_confirmed_at`.
- The library export's `event_photos` section lists Community uploads only (§4.7) - empty until E3; Official photos
  are the event's.
- No "Add photos from the event" checklist item (E1's finding stands: no after-the-event checklist); the ⋯ menu's
  "Photos" now opens the Official tab, where the upload is (TODO kept).
- `event_photos.event_card.text_photos` (6 locales) is neutral now - "Photos from this event." (E1 said "Finish photos
  players shared"; naming the team would claim Official photos most events never have, and a "has Official" flag would
  have to leave held photos out or the card itself hints at the hold - review fix).

**Review fixes (2026-12-08):**
- **The attach is idempotent.** The script makes each photo's id once when it is picked (a UUIDv7, `assets/uuid_v7.js`)
  and sends it as `photo_id` with every attach of that photo - also after the photo was uploaded anew. The controller
  takes it when it is a UUIDv7 (else it makes one); `AddEventPhotoHandler` asks first - right after the team check,
  before the rights and the cap - whether a row with that id is already this event's photo of this kind by this player:
  then it lets the upload go and answers "added" (201 again), so an attach that was stored but whose answer got lost
  (a dropped connection) is never added twice on Retry, not even when it was the photo that filled the event. A row
  with that id that is anything else (only a forged request) is refused as `gone`, nothing written. Pinned by
  `OfficialEventPhotoHandlersTest::testAnAttachSentAgainIsTheSamePhoto`, the attach in
  `OfficialEventPhotosControllerTest` and the harness scenarios `lostAnswer` / `goneReupload`.
- The hold is tested with each kind of `RoundPuzzleReveal::sqlImageHidden()`: a manual reveal not made, a scheduled
  secret ahead, an unboxed round before its first publish (released by the publish; the team's line then links the
  round's results desk - `OfficialEventPhotosControllerTest::testAnUnboxedRoundsHeldPhotoWaitsForItsFirstPublish`).
- The event page card's text is neutral ("Photos from this event."), above.
- **Open for Jan - a released photo can be held again.** `held_for_reveal` is never cleared, so "held AND the hold is on"
  becomes true again when the hold comes back after a reveal (a secret or unboxed round added later, a reveal set back
  to manual): photos everybody saw vanish again until that round is out too - the very hint §3.3 avoids for photos
  uploaded with no hold on. Rare (the rounds of an event are usually all set up before it starts, and then the hold is
  on without a gap until the last reveal), so E2 keeps §3.3's formula. A fix needs a design choice: record the release
  (e.g. `released_at`, written by whatever ends the hold - the reveal, Reveal now, the first publish - or lazily), or
  store at upload the rounds that held the photo and hold it only while one of those still does (a schema change
  either way). It applies to E3's Community uploads too. `docs/TODO.md`.

## As built (G2, 2026-12-08)

*Flags removed 2026-12-08 (§8): every flag and flag-off check below is history - the feature runs for everybody.*

Albums (B) behind `GALLERIES`, with the 3-gallery cap on from day one (Q 7): with the flag off every new route answers
404 before anything is read, and the touched templates add their markup only inline behind `{% if galleries %}`.
Visibility in G2 is "Only me" or "Anyone with the link" (chosen people and the profile are G3's).

**Built:**
- Write side (§4.1): `CreateGallery` (lock `gallery-owner-<id>`: the cap, a private owner's link only after the
  warning, optional first results), `EditGallery`, `ChangeGalleryVisibility`, `ResetGalleryLink`, `AddResultsToGallery`,
  `RemoveResultFromGallery`, `ReorderGallery`, `PickGalleryCover` (lock `gallery-<id>`) and `DeleteGallery` (owner lock),
  each handler validating before it changes anything. Every one loads through `GalleryRepository::getAlbumOwnedBy()`:
  somebody else's gallery and the photo wall are the one `GalleryNotFound`. Items go through `GalleryItemsAppender`
  (shared by Create and Add): `GetGalleryEligibleResults` keeps the owner's own finishes (tracker or a member of the
  pair/team - `ResultPhotosVisibility::sqlEditableBy()`) with a cover photo and not imported, one statement; duplicates
  are skipped, `MAX_ITEMS` refuses the whole batch (`GalleryFull`), appended at `max(sort) + 1` in the order given. The
  handler answers `GalleryItemsAdded` (added, skipped) for the flash.
- The cap (§8): `GalleryMembershipCap::capOf()` for the handler (the membership row, `isActive()`), `lockOf()` →
  `Value\GalleryLock` (Open / NeverMember / Lapsed) for the pages - the membership is read only for a non-member at the
  cap. `gallery/_lock.html.twig`: "Free players make up to 3 galleries. Members have unlimited galleries." or "5
  galleries · free players make up to 3. Your galleries stay as they are."; the Membership link only behind
  `sells_membership()`. The benefit `galleries` ("Unlimited galleries", 6 locales) in `membership/_benefits.html.twig`,
  `visible: galleries`.
- Read side: `GetPlayerGalleries::ownedBy()` (the owner's albums with item count, cover photo, link state, and how many
  of the asked results each holds), `GetGalleryManageItems::of()` (every item with `Value\GalleryItemState`; "shown" is
  the guest listing's exact conditions on the same fragment), `GetGalleryPickerResults::ofOwner()` (the owner's
  finishes with a photo - `GetSharedResultPhotos::sqlPlayerResults()` - newest first, 60 a page, `in_gallery`,
  `shown_to_others`, the total in the same statement).
- Pages and routes (`src/Controller/Gallery/`, `templates/gallery/`): `my_galleries` (the wall card, the albums, "New
  gallery" or the lock, "Select", a first-run explainer), `my_gallery` (6 locales; the sharing card - Share by link /
  the link with Share and Copy / Open / Stop / Reset / Use the old link again / Paused Confirm, the private warning
  dialog with N; every item with cover, count, state badge; drag or ← → to arrange; make it the cover; remove; Add
  photos; Edit; Delete), `gallery_pick` and `photos_select` (6 locales; `gallery/select.html.twig`, checks on every
  tile, "Only you" on private finishes, "In the gallery" on items, a sticky bar), `gallery_new` / `gallery_edit`
  (`modal-frame` or a full page; iOS and a phone's web: as high as its fields; Android: `data-modal-fullscreen` → Bootstrap
  `.modal-fullscreen` with × and Save in its top bar, at the cap a low window; the private owner's warning is the
  first thing above the fields, `gallery/_private_warning.html.twig`), `gallery_add_to` (the "Add to gallery" modal: albums with a check
  where the picked finishes are, "New gallery" carrying them, or the lock) and the POSTs `gallery_add_items`,
  `gallery_visibility`, `gallery_delete`, `gallery_reset_link`, `gallery_remove_item`, `gallery_cover`,
  `gallery_reorder` (JSON). Every owner route goes through `Services\Gallery\GalleryOwnerRequest` (flag, CSRF token
  `gallery-manage`, limiter `gallery_write` 300 an hour per player; `gallery_reorder` has its own `gallery_reorder`, 120
  a minute - every drag or arrow tap saves the order) and asks `GalleryAccess::canEdit()` - never
  `canView()`, which an admin passes by id. Owner pages send `private, no-store` + `X-Robots-Tag: noindex, nofollow`.
- The token page of an album: the title, the description (`|nl2br`), the finishes in the owner's order (the tiles of
  `result_photos/_tiles.html.twig` with `open_results` / `add_to_gallery: 'none'`), Manage → `my_gallery`; the card
  draws the album's title (G1's `GetGalleryCard`, unchanged).
- Add to gallery: the viewer's menu (`photo_viewer_controller.js`: "Add to gallery" between Open the result and
  Report; per item `data-result-url` / `data-report-url` / `data-add-url` win over the element's values, an item's
  empty one hides that entry, an item with none hides "⋯"), the result (`puzzle_result/_menu.html.twig`), the own grid's
  "Select" (`result_photos/grid.html.twig`). A modal that saved answers `gallery/_saved_stream.html.twig`: the modal
  closes and the page refreshes with the flash, or - New gallery - the new gallery opens (a `visit` stream action in
  `assets/turbo-stream-actions.js`, own paths only).
- Native: `my_gallery`, `gallery_pick`, `photos_select` never kept (`NativeSnapshotPolicy`) and without pull-to-refresh
  (`NO_PULL_TO_REFRESH_EXACT_ROUTES`, both apps' bundled path configuration regenerated); `player_photos` stays class B
  with one more plain link ("Select"); `photos_select` in `NativeTitlesTest`.
- Tests: `GalleryAlbumHandlersTest` (cap free / member / lapsed, private link, G3 visibilities refused, eligibility,
  first results, `MAX_ITEMS`, reorder, cover, tokens, Paused, edit/delete, result deletion), `AlbumFlowTest` (the walk
  in a browser kernel: explainer, New, picker, arrange, cover, share, guest page, remove, delete, the modal and its
  stream answers, D3 on read, a moderator removal, owner-only pages, the lock in the apps, the private warning),
  `GetGalleryManageItemsTest` (every state and its agreement with the guest listing), `PhotoGallerySelectScriptTest`,
  `PhotoGalleryOrderScriptTest`, `PhotoViewerItemsScriptTest` (harnesses), `GalleryPagesQueryBudgetTest`
  (`my_galleries` +2, `my_gallery` +2, `gallery_pick` +2, `photos_select` +1, an album's token page 3 for a guest),
  `GalleriesFlagOffTest` (every new route 404s, the benefit listed only while on), and new cases in
  `PrivateProfileCanaryTest` (albums by link), `HtmlEscapingCanaryTest` (title and description),
  `NativeAppPurchaseCanaryTest` (My galleries and New gallery at the cap offer nothing in the apps),
  `GalleryAccessCanaryTest` (an album's 404 matrix on `/g/`, the page and the card - Only me, reset, hidden by
  moderators, Paused - and no secret puzzle, needing verification or imported finish on its page or card),
  `BlocklistCanaryTest` (an album of a blocked player either way, a pair with a blocked player in somebody's album),
  `CopyPhotosPrivacyCanaryTest` (an album's token page and the owner's album pages), `SerializedByLockMessagesTest`
  (creates, deletes and the wall's sharing of one owner share `gallery-owner-<id>`: two creates never pass the cap).

**Acceptance (§10.3 G2):** a free player's 4th gallery is refused with the lock, a member's allowed; a lapsed member
keeps hers (and can fill and share them) and sees the lapsed line; the order survives a reload; deleting a result
removes its item (FK cascade); a moderator photo removal leaves the item with its other photos; the owner edited out of
a pair/team result: the item is gone for others and reads "No longer your result" for the owner - all pinned in
`GalleryAlbumHandlersTest` / `AlbumFlowTest`.

**Deviations from this doc (the code wins):**
- Paths: the pages `my_gallery`, `gallery_pick`, `photos_select` have the six localized paths; the modals and POSTs use
  `/{_locale}/my-galleries/{galleryId}/…` (`/{_locale}/my-galleries/new`) - owner-only, noindex, never shared.
  `gallery_add_to` is `/{_locale}/add-to-gallery?results=a,b` (also `results[]` from the select form) - no `{resultId}`
  path parameter, one route for one and many.
- `gallery_visibility` is a POST only: who sees an album is chosen on the sharing card of `my_gallery` (the
  `photo_wall` pattern of G1) and on New gallery's radio rows; no separate GET modal. The private warning on `my_gallery`
  is a static Bootstrap dialog with N (the G1 precedent); on New gallery it is the same dialog re-rendered (422) with
  "Share by link" as the confirm. From "Add to gallery" (`?results=`) it names N - the photos of the picked finishes a
  guest with the link would see (`GetGalleryEligibleResults::countsForNewGallery()`, the owner page's "shown" rule) -
  and "N finishes go into it." counts only the eligible ones; with no finish picked (or none shown) its text names
  "the photos in this gallery that you show to others" (`text_new`).
- New / Edit gallery on iOS is the web's window (as high as its fields) with × in its header and Cancel / Create in its
  footer, and the visibility as radio rows - not §6.7's Cancel / Create in the sheet header with a checkmark list
  (TODO; for the native walk).
- `GalleryItemState` has two reasons more than §3.2's five badges: `NoPhoto` (every photo taken off) and
  `PrivateTeammate` ("A player of this result keeps their profile private" - the switch is on, another member is
  private, so the everyone fragment hides it).
- Lapsed = a membership row that is not active (an ended subscription, grant or free trial): a trial-only player at the
  cap reads the lapsed line, a player with no row the never-member line. (`badges.shelf.explainer.lapsed` shows its line
  to every non-member; galleries tell the two apart.)
- `GetPlayerGalleries::ownedBy()` takes the owner's privacy from the signed-in profile instead of reading `is_private`
  in SQL; the wall card keeps `GetGallery::photoWallOf()` - `my_galleries` is +2, not +1.
- The viewer's "Add to gallery" on a tiles grid is offered for the results the viewer tracked, and for every result on
  their own photo grid (`add_to_gallery: 'all'`) - `SharedResultPhoto` carries no team, so a pair result a member did
  not track has no entry on other people's grids (it has on the own grid, the result and `photos_select`; TODO).
- No new tiles partial for "the `gallery` variant": the token page keeps `_tiles` with G1's `open_results` (no result
  URL, no player id, no profile link for a masked owner) and `add_to_gallery: 'none'`; the owner's page has its own
  per-finish tiles.
- The picker pages hold 60 finishes; a selection lives on one page (TODO). The checks are always visible on every
  platform (no Android long-press to start a selection - TODO).
- After "Add to gallery" the flash says how many went in and were skipped; the "Show these photos to others?" sheet
  and the owner bar's readiness count are G3's (§4.1 prompt) - until then the owner page greys such items with
  their reason.
- New and Edit gallery are Symfony forms: their own (stateless `submit`) CSRF token, then only the `gallery_write`
  limiter (`GalleryOwnerRequest::limitWrite()`); every other owner POST checks the session token `gallery-manage`.
- The arrange controller has ← / → buttons next to the drag (keyboard; phones where a long-press drag is awkward), like
  the page sections editor.
- The `gallery_write` limiter (§4.3, no phase named) is in G2.

**Browser walk (web, 2026-12-08, a clone of the dev database, migrations already current there; two walk-only players
created in the clone - a free player with 16 finishes with photos, 13 shown to others, and a lapsed member with 5
albums; the clone's photo files are not in the dev storage, so tiles show the placeholder):** My galleries empty (the
explainer) → New gallery in the modal (desktop dialog, phone sheet) → the empty album → `photos_select`, 12 picked (3
"Only you"), the bar → "Add to gallery" modal → "12 finishes added to the gallery." → `my_gallery` (3 greyed "Only you
see this", 9 photos shown) → → moved one later, the order survived a reload → cover picked → Share by link (the link
with Share / Copy / Open / Stop / Reset) → a guest on `/g/` (9 photos, title, the two-line description, noindex) on
desktop and phone → two more albums → the lock with Membership (phone) → the viewer's ⋯ "Open the result / Add to
gallery" on the own grid (phone) → "Add to gallery" on the result (the modal with "Already in it" and the lock) → the
lapsed member's line "5 galleries · free players make up to 3. Your galleries stay as they are." → the empty picker
("Add a photo to a result first.") → Edit gallery with an Android app user agent: the full-screen dialog with × and Save.
Flag off: the branch and the base commit (`e6c272aae`) served the same clone with `GALLERIES=0`; the own photo grid,
a puzzle's photos, the own result, the own profile and the hub, guest and signed in, were identical after normalising
per-request values (ports, nonces, render time, server-now) - Live Component ids and checksums included; `my_galleries`
404s on both.

**Not walked here (native, for the orchestrator):** the New / Edit gallery sheet on iOS (keyboard over the title
field, swipe back with a sheet open), the Android full-screen dialog (keyboard, system Back closes it first, the native
top bar above it), `photos_select`'s sticky bar above the iOS 26 glass tab bar and Back leaving it on Android, long-press
drag on `my_gallery` in both apps (and that it never starts a scroll or pull-to-refresh), pull-to-refresh off on
`my_gallery` / `gallery_pick` / `photos_select`, the viewer's "Add to gallery" opening the modal over the viewer (iOS
swipe-down, Android Back), the private warning dialog on `my_gallery` with Android Back, the lock without a membership
link in a binary that does not sell, the `visit` after New gallery pushing one screen (Back returns to My galleries),
My galleries from the You page, the "Add to gallery" modal at the cap in a binary that does not sell (no Membership
link), New gallery from "Add to gallery" for a private player - the warning with N in the iOS sheet and in the Android
full-screen dialog (system Back closes it first) - and the iOS sheet's ×-in-header / Cancel-Create-in-footer layout
(the deviation above).

**Review fixes (2026-12-08):** album cases in `GalleryAccessCanaryTest`, `BlocklistCanaryTest` and
`CopyPhotosPrivacyCanaryTest`; New gallery's private warning names N and "N finishes go into it." counts the eligible
ones; the token page's tiles pass `add_to_gallery: 'none'`; `gallery.my.lead` reworded ("Your photo link and your
galleries.", 6 locales); `gallery_reorder` has its own limiter (120 a minute) so arranging a large album never spends
the other changes' 300 an hour; the lock key of the owner's gallery messages pinned (`SerializedByLockMessagesTest`) and
two creates started below the cap pinned (`GalleryAlbumHandlersTest`). Browser walk of the warning with N: a private
walk player, New gallery from "Add to gallery" in the modal.

## As built (G3, 2026-12-08)

*Flags removed 2026-12-08 (§8): every flag and flag-off check below is history - the feature runs for everybody.*

Chosen people, the profile, "Show these photos to others?" and gallery reports, behind `GALLERIES`: with the flag off
every new route answers 404 before anything is read and the touched pages are byte-identical (walked, see Verified).

**Built:**
- Visibility: `GalleryVisibility::offeredForAlbums()` = all four (Only me, Only people I choose, Anyone with the link, On my
  profile) - New gallery's radio rows, `gallery_visibility`, `CreateGallery` / `ChangeGalleryVisibility`. The photo wall
  keeps its own rules (link or nothing). Neither Chosen nor the profile needs a private owner's warning (both need the
  allow list for a private owner); leaving the link for Chosen ends it ("Stop sharing?" asks first), and so does leaving
  it for a private owner's profile - a public owner's profile album opens for everybody, the old link too, so that switch
  asks nothing (`GallerySharingFlowTest`). The profile never turns into a link (entering the link takes a new token,
  D15 - pinned in `GalleryAlbumHandlersTest`).
- Chosen people: `ShareGalleryWith` / `StopSharingGalleryWith` (lock `gallery-<id>`, the `ShareCollectionWith` rules:
  yourself and repeats do nothing, ≤ `GalleryViewer::MAX_PER_GALLERY` = 200, no block check on write), `GetGalleryViewers`
  (with `seesProfile`; a chosen person private to the owner - anybody can choose a private player by their code - is a
  masked row: "Hidden Puzzler" + code, no name, picture, country or profile link, `PrivateProfileAccess` in SQL; the same
  fix in `GetCollectionViewers`, review 2026-12-08). Pages (`src/Controller/GallerySharing/`, `templates/gallery_sharing/`): `gallery_sharing`
  "Who can see “…”" (the collections' player picker and favourites one tap away, where the album stands with "Show it
  to them only" when it is not Chosen yet, and for a private owner "X won't see it: your profile is private and X is
  not on your list" with **Add to my list** - `gallery_sharing_allow_profile` dispatches the allow list's own
  `AllowPrivateProfileViewer` behind its own gate (members; a lapsed private owner gets the link to
  `private_profile_viewers`), never an unmask behind her back), `gallery_sharing_add` / `_remove`. Choosing people is
  free (custom collections' is members-only; nothing in §8 makes it so here).
- "Shared with you" on `my_galleries`: `GetPlayerGalleries::sharedWith()` - the Chosen albums naming the player that
  they may open (not hidden, no block either way, the owner unmasked for them), each a card into the gallery page by its
  token (`data-turbo="false"` on the web).
- The profile: `GetPlayerProfile::byId()` folds `has_profile_galleries` into its own statement (the `artistPages`
  precedent; `false` with the flag off) - for the owner any album of theirs "On my profile" or Chosen, for anybody else
  an album "On my profile" or Chosen naming them, never while the profile is masked for them, never with a block either
  way, never hidden. Only then `GetPlayerGalleries::onProfile()` reads the row (one statement). The row
  (`gallery/_profile_row.html.twig`, under the photo row): "Galleries · N · See all", a strip of cards (cover, title,
  photos shown to this viewer); the owner's own row adds "New gallery" / "My galleries" and marks Chosen ones - also a
  private owner's, whose photo row stays hidden for them; an owner without one sees a one-line hint (no statement).
  Non-owners never see an album that shows them no photo. `player_galleries` (`/en/player-profile/{id}/galleries`, 6
  locales, `PlayerGalleriesController`, noindex): the profile's gates (blocked → `GetPlayerProfile` 404, masked private
  → 404 like `player_photos`) before anything else.
- Covers and counts on the row, `player_galleries` and "Shared with you" use the guest listing's exact conditions
  (`AlbumItemsSource` + `listedPhotos()`: D3 on read, not needing verification, a tracker, `sqlShownInOwnersGallery()`
  for the viewer - every other member masked for them -, `HiddenPlayers` on tracker and team; the owner's own view the
  everyone fragment) - pinned against the gallery page for a guest, a stranger, the friend on the allow list (also after
  he blocks the private teammate) and the owner (`ProfileGalleriesParityTest`). An album listed for who the viewer is (a
  Chosen one, or any of a private owner's for her allow list) calls `GalleryAccess::noteSharedGalleryShown()` (→
  `no-store`; `GalleryAccessCanaryTest` reads the lock itself, with a public owner's profile album as the control).
- The prompt (§4.1): `ResultPhotosPublicSwitch` - the one writer of a result's "Show to others" switch, extracted from
  `SetResultPhotosPublicHandler` (which now calls it) - and `ShowResultsPhotosToOthers(playerId, galleryId)` (lock
  `gallery-<id>`): the handler reads the album's items itself (`GetGalleryShareReadiness`, never ids from a browser) and
  switches on only group (a) - the owner's own tracked finishes of this album with the switch off. `GalleryShareReadiness`
  is built from `GetGalleryManageItems`' states, so the prompt, the badges and the bar agree: (a) `OnlyYou` (counted:
  photos · finishes, two plural keys), (b) `TeammateDecides` / `PrivateTeammate`, (c) `NeedsVerification` /
  `HiddenPuzzle` (one line each, never counted). `gallery_show_photos` (GET the prompt - the page's modal or a page of its
  own - and POST `decision=show|keep`; "Keep them only mine" writes nothing, so "Show all older photos" in Edit profile
  stays as it was). It opens by itself after the album becomes shared (`gallery_visibility` → `my_gallery?prompt=1`, a
  static dialog with `autoshow-modal`), after finishes only the owner sees go into a shared album (`gallery_pick` →
  `?prompt=1`; "Add to gallery" in the modal turns the modal into the prompt), and after New gallery with picked finishes;
  `my_gallery`'s sharing card has the line "N photos are only yours and stay out of it" + Show them, and the gallery
  page's owner bar says the same (§5.4; one statement more, for the owner of an album only).
- `my_gallery`'s sharing card: a state per visibility (Paused / the link / Chosen → Choose people + Stop sharing / On
  your profile (+ "only the people on your list" for a private owner) + Open my profile + Stop sharing / Only me) and
  "Change who sees it:" with the other ways (the link through the private warning dialog when needed). The gallery
  page's owner bar: the link / "Only the people you chose see this page." / "Everybody who sees your profile sees this
  page." / off, the readiness, and "Moderators hid this gallery. Only you can see it for now."
  (2026-12-24: a quiet line under the title with Manage, `gallery/_owner_line.html.twig`; hidden and Paused are the page's
  one notice instead); Share for everybody exactly
  where anybody with the link may open it (`GalleryAccess::isOpenToGuests()`: a working link, a public owner's profile
  album).
- Reports (§4.3): `ReportedContentType::Gallery`, `report_content` takes `gallery`, `ReportContent::$galleryProof`. One
  matrix: `GalleryAccess::mayReport(GalleryView, bool $proofValid)` (the §3.2 matrix for the row's viewer - the
  reporter, read by `GetGallery::byIdFor()`; a link only with a valid `GalleryReportProof`, never the owner, never a
  guest) is checked by the controller before anything renders (GET too) and again by the handler; `canView()` uses the
  same private `opensFor()`. No "Inappropriate picture" for a gallery (its words; its photos are reported as results).
  The gallery page's footer: "Report gallery" (`/en/report/gallery/{id}?proof=…`; a guest goes to sign in with that
  address as `return` and reads "Are you in a photo and have no account? Write to support@…") and, signed in, "Block
  this player". The copy keeps the owner, id, source, visibility, title and description - never the token. Admin:
  `GetContentReports` reads the gallery live (`ReportedGallery`: hidden, visibility, current token for "Open the
  gallery" on link / profile ones), **Hide gallery** / **Show again** (`admin_hide_gallery`, `hide=1|0` →
  `HideGalleryByModerators` / `ShowGalleryAgainByModerators`, `ModerationActionType::GalleryHidden` /
  `GalleryShownAgain` on the owner's history; idempotent; the report stays pending). A new edit never unhides.
- "Block this player" (`block_by_content`, `POST /{_locale}/block/gallery/{id}` + the proof, CSRF `block_by_content`):
  the same `mayReport()` rule, then `BlockUser` for the owner, home with the flash.
- Translations (6 locales): `gallery.visibility.chosen|profile`, `visibility_hint.*`, `my.shared_with_you_*`,
  `page.owner_bar_chosen|profile`, `page.footer_shared`, `page.report`, `page.report_without_account`, `profile.*`,
  `manage.chosen_state` … `readiness`, `flash.chosen|on_profile`, `show_photos.*`, `photo_wall.hidden_by_moderators`,
  `content_report.*.gallery`, the new root `gallery_sharing.*`.
- Native: `gallery_sharing` and `gallery_show_photos` never kept (`NativeSnapshotPolicy`), `gallery_sharing` without
  pull-to-refresh (both apps' bundled path configuration regenerated), `player_galleries` in `NativeTitlesTest`.
- Tests: `GallerySharingHandlersTest` (choosing people, the prompt switching only the owner's own tracked finishes of
  this album, the moderators' hide, a gallery's report: no proof / made-up / reset proof refused, own refused, chosen
  and private-profile matrix, hidden and blocked refused, no token in the copy), `GallerySharingFlowTest` (chosen people
  end to end incl. blocks either way, the private owner's "won't see it" + Add to my list, the profile row's gates, the
  prompt with 2 private + 1 teammate-added finish, report + admin hide + banner, block from the gallery),
  `ProfileGalleriesParityTest`, a G3 matrix in `GalleryAccessCanaryTest` (profile / chosen on `/g/`, the page and the
  card for a guest, a stranger and the chosen person: blocks both ways, private owner with and without the list, Only
  me with a chosen row, hidden; `no-store` on every view), cases in `BlocklistCanaryTest`, `PrivateProfileCanaryTest`,
  `CopyPhotosPrivacyCanaryTest`, `HtmlEscapingCanaryTest`, `PlayerProfileQueryBudgetTest`
  (`testAGalleriesRowCostsOneStatement`), `GalleryPagesQueryBudgetTest` (`my_galleries` +3), `GalleriesFlagOffTest`
  (every new route), `GalleryAlbumHandlersTest` (Chosen / profile offered).

**Acceptance (§10.3 G3):** the full `GalleryAccessCanaryTest` matrix; the prompt switches only tracked results of this
gallery (`GallerySharingHandlersTest`, `GallerySharingFlowTest`); the report lands in admin and an id without proof is
refused (GET and handler); a hidden gallery 404s for others and shows a banner to the owner.

**Verified:**
- Statements: the profile +0 without a galleries row and +1 with one, guest and signed in (`PlayerProfileQueryBudgetTest`,
  the pinned numbers unchanged, dated comment); `my_galleries` baseline + 3; `my_gallery` +0 (the readiness comes from
  its items); the gallery page +1 for the owner of an album only (`GalleryPagesQueryBudgetTest`: baseline + 4).
- §4.3 "verify the blocklist page's masking when building": it did not mask - `GetUserBlocks::forPlayer()` read the raw
  name, code, avatar and country. It now selects `PrivateProfileAccess::sqlIsPrivate()`; with galleries on a masked
  entry is the site's masked row - "Hidden Puzzler" + the code (as the favourites list and a masked profile's title), no
  name, no picture, no country. A block outranks the allow list, so this also applies to a friend who blocks a private
  player (`PlayerBlocklistTest` and the canary `testTheBlocklistShowsHerMaskedToAStrangerWhoBlockedHer` pin it). The
  unblock form keeps the player id in its action (the same id is in the shared gallery's image paths - G1's accepted
  limit, §3.5). *E3 changed both: no code on a masked row, unblock by the block's own id ("As built (E3)").*
- Flag off: the branch with `GALLERIES=0` and the base commit (`93584ab56`) served the same walk clone: the owner's and
  a private player's profiles (one with an album On my profile), the hub, Edit profile and the blocklist (a masked
  entry), a player's photos, guest and signed in - identical after normalising per-request values; the first try
  differed in the blocklist's whitespace (a `{% set %}` line), fixed by keeping every tag on the existing lines.

**Browser walk (web, 2026-12-08, a clone of the dev database - migrations already current; five walk-only players and
nine copies of real-shaped finishes seeded in the clone; the clone's photo files are not in the dev storage, so tiles
show the placeholder):** New gallery with the four rows → Only people I choose → the people's page → Walk Friend chosen →
all six finishes added from the picker → the prompt opened by itself ("3 photos · 3 finishes", the pair line) → Show
them (the owner's own three switched, the friend-added pair result untouched); the friend: "Shared with you", the
owner's profile row, the gallery page on a phone with Report / Block; a stranger: the one 404; a private member: chose
a stranger → "won't see it" → Add to my list → the stranger's "Shared with you"; the friend reported the gallery
(whole page from the token page) → the admin's section with Hide gallery → the friend 404, the owner's banner → Show
again; the friend blocked a private owner from her link album (the native confirm asks; Cancel stays) → home, the
album 404, her blocklist entry "Hidden Puzzler #WALKPRIVATE"; "Add to gallery" in the modal on a phone with a private
finish into the shared album → the modal turned into the prompt (a sheet, "1 photo · 1 finish") → Keep them only mine
closed it and wrote nothing; a guest: no row on her profile, `player_galleries` 404; the allow-listed stranger: her row.
Screenshots in the PR.

**Deviations from this doc (the code wins):**
- Paths: `gallery_sharing` is `/{_locale}/my-galleries/{galleryId}/people` (+ `/people/{playerId}/add|remove|allow-profile`)
  and `gallery_show_photos` `/{_locale}/my-galleries/{galleryId}/show-photos` - owner-only, noindex, the G2 pattern
  (§6.1 had `/en/who-can-see-gallery/{galleryId}`).
- `GalleryShareReadiness` is a result built from `GetGalleryManageItems` (`GetGalleryShareReadiness::of()` = that one
  statement); `my_gallery` counts it from the items it already read (§5.2 planned + 1). Group (b) includes
  `PrivateTeammate` (a teammate's private profile hides the finish; the owner cannot switch it).
- `ShowResultsPhotosToOthers` holds the gallery's lock only, not each result's `result-photos-<id>` (the form's
  `SetResultPhotosPublic`): the owner answering the prompt while saving that result's edit form in another tab could
  race on the `result_media` row (TODO).
- The prompt on `my_gallery` is a static dialog (the G1/G2 warning precedent) opened by `?prompt=1`; from the "Add to
  gallery" modal the modal itself turns into the prompt (a frame answer; the "added" flash shows when it is answered).
- Choosing "Only people I choose" (New gallery or the sharing card) lands on `gallery_sharing`, not on the prompt; the prompt is
  then on `my_gallery`'s line.
- `gallery_show_photos` GET with nothing left to switch redirects to `my_gallery` (never "0 photos"); changing a
  working link to "Only people I choose" or the profile asks first ("The link stops working at once"), like Stop sharing.
- The owner's profile row lists their On-my-profile and Chosen albums (Chosen marked) even without a photo shown;
  others see only albums showing them a photo - the EXISTS does not count photos, so a profile can read a row that
  shows nothing (accepted: +1 statement, no row).
- `has_profile_galleries` inlines the viewer id (the statement drops null parameters) and reaches `GalleryAccess` and
  `GalleriesFeature` through service closures (`GalleryAccess` → `RetrieveLoggedUserProfile` → `GetPlayerProfile`).
- `admin_hide_gallery` is one route with `hide=1|0` (no separate show route); the hide does not resolve or link the report
  (`ModerationAction.report` is a chat report; the Remove photo precedent).
- "Block this player" on the gallery page asks with a native confirm (`onclick`), not `data-turbo-confirm`: on the web
  the token page is no Turbo document, where Turbo's confirm never asks.
- `block_by_content` answers home (the gallery is a 404 for the blocker afterwards and a token page's `Referer` is the
  origin only). E3 adds `event_photo`.
- G1's loose end decided: sharing a moderator-hidden photo wall changes nothing and says so ("Moderators hid the page
  with your photos. Only you can see it for now." - flash and a banner on `photo_wall`; its photos stay where else they
  show, so never "your photos are hidden").
- **Hidden by moderators, for the owner** (2026-12-25, `gallery/_hidden_notice.html.twig`): `my_gallery` and `photo_wall`
  show only that notice with "Write to us", no sharing card, no way to share, no "shown to others". One thing stays: whoever
  had shared it (any visibility but `only_me`) gets "Stop sharing", and it stays theirs also when moderators show it again.
- The 404 page's "If someone shared it with you, sign in" returns to `my_galleries` ("Shared with you") - never to the
  token page (§5.4's "then return" in the apps lands there too).
- On the web the token page is not a Turbo document (G1), so "Report gallery" (a `modal-frame` link) opens the report as
  a whole page there; in the apps it is the modal.
- The gallery page's footer says "This page is not found in search." for Chosen / profile albums ("Shared by link." only
  for links).
- `GetPlayerGalleries` left the `SuspiciousTimeQueryCoverageTest` / `TrackerlessTimeQueryCoverageTest` lists: it now
  carries both markers (`onProfile()` / `sharedWith()`); `ownedBy()` stays owner-only as before.
- `NativeTitlesTest` covers `player_galleries` and `gallery_sharing` (an album of the signed-in member, made once).
- Legal texts: not changed - the proposal (English, where each line goes, fitted to the E2 proposal) is named in the PR;
  `privacy-answers.md` unchanged (the PR says what changes there; Jan decides).

**Not walked here (native, for the orchestrator):** `gallery_sharing` in both apps (the TomSelect picker and keyboard,
no pull-to-refresh, never kept: Back after Remove shows the list without them), the prompt as the iOS sheet and the
Android dialog (system Back closes it first; `autoshow-modal` on arrival from `?prompt=1` without a blip), the "Add to
gallery" modal turning into the prompt (iOS sheet / Android), "Change who sees it" buttons and the private warning
dialog from Chosen / profile, the profile's galleries row scrolling sideways (iOS / Android, a kept profile refreshed in
place shows a new album), `player_galleries` native title, a chosen viewer opening a `/g/` link signed out in the app
(the sign-in, then My galleries "Shared with you"), "Report gallery" as the modal over the gallery page in the apps, and
"Block this player" from a gallery (the screen stack after the redirect home).

**Review fixes (2026-12-08, second review):** the people page named a private player chosen by her code (anybody may
choose people, the search finds her id masked) - `GetGalleryViewers` and `GetCollectionViewers` now mask her in SQL
(`PrivateProfileCanaryTest`); "On my profile" from a public owner's link asks no "Stop sharing?" (the link keeps
working there); the shared-cache lock also covers a private owner's profile albums for her allow list (read through
`GalleryAccess::hasShownSharedGallery()` in `GalleryAccessCanaryTest`, which also pins "Report gallery" by id: a link
never without its proof, Chosen / profile exactly when the album opens); `gallery_sharing` in `NativeTitlesTest`. The
allow list page's own list (`GetPrivateProfileViewers`, members only, older) has the same shape - `docs/TODO.md`.

## As built (E3, 2026-12-08)

*Flags removed 2026-12-08 (§8): every flag and flag-off check below is history - the feature runs for everybody.*

Community uploads and their moderation, behind `EVENT_PHOTOS` + the kill switch `EVENT_COMMUNITY_UPLOADS` (both off in
production; code default 0, no `.env` line, `.env.test` 1). **Keep `EVENT_COMMUNITY_UPLOADS` off in production until the
event-photo lines (with their (E3) bullets) are in the legal texts in force, and never in a store review week** (UGC,
§10.3). No legal text changed: E2's proposal already carries the (E3) bullets; one sentence was added to it (below).

**Built:**
- Write side: `AddEventPhoto` / `RecordEventPhoto` take `EventPhotoKind::Community` for any signed-in player - always open
  while the event is publicly visible (Q 3: no closed state, no word about secret puzzles), refused otherwise and with the
  kill switch off (`EventCommunityUploadsClosed`, a 404, the upload let go). The E2 flow unchanged: the browser's UUIDv7
  `photo_id` (idempotent attach), `PhotoStash::restore()` for this player, **always** `toJpeg()` + the bytes re-read,
  `competitions/<event>/community/<uuid7>.jpg` (no player id), the stash token let go. The cap
  `COMMUNITY_PER_PLAYER_PER_EVENT` = 50 (every stored row) - a cheap count before the work and again in `RecordEventPhoto`
  under the event's lock, together with the visibility and the switch. `held_for_reveal` = `EventPhotosHold::isOn()` as
  for Official photos.
- The hold (D16, Q 11) for Community uploads: `GetEventPhotos::sqlUploads()` lists for anybody but the team the
  viewer's own uploads always (also hidden or held - their tile has **no mark of the hold**, their count includes it) and
  others' only when not hidden, not held while the hold is on and with no block either way; the team (manage mode) every
  upload, held ones marked "Shown to everybody once every puzzle is revealed", and the organiser tools line over the
  Community tab ("N photos wait until the puzzles of X are out: until then only the event's team and the players who
  added them see them", Reveal / Publish links). `hasPhotos` (`GetCompetitionEvents`) and the card count every upload
  everybody sees (`EventPhotosHold::sqlShownToEverybody()`, no kind filter any more).
- Read side: `GetEventPhotos::community()` is **one statement** - the finishes' listing (`GetSharedResultPhotos::
  communityOfCompetitionListing()`) + an `upload` part, `UNION ALL`, newest first (a finish by its solve, an upload by its
  upload), paged per photo; rows become `SharedResultPhoto` (`GetSharedResultPhotos::photoFromRow()`, extracted) or
  `Results\CommunityEventPhoto`. `summary()` folds the upload counts into its one statement (+ hidden and held for the
  team): a guest's page is still the event + 2. `cardFacts()`'s Community part is `communityCard()` - finishes' covers
  and uploads everybody sees in the tab's order (`cardOfCompetition()` removed); the page computes the og:image version
  from its own rows as before (an upload counts as a cover).
- Masking (Q 4): the outer select nulls the uploader's id, name, code, avatar and country when they are masked for the
  viewer - `PrivateProfileAccess::sqlIsPrivate('uploader')`, or (manage mode) a block either way - never for their own
  photo. The tile credits "A puzzler" with no link, no id in any `data-*`, the image URLs carry none. Blocks are read
  from `user_block` **both ways** for the viewer id given (not `HiddenPlayers`, which holds only the blocker's side and
  nothing without a request) - the same SQL for the page and for `seenBy()`.
- Pages (`templates/event_photos/`): the Community tab gets `_upload.html.twig` with `kind: 'community'` (own route
  `event_photo_attach_community`, own session token `event_photos_upload_<id>`, the player's rights text, the cap text,
  a private uploader's note "people who may not see it see your photos credited as “A puzzler”"; rights asked once per
  player and event - `hasCommunityFrom()`, one statement more for a signed-in viewer while uploads are open), a guest's
  "Sign in to add your photos", the mixed grid (`items`: finish groups and `_community_upload_tile.html.twig` in one
  `rp-grid`), the team note naming photos too, and the footer "Sign in to report a photo" (guests) + "Are you in a
  photo and have no account? Write to support@…" on both tabs. Each upload: its own viewer (per-item `data-report-url`),
  the credit and date, a ⋯ menu - Delete (uploader), Hide / Show again (team), Report photo + Block this player
  (anybody else signed in; a guest: Report → sign in), every form back to the same address with `replace`; the uploader
  sees their hidden photo marked "Hidden from the event by the organiser. It stays in your uploads."
- Official photos get "Report photo" in the viewer for a signed-in viewer off the team (TODO ticked).
- Routes: `event_photo_attach_community` (`/en/event-photos/{id}/community/attach`, JSON, limiter
  `event_photo_upload_community` 30/h per player), `event_photo_hide` / `event_photo_unhide`
  (`/en/event-photos/photo/{photoId}/hide|unhide`, team, `HideEventPhoto` / `ShowEventPhotoAgain` under the event's
  lock, idempotent, Community only - `EventPhotosManagement::communityPhotoOf()`), `event_photo_delete` now also the
  uploader's (their token), `admin_remove_event_photo`.
- Uploader delete (§4.2): `DeleteEventPhotoHandler` - a Community photo by its uploader or an admin only (the team
  hides); while a pending report names it (`ContentReportRepository::hasPendingAbout()`) the row stays with
  `removed_by_uploader_at` (gone for everybody, its uploader too; every reader drops it) and the object with it;
  `ResolveContentReportHandler` deletes both once the last pending report about it is resolved or dismissed.
- Reports (§4.3): `ReportedContentType::EventPhoto`, `report_content` takes `event_photo`; ONE rule
  `GetEventPhotos::seenBy(photoId, viewerId)` (publicly visible, not removed, not hidden, not held while on, not their
  own, no block either way) is checked before the form renders and again in `ReportContentHandler`; the copy names the
  photo + kind, the event and the uploader (admins), `photo_path` the stored path, `reported_player_id` the Community
  uploader (null for Official). `ContentReportReason::Privacy` "Shows me without my consent" on every form while
  `EVENT_PHOTOS` is on (form option `privacy_reason`; off = the form as before). Admin: `GetContentReports` reads the
  photo live (`ReportedEventPhoto`), the dashboard shows it with "Open the event's photos" and **Remove photo** →
  `RemoveEventPhotoByModerators` (row deleted, `DeleteEventPhotoFiles` after the commit, `ModerationActionType::
  EventPhotoRemoved` on the uploader's history with the path; no purge, Q 8 - TODO kept).
- Block from content: `block_by_content` takes `event_photo` (gated per type: `EVENT_PHOTOS` for it, `GALLERIES` for a
  gallery), the uploader by `seenBy()`, back to the page (`return`) else the event's photos; an Official photo = 404. The
  blocklist's masked row shows with `galleries or event_photos`.
- Notification (Q 9, §4.8): `NotificationType::EventCommunityPhotosAdded`, `notification.target_competition_id`
  (generated migration `Version20261208102106` against a scratch database, Doctrine's full index swapped for the
  partial `custom_notification_fk_target_competition_id`, mirrored in `tests/bootstrap.php`, registered in
  `docs/database-indexes.md`). `EventPhotoNotifications::added()` from `RecordEventPhotoHandler` (its transaction, the
  event's lock): every `GetCompetitionOrganisers::playerIds()` player but the uploader, one unread per event
  (`NotificationRepository::hasUnreadEventCommunityPhotosAdded()`), no actor. A `GetNotifications` UNION branch (`FROM
  page notification`) reuses the participant link's event columns (`PlayerNotification::isEventCommunityPhotosNotification()`,
  no new column in the other 18 branches); the row "New community photos at {event}" → `event_photos_by_id?view=community`.
  `PushCategory::Events`; `PushComposer::forNotification()` answers null (an arm in `compose()` keeps the match
  exhaustive).
- Translations (6 locales): `event_photos.community.*` (upload, rights, notes, menu, held line…), `event_photos.page.
  report_sign_in|report_without_account`, `event_photos.notification.added`, `content_report.*.event_photo`,
  `content_report.reason.privacy`.
- Tests: `CommunityEventPhotoHandlersTest` (stored plain JPEG + no id in the path + idempotent, public event / rights /
  cap, the kill switch, the hold for uploader / team / stranger / guest / card / `hasPhotos` and its release, blocks both
  ways + the team's masked view, a private uploader masked, the team's hide, the uploader's delete, the evidence kept
  until the report is resolved, the moderators' removal, reports, one notification per event), `CommunityEventPhotosControllerTest`
  (upload + delete, a guest's view, a private uploader's id nowhere for a guest / stranger / team, hide + the uploader's
  mark, report with "Shows me…" + block a masked uploader and her masked blocklist row, admin Remove photo, the
  organiser's bell row, kill switch off, an event no longer public refuses a valid page's attach, the guest page's card
  with uploads, the open upload's one statement), cases in `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`,
  `CopyPhotosPrivacyCanaryTest`, `HtmlEscapingCanaryTest`, `PushComposerTest` (never pushed); coverage lists
  (`BlocklistQueryCoverageTest` `GetEventPhotos`, `DraftVisibilityCoverageTest` / `SeriesPickQueryCoverageTest`
  `GetContentReports`, `ConvertCompetitionForeignKeyCoverageTest` `notification.target_competition_id` CASCADES - an
  event with Community uploads is refused anyway).

**Acceptance (§10.3 E3):** an upload while a puzzle is hidden is seen by its uploader (no hint) and the team (marked)
only, and by everybody right after the reveal (handler test + walk); a blocked uploader is invisible both ways for
players and visible, masked, to the organiser in manage mode (`BlocklistCanaryTest`); a masked uploader's id is absent
from the HTML and image URLs (`PrivateProfileCanaryTest`, controller test, walk); the organiser gets one unread
notification per event, naming no uploader (handler + controller tests, walk); admin removal deletes the row and queues
the object (`DeleteEventPhotoFiles`; the cached copy expires on its own, Q 8).

**Verified:**
- Statements: a guest's Photos page is still the event + 2 (`EventPhotosControllerTest` / `OfficialEventPhotosControllerTest`
  pins unchanged); a signed-in viewer's Community tab with uploads open + 1 (`hasCommunityFrom()` -
  `CommunityEventPhotosControllerTest::testTheOpenUploadCostsOneStatement`).
- The guest view = the everyone view for uploads too (a guest has no blocks, no allow list, no own uploads), so the page's
  og:image version is the card's (`testTheGuestPagesCardIsTheCurrentCardWithUploads`: an upload beside a finish, the
  guest page's card URL answers the kept, cacheable card).
- §4.6: `ConvertCompetitionToSeries` already refuses any `event_photo` row (Community included); the new notification
  FK cascades with the event.
- §4.7: `DeletePlayerHandler` (G0) already deletes the player's Community rows and their objects; the library export's
  `event_photos` section (E2) lists them - not one its uploader deleted while a report waits
  (`GetExportableEventPhotos` drops `removed_by_uploader_at` rows, E2).

**Browser walk (web, 2026-12-08, a clone of the dev database, migrations on the clone only; five walk-only players
seeded in the clone - an uploader, a private uploader, a stranger, an organiser (maintainer of Riverside Puzzle Open)
and an admin; Riverside's Pairs round made unboxed with its results unpublished; headless Chrome driven over CDP,
`--disable-web-security` for the presigned PUT as in E2, the server with `ONLINE_MEDIA_PUBLIC_ENDPOINT` = Garage's
host port and a null mailer):**
- The uploader ticked the rights box and picked 3 photos at once: all three uploaded and attached, stored `held_for_reveal`,
  shown to the uploader as normal (no mark, "3 photos players shared"); a guest and a signed-in stranger saw "No photos
  here yet." (nothing in the HTML); the organiser saw them marked, the held line naming Pairs with "Publish the results of
  Pairs", and one bell row "New community photos at Riverside Puzzle Open".
- Results published: the stranger saw all three, no mark, with ⋯ Report photo / Block this player.
- The organiser hid one ("2 photos … · 1 photo hidden", the tile dimmed and badged); the uploader on a 390 px phone saw
  it with "Hidden from the event by the organiser. It stays in your uploads." and only Delete in its menu.
- The stranger reported one with "Shows me without my consent" (7 reasons) → the admin's dashboard showed the photo,
  "Community photo of Riverside Puzzle Open", Remove photo → the row gone, an `event_photo_removed` action on the
  uploader, "The photo is gone" in the report; the guest page then listed the one photo left.
- The private uploader (phone) read the private note, uploaded one photo credited to herself; the stranger (phone) and
  the organiser saw it credited "A puzzler", her id and name nowhere in the HTML.
- Not like production: no Messenger consumer ran for the clone, so the removed photo's object was not deleted in the dev
  storage (the handler test pins the queued `DeleteEventPhotoFiles`); the walk's objects stay under
  `competitions/0de70000-0000-7000-8000-000000000001/community/`.

**Deviations from this doc (the code wins):**
- §4.2 `RemoveEventPhotoByModerators(photoId, adminId, ?reportId)` "resolves the report if given": it takes a reason, and
  the report stays pending until the admin marks it (the result's Remove photo and G3's Hide gallery precedent).
- Paths: `event_photo_attach_community` is `/en/event-photos/{id}/community/attach` (§6.1 had one attach route), and
  the uploader's Delete uses `event_photo_delete` with their own token `event_photos_upload_<id>` (the team's is
  `event_photos_manage_<id>`).
- §4.3 "The ⋯ menu … has Block this player": a Bootstrap dropdown under each upload tile (Delete / Hide / Report /
  Block), not inside the photo viewer - Block is a POST form; the viewer's ⋯ keeps "Report photo" only.
- `ContentReportReason::Privacy` is offered only while `EVENT_PHOTOS` is on ("on every form" otherwise changes every
  report form with the flags off).
- The team's manage mode lists uploads of a player in a block relation with the team member masked and with Hide /
  Show again only (no Report / Block - `seenBy()` refuses them); the team as a player sees them nowhere else.
- The per-player cap counts every stored row, also a hidden one and one kept as evidence (deleting is the way to make
  room).
- `GetNotifications`' new branch reuses the participant link's event columns (`participant_link_competition_*`) instead
  of four new columns in every branch.
- The Community tab pages per photo over finishes and uploads together (30), as E1's finishes did.
- §3.3 "a public uploader shows avatar and name": the tile credits the name (a profile link) and the date under the
  square - no avatar (the tiles of shared finishes on the Community tab carry no avatar either).
- **Blocking a masked uploader changes G3's blocklist row** (the review of E3): "Block this player" from an upload
  credited "A puzzler" put G3's masked row on the blocker's blocklist - "Hidden Puzzler" + the player's code, and an
  unblock form carrying the player's id - the first place the blocker met the code and id of somebody they knew only
  as "A puzzler" (an event photo's path carries no id). Now a masked row shows "Hidden Puzzler" only - no code, no
  name, picture or country - and "Unblock" goes by the `user_block` row's own id (`GetUserBlocks::forPlayer()`
  `block_id`, no `blocked_id` any more; `unblock_user` `/{_locale}/unblock-user/{blockId}`, `UnblockUser(blockerId,
  blockId)` - an unknown block, somebody else's and an admin one answer the same 404). `user_block` does not record
  where a block came from, so this holds for every masked row, the gallery ones too (G3 showed the code there; its
  owner had shared it anyway). A public player's row keeps its code. Guard: `BlocklistCanaryTest`
  `testBlockingAMaskedUploaderLeavesNeitherIdNorCodeOnTheBlocklist`.
- Review of E3, the smaller points: the team's manage mode marks a team member's own held upload like any other (the
  held line counted it, the tile did not); an event back to draft after uploads offers its team no Report photo /
  Block this player (both would not find the photo); the attach with Community uploads off lets the player's upload go
  before its 404; the event page's inviting Photos card asks for the visitor's photos while Community uploads are on
  and the event is public (`event_photos.event_card.text_invite_upload`, `EventPhotosEntry` `uploads`); a guest's ⋯
  menu names the support e-mail for people without an account right under "Report photo" (§4.3 - the sign-in page
  itself is not changed).
- Re-hold (E2's open point): **Jan accepted it on 2026-12-08** - a released held photo is held again if a hold comes
  back; no fix, revisited only if an organiser hits it. Community uploads use the same formula (§3.3, TODO).
- Legal: the proposal file of E2 gained one (E3) sentence (1b): a Community photo its uploader deletes while a report
  about it is reviewed disappears for everybody at once and its file is kept until the report is resolved.

**Not walked here (native, for the orchestrator):** a player uploading 3 photos on iOS (Photo Library multi-select)
and Android (`FileChooserDelegate`), the app backgrounded during it, no pull-to-refresh while it runs; the upload
tile's ⋯ dropdown in both WebViews (taps, Android Back closes it first); Report photo from the ⋯ and from the viewer as
the modal over the page; Block this player (the confirm, the page replaced - Back must not show the photo); the
uploader's Delete confirm; the organiser's Hide / Show again (the screen stack stays one page); the bell row → the
Community tab; a private uploader's note and the "A puzzler" credit; the Official tab's "Report photo" in the viewer;
after blocking a masked uploader, the blocklist (edit-profile and `blocked_users`) with its "Hidden Puzzler" row and
Unblock (the confirm, the row gone); a guest's ⋯ menu with the support e-mail line wrapping under Report photo.
