<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CompetitionToolkit;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetCompetitionDisplays;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventsForADisplay;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\CompetitionToolkitVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Use at another event" in a display's ⋯ (displays.md): the organiser's coming events, each with "Copy there", which
 * posts to UseDisplayFromAnotherEventController of that event.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class UseDisplayAtAnotherEventController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionDisplays $getCompetitionDisplays,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetEventsForADisplay $getEventsForADisplay,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/editor-obrazovky/{displayId}/jina-udalost',
            'en' => '/en/display-editor/{displayId}/another-event',
            'es' => '/es/display-editor/{displayId}/another-event',
            'ja' => '/ja/display-editor/{displayId}/another-event',
            'fr' => '/fr/display-editor/{displayId}/another-event',
            'de' => '/de/display-editor/{displayId}/another-event',
        ],
        name: 'competition_display_to_event',
        requirements: ['displayId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $displayId): Response
    {
        $display = $this->getCompetitionDisplays->byId($displayId);
        $this->denyAccessUnlessGranted(CompetitionToolkitVoter::COMPETITION_TOOLKIT_MANAGE, $display->competitionId);
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        $response = $this->render('competition_toolkit/display_at_another_event.html.twig', [
            'competition' => $this->getCompetitionEvents->byId($display->competitionId),
            'display' => $display,
            // Set before a refusal (the chosen event got full meanwhile)
            'live' => $request->query->getBoolean('live'),
            'events' => $playerId === null ? [] : $this->getEventsForADisplay->besides($display->competitionId, $playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS)),
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
