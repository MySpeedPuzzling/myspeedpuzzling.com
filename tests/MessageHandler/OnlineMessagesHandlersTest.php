<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\OnlineMessageNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineMessageRefused;
use SpeedPuzzling\Web\Entity\OnlineMessage;
use SpeedPuzzling\Web\Message\MarkOnlineMessageHandled;
use SpeedPuzzling\Web\Message\MarkOnlineMessageRead;
use SpeedPuzzling\Web\Message\PruneOnlineMessages;
use SpeedPuzzling\Web\Message\SendOnlineHostMessage;
use SpeedPuzzling\Web\Message\SendOnlineMessageToHosts;
use SpeedPuzzling\Web\MessageHandler\SendOnlineMessageToHostsHandler;
use SpeedPuzzling\Web\Query\GetOnlineHostMessages;
use SpeedPuzzling\Web\Query\GetOnlineMessages;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMessageSignal;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Messages between puzzlers and the hosts of an online round (docs/features/online-competitions/venue-parts.md §2):
 * a puzzler's message is stored with its claimed moment and the server's arrival and never makes a result, the text
 * cap and the limits, a resend is one message, the personal read (no names, nobody else's messages to the hosts, paging
 * by arrival), the hosts' list, read / handled, the signals, the 30-day prune.
 */
final class OnlineMessagesHandlersTest extends KernelTestCase
{
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string ME = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string OTHER = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;

    private MessageBusInterface $bus;
    private Connection $connection;
    private int $nowMs;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->nowMs = RoundClock::milliseconds(TestClock::now());
    }

    public function testAPuzzlersDoneIsStoredWithItsMomentAndNeverMakesAResult(): void
    {
        $results = $this->resultsFingerprint();
        $id = Uuid::uuid7()->toString();

        self::assertTrue($this->toHosts($id, 'done', claimedMs: $this->nowMs - 4_000));

        $row = $this->connection->fetchAssociative('SELECT * FROM online_message WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);
        self::assertSame('to_hosts', $row['channel']);
        self::assertSame('done', $row['kind']);
        self::assertNull($row['text'], 'Done carries no text, whatever was sent');
        self::assertEquals($this->nowMs - 4_000, $row['claimed_ms']);
        self::assertSame(TestClock::FROZEN_NOW, $row['received_at']);
        self::assertSame(OnlineRoundsFixture::ENTRY_CONNECTED, $row['entry_id'], 'the entry of the round, found by itself');
        self::assertNull($row['read_at']);
        self::assertNull($row['handled_at']);

        // A resend of the same message (a lost answer): one message, not counted again
        self::assertFalse($this->toHosts($id, 'done', claimedMs: $this->nowMs - 4_000));
        self::assertSame(1, $this->messageCount());

        // Another participant's message with that id: refused, nothing overwritten
        $this->assertRefused('taken', fn () => $this->toHosts($id, 'problem', participant: self::OTHER));

        self::assertSame($results, $this->resultsFingerprint(), 'no result, no official time, no event of the entry');
    }

    public function testTheTextIsCappedAndOnlyForATypedMessage(): void
    {
        // 300 characters of several bytes each are fine, 301 are refused - never cut
        self::assertTrue($this->toHosts(Uuid::uuid7()->toString(), 'text', text: '  ' . str_repeat('ž', 300) . "\n"));
        self::assertSame(str_repeat('ž', 300), $this->connection->fetchOne("SELECT text FROM online_message WHERE kind = 'text'"));

        $this->assertRefused('too_long', fn () => $this->toHosts(Uuid::uuid7()->toString(), 'text', text: str_repeat('ž', 301)));
        $this->assertRefused('empty', fn () => $this->toHosts(Uuid::uuid7()->toString(), 'text', text: "  \n "));
        $this->assertRefused('invalid', fn () => $this->toHosts(Uuid::uuid7()->toString(), 'shout'));
        $this->assertRefused('invalid', fn () => $this->toHosts('not-an-id', 'problem'));
        self::assertSame(1, $this->messageCount());
    }

    public function testAPhoneCannotFloodTheHosts(): void
    {
        for ($i = 0; $i < SendOnlineMessageToHostsHandler::MAX_PER_MINUTE; $i++) {
            self::assertTrue($this->toHosts(Uuid::uuid7()->toString(), 'problem'));
        }

        $this->assertRefused('too_many_now', fn () => $this->toHosts(Uuid::uuid7()->toString(), 'problem'));
        // Another participant has their own count
        self::assertTrue($this->toHosts(Uuid::uuid7()->toString(), 'problem', participant: self::OTHER));

        // A minute later the phone may again - until the round's count is full
        $this->connection->executeStatement("UPDATE online_message SET received_at = received_at - INTERVAL '2 minutes'");

        for (; $i < SendOnlineMessageToHostsHandler::MAX_PER_ROUND; $i++) {
            self::assertTrue($this->toHosts(Uuid::uuid7()->toString(), 'problem'));

            if (($i + 1) % SendOnlineMessageToHostsHandler::MAX_PER_MINUTE === 0) {
                $this->connection->executeStatement("UPDATE online_message SET received_at = received_at - INTERVAL '2 minutes'");
            }
        }

        $this->assertRefused('too_many_in_round', fn () => $this->toHosts(Uuid::uuid7()->toString(), 'problem'));
    }

    public function testTheMomentIsKeptAsSentUnlessItCannotBeTrue(): void
    {
        $offline = Uuid::uuid7()->toString();
        $ahead = Uuid::uuid7()->toString();
        $tooOld = Uuid::uuid7()->toString();
        $none = Uuid::uuid7()->toString();

        // Kept offline for ten minutes: its moment stays (no 5-second bound as for a Done tap)
        $this->toHosts($offline, 'done', claimedMs: $this->nowMs - 600_000);
        $this->toHosts($ahead, 'done', claimedMs: $this->nowMs + 5_000);
        $this->toHosts($tooOld, 'done', claimedMs: $this->nowMs - SendOnlineMessageToHostsHandler::MAX_CLAIM_AGE_MS - 1);
        $this->toHosts($none, 'problem');

        self::assertSame($this->nowMs - 600_000, (int) $this->claimed($offline));
        self::assertNull($this->claimed($ahead));
        self::assertNull($this->claimed($tooOld));
        self::assertNull($this->claimed($none));
    }

    public function testOnlyARoundOfTheEventWithOnlineTiming(): void
    {
        $this->assertRefused('not_in_round', fn () => $this->toHosts(Uuid::uuid7()->toString(), 'problem', round: OfficialResultsFixture::ROUND_FINAL));
        self::assertSame(0, $this->messageCount());
    }

    /**
     * The personal read: the hosts' messages without any name, the participant's own messages to the hosts and never
     * another participant's; paging by arrival
     */
    public function testThePersonalReadNeverShowsAnotherParticipantsMessages(): void
    {
        $mine = Uuid::uuid7()->toString();
        $theirs = Uuid::uuid7()->toString();
        $this->toHosts($mine, 'problem', claimedMs: $this->nowMs);
        $this->toHosts($theirs, 'text', text: 'Secret of Arthur', participant: self::OTHER);

        $hostMessages = [];

        foreach (['Restart in 2 minutes', 'Restart now', 'Go on', 'Last one'] as $i => $text) {
            $hostMessages[] = $id = Uuid::uuid7()->toString();
            $this->bus->dispatch(new SendOnlineHostMessage($id, self::ROUND, PlayerFixture::PLAYER_WITH_STRIPE, $text));
            // One second apart - the arrival is stored to the second
            $this->connection->executeStatement('UPDATE online_message SET received_at = received_at + make_interval(secs => :i) WHERE id = :id', ['i' => $i, 'id' => $id]);
        }

        $read = self::getContainer()->get(GetOnlineMessages::class);
        $first = $read->forParticipant(self::ROUND, self::ME, null);

        self::assertSame(['Restart now', 'Go on', 'Last one'], array_column($first['messages'], 'text'), 'the last three, oldest first');
        self::assertSame([$mine], array_column($first['mine'], 'id'));
        self::assertSame('problem', $first['mine'][0]['kind']);
        self::assertFalse($first['mine'][0]['read']);
        $encoded = json_encode($first, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Secret of Arthur', $encoded);
        self::assertStringNotContainsString($theirs, $encoded);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE, $encoded, 'no host is named');
        self::assertSame(['id', 'text', 'atMs', 'reply'], array_keys($first['messages'][0]));
        self::assertFalse($first['messages'][0]['reply'], 'a message to everybody is no reply');

        $other = $read->forParticipant(self::ROUND, self::OTHER, null);
        self::assertSame([$theirs], array_column($other['mine'], 'id'));
        self::assertStringNotContainsString($mine, json_encode($other, JSON_THROW_ON_ERROR));

        // Paging: after the first one, the three after it; after the last, nothing; an unknown cursor, nothing
        $after = $read->forParticipant(self::ROUND, self::ME, $hostMessages[0]);
        self::assertSame(['Restart now', 'Go on', 'Last one'], array_column($after['messages'], 'text'));
        self::assertFalse($after['more']);
        self::assertSame([], $read->forParticipant(self::ROUND, self::ME, $hostMessages[3])['messages']);
        self::assertSame([], $read->forParticipant(self::ROUND, self::ME, $mine)['messages'], 'a message to the hosts is no cursor');
    }

    /**
     * A phone's `after=` cursor follows the order the host messages were committed in (`seq`, taken under the round's
     * lock) - never the arrival (stored to the second, taken before the commit) nor the id (a page's)
     */
    public function testTheCursorFollowsTheCommitsNotTheArrivalOrTheId(): void
    {
        // Ids that sort backwards, all in the same second - and the last one's arrival even earlier
        $ids = [Uuid::uuid7()->toString(), Uuid::uuid7()->toString(), Uuid::uuid7()->toString()];
        rsort($ids);

        foreach (['First', 'Second', 'Third'] as $i => $text) {
            $this->bus->dispatch(new SendOnlineHostMessage($ids[$i], self::ROUND, PlayerFixture::PLAYER_WITH_STRIPE, $text));
        }

        $this->connection->executeStatement("UPDATE online_message SET received_at = received_at - INTERVAL '5 seconds' WHERE id = :id", ['id' => $ids[2]]);
        self::assertEquals([1, 2, 3], $this->connection->fetchFirstColumn("SELECT seq FROM online_message WHERE channel = 'to_all' ORDER BY text = 'Third', text = 'Second'"));
        self::assertSame(OnlineMessage::lockKeyOfRound(self::ROUND), new SendOnlineHostMessage($ids[0], strtoupper(self::ROUND), PlayerFixture::PLAYER_WITH_STRIPE, 'x')->lockKey());

        $read = self::getContainer()->get(GetOnlineMessages::class);
        self::assertSame(['First', 'Second', 'Third'], array_column($read->forParticipant(self::ROUND, self::ME, null)['messages'], 'text'));
        self::assertSame(['Second', 'Third'], array_column($read->forParticipant(self::ROUND, self::ME, $ids[0])['messages'], 'text'));
        self::assertSame(['Third'], array_column($read->forParticipant(self::ROUND, self::ME, $ids[1])['messages'], 'text'));
        self::assertSame([], $read->forParticipant(self::ROUND, self::ME, $ids[2])['messages']);
    }

    public function testHostsSeeReadAndHandleTheMessagesOfTheirRound(): void
    {
        $done = Uuid::uuid7()->toString();
        $this->toHosts($done, 'done', claimedMs: $this->nowMs - 90_000);
        $this->toHosts(Uuid::uuid7()->toString(), 'text', text: 'My cat sat on it', participant: self::OTHER);

        $list = self::getContainer()->get(GetOnlineHostMessages::class)->ofRound(self::ROUND, $this->nowMs - 600_000);
        self::assertSame(2, $list['open']);
        self::assertSame(['Arthur Anonymous', 'Olivia Online'], array_map(static fn ($message): string => $message->name, $list['messages']));
        $message = $list['messages'][1];
        self::assertSame($done, $message->id);
        self::assertSame(510, $message->seconds, 'the round time at the claimed moment');
        self::assertTrue($message->late, 'arrived 90 s after its moment');
        self::assertSame(RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED)->toString(), $message->deskRef);
        self::assertSame(self::ME, $message->reviewParticipantId);
        self::assertTrue($message->canUseTime());

        $this->bus->dispatch(new MarkOnlineMessageRead(self::ROUND, $done, PlayerFixture::PLAYER_WITH_STRIPE));
        $this->bus->dispatch(new MarkOnlineMessageHandled(self::ROUND, $done, PlayerFixture::PLAYER_WITH_STRIPE));
        $after = self::getContainer()->get(GetOnlineHostMessages::class)->one(self::ROUND, $done, null);
        self::assertNotNull($after);
        self::assertTrue($after->read);
        self::assertTrue($after->handled);
        self::assertNull($after->seconds, 'no start known - no round time');

        // A message is handled only in its own round (a 404, unwrapped like every NotFoundHttpException)
        $this->expectException(OnlineMessageNotFound::class);
        $this->bus->dispatch(new MarkOnlineMessageHandled(OfficialResultsFixture::ROUND_FINAL, $done, PlayerFixture::PLAYER_WITH_STRIPE));
    }

    public function testAHostsMessageIsCappedAndSentOnce(): void
    {
        $id = Uuid::uuid7()->toString();
        $this->bus->dispatch(new SendOnlineHostMessage($id, self::ROUND, PlayerFixture::PLAYER_WITH_STRIPE, ' Restart in 2 minutes '));
        $this->bus->dispatch(new SendOnlineHostMessage($id, self::ROUND, PlayerFixture::PLAYER_WITH_STRIPE, ' Restart in 2 minutes '));
        self::assertSame(['Restart in 2 minutes'], $this->connection->fetchFirstColumn("SELECT text FROM online_message WHERE channel = 'to_all'"));

        $this->assertRefused('too_long', fn () => $this->bus->dispatch(new SendOnlineHostMessage(Uuid::uuid7()->toString(), self::ROUND, PlayerFixture::PLAYER_WITH_STRIPE, str_repeat('a', 301))));
        $this->assertRefused('empty', fn () => $this->bus->dispatch(new SendOnlineHostMessage(Uuid::uuid7()->toString(), self::ROUND, PlayerFixture::PLAYER_WITH_STRIPE, ' ')));
    }

    /**
     * Data-free signals: a host's message to every phone on the round's stopwatch topic, the hosts' list on its own
     */
    public function testTheSignalsCarryNoData(): void
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        $hub->reset();
        $signal = self::getContainer()->get(OnlineMessageSignal::class);

        $signal->toEverybody(strtoupper(self::ROUND));
        $signal->toHosts(self::ROUND);

        $updates = $hub->getPublishedUpdates();
        self::assertCount(2, $updates);
        self::assertSame([OfficialResultsSubscription::stopwatchTopic(self::ROUND)], $updates[0]->getTopics());
        self::assertSame(['type' => 'online.message', 'roundId' => self::ROUND], json_decode($updates[0]->getData(), true));
        self::assertSame(['/online-round/messages/' . self::ROUND], $updates[1]->getTopics());
        self::assertSame(['type' => 'venue.signal'], json_decode($updates[1]->getData(), true));
        self::assertFalse($updates[0]->isPrivate());

        // A hub that is down never fails the write
        $hub->failWith(new \RuntimeException('down'));
        $signal->toEverybody(self::ROUND);
        $hub->failWith(null);
    }

    public function testMessagesGoAfterThirtyDays(): void
    {
        $old = Uuid::uuid7()->toString();
        $recent = Uuid::uuid7()->toString();
        $this->toHosts($old, 'problem');
        $this->toHosts($recent, 'problem');
        $this->connection->executeStatement("UPDATE online_message SET received_at = received_at - INTERVAL '31 days' WHERE id = :id", ['id' => $old]);
        $this->connection->executeStatement("UPDATE online_message SET received_at = received_at - INTERVAL '29 days' WHERE id = :id", ['id' => $recent]);

        $pruned = $this->bus->dispatch(new PruneOnlineMessages(30))->last(HandledStamp::class)?->getResult();

        self::assertSame(1, $pruned);
        self::assertSame([$recent], $this->connection->fetchFirstColumn('SELECT id FROM online_message'));
    }

    private function toHosts(string $id, string $kind, null|string $text = null, null|int $claimedMs = null, string $participant = self::ME, string $round = self::ROUND): bool
    {
        $result = $this->bus->dispatch(new SendOnlineMessageToHosts(
            messageId: $id,
            competitionId: self::COMPETITION,
            roundId: $round,
            participantId: $participant,
            entryId: null,
            kind: $kind,
            text: $text,
            claimedMs: $claimedMs,
        ))->last(HandledStamp::class)?->getResult();
        self::assertIsBool($result);

        return $result;
    }

    private function assertRefused(string $reason, callable $send): void
    {
        try {
            $send();
            self::fail('Not refused: ' . $reason);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();
            self::assertInstanceOf(OnlineMessageRefused::class, $previous);
            self::assertSame($reason, $previous->reason);
        }
    }

    private function messageCount(): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM online_message');
        self::assertIsInt($count);

        return $count;
    }

    private function claimed(string $id): null|string|int
    {
        /** @var null|string|int $claimed */
        $claimed = $this->connection->fetchOne('SELECT claimed_ms FROM online_message WHERE id = :id', ['id' => $id]);

        return $claimed;
    }

    /**
     * Everything a result of the round could be: the entries' official columns, the online entries' events and
     * confirmations, solving times linked to the round
     */
    private function resultsFingerprint(): string
    {
        return json_encode([
            $this->connection->fetchAllAssociative('SELECT * FROM competition_participant_round WHERE round_id = :round ORDER BY id', ['round' => self::ROUND]),
            $this->connection->fetchAllAssociative('SELECT * FROM online_entry ORDER BY id'),
            $this->connection->fetchOne('SELECT COUNT(*) FROM online_entry_event'),
            $this->connection->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time WHERE competition_round_id = :round', ['round' => self::ROUND]),
        ], JSON_THROW_ON_ERROR);
    }
}
