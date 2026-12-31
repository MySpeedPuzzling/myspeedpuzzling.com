<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Results\NotificationFoldPeople;
use SpeedPuzzling\Web\Results\NotificationListSection;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Value\NotificationList;
use SpeedPuzzling\Web\Value\NotificationLook;
use SpeedPuzzling\Web\Value\NotificationsSeen;
use SpeedPuzzling\Web\Value\NotificationsSitting;
use SpeedPuzzling\Web\Value\NotificationsVisit;
use SpeedPuzzling\Web\Value\PrefetchRequest;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the bell's page and the page of the followed puzzlers' times have in common (docs/features/notifications.md): a
 * list of its own under headings, "Show more", and one sitting for both of them.
 */
final readonly class NotificationsPage
{
    public const int PAGE_SIZE = 30;

    public function __construct(
        private GetNotifications $getNotifications,
        private RememberedNotificationsSitting $rememberedSitting,
        private ClockInterface $clock,
    ) {
    }

    public function visit(Request $request, PlayerProfile $player): NotificationsVisit
    {
        $offset = max(0, $request->query->getInt('offset'));
        $isMore = $offset > 0 && $request->headers->get('Turbo-Frame') === "notifications-from-{$offset}";
        $now = $this->clock->now();
        $since = NotificationsSeen::since($request, $now, goesOn: $isMore);
        // Back, or the bell opened once more: the look goes on, however the page was reached
        $sitting = $this->rememberedSitting->of($request, $player->playerId, $now);
        $goesOn = $sitting !== null || $request->query->getInt('since') === $since->getTimestamp();

        if ($isMore === false && $sitting !== null) {
            $since = min($since, $since->setTimestamp($sitting->since));
        }

        return new NotificationsVisit(
            $player->playerId,
            $now,
            $offset,
            $isMore,
            // A prefetch (docs/features/mobile-apps/native-chrome.md "Considered and not done") is no visit: nothing is
            // marked read, and the bell keeps its own count
            isLook: $isMore === false && PrefetchRequest::is($request) === false,
            goesOn: $goesOn,
            look: new NotificationLook($since, HomeFeedReader::zoneOf($player)),
            sitting: $sitting,
        );
    }

    /**
     * The rows, for notifications/_page.html.twig and _more.html.twig. Read after they were marked: a row that arrives in
     * between is in the list and still unread.
     *
     * @param int $arrived how many the list has for the first time (up to GetNotifications::BADGE_CAP)
     * @return array{sections: list<NotificationListSection>, fold_people: array<string, NotificationFoldPeople>, look: NotificationLook, position_offset: int, next_offset: null|int, new_since: null|\DateTimeImmutable, list: NotificationList, arrived: bool}
     */
    public function read(Request $request, NotificationsVisit $visit, NotificationList $list, int $arrived): array
    {
        $since = $visit->look->since;
        $rows = $visit->isMore ? self::PAGE_SIZE : ($visit->sitting?->rowsOf($list->value, $arrived, self::PAGE_SIZE) ?? self::PAGE_SIZE);

        // Counted in places: applause of one month is one of them. One more than the page tells whether "Show more" has
        // anything to show; a later page also reads the last one of the page before: their section goes on without a
        // second heading
        $skip = $visit->isMore ? 1 : 0;
        $notifications = array_values($this->getNotifications->forPlayer($visit->playerId, $skip + $rows + 1, $visit->offset - $skip, $visit->look, $list));
        $before = $visit->isMore ? ($notifications[0] ?? null) : null;
        $ofPage = array_values(array_filter($notifications, static fn (PlayerNotification $notification): bool => $notification->place->position > $skip && $notification->place->position <= $skip + $rows));
        $sections = NotificationListBuilder::build($ofPage, $visit->look, $before);

        // A "Show more" of a page left open since an earlier sitting says nothing about this one
        if ($visit->isLook || ($visit->isMore && $visit->sitting?->since === $since->getTimestamp() && PrefetchRequest::is($request) === false)) {
            $this->rememberedSitting->keep($request, ($visit->sitting ?? NotificationsSitting::begin($visit->playerId, $since, $visit->now))->looked($since, $visit->now, $list->value, $visit->offset + $rows));
        }

        return [
            'sections' => $sections,
            'fold_people' => $this->getNotifications->peopleOfFolds($visit->playerId, NotificationListBuilder::folds($sections)),
            'look' => $visit->look,
            'position_offset' => $visit->offset,
            'next_offset' => array_any($notifications, static fn (PlayerNotification $notification): bool => $notification->place->position > $skip + $rows) ? $visit->offset + $rows : null,
            'new_since' => $visit->isMore || $visit->isLook ? $since : null,
            'list' => $list,
            'arrived' => $arrived > 0,
        ];
    }
}
