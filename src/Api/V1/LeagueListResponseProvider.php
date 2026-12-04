<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetApiLeagueList;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * GET /api/v1/leagues (docs/features/api/README.md "Leagues") - the published leagues of publicly visible homes.
 * Events are public: any authenticated token, no scope, no membership gate. One statement.
 *
 * @implements ProviderInterface<LeagueListResponse>
 */
final readonly class LeagueListResponseProvider implements ProviderInterface
{
    public function __construct(
        private GetApiLeagueList $getApiLeagueList,
        private RequestStack $requestStack,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): LeagueListResponse
    {
        $request = $this->requestStack->getCurrentRequest();

        $leagues = array_map(
            static fn (array $row): LeagueListItemResponse => new LeagueListItemResponse(
                id: $row['id'],
                name: $row['name'],
                slug: $row['slug'],
                category: $row['category'],
                description: $row['description'],
                home: new LeagueHomeResponse(
                    kind: $row['home_kind'],
                    id: $row['home_id'],
                    name: $row['home_name'],
                    slug: $row['home_slug'],
                    organizationName: $row['home_organization_name'],
                ),
            ),
            $this->getApiLeagueList->published(self::id($request?->query->get('series'), 'series'), self::id($request?->query->get('organization'), 'organization')),
        );

        return new LeagueListResponse(count: count($leagues), leagues: $leagues);
    }

    private static function id(mixed $value, string $name): null|string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value) || !Uuid::isValid($value)) {
            throw new BadRequestHttpException(sprintf('"%s" must be an id.', $name));
        }

        return strtolower($value);
    }
}
