<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\MonthRecap;

use SpeedPuzzling\Web\Message\ShowMonthRecapCardsAgain;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Show it again" in Statistics, for a player who was left in peace (docs/features/month-recap.md "The card")
 */
final class ShowMonthRecapCardsAgainController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/{_locale}/my-month/show-again', name: 'show_month_recap_cards_again', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile', status: Response::HTTP_SEE_OTHER);
        }

        if ($this->isCsrfTokenValid(MonthRecapController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $this->messageBus->dispatch(new ShowMonthRecapCardsAgain($player->playerId));
        $this->addFlash('success', $this->translator->trans('month_recap.off.done'));

        return $this->redirectToRoute('player_statistics', ['playerId' => $player->playerId], Response::HTTP_SEE_OTHER);
    }
}
