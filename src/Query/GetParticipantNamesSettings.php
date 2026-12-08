<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Value\ParticipantNameOrder;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;

/**
 * The organiser's "Names in public results" page (docs/features/competitions-management/participant-names-privacy.md):
 * the stored choice, whether the event has a date ("after the event" needs one) and every participant's name for the
 * preview - one statement.
 */
readonly final class GetParticipantNamesSettings
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array{shown: null|ParticipantNamesShown, order: null|ParticipantNameOrder, dated: bool, names: list<string>}
     *
     * @throws CompetitionNotFound
     */
    public function of(string $competitionId): array
    {
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    c.participant_names,
    c.participant_name_order,
    COALESCE(c.date_to, c.date_from) IS NOT NULL AS dated,
    (
        SELECT COALESCE(json_agg(cp.name ORDER BY cp.name), '[]')
        FROM competition_participant cp
        WHERE cp.competition_id = c.id AND cp.deleted_at IS NULL
    ) AS names
FROM competition c
WHERE c.id = :competitionId
SQL,
            ['competitionId' => $competitionId],
        );

        if ($row === false) {
            throw new CompetitionNotFound();
        }

        /** @var array{participant_names: null|string, participant_name_order: null|string, dated: bool, names: string} $row */
        /** @var list<string> $names */
        $names = json_decode($row['names'], true, flags: JSON_THROW_ON_ERROR);

        return [
            'shown' => ParticipantNamesShown::tryFrom($row['participant_names'] ?? ''),
            'order' => ParticipantNameOrder::tryFrom($row['participant_name_order'] ?? ''),
            'dated' => $row['dated'],
            'names' => $names,
        ];
    }
}
