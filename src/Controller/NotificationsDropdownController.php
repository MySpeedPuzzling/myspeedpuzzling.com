<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\MarkNotificationsAsRead;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\FollowedTimesLineReader;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Services\NotificationListBuilder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\NotificationList;
use SpeedPuzzling\Web\Value\NotificationLook;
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
    /** News about the reader; the line for the followed puzzlers' times comes on top of them */
    public const int SIZE = 8;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetNotifications $getNotifications,
        readonly private FollowedTimesLineReader $followedTimesLine,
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

        $since = NotificationsSeen::since($request, $this->clock->now());
        $look = new NotificationLook($since, HomeFeedReader::zoneOf($player));
        $isLook = PrefetchRequest::is($request) === false;
        // "Show new" goes on with the same look: what it has shown as new before is read already
        $goesOn = $request->query->getInt('since') === $since->getTimestamp();

        $bell = $this->getNotifications->bellForPlayer($player->playerId);
        $times = $this->followedTimesLine->read($player->playerId, $look, $goesOn, $bell->finishes);
        $new = $goesOn ? $this->getNotifications->countNewSince($player->playerId, $since, NotificationList::AboutYou) : $bell->aboutYou;

        // A prefetch is not the bell opening: nothing is read yet. Marked first, listed after: a row that arrives in
        // between is in the list and still unread - never read without having been in a list
        if ($isLook && $bell->isLit()) {
            $this->bus->dispatch(new MarkNotificationsAsRead($player->playerId));
        }

        $sections = NotificationListBuilder::build(
            array_values($this->getNotifications->forPlayer($player->playerId, self::SIZE, look: $look, list: NotificationList::AboutYou)),
            $look,
        );

        $response = $this->render('notifications/_dropdown.html.twig', [
            'sections' => $sections,
            'fold_people' => $this->getNotifications->peopleOfFolds($player->playerId, NotificationListBuilder::folds($sections)),
            'look' => $look,
            'times' => $times,
            'new_since' => $isLook ? $since : null,
            'more_new' => max(0, $new - NotificationListBuilder::countNew($sections, $look)),
            'more_new_capped' => $new >= GetNotifications::BADGE_CAP,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setVary('Turbo-Frame');

        return $response;
    }
}
