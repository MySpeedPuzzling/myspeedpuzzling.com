<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\RegistrationRound;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Event-day check-in of an event that manages registration (docs/features/competitions-management/registration.md) -
 * the event's maintainers only, and only while registration is managed (a 404 otherwise). Names and payment states of
 * the participants: never indexed, never stored by a browser or a proxy.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CompetitionCheckInController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly GetRegistrationRounds $getRegistrationRounds,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/prezence-udalosti/{competitionId}',
            'en' => '/en/event-check-in/{competitionId}',
            'es' => '/es/event-check-in/{competitionId}',
            'ja' => '/ja/event-check-in/{competitionId}',
            'fr' => '/fr/event-check-in/{competitionId}',
            'de' => '/de/event-check-in/{competitionId}',
        ],
        name: 'competition_check_in',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);


        if ($competition->registrationManaged === false) {
            throw $this->createNotFoundException();
        }

        // People choose their rounds (registration.md "Per round"): checked in per round - the asked one, else the first not
        // started yet, else the last
        $rounds = $competition->registrationByRound ? $this->getRegistrationRounds->ofCompetition($competitionId) : [];
        $round = $rounds[strtolower($request->query->getString('round'))]
            ?? array_find($rounds, static fn (RegistrationRound $round): bool => $round->isAhead)
            ?? array_last($rounds);

        $response = $this->render('competition_check_in.html.twig', [
            'competition' => $competition,
            'rounds' => $rounds,
            'round' => $round,
            // "Show QR" of a personal claim link (participant-linking.md §7.4) - an event with online timing hands out
            // its personal links instead (§5.6)
            'claim_links' => $this->onlineRoundRepository->ofCompetition($competitionId) === [],
            'csrf_token_id' => OfficialResultsApi::CSRF_TOKEN_ID,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
