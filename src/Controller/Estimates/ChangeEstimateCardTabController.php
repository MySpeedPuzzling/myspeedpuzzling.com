<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Estimates;

use SpeedPuzzling\Web\Message\ChangeEstimateCardTab;
use SpeedPuzzling\Web\Services\Insights\ViewerLineUps;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\LineUpKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The Solo · Pair · Team switch of the puzzle page's estimate card: remembers the tab (ChangeEstimateCardTab) and sends
 * the card's frame to it. Pair / Team without any line-up of that kind only shows its empty tab - remembered, it would
 * replace a choice that has something to show.
 */
final class ChangeEstimateCardTabController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'estimate_card_tab';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ViewerLineUps $viewerLineUps,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/{_locale}/puzzle/{puzzleId}/estimate-card', name: 'change_estimate_card_tab', methods: ['POST'])]
    public function __invoke(string $puzzleId, Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            throw $this->createNotFoundException();
        }

        $tab = LineUpKind::fromQuery($request->request->get('tab')) ?? LineUpKind::Solo;

        if (
            $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))
            && ($tab === LineUpKind::Solo || $this->viewerLineUps->forViewer($viewer)->ofKind($tab) !== [])
        ) {
            $this->messageBus->dispatch(new ChangeEstimateCardTab($viewer->playerId, $tab));
        }

        return $this->redirectToRoute('puzzle_estimate_card', ['puzzleId' => $puzzleId, 'tab' => $tab->value], Response::HTTP_SEE_OTHER);
    }
}
