<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PairsAndTeams;

use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\CanNotPreparePuzzlingTeam;
use SpeedPuzzling\Web\Message\PreparePuzzlingTeam;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Value\TeamComposition;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PreparePuzzlingTeamController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/pairs-and-teams/new',
        name: 'pairs_and_teams_prepare',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        if ($this->isCsrfTokenValid(PairsAndTeamsController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        /** @var array<string> $groupPlayers */
        $groupPlayers = array_values(array_filter(
            $request->request->all('group_players'),
            static fn(mixed $groupPlayer): bool => is_string($groupPlayer) && trim($groupPlayer) !== '',
        ));

        if (PuzzlersGrouping::hasTooLongName($groupPlayers)) {
            $this->addFlash('danger', $this->translator->trans('forms.puzzler_name_too_long', ['%max%' => TeamComposition::LONGEST_GUEST_NAME]));

            return $this->redirectToRoute('pairs_and_teams');
        }

        try {
            $this->messageBus->dispatch(new PreparePuzzlingTeam($player->playerId, $groupPlayers, $request->request->getString('team_name')));

            $this->addFlash('success', $this->translator->trans('pairs_and_teams.flash.prepared'));
        } catch (HandlerFailedException $exception) {
            $this->addFlash('danger', $this->translator->trans(match (true) {
                // Nobody picked, or only the player themselves
                $exception->getPrevious() instanceof CanNotAssembleEmptyGroup => 'pairs_and_teams.flash.nobody_picked',
                // One sentence whatever the reason
                $exception->getPrevious() instanceof CanNotPreparePuzzlingTeam => 'pairs_and_teams.flash.not_ahead',
                default => throw $exception,
            }));
        }

        return $this->redirectToRoute('pairs_and_teams', ['show' => count($groupPlayers) > 1 ? 'teams' : 'pairs']);
    }
}
