<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A round's official results through the internal API (docs/features/internal-api.md "Round results") - the results
 * desk's write path RecordRoundResults, publish/unpublish - and a league reading them. Made-up names only.
 *
 * The round: venue B, week 1, Competitive of the Brookfield league fixture - Blue Border, Quick Corners and Piece Keepers
 * (pairs), 90 minutes, published.
 */
final class RoundResultsInternalApiTest extends WebTestCase
{
    use InternalApiRequests;

    private const string UNKNOWN_ROUND = '018d0060-0000-0000-0000-000000009999';

    public function testReadsTheRoundWithItsEntries(): void
    {
        $browser = self::createClient();

        $round = self::callInternalApi($browser, 'GET', self::path());
        self::assertResponseIsSuccessful();
        self::assertSame(LeagueFixture::round('b', 'competitive', 1), $round['roundId']);
        self::assertSame(LeagueFixture::VENUE_B, $round['competitionId']);
        self::assertSame(90, $round['minutesLimit']);
        self::assertTrue($round['published']);

        $entries = self::entriesByParticipant($round);
        $blue = $entries[LeagueFixture::PARTICIPANT_B_BLUE_1];
        self::assertSame('team', $blue['kind']);
        self::assertStringStartsWith('team:', self::str($blue['entry']));
        self::assertSame([LeagueFixture::PARTICIPANT_B_BLUE_1, LeagueFixture::PARTICIPANT_B_BLUE_2], self::sorted($blue['participantIds']));
        self::assertSame(['finished', 3650, null], [$blue['status'], $blue['seconds'], $blue['puzzleId']]);
        self::assertCount(3, self::list($round['entries']));

        self::callInternalApi($browser, 'GET', '/internal-api/rounds/' . self::UNKNOWN_ROUND . '/results');
        self::assertResponseStatusCodeSame(404);
        self::callInternalApi($browser, 'GET', self::path(), token: null);
        self::assertResponseStatusCodeSame(401);
    }

    public function testResultsOfAPickRoundReachTheLeagueStandings(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $logs = new TestHandler();
        self::getContainer()->get('monolog.logger.internal_api_audit')->pushHandler($logs);
        $roundId = LeagueFixture::round('b', 'competitive', 1);

        // The weekly night with two puzzles - every pair picks one
        self::callInternalApi($browser, 'PUT', '/internal-api/rounds/' . $roundId . '/puzzles', ['puzzleIds' => [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02]]);
        self::assertResponseIsSuccessful();
        self::callInternalApi($browser, 'PATCH', '/internal-api/rounds/' . $roundId, ['puzzleFormat' => 'pick', 'puzzlesToSolve' => 1]);
        self::assertResponseIsSuccessful();

        $unpublished = self::callInternalApi($browser, 'POST', self::path('unpublish-results'));
        self::assertResponseIsSuccessful();
        self::assertFalse($unpublished['published']);

        $body = ['results' => [
            // A member of the pair addresses the pair's entry
            ['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_2, 'puzzleId' => PuzzleFixture::PUZZLE_500_01, 'finished' => true, 'seconds' => 3000],
            ['participantId' => LeagueFixture::PARTICIPANT_B_QUICK_1, 'puzzleId' => PuzzleFixture::PUZZLE_500_02, 'finished' => false, 'missingPieces' => 12],
            ['participantId' => LeagueFixture::PARTICIPANT_B_KEEPERS_1, 'absent' => true],
        ]];
        $answer = self::callInternalApi($browser, 'PUT', self::path(), $body);
        self::assertResponseIsSuccessful((string) json_encode($answer));
        self::assertCount(3, self::list($answer['changed']));

        $entries = self::entriesByParticipant(self::map($answer['round']));
        $blue = $entries[LeagueFixture::PARTICIPANT_B_BLUE_1];
        self::assertSame(['finished', 3000, PuzzleFixture::PUZZLE_500_01], [$blue['status'], $blue['seconds'], $blue['puzzleId']]);
        $quick = $entries[LeagueFixture::PARTICIPANT_B_QUICK_1];
        self::assertSame(['unfinished', 488, 12, PuzzleFixture::PUZZLE_500_02], [$quick['status'], $quick['piecesPlaced'], $quick['missingPieces'], $quick['puzzleId']]);
        $keepers = $entries[LeagueFixture::PARTICIPANT_B_KEEPERS_1];
        self::assertSame(['did_not_start', null], [$keepers['status'], $keepers['puzzleId']]);
        self::assertSame(['didNotStart' => true], $keepers['result']);

        // The same body again changes nothing
        $again = self::callInternalApi($browser, 'PUT', self::path(), $body);
        self::assertResponseIsSuccessful();
        self::assertSame([], $again['changed']);

        // Credited to the reviewer player like every internal API decision
        $enteredBy = self::getContainer()->get('doctrine.dbal.default_connection')->fetchOne(
            'SELECT ct.result_entered_by_id FROM competition_team ct INNER JOIN competition_participant_round cpr ON cpr.team_id = ct.id WHERE cpr.participant_id = :participant AND ct.round_id = :round',
            ['participant' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'round' => $roundId],
        );
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $enteredBy);

        $published = self::callInternalApi($browser, 'POST', self::path('publish-results'));
        self::assertResponseIsSuccessful();
        self::assertTrue($published['published']);

        // A league of its own on just this night: pairs, total time, best 1
        $league = self::callInternalApi($browser, 'POST', '/internal-api/leagues', [
            'name' => 'Lantern Results League',
            'category' => 'duo',
            'seriesId' => LeagueFixture::SERIES_BROOKFIELD,
            'rules' => ['scoring' => ['key' => 'total_time', 'params' => []], 'count' => ['key' => 'best_n', 'params' => ['n' => 1]]],
        ]);
        self::assertResponseStatusCodeSame(201);
        $base = '/internal-api/leagues/' . self::str($league['id']);
        self::callInternalApi($browser, 'POST', $base . '/rounds', ['rounds' => [['roundId' => $roundId]]]);
        self::assertResponseIsSuccessful();
        self::callInternalApi($browser, 'PUT', $base . '/entrants', ['entrants' => [
            ['tickets' => [LeagueFixture::TICKET_BLUE_BORDER], 'name' => 'Blue Border'],
            ['tickets' => [LeagueFixture::TICKET_QUICK_CORNERS], 'name' => 'Quick Corners'],
            ['tickets' => [LeagueFixture::TICKET_PIECE_KEEPERS], 'name' => 'Piece Keepers'],
        ]]);
        self::assertResponseIsSuccessful();

        $view = self::callInternalApi($browser, 'GET', $base . '/standings');
        self::assertResponseIsSuccessful();
        $names = array_column(self::list($view['teams']), 'name', 'id');
        $rows = [];

        foreach (self::list($view['tables']) as $table) {
            foreach (self::list(self::map($table)['rows']) as $row) {
                $row = self::map($row);
                $rows[self::str($names[self::str($row['entrantId'])])] = $row;
            }
        }

        $cell = static fn (string $team): array => self::map(self::list($rows[$team]['cells'])[0]);

        self::assertSame(3000, $rows['Blue Border']['total']);
        self::assertSame(['scored', 3000, PuzzleFixture::PUZZLE_500_01], [$cell('Blue Border')['status'], $cell('Blue Border')['value'], $cell('Blue Border')['puzzleId']]);
        // Unfinished: the round's 90 minutes (+ the scoring's penalty per missing piece, none by default)
        self::assertSame(['scored', 5400, PuzzleFixture::PUZZLE_500_02], [$cell('Quick Corners')['status'], $cell('Quick Corners')['value'], $cell('Quick Corners')['puzzleId']]);
        self::assertSame(5400, $rows['Quick Corners']['total']);
        self::assertNull($cell('Piece Keepers')['puzzleId']);
        // Did not start: a missed week (best 1 of 1 - nothing to count)
        self::assertSame(['missed', null, null], [$cell('Piece Keepers')['status'], $cell('Piece Keepers')['value'], $rows['Piece Keepers']['total']]);

        // Cleared, Quick Corners have no result of the night any more
        self::callInternalApi($browser, 'PUT', self::path(), ['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_QUICK_2, 'clear' => true]]]);
        self::assertResponseIsSuccessful();
        $view = self::callInternalApi($browser, 'GET', $base . '/standings');
        $after = [];

        foreach (self::list($view['tables']) as $table) {
            foreach (self::list(self::map($table)['rows']) as $row) {
                $row = self::map($row);
                $after[self::str($names[self::str($row['entrantId'])])] = $row;
            }
        }

        $quickCell = self::map(self::list($after['Quick Corners']['cells'])[0]);
        self::assertSame(['missed', null, null, null], [$quickCell['status'], $quickCell['value'], $quickCell['puzzleId'], $after['Quick Corners']['total']]);
        self::assertSame(3000, $after['Blue Border']['total']);

        // Every write is in the audit log
        $writes = array_filter($logs->getRecords(), static fn (LogRecord $record): bool => str_starts_with($record->message, 'Internal API write')
            && is_string($record->context['path'] ?? null) && preg_match('~/rounds/[^/]+/(results|publish-results|unpublish-results)$~', $record->context['path']) === 1);
        self::assertCount(5, $writes, 'unpublish, three PUTs, publish');
    }

    public function testClearTakesTheResultAwayAndAFinishedTimeKeepsPiecesMissingFromTheBox(): void
    {
        $browser = self::createClient();

        $answer = self::callInternalApi($browser, 'PUT', self::path(), ['results' => [
            ['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'clear' => true],
            ['participantId' => LeagueFixture::PARTICIPANT_B_QUICK_2, 'finished' => true, 'seconds' => 3300, 'missingPieces' => 2],
        ]]);
        self::assertResponseIsSuccessful((string) json_encode($answer));
        $entries = self::entriesByParticipant(self::map($answer['round']));
        self::assertSame(['none', null], [$entries[LeagueFixture::PARTICIPANT_B_BLUE_1]['status'], $entries[LeagueFixture::PARTICIPANT_B_BLUE_1]['result']]);
        $quick = $entries[LeagueFixture::PARTICIPANT_B_QUICK_1];
        self::assertSame(['finished', 3300, 2], [$quick['status'], $quick['seconds'], $quick['missingPieces']]);

        // Sent without missingPieces, the count goes away again
        $answer = self::callInternalApi($browser, 'PUT', self::path(), ['results' => [
            ['entry' => $quick['entry'], 'finished' => true, 'seconds' => 3300],
        ]]);
        self::assertResponseIsSuccessful((string) json_encode($answer));
        self::assertNull(self::entriesByParticipant(self::map($answer['round']))[LeagueFixture::PARTICIPANT_B_QUICK_1]['missingPieces']);
    }

    public function testWhoPlayedIsSentWithThePairsResultAndKeptWhenLeftOut(): void
    {
        $browser = self::createClient();
        // Official-results.md "Who played": Quick Corners played week 1 with a substitute
        $answer = self::callInternalApi($browser, 'PUT', self::path(), ['results' => [
            ['participantId' => LeagueFixture::PARTICIPANT_B_QUICK_1, 'finished' => true, 'seconds' => 3400, 'lineUp' => 'substitute'],
            ['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => true, 'seconds' => 3650, 'lineUp' => 'one_missing'],
        ]]);
        self::assertResponseIsSuccessful((string) json_encode($answer));
        $entries = self::entriesByParticipant(self::map($answer['round']));
        self::assertSame(['substitute', 'one_missing', 'everyone'], [
            $entries[LeagueFixture::PARTICIPANT_B_QUICK_1]['lineUp'],
            $entries[LeagueFixture::PARTICIPANT_B_BLUE_1]['lineUp'],
            $entries[LeagueFixture::PARTICIPANT_B_KEEPERS_1]['lineUp'],
        ]);

        // Left out: kept, also with a corrected time; "everyone" takes the mark away
        $answer = self::callInternalApi($browser, 'PUT', self::path(), ['results' => [
            ['participantId' => LeagueFixture::PARTICIPANT_B_QUICK_1, 'finished' => true, 'seconds' => 3350],
            ['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => true, 'seconds' => 3650, 'lineUp' => 'everyone'],
        ]]);
        self::assertResponseIsSuccessful((string) json_encode($answer));
        $entries = self::entriesByParticipant(self::map($answer['round']));
        self::assertSame(['substitute', 3350], [$entries[LeagueFixture::PARTICIPANT_B_QUICK_1]['lineUp'], $entries[LeagueFixture::PARTICIPANT_B_QUICK_1]['seconds']]);
        self::assertSame('everyone', $entries[LeagueFixture::PARTICIPANT_B_BLUE_1]['lineUp']);

        // Shape: an unknown value, or with a result nobody played
        foreach (
            [
            ['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => true, 'seconds' => 3650, 'lineUp' => 'two_missing'],
            ['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'absent' => true, 'lineUp' => 'substitute'],
            ] as $item
        ) {
            $answer = self::callInternalApi($browser, 'PUT', self::path(), ['results' => [$item]]);
            self::assertResponseStatusCodeSame(400, (string) json_encode($answer));
            self::assertArrayHasKey('results[0].lineUp', self::map($answer['errors']));
        }
    }

    public function testShapeProblemsAre400AndNothingIsWritten(): void
    {
        $browser = self::createClient();
        $cases = [
            [['results' => null], 'results'],
            [['results' => []], 'results'],
            [['results' => [], 'extra' => 1], 'extra'],
            [['results' => [['finished' => true, 'seconds' => 10]]], 'results[0].participantId'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'entry' => 'team:' . LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => true, 'seconds' => 10]]], 'results[0].participantId'],
            [['results' => [['participantId' => 'nope', 'finished' => true, 'seconds' => 10]]], 'results[0].participantId'],
            [['results' => [['entry' => 'person:x', 'finished' => true, 'seconds' => 10]]], 'results[0].entry'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1]]], 'results[0].finished'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => true]]], 'results[0].seconds'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => true, 'seconds' => 0]]], 'results[0].seconds'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => true, 'seconds' => 90000]]], 'results[0].seconds'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => true, 'seconds' => '3000']]], 'results[0].seconds'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => false]]], 'results[0].missingPieces'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => false, 'missingPieces' => 3, 'piecesPlaced' => 497]]], 'results[0].missingPieces'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => false, 'seconds' => 5400, 'missingPieces' => 3]]], 'results[0].seconds'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'absent' => true, 'seconds' => 10]]], 'results[0].seconds'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'absent' => true, 'clear' => true]]], 'results[0].absent'],
            [['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => true, 'seconds' => 10, 'time' => 10]]], 'results[0].time'],
            [['results' => ['nope']], 'results[0]'],
        ];

        foreach ($cases as [$body, $field]) {
            $answer = self::callInternalApi($browser, 'PUT', self::path(), $body);
            self::assertResponseStatusCodeSame(400, (string) json_encode($body));
            self::assertArrayHasKey($field, self::map($answer['errors']), (string) json_encode($answer));
        }

        self::assertUnchanged($browser);

        self::callInternalApi($browser, 'PUT', '/internal-api/rounds/' . self::UNKNOWN_ROUND . '/results', ['results' => [['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'absent' => true]]]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testRefusalsAgainstTheRoundAre422AllOrNothing(): void
    {
        $browser = self::createClient();
        $valid = ['participantId' => LeagueFixture::PARTICIPANT_B_KEEPERS_1, 'finished' => true, 'seconds' => 3100];
        $refused = static function (array $result, string $code) use ($browser, &$valid): void {
            $answer = self::callInternalApi($browser, 'PUT', self::path(), ['results' => [$valid, $result]]);
            self::assertResponseStatusCodeSame(422, (string) json_encode($answer));
            self::assertSame('results_refused', $answer['error']);
            self::assertSame([[1, $code]], array_map(static fn (mixed $problem): array => [self::map($problem)['index'], self::map($problem)['code']], self::list($answer['problems'])));
        };

        // Refused by the write path itself (the dry run): more pieces placed than any round takes - nothing written
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => false, 'piecesPlaced' => 100001], 'invalid_pieces_placed');

        // Not in this round: a participant of the other venue, a participant of the event outside the round
        $refused(['participantId' => LeagueFixture::PARTICIPANT_A_CORNER_1, 'finished' => true, 'seconds' => 3000], 'not_in_round');
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_SUB_KIM, 'finished' => true, 'seconds' => 3000], 'not_in_round');
        $refused(['entry' => 'team:' . LeagueFixture::TEAM_A_SKY_5, 'finished' => true, 'seconds' => 3000], 'not_in_round');
        // Both members of one pair
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_KEEPERS_2, 'absent' => true], 'entry_listed_twice');
        // A one-puzzle-less round: no puzzle to choose, and none to count missing pieces from
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'puzzleId' => PuzzleFixture::PUZZLE_500_01, 'finished' => true, 'seconds' => 3000], 'unknown_puzzle');
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => false, 'missingPieces' => 3], 'pieces_unknown');

        // Two puzzles, all of them solved (`total`): a puzzle per entry is not recorded
        $roundId = LeagueFixture::round('b', 'competitive', 1);
        self::callInternalApi($browser, 'PUT', '/internal-api/rounds/' . $roundId . '/puzzles', ['puzzleIds' => [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02]]);
        self::assertResponseIsSuccessful();
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'puzzleId' => PuzzleFixture::PUZZLE_500_01, 'finished' => true, 'seconds' => 3000], 'puzzle_choice_not_used');

        // Pick one of two: the puzzle is required and must be the round's; missing pieces within the puzzle
        self::callInternalApi($browser, 'PATCH', '/internal-api/rounds/' . $roundId, ['puzzleFormat' => 'pick', 'puzzlesToSolve' => 1]);
        self::assertResponseIsSuccessful();
        $valid['puzzleId'] = PuzzleFixture::PUZZLE_500_01;
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'finished' => true, 'seconds' => 3000], 'puzzle_required');
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'puzzleId' => PuzzleFixture::PUZZLE_1000_01, 'finished' => true, 'seconds' => 3000], 'unknown_puzzle');
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'puzzleId' => PuzzleFixture::PUZZLE_500_01, 'finished' => false, 'missingPieces' => 500], 'invalid_missing_pieces');
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'puzzleId' => PuzzleFixture::PUZZLE_500_01, 'finished' => false, 'piecesPlaced' => 500], 'invalid_pieces_placed');
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'puzzleId' => PuzzleFixture::PUZZLE_500_01, 'finished' => true, 'seconds' => 3000, 'missingPieces' => 500], 'invalid_missing_pieces');

        // Pick two of two: beyond what the API records
        $valid = ['participantId' => LeagueFixture::PARTICIPANT_B_KEEPERS_1, 'absent' => true];
        self::callInternalApi($browser, 'PATCH', '/internal-api/rounds/' . $roundId, ['puzzleFormat' => 'pick', 'puzzlesToSolve' => 2]);
        self::assertResponseIsSuccessful();
        $refused(['participantId' => LeagueFixture::PARTICIPANT_B_BLUE_1, 'puzzleId' => PuzzleFixture::PUZZLE_500_01, 'finished' => true, 'seconds' => 3000], 'several_puzzles_to_solve');

        self::assertUnchanged($browser);
    }

    private static function assertUnchanged(KernelBrowser $browser): void
    {
        $entries = self::entriesByParticipant(self::callInternalApi($browser, 'GET', self::path()));
        self::assertSame(3650, $entries[LeagueFixture::PARTICIPANT_B_BLUE_1]['seconds']);
        self::assertSame(3400, $entries[LeagueFixture::PARTICIPANT_B_QUICK_1]['seconds']);
        self::assertSame(3750, $entries[LeagueFixture::PARTICIPANT_B_KEEPERS_1]['seconds']);
    }

    private static function path(string $action = 'results'): string
    {
        return '/internal-api/rounds/' . LeagueFixture::round('b', 'competitive', 1) . '/' . $action;
    }

    /**
     * @param array<mixed> $round
     * @return array<string, array<string, mixed>> participant id => their entry
     */
    private static function entriesByParticipant(array $round): array
    {
        $entries = [];

        foreach (self::list($round['entries'] ?? null) as $entry) {
            $entry = self::map($entry);

            foreach (self::list($entry['participantIds']) as $participantId) {
                $entries[self::str($participantId)] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @return list<string>
     */
    private static function sorted(mixed $value): array
    {
        $strings = array_map(self::str(...), self::list($value));
        sort($strings);

        return $strings;
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function str(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values($value);
    }
}
