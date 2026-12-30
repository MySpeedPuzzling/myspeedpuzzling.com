<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\GuestLinkRequestNotFound;
use SpeedPuzzling\Web\Results\GuestLinkRequestDetail;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\GuestLinkAskedBy;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

readonly final class GetGuestLinkRequests
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private GetGuestClaims $getGuestClaims,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * The question as whoever answers it sees it - the player the member asked, or the member the player asked
     * (docs/features/pairs-and-teams/guest-claims.md). The two are no strangers to each other - one says they puzzled
     * with the other - so the asker is named as they are, like the sender of a message.
     *
     * @throws GuestLinkRequestNotFound also for anybody but whoever answers it - the asker included
     */
    public function forAnswerer(string $requestId, string $playerId): GuestLinkRequestDetail
    {
        if (Uuid::isValid($requestId) === false) {
            throw new GuestLinkRequestNotFound();
        }

        // A player blocked after they asked: the question is gone with everything else of theirs
        $askerNotHidden = $this->hiddenPlayers->sqlExclude('asker.id');
        $askerIsPrivate = $this->privateProfileAccess->sqlIsPrivate('asker');

        /** @var array{id: string, asked_by: string, requester_id: string, target_id: string, asker_id: string, asker_name: null|string, asker_code: string, asker_is_private: bool, guest_key: string, guest_name: string, requested_at: string, resolved_at: null|string, accepted: null|bool}|false $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT request.id, request.asked_by, request.requester_id, request.target_id,
       asker.id AS asker_id, asker.name AS asker_name, asker.code AS asker_code, {$askerIsPrivate} AS asker_is_private,
       request.guest_key, request.guest_name, request.requested_at, request.resolved_at, request.accepted
FROM guest_link_request request
INNER JOIN player asker ON asker.id = CASE WHEN request.asked_by = 'guest' THEN request.target_id ELSE request.requester_id END
WHERE request.id = :id
    AND ((request.asked_by = 'guest' AND request.requester_id = :playerId) OR (request.asked_by <> 'guest' AND request.target_id = :playerId))
    {$askerNotHidden}
SQL,
            ['id' => $requestId, 'playerId' => $playerId],
        );

        if ($row === false) {
            throw new GuestLinkRequestNotFound();
        }

        $askedBy = GuestLinkAskedBy::from($row['asked_by']);
        $pending = $row['resolved_at'] === null;

        return new GuestLinkRequestDetail(
            requestId: $row['id'],
            askedBy: $askedBy,
            askerId: $row['asker_id'],
            askerLabel: PlayerDisplayName::of($row['asker_name'], $row['asker_code']),
            isAskerPrivate: $row['asker_is_private'],
            guestName: $row['guest_name'],
            pending: $pending,
            accepted: $row['accepted'],
            results: $this->getGuestClaims->resultsWithGuest($row['requester_id'], $row['guest_key'], withUnverified: true),
            // Exactly what a yes would remove: a claim only the copies there when the player asked
            doubles: $pending
                ? $this->getGuestClaims->doubles(
                    $row['requester_id'],
                    $row['guest_key'],
                    $row['target_id'],
                    $askedBy === GuestLinkAskedBy::Guest ? new DateTimeImmutable($row['requested_at']) : null,
                )
                : [],
        );
    }

    /**
     * Guests the player has an open question about: guest key => who was asked (their player code -
     * what the player typed themselves).
     *
     * @return array<string, string>
     */
    public function pendingOf(string $requesterPlayerId): array
    {
        $targetNotHidden = $this->hiddenPlayers->sqlExclude('target.id');

        /** @var array<string, string> $pending */
        $pending = $this->database->fetchAllKeyValue(
            <<<SQL
SELECT request.guest_key, UPPER(target.code)
FROM guest_link_request request
INNER JOIN player target ON target.id = request.target_id
WHERE request.requester_id = :playerId AND request.asked_by = 'member' AND request.resolved_at IS NULL{$targetNotHidden}
SQL,
            ['playerId' => $requesterPlayerId],
        );

        return $pending;
    }
}
