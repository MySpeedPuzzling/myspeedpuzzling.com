<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineGiveaways;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineGiveawayWinner;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayRefused;
use SpeedPuzzling\Web\Message\ChooseGiveawayPrize;
use SpeedPuzzling\Web\Message\DrawOnlineGiveaway;
use SpeedPuzzling\Web\Message\RemoveOnlineGiveaway;
use SpeedPuzzling\Web\Message\ReplaceGiveawayWinner;
use SpeedPuzzling\Web\Message\SaveOnlineGiveaway;
use SpeedPuzzling\Web\Query\GetOnlineGiveawayPool;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayHostView;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayWins;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Giveaways of an online event (docs/features/online-competitions/venue-parts.md §6), through the bus as the pages send
 * them: who is in the pool (hosts and people kept out of the venue never, came / finished / unofficial too / the list,
 * each person once), a draw whose stored pool, pick and winner agree, a single prize given at once, the turn order,
 * the last piece given to one of two winners whose turn it is, a replaced winner kept in the history with the new one
 * taking their turn, a choice only for the link's own win, remove = history kept once somebody was drawn.
 *
 * The Online Test Cup (OnlineRoundsFixture): Olivia Online came (her phone took part), Arthur Anonymous and Nora Notoken
 * did not; PLAYER_ADMIN created the event (a host).
 */
final class OnlineGiveawayHandlersTest extends KernelTestCase
{
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string HOST = PlayerFixture::PLAYER_ADMIN;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;

    private MessageBusInterface $bus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testThePoolLeavesHostsAndBannedPeopleOutAndCountsEachPersonOnce(): void
    {
        // A host on the list, checked in: never drawn
        $host = OnlineGiveawaysScene::person($this->database, 'Ada Admin', self::HOST);
        $this->database->executeStatement('UPDATE competition_participant SET checked_in_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $host]);
        // Olivia's player on a second row: one person
        OnlineGiveawaysScene::person($this->database, 'Olivia Again', PlayerFixture::PLAYER_REGULAR);
        // Nora kept out of the venue by a host
        $this->database->executeStatement(
            'INSERT INTO live_video_ban (id, competition_id, participant_id, banned_at) VALUES (:id, :competition, :participant, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'competition' => self::COMPETITION, 'participant' => self::NORA],
        );
        // Arthur sent his time afterwards and a host accepted it (part H)
        $this->database->executeStatement(
            "INSERT INTO round_unofficial_result (id, competition_id, round_id, participant_id, names, seconds, source, status, on_the_list, created_at, updated_at)
             VALUES (:id, :competition, :round, :participant, '[\"Arthur Anonymous\"]', 3600, 'sent', 'accepted', true, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'competition' => self::COMPETITION, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => self::ARTHUR],
        );
        // Withdrawn: a row taken off the list, a row on the waitlist - never in any pool
        $withdrawn = OnlineGiveawaysScene::person($this->database, 'Dan Deleted');
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $withdrawn]);
        $waitlisted = OnlineGiveawaysScene::person($this->database, 'Wanda Waitlisted');
        $this->database->executeStatement("UPDATE competition_participant SET registration_status = 'waitlisted' WHERE id = :id", ['id' => $waitlisted]);
        // Tess puzzled on Olivia's phone - same team, only the captain's entry has the online entry: Tess came too, as herself
        $team = Uuid::uuid7()->toString();
        $tess = OnlineGiveawaysScene::person($this->database, 'Tess Teammate');
        $this->database->executeStatement('INSERT INTO competition_team (id, round_id) VALUES (:id, :round)', ['id' => $team, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE id = :id', ['team' => $team, 'id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->database->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, team_id) VALUES (:id, :participant, :round, :team)',
            ['id' => Uuid::uuid7()->toString(), 'participant' => $tess, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'team' => $team],
        );
        // Olivia finished officially
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 3000 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);

        $people = self::getContainer()->get(GetOnlineGiveawayPool::class)->ofCompetition(self::COMPETITION, TestClock::now());
        $byId = [];

        foreach ($people as $person) {
            $byId[$person->participantId] = $person;
        }

        self::assertArrayNotHasKey($host, $byId, 'A host is never in the pool');
        self::assertArrayNotHasKey(self::NORA, $byId, 'Somebody a host kept out of the venue is never in the pool');
        self::assertArrayHasKey(self::OLIVIA, $byId);
        self::assertArrayHasKey(self::ARTHUR, $byId);
        self::assertArrayNotHasKey($withdrawn, $byId, 'Taken off the list');
        self::assertArrayNotHasKey($waitlisted, $byId, 'On the waitlist');
        self::assertTrue($byId[$tess]->came, 'A team member came through the captain\'s phone');
        self::assertCount(3, $people, 'Olivia once, though her player has two rows');
        self::assertTrue($byId[self::OLIVIA]->came);
        self::assertTrue($byId[self::OLIVIA]->finished);
        self::assertFalse($byId[self::ARTHUR]->came);
        self::assertFalse($byId[self::ARTHUR]->finished);
        self::assertTrue($byId[self::ARTHUR]->unofficial);

        // The pools as the draw takes them
        foreach (['came' => [self::OLIVIA, $tess], 'finished' => [self::OLIVIA], 'unofficial' => [self::ARTHUR, self::OLIVIA], 'listed' => [self::ARTHUR, self::OLIVIA, $tess]] as $pool => $expected) {
            $giveawayId = $this->save(pool: $pool, prizes: [['label' => 'Mug', 'pieces' => 5]]);
            $winners = $this->draw($giveawayId, count($expected));
            $drawn = array_map(static fn (OnlineGiveawayWinner $winner): string => $winner->participant->id->toString(), $winners);
            sort($drawn);
            $sorted = $expected;
            sort($sorted);
            self::assertSame($sorted, $drawn, $pool);
            self::assertSame('nobody_left', $this->refusal(new DrawOnlineGiveaway($giveawayId, self::COMPETITION, self::HOST, 1)), "{$pool}: nobody drawn twice");
        }
    }

    public function testEveryDrawCanBeCheckedAgainstWhatItStored(): void
    {
        $giveawayId = $this->save(pool: 'listed', prizes: [['label' => 'Puzzle', 'pieces' => 1], ['label' => 'Mug', 'pieces' => 3]]);
        $winners = $this->draw($giveawayId, 3);

        self::assertCount(3, $winners);
        $seen = [];

        foreach ($winners as $index => $winner) {
            self::assertTrue($winner->isDrawnFromItsPool(), 'The stored pick of the stored pool is the winner');
            self::assertSame($index + 1, $winner->drawOrder);
            self::assertSame($index + 1, $winner->turn);
            self::assertSame(3 - $index, $winner->poolSize, 'Each draw from who was left');
            self::assertSame(self::sorted(array_diff([self::OLIVIA, self::ARTHUR, self::NORA], $seen)), $winner->pool, 'The whole pool is stored, sorted');
            self::assertNotContains($winner->participant->id->toString(), $seen);
            self::assertSame(self::HOST, $winner->drawnBy?->id->toString());
            self::assertNull($winner->prize, 'Several prizes: the winner chooses');
            $seen[] = $winner->participant->id->toString();
        }

        self::assertSame('nobody_left', $this->refusal(new DrawOnlineGiveaway($giveawayId, self::COMPETITION, self::HOST, 1)));
    }

    public function testASinglePrizeIsTheWinnersAtOnce(): void
    {
        $giveawayId = $this->save(pool: 'listed', prizes: [['label' => 'Mug', 'pieces' => 2]]);
        $winners = $this->draw($giveawayId, 2);

        foreach ($winners as $winner) {
            self::assertSame('Mug', $winner->prize?->label);
            self::assertSame('draw', $winner->choice?->value);
        }

        self::assertSame('too_few_pieces', $this->refusal(new DrawOnlineGiveaway($giveawayId, self::COMPETITION, self::HOST, 1)), 'No piece left, no draw');
    }

    public function testWinnersChooseInTurnAndTheLastPieceGoesToOneOfTwo(): void
    {
        $giveawayId = $this->save(pool: 'listed', prizes: [['label' => 'Puzzle', 'pieces' => 1], ['label' => 'Mug', 'pieces' => 2]]);
        [$first, $second] = $this->draw($giveawayId, 2);
        $puzzle = $this->prizeId($giveawayId, 'Puzzle');
        $firstId = $first->id->toString();
        $secondId = $second->id->toString();
        $firstPerson = $first->participant->id->toString();
        $secondPerson = $second->participant->id->toString();

        self::assertSame('not_your_turn', $this->refusal(new ChooseGiveawayPrize($secondId, self::COMPETITION, $puzzle, participantId: $secondPerson)));
        self::assertSame('not_yours', $this->refusal(new ChooseGiveawayPrize($firstId, self::COMPETITION, $puzzle, participantId: $secondPerson)), 'A link chooses for its own win only');
        self::assertSame('not_your_turn', $this->refusal(new ChooseGiveawayPrize($secondId, self::COMPETITION, $puzzle, hostPlayerId: self::HOST)), 'A host keeps the order too - skip first');

        $wins = self::getContainer()->get(OnlineGiveawayWins::class);
        self::assertTrue($wins->ofParticipant($firstPerson)[0]['mayChoose']);
        self::assertSame(1, $wins->ofParticipant($secondPerson)[0]['waitingFor']);

        // The host skips the first winner's turn: both may choose now, and both tap the last puzzle
        $this->bus->dispatch(new ChooseGiveawayPrize($firstId, self::COMPETITION, null, hostPlayerId: self::HOST));
        self::assertTrue($wins->ofParticipant($secondPerson)[0]['mayChoose']);
        self::assertTrue($wins->ofParticipant($firstPerson)[0]['mayChoose'], 'A skipped winner may still choose');

        $this->bus->dispatch(new ChooseGiveawayPrize($secondId, self::COMPETITION, $puzzle, participantId: $secondPerson));
        self::assertSame('gone', $this->refusal(new ChooseGiveawayPrize($firstId, self::COMPETITION, $puzzle, participantId: $firstPerson)), 'The lock gives the last piece to one');
        self::assertSame('already_chosen', $this->refusal(new ChooseGiveawayPrize($secondId, self::COMPETITION, $this->prizeId($giveawayId, 'Mug'), participantId: $secondPerson)));

        $this->bus->dispatch(new ChooseGiveawayPrize($firstId, self::COMPETITION, $this->prizeId($giveawayId, 'Mug'), participantId: $firstPerson));
        self::assertSame(
            [['Puzzle', 'winner'], ['Mug', 'winner']],
            array_map(static fn (array $row): array => [$row['label'], $row['choice']], $this->database->fetchAllAssociative(
                'SELECT p.label, w.choice FROM online_giveaway_winner w INNER JOIN online_giveaway_prize p ON p.id = w.prize_id WHERE w.giveaway_id = :id ORDER BY w.chosen_at, w.turn DESC',
                ['id' => $giveawayId],
            )),
        );
        self::assertSame('Mug', $wins->ofParticipant($firstPerson)[0]['chosen']);
        self::assertSame([], $wins->ofParticipant($firstPerson)[0]['prizes'], 'Once chosen, nothing more to choose from');
    }

    public function testAReplacedWinnerStaysInTheHistoryAndTheNewOneTakesTheirTurn(): void
    {
        $giveawayId = $this->save(pool: 'listed', prizes: [['label' => 'Puzzle', 'pieces' => 1], ['label' => 'Mug', 'pieces' => 1]]);
        [$first] = $this->draw($giveawayId, 1);
        $replacedPerson = $first->participant->id->toString();

        $envelope = $this->bus->dispatch(new ReplaceGiveawayWinner($first->id->toString(), self::COMPETITION, self::HOST));
        $newId = $envelope->last(HandledStamp::class)?->getResult();
        self::assertIsString($newId);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $old = $entityManager->find(OnlineGiveawayWinner::class, $first->id);
        $new = $entityManager->find(OnlineGiveawayWinner::class, $newId);
        self::assertNotNull($old);
        self::assertNotNull($new);

        self::assertTrue($old->isReplaced(), 'Kept in the history, marked replaced');
        self::assertSame(self::HOST, $old->replacedBy?->id->toString());
        self::assertSame(1, $new->turn, 'The new winner chooses at the replaced one\'s turn');
        self::assertSame(2, $new->drawOrder);
        self::assertSame($old->id->toString(), $new->replaces?->id->toString());
        self::assertNotContains($replacedPerson, $new->pool, 'The replaced person is not drawn again');
        self::assertTrue($new->isDrawnFromItsPool());

        self::assertSame('replaced', $this->refusal(new ChooseGiveawayPrize($old->id->toString(), self::COMPETITION, $this->prizeId($giveawayId, 'Puzzle'), participantId: $replacedPerson)));
        self::assertSame([], self::getContainer()->get(OnlineGiveawayWins::class)->ofParticipant($replacedPerson), 'No card for a replaced win');
        self::assertSame('replaced', $this->refusal(new ReplaceGiveawayWinner($old->id->toString(), self::COMPETITION, self::HOST)));

        // A prize a winner held stays in the history - never deleted from the giveaway
        $this->bus->dispatch(new ChooseGiveawayPrize($newId, self::COMPETITION, $this->prizeId($giveawayId, 'Puzzle'), participantId: $new->participant->id->toString()));
        self::assertSame('prize_in_use', $this->refusal(new SaveOnlineGiveaway($giveawayId, self::COMPETITION, self::HOST, 'Spring', 'listed', false, [], [['id' => $this->prizeId($giveawayId, 'Mug'), 'label' => 'Mug', 'pieces' => 1]])));
    }

    public function testReplacingAWinnerOfTheOnlyPrizeHandsTheirPieceOn(): void
    {
        $giveawayId = $this->save(pool: 'listed', prizes: [['label' => 'Mug', 'pieces' => 2]]);
        [$first] = $this->draw($giveawayId, 1);
        self::assertSame('Mug', $first->prize?->label);

        $newId = $this->bus->dispatch(new ReplaceGiveawayWinner($first->id->toString(), self::COMPETITION, self::HOST))->last(HandledStamp::class)?->getResult();
        self::assertIsString($newId);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $new = $entityManager->find(OnlineGiveawayWinner::class, $newId);
        self::assertNotNull($new);
        self::assertSame('Mug', $new->prize?->label, 'The new winner gets the replaced one\'s prize');

        // The replaced row holds no piece: one more mug to draw, then none
        $this->draw($giveawayId, 1);
        self::assertSame('too_few_pieces', $this->refusal(new DrawOnlineGiveaway($giveawayId, self::COMPETITION, self::HOST, 1)));
        self::assertEquals(2, $this->database->fetchOne('SELECT COUNT(*) FROM online_giveaway_winner WHERE giveaway_id = :id AND replaced_at IS NULL AND prize_id IS NOT NULL', ['id' => $giveawayId]));
    }

    public function testAPersonOnTwoRowsCountsWhatEitherRowDidOnce(): void
    {
        // Stan has two rows (the second added later, so a higher id); only the second one finished
        $first = OnlineGiveawaysScene::person($this->database, 'Stan Twice', PlayerFixture::PLAYER_WITH_STRIPE);
        $second = OnlineGiveawaysScene::person($this->database, 'Stan Again', PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertLessThan(0, strcmp($first, $second));
        $this->database->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds) VALUES (:id, :participant, :round, 2800)',
            ['id' => Uuid::uuid7()->toString(), 'participant' => $second, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );

        $people = self::getContainer()->get(GetOnlineGiveawayPool::class)->ofCompetition(self::COMPETITION, TestClock::now());
        $stan = array_values(array_filter($people, static fn ($person): bool => $person->playerId === PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertCount(1, $stan, 'One person');
        self::assertSame($first, $stan[0]->participantId, 'The lowest row stands for them');
        self::assertTrue($stan[0]->finished, 'What their other row did counts');

        $giveawayId = $this->save(pool: 'finished', prizes: [['label' => 'Mug', 'pieces' => 1]]);
        [$winner] = $this->draw($giveawayId, 1);
        self::assertSame($first, $winner->participant->id->toString(), 'Nobody else finished: Stan is the one drawn');

        // A host keeps Stan out of the venue by his second row: the person is out, whichever row stands for him
        $this->database->executeStatement(
            'INSERT INTO live_video_ban (id, competition_id, participant_id, banned_at) VALUES (:id, :competition, :participant, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'competition' => self::COMPETITION, 'participant' => $second],
        );
        $people = self::getContainer()->get(GetOnlineGiveawayPool::class)->ofCompetition(self::COMPETITION, TestClock::now());
        self::assertSame([], array_values(array_filter($people, static fn ($person): bool => $person->playerId === PlayerFixture::PLAYER_WITH_STRIPE)));
    }

    public function testAWinnerTakenOutSinceTheDrawChoosesNothingAndHostsDrawAnotherOne(): void
    {
        $wins = self::getContainer()->get(OnlineGiveawayWins::class);
        $hostView = self::getContainer()->get(OnlineGiveawayHostView::class);
        $competition = self::getContainer()->get(CompetitionRepository::class)->get(self::COMPETITION);
        $outs = [
            'kept out of the venue' => [
                'INSERT INTO live_video_ban (id, competition_id, player_id, banned_at) VALUES (:id, :competition, :player, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'competition' => self::COMPETITION, 'player' => PlayerFixture::PLAYER_REGULAR],
                'DELETE FROM live_video_ban',
                [],
            ],
            'taken off the list' => [
                'UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
                ['id' => self::OLIVIA],
                'UPDATE competition_participant SET deleted_at = NULL WHERE id = :id',
                ['id' => self::OLIVIA],
            ],
            'on the waitlist' => [
                "UPDATE competition_participant SET registration_status = 'waitlisted' WHERE id = :id",
                ['id' => self::OLIVIA],
                'UPDATE competition_participant SET registration_status = NULL WHERE id = :id',
                ['id' => self::OLIVIA],
            ],
        ];

        foreach ($outs as $case => [$takeOut, $takeOutParameters, $takeBack, $takeBackParameters]) {
            $giveawayId = $this->save(pool: 'came', prizes: [['label' => 'Puzzle', 'pieces' => 1], ['label' => 'Mug', 'pieces' => 1]]);
            [$olivia] = $this->draw($giveawayId, 1);
            self::assertSame(self::OLIVIA, $olivia->participant->id->toString(), 'Only Olivia came');
            $this->database->executeStatement($takeOut, $takeOutParameters);

            self::assertSame('out', $this->refusal(new ChooseGiveawayPrize($olivia->id->toString(), self::COMPETITION, $this->prizeId($giveawayId, 'Puzzle'), participantId: self::OLIVIA)), $case);
            self::assertSame('out', $this->refusal(new ChooseGiveawayPrize($olivia->id->toString(), self::COMPETITION, $this->prizeId($giveawayId, 'Puzzle'), hostPlayerId: self::HOST)), "{$case}: nor a host for them");
            self::assertSame([], array_filter($wins->ofParticipant(self::OLIVIA), static fn (array $win): bool => $win['giveawayId'] === $giveawayId), "{$case}: no card to choose on");
            $rows = array_values(array_filter($hostView->of($competition)['giveaways'], static fn (array $item): bool => $item['giveaway']->id->toString() === $giveawayId));
            self::assertTrue($rows[0]['winners'][0]['out'], "{$case}: the hosts see it");

            // Hosts draw another one instead - nobody else came, so the pool says so; the turn stays the replaced one's
            self::assertSame('nobody_left', $this->refusal(new ReplaceGiveawayWinner($olivia->id->toString(), self::COMPETITION, self::HOST)), $case);

            $this->database->executeStatement($takeBack, $takeBackParameters);
            self::assertSame([], $this->database->fetchAllAssociative('SELECT 1 FROM online_giveaway_winner WHERE prize_id IS NOT NULL AND giveaway_id = :id', ['id' => $giveawayId]), "{$case}: nothing was chosen");
            $this->bus->dispatch(new RemoveOnlineGiveaway($giveawayId, self::COMPETITION, self::HOST));
        }
    }

    public function testRemovingKeepsTheHistoryOnceSomebodyWasDrawn(): void
    {
        $empty = $this->save(pool: 'listed', prizes: [['label' => 'Mug', 'pieces' => 1]]);
        $this->bus->dispatch(new RemoveOnlineGiveaway($empty, self::COMPETITION, self::HOST));
        self::assertEquals(0, $this->database->fetchOne('SELECT COUNT(*) FROM online_giveaway WHERE id = :id', ['id' => $empty]), 'Nobody drawn: deleted');

        $drawn = $this->save(pool: 'listed', prizes: [['label' => 'Mug', 'pieces' => 1]]);
        [$winner] = $this->draw($drawn, 1);
        $this->bus->dispatch(new RemoveOnlineGiveaway($drawn, self::COMPETITION, self::HOST));
        self::assertNotNull($this->database->fetchOne('SELECT removed_at FROM online_giveaway WHERE id = :id', ['id' => $drawn]), 'Drawn: kept as history');
        self::assertEquals(1, $this->database->fetchOne('SELECT COUNT(*) FROM online_giveaway_winner WHERE giveaway_id = :id', ['id' => $drawn]));
        self::assertSame('removed', $this->refusal(new DrawOnlineGiveaway($drawn, self::COMPETITION, self::HOST, 1)));
        self::assertSame([], self::getContainer()->get(OnlineGiveawayWins::class)->ofParticipant($winner->participant->id->toString()));
    }

    /**
     * @param list<array{label: string, pieces: int}> $prizes
     */
    private function save(string $pool, array $prizes): string
    {
        $id = Uuid::uuid7()->toString();
        $this->bus->dispatch(new SaveOnlineGiveaway(
            giveawayId: $id,
            competitionId: self::COMPETITION,
            hostPlayerId: self::HOST,
            title: 'Spring',
            pool: $pool,
            repeatWinners: true,
            excludedParticipantIds: [],
            prizes: array_map(static fn (array $prize): array => ['id' => null, ...$prize], $prizes),
        ));

        return $id;
    }

    /**
     * @return list<OnlineGiveawayWinner>
     */
    private function draw(string $giveawayId, int $count): array
    {
        $envelope = $this->bus->dispatch(new DrawOnlineGiveaway($giveawayId, self::COMPETITION, self::HOST, $count));
        $ids = $envelope->last(HandledStamp::class)?->getResult();
        self::assertIsArray($ids);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return array_values(array_map(static function (mixed $id) use ($entityManager): OnlineGiveawayWinner {
            self::assertIsString($id);
            $winner = $entityManager->find(OnlineGiveawayWinner::class, $id);
            self::assertNotNull($winner);

            return $winner;
        }, $ids));
    }

    private function prizeId(string $giveawayId, string $label): string
    {
        $id = $this->database->fetchOne('SELECT id FROM online_giveaway_prize WHERE giveaway_id = :giveaway AND label = :label', ['giveaway' => $giveawayId, 'label' => $label]);
        self::assertIsString($id);

        return $id;
    }

    private function refusal(object $message): string
    {
        try {
            $this->bus->dispatch($message);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();
            self::assertInstanceOf(OnlineGiveawayRefused::class, $previous);

            return $previous->reason;
        }

        self::fail('Expected a refusal');
    }

    /**
     * @param array<string> $ids
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        $ids = array_values($ids);
        sort($ids, SORT_STRING);

        return $ids;
    }
}
