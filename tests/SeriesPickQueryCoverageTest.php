<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A series pick (docs/features/events-page/high-frequency-series.md) is a solving time linked to a series through
 * puzzle_solving_time.competition_series_id - its competition_id is the edition MySpeedPuzzling found, or NULL
 * (series-level). The read side has no chokepoint: every query is hand-written SQL. So every file whose code (comments
 * aside) reads puzzle_solving_time together with competition_id either mentions competition_series_id (it decided what
 * a series pick is for it) or is listed here with the reason it does not need to - or fails this test until its author
 * has made that decision. Per file: SeriesPickCanaryTest proves the surfaces.
 */
final class SeriesPickQueryCoverageTest extends TestCase
{
    private const string ROUND_LEVEL = 'Round level: a time belongs to a round only through its competition - an automatic link has its round exactly like an explicit one, a series-level time is on no round.';
    private const string PER_COMPETITION = 'Per competition: an automatic link counts for its edition; a series-level time belongs to no edition.';
    private const string PARTICIPANTS = 'Reads event participants or who took part in an event (competition_participant), not the event of a time.';
    private const string NOT_A_TIMES_EVENT = 'competition_id here is not the event of a solving time (another table\'s column, or a reference only).';
    private const string RELEASES_ON_DELETE = 'Write side: deleting an edition releases its automatic links to series-level together with their match kind; the series reconcile re-matches them.';
    private const string RULES_ELSEWHERE = 'Reads the event of a time through AchievementSqlRules, whose joins decide series picks (COALESCE(c.series_id, pst.competition_series_id)).';

    /** Files reading puzzle_solving_time with competition_id that do not need to know about series picks */
    private const array NOT_SERIES_AWARE = [
        'MessageHandler/BackfillFeedEventsHandler.php' => self::NOT_A_TIMES_EVENT . ' The feed row keeps the edition only (feed_event.competition_id, the event chip and the Events chip); a series pick has no edition to show.',
        'MessageHandler/ReweighFeedEventsHandler.php' => self::NOT_A_TIMES_EVENT . ' Only whether a time was at an event (weight 1), as FeedFactsCalculator: an edition link; a series pick alone does not count.',
        'MessageHandler/RecalculateFeedPlacesHandler.php' => self::NOT_A_TIMES_EVENT . ' Only whether a time was at an event (weight 1), as FeedFactsCalculator: an edition link; a series pick alone does not count.',
        'Services/HomeFeed/FeedFactsCalculator.php' => self::NOT_A_TIMES_EVENT . ' Only whether a time was at an event (weight 1): an edition link; a series pick alone does not count.',
        'Query/GetPlacesOfName.php' => self::NOT_A_TIMES_EVENT,
        'Query/GetYearRecapFacts.php' => 'Puzzled\'s "events attended" (docs/features/puzzled-2026.md) lists the editions and one-time events a player had results at, by competition id - a series pick names no edition to show; it does count as "at an event" in the habits (YearRecapPersonResults reads competition_series_id).',
        'Query/GetRelayResultRound.php' => 'An imported relay result is always linked to its one-time event and round explicitly - never a series pick (solo-and-relays.md §2).',
        'MessageHandler/DeleteCompetitionHandler.php' => self::RELEASES_ON_DELETE,
        'Query/CountCompetitionResults.php' => self::PER_COMPETITION,
        'Query/GetCompetitionParticipants.php' => self::PARTICIPANTS,
        'Query/GetWaitingEventLinks.php' => self::NOT_A_TIMES_EVENT . ' waiting_event_link names the event a link waits for (creation-wizard.md "Backfill"); its series_id is a series pick that waits.',
        'Query/GetCompetitionPuzzles.php' => self::PER_COMPETITION,
        'Query/GetCompetitionSlugsForSitemap.php' => self::ROUND_LEVEL,
        'Query/GetEventResultClaims.php' => 'The claim modal of one imported event result - the import links it to its one-time event explicitly, never a series pick (docs/features/event-results-import).',
        'Query/GetEventWizardStructureLock.php' => 'The creation wizard\'s Structure step: whether any result is linked to one of the event\'s rounds at all (then it is read-only) - every result counts, nothing is shown.',
        'Query/GetMyDataResults.php' => self::NOT_A_TIMES_EVENT . ' "My data" shows no linked event - only the one a waiting link names (waiting_event_link, creation-wizard.md "Backfill").',
        'Query/GetNotifications.php' => self::NOT_A_TIMES_EVENT,
        'Query/GetParticipantsSheetState.php' => self::ROUND_LEVEL,
        'Query/GetOwnResultsOnPuzzles.php' => 'The player\'s results on some puzzles whatever their event, a series pick among them; the event is asked only of its imported results, which are linked to it explicitly.',
        'Query/OfficialEntryProfileStates.php' => self::ROUND_LEVEL,
        'Query/GetResultsImportStoredTabs.php' => 'Reads the imported results of a results source by their tab (event_imported_result), never by an event - the import makes one-time events, never series picks (docs/features/event-results-import/results-import-page.md).',
        'Query/GetSuggestedPlayers.php' => self::PARTICIPANTS,
        'Query/OccurrenceRounds.php' => self::ROUND_LEVEL,
        'Query/SearchPuzzle.php' => self::NOT_A_TIMES_EVENT,
        'Services/Badges/AchievementFirstMetDates.php' => self::RULES_ELSEWHERE,
        'Services/ParticipantImport/SiteSnapshotReader.php' => self::ROUND_LEVEL,
        'Entity/EventHiddenResult.php' => self::NOT_A_TIMES_EVENT . ' event_hidden_result names the event a hidden result is hidden on (docs/features/galleries.md) - the Community photos read pst.competition_id of its one event.',
        'Query/GetContentReports.php' => self::NOT_A_TIMES_EVENT . ' The event of a reported event photo (event_photo.competition_id, docs/features/galleries.md §7) - the moderation dashboard.',
        'Query/GetSharedResultPhotos.php' => self::PER_COMPETITION . ' An event\'s Community photos (docs/features/galleries.md §3.3) are the results of that edition.',
        'Query/GetCompetitionEvents.php' => self::PER_COMPETITION . ' byId(withPhotos: true): whether the event\'s Photos page has a shared finish (docs/features/galleries.md §5.1) - the same results as its Community tab.',
    ];

    public function testEveryReadOfATimesEventDecidesSeriesPicks(): void
    {
        $undecided = [];
        $stale = self::NOT_SERIES_AWARE;
        $root = (string) realpath(__DIR__ . '/../src');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = self::codeWithoutComments((string) file_get_contents($file->getPathname()));

            if (self::readsATimesEvent($code) === false) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1);

            if (str_contains($code, 'competition_series_id')) {
                continue;
            }

            unset($stale[$relative]);

            if (array_key_exists($relative, self::NOT_SERIES_AWARE) === false) {
                $undecided[] = $relative;
            }
        }

        sort($undecided);

        self::assertSame([], $undecided, 'These files read puzzle_solving_time with competition_id without a word about series picks. Decide what a series pick (competition_series_id) is for them, or list the file here with the reason.');
        self::assertSame([], array_keys($stale), 'These files now mention competition_series_id or no longer read puzzle_solving_time with competition_id - remove them from the list.');
    }

    public function testTheDetectionIgnoresComments(): void
    {
        self::assertTrue(self::readsATimesEvent(self::codeWithoutComments('<?php $sql = "SELECT competition_id FROM puzzle_solving_time";')));
        self::assertFalse(self::readsATimesEvent(self::codeWithoutComments("<?php\n// puzzle_solving_time.competition_id\n\$sql = 'SELECT 1';")));
        self::assertFalse(self::readsATimesEvent(self::codeWithoutComments('<?php $sql = "SELECT competition_round_id FROM puzzle_solving_time";')));
    }

    private static function readsATimesEvent(string $code): bool
    {
        return str_contains($code, 'puzzle_solving_time') && preg_match('/\bcompetition_id\b/', $code) === 1;
    }

    private static function codeWithoutComments(string $source): string
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}
