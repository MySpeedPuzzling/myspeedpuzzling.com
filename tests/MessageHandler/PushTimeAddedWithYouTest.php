<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Message\EditPushSettings;
use SpeedPuzzling\Web\Message\PushFollowedPlayerTime;
use SpeedPuzzling\Web\Message\PushTimeAddedWithYou;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\MessageHandler\PushFollowedPlayerTimeHandler;
use SpeedPuzzling\Web\MessageHandler\PushTimeAddedWithYouHandler;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\HiddenResults\HiddenResultScenario;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushMessage;
use SpeedPuzzling\Web\Value\PushPlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * "John added your shared result for …" on the phone (docs/features/mobile-apps/push-notifications.md "A result added with
 * you"). Everything here is asked when the push is sent; the bell row is NotifyWhenPuzzleSolvedTest's.
 */
final class PushTimeAddedWithYouTest extends KernelTestCase
{
    use HiddenResultScenario;

    private const string SAVER_USER_ID = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string PARTNER = PlayerFixture::PLAYER_ADMIN;

    private RateLimiterFactory $limiter;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db()->executeStatement("UPDATE player SET favorite_players = '[]'");
        $this->db()->executeStatement('DELETE FROM user_block');
        // Production's limit; the one of the test environment is out of reach
        $this->limiter = new RateLimiterFactory(['id' => 'push_added_with_you', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '10 minutes'], new InMemoryStorage());
        $this->registerPhone(self::PARTNER, 'install-0001');
    }

    public function testThePartnerIsToldInTheBellsWordsAndATapOpensTheResult(): void
    {
        $id = $this->add(['#admin']);
        $pushes = $this->sendAll();

        self::assertCount(1, $pushes);
        self::assertSame(PushCategory::AddedWithYou, $pushes[0]->category);
        self::assertSame('A new result with you', $pushes[0]->title);
        self::assertStringStartsWith(PlayerFixture::PLAYER_REGULAR_NAME . ' added your shared result for ', $pushes[0]->body);
        self::assertStringContainsString($id, $pushes[0]->path);
        self::assertStringNotContainsString('/notifications', $pushes[0]->path);
        self::assertSame('community', $pushes[0]->tab());

        $sent = $this->db()->fetchAssociative('SELECT category, notification_type, notification_id FROM sent_push WHERE player_id = :id ORDER BY sent_at DESC, id DESC LIMIT 1', ['id' => self::PARTNER]);
        self::assertSame(
            ['category' => 'added_with_you', 'notification_type' => 'TimeAddedWithYou', 'notification_id' => $this->bellRowOf($id)],
            $sent,
        );
    }

    public function testWhoFollowsThemTooGetsOnePushNotTwo(): void
    {
        $this->bus()->dispatch(new EditPushSettings(self::PARTNER, ['followed' => true]));
        $this->db()->executeStatement('UPDATE player SET favorite_players = json_build_array(CAST(:followed AS text)) WHERE id = :id', ['followed' => PlayerFixture::PLAYER_REGULAR, 'id' => self::PARTNER]);
        $this->add(['#admin']);

        self::assertCount(1, $this->sendAll());
    }

    public function testSwitchedOffThereIsNoPush(): void
    {
        $this->bus()->dispatch(new EditPushSettings(self::PARTNER, ['added_with_you' => false]));
        $this->add(['#admin']);

        self::assertSame([], $this->sendAll());
    }

    public function testWhoeverHadPuzzlingTogetherOffHearsNothingUntilTheySayYes(): void
    {
        $this->db()->insert('push_settings', ['player_id' => self::PARTNER, 'categories' => '{"together": false}']);
        $this->add(['#admin']);
        self::assertSame([], $this->sendAll());

        $this->bus()->dispatch(new EditPushSettings(self::PARTNER, ['added_with_you' => true]));
        $this->add(['#admin'], PuzzleFixture::PUZZLE_1500_02);
        self::assertCount(1, $this->sendAll());
    }

    public function testAPrivatePlayerAndASecretPuzzleAreNotNamed(): void
    {
        $this->db()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $this->add(['#admin']);
        $this->db()->executeStatement("UPDATE puzzle SET hide_until = CAST(:until AS timestamp) WHERE id = :id", ['until' => $this->clock()->now()->modify('+2 days')->format('Y-m-d H:i:s'), 'id' => PuzzleFixture::PUZZLE_1500_01]);
        $this->forget();
        $pushes = $this->sendAll();

        self::assertCount(1, $pushes);
        self::assertSame('A puzzler added a result with you. The puzzle is still a secret.', $pushes[0]->body);
        self::assertStringStartsWith('/en/notifications?', $pushes[0]->path);
    }

    /**
     * What happened between the save and the push
     */
    public function testNothingIsSentAboutWhatIsNoLongerTrue(): void
    {
        $changes = [
            'deleted' => 'DELETE FROM puzzle_solving_time WHERE id = :id',
            'not in it any more' => "UPDATE puzzle_solving_time SET team = NULL, puzzlers_count = 1, puzzling_type = 'solo', puzzling_team_id = NULL WHERE id = :id",
            'read in the bell' => 'UPDATE notification SET read_at = notified_at WHERE target_solving_time_id = :id',
            'the partner blocks them' => $this->blocking(self::PARTNER, PlayerFixture::PLAYER_REGULAR),
            'they block the partner' => $this->blocking(PlayerFixture::PLAYER_REGULAR, self::PARTNER),
        ];

        foreach ($changes as $what => $sql) {
            $this->db()->executeStatement('DELETE FROM user_block');
            $id = $this->add(['#admin']);
            $this->db()->executeStatement($sql, str_contains($sql, ':id') ? ['id' => $id] : []);
            $this->forget();
            self::assertSame([], $this->sendAll(), $what);
            $this->db()->executeStatement('DELETE FROM puzzle_solving_time WHERE id = :id', ['id' => $id]);
        }

        $this->db()->executeStatement('DELETE FROM user_block');
        $this->add(['#admin']);
        self::assertCount(1, $this->sendAll(), 'What was not sent took nobody\'s ten minutes.');
    }

    public function testAResultOfLongAgoIsToldInTheBellOnly(): void
    {
        $now = $this->clock()->now();
        $days = [
            [$now->modify('-7 days'), null, true],
            [$now->modify('-9 days'), null, false],
            [null, null, true],
            // The first day stands for all of it
            [$now->modify('first day of this month'), 'month', true],
            [$now->modify('first day of january this year'), 'year', true],
            [$now->modify('first day of january last year'), 'year', false],
        ];

        foreach ($days as [$day, $precision, $isTold]) {
            $id = $this->add(['#admin'], finishedAt: $day?->setTime(0, 0));

            if ($precision !== null) {
                $this->db()->executeStatement('UPDATE puzzle_solving_time SET finished_at_precision = :precision WHERE id = :id', ['precision' => $precision, 'id' => $id]);
                $this->forget();
            }

            self::assertNotNull($this->bellRowOf($id));
            self::assertCount($isTold ? 1 : 0, $this->sendAll(), ($day?->format('Y-m-d') ?? 'no day') . ' ' . $precision);
            $this->db()->executeStatement('DELETE FROM puzzle_solving_time WHERE id = :id', ['id' => $id]);
            $this->limiter = new RateLimiterFactory(['id' => 'push_added_with_you', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '10 minutes'], new InMemoryStorage());
        }
    }

    public function testSeveralInARowFromOnePlayerAreOnePushAndAnotherPlayersIsItsOwn(): void
    {
        $this->registerPhone(PlayerFixture::PLAYER_WITH_STRIPE, 'install-0002');
        $this->add(['#admin', '#player4']);
        $this->add(['#admin'], PuzzleFixture::PUZZLE_1500_02);
        $this->add(['#admin'], PuzzleFixture::PUZZLE_1000_01);
        self::assertSame(3, $this->bellRows(self::PARTNER));
        self::assertCount(2, $this->sendAll(), 'one for each of the two');

        $this->add(['#admin'], PuzzleFixture::PUZZLE_1500_02, 'auth0|private002');
        self::assertCount(1, $this->sendAll());
    }

    /**
     * Hidden for weeks, solved long ago: news of the day it is shown. All of them shown at once are one push
     */
    public function testHiddenResultsAreToldWhenTheyAreShownAndTogetherOnce(): void
    {
        $day = $this->clock()->now()->modify('-1 day')->setTime(0, 0);
        $until = $this->inDays(30);
        $ids = array_map(
            fn (string $puzzleId): string => $this->saveHidden($until, puzzleId: $puzzleId, payloadOverrides: ['groupPlayers' => ['#admin'], 'finishedAt' => $day]),
            [PuzzleFixture::PUZZLE_1500_01, PuzzleFixture::PUZZLE_1500_02, PuzzleFixture::PUZZLE_1000_01],
        );
        self::assertSame([], $this->sendAll());

        $this->moveClockTo($until->releaseAt->modify('+5 seconds'));

        foreach ($ids as $id) {
            $this->bus()->dispatch(new ReleaseHiddenResult($id));
            self::assertNotNull($this->bellRowOf($id));
        }

        self::assertCount(1, $this->sendAll());
    }

    /**
     * The worker's round: every push asked for since the last call, by both handlers
     *
     * @phpstan-impure
     * @return list<PushMessage>
     */
    private function sendAll(): array
    {
        $container = self::getContainer();
        $members = new PushTimeAddedWithYouHandler(
            $container->get(GetPushTargets::class),
            $container->get(GetNotifications::class),
            $container->get(GetUserBlocks::class),
            $container->get(PuzzleSolvingTimeRepository::class),
            $container->get(PlayerRepository::class),
            $container->get(PushComposer::class),
            $container->get(PushFanOut::class),
            $this->limiter,
            $container->get(ClockInterface::class),
        );
        $queue = $this->asyncTransport();
        $asked = $queue->getSent();
        $queue->reset();

        foreach ($asked as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof PushTimeAddedWithYou) {
                $members($message);
            } elseif ($message instanceof PushFollowedPlayerTime) {
                $container->get(PushFollowedPlayerTimeHandler::class)($message);
            }
        }

        $container->get(EntityManagerInterface::class)->flush();
        $pushes = [];

        foreach ($queue->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof DeliverPush) {
                $pushes[] = $envelope->getMessage()->message;
            }
        }

        $queue->reset();

        return $pushes;
    }

    /**
     * @param list<string> $with
     */
    private function add(array $with, string $puzzleId = PuzzleFixture::PUZZLE_1500_01, string $userId = self::SAVER_USER_ID, null|DateTimeImmutable $finishedAt = null): string
    {
        $id = Uuid::uuid7();
        $this->bus()->dispatch(new AddPuzzleSolvingTime(
            timeId: $id,
            userId: $userId,
            puzzleId: $puzzleId,
            competitionId: null,
            time: '01:30:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $with,
            finishedAt: $finishedAt,
            firstAttempt: false,
            unboxed: false,
        ));

        return $id->toString();
    }

    private function registerPhone(string $playerId, string $installation): void
    {
        $this->bus()->dispatch(new RegisterPushDevice($playerId, $installation, PushPlatform::Ios, str_repeat(substr(md5($installation), 0, 8), 8), PushEnvironment::Sandbox, '1.1.0'));
    }

    private function bellRowOf(string $timeId): null|string
    {
        $id = $this->db()->fetchOne("SELECT id FROM notification WHERE target_solving_time_id = :time AND type = 'TimeAddedWithYou' AND player_id = :player", ['time' => $timeId, 'player' => self::PARTNER]);

        return is_string($id) ? $id : null;
    }

    private function bellRows(string $playerId): int
    {
        return $this->rowCount("SELECT COUNT(*) FROM notification WHERE type = 'TimeAddedWithYou' AND player_id = :player AND read_at IS NULL AND target_solving_time_id IN (SELECT id FROM puzzle_solving_time WHERE player_id = :saver)", ['player' => $playerId, 'saver' => PlayerFixture::PLAYER_REGULAR]);
    }

    private function blocking(string $blocker, string $blocked): string
    {
        return "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), '{$blocker}', '{$blocked}', '2026-10-01 10:00:00', 'self')";
    }

    private function forget(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }
}
