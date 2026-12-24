<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineWatchGate;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\YoutubeVideoId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The old public watch page of a round's studio (`online_watch`, contract phase-1b.md §5) - **replaced by "Watch the
 * stage"** (`online_stage_watch`, venue-parts.md §3 "As built: S", design §5.3). The studio meeting gets no spectators
 * any more; a saved link of before lands where the event's Stage can be watched:
 * - "Allow spectators" on: 302 to `online_stage_watch` of the round's day (`?obs=1` kept: a saved OBS browser source
 *   shows the Stage's cameras);
 * - off, but the Broadcast on with a YouTube stream: 302 to "Watch the broadcast" (`online_broadcast_watch`, venue-parts.md
 *   §3 "As built: B") - never for `?obs=1`;
 * - neither (the default): 404 - no public page at all, as for an event that never had one;
 * - a draft for anybody but its editors, a round without online timing: 404 as before (OnlineWatchGate).
 * Never cached, never indexed. The cleanup after the February events deletes it (docs/TODO.md).
 */
final class OnlineWatchController extends AbstractController
{
    public function __construct(
        private readonly OnlineWatchGate $onlineWatchGate,
        private readonly OnlineStageSettingsRepository $settingsRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/sledovat',
            'en' => '/en/online-rounds/{roundId}/watch',
            'es' => '/es/online-rounds/{roundId}/watch',
            'ja' => '/ja/online-rounds/{roundId}/watch',
            'fr' => '/fr/online-rounds/{roundId}/watch',
            'de' => '/de/online-rounds/{roundId}/watch',
        ],
        name: 'online_watch',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $roundId): Response
    {
        $round = $this->onlineWatchGate->open($roundId)->round;
        $competitionId = $round->competition->id->toString();

        $settings = $this->settingsRepository->ofCompetition($competitionId);
        $day = LiveVideoScope::hall($round)->value;
        $obs = $request->query->getBoolean('obs');

        if ($settings?->spectatorsAllowed === true) {
            $response = $this->redirectToRoute('online_stage_watch', ['competitionId' => $competitionId, 'day' => $day, ...($obs ? ['obs' => 1] : [])]);
        } elseif ($obs === false && $settings?->broadcastEnabled === true && YoutubeVideoId::fromLink($settings->youtubeUrl) !== null) {
            // No spectators, but the organiser's stream: "Watch the broadcast" (an OBS source never - it shows the stage)
            $response = $this->redirectToRoute('online_broadcast_watch', ['competitionId' => $competitionId, 'day' => $day]);
        } else {
            throw new NotFoundHttpException();
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * The organiser's YouTube stream as a link - only an https address on YouTube, anything else is not linked
     */
    public static function youtubeLink(null|string $url): null|string
    {
        if ($url === null || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');

        return $host === 'youtu.be' || $host === 'youtube.com' || str_ends_with($host, '.youtube.com') ? $url : null;
    }
}
