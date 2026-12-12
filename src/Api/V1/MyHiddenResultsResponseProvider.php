<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use SpeedPuzzling\Web\Query\GetHiddenResults;
use SpeedPuzzling\Web\Results\HiddenResultRow;
use SpeedPuzzling\Web\Security\ApiUser;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The website's "Hidden for now" block as API v1 answers it - the one query, its read rules (docs/features/hidden-results.md §4).
 *
 * @implements ProviderInterface<MyHiddenResultsResponse>
 */
final readonly class MyHiddenResultsResponseProvider implements ProviderInterface
{
    public function __construct(
        private Security $security,
        private GetHiddenResults $getHiddenResults,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): MyHiddenResultsResponse
    {
        $user = $this->security->getUser();
        assert($user instanceof ApiUser);

        $rows = array_map(
            static fn (HiddenResultRow $row): HiddenResultResponse => HiddenResultResponse::fromRow($row),
            $this->getHiddenResults->forPlayer($user->getPlayer()->id->toString()),
        );

        return new MyHiddenResultsResponse(count($rows), $rows);
    }
}
