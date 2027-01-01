<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchTogether;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\LiveCard\LiveCardPushSwitch;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Query\GetRoundCardPhones;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleQaEntry;
use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\MessageHandler\PushOnNotificationCreated;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SentPushRepository;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushPlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * No push ever leaks a secret puzzle (docs/features/home-feed/phase-5-puzzle-qa.md "Read-side rules": "no bell row, no
 * push, never named"): the push worker reads the row through the bell's own rule (GetNotifications::oneForPlayer()), so
 * a question or answer about a puzzle that is secret by the time the worker runs pushes nothing - the title would be the
 * puzzle's name. The positive control pushes the same rows while the puzzle is open. The handler is built with in-memory
 * limiters (the test environment's are out of reach and outlive the test - CommentPushLimitsTest's way).
 */
final class PuzzleQaPushTest extends KernelTestCase
{
    use OverridesFeatureFlagEnv;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_02;
    private const string RECEIVER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const int OUT_OF_REACH = 100000;

    private InMemoryTransport $async;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        self::bootKernel();

        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $this->async = $transport;
        $this->async->reset();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RegisterPushDevice(
            playerId: self::RECEIVER,
            installationId: 'install-qa-push',
            platform: PushPlatform::Ios,
            token: 'b1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90',
            environment: PushEnvironment::Sandbox,
            appVersion: '1.1.0',
        ));
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAQuestionOrAnAnswerAboutASecretPuzzleIsNeverPushed(): void
    {
        $handler = $this->handler();

        // Open: the routed solver's "asked" push and the asker's "answered" push go, titled by the puzzle
        $asked = $this->seedQuestion(PlayerFixture::PLAYER_ADMIN, 'Routed while open?');
        $pushes = $this->pushesFor($handler, $this->notify($asked, NotificationType::PuzzleQuestionAsked));
        self::assertCount(1, $pushes, 'no push while open - no canary');
        self::assertSame(PushCategory::Questions, $pushes[0]->message->category);
        self::assertSame('home', $pushes[0]->message->tab());
        $puzzleName = $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => self::PUZZLE]);
        self::assertIsString($puzzleName);
        self::assertSame($puzzleName, $pushes[0]->message->title);

        $own = $this->seedQuestion(self::RECEIVER, 'My question while open?');
        $this->seedAnswer($own, PlayerFixture::PLAYER_ADMIN, 'An answer while open');
        self::assertCount(1, $this->pushesFor($handler, $this->notify($own, NotificationType::PuzzleQuestionAnswered)), 'no "answered" push while open - no canary');

        // Secret by the time the worker runs: nothing, for a new row or a reopened one
        $secretAsked = $this->seedQuestion(PlayerFixture::PLAYER_REGULAR, 'Routed just before the secret?');
        $askedRow = $this->notify($secretAsked, NotificationType::PuzzleQuestionAsked);
        $secretOwn = $this->seedQuestion(self::RECEIVER, 'Answered just before the secret?');
        $this->seedAnswer($secretOwn, PlayerFixture::PLAYER_ADMIN, 'An answer just before the secret');
        $answeredRow = $this->notify($secretOwn, NotificationType::PuzzleQuestionAnswered);

        $this->makeSecret();

        self::assertSame([], $this->pushesFor($handler, $askedRow), 'an "asked" push names a secret puzzle');
        self::assertSame([], $this->pushesFor($handler, $answeredRow), 'an "answered" push names a secret puzzle');
        $this->seedAnswer($own, PlayerFixture::PLAYER_REGULAR, 'Another answer after the secret');
        self::assertSame([], $this->pushesFor($handler, $this->notify($own, NotificationType::PuzzleQuestionAnswered)), 'a reopened row pushes a secret puzzle');
    }

    private function handler(): PushOnNotificationCreated
    {
        $container = self::getContainer();
        $clock = $container->get(ClockInterface::class);

        return new PushOnNotificationCreated(
            $container->get(GetPushTargets::class),
            $container->get(GetNotifications::class),
            $container->get(GetUserBlocks::class),
            $container->get(PlayerRepository::class),
            $container->get(CompetitionParticipantRepository::class),
            $container->get(PushComposer::class),
            new PushFanOut($container->get(MessageBusInterface::class), self::limiter('push_per_player'), $container->get(SentPushRepository::class), $container->get(PlayerRepository::class), $clock, new NullLogger()),
            $container->get(SentPushRepository::class),
            self::limiter('push_reactions_per_player'),
            self::limiter('push_comments_per_result'),
            self::limiter('push_comments_per_player'),
            self::limiter('push_qa_per_question'),
            self::limiter('push_qa_per_player'),
            $clock,
            self::getContainer()->get(MessageBusInterface::class),
            $container->get(NotificationRepository::class),
            $container->get(GetRoundCard::class),
            $container->get(GetRoundCardPhones::class),
            $container->get(LiveCardPushSwitch::class),
            self::getContainer()->get(StopwatchTogether::class),
        );
    }

    private static function limiter(string $id): RateLimiterFactory
    {
        return new RateLimiterFactory(['id' => $id, 'policy' => 'sliding_window', 'limit' => self::OUT_OF_REACH, 'interval' => '24 hours'], new InMemoryStorage());
    }

    /**
     * @return list<DeliverPush>
     */
    private function pushesFor(PushOnNotificationCreated $handler, Notification $notification): array
    {
        $this->async->reset();
        $handler(new NotificationCreated($notification->id, $notification->player->id, $notification->type));

        $pushes = [];
        foreach ($this->async->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof DeliverPush) {
                $pushes[] = $message;
            }
        }

        return $pushes;
    }

    private function notify(string $questionId, NotificationType $type): Notification
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $notification = new Notification(
            id: Uuid::uuid7(),
            player: $entityManager->find(Player::class, self::RECEIVER) ?? throw new \LogicException('No receiver'),
            type: $type,
            notifiedAt: self::getContainer()->get(ClockInterface::class)->now(),
            targetPuzzleQaEntry: $entityManager->find(PuzzleQaEntry::class, $questionId),
        );
        $entityManager->persist($notification);
        $entityManager->flush();

        return $notification;
    }

    private function seedQuestion(string $askerId, string $text): string
    {
        $id = $this->database()->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at, routed_at) VALUES (gen_uuid_v7(), 'question', :puzzle, :player, 'en', :text, "
            . TestClock::SQL_NOW . " - INTERVAL '1 hour', " . TestClock::SQL_NOW . ') RETURNING id::text',
            ['puzzle' => self::PUZZLE, 'player' => $askerId, 'text' => $text],
        );
        self::assertIsString($id);

        return $id;
    }

    private function seedAnswer(string $questionId, string $authorId, string $text): void
    {
        $this->database()->executeStatement(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at) VALUES (gen_uuid_v7(), 'answer', :puzzle, :player, :question, 'en', :text, " . TestClock::SQL_NOW . ')',
            ['puzzle' => self::PUZZLE, 'player' => $authorId, 'question' => $questionId, 'text' => $text],
        );
    }

    private function makeSecret(): void
    {
        // Secret: hide_until ahead and a round that hides it everywhere (PuzzleQaGateTest's shape)
        $this->database()->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '5 days' WHERE id = :id", ['id' => self::PUZZLE]);
        $this->database()->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, unboxed, hide_until_round_starts, reveal_mode, hides_everywhere) VALUES (:id, :round, :puzzle, false, true, 'manual', true)",
            ['id' => Uuid::uuid7()->toString(), 'round' => CompetitionRoundFixture::ROUND_CZECH_FINAL, 'puzzle' => self::PUZZLE],
        );
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
