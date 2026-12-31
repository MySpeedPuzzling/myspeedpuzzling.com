<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\DeletedNames;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Copies of results kept as JSON (a deleted result, an undo, a result that waits) hold the partners' names as they were.
 * When a partner's name is deleted for good, it goes from them too - only from the guests in them: a player with an account
 * may have the very same name, and it is theirs.
 *
 * Not here on purpose: result_duplicate_case.snapshot names accounts only (DuplicateCandidate::snapshot()), and the feed, the
 * year's recap and suspicious_time_decision keep no name of a person.
 */
readonly final class NamesInKeptCopies
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * A genuine bulk: the copies are other people's rows, found by the name in them, and nothing else of them changes.
     *
     * @param list<string> $names as they were written
     */
    public function replace(array $names, string $deletedName): void
    {
        // PuzzlersGroupDoctrineType: a guest is somebody without a player_id
        foreach (['solving_time_graveyard', 'result_auto_removal'] as $table) {
            $this->database->executeStatement(<<<SQL
UPDATE {$table} SET snapshot = jsonb_set(snapshot::jsonb, '{team,puzzlers}', (
    SELECT jsonb_agg(
        CASE WHEN person->>'player_id' IS NULL AND person->>'player_name' IN (:names)
            THEN jsonb_set(person, '{player_name}', to_jsonb(CAST(:deleted AS TEXT))) ELSE person END
        ORDER BY position
    )
    FROM jsonb_array_elements(snapshot::jsonb #> '{team,puzzlers}') WITH ORDINALITY AS people(person, position)
))
WHERE EXISTS (
    SELECT 1 FROM jsonb_array_elements(snapshot::jsonb #> '{team,puzzlers}') AS people(person)
    WHERE person->>'player_id' IS NULL AND person->>'player_name' IN (:names)
)
SQL, ['names' => $names, 'deleted' => $deletedName], ['names' => ArrayParameterType::STRING]);
        }

        // HiddenResultPayload::$groupPlayers: a player is "#code", everything else is a name somebody typed
        $this->database->executeStatement(<<<SQL
UPDATE hidden_result SET payload = jsonb_set(payload, '{group_players}', (
    SELECT jsonb_agg(CASE WHEN written IN (:names) THEN CAST(:deleted AS TEXT) ELSE written END ORDER BY position)
    FROM jsonb_array_elements_text(payload->'group_players') WITH ORDINALITY AS people(written, position)
))
WHERE EXISTS (
    SELECT 1 FROM jsonb_array_elements_text(payload->'group_players') AS people(written) WHERE written IN (:names)
)
SQL, ['names' => $names, 'deleted' => $deletedName], ['names' => ArrayParameterType::STRING]);
    }
}
