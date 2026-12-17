<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Message\MarkNotificationsAsRead;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Services\NotificationListBuilder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\BellCount;
use SpeedPuzzling\Web\Value\NotificationLook;
use SpeedPuzzling\Web\Value\NotificationsSeen;
use SpeedPuzzling\Web\Value\PrefetchRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class NotificationsController extends AbstractController
{
    public const int PAGE_SIZE = 30;

    /** `?filter=`: without the finishes of the puzzlers the reader follows */
    public const string FILTER_ABOUT_YOU = 'you';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetNotifications $getNotifications,
        readonly private MessageBusInterface $bus,
        readonly private ClockInterface $clock,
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

        $offset = max(0, $request->query->getInt('offset'));
        $isMore = $offset > 0 && $request->headers->get('Turbo-Frame') === "notifications-from-{$offset}";
        // A prefetch (docs/features/mobile-apps/native-chrome.md "Considered and not done") is no visit: nothing is
        // marked read, and the bell keeps its own count
        $isVisit = $isMore === false && PrefetchRequest::is($request) === false;
        $since = NotificationsSeen::since($request, $this->clock->now(), goesOn: $isMore);
        $look = new NotificationLook($since, HomeFeedReader::zoneOf($player));
        $onlyAboutYou = $request->query->getString('filter') === self::FILTER_ABOUT_YOU;

        // Marked first, listed after: a row that arrives in between is in the list and still unread
        $bell = $isVisit ? $this->markRead($player->playerId, $onlyAboutYou) : null;

        // One row more than the page tells whether "Show more" has anything to show; a later page also reads the last
        // row of the one before: their section goes on without a second heading
        $skip = $isMore ? 1 : 0;
        $notifications = array_values($this->getNotifications->forPlayer($player->playerId, $skip + self::PAGE_SIZE + 1, $offset - $skip, $look, $onlyAboutYou));
        $before = $isMore ? ($notifications[0] ?? null) : null;
        $notifications = array_slice($notifications, $skip);
        $parameters = [
            'sections' => NotificationListBuilder::build(array_slice($notifications, 0, self::PAGE_SIZE), $look, $before),
            'look' => $look,
            'position_offset' => $offset,
            'next_offset' => count($notifications) > self::PAGE_SIZE ? $offset + self::PAGE_SIZE : null,
            'new_since' => $isMore || $isVisit ? $since : null,
            'only_about_you' => $onlyAboutYou,
        ];

        // "Show more": the next page into its frame - the first page has marked everything read already
        if ($isMore) {
            return $this->render('notifications/_more.html.twig', $parameters);
        }

        // What was just marked read is known here: the layout's bell does not ask a second time
        return $this->render('notifications.html.twig', $parameters + ($bell === null ? [] : ['notifications_bell' => $bell]));
    }

    /**
     * What the list shows is read (handled synchronously). "About you" lists no finishes: they stay unread
     *
     * @return BellCount what the bell shows afterwards
     */
    private function markRead(string $playerId, bool $onlyAboutYou): BellCount
    {
        if ($onlyAboutYou) {
            $bell = $this->getNotifications->bellForPlayer($playerId);

            if ($bell->aboutYou > 0) {
                $this->bus->dispatch(new MarkNotificationsAsRead($playerId, onlyAboutYou: true));
            }

            return new BellCount(0, $bell->finishes);
        }

        if ($this->getNotifications->countUnreadForPlayer($playerId) > 0) {
            $this->bus->dispatch(new MarkNotificationsAsRead($playerId));
        }

        return BellCount::nothingNew();
    }
}
