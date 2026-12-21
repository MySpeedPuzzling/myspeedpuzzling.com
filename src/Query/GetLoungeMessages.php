<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The lounge's chat as one viewer may read it (docs/features/online-competitions/venue-parts.md §4 "Chat") -
 * `GET /api/compete/{token}/lounge?after=<seq>`, personal:
 *
 * - `messages`: `{id, from, host, account, text, atMs, seq}` - `account` = the writer's row is a player's (the
 *   page offers "Block" for it, CompeteLoungeBlockController - a guest's only "Hide this person"); `from` = the writer's participant id (their name comes from the
 *   viewer's `people`, which masks private players and leaves out whom the viewer blocked), null for a host's line
 *   (`host: true`, shown as "From the host" without a name). **Writers the viewer blocked are left out here already**
 *   (`blocked` = their player ids, GetOnlinePeople::relationsOf()) - a page never gets their words. Without `after` the
 *   last HISTORY; with it the ones numbered after it (`scope_seq`, taken under the lounge's lock so it follows the
 *   commits), at most PAGE (`more`). Deleted messages never come.
 * - `deleted`: the ids among the last DELETED_WINDOW numbers that were taken back - a page drops them. At a table
 *   (`since`) also the lines of a writer left out (`blocked`): a block made while both sat there takes back what the
 *   page already showed of them.
 * - `last`: the newest number of the lounge (the cursor of a page that has seen everything).
 *
 * Three statements.
 *
 * @phpstan-type LoungeMessage array{id: string, from: null|string, host: bool, account: bool, text: string, atMs: int, seq: int}
 */
readonly final class GetLoungeMessages
{
    public const int HISTORY = 50;
    public const int PAGE = 50;
    public const int DELETED_WINDOW = 200;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $blocked player ids the viewer blocked
     * @param null|DateTimeImmutable $since only lines received since (a table's chat: since the viewer sat down - F3)
     * @return array{messages: list<LoungeMessage>, more: bool, deleted: list<string>, last: int}
     */
    public function forViewer(string $scope, array $blocked, null|int $after, null|DateTimeImmutable $since = null): array
    {
        $scope = strtolower($scope);
        $blocked = array_values(array_filter(array_map(strtolower(...), $blocked), static fn (string $id): bool => Uuid::isValid($id)));
        $parameters = ['scope' => $scope, 'blocked' => $blocked === [] ? ['00000000-0000-0000-0000-000000000000'] : $blocked];
        $types = ['blocked' => ArrayParameterType::STRING];
        $notBlocked = <<<SQL
(message.participant_id IS NULL OR NOT EXISTS (
    SELECT 1 FROM competition_participant writer
    WHERE writer.id = message.participant_id AND writer.player_id IN (:blocked)
))
SQL;

        if ($since !== null) {
            $notBlocked .= ' AND message.received_at >= :since';
            $parameters['since'] = $since->format('Y-m-d H:i:s.u');
        }

        $account = 'EXISTS (SELECT 1 FROM competition_participant writer WHERE writer.id = message.participant_id AND writer.player_id IS NOT NULL)';

        if ($after !== null) {
            $rows = $this->database->fetchAllAssociative(
                <<<SQL
SELECT message.id, message.participant_id, message.author_id, message.text, message.received_at, message.scope_seq, {$account} AS account
FROM online_message message
WHERE message.scope = :scope AND message.channel = 'lounge' AND message.deleted_at IS NULL
    AND message.scope_seq > :after AND {$notBlocked}
ORDER BY message.scope_seq
LIMIT :limit
SQL,
                [...$parameters, 'after' => $after, 'limit' => self::PAGE + 1],
                $types,
            );
            $more = count($rows) > self::PAGE;
            $rows = array_slice($rows, 0, self::PAGE);
        } else {
            $rows = array_reverse($this->database->fetchAllAssociative(
                <<<SQL
SELECT message.id, message.participant_id, message.author_id, message.text, message.received_at, message.scope_seq, {$account} AS account
FROM online_message message
WHERE message.scope = :scope AND message.channel = 'lounge' AND message.deleted_at IS NULL AND {$notBlocked}
ORDER BY message.scope_seq DESC
LIMIT :limit
SQL,
                [...$parameters, 'limit' => self::HISTORY],
                $types,
            ));
            $more = false;
        }

        $messages = [];

        foreach ($rows as $row) {
            /** @var array{id: string, participant_id: null|string, author_id: null|string, text: null|string, received_at: string, scope_seq: int|string, account: bool} $row */
            $messages[] = [
                'id' => strtolower($row['id']),
                'from' => $row['participant_id'] === null ? null : strtolower($row['participant_id']),
                'host' => $row['participant_id'] === null,
                'account' => $row['account'] === true,
                'text' => (string) $row['text'],
                'atMs' => RoundClock::milliseconds(new DateTimeImmutable($row['received_at'])),
                'seq' => (int) $row['scope_seq'],
            ];
        }

        /** @var int|string|false $lastValue */
        $lastValue = $this->database->fetchOne(
            "SELECT COALESCE(MAX(scope_seq), 0) FROM online_message WHERE scope = :scope AND channel = 'lounge'",
            ['scope' => $scope],
        );
        $last = (int) $lastValue;

        // A table's chat (F3, `since`): a block made while both sit there also takes back the lines the page already
        // has of the other one - dropped like a deleted line, the same statement (the hall's own blocks: the page's
        // own `hidden`, lounge_panel.js)
        $hiddenWriter = $since === null ? '' : <<<SQL
 OR (message.received_at >= :since AND EXISTS (
    SELECT 1 FROM competition_participant writer
    WHERE writer.id = message.participant_id AND writer.player_id IN (:blocked)
))
SQL;
        /** @var list<string> $deleted */
        $deleted = $this->database->fetchFirstColumn(
            <<<SQL
SELECT message.id
FROM online_message message
WHERE message.scope = :scope AND message.channel = 'lounge' AND (message.deleted_at IS NOT NULL{$hiddenWriter})
    AND message.scope_seq > :from
SQL,
            $since === null
                ? ['scope' => $scope, 'from' => $last - self::DELETED_WINDOW]
                : ['scope' => $scope, 'from' => $last - self::DELETED_WINDOW, 'blocked' => $parameters['blocked'], 'since' => $parameters['since']],
            $since === null ? [] : $types,
        );

        return [
            'messages' => $messages,
            'more' => $more,
            'deleted' => array_map(strtolower(...), $deleted),
            'last' => $last,
        ];
    }

    /**
     * Who wrote in the lounge - the people answer names them for the chat (OnlinePeople) - and, the same statement, who
     * wrote in one of the day's tables' chats or took a seat at one of its tables (F3: also somebody of the event entered
     * in none of the day's rounds - the table lists them by id only, `people` names them)
     *
     * Every arm on an index: the hall's lines and each table's lines by `online_message_scope_seq` (scope first - an
     * `OR scope IN (…)` made it one scan of every lounge line of the database), the tables by `online_table_scope`, their
     * seats by the seat's table (venue-parts.md §4 "As built: F3" has the plan on a big event)
     *
     * @return list<string> participant ids
     */
    public function writersOf(string $scope): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            "SELECT message.participant_id FROM online_message message
             WHERE message.scope = :scope AND message.channel = 'lounge' AND message.participant_id IS NOT NULL
             UNION
             SELECT message.participant_id FROM online_table t
             JOIN online_message message ON message.scope = 'table:' || t.id::text
             WHERE t.scope = :scope AND message.channel = 'lounge' AND message.participant_id IS NOT NULL
             UNION
             SELECT seat.participant_id FROM online_table_seat seat
             JOIN online_table t ON t.id = seat.table_id
             WHERE t.scope = :scope AND seat.participant_id IS NOT NULL",
            ['scope' => strtolower($scope)],
        );

        return array_map(strtolower(...), $ids);
    }
}
