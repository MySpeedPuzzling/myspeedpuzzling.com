<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * Whose MySpeedPuzzling codes these are, many at once - only the ids, nothing of the players.
 */
readonly final class GetPlayerIdsOfCodes
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $codes
     *
     * @return array<string, string> code in capitals => player id; an unknown code is left out
     */
    public function of(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        /** @var array<string, string> $ids */
        $ids = $this->database->fetchAllKeyValue(
            'SELECT UPPER(code), LOWER(id::text) FROM player WHERE LOWER(code) IN (SELECT jsonb_array_elements_text(CAST(:codes AS jsonb)))',
            // One parameter, however long the list is
            ['codes' => json_encode(array_values(array_unique(array_map(strtolower(...), $codes))), JSON_THROW_ON_ERROR)],
        );

        return $ids;
    }
}
