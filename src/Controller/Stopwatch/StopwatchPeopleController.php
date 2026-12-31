<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StopwatchPeopleWindow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Who is solving": the people of a stopwatch
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class StopwatchPeopleController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly StopwatchPeopleWindow $window,
    ) {
    }

    #[Route(
        path: '/{_locale}/stopwatch-people/{stopwatchId}',
        name: 'stopwatch_people',
        requirements: ['stopwatchId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET'],
    )]
    public function __invoke(string $stopwatchId, Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw new StopwatchNotFound();
        $this->window->assertCanChangePeople($stopwatchId, $player);

        return $this->window->people($request, $player, $stopwatchId);
    }
}
