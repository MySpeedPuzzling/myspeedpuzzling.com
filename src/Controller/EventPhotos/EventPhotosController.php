<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Value\EventPhotosView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The Photos page of a one-time event (docs/features/galleries.md §6.1); an edition's lives under its series - its old
 * address here answers 301 there, after the draft check (the redirect would tell a draft's series URL).
 */
final class EventPhotosController extends AbstractEventPhotosPageController
{
    public function __construct(
        readonly private CompetitionRepository $competitionRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/eventy/{slug}/fotky',
            'en' => '/en/events/{slug}/photos',
            'es' => '/es/eventos/{slug}/fotos',
            'ja' => '/ja/イベント/{slug}/写真',
            'fr' => '/fr/evenements/{slug}/photos',
            'de' => '/de/veranstaltungen/{slug}/fotos',
        ],
        name: 'event_photos',
        methods: ['GET'],
    )]
    public function __invoke(string $slug, Request $request): Response
    {
        $this->assertEnabled();

        $competition = $this->competitionRepository->getBySlug($slug);
        $isTeam = $this->isTeam($competition);
        $this->assertVisible($competition, $isTeam);

        if ($competition->series !== null && $competition->series->slug !== null && $competition->slug !== null) {
            // Only the page's own parameters go along, the route's last: a crafted `?seriesSlug=` / `?_locale=` never
            // moves the redirect elsewhere nor breaks it into a 500
            $view = $request->query->get('view');
            $page = $request->query->get('page');
            $query = [
                ...(is_string($view) && EventPhotosView::tryFrom($view) !== null ? ['view' => $view] : []),
                ...(is_string($page) && ctype_digit($page) ? ['page' => $page] : []),
            ];

            return $this->redirectToRoute('edition_photos', [
                ...$query,
                'seriesSlug' => $competition->series->slug,
                'editionSlug' => $competition->slug,
            ], Response::HTTP_MOVED_PERMANENTLY);
        }

        return $this->renderPhotos(
            competition: $competition,
            reference: new CompetitionReference(name: $competition->name, slug: $slug),
            isTeam: $isTeam,
            route: 'event_photos',
            routeParameters: ['slug' => $slug],
            eventUrl: $this->generateUrl('event_detail', ['slug' => $slug]),
            series: null,
            request: $request,
        );
    }
}
