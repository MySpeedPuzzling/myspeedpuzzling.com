---
paths:
  - "src/Query/**"
  - "src/Results/**"
  - "src/Component/**"
  - "src/Repository/**"
  - "src/Api/**"
  - "src/Controller/Api/**"
  - "tests/*Canary*"
  - "tests/*CoverageTest.php"
  - "tests/**/*QueryBudgetTest.php"
  - "tests/**/*Canary*"
  - "tests/**/*CoverageTest.php"
---

# Read side: rules every query and listing page must keep

Loaded when you touch queries, results, Live components or the guard tests. These rules cross features: each one is
guarded by a coverage test (a statement or file that does not follow it must be listed with a reason) and/or a
canary test (renders every surface - **add every new surface to it**). The full rule lives in the named feature file
under `.claude/rules/features/` and in its doc.

| Rule | How | Guards | Detail |
|---|---|---|---|
| Blocked players never show | every `src/Query` statement returning other players' identity embeds `HiddenPlayers::sqlExclude()` / `sqlExcludeTeam()` (filter *inside* ranked subqueries); guests, cron, async handlers and `/admin` see everyone | `BlocklistCanaryTest`, `BlocklistQueryCoverageTest` | players.md "Player blocklist" |
| Private players stay masked | select `PrivateProfileAccess::sqlIsPrivate('alias')` (or `sqlIsPublic()`), never raw `is_private`; `PrivateProfileAccess` is the only unmasker | `PrivateProfileCanaryTest`, `PrivateProfileQueryCoverageTest` | players.md "Private profile allow list"; an event's people: the event's name, no profile (`OfficialEntrantsView::entrant()`) |
| A name the organisers hid stays hidden | a public reader of `competition_participant.name` selects `GetPublicParticipantNames::sqlIsHidden()`, prints `PublicNames::name($name, $isHidden)` and orders by `sqlOrder()`; organisers and judges see the real name | `HiddenNamesCoverageTest`, `ParticipantNamesCanaryTest` | `docs/features/competitions-management/hidden-names.md` |
| Suspicious times are neither counted nor timed | leaderboards, ranks, counts, medians, stats, feeds exclude `puzzle_solving_time.suspicious`; only the player's own results show it (badge) | `SuspiciousTimeQueryCoverageTest` | results.md "Suspicious times" |
| A result may have no tracker | `puzzle_solving_time.player_id` is NULL for imported event results (`created_via = event_import`) | `TrackerlessTimeQueryCoverageTest`, `TrackerlessTimeCanaryTest` | events.md "Event results import" |
| An unfinished result is not a solve | counts of solves filter `CountsAsSolve::condition()`, pieces / time sums use `piecesPuzzled()` / `secondsPuzzled()` (`pieces_placed`, `seconds_spent`); timed readers need nothing; only the puzzle difficulty reads one as a censored first try (`censoredFirstAttemptsQuery()`) | `SolvingTimeReadersAreClassifiedTest`, `UnfinishedResultsAreInvisibleTest` | `docs/features/competitions-management/unfinished-results-plan.md` |
| A time's series can come from a series pick | join `cs ON cs.id = COALESCE(c.series_id, pst.competition_series_id)` | `SeriesPickQueryCoverageTest`, `SeriesPickCanaryTest` | events.md "High-frequency series" |
| Drafts and unapproved events never leak | `IsCompetitionPubliclyVisible::SQL_CONDITION` (`SQL_APPROVED` = approval only), `IsSeriesPubliclyVisible`, `IsOrganizationPubliclyVisible` | `DraftVisibilityCoverageTest`, `DraftCanaryTest` | events.md "Organizations + drafts" |
| A loan names people to others only while the owner's lending list is open to them, and never a typed name | a page of somebody's list asks `GetUserPuzzleStatuses::ofOwnerFor()`, never `byPlayerId($owner…)`; `GetLentPuzzles` / `GetBorrowedPuzzles` take who reads: names by `LoanNames`, the note only for the two of the loan | `LoanNamesTest`, both canaries | `docs/features/collections/loan-names.md` |
| Custom field values are private | only `GetCustomValues::forViewer()` / `GetCollectionItemCustomValues`; never in a shared read, a list, the API or a `collection_item` wildcard select | `CustomValuesCoverageTest`, `CustomValuesPrivacyCanaryTest` | my-data.md "Custom fields" |
| A collection item is not always an own puzzle | "my puzzles" asks `OwnedCollectionItem::condition()` / `joinedCondition()` - a collection can be a list (ordered, sold…) | `CollectionItemReadersAreClassifiedTest`, `PuzzlesOnAListAreNotOwnedTest` | marketplace.md "Collection types" |
| A finished item of a To do / Ordered list is the owner's business | a listing or count of a collection asks `OpenCollectionItem::condition()` / `joinedCondition()` | `CollectionItemReadersAreClassifiedTest`, `DoneItemsPrivacyCanaryTest` | marketplace.md "What a collection type does" |
| A shared collection shows only to the people chosen | a page asks `CollectionAccess::canView()` (fails closed); a statement listing collections or their items embeds `CollectionAccess::sqlSharedCustomCollection()` / `sqlSharedMainCollection()` - a block outranks the choice, a private owner needs the viewer on the profile allow list; a page that showed one sends `no-store`; API v1 reports `shared` to the owner only | `SharedCollectionCanaryTest` | marketplace.md "Home collection" |
| A shared gallery shows only to its owner, the people chosen, anyone with the current link, or the profile's audience | a page asks `GalleryAccess::canView()` (fails closed, one row, no statement); its photos come from `GetSharedResultPhotos::ofGallery()` (`ResultPhotosVisibility::sqlShownInOwnersGallery()` - every other member of a pair/team still masked); a list of them (the profile row, "Shared with you") is `GetPlayerGalleries::onProfile()` / `sharedWith()` - the same gate in SQL, a block either way outranks every choice; a page that showed one sends `no-store` | `GalleryAccessCanaryTest`, `GalleryAccessTest` | galleries.md |
| What a collection's page fetches says what the page says | page, list data and rows by id open the collection through `Services\OpenCollection` and draw from `ResolveCollectionRows::facts()`; a value a filter reads goes into the card and `CollectionListData`; both answers `private, no-store`, every refusal the same empty 404. The search finds the comment and the people a row shows to that viewer, nothing else; the list on paper (`collection_print`) opens the same way, with comments for the owner alone. The solved puzzles the same way: `SolvedWindow`, `ResolveSolvedRows`, one statement `GetPlayerSolvedPuzzles::solvedList()` for every shape; the unsolved ones too: `UnsolvedWindow`, `ResolveUnsolvedRows`, rows called by `UnsolvedPuzzleItem::rowKey()` (both, their data, rows and paper, open through `OpenLibraryList`); the wishlist too: `WishlistWindow`, `ResolveWishlistRows`, who could lend worked out over the whole list and told to its owner alone | `CollectionListAnswersTest`, `SolvedWindowTest`, `UnsolvedWindowTest`, `VisitorListsWindowTest`, `WishlistWindowTest`, `VisitorsWishlistTest`; a collection canary asks `CollectionListAnswers::everything()` too | `docs/design-system/long-lists.md` |
| Photos of a player's copy are the owner's alone | read only through `CopyPhotoUrls` (no player id; presigned GET, `private, no-store`); never a `private/copies/` key or a signature on a page, list, API answer or e-mail anybody else opens - a listing shows the published *copies* (`players/<id>/listing-*`) | `CopyPhotosPrivacyCanaryTest`, `CopyPhotosCoverageTest`, `ListingPhotosCanaryTest` | marketplace.md "Home collection" |
| A puzzle still hidden stays hidden on a player's list | a list or a count of one embeds `SecretPuzzlesOnLists::sqlOnListOf()` / `sqlInCollections()`: with `hide_until` ahead the row is its owner's alone (a club's: its team and librarians), for everybody else it is left out, numbers and API alike, and nothing says so; its offer on the marketplace is its seller's alone (`sqlOffer()`, in a cached answer `sqlOfferForAnybody()`), also where offers are only counted; codes only as `PuzzleSecrecy::sqlCodes()` - null for everybody while the puzzle or its picture is hidden | `SecretPuzzleListsCanaryTest` | docs/features/competitions-management "Every surface obeys the columns" |
| An offer can be of a whole box | "offers of this puzzle" asks `OfferedPuzzle::pairs()` / `salePairs()`; a puzzle still hidden finds no box, and one makes the whole offer its seller's alone (`SecretPuzzlesOnLists`) | `OfferReadersAreClassifiedTest`, `BoxOffersAreFoundTest`, `SecretPuzzleInBoxOfferTest` | `docs/features/multi-box/README.md` "Who reads offers" |
| The year of birth is never shown nor shared | only `GetPlayerProfile::byUserId()` selects `player.birth_year` (owner's row + download); an age-group filter derives the group in SQL, never selects the year | `BirthYearPrivacyCoverageTest` | players.md "Player's year of birth" |
| Puzzle text search goes through one place | `PuzzleTextSearch` / `PuzzleSearchQuery` (`condition()`, `score()`, `barcodeCondition()`), never `ILIKE` on puzzle columns; paged sorts end on the puzzle id | `LegacyAlternativeNameCoverageTest` (old column) | catalogue.md "Puzzle names, EANs and brand codes" |
| Notifications page first | every UNION branch of `GetNotifications::forPlayer()` reads `FROM page notification`, never `FROM notification` | - | players.md "Notifications" |
| Home's feed (`feed_event`) stores no privacy | every rule above is applied when `GetHomeFeedRows` / `GetBeatYourTime` read the log; a new feed surface goes into `HomeFeedCanaryTest` | `HomeFeedCanaryTest`, `HomeFeedGateTest` | home-feed.md |
| Statement budgets | a page with a `*QueryBudgetTest` (`tests/**/*QueryBudgetTest.php` - Events page, detail pages, Players page, Insights, exports…) keeps its pinned statement count | the page's `*QueryBudgetTest` | the feature's entry |

- A list that names a puzzle from a stored snapshot (a removed copy, a settled case) asks the puzzle itself whether its picture is still kept secret (`hide_image_until`): then only the name, no link and no id - `SecretPuzzleRoutesTest` ("Check your results").

Write-side rules that the same features depend on:

- A competition's tag carries its name: every reader of `tag` / `tag_puzzle` goes through `GetTags::sqlMayBeNamed()` (never an event that is not public) or, with a puzzle, `sqlMayBeNamedOnPuzzle()` (nor one that still keeps the puzzle secret) - `DraftCanaryTest`, `SecretPuzzleQueriesTest`.
- A solving time is deleted only through `PuzzleSolvingTimeRepository::delete($time, $via)` (grave + tombstones), and its caller queues `CompensateXpForDeletedSolve` + `RecalculateBadgesForPlayer` for the members read before the delete - `SolvingTimeDeletionCoverageTest`.
- Every participant / entry / team write takes `CompetitionParticipantsLock` - `SerializedByLockMessagesTest`.
- A new foreign key to `puzzle` needs a line in `PuzzleMergeForeignKeyCoverageTest` (what a merge does with it).
- Raw SQL never writes puzzle names or codes (`Puzzle::changeNames()` / `updateProductIdentifiers()` maintain the search keys).
- Performance of puzzle queries: `.claude/postgres-puzzle-query-optimization.md`; custom indexes: `.claude/rules/database.md`.
