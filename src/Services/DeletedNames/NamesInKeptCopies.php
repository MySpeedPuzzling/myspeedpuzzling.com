<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\DeletedNames;

use Doctrine\DBAL\Connection;
use Nette\Utils\Json;

/**
 * Copies of results kept as JSON (an undo, a duplicate, a deleted result, the feed, a year's recap) hold the partners'
 * names as they were. When a partner's name is deleted for good, it goes from them too.
 */
readonly final class NamesInKeptCopies
{
    /** table => its JSON columns with the partners of a result */
    public const array COPIES = [
        'solving_time_graveyard' => ['snapshot'],
        'result_auto_removal' => ['snapshot'],
        'result_duplicate_case' => ['snapshot'],
        'suspicious_time_decision' => ['snapshot'],
        'hidden_result' => ['payload'],
        'feed_event' => ['facts'],
        'player_year_recap' => ['payload'],
        'year_recap_community' => ['payload'],
    ];

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * A genuine bulk: the copies are other people's rows, found by the text in them, and nothing else of them changes.
     *
     * @param list<string> $names as they were written
     */
    public function replace(array $names, string $deletedName): void
    {
        foreach (self::COPIES as $table => $columns) {
            foreach ($columns as $column) {
                foreach ($names as $name) {
                    // Whole values only. A `json` column keeps the escapes it was written with, a `jsonb` one has none
                    foreach (array_unique([Json::encode($name), Json::encode($name, asciiSafe: true)]) as $written) {
                        $this->database->executeStatement(
                            "UPDATE {$table} SET {$column} = CAST(replace({$column}::text, :written, :deleted) AS jsonb) WHERE strpos({$column}::text, :written) > 0",
                            ['written' => $written, 'deleted' => Json::encode($deletedName)],
                        );
                    }
                }
            }
        }
    }
}
