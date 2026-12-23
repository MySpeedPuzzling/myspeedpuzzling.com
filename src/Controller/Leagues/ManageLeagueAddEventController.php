<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetManagedLeagues;
use SpeedPuzzling\Web\Results\LeagueManage\ManagedLeague;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Add these nights to my league" from an event (its ⋯ menu and the toolkit hub): the leagues the organiser may edit
 * (GetManagedLeagues - those holding a night of the event first), each leading to its "Add these nights" page, and
 * "New league" for the event (its series or organization preselected; an event in neither gets one first, #30).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueAddEventController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetManagedLeagues $getManagedLeagues,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pridat-do-ligy/{competitionId}',
            'en' => '/en/add-to-league/{competitionId}',
            'es' => '/es/add-to-league/{competitionId}',
            'ja' => '/ja/add-to-league/{competitionId}',
            'fr' => '/fr/add-to-league/{competitionId}',
            'de' => '/de/add-to-league/{competitionId}',
        ],
        name: 'league_add_event',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId): Response
    {
        $competitionId = strtolower($competitionId);
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        assert($playerId !== null);

        $leagues = $this->getManagedLeagues->forPlayer($playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS), competitionId: $competitionId, withManaged: true);
        $hasLeague = $leagues !== [];
        // A pairs night never counts for a solo league
        $leagues = array_values(array_filter($leagues, static fn (ManagedLeague $league): bool => $league->fitsEvent || $league->holdsEvent));
        usort($leagues, static fn (object $a, object $b): int => [$b->holdsEvent, $a->name] <=> [$a->holdsEvent, $b->name]);

        $response = $this->render('league_manage/add_event.html.twig', [
            'competition' => $competition,
            'leagues' => $leagues,
            'has_league' => $hasLeague,
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
