<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use SpeedPuzzling\Web\Services\Api\ManagedCompetitionAccess;
use SpeedPuzzling\Web\Services\Api\ManagedRoundsReader;

/**
 * @implements ProviderInterface<ManagedCompetitionRoundsResponse>
 */
final readonly class ManagedCompetitionRoundsResponseProvider implements ProviderInterface
{
    public function __construct(
        private ManagedCompetitionAccess $access,
        private ManagedRoundsReader $reader,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ManagedCompetitionRoundsResponse
    {
        /** @var string $competitionId */
        $competitionId = $uriVariables['competitionId'];

        // First, before anything is read - 404 for anybody who does not organise it
        $this->access->assertManages($competitionId);
        $competitionId = strtolower($competitionId);

        return new ManagedCompetitionRoundsResponse($competitionId, $this->reader->ofCompetition($competitionId));
    }
}
