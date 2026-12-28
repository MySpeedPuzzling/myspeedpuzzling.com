<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PairsAndTeams;

use SpeedPuzzling\Web\Message\DeletePuzzlingTeam;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzlingTeamAsItWas;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

final class DeletePuzzlingTeamController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(
        path: '/{_locale}/pairs-and-teams/{teamId}/delete',
        name: 'pairs_and_teams_delete',
        // Keeps /pairs-and-teams/new and /pairs-and-teams/guests/... from being read as a team id
        requirements: ['teamId' => Requirement::UUID],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $teamId): Response
    {
        if ($this->isCsrfTokenValid(PairsAndTeamsController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $show = $request->request->getString('show') === 'teams' ? 'teams' : 'pairs';
        $was = $this->messageBus->dispatch(new DeletePuzzlingTeam($teamId, $player->playerId))->last(HandledStamp::class)?->getResult();
        assert($was instanceof PuzzlingTeamAsItWas);

        // One at a time, like the message: the next one takes its place
        $request->getSession()->set(PutPuzzlingTeamBackController::SESSION_KEY, $was);

        $undo = new UndoOffer(
            $this->generateUrl('pairs_and_teams_put_back', ['teamId' => $teamId]),
            $player->playerId,
            [
                '_token' => $this->csrfTokenManager->getToken(PairsAndTeamsController::CSRF_TOKEN_ID)->getValue(),
                'show' => $show,
            ],
        );
        $this->addFlash(UndoOffer::FLASH, $undo->flash($this->translator->trans('pairs_and_teams.flash.deleted')));

        return $this->redirectToRoute('pairs_and_teams', ['show' => $show]);
    }
}
