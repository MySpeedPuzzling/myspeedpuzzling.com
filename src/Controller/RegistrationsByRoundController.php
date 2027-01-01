<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\RegistrationRound;
use SpeedPuzzling\Web\Results\RoundPlacesToGive;
use SpeedPuzzling\Web\Results\WholeTeamLine;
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
        private readonly CountCompetitionRegistrations $countCompetitionRegistrations,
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
            ? $this->overview($competition, $rounds)
            : $this->round($competition, $rounds[strtolower($roundId)] ?? throw $this->createNotFoundException());
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @param array<string, RegistrationRound> $rounds
     */
    private function overview(CompetitionEvent $competition, array $rounds): Response
    {
        $counts = $this->countCompetitionRegistrations->of($competition->id);
        $paid = $placeToGive = [];

        foreach ($this->getRoundRegistrations->ofCompetition($competition->id) as $person) {
            foreach ($person->rounds as $roundId => $registrant) {
                if ($registrant->isPaid()) {
                    // A pair or team registered as a whole is paid once
                    $paid[$roundId][$registrant->team->teamId ?? $registrant->participantId] = true;
                } elseif ($registrant->isWaiting() && new RoundPlacesToGive($rounds[$roundId], $counts, $competition->capacity)->hasOneFor($registrant)) {
                    $placeToGive[$roundId] = $roundId;
                }
            }
        }

        return $this->render('registrations_by_round.html.twig', [
            'competition' => $competition,
            'rounds' => array_values($rounds),
            'paid' => array_map(count(...), $paid),
            'place_to_give' => $placeToGive,
        ]);
    }

    private function round(CompetitionEvent $competition, RegistrationRound $round): Response
    {
        $people = $this->getRoundRegistrations->ofRound($competition->id, $round->id);

        return $this->render('round_registrations.html.twig', [
            'competition' => $competition,
            'round' => $round,
            'people' => $people,
            'lines' => $round->registersWholeTeams() ? WholeTeamLine::of($people) : [],
            'to_give' => new RoundPlacesToGive($round, $this->countCompetitionRegistrations->of($competition->id), $competition->capacity),
            'csrf_id' => ManageRoundRegistrationController::CSRF_PREFIX . $competition->id,
        ]);
    }
}
