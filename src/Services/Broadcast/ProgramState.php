<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetBroadcastWallConsents;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeWall;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Value\BroadcastOverlays;
use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\BroadcastProgram;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;

/**
 * What the program page for OBS reads (`online_program_state`, venue-parts.md §3 "As built: B", design
 * stage-and-broadcast.md §7) - a page without a viewer, so only public forms:
 * - `stage`: the day's broadcast through OnlineStageView::forPublic() (no participant id in a reference, no player, nothing
 *   of whom the director hid), null before the director's first click;
 * - `voices`: whom the page plays - exact video ids, empty while off air (OnlineStageView's broadcast `voices`), never
 *   the hall's list;
 * - `overlays`, the round's `clock` (extra time included), `results` = the shared board of the round now, the first
 *   RESULTS_ROWS rows (ids only - names from `…/people`), only while a scene or the strip shows them;
 * - `wall`: the Live scene's puzzle cameras - LoungeWall::forProgram() (only whose camera may be broadcast);
 * - `serverNowMs`, `day`.
 * Off air only the frame: no stage, voices, results or wall, but `offAir` {name, logo} for the neutral card.
 * Never the link (the page has it in its own address), never a player id.
 *
 * people(): the names for it - OnlinePeople::forProgram() of whom this answer may show.
 *
 * @phpstan-import-type OnlineBoardAnswer from OnlineBoard
 */
final readonly class ProgramState
{
    public const int RESULTS_ROWS = 10;

    public function __construct(
        private OnlineStageView $onlineStageView,
        private BroadcastHostView $hostView,
        private OnlineBoard $onlineBoard,
        private LoungeWall $loungeWall,
        private GetBroadcastWallConsents $wallConsents,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlinePeople $onlinePeople,
        private ClockInterface $clock,
        private ImageThumbnailTwigExtension $thumbnails,
    ) {
    }

    /** The event's logo before the director's first click (the stage answer carries it after) */
    private function logoOf(BroadcastProgram $program): null|string
    {
        $logo = EventLogo::ofCompetition($program->competition)?->path;

        return $logo === null ? null : $this->thumbnails->thumbnailUrl($logo, 'puzzle_small');
    }

    /**
     * @return array<string, mixed>
     */
    public function of(BroadcastProgram $program): array
    {
        $stage = $this->onlineStageView->forPublic($program->day, $program->competition, StageKind::Broadcast);
        $overlays = $stage['overlays'] ?? BroadcastOverlays::fromStored([])->answer();
        $live = ($stage['live'] ?? false) === true;

        // Off air the stream shows a calm neutral frame - never the scene, a slide, the results or a camera the director
        // left on (design §4.2): "Starting soon", or the event's name and logo with that overlay off (program_page.js)
        if ($live === false) {
            return [
                'serverNowMs' => RoundClock::milliseconds($this->clock->now()),
                'day' => $program->day->scope,
                'stage' => null,
                'live' => false,
                'voices' => [],
                'overlays' => $overlays,
                'results' => null,
                'wall' => [],
                'clock' => $this->hostView->clockNow($program->day),
                'offAir' => [
                    'name' => $program->competition->name,
                    'logo' => is_string($stage['logo'] ?? null) ? $stage['logo'] : $this->logoOf($program),
                ],
            ];
        }

        $scene = $stage['scene'] ?? null;
        $showsResults = in_array($scene, [StageScene::Results->value, StageScene::Live->value], true) || ($overlays['results'] ?? false) === true;

        return [
            'serverNowMs' => RoundClock::milliseconds($this->clock->now()),
            'day' => $program->day->scope,
            'stage' => $stage,
            'live' => true,
            'voices' => $stage['voices'] ?? [],
            'overlays' => $overlays,
            'results' => $showsResults ? $this->results($program) : null,
            'wall' => $scene === StageScene::Live->value ? $this->wall($program) : [],
            'clock' => $this->hostView->clockNow($program->day),
        ];
    }

    /**
     * @return array{people: list<array<string, mixed>>, hosts: list<array{video: string, name: null|string}>}
     */
    public function people(BroadcastProgram $program): array
    {
        $round = $program->day->roundNow($this->clock->now());
        $stage = $this->onlineStageView->of($program->day, StageKind::Broadcast);

        // Off air the program shows nobody (of())
        if ($stage === null || $stage['live'] === false) {
            return $this->onlinePeople->forProgram($round, []);
        }

        $ids = [
            // The guests standing - on air only while the broadcast is (the answer's `spotlight`)
            ...$stage['guests'],
            ...array_column($this->wall($program), 'id'),
        ];

        foreach ($this->results($program)['board']['rows'] ?? [] as $row) {
            $ids = [...$ids, ...$row['ids']];
        }

        return $this->onlinePeople->forProgram($round, array_values(array_unique(array_map(strval(...), $ids))));
    }

    /**
     * @return null|array{round: null|string, board: OnlineBoardAnswer}
     */
    private function results(BroadcastProgram $program): null|array
    {
        $round = $program->day->roundNow($this->clock->now());
        $board = $this->onlineBoard->of($round->id->toString());

        if ($board === null) {
            return null;
        }

        $board = OnlineBoard::forPages($board);
        // Nobody's id beyond the rows drawn: not the rest of the board, not who did not start
        $board['rows'] = array_slice($board['rows'], 0, self::RESULTS_ROWS);
        $board['didNotStart'] = [];

        return ['round' => count($program->day->rounds) > 1 ? $round->name : null, 'board' => $board];
    }

    /**
     * @return list<array{kind: string, id: string}>
     */
    private function wall(BroadcastProgram $program): array
    {
        $round = $program->day->roundNow($this->clock->now());

        return $this->loungeWall->forProgram(
            $round,
            $this->onlineRoundRepository->ofRound($round->id->toString()),
            $this->wallConsents->ofRound($round->id->toString(), $program->broadcastEnabledAt, $this->clock->now()),
        );
    }
}
