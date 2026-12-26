<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastWatchGate;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastWatchState;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Watch the broadcast" (venue-parts.md §3 "As built: B", design §6.4): the organiser's own YouTube stream of the event's
 * Broadcast inside our page, beside our live results (under them on a phone). No livestream of ours, no RealtimeKit, no
 * cap - YouTube serves the video.
 *
 * - **Performance first**: the first paint is YouTube's still of the video (`i.ytimg.com`, from the id), a Play button,
 *   the round's clock and the results in HTML. No iframe and no YouTube script before a tap - then the
 *   `youtube-nocookie.com` player, playing at once, inline in the apps (assets/controllers/online_broadcast_watch_controller.js).
 * - The stream runs 10-30 s behind: the results say "ahead of the video" and fold away.
 * - Who may see it: BroadcastWatchGate - anybody for a public event, its editors for a draft (404 for everybody else),
 *   **only while the Broadcast is on and has a YouTube link**; otherwise a page that says so, with the status 404.
 * - `?day=` = the day's hall scope, else today's / the next; never indexed, never in the sitemap, never cached.
 */
final class OnlineBroadcastWatchController extends AbstractController
{
    public function __construct(
        private readonly BroadcastWatchGate $gate,
        private readonly BroadcastWatchState $broadcastWatchState,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/sledovat',
            'en' => '/en/online-competitions/{competitionId}/broadcast/watch',
            'es' => '/es/online-competitions/{competitionId}/broadcast/watch',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/watch',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/watch',
            'de' => '/de/online-competitions/{competitionId}/broadcast/watch',
        ],
        name: 'online_broadcast_watch',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $watch = $this->gate->open($competitionId, $request->query->getString('day'));
        $competition = $watch->competition;
        $day = $watch->day;
        $parameters = [
            'competition' => $competition,
            'event' => new CompetitionReference(
                name: $competition->name,
                slug: $competition->slug,
                seriesName: $competition->series?->name,
                seriesSlug: $competition->series?->slug,
            ),
            'is_public' => $watch->isPublic,
            'day' => $day,
        ];

        if ($watch->isOpen() === false || $watch->video === null) {
            $response = $this->render('online_broadcast_watch/closed.html.twig', $parameters, new Response(status: Response::HTTP_NOT_FOUND));
        } else {
            $competitionId = $competition->id->toString();
            $response = $this->render('online_broadcast_watch/page.html.twig', $parameters + [
                'video' => $watch->video,
                'embeddable' => $watch->embeddable,
                'state' => $this->broadcastWatchState->of($watch, $this->retrieveLoggedUserProfile->getProfile()?->playerId),
                'urls' => [
                    'state' => $this->generateUrl('online_broadcast_watch_state', ['competitionId' => $competitionId, 'day' => $day->scope]),
                    'time' => $this->generateUrl('online_time'),
                ],
                // The public stopwatch topics of the day's rounds: `online.board` and the clocks come there
                'topics' => array_map(RoundStopwatchLiveUpdates::topic(...), $day->roundIds()),
            ]);
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
