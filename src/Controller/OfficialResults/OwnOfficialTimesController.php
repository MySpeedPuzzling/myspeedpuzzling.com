<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OfficialResults;

use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Results\SavedOfficialTimes;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\RoundResults\OfficialTimesSavedTogether;
use SpeedPuzzling\Web\Services\RoundResults\OwnOfficialTimes;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Your official times" of one event (docs/features/competitions-management/official-results.md): the signed-in player's
 * own published results, each with "Add to my profile", those that raise no question with a tick to be saved together
 * (AddOwnOfficialTimesController). The player is always the session's, never named in the address.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OwnOfficialTimesController extends AbstractController
{
    public function __construct(
        private readonly OwnOfficialTimes $ownOfficialTimes,
        private readonly OfficialTimesSavedTogether $officialTimesSavedTogether,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetCompetitionEvents $getCompetitionEvents,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/tvoje-oficialni-casy/{competitionId}',
            'en' => '/en/your-official-times/{competitionId}',
            'es' => '/es/tus-tiempos-oficiales/{competitionId}',
            'ja' => '/ja/your-official-times/{competitionId}',
            'fr' => '/fr/vos-temps-officiels/{competitionId}',
            'de' => '/de/deine-offiziellen-zeiten/{competitionId}',
        ],
        name: 'own_official_times',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return $this->redirectToRoute('my_profile');
        }

        $times = $this->ownOfficialTimes->ofCompetition(strtolower($competitionId), $profile->playerId) ?? throw new CompetitionNotFound();

        // The answer to "Add these 9 times", said once
        $saved = SavedOfficialTimes::fromArray($request->getSession()->remove(SavedOfficialTimes::SESSION_KEY . $times->event->id));
        $times = $times->with(
            // One that could not be saved a moment ago gets no tick again: the same tap would fail again
            $this->officialTimesSavedTogether->mark($times->times, $times->event->id, $profile->playerId, $profile->code, atLeast: 2, except: $saved->notAdded),
            $saved,
        );

        $reference = $this->getCompetitionEvents->referenceById($times->event->id);

        $response = $this->render('own_official_times/page.html.twig', [
            'times' => $times,
            'reference' => $reference,
            'results_url' => $this->generateUrl('player_results', ['playerId' => $profile->playerId, 'sort' => PlayerSolvedPuzzles::LATEST_FIRST]),
            'event_url' => $this->generateUrl($reference->routeName() ?? 'events', $reference->routeParameters()),
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
