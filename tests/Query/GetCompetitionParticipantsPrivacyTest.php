<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Results\ConnectedCompetitionParticipant;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionParticipantFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetCompetitionParticipantsPrivacyTest extends KernelTestCase
{
    private GetCompetitionParticipants $getCompetitionParticipants;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->getCompetitionParticipants = self::getContainer()->get(GetCompetitionParticipants::class);
    }

    public function testPrivatePlayerHasIsPrivateFlag(): void
    {
        $participants = $this->getCompetitionParticipants->getConnectedParticipants(
            CompetitionFixture::COMPETITION_WJPC_2024,
        );

        $privateParticipant = null;
        $regularParticipant = null;

        foreach ($participants as $participant) {
            if ($participant->participantId === CompetitionParticipantFixture::PARTICIPANT_PRIVATE) {
                $privateParticipant = $participant;
            }
            if ($participant->participantId === CompetitionParticipantFixture::PARTICIPANT_CONNECTED) {
                $regularParticipant = $participant;
            }
        }

        self::assertNotNull($privateParticipant, 'Private participant should be in results');
        self::assertTrue($privateParticipant->isPrivate, 'Private player should have isPrivate=true');

        self::assertNotNull($regularParticipant, 'Regular participant should be in results');
        self::assertFalse($regularParticipant->isPrivate, 'Regular player should have isPrivate=false');
    }

    public function testAPrivatePlayerKeepsTheEventsNameOnlyExceptForHerself(): void
    {
        $privateRow = function (null|string $viewerPlayerId): ConnectedCompetitionParticipant {
            foreach ($this->getCompetitionParticipants->getConnectedParticipants(CompetitionFixture::COMPETITION_WJPC_2024, viewerPlayerId: $viewerPlayerId) as $participant) {
                if ($participant->participantId === CompetitionParticipantFixture::PARTICIPANT_PRIVATE) {
                    return $participant;
                }
            }

            self::fail('The private participant is not listed.');
        };

        // Anybody but her (no viewer here = nobody on her allow list): the event's name, no profile, the event's country
        $masked = $privateRow(null);
        self::assertSame('Secret Player', $masked->participantName);
        self::assertNull($masked->playerId);
        self::assertNull($masked->playerName);
        self::assertSame('de', $masked->playerCountry?->name);
        self::assertTrue($masked->isPrivate);

        // She herself sees her profile; her numbers stay masked like before
        $own = $privateRow(PlayerFixture::PLAYER_PRIVATE);
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $own->playerId);
        self::assertSame('Jane Smith', $own->playerName);
        self::assertSame('us', $own->playerCountry?->name);
        self::assertTrue($own->isPrivate);
    }

    /**
     * A masked row's place in the list says nothing about its times: private players sit among the people without
     * numbers, by the name on the list - two private players with very different averages show in name order, and the
     * public players' places do not move when a private player gets faster than all of them
     */
    public function testMaskedRowsAreOrderedByTheListNameNeverByTheirTimes(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $quietParticipant = '018d0006-0000-0000-0000-0000000a1e01';

        // Two public players with numbers, and a second private player on the list ("Aaron Quiet" < "Secret Player");
        // she starts without any 500-piece solo time of her own, like him
        $database->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        $this->seedSoloTime($database, PlayerFixture::PLAYER_REGULAR, 3000);
        $this->seedSoloTime($database, PlayerFixture::PLAYER_WITH_FAVORITES, 5000);
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $database->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source, player_id) VALUES (:id, 'Aaron Quiet', 'cz', :competition, 'imported', :player)",
            ['id' => $quietParticipant, 'competition' => CompetitionFixture::COMPETITION_WJPC_2024, 'player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        $before = $this->listedParticipantIds();
        $publicBefore = array_search(CompetitionParticipantFixture::PARTICIPANT_CONNECTED, $before, true);

        // She becomes the fastest of all, he the slowest
        $this->seedSoloTime($database, PlayerFixture::PLAYER_PRIVATE, 1000);
        $this->seedSoloTime($database, PlayerFixture::PLAYER_WITH_STRIPE, 9000);

        $after = $this->listedParticipantIds();
        self::assertSame($publicBefore, array_search(CompetitionParticipantFixture::PARTICIPANT_CONNECTED, $after, true), 'A public player moved because of a private player\'s times.');
        self::assertSame($before, $after, 'The list order changed with the private players\' times.');

        $quiet = array_search($quietParticipant, $after, true);
        $secret = array_search(CompetitionParticipantFixture::PARTICIPANT_PRIVATE, $after, true);
        self::assertIsInt($quiet);
        self::assertIsInt($secret);
        self::assertLessThan($secret, $quiet, 'The private players are not in list-name order.');
        self::assertGreaterThan($publicBefore, $quiet, 'A private player is placed among the people with numbers.');

        foreach ($this->getCompetitionParticipants->getConnectedParticipants(CompetitionFixture::COMPETITION_WJPC_2024) as $participant) {
            if ($participant->isPrivate) {
                self::assertNull($participant->averageTime, 'A private player\'s average leaves the query.');
                self::assertNull($participant->fastestTime);
                self::assertSame(0, $participant->solvedPuzzleCount);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function listedParticipantIds(): array
    {
        return array_values(array_map(
            static fn (ConnectedCompetitionParticipant $participant): string => $participant->participantId,
            $this->getCompetitionParticipants->getConnectedParticipants(CompetitionFixture::COMPETITION_WJPC_2024),
        ));
    }

    private function seedSoloTime(Connection $database, string $playerId, int $seconds): void
    {
        $database->executeStatement(
            'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, suspicious, team, puzzling_team_id, puzzling_type, puzzlers_count)'
            . " VALUES (:id, :player, :puzzle, :seconds, " . TestClock::SQL_NOW . " - INTERVAL '1 day', " . TestClock::SQL_NOW . " - INTERVAL '1 day', true, true, false, NULL, NULL, 'solo', 1)",
            ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'puzzle' => PuzzleFixture::PUZZLE_500_05, 'seconds' => $seconds],
        );
    }

    public function testSoftDeletedParticipantsExcludedFromPublicQueries(): void
    {
        $connected = $this->getCompetitionParticipants->getConnectedParticipants(
            CompetitionFixture::COMPETITION_WJPC_2024,
        );

        $notConnected = $this->getCompetitionParticipants->getNotConnectedParticipants(
            CompetitionFixture::COMPETITION_WJPC_2024,
        );

        $allIds = array_merge(
            array_map(fn ($p) => $p->participantId, $connected),
            array_map(fn ($p) => $p->id, $notConnected),
        );

        self::assertNotContains(
            CompetitionParticipantFixture::PARTICIPANT_DELETED,
            $allIds,
            'Soft-deleted participant should not appear in public queries',
        );
    }
}
