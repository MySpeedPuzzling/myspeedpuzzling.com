<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\MonthRecap;

use SpeedPuzzling\Web\Query\GetPlayerMonthRecap;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapAvailability;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapFacts;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The line and the letters of the month recap's card, loaded after the page (docs/features/month-recap.md "The card")
 */
final class MonthRecapCardController extends AbstractController
{
    /** "SEPTEMBER" and the Czech "LISTOPAD" are the long ones; a longer word starts with the first picture again */
    private const int LETTERS = 9;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MonthRecapAvailability $monthRecapAvailability,
        readonly private GetPlayerMonthRecap $getPlayerMonthRecap,
        readonly private MonthRecapFacts $monthRecapFacts,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-month/{month}/card',
        name: 'month_recap_card',
        requirements: ['month' => MonthRecapController::MONTH_PATTERN],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $month): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            throw $this->createNotFoundException();
        }

        $monthStart = MonthRecapController::monthOf($month);

        if ($this->monthRecapAvailability->canOpen($player, $monthStart) === false) {
            throw $this->createNotFoundException();
        }

        $response = $this->render('month_recap/_card_frame.html.twig', [
            'card' => $this->monthRecapFacts->cardOf(($this->getPlayerMonthRecap)($player->playerId, $monthStart), $player, $request->getLocale(), self::LETTERS),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
