<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Message\MarkNotificationsAsRead;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\NotificationsPage;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\BellCount;
use SpeedPuzzling\Web\Value\NotificationList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Behind the bell's line "7 new times" (docs/features/notifications.md "Two lists"): the times of the puzzlers the reader
 * follows, new ones first. Opened directly (a push, a bookmark) it marks these alone read, news about the reader stays new.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class FollowedTimesController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetNotifications $getNotifications,
        readonly private NotificationsPage $page,
        readonly private MessageBusInterface $bus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/notifikace/casy',
            'en' => '/en/notifications/times',
            'es' => '/es/notificaciones/tiempos',
            'ja' => '/ja/通知/タイム',
            'fr' => '/fr/notifications/temps',
            'de' => '/de/benachrichtigungen/zeiten',
        ],
        name: 'notifications_followed_times',
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('homepage');
        }

        $visit = $this->page->visit($request, $player);

        if ($visit->isMore) {
            return $this->render('notifications/_more.html.twig', $this->page->read($request, $visit, NotificationList::FollowedTimes, arrived: 0));
        }

        $bell = $this->getNotifications->bellForPlayer($player->playerId);
        $arrived = 0;

        if ($visit->isLook && $bell->finishes) {
            $arrived = $this->getNotifications->countUnreadForPlayer($player->playerId, NotificationList::FollowedTimes);
            $this->bus->dispatch(new MarkNotificationsAsRead($player->playerId, NotificationList::FollowedTimes));
        }

        return $this->render('notifications/times.html.twig', [
            ...$this->page->read($request, $visit, NotificationList::FollowedTimes, $arrived),
            'notifications_bell' => $visit->isLook ? new BellCount($bell->aboutYou, finishes: false) : $bell,
        ]);
    }
}
