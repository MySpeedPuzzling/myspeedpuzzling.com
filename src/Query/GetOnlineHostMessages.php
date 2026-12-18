<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\OnlineHostMessage;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineMessageKind;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * The hosts' view of an online round's messages (docs/features/online-competitions/venue-parts.md §2, the control room's
 * `online_rounds/_messages.html.twig`, Moderation later): the puzzlers' messages to the hosts, newest first (at most
 * LIMIT), and the hosts' own last SENT messages to everybody. Names are the organiser's - `competition_participant.name`
 * as typed in the event; `player` is never joined, so no profile name, code or id of a private or blocked player comes
 * out (organiser tooling - the hosts must see everybody who writes to them, PrivateProfileCanaryTest /
 * BlocklistCanaryTest). Two statements.
 */
readonly final class GetOnlineHostMessages
{
    public const int LIMIT = 100;
    public const int SENT = 3;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param null|int $startedAtMs the round's start (its stopwatch) - the claimed moments' round times count from it
     * @return array{messages: list<OnlineHostMessage>, sent: list<array{id: string, text: string, at: DateTimeImmutable}>, open: int}
     */
    public function ofRound(string $roundId, null|int $startedAtMs): array
    {
        if (Uuid::isValid($roundId) === false) {
            return ['messages' => [], 'sent' => [], 'open' => 0];
        }

        $messages = $this->toHosts(strtolower($roundId), null, $startedAtMs);
        $open = count(array_filter($messages, static fn (OnlineHostMessage $message): bool => $message->handled === false));
        $sent = [];

        $sentRows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT message.id, message.text, message.received_at
FROM online_message message
WHERE message.round_id = :roundId AND message.channel = 'to_all'
ORDER BY message.received_at DESC, message.id DESC
LIMIT :limit
SQL,
            ['roundId' => strtolower($roundId), 'limit' => self::SENT],
        );

        foreach (array_reverse($sentRows) as $row) {
            /** @var array{id: string, text: null|string, received_at: string} $row */
            $sent[] = ['id' => strtolower($row['id']), 'text' => (string) $row['text'], 'at' => new DateTimeImmutable($row['received_at'])];
        }

        return ['messages' => $messages, 'sent' => $sent, 'open' => $open];
    }

    /**
     * One message to the hosts of the round - "Use this time" (one statement)
     */
    public function one(string $roundId, string $messageId, null|int $startedAtMs): null|OnlineHostMessage
    {
        if (Uuid::isValid($roundId) === false || Uuid::isValid($messageId) === false) {
            return null;
        }

        return $this->toHosts(strtolower($roundId), strtolower($messageId), $startedAtMs)[0] ?? null;
    }

    /**
     * @return list<OnlineHostMessage>
     */
    private function toHosts(string $roundId, null|string $messageId, null|int $startedAtMs): array
    {
        $oneMessage = $messageId === null ? '' : 'AND message.id = :messageId';
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    message.id,
    message.kind,
    message.text,
    message.claimed_ms,
    message.received_at,
    message.read_at IS NOT NULL AS read,
    message.handled_at IS NOT NULL AS handled,
    participant.name,
    message.entry_id,
    holder.participant_id AS holder_participant_id,
    holder.team_id,
    EXISTS (
        SELECT 1
        FROM online_entry
        JOIN online_entry_event ON online_entry_event.online_entry_id = online_entry.id
        WHERE online_entry.entry_id = message.entry_id AND online_entry_event.type = 'finish.button'
    ) AS has_finish
FROM online_message message
JOIN competition_participant participant ON participant.id = message.participant_id
LEFT JOIN competition_participant_round holder ON holder.id = message.entry_id
WHERE message.round_id = :roundId AND message.channel = 'to_hosts' {$oneMessage}
ORDER BY message.received_at DESC, message.id DESC
LIMIT :limit
SQL,
            ['roundId' => $roundId, 'limit' => self::LIMIT, ...($messageId === null ? [] : ['messageId' => $messageId])],
        );

        $messages = [];

        foreach ($rows as $row) {
            /** @var array{id: string, kind: string, text: null|string, claimed_ms: null|int|string, received_at: string, read: bool, handled: bool, name: string, entry_id: null|string, holder_participant_id: null|string, team_id: null|string, has_finish: bool} $row */
            $receivedAt = new DateTimeImmutable($row['received_at']);
            $claimedMs = $row['claimed_ms'] === null ? null : (int) $row['claimed_ms'];
            $seconds = $claimedMs !== null && $startedAtMs !== null && $claimedMs >= $startedAtMs ? intdiv($claimedMs - $startedAtMs, 1000) : null;
            $deskRef = null;

            if ($row['entry_id'] !== null) {
                $deskRef = ($row['team_id'] !== null ? RoundEntryRef::team($row['team_id']) : RoundEntryRef::participantRound($row['entry_id']))->toString();
            }

            $messages[] = new OnlineHostMessage(
                id: strtolower($row['id']),
                kind: OnlineMessageKind::from($row['kind']),
                text: $row['text'],
                name: $row['name'],
                claimedMs: $claimedMs,
                seconds: $seconds,
                receivedAt: $receivedAt,
                // The arrival is stored to the second - a moment of the same second is never late
                late: $claimedMs !== null && RoundClock::milliseconds($receivedAt) - $claimedMs > OnlineAutoConfirmTiming::MAX_LATE_MS + 999,
                read: $row['read'],
                handled: $row['handled'],
                hasFinish: $row['has_finish'],
                reviewParticipantId: $row['holder_participant_id'] === null ? null : strtolower($row['holder_participant_id']),
                deskRef: $deskRef,
            );
        }

        return $messages;
    }
}
