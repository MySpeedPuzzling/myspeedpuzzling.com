<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A solving time may have no tracker: an imported event result nobody has claimed yet (`player_id` NULL - a pair's or
 * team's with anonymous slots, or a single person's solo result without a team, solo-and-relays.md §1;
 * docs/features/event-results-import/README.md, trackerless-audit.md). Raw SQL
 * is invisible to PHPStan, so every file whose code (comments aside) reads puzzle_solving_time either shows in its SQL
 * what it does with such a row, or is listed here with the reason it does not need to - or fails this test until its
 * author has made that decision.
 *
 * What counts as showing it (on a puzzle_solving_time alias of the file - a member's `player_id` decides nothing):
 * - `<alias>.player_id IS NOT NULL`: left out at the source;
 * - `LEFT JOIN player <x> ON <x>.id = <alias>.player_id`: kept, the tracker is optional.
 * A solo-only condition or a mention of `puzzling_team_id` is no marker: plenty of files have one next to a statement
 * reading every kind of result (a 'solo' FILTER beside the totals, a team id selected beside an inner join on the
 * tracker) - those files are listed with their reason instead.
 */
final class TrackerlessTimeQueryCoverageTest extends TestCase
{
    private const string OWN = 'Reads a given player\'s results (tracked by them or as a registered member) - an imported result nobody has claimed has neither.';
    private const string SOLO = 'Reads solo results of a given player (`player_id = :playerId` / `IN (...)`), or inner-joins the player - an imported single person nobody has claimed (solo-and-relays.md §1) is nobody\'s and never read; claimed, it is the claimer\'s ordinary solo result.';
    private const string SOLO_NEEDS_UNFLAGGED = 'Reads solo results without a player filter, but only rows a single person nobody has claimed never has (unboxed = true, a stored personal prediction, a first try) - the import writes unboxed = false and first_attempt = false, and a time without a tracker has no stored prediction (never predicted; a release forgets the claimer\'s - PuzzleSolvingTime::slotReleasedBy()).';
    private const string COUNTS = 'Counts or lists results by puzzle, event, round or team, never through the tracker - an imported result counts like any other, which is right.';
    private const string MEMBERS = 'Reads a pair\'s/team\'s people from the team snapshot or puzzling_team_member - an anonymous slot is a person without an account, handled like a guest.';
    private const string PER_PLAYER = 'A per-player surface (profiles, rankings, insights, XP, notifications): an inner join on the player leaves an imported result nobody has claimed out - it is nobody\'s.';
    private const string D4 = 'Left out until somebody claims it (D4, docs/features/event-results-import/README.md): an inner join on the tracker.';
    private const string WRITE = 'Write side or integrity - moves, deletes, links or keeps track of every result, with a tracker or not.';
    private const string ADMIN = 'Admin / moderation tooling - counts or shows results to a moderator; an imported result is never in the time verification (the scan skips it).';
    private const string BACKGROUND = 'Background job or sitemap - picks puzzles, files or players, shows no person.';
    private const string PREDICTIONS = 'Reads stored predictions - an imported result nobody has claimed is never predicted (GetSolvingTimePrediction, the backfill reads a player\'s times); the side-by-side rows of a single person\'s result predicted while claimed stay after a release - a prediction of a real solve, compared with its time, no player read.';
    private const string PHOTOS = 'Players\' finished-puzzle photos - an imported result has none.';

    /** Files reading puzzle_solving_time without a marker */
    private const array DECIDED = [
        'Query/GetOnlineProfileFacts.php' => 'The online result to the profile (venue-parts.md §1): whether this player has a time in the round - by `player_id = :playerId` or their place in the `team` puzzlers; a result without a tracker matches neither and is never theirs.',
        'MessageHandler/BackfillFeedEventsHandler.php' => self::D4 . ' The feed backfill inner-joins the tracker (docs/features/home-feed/phase-2-feed.md).',
        'MessageHandler/ReweighFeedEventsHandler.php' => self::WRITE . ' Recomputes the stored weight of existing feed rows (finish rows exist for tracked results only).',
        'MessageHandler/RecalculateFeedPlacesHandler.php' => self::WRITE . ' Recomputes the stored place of existing feed rows (finish rows exist for tracked results only).',
        'MessageHandler/RecordRoundResultsInFeedWhenPublished.php' => self::COUNTS,
        'Query/GetAiExportRows.php' => self::MEMBERS . ' The AI solves export: a solo result is its tracker\'s record, a pair/team result one record per registered member - an imported result nobody has claimed has no player and gives no record. The predictions export: `playerId` = a solo result\'s tracker (null on a pair/team result or a tracker-less one), never used to drop a row.',
        'Query/GetGroupMemberSoloCounts.php' => self::SOLO . ' Model v3: the solo results of pair/team members (`player_id IN (registered members)`).',
        'Query/GetBeatYourTime.php' => self::SOLO . ' Both sides are solo results of a player (`player_id = :viewerId`, an inner join on the other player).',
        'Query/GetPlacesOfName.php' => 'Where a name is stored, for the admin who deletes it for good (hidden-names.md): an imported result nobody has claimed is one of the places, a partner on results is found with a tracker or not.',
        'Query/GetPlayerUsualChange.php' => 'v13\'s inputs of one player: their own solo results (`player_id = :playerId`).',
        'Query/GetPlayerOwnRecord.php' => 'v12\'s inputs of one player: their own solo results (`player_id = :playerId`), and the days of every result they took part in - also as a member of a pair/team result nobody tracks.',
        'Query/GetQuestionsForYou.php' => self::SOLO . ' The viewer\'s own best solo time on the routed question\'s puzzle (`mine.player_id = :viewer`).',
        'Services/PuzzleQa/PuzzleQaRouting.php' => 'Who solved the puzzle: the tracker (`player_id IS NOT NULL`) or a registered member from the team snapshot - an imported result nobody has claimed names nobody; claimed, its claimer is a solver (docs/features/home-feed/phase-5-puzzle-qa.md "Who can be asked").',
        'Services/PuzzleQa/PuzzleQaRules.php' => self::OWN . ' "Solved it" asks about one given player (`player_id = X` or a member of the team snapshot).',
        'Query/GetFeedViewerSets.php' => self::OWN . ' The best time is of their own solo results (`player_id = :viewerId`).',
        'ConsoleCommands/RecalculatePuzzleStatisticsConsoleCommand.php' => self::BACKGROUND,
        'ConsoleCommands/WarmupImgproxyCacheConsoleCommand.php' => self::BACKGROUND,
        'Controller/EditTimeController.php' => 'Only the edit form\'s name contains the table\'s name - no query.',
        'MessageHandler/BackfillPuzzlingTeamsHandler.php' => self::WRITE,
        'MessageHandler/BackfillRoundPuzzleRevealsHandler.php' => self::WRITE,
        'MessageHandler/CleanupEmptyPuzzlingTeamsHandler.php' => self::WRITE,
        'MessageHandler/ConvertCompetitionToSeriesHandler.php' => self::WRITE,
        'MessageHandler/DeleteCompetitionHandler.php' => self::WRITE,
        'MessageHandler/DeleteCompetitionRoundHandler.php' => self::WRITE,
        'MessageHandler/DeleteCompetitionSeriesHandler.php' => self::WRITE,
        'MessageHandler/DeletePlayerHandler.php' => self::OWN,
        'MessageHandler/RecalculateIncrementalPuzzleIntelligenceOnSolvingTimeChange.php' => 'A solo time\'s player\'s metrics: a time without a tracker (an imported single person nobody has claimed, solo-and-relays.md §1) returns before anything - nobody\'s metrics.',
        'Query/AchievementSqlRules.php' => self::OWN,
        'Query/CountCompetitionResults.php' => self::COUNTS,
        'Query/CountPlayerSolves.php' => self::OWN,
        'Query/FindSimilarSpeedPuzzler.php' => self::SOLO,
        'Query/GetAccountDeletionSummary.php' => self::OWN,
        'Entity/WaitingEventLink.php' => 'A link the player made for their own time - an imported result is refused before (canBeModifiedBy()).',
        'Services/PuzzleIntelligence/Group/GroupForwardParity.php' => 'The read-only parity check of the pair/team forward path (console): solo results by a given member\'s `player_id`, pair/team results by `puzzling_team_member` - an imported result nobody has claimed is nobody\'s; its anonymous slots are guests, as in the replay.',
        'Services/PuzzleIntelligence/Group/GroupShownPredictions.php' => 'The daily sweep of the frozen pair/team predictions (cron, no viewer): only times that have a `group_shown` row (an add by a signed-in tracker) - it recomputes their fingerprint from the time, tracker or not, and removes a stale row; nothing is shown.',
        'Query/GetLineUpSynergyInputs.php' => 'Insights "How you do together": counts results by the viewer\'s own pairs/teams (`puzzling_team_id`, never the tracker) - an imported result of the line-up counts like any other; the members\' paces come from the stored model state.',
        'Query/GetLineUpEstimateInputs.php' => 'The pair/team forward path\'s inputs for line-ups the viewer is in: solo results by the given members\' `player_id`, pair/team results by `puzzling_team_member` or the given team ids - an imported result nobody has claimed has neither, and its anonymous slots are guests (unknown members) like the daily replay\'s.',
        'Query/GetLinkableSolvingTimes.php' => self::OWN,
        'Query/GetMyRelaxSolves.php' => self::OWN,
        'Query/GetMyWaitingTimes.php' => self::OWN,
        'Query/GetEventDayFacts.php' => 'The add form\'s "When was it?" (docs/features/event-day-hint.md): the day most results of a puzzle at an event carry - an imported result without a player is a result of that event on its day and counts like any other; no identity is read.',
        'Query/GetPopularPuzzles.php' => 'Counts players per puzzle and event for the popular view, never through the tracker: an imported result without a player counts as one player (docs/features/puzzle-overview/popular-puzzles.md), its event like any other.',
        'Query/GetWaitingEventLinks.php' => 'Waiting event links by id - only the player\'s own times ever get one (canBeModifiedBy() refuses an imported result).',
        'Query/GetAnalyticsStudioLineupHistory.php' => 'Analytics studio line-up history (analytics-studio.md §2.7): reads a group\'s results through puzzling_team_id, never the tracker - an imported result without one belongs to the group and counts (TrackerlessTimeCanaryTest).',
        'Query/GetAppStatistics.php' => 'The admin page of the apps (docs/features/activity-analytics.md "The page"): the average number of results the same players added by hand before and after their first day in an app (`result.player_id = switched.player_id`) - an imported result nobody has claimed is nobody\'s.',
        'Query/GetAdminCompetitions.php' => self::ADMIN,
        'Query/GetAdminSeries.php' => self::ADMIN,
        'Query/GetAllPlayerIdsWithSolveTimes.php' => 'Background: every player with a result - `id IS NOT NULL` leaves a time without a tracker out.',
        'Query/GetBadges.php' => self::OWN,
        'Query/GetBorrowedPuzzles.php' => self::OWN,
        'Query/GetBotTrustEligibility.php' => self::OWN,
        'Query/GetBrandDirectory.php' => self::COUNTS,
        'Query/GetBrandHub.php' => self::COUNTS,
        'Query/GetCandidatePrediction.php' => self::SOLO,
        'Query/GetCatalogueNumbers.php' => self::COUNTS,
        'Query/GetComparisonPeople.php' => self::OWN,
        'Query/GetComparisonResults.php' => 'Compares chosen players (solo) and pairs/teams - a team gets into a line-up only through its registered members (SearchComparisonTeams), which an imported result nobody has claimed has none of.',
        'Query/GetCompetitionParticipants.php' => self::OWN,
        'Query/GetCompetitionPuzzles.php' => self::COUNTS,
        'Query/GetCompetitionSlugsForSitemap.php' => self::BACKGROUND,
        'Query/GetContentDigestRecipients.php' => self::OWN,
        'Query/GetCoPuzzlers.php' => self::OWN,
        'Query/GetViewerLineUps.php' => self::OWN,
        'Query/GetDuplicateCandidates.php' => self::OWN,
        'Query/GetDuplicatePuzzleSignalCandidates.php' => 'Admin: the same person\'s results on two puzzles - a time without a tracker or member is nobody\'s, NULL never pairs with NULL.',
        'Query/GetEventResultClaims.php' => 'Claims of imported event results (docs/features/event-results-import/README.md "Claiming a spot", solo-and-relays.md §1): who holds a spot - a time without a tracker is exactly what it reads, a single person\'s claimer is its tracker (`pst.player_id = :playerId`); the tracker is never joined.',
        'Query/GetEventWizardStructureLock.php' => 'The creation wizard\'s Structure step: whether any result is linked to one of the event\'s rounds at all (then it is read-only) - every result counts, nothing is shown.',
        'Query/GetExportablePuzzleSolveSummary.php' => self::OWN,
        'Query/GetExportableSolvingTimes.php' => self::OWN,
        'Query/GetFastestGroups.php' => self::D4,
        'Query/GetFastestPairs.php' => self::D4,
        'Query/GetFinishedPhotoAnalyses.php' => self::PHOTOS,
        'Query/GetFinishedPhotosForAnalysis.php' => self::PHOTOS,
        'Query/GetFirstTryTimes.php' => self::OWN,
        'Query/GetGettingStartedProgress.php' => self::OWN,
        'Query/GetGroupPuzzleFirstAttempts.php' => 'Reads PlayerBaselineCalculator::qualifyingFirstAttemptsQuery() - which leaves a time without a tracker out at the source (`pst.player_id IS NOT NULL`).',
        'Query/GetImageEstimateEvaluationRows.php' => self::PREDICTIONS,
        'Query/GetImportPuzzleCandidates.php' => 'The data import\'s pairing: whether the importing player solved a catalogue puzzle (`player_id = :playerId`) - a result nobody claimed is nobody\'s.',
        'Query/GetImportPuzzleScreen.php' => 'The data import\'s Puzzles summary: the result a row of the player\'s own import was paired with, by its id (the pairing reads only results tracked by the importing player, or made by their earlier import) - its tracker is never joined.',
        'Query/GetImportRowsOnProfile.php' => 'The data import\'s pairing: results tracked by the importing player (`player_id = :playerId`), and the result a row of an earlier import of theirs made, by its id - a result nobody claimed is neither.',
        'Query/GetInsightsActivity.php' => self::OWN,
        'Query/GetInsightsFingerprint.php' => self::OWN,
        'Query/GetInsightsGroupResults.php' => self::OWN,
        'Query/GetInsightsPaceHistory.php' => self::OWN,
        'Query/GetInsightsRatingInputs.php' => self::SOLO,
        'Query/GetInsightsResolveCandidates.php' => self::OWN,
        'Query/GetInsightsResultCount.php' => self::SOLO,
        'Query/GetInsightsShelf.php' => self::OWN,
        'Query/GetInsightsSoloResults.php' => self::SOLO,
        'Query/GetMyDataResultContext.php' => 'Reads how one result was added and its label, by the id of a result MyDataResultEditor::rowOf() proved to be the signed-in player\'s own (tracked by them or as a registered member) - nothing of its tracker is read.',
        'Query/GetMyDataResults.php' => self::OWN,
        'Query/GetOwnFieldMatches.php' => self::OWN,
        'Query/GetNotifications.php' => self::PER_PLAYER,
        'Services/ResultSocial/CommentNotifications.php' => 'whoMayOpen(): whether a reply receiver may still open one result (its owners, its privacy, blocks) - the comment\'s result was already decided commentable by the caller; no time figure, no ranking.',
        'Query/GetExportableComments.php' => self::PER_PLAYER,
        'Query/GetExportableReactions.php' => self::PER_PLAYER,
        'Query/GetResultReactions.php' => 'Counts reactions on results the caller already decided about (a tracker-less result gets no reactions row - GetReactableResult).',
        'Query/GetResultEventName.php' => 'The names of one result\'s event and round - reads no player.',
        'Query/GetResultStoryFacts.php' => 'The story card of a result its tracker shares - an INNER JOIN on the tracker leaves a tracker-less result out.',
        'Query/GetPendingPuzzleProposals.php' => self::ADMIN,
        'Query/GetPersonalEstimates.php' => self::OWN,
        'Query/GetPiecesHub.php' => self::COUNTS,
        'Query/GetPlayerActivityCalendar.php' => self::OWN,
        'Query/GetPlayerBaselineProgress.php' => self::SOLO_NEEDS_UNFLAGGED,
        'Query/GetSkillTierProgress.php' => self::SOLO_NEEDS_UNFLAGGED . ' "6 of 10 puzzles": the player\'s own solo results (`player_id = :playerId`), and per puzzle its first tries - counted without a player condition on purpose, exactly like the batch (PlayerSkillCalculator::preloadPuzzleData(), computeEntriesFromDb()) and GetPlayerBaselineProgress::solveProgress(), so the number never says something else than the tier.',
        'Query/GetPlayerBestSoloTimes.php' => self::SOLO,
        'Query/GetPlayerChartData.php' => self::OWN,
        'Query/GetPlayerDuplicateCases.php' => self::OWN,
        'Query/GetPlayerIdsForSitemap.php' => self::BACKGROUND,
        'Query/GetMyNumbers.php' => self::OWN,
        'Query/GetPlayerMonths.php' => self::OWN,
        'Query/GetOtherLineUpsAsFast.php' => self::COUNTS,
        'Query/GetPlayerPaces.php' => self::SOLO,
        'Query/GetPlayerPrediction.php' => self::SOLO,
        'Query/GetPlayerPredictions.php' => self::SOLO,
        'Query/GetPlayerProfile.php' => self::OWN,
        'Query/GetPlayerPuzzleSolves.php' => self::OWN,
        'Query/GetPlayerPuzzleTimes.php' => self::OWN,
        'Query/GetFirstSolves.php' => self::OWN,
        'Query/GetTimesOnListedPuzzles.php' => self::OWN,
        'Value/PuzzleCardLines.php' => self::OWN,
        'Query/GetPuzzleChessGames.php' => 'By its id, whether everybody who played a kept game of puzzle chess is in the one result made of it (docs/features/puzzle-chess.md): always tracked by whoever added it.',
        'Query/GetPuzzleCardTimes.php' => self::OWN,
        'Query/GetPlayerReviewCounts.php' => self::OWN,
        'Query/GetPlayerSolvedPuzzles.php' => self::PER_PLAYER,
        'Query/GetPlayerStatistics.php' => self::OWN,
        'Query/GetPlayerStatsSnapshot.php' => self::OWN,
        'Query/GetPlayerSuspiciousTimes.php' => self::OWN,
        'Query/GetPredictionBasis.php' => 'The recap card: what the shown prediction of one time rested on (its stored prediction + side row - a time without a tracker is never predicted) and the player\'s own last solo time before it (`player_id = :playerId`).',
        'Query/GetPredictionCalibration.php' => self::PREDICTIONS,
        'Query/GetPredictionPairRows.php' => self::PREDICTIONS,
        'Query/GetProgressionDrift.php' => self::PER_PLAYER,
        'Query/GetEarlierTimes.php' => 'The own profile\'s newest result against earlier ones: the owner\'s solo results (`player_id = :people`) or those of one of their own pairs / teams (`puzzling_team_id`) - an imported result of the pair counts like any other.',
        'Query/GetProfileNumbers.php' => self::OWN,
        'Query/GetProfilePeople.php' => self::MEMBERS,
        'Query/GetProfileCardFacts.php' => self::SOLO,
        'Query/GetOwnResultsOnPuzzles.php' => 'The player\'s own results, and on purpose the event\'s imported ones nobody has claimed: one with the same time is probably theirs, so it is not added a second time without a question ("Your official times"). Nothing of them is shown.',
        'Query/OfficialEntryProfileStates.php' => self::OWN,
        'Query/GetPuzzleIdsForSitemap.php' => self::BACKGROUND,
        'Query/GetPuzzleMergeReviewQueue.php' => self::ADMIN,
        'Query/GetPuzzlePickerSuggestions.php' => self::OWN,
        'Query/GetPuzzleSpeedPercentiles.php' => 'Puzzle-level percentiles of every solo time - an imported single person nobody has claimed is a real time of the puzzle and their own solver (`COUNT(DISTINCT COALESCE(player_id, id))`, solo-and-relays.md §1).',
        'Query/GetPuzzlingTeamDetail.php' => self::COUNTS,
        'Query/GetRanking.php' => 'Ranks a given player (`player_id = :playerId`), counts rankings by `COUNT(DISTINCT player_id)` (NULL not counted) or inner-joins the player - an imported single person nobody has claimed is left out until claimed (D4, solo-and-relays.md §1).',
        'Query/GetRecentActivity.php' => self::D4,
        'Query/GetRelayResultRound.php' => 'The round a relay team\'s result is ranked on (solo-and-relays.md §2), by the result\'s id - no person read, with a tracker or not.',
        'Query/GetRecentIdenticalSolvingTime.php' => self::OWN,
        'Query/GetResultReviewEmailCandidates.php' => self::OWN,
        'Query/GetResultReviewEmails.php' => self::OWN,
        'Query/GetSandboxSimulationData.php' => self::OWN,
        'Query/GetSeatingSeedTimes.php' => self::OWN,
        'Query/GetSolveTimeDistribution.php' => 'Counts solvers per kind: a pair/team by puzzling_team_id, which an imported team always has, a solo row by COALESCE(player_id, id) - each anonymous team and each single person nobody has claimed (solo-and-relays.md §1) is one solver.',
        'Query/CountRoundFinishedTimesOverLimit.php' => 'The typo guard of a typed time limit counts a round\'s finished times - an imported one nobody has claimed is one of them like any other.',
        'Query/GetSolveXpDisplayInfo.php' => self::OWN,
        'Query/GetSolvesOfPuzzles.php' => self::OWN,
        'Query/GetSolvingTimePrediction.php' => 'A given time\'s tracker - none on an imported result nobody has claimed, then no prediction (resultForTime()).',
        'Query/GetSolvingTimesLookup.php' => self::OWN,
        'Query/GetStatistics.php' => self::COUNTS,
        'Query/GetCommunityPulse.php' => 'The apps\' home-screen widget (docs/features/mobile-apps/widget.md) and "Today in the community" on the web homepage and the apps\' guest Home (CommunityShowcase): the numbers count every result of the last 24 hours except imports (`created_via`), the named rows inner-join the tracker and read solo results only - a result nobody has claimed is never named.',
        'Query/GetResultSavedFromStopwatch.php' => 'The player\'s own result saved from their stopwatch (`player_id = :playerId`), only its id for a link on their own page.',
        'Query/GetSharedStopwatch.php' => 'Is the result saved from a clock on several phones still there: saved by one of them, so it has a tracker.',
        'Query/GetStopwatchMilestones.php' => self::PER_PLAYER,
        'Query/GetStoredFileReferences.php' => self::WRITE,
        'Query/GetResultPhotoCounts.php' => 'The leaderboard\'s camera (docs/features/result-photos.md phase 3): photos of rows the leaderboard statements already chose (they decided about suspicious, unfinished and imported results), asked by id - no figure, no other row; an imported result shows no photo (`created_via`).',
        'Value/ResultPhotoPaths.php' => 'A result\'s photos 2-5 of a row the calling query already chose (docs/features/result-photos.md) - no figure, no other row.',
        'MessageHandler/ShowOlderResultPhotosToOthersHandler.php' => '"Show all older photos to others" (docs/features/result-photos.md §1): the player\'s own results with a photo get a switch row - a write about photos, no figure; a result needing verification keeps its photos like any other; an imported result is left out by `created_via`, and has no tracker to match anyway.',
        'Query/GetContentReports.php' => 'The admins\' report list (docs/features/content-reports.md): the photos of the one reported result, whatever it is - admin tooling, no figure.',
        'Query/GetOlderPrivateResultPhotos.php' => 'Edit profile counts the player\'s own photos without a "Show to others" decision (docs/features/result-photos.md §1) - their own results, photos only, no figure.',
        'Services/ResultPhotos/ResultCardPhoto.php' => 'The share card\'s picture (docs/features/result-photos.md "Share card"): one result the card already shows, asked by id whether its cover is shown to others - no figure, no list, no other row; an imported result shows no photo (`created_via`).',
        'Services/ResultPhotos/ResultPhotosVisibility.php' => 'Who sees a result\'s photos (docs/features/result-photos.md §4): a condition on a row the calling query already chose - no figure, no other row; an imported result shows no photo (`created_via`).',
        'Services/ResultPhotos/ProfileHiddenResultPhotosRule.php' => 'Whether a result\'s photos are hidden from one member\'s profile (docs/features/result-photos.md "Hide from my profile"): a condition on a row the calling query already chose - no figure, no other row.',
        'Query/GetSuggestedPlayers.php' => self::OWN,
        'Query/GetPlayerMonthRecap.php' => self::OWN . ' The month recap (docs/features/month-recap.md): the results come from YearRecapPersonResults (marker there), an imported one without its time.',
        'Query/GetYearRecapState.php' => self::OWN . ' Puzzled\'s staleness (RecapFreshness): whether the player added a result after the recap was computed - nothing is counted or shown.',
        'Query/GetYearRecapFacts.php' => self::OWN . ' Puzzled (docs/features/puzzled-2026.md): the person-results come from YearRecapPersonResults (marker there); the speed fact reads the player\'s own solo rows and leaves imported results out (`created_via`).',
        'Query/GetYearRecapCommunityFacts.php' => self::COUNTS . ' Puzzled\'s community totals (docs/features/puzzled-2026.md) count every result of the year; its people come from YearRecapPersonResults, where a result nobody has claimed is nobody\'s.',
        'Query/GetSuspicionEntryFacts.php' => self::OWN,
        'Query/GetSuspiciousTimeCaseDetail.php' => self::ADMIN,
        'Query/GetModerationEscalations.php' => 'Joins a time verification case\'s time only for its puzzle (name, picture) on "Passed to the team" - no player of the time is read.',
        'Query/GetSuspiciousTimeEvidence.php' => self::ADMIN,
        'Query/GetSuspiciousTimeQueue.php' => self::ADMIN,
        'Query/GetSuspiciousTimeReferences.php' => self::COUNTS,
        'Query/GetSuspiciousTimesOverview.php' => self::ADMIN,
        'Query/GetTeamPlayers.php' => self::MEMBERS,
        'Query/GetTimesAwaitingImagePredictions.php' => self::SOLO,
        'Query/GetUnsolvedPuzzles.php' => self::OWN,
        'Query/GetMyCollectionTotals.php' => self::OWN,
        'Query/GetOwnMarksOnPuzzles.php' => self::OWN,
        'Query/GetUserPuzzleStatuses.php' => self::OWN,
        'Query/GetUserSolvedPuzzles.php' => self::OWN,
        'Query/GetXpHistory.php' => self::OWN,
        'Query/GetYearAgoResults.php' => self::OWN . ' YearAgoRules (docs/features/quiet-notices.md "A year ago today"): tracked by them or as one of its pair or team, so also an imported result they claimed; the tracker is never joined.',
        'Query/GetYearAgoToTell.php' => self::OWN . ' As GetYearAgoResults.',
        'Query/GetXpLaunchVerification.php' => self::ADMIN,
        'Query/GetJoinedPuzzleOwnThings.php' => self::OWN,
        'Query/IsPuzzleInUse.php' => self::WRITE,
        'Query/JustAddedPuzzle.php' => 'Whether a result on the puzzle is not the player\'s own - one without a tracker is not (`IS DISTINCT FROM`), so a moderator decides.',
        'Query/OccurrenceRounds.php' => self::COUNTS,
        'Query/SearchComparisonTeams.php' => self::OWN,
        'Query/SearchPuzzle.php' => self::OWN,
        'Query/ShownRoundResults.php' => self::COUNTS,
        'Repository/DataImportRowRepository.php' => 'The data import: whether the result an import\'s row made - or was settled as "already yours" with - still exists, by its id only: nothing of the result is read, with or without a tracker.',
        'Repository/FinishedPhotoAnalysisRepository.php' => self::PHOTOS,
        'Repository/PuzzlingTeamRepository.php' => self::WRITE,
        'Repository/SuspiciousTimeCheckRepository.php' => self::WRITE,
        'Services/Badges/AchievementFirstMetDates.php' => self::OWN,
        'Services/Community/PlayerMomentDetector.php' => self::PER_PLAYER,
        'Services/Digest/PlayerPeriodActivityReader.php' => self::OWN,
        'Services/Drafts/UnpublishBlockers.php' => self::COUNTS,
        'Services/Insights/GroupCoordinationFitter.php' => self::MEMBERS,
        'Services/PuzzleIntelligence/Model/AttemptFlags.php' => self::OWN,
        'Services/PuzzleIntelligence/Model/UnboxedFirstTries.php' => self::SOLO_NEEDS_UNFLAGGED,
        'Services/PuzzleIntelligence/MspRatingCalculator.php' => self::SOLO,
        'Services/PuzzleIntelligence/UsualChangeReconstructor.php' => 'v13\'s reconstruction of one player: the same rows as GetPlayerUsualChange.',
        'Services/PuzzleIntelligence/OwnRecordReconstructor.php' => 'v12\'s reconstruction of one player: the same rows as GetPlayerOwnRecord.',
        'Services/PuzzleIntelligence/PlayerPaceHistoryWriter.php' => 'Reads PlayerBaselineCalculator::qualifyingFirstAttemptsQuery() (which leaves a time without a tracker out at the source) and players after a given id (`player_id > :after` - never NULL).',
        'Services/PuzzleIntelligence/RepeatResiduals.php' => self::SOLO,
        'Services/PuzzleIntelligence/StatisticalInputsSql.php' => self::SOLO,
        'Services/PuzzleStatisticsCalculator.php' => 'Puzzle statistics count every result; best times are per solver, and an imported result nobody has claimed is its own team (COALESCE(player_id, puzzling_team_id, id)).',
        'Services/PuzzlingTeamMemberConversion.php' => self::WRITE,
        'Services/RoundResults/RoundResultsReconciler.php' => self::WRITE,
        'Services/SeriesEditions/SeriesEditionReconciler.php' => self::WRITE,
        'Services/TimesLeaderboardSql.php' => 'Checks a Times board snapshot\'s stored best time by its id against its own entry (a player or a team the board took from GetFastest*, which leave a time without a tracker out) - no result of its own.',
        'Services/Xp/XpChainRecomputer.php' => 'XP of a solve\'s participants - an imported result nobody has claimed has none, so nothing happens (participantsOf()).',
        'Services/Xp/XpHistoryReplay.php' => self::OWN,
        'Entity/GalleryItem.php' => 'A result put into an album by its id - only one the owner may edit is ever listed (D3, docs/features/galleries.md), which an imported result nobody claimed never is.',
        'Entity/EventHiddenResult.php' => 'An event team hides one result from the event\'s Community photos, by its id - only results with a finish photo are listed there, which an imported result never has.',
        'Entity/ProfileHiddenResultPhotos.php' => 'A pair/team member hides one result from their own profile\'s photos, by its id - only results with a finish photo, never an imported one (ProfileHiddenResultPhotosRule).',
        'Services/Gallery/AlbumItemsSource.php' => 'An album lists only results its owner may edit (sqlEditableBy - a tracker or a member) and ResultPhotosVisibility refuses an imported result - an unclaimed one never shows.',
        'Query/GetGalleryPickerResults.php' => 'The owner\'s own results (tracked by them or a pair/team they are in - sqlPlayerResults), imported ones excluded - an unclaimed result is nobody\'s.',
    ];

    public function testEveryReadOfSolvingTimesDecidesAboutATimeWithoutTracker(): void
    {
        $undecided = [];
        $stale = self::DECIDED;
        $root = (string) realpath(__DIR__ . '/../src');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            // The SQL lives in strings - a comment mentioning the table or the column decides nothing
            $code = '';

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                    continue;
                }

                $code .= is_array($token) ? $token[1] : $token;
            }

            if (str_contains($code, 'puzzle_solving_time') === false || self::hasMarker($code)) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1);
            unset($stale[$relative]);

            if (array_key_exists($relative, self::DECIDED) === false) {
                $undecided[] = $relative;
            }
        }

        sort($undecided);

        self::assertSame([], $undecided, 'These files read puzzle_solving_time without deciding about a time without a tracker (an imported event result nobody has claimed, docs/features/event-results-import/README.md). Leave it out (`pst.player_id IS NOT NULL`), keep it (`LEFT JOIN player x ON x.id = pst.player_id`), or list the file here with the reason.');
        self::assertSame([], array_keys($stale), 'These files now carry a marker or no longer read puzzle_solving_time - remove them from the list.');
    }

    public function testTheMarkersAreBoundToTheSolvingTimeTable(): void
    {
        self::assertTrue(self::hasMarker('SELECT pst.player_id FROM puzzle_solving_time pst WHERE pst.player_id IS NOT NULL'));
        self::assertTrue(self::hasMarker('FROM puzzle_solving_time pst LEFT JOIN player owner ON owner.id = pst.player_id'));
        self::assertTrue(self::hasMarker('FROM puzzle_solving_time WHERE puzzle_solving_time.player_id IS NOT NULL'));

        // A member's player id says nothing about the tracker
        self::assertFalse(self::hasMarker('FROM puzzle_solving_time pst JOIN puzzling_team_member ptm ON ptm.team_id = pst.puzzling_team_id WHERE ptm.player_id IS NOT NULL'));
        self::assertFalse(self::hasMarker('FROM puzzle_solving_time pst LEFT JOIN player p ON p.id = ptm.player_id'));
        self::assertFalse(self::hasMarker('FROM puzzle_solving_time pst INNER JOIN player owner ON owner.id = pst.player_id'));
    }

    private static function hasMarker(string $code): bool
    {
        // Aliases the file gives the table: `puzzle_solving_time pst`, `puzzle_solving_time AS t`
        preg_match_all('/\bpuzzle_solving_time\s+(?:AS\s+)?(?!(?:WHERE|INNER|LEFT|RIGHT|JOIN|ON|SET|GROUP|ORDER|USING|CROSS|WITH|UNION|LIMIT)\b)([a-z_]\w*)/i', $code, $matches);
        $aliases = implode('|', array_map(static fn (string $alias): string => preg_quote($alias, '/'), ['puzzle_solving_time', ...$matches[1]]));

        return preg_match('/(?<![\w.])(?:' . $aliases . ')\.player_id\s+IS\s+NOT\s+NULL/i', $code) === 1
            || preg_match('/LEFT\s+JOIN\s+player\s+(?:AS\s+)?(\w+)\s+ON\s+\1\.id\s*=\s*(?:' . $aliases . ')\.player_id\b/i', $code) === 1;
    }
}
