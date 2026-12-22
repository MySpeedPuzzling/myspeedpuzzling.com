<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\RegistrationRound;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Registrations by round" (docs/features/competitions-management/registration.md "Per round"): places taken and people
 * waiting in every round, and with a round in the address its people. The event's maintainers only; names and payments -
 * never stored by a browser or a proxy. 404 while people do not choose their rounds.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class RegistrationsByRoundController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetRegistrationRounds $getRegistrationRounds,
        private readonly GetRoundRegistrations $getRoundRegistrations,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/registrace-do-kol/{competitionId}/{roundId}',
            'en' => '/en/registrations-by-round/{competitionId}/{roundId}',
            'es' => '/es/registrations-by-round/{competitionId}/{roundId}',
            'ja' => '/ja/registrations-by-round/{competitionId}/{roundId}',
            'fr' => '/fr/registrations-by-round/{competitionId}/{roundId}',
            'de' => '/de/registrations-by-round/{competitionId}/{roundId}',
        ],
        name: 'registrations_by_round',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT, 'roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        defaults: ['roundId' => null],
    )]
    public function __invoke(string $competitionId, null|string $roundId = null): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        if ($competition->registrationByRound === false) {
            throw $this->createNotFoundException();
        }

        $rounds = $this->getRegistrationRounds->ofCompetition($competitionId);
        $response = $roundId === null
            ? $this->render('registrations_by_round.html.twig', ['competition' => $competition, 'rounds' => array_values($rounds)])
            : $this->round($competition, $rounds[strtolower($roundId)] ?? throw $this->createNotFoundException());
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function round(CompetitionEvent $competition, RegistrationRound $round): Response
    {
        return $this->render('round_registrations.html.twig', [
            'competition' => $competition,
            'round' => $round,
            'people' => $this->getRoundRegistrations->ofRound($competition->id, $round->id),
            'csrf_id' => ManageRoundRegistrationController::CSRF_PREFIX . $competition->id,
        ]);
    }
}
