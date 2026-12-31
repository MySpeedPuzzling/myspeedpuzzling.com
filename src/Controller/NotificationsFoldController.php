<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\NotificationLook;
use SpeedPuzzling\Web\Value\NotificationsSeen;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The next finishes of an opened fold of applause or "faster than you" (docs/features/notifications.md "Folding"): the
 * fold itself brought its newest GetNotifications::FOLD_ROWS. Nothing is marked read here, the list has done it.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class NotificationsFoldController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetNotifications $getNotifications,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/{_locale}/notifications-fold/{fold}',
        name: 'notifications_fold',
        requirements: ['fold' => '(?:applause|faster)-(?:week|(?:you|earlier)-\d{4,}-\d{2})'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $fold): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $offset = max(0, $request->query->getInt('offset'));

        // Only the fold's own frame asks for this; anybody else gets the page
        if ($player === null || $request->headers->get('Turbo-Frame') !== "ntf-{$fold}-from-{$offset}") {
            return $this->redirectToRoute('notifications');
        }

        // The look of the list it stands in: under another one the rows may belong to another heading
        $since = NotificationsSeen::since($request, $this->clock->now(), goesOn: true);
        $look = new NotificationLook($since, HomeFeedReader::zoneOf($player));
        $finishes = array_values($this->getNotifications->ofFold($player->playerId, $fold, $offset, $look));

        $response = $this->render('notifications/_fold_more.html.twig', [
            'finishes' => $finishes,
            'fold_key' => $fold,
            'offset' => $offset,
            'next_offset' => count($finishes) === GetNotifications::FOLD_ROWS ? $offset + GetNotifications::FOLD_ROWS : null,
            'since' => $since,
            'zone' => $look->zone,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setVary('Turbo-Frame');

        return $response;
    }
}
