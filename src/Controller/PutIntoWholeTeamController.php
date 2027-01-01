<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\WholeTeamLine;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\WholeTeamByHand;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Put into a team" on a round where one person registers the whole pair or team (docs/features/competitions-management/
 * registration.md): somebody in the round without one joins a pair or team with a free place, or starts a new one. The change is
 * the participants sheet's own (ApplyParticipantSheetChanges).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PutIntoWholeTeamController extends AbstractController
{
    public const string NEW_TEAM = 'new';

    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetRegistrationRounds $getRegistrationRounds,
        private readonly GetRoundRegistrations $getRoundRegistrations,
        private readonly WholeTeamByHand $wholeTeamByHand,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/registrations-by-round/{competitionId}/{roundId}/team/{participantId}',
        name: 'put_into_whole_team',
        requirements: [
            '_locale' => 'en|cs|es|ja|fr|de',
            'competitionId' => FirstTryConflictsController::ID_REQUIREMENT,
            'roundId' => FirstTryConflictsController::ID_REQUIREMENT,
            'participantId' => FirstTryConflictsController::ID_REQUIREMENT,
        ],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $competitionId, string $roundId, string $participantId): Response
    {
        $competition = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $round = $this->getRegistrationRounds->ofCompetition($competitionId)[strtolower($roundId)] ?? throw $this->createNotFoundException();
        $back = $this->redirectToRoute('registrations_by_round', ['competitionId' => $competitionId, 'roundId' => $roundId], Response::HTTP_SEE_OTHER);

        if ($competition->registrationByRound === false || $round->teamPlaces === null) {
            throw $this->createNotFoundException();
        }

        $lines = WholeTeamLine::of($this->getRoundRegistrations->ofRound($competitionId, $round->id));
        $person = array_find($lines, static fn (WholeTeamLine $line): bool => $line->team === null && $line->isWaiting() === false && $line->person()->participantId === strtolower($participantId))?->person();

        if ($person === null) {
            // In a team by now, or out of the round
            $this->addFlash('info', $this->translator->trans('whole_team.not_any_more'));

            return $back;
        }

        $teams = array_values(array_filter($lines, static fn (WholeTeamLine $line): bool => $line->roomFor($round->teamPlaces) > 0));

        $chosen = $request->request->getString('team');
        $nothingChosen = $request->isMethod('POST') && $chosen === '';

        if ($request->isMethod('POST') && $nothingChosen === false) {
            $teamIds = array_map(static fn (WholeTeamLine $line): null|string => $line->team?->teamId, $teams);

            if ($this->isCsrfTokenValid(ManageRoundRegistrationController::CSRF_PREFIX . $competitionId, $request->request->getString('_token')) === false) {
                $this->addFlash('danger', $this->translator->trans('competition_registration.flash.form_expired'));
            } elseif (($chosen === self::NEW_TEAM || in_array($chosen, $teamIds, true)) && $this->wholeTeamByHand->put($competitionId, $round->id, $person->participantId, $chosen === self::NEW_TEAM ? null : $chosen)) {
                $this->addFlash('success', $this->translator->trans('whole_team.manage.put.done.' . $round->category->value, ['%name%' => $person->name]));
            } else {
                // Somebody else took the last place of it meanwhile
                $this->addFlash('danger', $this->translator->trans('whole_team.not_any_more'));
            }

            return $back;
        }

        $response = $this->render($request->headers->get('Turbo-Frame') === 'modal-frame' ? 'event_manage/put_into_team_window.html.twig' : 'event_manage/put_into_team.html.twig', [
            'competition' => $competition,
            'round' => $round,
            'person' => $person,
            'teams' => $teams,
            'nothing_chosen' => $nothingChosen,
            'csrf_id' => ManageRoundRegistrationController::CSRF_PREFIX . $competition->id,
        ], new Response(status: $nothingChosen ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
