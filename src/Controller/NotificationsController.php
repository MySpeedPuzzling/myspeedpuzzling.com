<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Message\MarkNotificationsAsRead;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\FollowedTimesLineReader;
use SpeedPuzzling\Web\Services\NotificationsPage;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\BellCount;
use SpeedPuzzling\Web\Value\NotificationList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The bell's page: news about the reader, and one line for the times of the puzzlers they follow (docs/features/
 * notifications.md). Opening it has seen both, so everything is marked read.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class NotificationsController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetNotifications $getNotifications,
        readonly private NotificationsPage $page,
        readonly private FollowedTimesLineReader $followedTimesLine,
        readonly private MessageBusInterface $bus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/notifikace',
            'en' => '/en/notifications',
            'es' => '/es/notificaciones',
            'ja' => '/ja/通知',
            'fr' => '/fr/notifications',
            'de' => '/de/benachrichtigungen',
        ],
        name: 'notifications',
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('homepage');
        }

        $visit = $this->page->visit($request, $player);

        if ($visit->isMore) {
            return $this->render('notifications/_more.html.twig', $this->page->read($request, $visit, NotificationList::AboutYou, arrived: 0));
        }

        $bell = $this->getNotifications->bellForPlayer($player->playerId);
        $times = $this->followedTimesLine->read($player->playerId, $visit->look, $visit->goesOn, $bell->finishes, wasOpened: $visit->sitting?->hasOpened(NotificationList::FollowedTimes) ?? false);

        if ($visit->isLook && $bell->isLit()) {
            $this->bus->dispatch(new MarkNotificationsAsRead($player->playerId));
        }

        return $this->render('notifications.html.twig', [
            ...$this->page->read($request, $visit, NotificationList::AboutYou, $visit->isLook ? $bell->aboutYou : 0),
            'times' => $times,
            // Known here: the layout's bell does not ask a second time
            'notifications_bell' => $visit->isLook ? BellCount::nothingNew() : $bell,
        ]);
    }
}
