<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetHiddenUntilRounds;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenUntilLabel;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "When an event starts" in the add form's "Don't show this result yet" (docs/features/hidden-results.md §4): the
 * rounds the player may pick, grouped by event - loaded only when the player opens that choice, never with the page
 * (PuzzleAddPageQueryBudgetTest).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class HiddenUntilRoundsController extends AbstractController
{
    public function __construct(
        readonly private GetHiddenUntilRounds $getHiddenUntilRounds,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private HiddenUntilLabel $hiddenUntilLabel,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/{_locale}/hidden-until-rounds.json',
        name: 'hidden_until_rounds',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $rounds = $profile !== null ? $this->getHiddenUntilRounds->forPlayer($profile->playerId, $this->clock->now()) : [];

        $events = [];
        $organises = false;

        foreach ($rounds as $round) {
            $organises = $organises || $round->organisedByPlayer;
            $events[$round->competitionId] ??= ['name' => $round->competitionName, 'rounds' => []];
            $events[$round->competitionId]['rounds'][] = [
                'id' => $round->roundId,
                'label' => $round->roundName . ' · ' . $this->hiddenUntilLabel->format($round->startsAt, $round->timezone),
                'startsAt' => $round->startsAt->format(DATE_ATOM),
                'organised' => $round->organisedByPlayer,
            ];
        }

        $response = new JsonResponse([
            'events' => array_values($events),
            'organises' => $organises,
        ]);

        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');

        return $response;
    }
}
