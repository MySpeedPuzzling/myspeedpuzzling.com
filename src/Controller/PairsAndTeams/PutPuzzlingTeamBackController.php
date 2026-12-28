<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PairsAndTeams;

use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Message\PutPuzzlingTeamBack;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzlingTeamAsItWas;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Undo in the message after a pair or team without results was deleted (docs/features/undo.md). What it was like waits in the
 * session, so the page carries nobody's id.
 */
final class PutPuzzlingTeamBackController extends AbstractController
{
    public const string SESSION_KEY = 'deleted_puzzling_team';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/pairs-and-teams/{teamId}/put-back',
        name: 'pairs_and_teams_put_back',
        requirements: ['teamId' => Requirement::UUID],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $teamId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $was = $request->getSession()->get(self::SESSION_KEY);

        if (
            $player === null
            || UndoOffer::isFor($request, $player->playerId) === false
            || $this->isCsrfTokenValid(PairsAndTeamsController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false
            || $was instanceof PuzzlingTeamAsItWas === false
            || $was->teamId !== strtolower($teamId)
        ) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        try {
            $this->messageBus->dispatch(new PutPuzzlingTeamBack($player->playerId, $was));
        } catch (CanNotBePutBack) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $this->addFlash('success', $this->translator->trans('pairs_and_teams.flash.put_back'));

        return $this->redirectToRoute('pairs_and_teams', ['show' => $request->request->getString('show') === 'teams' ? 'teams' : 'pairs']);
    }
}
