<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Query\GetConversations;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The unread counts of the apps' top bar (docs/features/mobile-apps/native-chrome.md "Top bar", badges):
 * native_nav_buttons_controller.js asks when the app comes back to the foreground, so a page left open in the
 * background does not keep yesterday's badges. The same two counts as the bar and the web header - blocked players'
 * messages and hidden notifications are not counted. A guest gets nothing (204). Read only.
 */
final class NativeUnreadCountsController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetConversations $getConversations,
        readonly private GetNotifications $getNotifications,
    ) {
    }

    #[Route(
        path: '/native/unread-counts',
        name: 'native_unread_counts',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        $response = $player === null
            ? new Response(status: Response::HTTP_NO_CONTENT)
            : $this->counts($player->playerId);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * `notifications` = news about the reader, the number the bell shows; `newFinishes` = its small dot (the web's bell,
     * and the apps' top bar since 2026-12-19 - native_nav_buttons_controller.js)
     */
    private function counts(string $playerId): JsonResponse
    {
        $bell = $this->getNotifications->bellForPlayer($playerId);

        return new JsonResponse([
            'messages' => $this->getConversations->countUnreadForPlayer($playerId),
            'notifications' => $bell->aboutYou,
            'newFinishes' => $bell->finishes,
        ]);
    }
}
