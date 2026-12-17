<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\DeleteLeague;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueKindGuard;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Value\League\LeagueKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The settings page's danger zone (#40): deletes the league with its weeks, teams and links (DeleteLeague). The events,
 * their rounds and results stay as they are. Confirmed in place on the settings page (the typed name is not needed - the
 * events keep everything that took work). Only the home's owner and admins (LEAGUE_DELETE) - the home's co-editors manage
 * the league but do not delete it.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueDeleteController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly LeagueKindGuard $leagueKindGuard,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/smazat',
            'en' => '/en/manage-league/{leagueId}/delete',
            'es' => '/es/manage-league/{leagueId}/delete',
            'ja' => '/ja/manage-league/{leagueId}/delete',
            'fr' => '/fr/manage-league/{leagueId}/delete',
            'de' => '/de/manage-league/{leagueId}/delete',
        ],
        name: 'league_delete',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_DELETE, $leagueId);

        if ($this->isCsrfTokenValid('league-delete-' . $leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $texts = $this->leagueKindGuard->kindOf($leagueId) === LeagueKind::Rolling ? 'league_ranking' : 'league_manage';
        $this->messageBus->dispatch(new DeleteLeague($leagueId));
        $this->leagueLiveUpdates->changed($leagueId);
        $this->addFlash('success', $this->translator->trans($texts . '.flash.deleted'));

        return $this->redirectToRoute('league_list', [], Response::HTTP_SEE_OTHER);
    }
}
