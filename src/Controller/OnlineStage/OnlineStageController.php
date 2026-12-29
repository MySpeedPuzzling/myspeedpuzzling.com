<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use DateTimeImmutable;
use SpeedPuzzling\Web\Controller\AbstractRoundStopwatchController;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetOnlineAdvanceRounds;
use SpeedPuzzling\Web\Query\GetOnlineHostMessages;
use SpeedPuzzling\Web\Services\Stage\StageHostView;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineLiveState;
use SpeedPuzzling\Web\Services\SecretRevealPreview;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The hosts' stage of an event day (docs/features/online-competitions/venue-parts.md §3): what every compete page of the
 * day shows - a host speaking, slides, a shared screen, the results, a break - set here: scenes, Go live / Off air,
 * Join / Leave the stage, Next / Back, the slides (upload, order, "Not before the start", remove) and the host's own
 * camera, microphone and screen in the day's hall (assets/controllers/online_stage_controller.js). One device is in one
 * meeting: this page and, while the event's Broadcast is on, its director's page ("Broadcast", online_broadcast) are two
 * tabs, two pages.
 *
 * The event's hosts only (COMPETITION_EDIT + ONLINE_ROUNDS_MANAGE: another event's organiser 403) - a draft event too:
 * its stage is for its hosts only, no compete page shows it. Never cached; the video's SDK gets our host, never the page.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineStageController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly StageDays $stageDays,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly GetOnlineAdvanceRounds $getOnlineAdvanceRounds,
        private readonly StageHostView $stageHostView,
        private readonly GetOnlineHostMessages $getOnlineHostMessages,
        private readonly ClockInterface $clock,
        private readonly OnlineStageSettingsRepository $settingsRepository,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly OnlineLiveState $onlineLiveState,
        private readonly SecretRevealPreview $secretRevealPreview,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/scena',
            'en' => '/en/online-competitions/{competitionId}/stage',
            'es' => '/es/online-competitions/{competitionId}/stage',
            'ja' => '/ja/online-competitions/{competitionId}/stage',
            'fr' => '/fr/online-competitions/{competitionId}/stage',
            'de' => '/de/online-competitions/{competitionId}/stage',
        ],
        name: 'online_stage',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $competition = $this->competitionRepository->get($competitionId);
        $competitionId = $competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        // From a round (the control room's "Studio"): that round's day
        $scope = $request->query->getString('day');
        $roundId = $request->query->getString('round');

        if ($scope === '' && $roundId !== '') {
            foreach ($this->stageDays->allOf($competitionId) as $one) {
                if (in_array(strtolower($roundId), $one->roundIds(), true)) {
                    $scope = $one->scope;
                }
            }
        }

        $day = $this->stageDays->pick($competitionId, $scope === '' ? null : $scope);
        $video = $day !== null && $this->liveVideoSettings->isAvailable();
        // With live video, the puzzle card of the day's round now (StageHostView `puzzle` paints it): its round's zone, and
        // its room kept from the first paint while it shows a card - nothing moves when the first state paints it
        $now = $this->clock->now();
        $puzzleRound = $video ? $day->roundNow($now) : null;
        // The hosts' messages box: the round asked for (`?round=`, the box's links on a day of several rounds), else the one
        // that runs, else the last one started - as the counts and the Results preview
        $messagesRound = $day?->roundNow($now);
        // The clock with "Start in 10 s": the round asked for, else the one running, else the next to start
        $clockRound = $day?->roundToStart($now);

        foreach ($day === null ? [] : $day->rounds as $dayRound) {
            if (strtolower($dayRound->id->toString()) === strtolower($roundId)) {
                $messagesRound = $dayRound;
                $clockRound = $dayRound;
            }
        }

        $response = $this->render('online_stage/page.html.twig', [
            'competition' => $competition,
            'day' => $day,
            'days' => $this->stageDays->allOf($competitionId),
            'video' => $video,
            'clock' => $clockRound === null ? null : $this->clock($clockRound, $now),
            'puzzle_zone' => $puzzleRound?->displayTimezone(),
            // The round's one puzzle = a card, named or held back (several or none: no card)
            'puzzle_card' => $puzzleRound !== null && count($puzzleRound->roundPuzzles) === 1,
            // Solved in advance and held until a round of the day has ended (venue-parts.md §7) - said beside the scenes
            'advance_held' => $day === null ? 0 : array_sum(array_map($this->getOnlineAdvanceRounds->held(...), $day->roundIds())),
            'topic' => StageSignal::hostsTopic($competitionId),
            'lounge_topic' => LoungeSignal::hostsTopic($competitionId),
            'counts' => $day === null ? null : $this->stageHostView->countsOf($day),
            'messages_round' => $messagesRound,
            'messages' => $messagesRound === null ? null : $this->getOnlineHostMessages->ofRound($messagesRound->id->toString(), RoundClock::fromRound($messagesRound, $this->clock->now())->startedAtMs),
            // The "Broadcast" tab beside "Stage" (design §4.2)
            'broadcast_on' => $this->settingsRepository->switchesOf($competitionId)->broadcastEnabled,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        return $response;
    }

    /**
     * What templates/online_stage/_clock.html.twig draws - the control room's own state and reveal list of the round
     * (OnlineControlRoomController), null for a round whose online timing is gone
     *
     * @return null|array{round: CompetitionRound, online_round: OnlineRound, state: array<string, mixed>, csrf_token_id: string, reveal: array<mixed>, reveal_hash: null|string, reveal_unboxed: array<mixed>}
     */
    private function clock(CompetitionRound $round, DateTimeImmutable $now): null|array
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($round->id->toString());

        if ($onlineRound === null) {
            return null;
        }

        $reveal = $this->secretRevealPreview->byStopwatchStart($round, $now);

        return [
            'round' => $round,
            'online_round' => $onlineRound,
            // Without the people: the card draws a clock, and who solved in advance is said on the control room only
            // (venue-parts.md §7 "The secret")
            'state' => [...$this->onlineLiveState->forRound($round, $onlineRound), 'participants' => []],
            'csrf_token_id' => AbstractRoundStopwatchController::CSRF_TOKEN_ID,
            'reveal' => $reveal,
            'reveal_hash' => $reveal !== [] ? SecretRevealPreview::stopwatchStartHash($reveal, $round) : null,
            'reveal_unboxed' => $reveal !== [] ? SecretRevealPreview::unboxedPuzzleIds($round) : [],
        ];
    }
}
