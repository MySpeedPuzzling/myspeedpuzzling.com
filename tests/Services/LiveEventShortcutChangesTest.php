<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Services\LiveEventShortcutChanges;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Your event is live": every flush that touches a participant row names the players whose cached events went stale -
 * the one now linked and the one linked before (a relink, an unlink), a removed row's, many rows at once - and nothing
 * once taken or reset. One kernel, real flushes through the Doctrine listener.
 */
final class LiveEventShortcutChangesTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private LiveEventShortcutChanges $changes;

    protected function setUp(): void
    {
        $container = self::getContainer();
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;
        /** @var LiveEventShortcutChanges $changes */
        $changes = $container->get(LiveEventShortcutChanges::class);
        $this->changes = $changes;
        $this->changes->reset();
    }

    public function testEveryPlayerARowWasOrIsLinkedTo(): void
    {
        $row = $this->participant(PlayerFixture::PLAYER_REGULAR);
        $this->entityManager->flush();
        self::assertSame([PlayerFixture::PLAYER_REGULAR], $this->changes->take(), 'a new row');

        // Relinked from A to B: both lose their cached answer
        $row->disconnect();
        $row->connect($this->player(PlayerFixture::PLAYER_WITH_FAVORITES), TestClock::now());
        $this->entityManager->flush();
        self::assertEqualsCanonicalizing([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES], $this->changes->take(), 'A → B');

        // Unlinked: the player it was linked to
        $row->disconnect();
        $this->entityManager->flush();
        self::assertSame([PlayerFixture::PLAYER_WITH_FAVORITES], $this->changes->take(), 'B → nobody');

        // Removed: its player
        $row->connect($this->player(PlayerFixture::PLAYER_ADMIN), TestClock::now());
        $this->entityManager->flush();
        $this->changes->take();
        $this->entityManager->remove($row);
        $this->entityManager->flush();
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->changes->take(), 'deleted');
        self::assertSame([], $this->changes->take(), 'taken once');
    }

    public function testManyRowsInOneFlushAndAReset(): void
    {
        $this->participant(PlayerFixture::PLAYER_REGULAR);
        $this->participant(PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->participant(PlayerFixture::PLAYER_ADMIN);
        // Two rows of one player: named once
        $this->participant(PlayerFixture::PLAYER_ADMIN);
        $this->entityManager->flush();
        self::assertEqualsCanonicalizing([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_ADMIN], $this->changes->take());

        // Collected across flushes until taken; reset (between requests, worker mode) drops them
        $this->participant(PlayerFixture::PLAYER_REGULAR);
        $this->entityManager->flush();
        $this->changes->changed(strtoupper(PlayerFixture::PLAYER_ADMIN));
        $this->changes->reset();
        self::assertSame([], $this->changes->take());

        // Another entity in the flush names nobody
        $this->player(PlayerFixture::PLAYER_REGULAR)->changeTimezone('Europe/Prague');
        $this->entityManager->flush();
        self::assertSame([], $this->changes->take());
    }

    private function participant(string $playerId): CompetitionParticipant
    {
        $competition = $this->entityManager->find(Competition::class, CompetitionFixture::COMPETITION_WJPC_2024);
        self::assertInstanceOf(Competition::class, $competition);
        $participant = new CompetitionParticipant(Uuid::uuid7(), 'Live pill tester', null, $competition);
        $participant->connect($this->player($playerId), TestClock::now());
        $this->entityManager->persist($participant);

        return $participant;
    }

    private function player(string $playerId): Player
    {
        $player = $this->entityManager->find(Player::class, $playerId);
        self::assertInstanceOf(Player::class, $player);

        return $player;
    }
}
