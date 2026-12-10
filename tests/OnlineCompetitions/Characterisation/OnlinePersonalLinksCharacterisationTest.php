<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions\Characterisation;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * CHARACTERISATION - pins today (2026-12-09, before the join link streams of docs/features/online-competitions/
 * join-link.md) and must stay UNCHANGED through every later stream (contract §5).
 *
 * Who gets a personal link (OnlinePersonalLinks): giveMissing() - everybody going without one, once; giveOwnLink() - a
 * going participant whose row is their player's own (the link confirmed), of an online event with a round using online
 * timing, once.
 */
final class OnlinePersonalLinksCharacterisationTest extends KernelTestCase
{
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;

    private EntityManagerInterface $entityManager;
    private OnlinePersonalLinks $links;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->links = self::getContainer()->get(OnlinePersonalLinks::class);
    }

    public function testGiveMissingGivesEveryoneGoingWithoutALinkOneOnce(): void
    {
        $removed = $this->participant('Rita Removed');
        $removed->softDelete(TestClock::now());
        $waitlisted = $this->participant('Walter Waitlisted');
        $waitlisted->register(RegistrationStatus::Waitlisted, TestClock::now());
        $this->entityManager->flush();

        self::assertSame(1, $this->links->giveMissing(self::COMPETITION, TestClock::now()));
        $this->entityManager->flush();

        $nora = $this->find(OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN);
        self::assertNotNull($nora->onlineToken);
        self::assertSame(OnlineToken::LENGTH, strlen($nora->onlineToken));
        self::assertTrue(OnlineToken::looksValid($nora->onlineToken));
        self::assertNotNull($nora->onlineTokenCreatedAt);

        // The links given before stay as they were
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $this->find(OnlineRoundsFixture::PARTICIPANT_CONNECTED)->onlineToken);
        self::assertSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->find(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS)->onlineToken);
        // Removed and waitlisted people do not compete - no link
        self::assertNull($removed->onlineToken);
        self::assertNull($waitlisted->onlineToken);

        // Once: a second run gives nothing and changes nothing
        $noraToken = $nora->onlineToken;
        self::assertSame(0, $this->links->giveMissing(self::COMPETITION, TestClock::now()));
        self::assertSame($noraToken, $nora->onlineToken);
    }

    public function testGiveOwnLinkGivesThePlayersOwnRowItsLinkOnce(): void
    {
        $own = $this->participant('Petra Player');
        $own->connect($this->player(PlayerFixture::PLAYER_WITH_STRIPE), TestClock::now());
        $own->confirmOnlineLink(TestClock::now());

        self::assertTrue($this->links->giveOwnLink($own, TestClock::now()));
        self::assertNotNull($own->onlineToken);
        self::assertTrue(OnlineToken::looksValid($own->onlineToken));

        $token = $own->onlineToken;
        self::assertFalse($this->links->giveOwnLink($own, TestClock::now()), 'one link each');
        self::assertSame($token, $own->onlineToken);
    }

    public function testGiveOwnLinkGivesNothingToARowThatIsNotThePlayersOwnOrNotGoing(): void
    {
        // Linked by the organiser, never confirmed by the player
        $linked = $this->participant('Lena Linked');
        $linked->connect($this->player(PlayerFixture::PLAYER_WITH_STRIPE), TestClock::now());
        self::assertFalse($this->links->giveOwnLink($linked, TestClock::now()));
        self::assertNull($linked->onlineToken);

        // Nobody's row
        $nora = $this->find(OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN);
        self::assertFalse($this->links->giveOwnLink($nora, TestClock::now()));
        self::assertNull($nora->onlineToken);

        // The player's own, but waitlisted
        $waitlisted = $this->participant('Walter Waitlisted');
        $waitlisted->connect($this->player(PlayerFixture::PLAYER_WITH_FAVORITES), TestClock::now());
        $waitlisted->confirmOnlineLink(TestClock::now());
        $waitlisted->register(RegistrationStatus::Waitlisted, TestClock::now());
        self::assertFalse($this->links->giveOwnLink($waitlisted, TestClock::now()));
        self::assertNull($waitlisted->onlineToken);
    }

    public function testGiveOwnLinkGivesNothingWithoutOnlineTiming(): void
    {
        // An in-person event
        $inPerson = $this->participant('Ivo InPerson', OfficialResultsFixture::COMPETITION_RESULTS_CUP);
        $inPerson->connect($this->player(PlayerFixture::PLAYER_WITH_STRIPE), TestClock::now());
        $inPerson->confirmOnlineLink(TestClock::now());
        self::assertFalse($this->links->giveOwnLink($inPerson, TestClock::now()));
        self::assertNull($inPerson->onlineToken);

        // An online event whose rounds do not use online timing
        $onlineRound = $this->entityManager->find(OnlineRound::class, OnlineRoundsFixture::ONLINE_ROUND_SOLO);
        self::assertNotNull($onlineRound);
        $this->entityManager->remove($onlineRound);
        $this->entityManager->flush();

        $own = $this->participant('Petra Player');
        $own->connect($this->player(PlayerFixture::PLAYER_WITH_STRIPE), TestClock::now());
        $own->confirmOnlineLink(TestClock::now());
        self::assertFalse($this->links->giveOwnLink($own, TestClock::now()));
        self::assertNull($own->onlineToken);
    }

    private function participant(string $name, string $competitionId = self::COMPETITION): CompetitionParticipant
    {
        $competition = $this->entityManager->find(Competition::class, $competitionId);
        self::assertNotNull($competition);

        $participant = new CompetitionParticipant(Uuid::uuid7(), $name, 'cz', $competition);
        $this->entityManager->persist($participant);
        $this->entityManager->flush();

        return $participant;
    }

    private function find(string $participantId): CompetitionParticipant
    {
        $participant = $this->entityManager->find(CompetitionParticipant::class, $participantId);
        self::assertNotNull($participant);

        return $participant;
    }

    private function player(string $playerId): Player
    {
        $player = $this->entityManager->find(Player::class, $playerId);
        self::assertNotNull($player);

        return $player;
    }
}
