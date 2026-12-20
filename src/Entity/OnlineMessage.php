<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\OnlineMessageChannel;
use SpeedPuzzling\Web\Value\OnlineMessageKind;

/**
 * A message of an online round (docs/features/online-competitions/venue-parts.md §2 "Message the hosts", "A host's
 * message", "Data, messages, files") - one table for parts D and F:
 * - `to_hosts`: a puzzler's message to the event's hosts - `participant` wrote it (their personal link), `entry` is the
 *   round's entry it is about (a pair's/team's holder row; null when not entered), `kind` done / problem / text,
 *   `claimedMs` the moment of the tap on the page's synchronised clock (epoch ms, as the page sent it - never moved to the
 *   arrival, so a message kept offline keeps its moment) beside `receivedAt`, the server's arrival. It never creates a
 *   result: a host reads it, and "Use this time" opens the review or the results desk where the host saves.
 * - `to_all`: a host's message to everybody in the round - `author` the host, no participant, no name of anybody.
 *
 * `seq` numbers a round's `to_all` messages 1, 2, 3… in the order they were committed - the pages' `after=` cursor
 * follows it, never the arrival time or the id (SendOnlineHostMessageHandler takes the next one under the round's lock,
 * held until the commit, so a later number is never committed before an earlier one).
 *
 * - `to_one`: a host's reply to one puzzler (part F, "Reply") - `recipient` reads it with the round's `to_all` messages,
 *   numbered in the same `seq`, so the phone's cursor stays one; nobody else's answer carries it.
 * - `lounge`: the lounge's chat of an event day (part F, venue-parts.md §4 "Chat") - `scope` the day's hall
 *   (LiveVideoScope::hall()), `scopeSeq` its own cursor taken under the lounge's lock (LoungeLock), `participant` the
 *   puzzler who wrote it or `author` a host; `round` is the round the writer's link was about (a host's: the day's first
 *   online round). At most LOUNGE_MAX_TEXT_LENGTH characters. Deleted = `deletedAt` (by the writer, or a host - `deletedBy`):
 *   never read again, its id listed so open pages drop it.
 *
 * `id` is the page's for a puzzler's message (a repeat changes nothing), ours for a host's. Read = a host used its time
 * ("Use this time"), handled = a host marked it done. Pruned after PruneOnlineMessages' 30 days; account deletion takes
 * the puzzler's messages to the hosts and in the lounge (a host's own message stays, without its author).
 */
#[Entity]
#[Index(name: 'online_message_round_channel', columns: ['round_id', 'channel', 'received_at'])]
#[Index(name: 'online_message_received_at', columns: ['received_at'])]
#[UniqueConstraint(name: 'online_message_round_seq', columns: ['round_id', 'seq'])]
#[UniqueConstraint(name: 'online_message_scope_seq', columns: ['scope', 'scope_seq'])]
class OnlineMessage
{
    public const int MAX_TEXT_LENGTH = 300;
    public const int LOUNGE_MAX_TEXT_LENGTH = 500;

    /**
     * The key SendOnlineHostMessage is serialized by (LockUntilCommittedMiddleware): the round's `seq` follows the
     * commits, a message id sent twice at once is one message
     */
    public static function lockKeyOfRound(string $roundId): string
    {
        return 'online-messages:' . strtolower($roundId);
    }

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $readAt = null;

    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $readBy = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $handledAt = null;

    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $handledBy = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $deletedAt = null;

    // A host who deleted it - null with `deletedAt`: its writer did
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $deletedBy = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRound $round,
        #[Immutable]
        #[Column(length: 16, enumType: OnlineMessageChannel::class)]
        public OnlineMessageChannel $channel,
        #[Immutable]
        #[Column(length: 16, enumType: OnlineMessageKind::class)]
        public OnlineMessageKind $kind,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CompetitionParticipant $participant,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|CompetitionParticipantRound $entry,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $author,
        #[Immutable]
        #[Column(length: self::LOUNGE_MAX_TEXT_LENGTH, nullable: true)]
        public null|string $text,
        #[Immutable]
        #[Column(type: Types::BIGINT, nullable: true)]
        public null|int $claimedMs,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $receivedAt,
        #[Immutable]
        #[Column(type: Types::BIGINT, nullable: true)]
        public null|int $seq = null,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CompetitionParticipant $recipient = null,
        #[Immutable]
        #[Column(length: 120, nullable: true)]
        public null|string $scope = null,
        #[Immutable]
        #[Column(type: Types::BIGINT, nullable: true)]
        public null|int $scopeSeq = null,
    ) {
    }

    /**
     * Its writer took it back, or a host did (`$host`) - the first deletion counts
     */
    public function delete(null|Player $host, DateTimeImmutable $now): void
    {
        if ($this->deletedAt !== null) {
            return;
        }

        $this->deletedAt = $now;
        $this->deletedBy = $host;
    }

    /**
     * A host used its time ("Use this time") - the first one counts
     */
    public function markRead(Player $host, DateTimeImmutable $now): void
    {
        if ($this->readAt !== null) {
            return;
        }

        $this->readAt = $now;
        $this->readBy = $host;
    }

    /**
     * A host marked it done - read too
     */
    public function markHandled(Player $host, DateTimeImmutable $now): void
    {
        $this->markRead($host, $now);

        if ($this->handledAt !== null) {
            return;
        }

        $this->handledAt = $now;
        $this->handledBy = $host;
    }
}
