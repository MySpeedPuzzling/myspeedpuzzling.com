<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\BroadcastWatchDay;
use SpeedPuzzling\Web\Results\RoundStopwatchState;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Services\OnlineRounds\SharedAnswers;
use SpeedPuzzling\Web\Services\OnlineRounds\StageWatchState;

/**
 * What "Watch the broadcast" shows of an event day besides the organiser's stream (venue-parts.md §3 "As built: B",
 * design §6.4, §7) - the page's first paint and its `…/state`:
 * - `video`: the stream's YouTube id (BroadcastWatchDay::$video) - the page builds the thumbnail and the embed from it;
 * - `embeddable`: false = "Allow embedding" is off on YouTube - the page links out to YouTube, never builds the player;
 * - `round`: the day's round now, its name and clock (RoundStopwatchState);
 * - `results`: the live board of that round (OnlineBoard, the shared answer) as "Watch the stage" shows it
 *   (StageWatchState::results(): official and just finished rows, at most StageWatchState::RESULTS_ROWS), named by
 *   OnlinePeople::forStageWatch() - a private player has the organiser's name for everybody, a signed-in viewer does not
 *   see a row with somebody blocked either way, never a participant id.
 *
 * Signed out = one answer for everybody, kept SHARED_SECONDS and forgotten with the board's generation: 200 viewers
 * reading after a signal cost one build. Signed in = built for the viewer. No RealtimeKit, no cap: YouTube serves the video.
 *
 * @phpstan-type BroadcastWatchAnswer array{video: string, embeddable: bool, round: array{name: string, clock: array<string, mixed>}, results: list<array{place: null|int, who: string, seconds: null|int}>}
 */
final readonly class BroadcastWatchState
{
    public const string KEY_PREFIX = 'online_broadcast_watch.v2.';
    public const int SHARED_SECONDS = 2;

    public function __construct(
        private OnlinePeople $onlinePeople,
        private OnlineBoard $onlineBoard,
        private SharedAnswers $sharedAnswers,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return BroadcastWatchAnswer
     */
    public function of(BroadcastWatchDay $watch, null|string $viewerPlayerId): array
    {
        if ($viewerPlayerId !== null) {
            return $this->build($watch, $viewerPlayerId);
        }

        $day = $watch->day;
        $roundNow = $day->roundNow($this->clock->now());

        /** @var BroadcastWatchAnswer */
        return $this->sharedAnswers->get(
            self::KEY_PREFIX . str_replace(':', '.', strtolower($day->scope)) . '.' . $day->stateHash() . '.' . ($watch->video->id ?? '') . ($watch->embeddable ? '' : '.out'),
            self::SHARED_SECONDS,
            [OnlineBoard::generationKey($roundNow->id->toString())],
            fn (): array => $this->build($watch, null),
        );
    }

    /**
     * @return BroadcastWatchAnswer
     */
    private function build(BroadcastWatchDay $watch, null|string $viewerPlayerId): array
    {
        $day = $watch->day;
        $now = $this->clock->now();
        $roundNow = $day->roundNow($now);
        $board = $this->onlineBoard->of($roundNow->id->toString());
        $names = $board === null || $board['rows'] === [] ? [] : $this->onlinePeople->forStageWatch($day->firstRound(), [], $viewerPlayerId)['names'];

        return [
            'video' => $watch->video->id ?? '',
            'embeddable' => $watch->embeddable,
            'round' => [
                'name' => $roundNow->name,
                'clock' => RoundStopwatchState::ofRound($roundNow, $now)->jsonSerialize(),
            ],
            'results' => $board === null ? [] : StageWatchState::results($board['rows'], $names),
        ];
    }
}
