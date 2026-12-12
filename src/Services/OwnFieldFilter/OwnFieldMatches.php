<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OwnFieldFilter;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetOwnFieldMatches;
use SpeedPuzzling\Web\Services\CustomFields\CustomValuesWriteFailure;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFilterField;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;

/**
 * What the profile's puzzle list and the statistics need to filter by the owner's own fields
 * (docs/features/own-field-filters.md F1): the ids of the results the filter keeps and the counts per value.
 *
 * **Whose: the signed-in player's, resolved here** - there is no player id to pass, so the profile owner's values can
 * not be asked for by a visitor's page; the pages call it only when the signed-in player is the page's player. A guest
 * gets nothing. Reading never fails a page: anything going wrong keeps every result and counts nothing.
 */
readonly final class OwnFieldMatches
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetOwnFieldMatches $getOwnFieldMatches,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return null|array<string, true> result id => true; null = no filter (none asked for, or it could not be read)
     */
    public function resultsOfSignedInViewer(OwnFieldFilterSql $ownFields): null|array
    {
        $signedIn = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if ($signedIn === null || $ownFields->conditions === []) {
            return null;
        }

        try {
            return $this->getOwnFieldMatches->resultIds($signedIn, $ownFields);
        } catch (\Throwable $exception) {
            // A driver's message can quote a bound value (a chosen choice): logged without it
            $this->logger->warning('Own fields could not filter the results - shown without the filter', [
                'exception' => CustomValuesWriteFailure::ofReadWithoutValues($exception),
            ]);

            return null;
        }
    }

    /**
     * @param list<OwnFilterField> $fields
     * @param list<string> $resultIds
     * @return array<string, array<string, int>>
     */
    public function countsOfSignedInViewer(OwnFieldFilterSql $ownFields, array $fields, array $resultIds): array
    {
        $signedIn = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if ($signedIn === null) {
            return [];
        }

        try {
            return $this->getOwnFieldMatches->counts($signedIn, $ownFields, $fields, $resultIds);
        } catch (\Throwable $exception) {
            $this->logger->warning('Own fields could not be counted - the section is left out', [
                'exception' => CustomValuesWriteFailure::ofReadWithoutValues($exception),
            ]);

            return [];
        }
    }
}
