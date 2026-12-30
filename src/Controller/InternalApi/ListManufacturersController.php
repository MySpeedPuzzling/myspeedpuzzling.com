<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Query\GetAdminManufacturers;
use SpeedPuzzling\Web\Results\AdminManufacturer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Brands, approved or not, those with the most puzzles first - searched by name or slug (`q`) and narrowed to the ones
 * without or with a logo (`logo=missing` / `present`).
 */
final class ListManufacturersController extends AbstractController
{
    private const int DEFAULT_LIMIT = 25;

    private const int MAX_LIMIT = 100;

    private const array LOGO_FILTERS = ['all' => null, 'present' => true, 'missing' => false];

    public function __construct(
        private readonly GetAdminManufacturers $getAdminManufacturers,
    ) {
    }

    #[Route(
        path: '/internal-api/manufacturers',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        $limit = min(max($request->query->getInt('limit', self::DEFAULT_LIMIT), 1), self::MAX_LIMIT);
        $offset = max($request->query->getInt('offset'), 0);
        $search = $request->query->getString('q');
        $logo = $request->query->getString('logo', 'all');

        if (array_key_exists($logo, self::LOGO_FILTERS) === false) {
            throw new BadRequestHttpException(sprintf('"logo" must be one of: %s.', implode(', ', array_keys(self::LOGO_FILTERS))));
        }

        $withLogo = self::LOGO_FILTERS[$logo];

        return new JsonResponse([
            'total' => $this->getAdminManufacturers->count($search, $withLogo),
            'limit' => $limit,
            'offset' => $offset,
            'manufacturers' => array_map(
                static fn (AdminManufacturer $manufacturer): array => $manufacturer->toArray(),
                $this->getAdminManufacturers->search($search, $withLogo, $limit, $offset),
            ),
        ]);
    }
}
