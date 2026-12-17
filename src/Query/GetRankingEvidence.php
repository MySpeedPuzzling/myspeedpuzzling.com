<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEvidence;

/**
 * What the organiser's own lists say about the person behind each line of a ranking - read for RankingWhoIsWho alone.
 * **Never hand it to a page, an API or a log:** it holds the participants' e-mails and tickets, which only the event's
 * organisers may see (BlocklistQueryCoverageTest and PrivateProfileQueryCoverageTest name it for that).
 */
readonly final class GetRankingEvidence
{
    // The organiser's own reference of a person. "12" is a number at the door, the same for somebody else at every event
    private const int TICKET_MIN_LENGTH = 6;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Of every entry of these rounds whose participant is still on the list - by round, so a ranking of any size asks with a
     * few parameters, and for lines that are only being made too.
     *
     * @param list<string> $roundIds
     *
     * @return array<string, RankingEvidence> entry id => evidence; none = the participant was removed
     */
    public function ofRounds(array $roundIds): array
    {
        if ($roundIds === []) {
            return [];
        }

        /** @var list<array{entry_id: string, participant_id: string, name: string, country: null|string, email: null|string, external_id: null|string, player_id: null|string, competition_id: string, event_name: string, starts_at: string, minutes_limit: null|int, start_time_known: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT e.id AS entry_id, cp.id AS participant_id, cp.name, cp.country, cp.email, cp.external_id, cp.player_id, cr.competition_id, c.name AS event_name, cr.starts_at, cr.minutes_limit, cr.start_time_known
FROM competition_participant_round e
INNER JOIN competition_participant cp ON cp.id = e.participant_id
INNER JOIN competition_round cr ON cr.id = e.round_id
INNER JOIN competition c ON c.id = cr.competition_id
WHERE e.round_id IN (:ids) AND cp.deleted_at IS NULL
SQL, ['ids' => $roundIds], ['ids' => ArrayParameterType::STRING]);

        $evidence = [];

        foreach ($rows as $row) {
            $from = $row['start_time_known'] && $row['minutes_limit'] !== null ? (new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC')))->getTimestamp() : null;
            $ticket = trim((string) $row['external_id']);
            $evidence[strtolower($row['entry_id'])] = new RankingEvidence(
                key: strtolower($row['entry_id']),
                scope: 'p:' . strtolower($row['participant_id']),
                name: $row['name'],
                nameKey: ParticipantNameKey::of($row['name']),
                eventKey: 'c:' . strtolower($row['competition_id']),
                playerId: $row['player_id'] !== null ? strtolower($row['player_id']) : null,
                country: CountryCode::fromCode($row['country'])?->name,
                email: $row['email'] !== null && $row['email'] !== '' ? mb_strtolower($row['email']) : null,
                ticket: mb_strlen($ticket) >= self::TICKET_MIN_LENGTH ? mb_strtolower($ticket) : null,
                from: $from,
                until: $from !== null ? $from + $row['minutes_limit'] * 60 : null,
                day: substr($row['starts_at'], 0, 10),
                eventName: $row['event_name'],
            );
        }

        return $evidence;
    }
}
