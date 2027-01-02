<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A suspicious result (docs/features/suspicious-times.md) is neither counted nor timed anywhere - leaderboards,
 * rankings, "Completed N×", fastest / average / median times, statistics, totals, insights, shared feeds. It is shown
 * only in the player's and the pair's/team's own results, labelled. So every file whose code (comments aside) reads
 * puzzle_solving_time either says what it does with suspicious results, or is listed here with the reason it does
 * not need to - or fails this test until its author has made that decision.
 */
final class SuspiciousTimeQueryCoverageTest extends TestCase
{
    private const string OWN = 'The player\'s own results or solved status - a suspicious result is still theirs, and the puzzle still solved.';
    private const string WRITE = 'Write side or integrity - moves, deletes, links or keeps track of every result, suspicious or not.';
    private const string ADMIN = 'Admin / moderation tooling - sees every result.';
    private const string BACKGROUND = 'Background job or sitemap - shows no figure.';
    private const string FINISHED_PHOTOS = 'The image pipeline\'s players\' photos of the finished puzzle - a photo of the assembled puzzle is one whatever its time; no figure (docs/features/insights/finished-photos.md).';
    private const string DUPLICATES = 'Finds a result saved twice - a suspicious copy is still a copy (docs/features/duplicate-results.md).';

    /** Files reading puzzle_solving_time without a word about suspicious results */
    private const array NOT_FILTERED = [
        'Query/GetOnlineProfileFacts.php' => 'The online result to the profile (venue-parts.md §1): whether the player already has a time in the round (any time, suspicious too - one is enough not to add another) - nothing counted, ranked or timed.',
        'Services/PuzzleIntelligence/Group/GroupForwardParity.php' => 'The read-only parity check of the pair/team forward path (console, no viewer): whether a member has any result of a puzzle, suspicious or not - the forward path\'s first-try rule, which it checks - and which pairs were most active; no figure is shown.',
        'Services/PuzzleIntelligence/Group/GroupShownPredictions.php' => 'The daily sweep of the frozen pair/team predictions (cron, no viewer): a time marked for verification keeps what was predicted for it (frozen, like solo) - only a changed fingerprint removes a row; no figure is computed or shown.',
        'Query/GetPlacesOfName.php' => self::ADMIN,
        'Query/GetRelayResultRound.php' => 'The round one relay result links to, by its id (solo-and-relays.md §2) - nothing counted or ranked; the round page leaves a suspicious one out.',
        'ConsoleCommands/RecalculatePuzzleStatisticsConsoleCommand.php' => 'Picks the puzzles to recompute - PuzzleStatisticsCalculator leaves suspicious results out.',
        'ConsoleCommands/WarmupImgproxyCacheConsoleCommand.php' => self::BACKGROUND,
        'MessageHandler/BackfillPuzzlingTeamsHandler.php' => self::WRITE,
        'MessageHandler/BackfillRoundPuzzleRevealsHandler.php' => self::WRITE,
        'MessageHandler/CleanupEmptyPuzzlingTeamsHandler.php' => self::WRITE,
        'MessageHandler/ConvertCompetitionToSeriesHandler.php' => self::WRITE,
        'MessageHandler/DeleteCompetitionHandler.php' => self::WRITE,
        'MessageHandler/DeleteCompetitionRoundHandler.php' => self::WRITE,
        'MessageHandler/DeleteCompetitionSeriesHandler.php' => self::WRITE,
        'MessageHandler/DeletePlayerHandler.php' => self::WRITE,
        'MessageHandler/ReweighFeedEventsHandler.php' => self::WRITE . ' Recomputes the stored weight of existing feed rows; the feed leaves a suspicious result out when it is read.',
        'MessageHandler/RecalculateFeedPlacesHandler.php' => self::WRITE . ' Recomputes the stored place of existing feed rows through FeedFactsCalculator, which leaves suspicious times out.',
        'Query/GetAccountDeletionSummary.php' => 'Counts what an account deletion removes - everything.',
        'Entity/WaitingEventLink.php' => self::WRITE,
        'Query/GetWaitingEventLinks.php' => self::WRITE . ' Waiting event links ("Link my results" before the event is approved) - no figure.',
        'Query/GetAppStatistics.php' => 'The admin page of the apps (docs/features/activity-analytics.md "The page"): the average number of results the same players added by hand before and after their first day in an app - how much they use the site, whatever the result is flagged; no time figure.',
        'Query/GetAdminCompetitions.php' => self::ADMIN,
        'Query/GetAdminSeries.php' => self::ADMIN,
        'Query/GetYearRecapState.php' => 'Puzzled\'s staleness (RecapFreshness): any result the player added after the recap was computed, suspicious or not, makes it recompute - the recap\'s facts leave suspicious results out; no figure is shown.',
        'Query/GetBotTrustEligibility.php' => 'Bot-blocker trust eligibility: any result the account logged, suspicious or not, shows a person using the site - no figure is shown.',
        'Query/GetEventWizardStructureLock.php' => 'The creation wizard\'s Structure step: whether any result is linked to one of the event\'s rounds at all (then it is read-only) - every result counts, nothing is shown.',
        'Query/GetResultSavedFromStopwatch.php' => 'The link to the player\'s own result on the page of their saved stopwatch: only its id, for them alone, and a time that waits for verification has its page too - no time is read.',
        'Query/GetSharedStopwatch.php' => 'Is the result saved from a clock on several phones still there: a yes/no and its id, for the people who had it on their phones - no time is read.',
        'Query/GetResultEventName.php' => 'The names of one result\'s event and round, for its own player\'s picture - reads no time.',
        'Query/GetResultsImportStoredTabs.php' => 'The results import page compares the organizer\'s imported results with their sheet - each one, whatever it is flagged; nothing is ranked or counted.',
        'Query/GetSandboxSimulationData.php' => 'The sandbox simulation counts a made-up player\'s own solves of a puzzle (attempt number, first try) - every one counts, like the add-time handler\'s own first-try rule.',
        'Query/GetBadges.php' => 'Reads the moment a solve was logged (achievements earned with it) - the badge evaluation itself leaves suspicious results out.',
        'Query/GetProfilePeople.php' => 'How many pairs and teams a player has, as "Pairs & teams" lists them: a result that waits for verification was puzzled together too - no time is read.',
        'Query/GetBorrowedPuzzles.php' => self::OWN,
        'Query/GetComparisonPeople.php' => self::OWN,
        'Query/GetCompetitionSlugsForSitemap.php' => self::BACKGROUND,
        'Query/GetDuplicateCandidates.php' => self::DUPLICATES,
        'Query/GetDuplicatePuzzleSignalCandidates.php' => self::DUPLICATES,
        'Query/GetEventResultClaims.php' => 'Who holds a spot of an imported event result, and the claimer\'s own results that may be the same one - a spot is a spot, suspicious or not; no figure.',
        'Query/GetFinishedPhotoAnalyses.php' => self::FINISHED_PHOTOS,
        'Query/GetFinishedPhotosForAnalysis.php' => self::FINISHED_PHOTOS,
        'Query/GetFirstTryTimes.php' => 'One first try per person per puzzle - a suspicious first try is still the first try.',
        'Query/GetGettingStartedProgress.php' => self::OWN,
        'Query/GetGroupPuzzleFirstAttempts.php' => 'Which puzzles have a pair/team result - the first attempts it reads are PlayerBaselineCalculator\'s qualifying ones, which leave suspicious results out.',
        'Query/GetImportPuzzleCandidates.php' => 'The data import\'s pairing: whether the player ever solved a catalogue puzzle, to put it first among candidates - a result waiting for verification is still their solve; no figure (docs/features/data-import/pairing.md).',
        'Query/GetImportAddScreen.php' => 'The data import\'s "Add" screens: whether a result exists (the one a row of the player\'s own import was paired with or made, any result of a puzzle - nothing to wish for), and, beside a row that waits with "a similar result exists", the player\'s own result the question is about (shown to them only) - a result waiting for verification is still theirs and must not be offered or added again; nothing is counted, ranked or timed (docs/features/data-import/adding-screens.md).',
        'Query/GetImportPuzzleScreen.php' => 'The data import\'s Puzzles summary: how many rows of the file are a result the player already has ("already yours") - the result is read by the id the pairing kept, to see that it still exists and which puzzle it is on; a result waiting for verification is still theirs; no figure (docs/features/data-import/pairing-screens.md).',
        'Query/GetImportRowsOnProfile.php' => 'The data import\'s pairing: the player\'s own results that a row of their file repeats (day + time) - a result waiting for verification is still theirs and must not be imported twice; no figure.',
        'Services/ResultSocial/CommentNotifications.php' => 'whoMayOpen(): whether a reply receiver may still open one result (its owners, its privacy, blocks) - the comment\'s result was already decided commentable by the caller; no time figure, no ranking.',
        'Query/GetExportableComments.php' => 'The player\'s own comments in their data download - no time figure.',
        'Query/GetExportableReactions.php' => 'The player\'s own reactions in their data download - no figure.',
        'Query/GetResultReactions.php' => 'Counts reactions on results the caller already decided about (a result needing verification gets no row) - no time figure.',
        'Query/GetParticipantsSheetState.php' => 'Organiser tooling: in which rounds a linked player has any time at all - the results guard of the participants spreadsheet (a person with a time in a round stays in it, like the import\'s rule); no figure.',
        'Query/GetPendingPuzzleProposals.php' => self::ADMIN,
        'Query/GetPlayerDuplicateCases.php' => self::DUPLICATES,
        'Query/GetPlayerIdsForSitemap.php' => self::BACKGROUND,
        'Query/GetPlayerUsualChange.php' => 'v13\'s inputs: the rule is OwnRecordSql::countsAsResult(), which leaves suspicious results out.',
        'Query/GetPlayerPuzzleSolves.php' => self::OWN,
        'Query/GetPlayersWithPendingPredictions.php' => 'Background: times still without a stored prediction - suspicious ones are predicted and stored too (prediction-history.md).',
        'Query/GetTimesAwaitingImagePredictions.php' => 'Background: first tries still without their image / blend side-by-side rows - suspicious ones are predicted and stored too (prediction-history.md).',
        'Query/GetOwnResultsOnPuzzles.php' => 'Reads only whether the player has a result on the puzzle already ("Your official times") - a suspicious one is still theirs, and then the add form asks; no time is shown or counted.',
        'Query/OfficialEntryProfileStates.php' => 'Reads only the viewer\'s own times in the round ("On your profile" of the official results) - a suspicious time is still theirs and stays on their profile; the official ranking itself comes from the organiser\'s record, not from times.',
        'Query/GetPuzzleChessGames.php' => 'Only whether everybody who played a kept game of puzzle chess is in the one result made of it (docs/features/puzzle-chess.md), it has no time and none is read.',
        'Query/GetPuzzleIdsForSitemap.php' => self::BACKGROUND,
        'Query/GetPuzzleMergeReviewQueue.php' => self::ADMIN,
        'Query/GetRecentIdenticalSolvingTime.php' => self::DUPLICATES,
        'Query/GetSolvesOfPuzzles.php' => self::OWN . ' It finishes a puzzle on their To do list.',
        'Query/GetSolvingTimePrediction.php' => self::OWN,
        'Query/GetSolvingTimesLookup.php' => self::OWN,
        'Query/GetStoredFileReferences.php' => self::WRITE,
        'Query/GetResultPhotoCounts.php' => 'The leaderboard\'s camera (docs/features/result-photos.md phase 3): photos of rows the leaderboard statements already chose (they decided about suspicious, unfinished and imported results), asked by id - no figure, no other row; an imported result shows no photo (`created_via`).',
        'Value/ResultPhotoPaths.php' => 'A result\'s photos 2-5 of a row the calling query already chose (docs/features/result-photos.md) - no figure, no other row.',
        'MessageHandler/ShowOlderResultPhotosToOthersHandler.php' => '"Show all older photos to others" (docs/features/result-photos.md §1): the player\'s own results with a photo get a switch row - a write about photos, no figure; a result needing verification keeps its photos like any other; an imported result is left out by `created_via`, and has no tracker to match anyway.',
        'Query/GetContentReports.php' => 'The admins\' report list (docs/features/content-reports.md): the photos of the one reported result, whatever it is - admin tooling, no figure.',
        'Query/GetOlderPrivateResultPhotos.php' => 'Edit profile counts the player\'s own photos without a "Show to others" decision (docs/features/result-photos.md §1) - their own results, photos only, no figure.',
        'Services/ResultPhotos/ResultCardPhoto.php' => 'The share card\'s picture (docs/features/result-photos.md "Share card"): one result the card already shows, asked by id whether its cover is shown to others - no figure, no list, no other row; an imported result shows no photo (`created_via`).',
        'Services/ResultPhotos/ResultPhotosVisibility.php' => 'Who sees a result\'s photos (docs/features/result-photos.md §4): a condition on a row the calling query already chose - no figure, no other row; an imported result shows no photo (`created_via`).',
        'Services/ResultPhotos/ProfileHiddenResultPhotosRule.php' => 'Whether a result\'s photos are hidden from one member\'s profile (docs/features/result-photos.md "Hide from my profile"): a condition on a row the calling query already chose - no figure, no other row.',
        'Query/GetSuggestedPlayers.php' => 'Who the viewer has puzzled with, met at events or shares puzzles with - existence only, no figure.',
        'Query/GetTeamPlayers.php' => 'The members of results already selected elsewhere - no figure.',
        'Query/GetUnsolvedPuzzles.php' => self::OWN,
        'Query/GetMyCollectionTotals.php' => self::OWN,
        'Query/GetOwnFieldMatches.php' => self::OWN,
        'Query/GetOwnMarksOnPuzzles.php' => self::OWN,
        'Query/GetUserPuzzleStatuses.php' => self::OWN,
        'Query/GetTimesOnListedPuzzles.php' => self::OWN . ' PuzzleCardLines::sqlKindOfTime() tells which ones wait: they are only a line on the puzzle\'s card, never "My time".',
        'Query/GetPuzzleCardTimes.php' => self::OWN . ' PuzzleCardLines::sqlKindOfTime() tells which ones wait: they are said so and never lead before one that counts.',
        'Query/GetUserSolvedPuzzles.php' => self::OWN,
        'Query/GetYearAgoResults.php' => 'Left out by YearAgoRules (docs/features/quiet-notices.md "A year ago today"), when told and at every reading.',
        'Query/GetJoinedPuzzleOwnThings.php' => self::OWN,
        'Query/IsPuzzleInUse.php' => self::WRITE,
        'Query/SearchPuzzle.php' => self::OWN,
        'Repository/DataImportRowRepository.php' => 'The data import: whether the result a row of an import made - or was settled as "already yours" with - still exists, whatever its state; no figure.',
        'Repository/FinishedPhotoAnalysisRepository.php' => self::WRITE,
        'Repository/PuzzlingTeamRepository.php' => self::WRITE,
        'Services/Drafts/UnpublishBlockers.php' => 'Whether an event can go back to draft - a suspicious time linked to it is still a linked time (docs/features/organizations/README.md "Drafts").',
        'Services/ParticipantImport/SiteSnapshotReader.php' => self::WRITE,
        'Services/PuzzleIntelligence/OwnRecordRecalculator.php' => 'v12\'s fit: a miss counts only without a suspicious time (OwnRecordSql::countsAsResult()); a day with one still is a day the player puzzled.',
        'Services/PuzzleIntelligence/UsualChangeRecalculator.php' => 'v13\'s fit: the rule is OwnRecordSql::countsAsResult(), which leaves suspicious results out.',
        'Services/PuzzleIntelligence/UsualChangeReconstructor.php' => 'v13\'s reconstruction: the same rule as its fit (OwnRecordSql::countsAsResult()), an own suspicious time itself gets its prediction like every other reconstruction.',
        'Services/PuzzleIntelligence/OwnRecordReconstructor.php' => 'v12\'s reconstruction: the same rule as its fit (OwnRecordSql::countsAsResult()), an own suspicious time itself gets its prediction like every other reconstruction.',
        'Services/PuzzleIntelligence/PuzzleIntelligenceRecalculator.php' => 'Background: picks the players and puzzles to recompute - the calculators leave suspicious results out.',
        'Services/PuzzlingTeamMemberConversion.php' => self::WRITE,
        'Services/SeriesEditions/SeriesEditionReconciler.php' => self::WRITE,
        'Entity/GalleryItem.php' => self::WRITE . ' A result put into an album by its id (docs/features/galleries.md) - the album shows it only while it is shown to others (ResultPhotosVisibility leaves a suspicious one out).',
        'Entity/EventHiddenResult.php' => self::WRITE . ' An event team hides one result from the event\'s Community photos, by its id - no figure.',
        'Entity/ProfileHiddenResultPhotos.php' => self::WRITE . ' A pair/team member hides one result from their own profile\'s photos, by its id - no figure.',
        'Services/Gallery/AlbumItemsSource.php' => 'An album\'s candidates only (docs/features/galleries.md §2.3) - GetSharedResultPhotos lists them through ResultPhotosVisibility, which leaves a suspicious result out.',
    ];

    public function testEveryReadOfSolvingResultsIsADecision(): void
    {
        $undecided = [];
        $stale = self::NOT_FILTERED;
        $root = (string) realpath(__DIR__ . '/../src');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            // The SQL lives in strings - a comment mentioning the table or the flag decides nothing
            $code = '';

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                    continue;
                }

                $code .= is_array($token) ? $token[1] : $token;
            }

            // ResultsTogether (a pair's/team's printed "N together") leaves suspicious results out
            if (str_contains($code, 'puzzle_solving_time') === false || stripos($code, 'suspicious') !== false || str_contains($code, 'ResultsTogether::')) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1);
            unset($stale[$relative]);

            if (array_key_exists($relative, self::NOT_FILTERED) === false) {
                $undecided[] = $relative;
            }
        }

        sort($undecided);

        self::assertSame([], $undecided, 'These files read puzzle_solving_time without leaving suspicious results out (`suspicious = false`). Add the condition, or list the file here with the reason.');
        self::assertSame([], array_keys($stale), 'These files now handle suspicious results or no longer read puzzle_solving_time - remove them from the list.');
    }
}
