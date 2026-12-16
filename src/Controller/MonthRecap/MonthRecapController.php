<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\MonthRecap;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Query\GetPlayerMonthRecap;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapAvailability;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapFacts;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The month recap's editor (docs/features/month-recap.md "The editor"): the signed-in player's own month, nobody else's - the
 * address names no player.
 */
final class MonthRecapController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'month_recap';
    public const string MONTH_PATTERN = '20\d\d-(?:0[1-9]|1[0-2])';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MonthRecapAvailability $monthRecapAvailability,
        readonly private GetPlayerMonthRecap $getPlayerMonthRecap,
        readonly private MonthRecapFacts $monthRecapFacts,
    ) {
    }

    public static function monthOf(string $month): DateTimeImmutable
    {
        return new DateTimeImmutable($month . '-01', new DateTimeZone('UTC'));
    }

    #[Route(
        path: '/{_locale}/my-month/{month}',
        name: 'month_recap',
        requirements: ['month' => self::MONTH_PATTERN],
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $month): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $monthStart = self::monthOf($month);
        $statistics = ['playerId' => $player->playerId, 'year' => (int) $monthStart->format('Y'), 'month' => (int) $monthStart->format('n')];

        // Not finished yet, or nothing in it: the numbers there are live in Statistics
        if ($this->monthRecapAvailability->canOpen($player, $monthStart) === false) {
            return $this->redirectToRoute('player_statistics', $statistics, Response::HTTP_SEE_OTHER);
        }

        $response = $this->render('month_recap/editor.html.twig', [
            'month' => $month,
            'facts' => $this->monthRecapFacts->of(($this->getPlayerMonthRecap)($player->playerId, $monthStart), $player, $request->getLocale()),
            'back_url' => $this->generateUrl('player_statistics', $statistics),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
