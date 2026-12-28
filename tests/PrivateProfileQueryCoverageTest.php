<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Whether a private player is hidden from the current viewer is decided in ONE place,
 * PrivateProfileAccess (docs/features/private-profile-allow-list.md). A query that reads the raw
 * `is_private` column decides for itself instead - always hiding, which is safe, but blind to the
 * allow list. So every such query either is listed here with its reason, or fails this test until
 * its author has made that decision.
 */
final class PrivateProfileQueryCoverageTest extends TestCase
{
    private const string GLOBAL_RANKING = 'Global ranking / leaderboard: private players are left out for everybody - nobody is ranked differently for different viewers.';
    private const string BACKGROUND = 'Background job with no viewer (cron, sync, sitemap).';
    private const string TIME_VERIFICATION = 'Time verification queue: a private player\'s queued times are shown to admins only - only those, with the numbers the card needs; moderators never see them (TimeVerificationPrivacy, docs/features/suspicious-time-review.md, Jan 2026-12-06); the raw setting is a badge on the card.';

    /** Files allowed to read the raw column, besides going through PrivateProfileAccess */
    private const array RAW_COLUMN = [
        'Query/GetAchievementHolders.php' => self::GLOBAL_RANKING,
        'Query/GetXpLeaderboard.php' => self::GLOBAL_RANKING,
        'Services/ResultPhotos/ResultPhotosVisibility.php' => 'sqlShownToEveryone() is for the share card (`/result-image`, ResultCardPhoto), one image for whoever asks: a private member hides the photos whatever allow list there is - the raw setting, never revealing more. sqlShownInOwnersGalleryToEveryone() is the same for a gallery (docs/features/galleries.md §3.1): its share card and the owner\'s own view of their link (= a guest with the link) - every member but the owner by the raw setting, never revealing more. sqlShownInOwnersGallery() leaves out only the gallery owner, whose privacy the gallery\'s gate (GalleryAccess) already decided for this viewer; every other member still goes through PrivateProfileAccess::sqlIsPrivate(), as sqlShownToOthers() does.',
        'Query/GetCommunityPulse.php' => 'The apps\' home-screen widget (docs/features/mobile-apps/widget.md) and "Today in the community" on the web homepage and the apps\' guest Home (CommunityShowcase, docs/features/homepage.md, docs/features/mobile-apps/guest-home.md): one anonymous snapshot shared by everybody - nobody is revealed, so only public players are named (`player.is_private = false`), whoever asks. PrivateProfileCanaryTest pins it.',
        'Query/GetOvertakenPlayers.php' => '"Someone was faster than you" is sent by an async handler without a viewer and names the finisher in a push: only a finisher public by their own setting notifies anybody (docs/features/home-feed/phase-3-reactions-share.md).',
        'Query/GetReactableResult.php' => 'forCard() and isPublic: the story card follows the tracker\'s OWN setting, never a viewer\'s allow list (a card is the same bytes for whoever asks, the apps download it without cookies). forViewer() masks through PrivateProfileAccess.',
        'Query/GetResultStoryFacts.php' => 'The story card names the tracker (public by their own setting - the caller checked) and only pair/team members public by their own setting: the card leaves the site as an image, the share card\'s rule.',
        'Services/Community/CommunityStatsCalculator.php' => 'Counts public newcomers per scope (community_scope_stats.new_faces14d) - an aggregate without identity, the raw setting decides who is counted.',
        'Query/GetRequestableListings.php' => 'What the buyer may ask a seller for, for the buyer id it is given (the request sheet and the AskForListings handler alike, no security token): a private seller is named only when the buyer is on their allow list - the rule PrivateProfileAccess applies, written out for that id.',
        'Query/GetFirstTryTimes.php' => 'ofPlayersOnPuzzle() for a given viewer id (the import\'s writer runs in a worker, no security token): a private player is named only when that viewer is on their allow list and neither blocks the other - the rule PrivateProfileAccess applies, written out for that id. Without a viewer id it selects the service\'s expression, as before.',
        'Services/CollectionAccess.php' => 'The rule of collections shared with chosen people (docs/features/collections/home-collection/sharing.md), for an explicit viewer id (GetBorrowCandidates runs in a handler): being chosen for a collection never reveals a private profile, so a private owner\'s shared collection opens only for a viewer on the profile\'s allow list - the owner\'s own setting decides, not how the owner looks to the viewer. Returns no identity.',
        'Query/GetGalleryViewers.php' => 'The owner\'s own sharing page of an album: `sees_profile` reads the OWNER\'s raw setting (a private profile needs the chosen person on its allow list too, "X won\'t see it") - the owner\'s own data. The chosen people themselves go through PrivateProfileAccess: one private to the owner (chosen by their code) is a masked row (PrivateProfileCanaryTest).',
        'Query/GetCollectionViewers.php' => 'The owner\'s own sharing page: `sees_profile` reads the OWNER\'s raw setting (a private profile needs the viewer on its allow list too) - the owner\'s own data. The viewers themselves go through PrivateProfileAccess: one private to the owner is a masked row (PrivateProfileCanaryTest).',
        'Query/GetBorrowCandidates.php' => 'Who the asker may ask to borrow from, for the asker id it is given (the wishlist page and the AskToBorrowPuzzles handler alike, no security token): a private owner only when the asker is on their allow list - the rule PrivateProfileAccess applies, written out for that id.',
        'Query/GetImportPeople.php' => 'Who a person of an import\'s file may be, for the importing player\'s id it is given (the "People in your file" page and the DecideImportPerson handler alike, no security token): a private player is offered - and named - only when the importing player is on their allow list, and a block either way leaves them out: the rule PrivateProfileAccess applies, written out for that id (docs/features/data-import/people.md).',
        'Query/GetAllowedPartnerCoMembers.php' => 'Write-side check of a partner finder listing\'s co-members for the lister id the handler gives it (no security token): a private player may be named only by somebody on their allow list - the rule PrivateProfileAccess applies, written out for that id.',
        'Query/FindSimilarSpeedPuzzler.php' => 'A random suggestion of somebody at your speed offers public profiles only - the same pool for every viewer, like a global ranking.',
        'Query/GetRoundResultEntries.php' => 'Organiser tooling (and write handlers / live updates without a viewer): the participant list as recorded; the raw setting rides along only for RoundResultEntry::forReferee(), which masks private players for referees through PrivateProfileAccess (RefereeEntriesView).',
        'Query/GetLeagueRoundEntries.php' => 'Organiser tooling (leagues, the rounds of events the viewer may COMPETITION_EDIT): the raw setting rides along only for LeagueReader, which masks a private player through OfficialEntrantsView::entrant() - the official results\' masking.',
        'Query/GetRankingTable.php' => 'people(asGuest: true) only - the guests\' cached answer of a ranking over time is shared by everybody, so the raw setting masks for all; every other call selects PrivateProfileAccess::sqlIsPrivate().',
        'Query/GetCompetitionNameTags.php' => 'A name tag is worn in public: a linked player\'s #CODE (and their profile\'s country, for "Show country flags") is printed only for a public profile, whoever prints it - the organiser\'s own allow list must not decide what strangers read on a badge.',
        'Query/GetCompetitionLineupTags.php' => 'A printed pair/team tag is seen in public: the name tags\' rule - a linked player\'s #CODE (and profile country) only for a public profile, whoever prints it.',
        'Services/CompetitionParticipantExporter.php' => 'The participant export leaves the site as a file: a linked player\'s #CODE is written only for a public profile, whoever exports - the name tags\' rule (participant-linking.md §7.3).',
        'Query/GetRoundEntryTags.php' => 'A printed round entry tag is seen in public: the name tags\' rule - a linked player\'s #CODE (and profile country) only for a public profile, whoever prints it.',
        'Query/GetLeagueParticipantEntrants.php' => 'read(withPeople: true, asGuest: true) only - the guest view of a public league (LeagueSnapshots, the league JSON and embed) is cached and shared by everybody, so the raw setting masks for all, as OfficialEntrantsView::forRounds(asGuest: true); every other call selects the service\'s expression, and LeagueReader masks through OfficialEntrantsView::entrant().',
        'Query/OfficialEntrantsView.php' => 'forRounds(asGuest: true) only - the guest snapshot of a published standing (PublicStandingSnapshots, competition toolkit v2 S1) the bracket element of the displays (DisplayBracket, v2 S6) and the analytics studio\'s state (AnalyticsStudioStateBuilder, its staff variant on the stateful firewall - FU-ST) are cached and shared by everybody (public JSON, displays): the allow list of whoever happens to be signed in must never reach it, so the raw setting masks for all. Every other call selects the service\'s expression.',
        'Query/GetAnalyticsStudioEntrants.php' => 'The analytics studio\'s answers are shared by everybody (the 2 s state cache, the public JSON on the stateless firewall) and its staff state by all of an event\'s staff (FU-ST, on the stateful firewall): the allow list of whoever happens to be signed in must never reach them, so the raw setting masks for all - what the stateless firewall gave by construction.',
        'Query/GetCompetitionDisplayState.php' => 'A competition display (timer screen / stream overlay, D-displays-overlays.md §9.4) is opened by its token on a hall screen or a stream - no viewer: a linked player\'s country falls back to their profile only when it is public, whoever opened the link - the published round page as a guest sees it.',
        'Query/GetAffiliateSupporters.php' => 'Public supporters list of somebody else\'s profile - stays public-only.',
        'Query/GetInsightsContext.php' => 'The player\'s own place on today\'s MSP Rating ladder (the Insights rating tile): the global ranking\'s rule, the same column as the profile header - no place while private, for everybody.',
        'Query/GetInsightsRatingInputs.php' => 'The player\'s own setting (a private player has no MSP rating, Insights says so), and the ladder pool of "which place would that be" - the global ranking\'s, public players only.',
        'Query/GetExportableSolvingTimes.php' => 'The msp_rating columns: the exporting player\'s own setting (a private player has no MSP rating), and a puzzle\'s public first-try solvers - the rating\'s own count, an aggregate without identity.',
        'Query/GetInsightsShelf.php' => '"Faster than N % of its solvers" counts the public first-attempt times only, like the rating\'s time lists - an aggregate without identity.',
        'Query/GetFastestGroups.php' => 'fastest_teams keeps a group only if a member is public - the same rows and positions for every viewer; names on them go through the service.',
        'Query/GetFastestPairs.php' => 'fastest_teams keeps a pair only if a member is public - the same rows and positions for every viewer; names on them go through the service.',
        'Query/GetFastestPlayers.php' => self::GLOBAL_RANKING,
        'Query/GetFavoritePlayers.php' => self::GLOBAL_RANKING,
        'Query/GetPlayerConnections.php' => 'Also reports the raw setting (is_private_profile) for the API\'s is_private field; masking uses the service.',
        'Query/GetPlayerIdsForSitemap.php' => self::BACKGROUND,
        'Query/GetPuzzledPublicPage.php' => 'The Puzzled public page\'s gate (docs/features/puzzled-2026.md "The public page"): the OWNER\'s raw setting decides whether their opt-in needs the confirmed warning - no name, no viewer-relative masking; returns an id and two flags.',
        'Query/GetYearRecap.php' => 'public_page_open for the owner\'s own share step: the OWNER\'s raw setting decides whether their opt-in needs the confirmed warning (the same rule as GetPuzzledPublicPage); co-puzzlers are masked through PrivateProfileAccess.',
        'Query/GetPlayerProfile.php' => 'byUserId() is the signed-in player\'s own profile (its comparison line-up avatars are masked in PlayerProfile against the revealed ids of that same row); byId() also reports the raw setting as is_private_profile. Masking uses the service.',
        'Query/GetProfileCardFacts.php' => 'A profile link\'s preview card and description (docs/features/profile-link.md): the same bytes for whoever asks, so the OWNER\'s raw setting decides - a private player\'s carry no name, photo or number.',
        'Query/GetPlayerRatingRanking.php' => self::GLOBAL_RANKING,
        'Query/GetPlayersDirectory.php' => 'Players page list: public profiles only, for everybody - nobody is ranked differently for different viewers.',
        'Query/GetMostActivePeople.php' => 'Community page list (Most active per period): public profiles only, for everybody - nobody is ranked differently for different viewers.',
        'Query/GetPlayersPerCountry.php' => self::GLOBAL_RANKING,
        'Query/GetSpotlightPeople.php' => 'Players page list: public profiles only, for everybody - nobody is ranked differently for different viewers.',
        'Query/GetCommunityListedPlayers.php' => 'The read-time guard of the Community page\'s cached person lists (CommunityPeopleLists): the lists are public profiles only, for everybody - a cached person still listed only while their profile is public.',
        'Query/GetStopwatchMilestones.php' => self::GLOBAL_RANKING,
        'Query/GetFinishedPhotoAnalyses.php' => 'The image pipeline (internal API, no viewer): a private player\'s finished photo never leaves the app, whoever asks (docs/features/insights/finished-photos.md).',
        'Query/GetFinishedPhotosForAnalysis.php' => 'The image pipeline (internal API, no viewer): a private player\'s finished photo never leaves the app, whoever asks (docs/features/insights/finished-photos.md).',
        'Repository/FinishedPhotoAnalysisRepository.php' => 'Prune: what was measured from a photo of a player who went private is deleted (docs/features/insights/finished-photos.md).',
        'Query/GetSuggestedPlayers.php' => 'Players page list: public profiles only, for everybody - nobody is ranked differently for different viewers.',
        'Query/GetSuspiciousTimeCaseDetail.php' => self::TIME_VERIFICATION,
        'Query/GetSuspiciousTimeComparisons.php' => self::TIME_VERIFICATION,
        'Query/GetSuspiciousTimeQueue.php' => self::TIME_VERIFICATION,
        'Services/ComparisonSubjectVisibility.php' => 'Write side with an explicit owner id: the owner\'s allow-list row is read in the same statement - handlers never see the ambient viewer.',
        'Services/Digest/PlayerPeriodActivityReader.php' => 'The activity digest (a background e-mail) and the owner\'s "Your week" page for one player: applies that recipient\'s allow-list rows and blocks in the SQL itself - a consumer has no viewer for the service.',
        'Services/PrivateProfileAccess.php' => 'The one place that decides.',
        'Value/TimeVerificationPrivacy.php' => 'The time verification queue\'s rule by the reviewer\'s role, not by a viewer\'s allow list: a private player\'s times are for admins only (docs/features/suspicious-time-review.md, Jan 2026-12-06).',
        'Services/PuzzleIntelligence/MspRatingCalculator.php' => self::BACKGROUND,
        'Services/PuzzleIntelligence/PuzzleIntelligenceRecalculator.php' => self::BACKGROUND,
        'Services/PuzzleIntelligence/RatingEntriesSync.php' => self::BACKGROUND,
        'Query/GetGallery.php' => 'The gallery\'s gate, not a masking decision (docs/features/galleries.md §3.2): a private owner\'s link opens only while they confirmed the warning, a profile gallery only for their allow list (its flag in the same row) - GalleryAccess decides from the owner\'s own setting, and nothing of the owner is shown before it said yes.',
    ];

    public function testEveryReadOfTheRawColumnIsADecision(): void
    {
        $undecided = [];
        $stale = self::RAW_COLUMN;
        $root = (string) realpath(__DIR__ . '/../src');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            // API resources are DTOs whose OpenAPI descriptions talk about the is_private field in prose
            if (str_contains($file->getPathname(), '/src/Api/')) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            // Any raw read of the column: `alias.is_private`, or a bare `is_private` that is not what
            // results merely carry - a column alias ("AS is_private"), a JSON key ("'is_private',"),
            // an array key / PHPDoc shape ("is_private:", "['is_private']") or a PHP variable.
            if (preg_match('/(\\w\\.is_private\\b|(?<!AS )(?<![\\w$\'"\\[])\\bis_private\\b(?![\'":?\\]]))/', $source) !== 1) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1);
            unset($stale[$relative]);

            if (array_key_exists($relative, self::RAW_COLUMN) === false) {
                $undecided[] = $relative;
            }
        }

        sort($undecided);

        self::assertSame([], $undecided, 'These files read player.is_private directly. Select PrivateProfileAccess::sqlIsPrivate() / sqlIsPublic() instead, or list the file here with the reason.');
        self::assertSame([], array_keys($stale), 'These files no longer read the raw column - remove them from the list.');
    }
}
