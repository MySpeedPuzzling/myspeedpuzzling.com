<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Exceptions\InternalApiInvalidInput;
use SpeedPuzzling\Web\Query\GetInternalApiLeagues;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Every league (docs/features/internal-api.md "Leagues") - unpublished ones and those of hidden homes too, by name;
 * `?series=` / `?organization=` = of that home only.
 */
final class ListLeaguesController extends AbstractController
{
    public function __construct(
        private readonly GetInternalApiLeagues $getInternalApiLeagues,
    ) {
    }

    #[Route(path: '/internal-api/leagues', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $input = new InternalApiInput(array_filter([
            'series' => $request->query->get('series'),
            'organization' => $request->query->get('organization'),
        ], static fn (mixed $value): bool => $value !== null && $value !== ''), ['series', 'organization']);
        $seriesId = $input->id('series');
        $organizationId = $input->id('organization');
        $input->throwIfInvalid();

        return new JsonResponse(['leagues' => $this->getInternalApiLeagues->all($seriesId, $organizationId)]);
    }
}
