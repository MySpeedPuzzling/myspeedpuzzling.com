<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineStageWatchGate;
use SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Watch the stage" (docs/features/online-competitions/venue-parts.md §3 "As built: S - Spectators", design §4.1, §6.1):
 * the public watch-only page of an event day's Stage - the hosts' cameras and the guests standing, played straight from
 * the day's public stage meeting `stage:{event}:{day}` (never the hall: a spectator's key can reach no puzzle camera and
 * no Lounge microphone), next to the live results. Drawn by assets/controllers/online_stage_watch_controller.js; the
 * video joins only while the page is shown, the SDK loads only then.
 *
 * - Who may see it: OnlineStageWatchGate - anybody for a public event, its editors for a draft (404 for everybody else),
 *   **only while the event's "Allow spectators" is on** and the day has live video. Off: a polite page saying so, with
 *   the status 404 - no public page at all;
 * - `?day=` = the day's hall scope (several online days), else today's / the next;
 * - `?obs=1`: the cameras alone on a transparent page, for an OBS browser source (a saved source of the old watch page
 *   lands here - OnlineWatchController), sound without a tap;
 * - never indexed, never in the sitemap, never cached; the video's SDK gets our host, never the page's address.
 */
final class OnlineStageWatchController extends AbstractController
{
    public function __construct(
        private readonly OnlineStageWatchGate $gate,
        private readonly StageDays $stageDays,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/scena/sledovat',
            'en' => '/en/online-competitions/{competitionId}/stage/watch',
            'es' => '/es/online-competitions/{competitionId}/stage/watch',
            'ja' => '/ja/online-competitions/{competitionId}/stage/watch',
            'fr' => '/fr/online-competitions/{competitionId}/stage/watch',
            'de' => '/de/online-competitions/{competitionId}/stage/watch',
        ],
        name: 'online_stage_watch',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $watch = $this->gate->open($competitionId, $request->query->getString('day'));
        $competition = $watch->competition;
        $day = $watch->day;
        $obs = $request->query->getBoolean('obs');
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
            'obs' => $obs,
        ];

        if ($watch->isOpen() === false) {
            $response = $this->render('online_stage_watch/closed.html.twig', $parameters + [
                'reason' => $watch->spectatorsAllowed ? 'no_video' : 'off',
            ], new Response(status: Response::HTTP_NOT_FOUND));
        } else {
            $competitionId = $competition->id->toString();
            $days = array_values($this->stageDays->allOf($competitionId));
            $response = $this->render('online_stage_watch/page.html.twig', $parameters + [
                // Several online days: a choice of the day (each its own Stage)
                'days' => count($days) > 1 ? $days : [],
                'urls' => [
                    'state' => $this->generateUrl('online_stage_watch_state', ['competitionId' => $competitionId, 'day' => $day->scope]),
                    'token' => $this->generateUrl('online_stage_watch_token', ['competitionId' => $competitionId, 'day' => $day->scope]),
                    'people' => $this->generateUrl('online_stage_watch_people', ['competitionId' => $competitionId, 'day' => $day->scope]),
                    'time' => $this->generateUrl('online_time'),
                ],
                // The public stopwatch topics of the day's rounds: `online.stage`, `online.board` and the clocks come there
                'topics' => array_map(RoundStopwatchLiveUpdates::topic(...), $day->roundIds()),
            ]);
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
