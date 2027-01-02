<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Every read-side query that touches the `player` table either filters out the players the viewer
 * has hidden (HiddenPlayers) or says here why it does not. A new query fails this test until its
 * author has made that decision - see docs/features/player-blocklist.md.
 */
final class BlocklistQueryCoverageTest extends TestCase
{
    private const string OWN_DATA = 'Only ever returns the viewer\'s / subject\'s own data; the subject is gated by GetPlayerProfile::byId().';
    private const string ADMIN = 'Admin or moderation tooling - sees everyone by design.';
    private const string ORGANISER = 'Organiser tooling behind COMPETITION_EDIT - blocking must not make a participant unassignable.';
    private const string BILATERAL = 'Bilateral history (lending, sales, an open conversation) stays readable after a block.';
    private const string LOANS = self::BILATERAL . ' That is the player\'s own view of their loans; to anybody else LoanNames (HiddenPlayers inside) leaves the person out - docs/features/collections/loan-names.md, BlocklistCanaryTest.';
    private const string BACKGROUND = 'Background / write-side lookup with no viewer (cron, sync, notification fan-out).';
    private const string OWN_COLLECTIONS = 'The collections of the signed-in player or token owner, or of a player loaded by GetPlayerProfile::byId() (a block is a 404 there). `player` is joined only for where the owner put their main collection (CollectionOrder) - no player is returned.';
    private const string AGGREGATE = 'Aggregate without player identity - out of scope.';

    private const array NOT_FILTERED = [
        'FindPlayerByNameAndCountry' => self::BACKGROUND,
        'GetAiExportRows' => 'The AI exports (docs/features/internal-api.md "AI exports"): ids only, no viewer - blocklists are applied where a model\'s result is shown, an open decision for Jan in the doc.',
        'GetBotTrustEligibility' => 'Reads only the signed-in account\'s own rows (bot-blocker trust eligibility) - returns a boolean, no player identity.',
        'HasVerifiedEmail' => 'Reads only the signed-in player\'s own account row (the apps\' rating window) - returns a boolean, no player identity.',
        'GetQuestionsForYou' => 'The questions routed to the viewer (docs/features/home-feed/phase-5-puzzle-qa.md): the asker is checked against user_block in both directions in the statement itself (the async-safe form the routing used), plus the viewer\'s feed mutes - a blocked asker never shows.',
        'GetModerationEscalations' => 'The moderators\' "Not sure" (docs/features/moderation-escalation.md): names the moderator who passed an item on, the admin who handed it back and who decided it - team members on review pages only moderators and admins reach, never a player list.',
        'GetSandboxSimulationData' => 'The sandbox simulation\'s own made-up players, read by its console commands - no viewer (docs/features/sandbox/README.md).',
        'GetSandboxDemoData' => 'The sandbox demo events command reads its own events, their organisers and the organization team to stay idempotent - no viewer, never a page (docs/features/sandbox/README.md "Demo events").',
        'GetStoreBillingCandidate' => 'In-app store billing, server to server (H §12.4): which player a store purchase belongs to, by store key or account token, to ask Stripe about their subscription - no viewer, returns a Stripe id only.',
        'GetLoungeModeration' => 'The lounge\'s moderation page (venue-parts.md §4): organiser tooling like the round\'s messages for the hosts - a host sees every report, chat line and log entry of their event whoever they blocked, the people by the organiser\'s names (forOrganiser), never a profile name or id (BlocklistCanaryTest, PrivateProfileCanaryTest). The participants\' own chat read (GetLoungeMessages::forViewer()) leaves out whom the link\'s player blocked.',
        'GetOnlinePeople' => 'Who is who in an online event (venue-parts.md 1): the viewer is the holder of a personal link, not the session HiddenPlayers reads - relationsOf() gives the people they blocked and OnlinePeople leaves them out with their pair or team; the organisers see everybody they manage, the public watch page has no viewer (OnlinePeopleTest, BlocklistCanaryTest).',
        'GetOnlineProfileFacts' => 'The online result to the profile (venue-parts.md §1), an async handler with no viewer: codesShownTo() names a pair\'s/team\'s members by code only where the adder may see the profile - a block either way gives the organiser\'s name instead, never a code (OnlineResultToProfileTest).',
        'GetOvertakenPlayers' => 'Receivers of "Someone was faster than you" in the async handler, no viewer: a block between the receiver and the finisher in EITHER direction is left out in its SQL (user_block), the async handlers\' rule (docs/features/home-feed/phase-3-reactions-share.md).',
        'GetProfileCardFacts' => 'A profile link\'s preview card, the same for whoever asks (chat apps fetch it without cookies) - no viewer to hide anybody from; /@code only redirects to the profile, which 404s for a blocked viewer (docs/features/profile-link.md).',
        'GetResultStoryFacts' => 'A result\'s story card, the same bytes for whoever asks (the apps download it without cookies): the tracker\'s own result and only public pair/team members by name - no viewer to hide anybody from (docs/features/home-feed/phase-3-reactions-share.md).',
        'GetRequestableListings' => 'What the buyer may ask a seller for - shared by the request sheet and the AskForListings handler, so it filters on user_block itself, in both directions, for the buyer id it is given (docs/features/marketplace/12-listing-requests.md).',
        'GetCollectionPuzzleIds' => 'The collection filter of the owner\'s own results (docs/features/collections/solved-puzzles-collection-filter.md): reads only the signed-in owner\'s own row (the main collection\'s look, the order of their collections) and their own items - no other player.',
        'GetCollectionsSharedWithViewer' => '"Shared with you" on the viewer\'s own library: filters on user_block itself, in both directions, through CollectionAccess::sqlViewerRowCounts() - the same rule as every shared collection gate (docs/features/collections/home-collection/sharing.md).',
        'GetRecapGoodNewsFacts' => 'The recap card of one solo time, for the player themselves and an admin (docs/features/insights/prediction-feel.md): the player\'s own times, and of everybody else two counts only - how many first tries were slower, how many finished the puzzle before. No player, no name; like the difficulty, the counts are the same whoever is blocked.',
        'GetFeedSkillTiers' => 'Home feed cards (docs/features/home-feed/phase-2-feed.md, round 6): the skill tier of player ids GetHomeFeedRows already returned for this viewer (it applies HiddenPlayers) - returns ids it was given and a tier, never a player it was not handed.',
        'GetGalleryViewers' => 'The owner\'s own list of the people they chose for an album (docs/features/galleries.md §6.2) - the owner named every player on it, the GetCollectionViewers rule; GalleryAccess ignores the choice while a block stands.',
        'GetWhoAddedPuzzles' => '"Added by …" on a shared collection: reads user_block itself, both ways, and masks the person (EventCollectionSql::isBlocked()) - the puzzle stays on the list, so the row cannot go (SharedCollectionCanaryTest).',
        'GetCollectionLibrarians' => 'The organization\'s team reads the librarians it named itself (the GetCollectionViewers rule; a private one is masked), and a player their own list of collections - no other player in it.',
        'GetCollectionViewers' => 'The owner\'s own list of the people they shared a collection with - the owner named every player on it (the private profile allow list\'s GetPrivateProfileViewers).',
        'GetBorrowCandidates' => 'Who the asker may ask to borrow from - shared by the wishlist page and the AskToBorrowPuzzles handler, so it filters on user_block itself, in both directions, for the asker id it is given (docs/features/wishlist-availability.md).',
        'FindSimilarSpeedPuzzler' => 'Filters on user_block itself, in both directions, for the viewer id it is given - a random suggestion must not depend on a security token.',
        'GetImportPeople' => 'Who a person of an import\'s file may be - shared by the "People in your file" page and the DecideImportPerson handler, so it filters on user_block itself, in both directions, for the importing player\'s id it is given (docs/features/data-import/people.md).',
        'GetCompetitorList' => 'The competitor list (toolkit v2): the blocklist\'s group rule is OfficialEntrantsView::isHiddenFromViewer() (HiddenPlayers inside) - a person hidden from the viewer, and a pair/team with one, is not listed; the viewer\'s own pair/team stays. BlocklistCanaryTest pins it.',
        'GetCompetitorPage' => 'Competitor pages (toolkit B4): the blocklist\'s group rule is OfficialEntrantsView::isHiddenFromViewer() (HiddenPlayers inside) - a person, line-up or entry hidden from the viewer is a 404, a table page masks the occupant; published results come from OfficialEntrantsView itself. BlocklistCanaryTest pins it.',
        'GetAchievementPoints' => self::OWN_DATA,
        'GetAllowedPartnerCoMembers' => 'Write-side check of a partner finder listing\'s co-members: filters on user_block itself, in both directions, for the lister id the handler gives it.',
        'GetAchievementRarity' => self::AGGREGATE,
        'GetAdminCompetitions' => self::ADMIN,
        'GetPuzzleMergeOverlap' => 'The merge review (admins and moderators): who has results on more than one of the reported puzzles and what the merge does with them - moderation tooling sees everyone by design; private players are masked through PrivateProfileAccess.',
        'GetRoundCard' => 'The lock screen card of a round (a phone\'s own player is the only viewer): their table, their time and place, and how many finished - no other person is on it, the partner included. BlocklistCanaryTest pins it.',
        'GetEventClaimBlocks' => self::ADMIN,
        'GetAdminOrganizations' => self::ADMIN,
        'GetAdminReferralDetail' => self::ADMIN,
        'GetAdminReferralsOverview' => self::ADMIN,
        'GetAdminSeries' => self::ADMIN,
        'GetAdminStoreSubscriptions' => self::ADMIN,
        'GetArtistClaims' => 'The admins\' queue of artist page claims (sees everyone by design) and a player\'s own claims on For artists - their own rows; the maintainer names it carries are shown in the admin queue only.',
        'GetImportBatches' => self::ADMIN,
        'GetAllVouchers' => self::ADMIN,
        'GetAdminApiUsage' => self::ADMIN,
        'GetBorrowedPuzzles' => self::LOANS,
        'GetCollectionDisplayMode' => self::OWN_DATA,
        'GetPlayerEmailSuppression' => 'The internal API\'s read of one player\'s e-mail suppression (no viewer) - the player is named by id, no listing.',
        'GetFinishedPhotoAnalyses' => 'The image pipeline\'s read of finished-photo analyses (internal API, no viewer) - joins the player only to leave private players\' photos out; returns no player identity.',
        'GetFinishedPhotosForAnalysis' => 'The image pipeline\'s finished-photo work list (internal API, no viewer) - joins the player only to leave private players\' photos out; returns no player identity.',
        'GetCoPuzzlerChips' => 'Renders the co-puzzlers of a form the viewer is filling in: codes they typed themselves, or the members of a time they may edit.',
        'GetCompetitionEvents' => 'The organiser\'s name is part of a public event, not a player listing.',
        'GetCompetitionNameTags' => self::ORGANISER,
        'GetCompetitionLineupTags' => self::ORGANISER,
        'GetRoundEntryTags' => self::ORGANISER,
        'GetCompetitionParticipantsForManagement' => self::ORGANISER,
        'GetEventAttendance' => 'The "Is this you?" match (participant-linking.md §6.1, §8.3) reads only the viewer\'s own player row (name and country) - the candidates are the organiser\'s participant records, no other player\'s identity.',
        'GetGuestRegistration' => 'A registration without an account (competitions-management/registration.md "Without an account"), read by its own secret link, or by the signed-in player whose verified e-mail it was made with - their own name on the list and their number on the waitlist, no other player.',
        'GetScanClaimTarget' => 'A scanned name tag\'s "Is this you?" (participant-linking.md §6.4): whether the scanner\'s own player is going - returns a boolean, no other player.',
        'GetCompetitionReferees' => self::ORGANISER,
        'GetLiveResultsEventPeople' => self::ORGANISER,
        'GetCompetitionSeries' => 'The organiser\'s name is part of a public event, not a player listing.',
        'GetContentDigestRecipients' => self::BACKGROUND,
        'GetConversationLog' => self::ADMIN,
        'GetConversationPartnersForListing' => self::BILATERAL,
        'GetConversations' => 'Filters on user_block itself (predates HiddenPlayers).',
        'GetDuplicateCandidates' => self::BACKGROUND,
        'GetDuplicatePuzzleSignals' => self::ADMIN,
        'GetDuplicateResultsOverview' => self::ADMIN,
        'GetExportableBorrowed' => self::BILATERAL,
        'GetExportableLendBorrowHistory' => self::BILATERAL,
        'GetExportableLentOut' => self::BILATERAL,
        'GetExportablePreviouslyOwned' => 'The player\'s own "Previously owned" entries; the buyer is the counterparty of the sale they recorded (bilateral, as GetExportableSoldSwapped).',
        'GetExportableSellSwap' => 'The player\'s own listings; reserved-for is the counterparty of a deal they made (bilateral).',
        'GetExportableSoldSwapped' => self::BILATERAL,
        'GetExportableSolvingTimes' => self::OWN_DATA,
        'GetFeatureRequestVoters' => self::BACKGROUND,
        'GetMonthReadyToTell' => 'The job that tells of a finished month (docs/features/quiet-notices.md): each player of their own one.',
        'GetYearAgoToTell' => 'The job that reminds of a result a year ago (docs/features/quiet-notices.md): each player of their own; none with somebody blocked either way (YearAgoRules).',
        'GetWishlistOffersToTell' => 'The job that tells of new offers from the wishlist (docs/features/quiet-notices.md): no viewer; blocks both ways between the reader and the seller are WishlistOfferRules\'s, with the reader named. Names nobody.',
        'GetStopwatchPeople' => 'The people the viewer put on their own stopwatch: as in the form of a result (GetCoPuzzlerChips) a later block takes nobody off it. For somebody who joined, groupWithout() is null as soon as it would name whom they blocked. Whom the window offers leaves blocked players out (GetCoPuzzlers).',
        'GetStopwatchToJoin' => 'The only player it names is the owner, and a block between the two in either direction - an admin\'s too - means no stopwatch at all, which HiddenPlayers does not know. Of the others it gives the number, and whether the viewer blocked one themselves (docs/features/stopwatch.md "Joining").',
        'GetStopwatchInvitations' => 'The only player it names is the owner who invites, and a block between the two in either direction - an admin\'s too - means no invitation at all (StopwatchJoinRules::sqlNoBlock()), which HiddenPlayers does not know.',
        'GetStopwatch' => 'The player\'s own stopwatches, and those with one clock on several phones they have joined: there its owner is the only one named, and a block between the two in either direction means the stopwatch is not in the list (StopwatchJoinRules::sqlNoBlock()).',
        'GetSharedStopwatch' => 'The clock several phones share, without a name: who tapped last is the id of a place on its list, and the page has the names its reader may see. A block between owner and reader in either direction means no clock at all (StopwatchJoinRules::sqlNoBlock()).',
        'GetForgottenStopwatches' => 'The job that reminds of a running stopwatch (docs/features/stopwatch.md "Still running"): the player row is the owner of the stopwatch, for their time zone, and only the owner is told.',
        'GetFreeTrialsEndingSoon' => self::BACKGROUND,
        'GetFreeTrialStatistics' => self::ADMIN,
        'GetGettingStartedProgress' => self::OWN_DATA,
        'GetInsightsContext' => 'The viewer\'s own batch inputs; its ladder place uses GetPlayerRatingRanking::sqlRankOf(), which closes up the viewer\'s hidden players like the ladder - returns no identity.',
        'GetLineUpSynergyInputs' => 'Insights "How you do together" (docs/features/pair-team-predictions/README.md "As built (step 6)"), the viewer\'s own pairs/teams: filters on user_block itself, in both directions, for the viewer id it is given (D7 - a pair/team with a member blocked either way is left out, stricter than HiddenPlayers). BlocklistCanaryTest pins both directions.',
        'GetInsightsFingerprint' => 'A hash of the viewer\'s own results, teams, collections and lending - returns no identity.',
        'GetInsightsShelf' => 'The viewer\'s own shelf; "faster than N % of its solvers" counts times without identity.',
        'GetMyDataColumns' => 'Reads one column of the signed-in player\'s own row (which columns of "My data" they switched off) - no other player.',
        'GetMyDataResults' => '"My data" (docs/features/my-data.md): the signed-in player\'s own results; the people named are the co-puzzlers of their own pair/team results, kept like the profile\'s own results keep them - HiddenPlayers::sqlExcludeTeam() never drops a result the viewer took part in, so there is nothing to exclude; a private teammate is masked through PrivateProfileAccess.',
        'GetPersonalEstimates' => 'The viewer\'s own estimates: their own attempts, paces and ratios; other players only as aggregates (difficulty, the community\'s median pace by piece count) - returns no identity.',
        'GetPlayerKarma' => self::OWN_DATA,
        'GetPuzzleCardTimes' => 'The viewer\'s own box on the puzzle\'s card (docs/features/puzzle-card.md): their own best result together and whom it was with - their own history, kept like the profile\'s own results keep it.',
        'GetProgressionDrift' => 'Nightly safety net (cron, no viewer): player ids whose stored progression disagrees with their records - nothing is shown to anybody.',
        'GetProposerTrackRecords' => 'Review queues: the proposer of a request a moderator is deciding, by id, with no identity - their karma and accepted/declined counts.',
        'GetRatingLadderThisWeek' => 'Candidates cached for everybody (RatingLadderThisWeek): the viewer\'s hidden players are left out per request with HiddenPlayers::isHidden() before a tile is shown.',
        'GetLendBorrowCounterparties' => self::BILATERAL,
        'GetLendBorrowHistory' => self::BILATERAL,
        'GetLentPuzzleHistory' => self::BILATERAL,
        'GetOrganizationCollectionLoans' => 'An organization\'s own loans, shown only to its team and the librarians of its collections (docs/features/collections/organization-collections.md O7): the borrower is who the team lent to - bilateral history like the lend/borrow lists; a librarian, who is not on the team, does not read a borrower with a block between the two (shownTo()); it names no player to anybody else.',
        'GetOrganizationLoanHistory' => 'The same loans once they are over (organization-collections.md O28), for the same people: the team reads whom it lent to; a librarian does not read a borrower with a block between the two, nor a private one.',
        'GetLentPuzzleIds' => self::BILATERAL,
        'GetLentPuzzles' => self::LOANS,
        'GetMessages' => self::BILATERAL,
        'GetModerationActions' => self::ADMIN,
        'GetModerators' => 'Public list of a site role, like the team page.',
        'GetModeratorInvitations' => self::ADMIN . ' hasPending() is the viewer\'s own invitation.',
        'GetNewsletterRecipients' => self::BACKGROUND,
        'GetOAuth2ClientRequests' => self::ADMIN,
        'GetOrganizations' => self::ADMIN . ' Only allUnapproved() reads a player: the creator\'s name in the approval queue.',
        'GetPendingReferral' => 'Own data: whose link the player opened or whose code they typed, shown to them only. Hidden, they would credit a player they can neither see nor remove.',
        'GetPlayerIdsForSitemap' => self::BACKGROUND,
        'GetPlayerProfile' => 'Is the gate: byId() answers PlayerNotFound for a hidden player.',
        'GetPlayerTimezone' => 'One named player\'s clock, to count with on a page that GetPlayerProfile::byId() already gated; never printed (docs/features/player-timezone.md).',
        'GetPlayersPerCountry' => 'Countries and counts only (sitemap, country filters, the country page\'s robots rule) - no player identity; the country page lists people through GetPlayersDirectory.',
        'GetPlayerStatistics' => self::OWN_DATA,
        'GetPlayerStatsSnapshot' => self::OWN_DATA,
        'GetPlayersWithUnreadMessages' => 'Filters on user_block itself (predates HiddenPlayers).',
        'GetAppStatistics' => 'The admin page of the apps: counts only, no player leaves the query.',
        'GetRegistrationUserAgents' => 'One-off backfill of player.registered_from from the sign-in log - ids for its handler, shown to nobody.',
        'GetPreviouslyOwnedPuzzles' => 'The owner\'s own "Previously owned" list (My data, no player id in the address): the buyer is the counterparty of a sale they recorded themselves - their own history, as the sold/swapped history shows it.',
        'GetPrivateProfileViewers' => 'The owner\'s own allow list and its notification fan-out - the owner named every player on it.',
        'GetPuzzleApprovals' => self::ADMIN,
        'GetPuzzleBoxChanges' => 'The moderators\' list of suggested changes of boxes: who sent each - moderation tooling sees everyone by design. What a player\'s page asks it for are ids, never a person.',
        'GetPuzzleChangeRequests' => self::ADMIN,
        'GetPuzzleHistory' => self::ADMIN,
        'GetPuzzlePictures' => self::ADMIN, // who added a picture: boxPictureForModerators() only, what the puzzle page reads names nobody
        'GetModerationItemDecision' => self::ADMIN,
        'GetModerationPresence' => self::ADMIN,
        'GetPuzzleMergeRequests' => self::ADMIN,
        'GetPuzzleMergeReviewQueue' => self::ADMIN,
        'GetPuzzleRecord' => self::ADMIN,
        'GetPuzzleTracking' => self::OWN_DATA,
        'GetReports' => self::ADMIN,
        'GetContentReports' => self::ADMIN,
        'GetResultReviewContactsOverview' => self::ADMIN,
        'GetResultReviewEmailCandidates' => self::BACKGROUND,
        // The analytics studio (docs/features/competitions-management/analytics-studio.md D3, R20): its JSON is on the stateless
        // firewall - no viewer, so the same entrants and record holders go on air for everybody; BlocklistCanaryTest pins it
        'GetAnalyticsStudioEntrants' => 'Analytics studio (D3): no viewer by construction (stateless firewall) - a documented exemption like displays; one broadcast shows the same entrants to everybody. Organiser names, a private player masked (PrivateProfileAccess).',
        'GetAnalyticsStudioPlayerFacts' => 'Analytics studio (D3): the entrants\' own numbers (analysable = public members only); the rating place is GetPlayerRatingRanking::sqlRankOf() - its HiddenPlayers part is empty without a viewer.',
        'GetAnalyticsStudioPuzzleStats' => 'Analytics studio (D3): the top ten of a round puzzle with no viewer (stateless firewall) - the same for everybody, private record holders masked (PrivateProfileAccess).',
        'GetCompetitionDisplayState' => 'Competition displays (timer screens, stream overlays - D-displays-overlays.md §9.4) have no viewer: an anonymous capability URL on a hall screen or a stream, like the public projector page and published results to a guest. Organiser names only, no identity.',
        'GetRoundResultEntries' => self::ORGANISER,
        'GetLeagueHomeTeams' => 'Who has the right to manage a league, on its organiser pages only (LEAGUE_MANAGE): somebody blocked stays in the list, or their rights could be neither seen nor taken away. Private profiles are masked (PrivateProfileAccess).',
        'GetLeagueRoundEntries' => self::ORGANISER . ' Leagues: the rounds of events the viewer may COMPETITION_EDIT, in the organiser league view only (LeagueReader); every other round goes through OfficialEntrantsView with the viewer\'s blocklist.',
        'GetRankingTable' => 'A ranking over time (leagues/ranking.md): RankingReader leaves out whom the viewer blocked (HiddenPlayers) after the table is computed, so the others keep their places - and the guests\' shared answer has no viewer.',
        'GetPlayerIdsOfCodes' => 'Organiser tooling: the MySpeedPuzzling codes of a ranking\'s import or "Connect an account" mapped to players (LEAGUE_EDIT) - a code typed by the organiser, nothing listed.',
        'GetTimeProposals' => self::ORGANISER . ' Competition toolkit P1: the judges\' proposals list (and the competitor\'s own proposal) - the participant as the organiser recorded them and the deciding judge, nothing of a proposer\'s profile.',
        'GetSeatingSeedTimes' => self::ORGANISER . ' Returns no identity either: only orders the organiser\'s entrants.',
        'GetSoldSwappedHistory' => self::BILATERAL,
        'GetStatistics' => self::AGGREGATE,
        'GetCommunityPulse' => 'The apps\' home-screen widget (docs/features/mobile-apps/widget.md) and "Today in the community" on the web homepage and the apps\' guest Home (CommunityShowcase, docs/features/homepage.md, docs/features/mobile-apps/guest-home.md): one anonymous snapshot shared by everybody, so no viewer\'s blocks can apply - it leaves out every player anybody blocked (user_block.blocked_id, self and admin), for everyone. BlocklistCanaryTest pins it.',
        'GetStoredFileReferences' => 'Storage housekeeping - reads which file keys rows point at, never who.',
        'GetSubscribedPlayers' => self::BACKGROUND,
        'GetSuspiciousTimeCaseDetail' => self::ADMIN,
        'GetSuspiciousTimeComparisons' => self::ADMIN,
        'GetSuspiciousTimeQueue' => self::ADMIN,
        'GetSuspiciousTimesOverview' => self::ADMIN,
        'GetTableLayoutForRound' => self::ORGANISER,
        'GetUserBlocks' => 'The blocklist itself.',
        'GetYearRecapFacts' => 'Puzzled (docs/features/puzzled-2026.md): reads only the player\'s own streak opt-out from `player`; the co-puzzlers it stores are raw ids of a stored payload, resolved per viewer by GetYearRecap (HiddenPlayers + PrivateProfileAccess) - never shown from here.',
        'YearRecapPersonResults' => 'Puzzled (docs/features/puzzled-2026.md): the SQL source of the stored facts - joins `player` only so a deleted member id of a team snapshot is nobody; returns person ids for the community distributions and one player\'s own results, never shown (GetYearRecap resolves people per viewer).',
        'GetUserPuzzleStatuses' => self::LOANS,
        'GetUserSolvedPuzzles' => self::OWN_DATA,
        'GetXpLaunchVerification' => self::AGGREGATE,
        'GetXpProfile' => self::OWN_DATA,
        'GetYourCopy' => 'The owner\'s "Your copy" sheet of their own collection item: whom they lent the puzzle to is their own lending record (bilateral history, like GetUserPuzzleStatuses).',
        'GetPlayerCollections' => self::OWN_COLLECTIONS,
        'GetPlayerCollectionsWithCounts' => self::OWN_COLLECTIONS,
        'GetExportableCollections' => self::OWN_COLLECTIONS,
        'GetEventCollection' => 'An event\'s collection and what the viewer may do with it (docs/features/collections/event-collections.md): the event and the viewer\'s own place in it, no other player.',
        'GetEventCollectionPeople' => 'The people an event\'s team chose for its collection - the team named every one of them (the GetCollectionViewers rule); a private one is masked.',
        'GetEventCollectionPuzzles' => 'Who brings which puzzle to an event (docs/features/collections/event-collections.md): filters on user_block itself, in both directions, for the viewer id it is given - the report handler asks it without a request; its team sees a blocked person\'s entry masked, with no id. BlocklistCanaryTest pins both.',
        'GetEventPhotos' => 'An event\'s Photos page (docs/features/galleries.md §3.3): the finishes come from GetSharedResultPhotos (HiddenPlayers inside); the players\' Community uploads filter on user_block itself, in both directions, for the viewer id they are given (sqlUploads(), seenBy() - also asked by the report and block handlers, which have no request) - the team\'s manage mode lists a blocked uploader masked as "A puzzler", with no id. BlocklistCanaryTest pins both.',
        'GetPuzzledPublicPage' => 'The Puzzled public page of one owner (docs/features/puzzled-2026.md "The public page"): the row carries whether a block stands between the owner and this viewer, either way, and PuzzledFeature::isPublicPageOpenTo() turns it into the one 404 - nothing of the owner is shown before it said yes; returns an id and two flags, no name.',
        'GetGallery' => 'One gallery with its owner (docs/features/galleries.md §5.1): the row carries whether a block stands between the owner and this viewer, either way, and GalleryAccess::canView() turns it into the one 404 page - nothing of the owner is shown before it said yes. The card reads it for nobody (byTokenForGuests): a guest\'s view, no viewer to hide anybody from.',
        'GetPlacesOfName' => self::ADMIN,
    ];

    public function testEveryQueryTouchingPlayersHasDecidedAboutTheBlocklist(): void
    {
        $undecided = [];
        $staleAllowlist = self::NOT_FILTERED;

        foreach (glob(__DIR__ . '/../src/Query/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            $class = basename($file, '.php');

            if (preg_match('/\b(JOIN|FROM)\s+player\b/i', $source) !== 1) {
                continue;
            }

            unset($staleAllowlist[$class]);

            $filters = preg_match('/HiddenPlayers \$hiddenPlayers/', $source) === 1;

            if ($filters === false && array_key_exists($class, self::NOT_FILTERED) === false) {
                $undecided[] = $class;
            }
        }

        self::assertSame([], $undecided, 'These queries read players but neither use HiddenPlayers nor are allow-listed with a reason.');
        self::assertSame([], array_keys($staleAllowlist), 'Allow-listed queries that no longer exist or no longer touch the player table.');
    }
}
