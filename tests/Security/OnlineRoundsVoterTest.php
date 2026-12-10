<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Security;

use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Who may set up online timing (ONLINE_ROUNDS_MANAGE): every organiser of the event (COMPETITION_EDIT) - the flag
 * ONLINE_ROUNDS_FOR_ORGANISERS was retired 2026-12-09 (docs/features/online-competitions/join-link.md D1).
 */
final class OnlineRoundsVoterTest extends KernelTestCase
{
    public function testAdminsManageOnlineRounds(): void
    {
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_ADMIN, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP));
        // Admins have COMPETITION_EDIT on every event
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_ADMIN, OfficialResultsFixture::COMPETITION_RESULTS_CUP));
    }

    public function testAnOrganiserManagesOnlineRoundsOfTheirEvent(): void
    {
        self::assertTrue($this->isGranted(PlayerFixture::PLAYER_WITH_STRIPE, OfficialResultsFixture::COMPETITION_RESULTS_CUP));
    }

    public function testAPlayerWithoutCompetitionEditIsRefused(): void
    {
        self::assertFalse($this->isGranted(PlayerFixture::PLAYER_REGULAR, OfficialResultsFixture::COMPETITION_RESULTS_CUP));
        self::assertFalse($this->isGranted(PlayerFixture::PLAYER_WITH_STRIPE, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP));
    }

    public function testNobodySignedInManagesNothing(): void
    {
        self::bootKernel();

        self::assertFalse(self::getContainer()->get(AuthorizationCheckerInterface::class)->isGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP));
    }

    public function testTheSubjectIsACompetitionId(): void
    {
        self::bootKernel();
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);

        self::assertFalse(self::getContainer()->get(AuthorizationCheckerInterface::class)->isGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE));
    }

    private function isGranted(string $playerId, string $competitionId): bool
    {
        if (self::$booted === false) {
            self::bootKernel();
        }

        TestingViewer::signIn(self::getContainer(), $playerId);

        return self::getContainer()->get(AuthorizationCheckerInterface::class)->isGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
    }
}
