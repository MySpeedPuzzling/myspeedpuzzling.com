<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ReleaseHiddenResultWhenDue;
use SpeedPuzzling\Web\Message\SettleToDoItems;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\HiddenUntil;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * When a hidden result is shown (docs/features/hidden-results.md §15): the delayed message is the precision path
 * (due → shown, a round moved later → queued again, an older message → dropped), the 15-minute console command the
 * safety net for every due row.
 */
final class HiddenResultReleaseTimingTest extends KernelTestCase
{
    use HiddenResultScenario;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testADueMessageShowsTheResult(): void
    {
        $until = $this->inDays(1);
        $id = $this->saveHidden($until);
        $this->moveClockTo($until->releaseAt);

        $this->deliver(new ReleaseHiddenResultWhenDue($id, $until->releaseAt));

        self::assertNotNull($this->resultRow($id));
        self::assertNull($this->hiddenRow($id));
    }

    /**
     * docs/features/collections/types-and-look.md "Done (To do, Ordered, Wishlist)"
     */
    public function testAToDoListHearsOfItOnlyWhenItIsShown(): void
    {
        $list = Uuid::uuid7()->toString();
        $listed = $this->clock()->now()->modify('-30 days')->format('Y-m-d H:i:s');
        $this->db()->insert('collection', ['id' => $list, 'player_id' => PlayerFixture::PLAYER_REGULAR, 'name' => 'To do', 'visibility' => 'public', 'type' => 'to_do', 'created_at' => $listed]);
        $this->db()->insert('collection_item', ['id' => Uuid::uuid7()->toString(), 'collection_id' => $list, 'player_id' => PlayerFixture::PLAYER_REGULAR, 'puzzle_id' => PuzzleFixture::PUZZLE_1500_02, 'added_at' => $listed]);
        $settled = function () use ($list): mixed {
            foreach ($this->asyncTransport()->getSent() as $envelope) {
                if ($envelope->getMessage() instanceof SettleToDoItems) {
                    $this->bus()->dispatch(new Envelope($envelope->getMessage(), [new ReceivedStamp('async')]));
                }
            }

            return $this->db()->fetchOne('SELECT done_by_result_id FROM collection_item WHERE collection_id = :list', ['list' => $list]);
        };

        $until = $this->inDays(1);
        $id = $this->saveHidden($until);
        self::assertNull($settled());

        $this->moveClockTo($until->releaseAt);
        $this->deliver(new ReleaseHiddenResultWhenDue($id, $until->releaseAt));
        self::assertSame($id, $settled());
    }

    public function testTheLiveMessageFollowsARoundMovedLater(): void
    {
        $now = $this->clock()->now();
        $startsAt = $now->modify('+30 days');
        $this->db()->executeStatement('UPDATE competition_round SET starts_at = :at WHERE id = :id', ['at' => $startsAt->format('Y-m-d H:i:s'), 'id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        $until = HiddenUntil::ofRound(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $startsAt, $now);
        $id = $this->saveHidden($until);

        // The organiser moved the round two days later
        $this->db()->executeStatement("UPDATE competition_round SET starts_at = starts_at + INTERVAL '2 days' WHERE id = :id", ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        $this->moveClockTo($until->releaseAt);
        $this->asyncTransport()->reset();

        $this->deliver(new ReleaseHiddenResultWhenDue($id, $until->releaseAt));

        self::assertNull($this->resultRow($id));
        $newStart = $until->releaseAt->modify('+2 days');
        self::assertSame($newStart->format('Y-m-d H:i:s'), $this->hiddenRow($id)['release_at'] ?? null);
        $queued = $this->queuedWhenDue();
        self::assertCount(1, $queued);
        $message = $queued[0]->getMessage();
        self::assertInstanceOf(ReleaseHiddenResultWhenDue::class, $message);
        self::assertSame($newStart->getTimestamp(), $message->dueAt->getTimestamp());
        self::assertSame(2 * 86400 * 1000, $queued[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testAStaleMessageIsDropped(): void
    {
        $now = $this->clock()->now();
        $id = $this->saveHidden($this->inDays(5));
        $this->asyncTransport()->reset();

        // An older message of the row (before "Change time"), not due
        $this->deliver(new ReleaseHiddenResultWhenDue($id, $now->modify('+1 day')));

        self::assertNotNull($this->hiddenRow($id));
        self::assertSame([], $this->queuedWhenDue());
    }

    public function testNothingHappensForAGoneOrRefusedRow(): void
    {
        $until = $this->inDays(1);
        $id = $this->saveHidden($until);
        $this->db()->executeStatement("UPDATE hidden_result SET status = 'needs_attention', failure = 'refused' WHERE id = :id", ['id' => $id]);
        $this->moveClockTo($until->releaseAt);

        $this->deliver(new ReleaseHiddenResultWhenDue($id, $until->releaseAt));
        self::assertNull($this->resultRow($id));
        self::assertNotNull($this->hiddenRow($id));

        // Gone (deleted by its owner)
        $this->deliver(new ReleaseHiddenResultWhenDue('018d0000-0000-0000-0000-0000000000ff', $until->releaseAt));
        self::assertNull($this->resultRow('018d0000-0000-0000-0000-0000000000ff'));
    }

    public function testTheSafetyNetShowsEveryDueRowAndNothingElse(): void
    {
        $soon = $this->inDays(1);
        $due = $this->saveHidden($soon);
        $alsoDue = $this->saveHidden($soon, playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        $later = $this->saveHidden($this->inDays(3));
        $this->moveClockTo($soon->releaseAt->modify('+15 minutes'));

        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('myspeedpuzzling:release-hidden-results'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('2 due, 0 failed', $tester->getDisplay());
        self::assertNotNull($this->resultRow($due));
        self::assertNotNull($this->resultRow($alsoDue));
        self::assertNull($this->resultRow($later));
        self::assertNotNull($this->hiddenRow($later));
    }

    /**
     * As the worker receives it from the async transport
     */
    private function deliver(ReleaseHiddenResultWhenDue $message): void
    {
        $this->bus()->dispatch(new Envelope($message, [new ReceivedStamp('async')]));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
    }

    /**
     * @return list<Envelope>
     */
    private function queuedWhenDue(): array
    {
        return array_values(array_filter(
            $this->asyncTransport()->getSent(),
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof ReleaseHiddenResultWhenDue,
        ));
    }
}
