<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineStage;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Message\AnswerStageInvite;
use SpeedPuzzling\Web\Message\AskToStage;
use SpeedPuzzling\Web\Message\SetOnlineStage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Services\Stage\StagePresence;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\StageAct;
use SpeedPuzzling\Web\Value\StageGuestAnswer;
use SpeedPuzzling\Web\Value\StageScene;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The online venue's stage for the canaries (venue-parts.md §3): the Online Test Cup published (or not), its round in an
 * hour, a host on air with the camera on - read through a participant's personal link (`READ`: PLAYER_REGULAR's,
 * `READ_GUEST`: a link without a player).
 */
final class OnlineStageScene
{
    use LiveVideoTesting;

    public const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    public const string READ = '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/stage';
    public const string READ_GUEST = '/api/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS . '/stage';
    public const string GUEST = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
    public const string GUEST_VIDEO = 'p:stageguestnora';

    public static function seed(ContainerInterface $container, string $host, bool $publish = true): void
    {
        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $connection = $container->get(Connection::class);
        $connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 13:00:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $connection->executeStatement('UPDATE competition SET is_draft = :draft WHERE id = :id', ['draft' => $publish ? 'false' : 'true', 'id' => self::COMPETITION]);

        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->clear();
        $round = $entityManager->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        assert($round instanceof CompetitionRound);
        $scope = LiveVideoScope::hall($round)->value;

        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new SetOnlineStage(self::COMPETITION, $scope, $host, StageAct::Join, 0));
        $bus->dispatch(new SetOnlineStage(self::COMPETITION, $scope, $host, StageAct::GoLive, 1));

        $container->get(StagePresence::class)->beat(self::COMPETITION, '2026-10-14', $host, true, false, TestClock::timestamp() * 1000);
        $entityManager->clear();
        self::forget($container);
    }

    /**
     * After seed(): the scene Live while the round runs with live video and "Participants see each other" - Olivia
     * (READ, PLAYER_REGULAR's link) finished with an official result, Arthur (READ_GUEST's participant) still solving and
     * played by `$solver` - so READ's answer carries Arthur on its `wall` (venue-parts.md §3 "As built: Live")
     */
    public static function live(ContainerInterface $container, string $host, string $solver, int $version = 2): void
    {
        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $connection = $container->get(Connection::class);
        $connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true, participants_see_each_other = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 900 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $connection->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => $solver, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);

        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->clear();
        $round = $entityManager->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        assert($round instanceof CompetitionRound);

        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $container->get(MessageBusInterface::class)->dispatch(new SetOnlineStage(self::COMPETITION, LiveVideoScope::hall($round)->value, $host, StageAct::Scene, $version, StageScene::Live));
        $entityManager->clear();
        $container->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $container->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);
        self::forget($container);
    }

    /**
     * A person on the stage (§3 "People on the stage"): Nora - the fixture's participant without a link - as the player
     * `$playerId`, entered in the round, in the hall with the video number GUEST_VIDEO, asked by `$host` and joined. The
     * round's start moves half an hour back (clock not running: nobody solves, the lounge is open). Call after seed().
     */
    public static function standGuest(ContainerInterface $container, string $host, string $playerId): void
    {
        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $connection = $container->get(Connection::class);
        $connection->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $connection->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => $playerId, 'id' => self::GUEST]);
        self::turnRoundVideoOn($connection);

        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->clear();
        $round = $entityManager->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $nora = $entityManager->find(CompetitionParticipant::class, self::GUEST);
        assert($round instanceof CompetitionRound && $nora instanceof CompetitionParticipant);
        $entityManager->persist(new CompetitionParticipantRound(Uuid::uuid7(), $nora, $round));
        $entityManager->flush();
        self::giveVideoNumber($connection, $round, self::GUEST, self::GUEST_VIDEO);
        $scope = LiveVideoScope::hall($round)->value;
        $entityManager->clear();

        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $bus = $container->get(MessageBusInterface::class);
        $inviteId = Uuid::uuid7()->toString();
        $bus->dispatch(new AskToStage($inviteId, self::COMPETITION, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, self::GUEST, self::GUEST_VIDEO, $host));
        $bus->dispatch(new AnswerStageInvite(self::COMPETITION, $scope, $inviteId, self::GUEST, StageGuestAnswer::Join, self::GUEST_VIDEO, OnlineRoundsFixture::ROUND_ONLINE_SOLO, self::GUEST));
        $entityManager->clear();
        self::forget($container);
    }

    /**
     * The shared answer lives a second - a test changing rows by SQL asks again at once
     */
    public static function forget(ContainerInterface $container): void
    {
        $container->get(OnlineStageView::class)->forget('hall:' . self::COMPETITION . ':2026-10-14');
    }
}
