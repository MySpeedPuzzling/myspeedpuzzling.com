<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\StopwatchPersonOnList;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * The people of a stopwatch, for its owner. They put everybody on the list themselves, so a later block takes nobody off it, as
 * in the form of a result
 */
readonly final class GetStopwatchPeople
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    /**
     * @return list<StopwatchPersonOnList>
     */
    public function ofStopwatch(string $stopwatchId): array
    {
        return $this->ofStopwatches([$stopwatchId])[$stopwatchId] ?? [];
    }

    /**
     * Everybody of it but one, who saves its result: with one clock on several phones that may be somebody else than the owner. Who joined
     * has put nobody on the list, and no page names to them whom they blocked or a private player. A result without these would be wrong,
     * three people as a pair, so then it is the owner's to save: the one place that knows it, for the stopwatch's page and the add form
     *
     * @return null|list<string> "#CODE" or the name of a guest, as the add form reads them. The owner first. Null: somebody would be
     *                           missing, and it is not said who or why
     */
    public function groupWithout(string $stopwatchId, string $playerId): null|array
    {
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');
        $notHidden = $this->hiddenPlayers->sqlExclude('person.player_id');

        /** @var list<array{value: string, is_named: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT '#' || upper(owner.code) AS value, true AS is_named, -1 AS position
FROM stopwatch
INNER JOIN player owner ON owner.id = stopwatch.player_id
WHERE stopwatch.id = :stopwatchId AND owner.id <> :playerId
UNION ALL
SELECT
    COALESCE('#' || upper(player.code), person.guest_name),
    stopwatch.player_id = :playerId OR (COALESCE({$isPrivate}, false) = false{$notHidden}),
    person.position
FROM stopwatch_person person
INNER JOIN stopwatch ON stopwatch.id = person.stopwatch_id
LEFT JOIN player ON player.id = person.player_id
WHERE person.stopwatch_id = :stopwatchId
    AND person.gone_at IS NULL
    AND person.player_id IS DISTINCT FROM :playerId
ORDER BY position
SQL,
            ['stopwatchId' => $stopwatchId, 'playerId' => $playerId],
        );

        return array_all($rows, static fn (array $row): bool => $row['is_named']) ? array_column($rows, 'value') : null;
    }

    /**
     * All of a shelf in one go
     *
     * @param list<string> $stopwatchIds
     * @return array<string, list<StopwatchPersonOnList>> by the stopwatch's id, one with nobody else is not there
     */
    public function ofStopwatches(array $stopwatchIds): array
    {
        if ($stopwatchIds === []) {
            return [];
        }

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    person.id AS person_id,
    person.stopwatch_id,
    person.guest_name,
    player.code AS player_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE player.id END AS player_id,
    CASE WHEN {$isPrivate} THEN NULL ELSE player.name END AS player_name,
    CASE WHEN {$isPrivate} THEN NULL ELSE player.country END AS player_country,
    CASE WHEN {$isPrivate} THEN NULL ELSE player.avatar END AS player_avatar,
    COALESCE({$isPrivate}, false) AS player_hidden
FROM stopwatch_person person
LEFT JOIN player ON player.id = person.player_id
WHERE person.stopwatch_id IN (:stopwatchIds)
    AND person.gone_at IS NULL
ORDER BY person.stopwatch_id, person.position
SQL,
            ['stopwatchIds' => $stopwatchIds],
            ['stopwatchIds' => ArrayParameterType::STRING],
        );

        $people = [];

        foreach ($rows as $row) {
            /** @var array{person_id: string, stopwatch_id: string, guest_name: null|string, player_code: null|string, player_id: null|string, player_name: null|string, player_country: null|string, player_avatar: null|string, player_hidden: bool} $row */
            $code = $row['player_code'];
            $guestName = $row['guest_name'] ?? '';

            $people[$row['stopwatch_id']][] = new StopwatchPersonOnList(
                personId: $row['person_id'],
                value: $code !== null ? '#' . strtoupper($code) : $guestName,
                label: $code !== null ? PlayerDisplayName::of($row['player_name'], $code) : $guestName,
                playerId: $row['player_id'],
                countryCode: $row['player_country'],
                avatar: $row['player_avatar'],
                isGuest: $code === null,
                isHidden: $row['player_hidden'],
            );
        }

        return $people;
    }
}
