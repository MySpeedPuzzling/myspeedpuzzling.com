<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\PublishLeague;
use SpeedPuzzling\Web\Message\UnpublishLeague;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueKindGuard;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Value\League\LeagueKind;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The publish switch of the league page: `publish` = 1 publishes (PublishLeague - the first moment is kept), 0 takes it
 * back (UnpublishLeague). The table then counts publicly only the nights whose results are published (J17). Back to
 * a valid `return` (the public page's preview banner), else the league's manage page.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeaguePublishController extends AbstractController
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
            'cs' => '/sprava-ligy/{leagueId}/zverejneni',
            'en' => '/en/manage-league/{leagueId}/publish',
            'es' => '/es/manage-league/{leagueId}/publish',
            'ja' => '/ja/manage-league/{leagueId}/publish',
            'fr' => '/fr/manage-league/{leagueId}/publish',
            'de' => '/de/manage-league/{leagueId}/publish',
        ],
        name: 'league_publish',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        if ($this->isCsrfTokenValid('league-publish-' . $leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $publish = $request->request->getBoolean('publish');
        $this->messageBus->dispatch($publish ? new PublishLeague($leagueId) : new UnpublishLeague($leagueId));
        $this->leagueLiveUpdates->changed($leagueId);
        $this->addFlash('success', $this->translator->trans(($this->leagueKindGuard->kindOf($leagueId) === LeagueKind::Rolling ? 'league_ranking' : 'league_manage') . ($publish ? '.flash.published' : '.flash.unpublished')));

        $returnUrl = ReturnUrl::tryFrom($request->request->getString('return'));

        if ($returnUrl !== null) {
            return $this->redirect($returnUrl->path, Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('league_manage', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }
}
