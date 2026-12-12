<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\GroupModelParameters;

/**
 * The pair/team model's stored fit (group_prediction_fit) of one version, as GroupModelParameters - for readers that
 * need only its parameters, not the line-ups' state: Insights' best results together measure against its coordination
 * c (docs/features/pair-team-predictions/README.md "As built (step 6)"). Aggregates only. One statement.
 */
readonly final class GetGroupModelParameters
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function ofVersion(int $modelVersion): null|GroupModelParameters
    {
        $json = $this->connection->fetchOne(
            'SELECT CAST(parameters AS text) FROM group_prediction_fit WHERE model_version = :version',
            ['version' => $modelVersion],
        );

        if (!is_string($json)) {
            return null;
        }

        /** @var array<mixed> $fit */
        $fit = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $parameters = GroupModelParameters::fromArray($fit);

        return $parameters->modelVersion === $modelVersion ? $parameters : null;
    }
}
