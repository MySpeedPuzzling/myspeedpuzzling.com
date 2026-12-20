<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetVenueCheckInsWaiting;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "2 people are waiting at check-in" (docs/features/online-competitions/venue.md §3) - the line of the control room and the
 * event's Overview, asked again on the Check-ins page's signal (online_venue_waiting_controller.js). A number in words,
 * never a name. Hosts only, never cached.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineVenueWaitingController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly GetVenueCheckInsWaiting $getVenueCheckInsWaiting,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/cekaji-u-prichodu',
            'en' => '/en/online-competitions/{competitionId}/waiting-at-check-in',
            'es' => '/es/online-competitions/{competitionId}/waiting-at-check-in',
            'ja' => '/ja/online-competitions/{competitionId}/waiting-at-check-in',
            'fr' => '/fr/online-competitions/{competitionId}/waiting-at-check-in',
            'de' => '/de/online-competitions/{competitionId}/waiting-at-check-in',
        ],
        name: 'online_venue_waiting',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId): Response
    {
        // Loaded before the access check: a missing event is 404, not 403
        $this->competitionRepository->get($competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $count = $this->getVenueCheckInsWaiting->ofCompetition($competitionId) ?? throw $this->createNotFoundException();

        $response = $this->render('online_venue/_waiting_now.html.twig', ['count' => $count]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
