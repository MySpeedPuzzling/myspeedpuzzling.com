<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Results\VenueFormPlacements;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;

/**
 * Whose check-in form put one participant of an event into a pair or team (VenueFormPlacements) - for the handlers, under
 * the event's lock. The attendance view and the people's own pages read it from the check-ins they load anyway.
 *
 * @phpstan-import-type CameWith from OnlineCheckInRequest
 */
readonly final class GetVenueFormPlacements
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * For VenueFormPlacements::isMadeByAForm()
     */
    public function ofParticipant(string $competitionId, string $participantId): VenueFormPlacements
    {
        return $this->naming($competitionId, $participantId, [['participants' => [['id' => strtolower($participantId)]]]]);
    }

    /**
     * For VenueFormPlacements::whoPutTogether()
     */
    public function ofTeam(string $competitionId, string $teamId): VenueFormPlacements
    {
        return $this->naming($competitionId, $teamId, [['team' => strtolower($teamId)]]);
    }

    /**
     * @param list<array<string, mixed>> $cameWith what an entry of the check-in's record holds
     */
    private function naming(string $competitionId, string $id, array $cameWith): VenueFormPlacements
    {
        if (Uuid::isValid($competitionId) === false || Uuid::isValid($id) === false) {
            return VenueFormPlacements::from([]);
        }

        /** @var list<array{participant_id: string, name: string, came_with: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            'SELECT request.participant_id, person.name, request.came_with
             FROM online_check_in_request request
             INNER JOIN competition_participant person ON person.id = request.participant_id
             WHERE request.competition_id = :competition
                AND request.status IN (:in)
                AND request.came_with @> CAST(:named AS jsonb)
             ORDER BY request.created_at, request.id',
            [
                'competition' => strtolower($competitionId),
                'named' => json_encode($cameWith, JSON_THROW_ON_ERROR),
                'in' => [VenueCheckInStatus::Admitted->value, VenueCheckInStatus::Accepted->value],
            ],
            ['in' => ArrayParameterType::STRING],
        );

        return VenueFormPlacements::from(array_map(self::checkIn(...), $rows));
    }

    /**
     * @param array{participant_id: string, name: string, came_with: string, ...} $row
     *
     * @return array{participantId: string, name: string, cameWith: list<CameWith>}
     */
    public static function checkIn(array $row): array
    {
        /** @var list<CameWith> $cameWith */
        $cameWith = json_decode($row['came_with'], true, flags: JSON_THROW_ON_ERROR);

        return ['participantId' => $row['participant_id'], 'name' => $row['name'], 'cameWith' => $cameWith];
    }
}
