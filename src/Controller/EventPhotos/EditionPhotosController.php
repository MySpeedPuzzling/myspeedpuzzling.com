<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\CompetitionReference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The Photos page of a series edition (docs/features/galleries.md §6.1)
 */
final class EditionPhotosController extends AbstractEventPhotosPageController
{
    public function __construct(
        readonly private CompetitionRepository $competitionRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/serie/{seriesSlug}/{editionSlug}/fotky',
            'en' => '/en/series/{seriesSlug}/{editionSlug}/photos',
            'es' => '/es/series/{seriesSlug}/{editionSlug}/fotos',
            'ja' => '/ja/series/{seriesSlug}/{editionSlug}/写真',
            'fr' => '/fr/series/{seriesSlug}/{editionSlug}/photos',
            'de' => '/de/series/{seriesSlug}/{editionSlug}/fotos',
        ],
        name: 'edition_photos',
        methods: ['GET'],
    )]
    public function __invoke(string $seriesSlug, string $editionSlug, Request $request): Response
    {
        $this->assertEnabled();

        $competition = $this->competitionRepository->getBySeriesAndEditionSlug($seriesSlug, $editionSlug);
        $isTeam = $this->isTeam($competition);
        $this->assertVisible($competition, $isTeam);

        $series = $competition->series;
        assert($series !== null);

        return $this->renderPhotos(
            competition: $competition,
            reference: new CompetitionReference(name: $competition->name, slug: $editionSlug, seriesName: $series->name, seriesSlug: $seriesSlug),
            isTeam: $isTeam,
            route: 'edition_photos',
            routeParameters: ['seriesSlug' => $seriesSlug, 'editionSlug' => $editionSlug],
            eventUrl: $this->generateUrl('edition_detail', ['seriesSlug' => $seriesSlug, 'editionSlug' => $editionSlug]),
            series: ['name' => $series->name, 'url' => $this->generateUrl('competition_series_detail', ['slug' => $seriesSlug])],
            request: $request,
        );
    }
}
