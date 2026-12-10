<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\NotifyFasterThanYou;
use SpeedPuzzling\Web\MessageHandler\NotifyFasterThanYouHandler;
use SpeedPuzzling\Web\Query\GetBeatYourTime;
use SpeedPuzzling\Web\Query\GetOvertakenPlayers;
use SpeedPuzzling\Web\Results\HomeFeed\BeatYourTime;
use SpeedPuzzling\Web\Results\ResultSocial\OvertakenPlayer;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Someone was faster than you" as a notification (docs/features/home-feed/phase-3-reactions-share.md
 * "FasterThanYou"): the overtake rule seen from the finish, checked again on the live row an hour later, and the
 * receiver's own rules - blocks either way, the beat switch, feed mutes, the flag per receiver and the caps.
 */
final class NotifyFasterThanYouHandlerTest extends KernelTestCase
{
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;

    private const string FINISHER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const int FINISH_SECONDS = 2500;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', true);
        // Only followers of the finisher are told (2026-12-10): every overtaken fixture player follows them here
        self::bootKernel();
        $this->database()->executeStatement(
            "UPDATE player SET favorite_players = CAST(COALESCE(CAST(favorite_players AS jsonb), '[]'::jsonb) || to_jsonb(CAST(:finisher AS text)) AS json)
            WHERE id IN (:regular, :stripe, :admin)",
            ['finisher' => self::FINISHER, 'regular' => PlayerFixture::PLAYER_REGULAR, 'stripe' => PlayerFixture::PLAYER_WITH_STRIPE, 'admin' => PlayerFixture::PLAYER_ADMIN],
        );
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheOvertakenPlayersAreNotifiedOnceAndTheFasterOneIsNot(): void
    {
        [$puzzle] = $this->puzzles(1);
        $this->best(PlayerFixture::PLAYER_REGULAR, $puzzle, 3000);
        $this->best(PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 2700);
        $this->best(PlayerFixture::PLAYER_ADMIN, $puzzle, 2000);
        $finish = $this->finish($puzzle);

        $receivers = array_map(static fn (OvertakenPlayer $p): string => $p->playerId, self::getContainer()->get(GetOvertakenPlayers::class)->receiversOf($finish));
        sort($receivers);
        self::assertSame([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE], $receivers);

        $this->notify($finish, $puzzle);
        self::assertSame(1, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(1, $this->fasterRows(PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(0, $this->fasterRows(PlayerFixture::PLAYER_ADMIN));
        // The row names the finish, never stores a second actor
        self::assertSame(self::FINISHER, $this->database()->fetchOne(
            "SELECT actor_player_id FROM notification WHERE player_id = :p AND type = 'FasterThanYou'",
            ['p' => PlayerFixture::PLAYER_REGULAR],
        ));

        // A redelivery: nothing new
        $this->notify($finish, $puzzle);
        self::assertSame(1, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));
    }

    public function testASecondFinisherOnTheSamePuzzleWithinADayNotifiesNobodyTwice(): void
    {
        [$puzzle] = $this->puzzles(1);
        $this->best(PlayerFixture::PLAYER_REGULAR, $puzzle, 3000);
        $this->notify($this->finish($puzzle), $puzzle);
        self::assertSame(1, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));

        // Another player, faster still: PLAYER_REGULAR is overtaken again by the rule alone...
        $second = self::insertFeedTime(self::getContainer(), PlayerFixture::PLAYER_ADMIN, $puzzle, 2400, 20);
        self::backfillHomeFeed(self::getContainer());
        $receivers = array_map(static fn (OvertakenPlayer $p): string => $p->playerId, self::getContainer()->get(GetOvertakenPlayers::class)->receiversOf($second));
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $receivers, 'The second finish does not overtake the receiver - no test.');

        // ...but at most one per puzzle per 24 hours
        $this->handle(new NotifyFasterThanYou($second, 2400, $puzzle));
        self::assertSame(1, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));
    }

    public function testOnlyPlayersWhoFollowTheFinisherAreTold(): void
    {
        [$puzzle] = $this->puzzles(1);
        $this->best(PlayerFixture::PLAYER_REGULAR, $puzzle, 2600);
        $this->best(PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 3200);
        // PLAYER_REGULAR stops following the finisher
        $this->database()->executeStatement(
            "UPDATE player SET favorite_players = '[]' WHERE id = :id",
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        $finish = $this->finish($puzzle);

        // The rule (Home's card) still sees both...
        $rule = array_map(static fn (OvertakenPlayer $p): string => $p->playerId, self::getContainer()->get(GetOvertakenPlayers::class)->receiversOf($finish));
        sort($rule);
        self::assertSame([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE], $rule);

        // ...the bell only the follower
        $told = self::getContainer()->get(GetOvertakenPlayers::class)->byFinish($finish, 10, true);
        self::assertCount(1, $told);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $told[0]->playerId);
        self::assertTrue($told[0]->followsFinisher);
    }

    /**
     * GetOvertakenPlayers is phase 2's overtake rule seen from the finish: a player is a receiver exactly when Home's
     * "Someone was faster than you" card shows them this finish (before settings, blocks and caps)
     */
    public function testTheRuleIsTheFeedCardsRule(): void
    {
        $puzzles = $this->puzzles(2);
        $players = [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE];

        foreach ($puzzles as $p => $puzzle) {
            foreach ($players as $i => $player) {
                $this->best($player, $puzzle, 2300 + 200 * (($i + $p) % 5));
            }
        }

        // The finisher's earlier, slower time on the second puzzle: prev_best_seconds decides who was already behind
        self::insertFeedTime(self::getContainer(), self::FINISHER, $puzzles[1], 2450, 60 * 20);
        $finishes = [$this->finish($puzzles[0]), $this->finish($puzzles[1], 25)];
        $container = self::getContainer();
        $compared = 0;

        foreach ($finishes as $finish) {
            $eventId = $this->database()->fetchOne("SELECT id FROM feed_event WHERE kind = 'finish' AND solving_time_id = :id", ['id' => $finish]);
            $receivers = array_map(static fn (OvertakenPlayer $p): string => $p->playerId, $container->get(GetOvertakenPlayers::class)->receiversOf($finish));

            foreach ($players as $viewer) {
                TestingViewer::signIn($container, $viewer);
                $cards = array_map(static fn (BeatYourTime $beat): string => $beat->feedEventId, $container->get(GetBeatYourTime::class)->forViewer($viewer, []));
                self::assertSame(in_array($eventId, $cards, true), in_array($viewer, $receivers, true), 'Viewer ' . $viewer);
                $compared += in_array($viewer, $receivers, true) ? 1 : 0;
            }
        }

        TestingViewer::signOut($container);
        self::assertGreaterThanOrEqual(2, $compared, 'The fixture overtakes too few players to compare anything.');
    }

    public function testWhileDarkOnlyAnAdminReceivesIt(): void
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', false);
        [$puzzle] = $this->puzzles(1);
        $this->best(PlayerFixture::PLAYER_REGULAR, $puzzle, 3000);
        $this->best(PlayerFixture::PLAYER_ADMIN, $puzzle, 3100);
        $finish = $this->finish($puzzle);

        $this->notify($finish, $puzzle);

        self::assertSame(0, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(1, $this->fasterRows(PlayerFixture::PLAYER_ADMIN));
    }

    public function testEverythingIsCheckedAgainOnTheLiveRowAnHourLater(): void
    {
        [$puzzle] = $this->puzzles(1);
        $this->best(PlayerFixture::PLAYER_REGULAR, $puzzle, 3000);
        $finish = $this->finish($puzzle);

        // Edited in the meantime: the message's time is not the row's any more
        $this->handle(new NotifyFasterThanYou($finish, self::FINISH_SECONDS - 100, $puzzle));
        self::assertSame(0, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));

        // Marked as needing verification
        $this->database()->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => $finish]);
        $this->notify($finish, $puzzle);
        self::assertSame(0, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));
        $this->database()->executeStatement('UPDATE puzzle_solving_time SET suspicious = false WHERE id = :id', ['id' => $finish]);

        // The finisher went private: a push would name them
        $this->database()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::FINISHER]);
        $this->notify($finish, $puzzle);
        self::assertSame(0, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));
        $this->database()->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::FINISHER]);

        // Deleted
        $deleted = Uuid::uuid7()->toString();
        $this->handle(new NotifyFasterThanYou($deleted, self::FINISH_SECONDS, $puzzle));
        self::assertSame(0, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));

        // Still all true: sent
        $this->notify($finish, $puzzle);
        self::assertSame(1, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));
    }

    public function testBlocksTheSwitchAndFeedMutesLeaveAReceiverOut(): void
    {
        [$puzzle] = $this->puzzles(1);
        $this->best(PlayerFixture::PLAYER_REGULAR, $puzzle, 3000);
        $this->best(PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 3100);
        $this->best(PlayerFixture::PLAYER_ADMIN, $puzzle, 3200);
        $finish = $this->finish($puzzle);

        // The finisher blocked the receiver (the other way round counts the same)
        $this->database()->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::FINISHER, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );
        // The beat switch off - one switch for the feed card and the notification
        $this->feedSettings(PlayerFixture::PLAYER_WITH_STRIPE, '{"beat_your_time": false}', '[]');
        // The finisher muted in the receiver's feed
        $this->feedSettings(PlayerFixture::PLAYER_ADMIN, '{}', json_encode([strtolower(self::FINISHER)], JSON_THROW_ON_ERROR));

        $this->notify($finish, $puzzle);

        self::assertSame(0, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(0, $this->fasterRows(PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(0, $this->fasterRows(PlayerFixture::PLAYER_ADMIN));
    }

    public function testAtMostThreeADayPerReceiver(): void
    {
        $puzzles = $this->puzzles(4);
        $finishes = [];

        foreach ($puzzles as $i => $puzzle) {
            $this->best(PlayerFixture::PLAYER_REGULAR, $puzzle, 3000);
            $finishes[$puzzle] = $this->finish($puzzle, 40 + $i);
        }

        foreach ($finishes as $puzzle => $finish) {
            $this->notify($finish, $puzzle);
        }

        self::assertSame(GetOvertakenPlayers::PER_DAY, $this->fasterRows(PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * The handler as the bus runs it: the doctrine_transaction middleware flushes after it
     */
    private function handle(NotifyFasterThanYou $message): void
    {
        self::getContainer()->get(NotifyFasterThanYouHandler::class)($message);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    private function notify(string $finish, string $puzzle): void
    {
        $this->handle(new NotifyFasterThanYou($finish, self::FINISH_SECONDS, $puzzle));
    }

    /**
     * Puzzles nobody solved yet, not secret
     *
     * @return list<string>
     */
    private function puzzles(int $count): array
    {
        self::bootKernel();

        /** @var list<string> $puzzles */
        $puzzles = $this->database()->fetchFirstColumn(
            'SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) AND p.hide_until IS NULL AND p.approved = true ORDER BY id LIMIT ' . $count,
        );
        self::assertCount($count, $puzzles);

        return $puzzles;
    }

    private function best(string $playerId, string $puzzleId, int $seconds): void
    {
        self::insertFeedTime(self::getContainer(), $playerId, $puzzleId, $seconds, 60 * 24 * 3);
    }

    private function finish(string $puzzleId, int $minutesAgo = 30): string
    {
        $finish = self::insertFeedTime(self::getContainer(), self::FINISHER, $puzzleId, self::FINISH_SECONDS, $minutesAgo);
        self::backfillHomeFeed(self::getContainer());
        self::assertEquals(1, $this->database()->fetchOne("SELECT COUNT(*) FROM feed_event WHERE kind = 'finish' AND solving_time_id = :id", ['id' => $finish]));

        return $finish;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function feedSettings(string $playerId, string $kinds, string $hidden): void
    {
        $this->database()->executeStatement(
            "INSERT INTO feed_settings (player_id, updated_at, kinds, hidden_player_ids, dismissed_beaten)
            VALUES (:player, " . TestClock::SQL_NOW . ", CAST(:kinds AS jsonb), CAST(:hidden AS jsonb), '[]'::jsonb)
            ON CONFLICT (player_id) DO UPDATE SET kinds = EXCLUDED.kinds, hidden_player_ids = EXCLUDED.hidden_player_ids",
            ['player' => $playerId, 'kinds' => $kinds, 'hidden' => $hidden],
        );
    }

    private function fasterRows(string $playerId): int
    {
        $count = $this->database()->fetchOne(
            "SELECT COUNT(*) FROM notification WHERE player_id = :p AND type = 'FasterThanYou'",
            ['p' => $playerId],
        );

        return is_numeric($count) ? (int) $count : 0;
    }
}
