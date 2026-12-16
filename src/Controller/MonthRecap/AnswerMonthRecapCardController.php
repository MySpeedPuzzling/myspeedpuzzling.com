<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\MonthRecap;

use SpeedPuzzling\Web\Message\HideMonthRecapCard;
use SpeedPuzzling\Web\Message\MarkMonthRecapShared;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapAvailability;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The card's × ("hidden"), and the editor telling that the month was shared or saved ("shared") - both sent by a script
 * (docs/features/month-recap.md "The card"). A month whose card is not out is no news: nothing is kept of it.
 */
final class AnswerMonthRecapCardController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MonthRecapAvailability $monthRecapAvailability,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-month/{month}/{answer}',
        name: 'answer_month_recap_card',
        requirements: ['month' => MonthRecapController::MONTH_PATTERN, 'answer' => 'hidden|shared'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $month, string $answer): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return new Response(status: Response::HTTP_UNAUTHORIZED);
        }

        if ($this->isCsrfTokenValid(MonthRecapController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return new Response(status: Response::HTTP_FORBIDDEN);
        }

        $monthStart = MonthRecapController::monthOf($month);

        if ($this->monthRecapAvailability->isCardsMonth($player, $monthStart)) {
            $this->messageBus->dispatch(
                $answer === 'hidden'
                    ? new HideMonthRecapCard($player->playerId, $monthStart)
                    : new MarkMonthRecapShared($player->playerId, $monthStart),
            );
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
