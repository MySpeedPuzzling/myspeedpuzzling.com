<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\OnlineStageWatchDay;
use SpeedPuzzling\Web\Results\RoundStopwatchState;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Value\StageSourceKind;

/**
 * What the public "Watch the stage" page shows of an event day (venue-parts.md §3 "As built: S") - `…/state` and
 * `…/people` of OnlineStageWatch*Controller:
 *
 * - `stage`: OnlineStageView::forPublic() (no draft, no participant id, no player), then **filtered by the people answer
 *   of this viewer**: a guest it does not name (blocked either way) leaves the answer, a host it does not name (the viewer
 *   blocked them) keeps the voice but neither picture nor id - `{kind: "host", video: null, hidden: true}`, as on the
 *   compete pages. So a page that draws only what the answer lists can draw nobody it must not;
 * - `results`: the live board of the day's round now (OnlineBoard, the shared answer), as the stage's Results scene
 *   shows it (stage_results.js): official and just finished rows only, at most RESULTS_ROWS, a row with somebody this
 *   viewer may not see left out (the places around it keep their numbers), names from OnlinePeople::forStageWatch() -
 *   never a participant id;
 * - `round`: its name and clock (RoundStopwatchState) - the page counts it on with `serverNowMs`.
 *
 * Signed out = the same answer for everybody, kept SHARED_SECONDS in the shared cache and forgotten with the stage's and
 * the board's generations (SharedAnswers): 200 spectators reading after a signal cost one build. Signed in = built for the
 * viewer (one statement for their blocks).
 *
 * @phpstan-import-type StageAnswer from OnlineStageView
 * @phpstan-type StageWatchPeople array{people: list<array{id: string, video: string, name: string, country: null|string, avatar: null|string}>, hosts: list<array{video: string, name: null|string}>}
 * @phpstan-type StageWatchAnswer array{stage: null|StageAnswer, live: bool, round: array{name: string, clock: array<string, mixed>}, results: list<array{place: null|int, who: string, seconds: null|int}>, people: StageWatchPeople}
 */
final readonly class StageWatchState
{
    public const string KEY_PREFIX = 'online_stage_watch.v1.';
    public const int SHARED_SECONDS = 2;
    public const int RESULTS_ROWS = 10;
    private const array SHOWN_ROWS = [OnlineBoard::OFFICIAL, OnlineBoard::JUST_NOW];

    public function __construct(
        private OnlineStageView $onlineStageView,
        private OnlinePeople $onlinePeople,
        private OnlineBoard $onlineBoard,
        private SharedAnswers $sharedAnswers,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return StageWatchAnswer
     */
    public function of(OnlineStageWatchDay $watch, null|string $viewerPlayerId): array
    {
        if ($viewerPlayerId !== null) {
            return $this->build($watch, $viewerPlayerId);
        }

        $day = $watch->day;
        $roundNow = $day->roundNow($this->clock->now());

        /** @var StageWatchAnswer */
        return $this->sharedAnswers->get(
            self::KEY_PREFIX . self::cacheKey($day->scope) . '.' . $day->stateHash(),
            self::SHARED_SECONDS,
            [
                OnlineStageView::GENERATION_KEY_PREFIX . self::cacheKey($day->scope),
                OnlineBoard::generationKey($roundNow->id->toString()),
            ],
            fn (): array => $this->build($watch, null),
        );
    }

    /**
     * @return StageWatchAnswer
     */
    private function build(OnlineStageWatchDay $watch, null|string $viewerPlayerId): array
    {
        $day = $watch->day;
        $now = $this->clock->now();
        $roundNow = $day->roundNow($now);
        // The guests standing, server side only (participant ids): who the people answer may name
        $guests = $this->onlineStageView->of($day)['guests'] ?? [];
        $people = $this->onlinePeople->forStageWatch($day->firstRound(), $guests, $viewerPlayerId);
        $stage = $this->onlineStageView->forPublic($day, $watch->competition);

        if ($stage !== null) {
            $stage = self::shownTo($stage, $people);
        }

        $board = $this->onlineBoard->of($roundNow->id->toString());

        return [
            'stage' => $stage,
            'live' => $stage['live'] ?? false,
            'round' => [
                'name' => $roundNow->name,
                'clock' => RoundStopwatchState::ofRound($roundNow, $now)->jsonSerialize(),
            ],
            'results' => $board === null ? [] : self::results($board['rows'], $people['names']),
            'people' => ['people' => $people['people'], 'hosts' => $people['hosts']],
        ];
    }

    /**
     * @param StageAnswer $stage
     * @param array{people: list<array{video: string, ...}>, hosts: list<array{video: string, ...}>, ...} $people
     * @return StageAnswer
     */
    public static function shownTo(array $stage, array $people): array
    {
        $guests = array_column($people['people'], 'video');
        $hosts = array_column($people['hosts'], 'video');
        $hostRef = static function (array $ref) use ($hosts): array {
            if ($ref['kind'] === StageSourceKind::Host->value && $ref['video'] !== null && !in_array($ref['video'], $hosts, true)) {
                return ['kind' => StageSourceKind::Host->value, 'video' => null, 'hidden' => true];
            }

            return $ref;
        };

        $stage['speaker'] = $stage['speaker'] === null ? null : $hostRef($stage['speaker']);
        $stage['screen'] = $stage['screen'] === null ? null : $hostRef($stage['screen']);
        $stage['cameras'] = array_map($hostRef, $stage['cameras']);
        $stage['spotlight'] = array_values(array_filter(
            array_map($hostRef, $stage['spotlight']),
            static fn (array $ref): bool => $ref['kind'] !== StageSourceKind::Participant->value
                || ($ref['video'] !== null && in_array($ref['video'], $guests, true)),
        ));
        // Ids of the people - a page of the release before reads `quiet`; nobody outside the event needs either
        $stage['quiet'] = [];
        $stage['guests'] = [];

        return $stage;
    }

    /**
     * The board's order and places already rank a result in extra time after those in time (OfficialResultsRanking);
     * the page shows no mark of its own for it
     *
     * @param list<array{ids: list<string>, state: string, place: null|int, seconds: null|int, pieces: null|int, inExtraTime?: true, solvedOffline?: true}> $rows
     * @param array<string, string> $names participant id → the name this viewer may see
     * @return list<array{place: null|int, who: string, seconds: null|int}>
     */
    public static function results(array $rows, array $names): array
    {
        $shown = [];

        foreach ($rows as $row) {
            if (count($shown) >= self::RESULTS_ROWS) {
                break;
            }

            if (!in_array($row['state'], self::SHOWN_ROWS, true) || $row['ids'] === []) {
                continue;
            }

            $who = [];

            foreach ($row['ids'] as $id) {
                $name = $names[strtolower($id)] ?? null;

                if ($name === null || $name === '') {
                    continue 2;
                }

                $who[] = $name;
            }

            $shown[] = ['place' => $row['place'], 'who' => implode(' + ', $who), 'seconds' => $row['seconds']];
        }

        return $shown;
    }

    /**
     * A cache key may not hold `:` (PSR-6's reserved characters) - OnlineStageView's own rule, so the generation matches
     */
    private static function cacheKey(string $scope): string
    {
        return str_replace(':', '.', strtolower($scope));
    }
}
