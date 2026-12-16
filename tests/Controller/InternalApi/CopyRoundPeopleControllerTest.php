<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetLeagueParticipantEntrants;
use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture as League;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture as Cup;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Copying a round's people to the event's other rounds (`POST /internal-api/rounds/{roundId}/copy-people` →
 * CopyRoundPeople) on the Brookfield league's venue B: nights of one event, published results, captains only in some of
 * them. Week 1 has both people of Blue Border, Quick Corners and Piece Keepers.
 */
final class CopyRoundPeopleControllerTest extends WebTestCase
{
    use InternalApiRequests;

    public function testPartnersAreAddedToTheOtherNightsOnce(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $database = self::getContainer()->get(Connection::class);
        $week1 = League::round('b', 'competitive', 1);
        $week2 = League::round('b', 'competitive', 2);
        $week4 = League::round('b', 'competitive', 4);

        // The import knew the captains only
        self::takeOut($database, $week2, League::PARTICIPANT_B_BLUE_2, League::PARTICIPANT_B_QUICK_2);
        self::takeOut($database, $week4, League::PARTICIPANT_B_QUICK_2);
        // One of them has an account - the published result they join must not tell them by itself
        $database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_REGULAR, 'id' => League::PARTICIPANT_B_BLUE_2]);

        $before = self::everythingElse($database, $week2, $week4);
        $blueTeam2 = self::teamOf($database, $week2, League::PARTICIPANT_B_BLUE_1);

        // What would happen - nothing is written
        $dry = self::callInternalApi($browser, 'POST', self::path($week1), ['roundIds' => [$week4, $week2], 'dryRun' => true]);
        self::assertResponseIsSuccessful((string) json_encode($dry));
        self::assertSame(
            [true, League::VENUE_B, $week1, 3, 1],
            [$dry['dryRun'], $dry['competitionId'], $dry['roundId'], $dry['addedCount'], $dry['skippedCount']],
        );
        self::assertNull(self::teamOf($database, $week2, League::PARTICIPANT_B_BLUE_2));

        // The event's round order, whatever order was asked for
        self::assertSame([
            [
                'roundId' => $week2,
                'name' => 'Week 2 · Competitive',
                'added' => [
                    ['participantId' => League::PARTICIPANT_B_QUICK_2, 'name' => 'Ben Swift', 'teamId' => self::teamOf($database, $week2, League::PARTICIPANT_B_QUICK_1), 'team' => 'Ada Swift', 'wasInRound' => false, 'teamHasResult' => true],
                    ['participantId' => League::PARTICIPANT_B_BLUE_2, 'name' => 'Finn Marsh', 'teamId' => $blueTeam2, 'team' => 'Zoe Marsh', 'wasInRound' => false, 'teamHasResult' => true],
                ],
                'skipped' => [],
            ],
            [
                'roundId' => $week4,
                'name' => 'Week 4 · Competitive',
                'added' => [
                    ['participantId' => League::PARTICIPANT_B_QUICK_2, 'name' => 'Ben Swift', 'teamId' => self::teamOf($database, $week4, League::PARTICIPANT_B_QUICK_1), 'team' => 'Ada Swift', 'wasInRound' => false, 'teamHasResult' => true],
                ],
                // Blue Border's captain played that night with somebody else
                'skipped' => [
                    [
                        'reason' => 'full',
                        'message' => 'no free place',
                        'team' => 'Finn Marsh, Zoe Marsh',
                        'sourceTeamId' => self::teamOf($database, $week1, League::PARTICIPANT_B_BLUE_1),
                        'teamId' => self::teamOf($database, $week4, League::PARTICIPANT_B_BLUE_1),
                        'people' => [['participantId' => League::PARTICIPANT_B_BLUE_2, 'name' => 'Finn Marsh']],
                        'other' => null,
                    ],
                ],
            ],
        ], $dry['rounds']);

        // The same, done: the answer is the dry run's
        $done = self::callInternalApi($browser, 'POST', self::path($week1), ['roundIds' => [$week2, $week4], 'dryRun' => false]);
        self::assertResponseIsSuccessful((string) json_encode($done));
        self::assertSame([...$dry, 'dryRun' => false], $done);
        self::assertSame($blueTeam2, self::teamOf($database, $week2, League::PARTICIPANT_B_BLUE_2));
        self::assertSame(self::teamOf($database, $week4, League::PARTICIPANT_B_QUICK_1), self::teamOf($database, $week4, League::PARTICIPANT_B_QUICK_2));

        // Nothing is queued either (no push, no e-mail)
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        self::assertSame([], $async->getSent());

        // Results, pairs, everybody else's places and the notifications are as they were - the nights are published
        self::assertSame($before, self::everythingElse($database, $week2, $week4));

        // The league reads the same team from the pair, now with both people
        $identity = self::getContainer()->get(GetLeagueParticipantEntrants::class)->read(League::LEAGUE_PAIRS)['identity'];
        $entry = $identity->resolve('team:' . $blueTeam2, [League::PARTICIPANT_B_BLUE_1, League::PARTICIPANT_B_BLUE_2], [League::LEAGUE_DIVISION_COMPETITIVE]);
        self::assertSame([LeagueEntryResolution::TEAM, League::ENTRANT_BLUE_BORDER, []], [$entry->outcome, $entry->entrantId, $entry->unlinkedParticipantIds]);

        // Once more: nobody is left to add
        $again = self::callInternalApi($browser, 'POST', self::path($week1), ['roundIds' => [$week2, $week4], 'dryRun' => false]);
        self::assertResponseIsSuccessful();
        self::assertSame([0, 1], [$again['addedCount'], $again['skippedCount']]);
    }

    public function testNobodyTakesAPairOutOfItsLeague(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $database = self::getContainer()->get(Connection::class);
        $week1 = League::round('b', 'competitive', 1);
        $week2 = League::round('b', 'competitive', 2);

        // Week 1: Zoe of Blue Border and Dan of Piece Keepers helped out together; week 2: Zoe alone, Piece Keepers not there
        self::takeOut($database, $week1, League::PARTICIPANT_B_BLUE_2, League::PARTICIPANT_B_KEEPERS_1, League::PARTICIPANT_B_KEEPERS_2);
        self::takeOut($database, $week2, League::PARTICIPANT_B_BLUE_2, League::PARTICIPANT_B_KEEPERS_1, League::PARTICIPANT_B_KEEPERS_2);
        self::putIn($database, $week1, League::PARTICIPANT_B_KEEPERS_2, self::teamOf($database, $week1, League::PARTICIPANT_B_BLUE_1));

        $answer = self::callInternalApi($browser, 'POST', self::path($week1), ['roundIds' => [$week2], 'dryRun' => false]);
        self::assertResponseIsSuccessful((string) json_encode($answer));
        self::assertSame(0, $answer['addedCount']);
        self::assertIsArray($answer['rounds']);
        self::assertIsArray($answer['rounds'][0]);
        self::assertIsArray($answer['rounds'][0]['skipped']);
        self::assertIsArray($answer['rounds'][0]['skipped'][0]);
        self::assertSame(
            ['other_league_team', 'plays for another team in ' . League::LEAGUE_PAIRS_NAME],
            [$answer['rounds'][0]['skipped'][0]['reason'], $answer['rounds'][0]['skipped'][0]['message']],
        );
        self::assertNull(self::teamOf($database, $week2, League::PARTICIPANT_B_KEEPERS_2));

        // A partner the league does not know is no problem: the pair stays Blue Border's
        $database->executeStatement('DELETE FROM league_entrant_link WHERE participant_id = :id', ['id' => League::PARTICIPANT_B_KEEPERS_2]);
        $answer = self::callInternalApi($browser, 'POST', self::path($week1), ['roundIds' => [$week2], 'dryRun' => false]);
        self::assertSame(1, $answer['addedCount']);
        self::assertSame(self::teamOf($database, $week2, League::PARTICIPANT_B_BLUE_1), self::teamOf($database, $week2, League::PARTICIPANT_B_KEEPERS_2));
    }

    public function testRequestsItCannotDoAreRefusedAsAWhole(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $week1 = League::round('b', 'competitive', 1);
        $week2 = League::round('b', 'competitive', 2);

        self::callInternalApi($browser, 'POST', self::path($week1), ['roundIds' => [$week2], 'dryRun' => true], token: null);
        self::assertResponseStatusCodeSame(401);

        // `dryRun` is never assumed
        $answer = self::callInternalApi($browser, 'POST', self::path($week1), ['roundIds' => []]);
        self::assertResponseStatusCodeSame(400);
        self::assertIsArray($answer['errors']);
        self::assertSame(['roundIds', 'dryRun'], array_keys($answer['errors']));

        // Another event's round among them: nothing is done in the others either
        $answer = self::callInternalApi($browser, 'POST', self::path($week1), ['roundIds' => [$week2, League::round('a', 'competitive', 2)], 'dryRun' => false]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('unknown_round', $answer['code']);

        self::callInternalApi($browser, 'POST', self::path('018d0060-0000-0000-0000-000000009999'), ['roundIds' => [$week2], 'dryRun' => true]);
        self::assertResponseStatusCodeSame(404);

        foreach (
            [
                [$week1, $week1],
                // Solo from, solo to
                [Cup::ROUND_GROUP_A, Cup::ROUND_PAIRS],
                [Cup::ROUND_PAIRS, Cup::ROUND_FINAL],
            ] as [$from, $to]
        ) {
            $answer = self::callInternalApi($browser, 'POST', self::path($from), ['roundIds' => [$to], 'dryRun' => false]);
            self::assertResponseStatusCodeSame(422);
            self::assertSame('wrong_round', $answer['code']);
        }
    }

    private static function path(string $roundId): string
    {
        return '/internal-api/rounds/' . $roundId . '/copy-people';
    }

    private static function takeOut(Connection $database, string $roundId, string ...$participantIds): void
    {
        foreach ($participantIds as $participantId) {
            $database->executeStatement('DELETE FROM competition_participant_round WHERE round_id = :round AND participant_id = :participant', ['round' => $roundId, 'participant' => $participantId]);
        }
    }

    private static function putIn(Connection $database, string $roundId, string $participantId, null|string $teamId): void
    {
        $database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id, team_id) VALUES (gen_uuid_v7(), :participant, :round, :team)', ['participant' => $participantId, 'round' => $roundId, 'team' => $teamId]);
    }

    private static function teamOf(Connection $database, string $roundId, string $participantId): null|string
    {
        $teamId = $database->fetchOne('SELECT team_id FROM competition_participant_round WHERE round_id = :round AND participant_id = :participant', ['round' => $roundId, 'participant' => $participantId]);

        return is_string($teamId) ? $teamId : null;
    }

    /**
     * What copying people must leave alone: the pairs of the two nights with their results, whoever else is in them, the
     * notifications and the league's own links.
     *
     * @return array<string, mixed>
     */
    private static function everythingElse(Connection $database, string ...$roundIds): array
    {
        [$first, $second] = $roundIds;
        $rounds = ['first' => $first, 'second' => $second, 'blue' => League::PARTICIPANT_B_BLUE_2, 'quick' => League::PARTICIPANT_B_QUICK_2];

        return [
            'teams' => $database->fetchAllAssociative('SELECT * FROM competition_team WHERE round_id IN (:first, :second) ORDER BY id', ['first' => $first, 'second' => $second]),
            'entries' => $database->fetchAllAssociative('SELECT * FROM competition_participant_round WHERE round_id IN (:first, :second) AND participant_id NOT IN (:blue, :quick) ORDER BY id', $rounds),
            'notifications' => $database->fetchOne('SELECT COUNT(*) FROM notification'),
            'feed events' => $database->fetchOne('SELECT COUNT(*) FROM feed_event'),
            'solving times' => $database->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time'),
            'entrant links' => $database->fetchAllAssociative('SELECT * FROM league_entrant_link ORDER BY id'),
            'entry links' => $database->fetchAllAssociative('SELECT * FROM league_entry_link ORDER BY id'),
        ];
    }
}
