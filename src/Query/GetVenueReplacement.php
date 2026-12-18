<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\VenueReplacement;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;

/**
 * "I'm playing instead of …" seen from the other side (docs/features/online-competitions/venue.md §3): a participant who
 * gave away every round with online timing they had has no place left - the rule of VenueAttendanceRow::isReplaced(). Their
 * next check-in is the host's decision (CheckInToVenueHandler, GetVenueNameCandidates), and their page at the venue says
 * who plays instead of them.
 */
readonly final class GetVenueReplacement
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    /**
     * Boolean SQL: the participant `$participantId` (an SQL expression) gave every round away. The round stays with the
     * substitute when their check-in is taken back.
     */
    public static function sqlIsReplaced(string $participantId): string
    {
        $substituted = self::substitutedStatuses();

        return <<<SQL
(
    EXISTS (
        SELECT 1
        FROM online_check_in_request given
        INNER JOIN competition_participant taker ON taker.id = given.participant_id AND taker.deleted_at IS NULL
        WHERE given.replaces_id = {$participantId} AND given.status IN ({$substituted})
    )
    AND NOT EXISTS (
        SELECT 1
        FROM competition_participant_round kept
        INNER JOIN online_round kept_online ON kept_online.round_id = kept.round_id
        WHERE kept.participant_id = {$participantId}
    )
)
SQL;
    }

    /**
     * The statuses of an "instead of" check-in that moved rounds
     */
    public static function substitutedStatuses(): string
    {
        return "'" . VenueCheckInStatus::Accepted->value . "', '" . VenueCheckInStatus::TakenBack->value . "'";
    }

    public function isReplaced(string $participantId): bool
    {
        return Uuid::isValid($participantId)
            && (bool) $this->database->fetchOne('SELECT ' . self::sqlIsReplaced('CAST(:participantId AS uuid)'), ['participantId' => strtolower($participantId)]);
    }

    /**
     * For the replaced participant themselves - null while they have a round of their own
     */
    public function of(string $participantId): null|VenueReplacement
    {
        if ($this->isReplaced($participantId) === false) {
            return null;
        }

        $substituted = self::substitutedStatuses();
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT DISTINCT substitute.id, substitute.name, substitute.player_id, COALESCE({$this->privateProfileAccess->sqlIsPrivate('player')}, false) AS is_private
FROM online_check_in_request request
INNER JOIN competition_participant substitute ON substitute.id = request.participant_id AND substitute.deleted_at IS NULL
LEFT JOIN player ON player.id = substitute.player_id
WHERE request.replaces_id = :participantId AND request.status IN ({$substituted})
ORDER BY substitute.name, substitute.id
SQL,
            ['participantId' => strtolower($participantId)],
        );
        $names = [];

        foreach ($rows as $row) {
            /** @var array{id: string, name: string, player_id: null|string, is_private: bool} $row */
            if ((bool) $row['is_private'] || $this->hiddenPlayers->isHidden($row['player_id'])) {
                return new VenueReplacement(null);
            }

            $names[] = $row['name'];
        }

        return new VenueReplacement(implode(', ', $names));
    }
}
