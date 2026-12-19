<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * What the holder of a personal link may read of their round's messages (docs/features/online-competitions/
 * venue-parts.md §0 "New reads", §2) - `GET /api/compete/{token}/messages?after=`, personal and stateless:
 *
 * - `messages`: the hosts' messages to everybody in the round (`to_all`), oldest first - their text and arrival, never
 *   who wrote them. Without `after` the last HISTORY ("the last three can be read again"); with `after` (a message id
 *   the page has) the ones committed after it - in `seq` order, which follows the commits (OnlineMessage), never the
 *   arrival or the id - at most PAGE (`more` = there are further ones - the page asks again).
 *   An `after` the round does not know (another round's, pruned) gives nothing. A host's reply to the link's participant
 *   (`to_one`, venue-parts.md §4 "Moderation") comes along in the same order, `reply: true` - nobody else's reply ever.
 * - `mine`: the link's own participant's messages to the hosts in the round, newest first (MINE) - kind, the claimed
 *   moment and whether a host read or handled it; never another participant's, not even a pair partner's.
 *
 * Two statements.
 *
 * @phpstan-type HostMessage array{id: string, text: string, atMs: int, reply: bool}
 * @phpstan-type OwnMessage array{id: string, kind: string, claimedMs: null|int, receivedMs: int, read: bool, handled: bool}
 */
readonly final class GetOnlineMessages
{
    public const int HISTORY = 3;
    public const int PAGE = 20;
    public const int MINE = 10;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array{messages: list<HostMessage>, more: bool, mine: list<OwnMessage>}
     */
    public function forParticipant(string $roundId, string $participantId, null|string $after): array
    {
        $roundId = strtolower($roundId);

        if ($after !== null && Uuid::isValid($after)) {
            $rows = $this->database->fetchAllAssociative(
                <<<SQL
SELECT message.id, message.text, message.received_at, message.channel
FROM online_message message
WHERE message.round_id = :roundId
    AND {$this->readable('message')}
    AND message.seq > (
        SELECT known.seq
        FROM online_message known
        WHERE known.id = :after AND known.round_id = :roundId AND {$this->readable('known')}
    )
ORDER BY message.seq
LIMIT :limit
SQL,
                ['roundId' => $roundId, 'after' => strtolower($after), 'limit' => self::PAGE + 1, 'participantId' => self::participantParameter($participantId)],
            );
            $more = count($rows) > self::PAGE;
            $rows = array_slice($rows, 0, self::PAGE);
        } else {
            $rows = array_reverse($this->database->fetchAllAssociative(
                <<<SQL
SELECT message.id, message.text, message.received_at, message.channel
FROM online_message message
WHERE message.round_id = :roundId AND {$this->readable('message')}
ORDER BY message.seq DESC
LIMIT :limit
SQL,
                ['roundId' => $roundId, 'limit' => self::HISTORY, 'participantId' => self::participantParameter($participantId)],
            ));
            $more = false;
        }

        $messages = [];

        foreach ($rows as $row) {
            /** @var array{id: string, text: null|string, received_at: string, channel: string} $row */
            $messages[] = [
                'id' => strtolower($row['id']),
                'text' => (string) $row['text'],
                'atMs' => RoundClock::milliseconds(new DateTimeImmutable($row['received_at'])),
                'reply' => $row['channel'] === 'to_one',
            ];
        }

        $mine = [];

        if (Uuid::isValid($participantId)) {
            $own = $this->database->fetchAllAssociative(
                <<<SQL
SELECT message.id, message.kind, message.claimed_ms, message.received_at, message.read_at IS NOT NULL AS read, message.handled_at IS NOT NULL AS handled
FROM online_message message
WHERE message.round_id = :roundId AND message.participant_id = :participantId AND message.channel = 'to_hosts'
ORDER BY message.received_at DESC, message.id DESC
LIMIT :limit
SQL,
                ['roundId' => $roundId, 'participantId' => strtolower($participantId), 'limit' => self::MINE],
            );

            foreach ($own as $row) {
                /** @var array{id: string, kind: string, claimed_ms: null|int|string, received_at: string, read: bool, handled: bool} $row */
                $mine[] = [
                    'id' => strtolower($row['id']),
                    'kind' => $row['kind'],
                    'claimedMs' => $row['claimed_ms'] === null ? null : (int) $row['claimed_ms'],
                    'receivedMs' => RoundClock::milliseconds(new DateTimeImmutable($row['received_at'])),
                    'read' => $row['read'],
                    'handled' => $row['handled'],
                ];
            }
        }

        return ['messages' => $messages, 'more' => $more, 'mine' => $mine];
    }

    /**
     * The messages of the round a participant reads: to everybody, or a reply to them
     */
    private function readable(string $alias): string
    {
        return "({$alias}.channel = 'to_all' OR ({$alias}.channel = 'to_one' AND {$alias}.recipient_id = :participantId))";
    }

    /**
     * A participant id that matches nothing when it is no id (a reply is never anybody's then)
     */
    private static function participantParameter(string $participantId): string
    {
        return Uuid::isValid($participantId) ? strtolower($participantId) : '00000000-0000-0000-0000-000000000000';
    }
}
