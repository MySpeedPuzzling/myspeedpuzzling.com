<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\MarkNotificationsAsRead;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Services\NotificationListBuilder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\NotificationLook;
use SpeedPuzzling\Web\Value\NotificationSection;
use SpeedPuzzling\Web\Value\NotificationsSeen;
use SpeedPuzzling\Web\Value\PrefetchRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The bell's dropdown (notifications_dropdown_controller.js loads it at every opening): everything is marked read,
 * then the newest notifications are listed, those new to this opening marked (NotificationsSeen) - like opening the
 * notifications page, which "Show all" leads to.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class NotificationsDropdownController extends AbstractController
{
    /** Rows shown - one puzzler's folded finishes are one row */
    public const int SIZE = 8;

    /** Notifications read for them: folding never leaves the list half empty */
    public const int READ = 20;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetNotifications $getNotifications,
        readonly private MessageBusInterface $bus,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(path: '/{_locale}/notifications-dropdown', name: 'notifications_dropdown', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        // Only the dropdown's frame asks for this; anybody else gets the page
        if ($player === null || $request->headers->get('Turbo-Frame') !== 'notifications-dropdown') {
            return $this->redirectToRoute('notifications');
        }

        $now = $this->clock->now();
        $since = NotificationsSeen::since($request, $now);
        $look = new NotificationLook($since, HomeFeedReader::zoneOf($player));
        $isLook = PrefetchRequest::is($request) === false;

        // A prefetch is not the bell opening: nothing is read yet. Marked first, listed after: a row that arrives in
        // between is in the list and still unread - never read without having been in a list
        $new = $this->getNotifications->countUnreadForPlayer($player->playerId);
        if ($isLook && $new > 0) {
            $this->bus->dispatch(new MarkNotificationsAsRead($player->playerId));
        }

        // "Show new" goes on with the same look: what it has shown as new before is read already
        if ($request->query->getInt('since') === $since->getTimestamp()) {
            $new = $this->getNotifications->countNewSince($player->playerId, $since);
        }

        $notifications = array_values($this->getNotifications->forPlayer($player->playerId, self::READ, look: $look));
        $last = $notifications[self::READ - 1] ?? null;

        // A day with so much news about the reader that its seen rows took every place: new finishes are read on their own.
        // Only when the list ends within "For you" - ending with older news, it has the new finishes already
        if (
            $last !== null
            && $look->isNew($last->readAt) === false
            && $look->sectionOf($last->isFollowedFinish(), $last->readAt, $last->notifiedAt) === NotificationSection::ForYou
        ) {
            $notifications = [...$notifications, ...$this->getNotifications->newFinishesForPlayer($player->playerId, $look, self::SIZE)];
        }

        $sections = NotificationListBuilder::build(
            $notifications,
            $look,
            rows: self::SIZE,
        );

        $response = $this->render('notifications/_dropdown.html.twig', [
            'sections' => $sections,
            'look' => $look,
            'new_since' => $isLook ? $since : null,
            'more_new' => max(0, $new - NotificationListBuilder::countNew($sections, $look)),
            'more_new_capped' => $new >= GetNotifications::BADGE_CAP,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setVary('Turbo-Frame');

        return $response;
    }
}
