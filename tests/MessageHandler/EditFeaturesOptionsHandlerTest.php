<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Message\EditFeaturesOptions;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class EditFeaturesOptionsHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private PlayerRepository $playerRepository;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->playerRepository = $container->get(PlayerRepository::class);
    }

    public function testOptOutOfStreak(): void
    {
        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: true,
                rankingOptedOut: false,
                timePredictionsOptedOut: false,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);

        self::assertTrue($player->streakOptedOut);
        self::assertFalse($player->rankingOptedOut);
        self::assertFalse($player->timePredictionsOptedOut);
    }

    public function testOptOutOfRanking(): void
    {
        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: false,
                rankingOptedOut: true,
                timePredictionsOptedOut: false,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);

        self::assertFalse($player->streakOptedOut);
        self::assertTrue($player->rankingOptedOut);
        self::assertFalse($player->timePredictionsOptedOut);
    }

    public function testOptOutOfTimePredictionsOnly(): void
    {
        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: false,
                rankingOptedOut: false,
                timePredictionsOptedOut: true,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);

        self::assertFalse($player->streakOptedOut);
        self::assertFalse($player->rankingOptedOut);
        self::assertTrue($player->timePredictionsOptedOut);
    }

    public function testOptOutOfAll(): void
    {
        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: true,
                rankingOptedOut: true,
                timePredictionsOptedOut: true,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);

        self::assertTrue($player->streakOptedOut);
        self::assertTrue($player->rankingOptedOut);
        self::assertTrue($player->timePredictionsOptedOut);
    }

    public function testOptBackIn(): void
    {
        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: true,
                rankingOptedOut: true,
                timePredictionsOptedOut: true,
            ),
        );

        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: false,
                rankingOptedOut: false,
                timePredictionsOptedOut: false,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);

        self::assertFalse($player->streakOptedOut);
        self::assertFalse($player->rankingOptedOut);
        self::assertFalse($player->timePredictionsOptedOut);
    }

    public function testOptOutOfAchievementsAndNullKeepsIt(): void
    {
        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: false,
                rankingOptedOut: false,
                timePredictionsOptedOut: false,
                achievementsOptedOut: true,
            ),
        );

        self::assertTrue($this->playerRepository->get(PlayerFixture::PLAYER_REGULAR)->achievementsOptedOut);

        // The switch not shown (before the launch) - the stored choice stays
        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: false,
                rankingOptedOut: false,
                timePredictionsOptedOut: false,
            ),
        );

        self::assertTrue($this->playerRepository->get(PlayerFixture::PLAYER_REGULAR)->achievementsOptedOut);
    }

    /**
     * "Hide comments" / "Hide applause" (docs/features/home-feed/phase-4-comments.md "Settings"): a form that does not show
     * a switch (its flag hidden for the player) sends null - the stored choice stays, and each switch moves alone
     */
    public function testTheCommentsAndApplauseOptOutsKeepTheirValueOnNull(): void
    {
        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: false,
                rankingOptedOut: false,
                timePredictionsOptedOut: false,
                commentsOptedOut: true,
                reactionsOptedOut: true,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($player->commentsOptedOut);
        self::assertTrue($player->reactionsOptedOut);

        // Neither switch shown: both stay
        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: true,
                rankingOptedOut: false,
                timePredictionsOptedOut: false,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($player->commentsOptedOut);
        self::assertTrue($player->reactionsOptedOut);
        self::assertTrue($player->streakOptedOut);

        // Only the comments switch shown and turned back on: applause stays hidden
        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: true,
                rankingOptedOut: false,
                timePredictionsOptedOut: false,
                commentsOptedOut: false,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->commentsOptedOut);
        self::assertTrue($player->reactionsOptedOut);

        // Only the applause switch shown and turned back on: comments keep their value
        $this->messageBus->dispatch(
            new EditFeaturesOptions(
                playerId: PlayerFixture::PLAYER_REGULAR,
                streakOptedOut: true,
                rankingOptedOut: false,
                timePredictionsOptedOut: false,
                reactionsOptedOut: false,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->commentsOptedOut);
        self::assertFalse($player->reactionsOptedOut);
    }
}
