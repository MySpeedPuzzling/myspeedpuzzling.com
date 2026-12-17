<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Message\ConfirmParticipantLinks;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Services\CompetitionToolkit\TimeProposalOwnership;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan\PuzzlePlanSeason;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What a confirmed link is worth elsewhere (docs/features/competitions-management/participant-linking.md "Confirming a
 * picked name"). The pages: ConfirmLeaguePlayersTest.
 */
final class ConfirmParticipantLinksHandlerTest extends KernelTestCase
{
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;

    private Connection $database;
    private PuzzlePlanSeason $season;
    private string $participantId;

    protected function setUp(): void
    {
        $this->database = self::getContainer()->get(Connection::class);
        $this->season = PuzzlePlanSeason::create(self::getContainer()->get(EntityManagerInterface::class), self::ORGANISER, new DateTimeImmutable('2026-10-14 11:00:00'), 1, [
            'Monday' => ['teams' => ['Amber Owls']],
            'Tuesday' => ['teams' => ['Birch Street']],
        ], [PuzzleFixture::PUZZLE_500_01]);
        // Picked after the round's clock had started
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_started_at = '2026-10-14 11:00:00', stopwatch_first_started_at = '2026-10-14 11:00:00' WHERE id = :round", ['round' => $this->season->rounds['Monday'][1]]);
        $this->database->executeStatement("UPDATE competition_participant SET player_id = :player, connected_via = 'claim', connected_at = '2026-10-14 11:30:00' WHERE name = 'Amber Owls One'", ['player' => self::PLAYER]);
        $id = $this->database->fetchOne("SELECT id FROM competition_participant WHERE name = 'Amber Owls One'");
        self::assertIsString($id);
        $this->participantId = $id;
    }

    public function testTheConfirmedPlayerMaySuggestTimesAndStillLeave(): void
    {
        self::assertSame(TimeProposalOwnership::LINKED_AFTER_START, $this->proposer());
        self::assertSame([$this->participantId], $this->confirm($this->season->events['Monday'], self::PLAYER));
        self::assertSame($this->participantId, $this->proposer());

        // Once more: theirs already, nothing new to keep
        self::assertSame([$this->participantId], $this->confirm($this->season->events['Monday'], self::PLAYER));
        self::assertSame(['confirmed'], $this->actions());

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new LeaveCompetition($this->season->events['Monday'], self::PLAYER));
        self::assertNull($this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => $this->participantId]));
        self::assertSame(['confirmed', 'unlinked'], $this->actions());
    }

    public function testAnotherPlayerAnotherEventAndARemovedRowChangeNothing(): void
    {
        self::assertSame([], $this->confirm($this->season->events['Monday'], PlayerFixture::PLAYER_WITH_FAVORITES));
        self::assertSame([], $this->confirm($this->season->events['Tuesday'], self::PLAYER));
        $this->database->executeStatement("UPDATE competition_participant SET deleted_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => $this->participantId]);
        self::assertSame([], $this->confirm($this->season->events['Monday'], self::PLAYER));
        self::assertSame('claim', $this->database->fetchOne('SELECT connected_via FROM competition_participant WHERE id = :id', ['id' => $this->participantId]));
        self::assertSame([], $this->actions());
    }

    private function confirm(string $competitionId, string $playerId): mixed
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(MessageBusInterface::class)->dispatch(new ConfirmParticipantLinks($competitionId, self::ORGANISER, [['participantId' => $this->participantId, 'playerId' => $playerId]]))->last(HandledStamp::class)?->getResult();
    }

    private function proposer(): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $round = $entityManager->find(CompetitionRound::class, $this->season->rounds['Monday'][1]) ?? self::fail('No round.');
        $entry = $entityManager->find(CompetitionTeam::class, $this->season->entries['Amber Owls'][1]) ?? self::fail('No entry.');
        $proposer = self::getContainer()->get(TimeProposalOwnership::class)->proposerOf($round, $entry, self::PLAYER);

        return is_string($proposer) ? $proposer : $proposer->id->toString();
    }

    /**
     * @return list<mixed>
     */
    private function actions(): array
    {
        return $this->database->fetchFirstColumn('SELECT action FROM participant_link_log WHERE participant_id = :id ORDER BY at, id', ['id' => $this->participantId]);
    }
}
