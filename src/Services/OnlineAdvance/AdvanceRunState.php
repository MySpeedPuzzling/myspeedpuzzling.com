<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Query\GetOnlineTimelapseVideos;
use SpeedPuzzling\Web\Repository\OnlineAdvanceEventRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Repository\OnlineTimelapseVideoRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseViewer;
use SpeedPuzzling\Web\Value\OnlineAdvanceOutcome;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * What the page of a solve recorded in advance knows (docs/features/online-competitions/venue-parts.md §7,
 * assets/online/advance_flow.js) - read fresh at every request, never cached. Nothing here names the puzzle (the person
 * holds its box) nor the host who decided.
 */
final readonly class AdvanceRunState
{
    public function __construct(
        private AdvanceSolving $advanceSolving,
        private AdvanceRunResult $advanceRunResult,
        private AdvanceRunOnProfile $advanceRunOnProfile,
        private OnlineAdvanceEventRepository $eventRepository,
        private OnlineEntryMediaRepository $mediaRepository,
        private OnlineTimelapseVideoRepository $videoRepository,
        private GetOnlineTimelapseVideos $getOnlineTimelapseVideos,
        private OnlineTimelapseViewer $onlineTimelapseViewer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function of(OnlineRound $onlineRound, CompetitionParticipant $participant): array
    {
        $round = $onlineRound->round;
        $runs = $this->advanceSolving->runsOf($round->id->toString(), $participant);
        $run = $runs[0] ?? null;

        return [
            'round' => [
                'id' => $round->id->toString(),
                'name' => $round->name,
                'minutesLimit' => $round->minutesLimit,
                'startsAtMs' => RoundClock::milliseconds($round->startsAt),
            ],
            // What stands in the way of a new start - of no meaning for a run that has started
            'problem' => $this->advanceSolving->problem($onlineRound, $participant),
            'from' => $onlineRound->advanceFrom?->format('Y-m-d'),
            'frameEveryMs' => AdvanceRunEvidence::frameEveryMs($round->minutesLimit),
            'asksFirstTry' => self::asksFirstTry($participant),
            'run' => $run === null ? null : $this->run($run, $participant),
            'goneRuns' => self::gone($runs),
        ];
    }

    /**
     * "Was this your first try?" is about the result on a profile: only of somebody proven to be an account's player, who did
     * not turn that off (as the window after a live round - OnlineProfileWindow)
     */
    public static function asksFirstTry(CompetitionParticipant $participant): bool
    {
        return $participant->isProvenToBeThePlayers() && $participant->player?->userId !== null && $participant->onlineResultToProfile !== false;
    }

    /**
     * The runs that count no more and never will again - dropped, or another one was begun after them: the device takes their
     * pictures off (assets/online/advance_store.js). Another try only given is no reason yet: nothing has been begun.
     *
     * @param list<OnlineAdvanceRun> $runs the newest first
     * @return list<string>
     */
    private static function gone(array $runs): array
    {
        $gone = [];

        foreach ($runs as $index => $run) {
            if ($index > 0 || $run->status === OnlineAdvanceRunStatus::Dropped) {
                $gone[] = $run->id->toString();
            }
        }

        return $gone;
    }

    /**
     * @return array<string, mixed>
     */
    private function run(OnlineAdvanceRun $run, CompetitionParticipant $participant): array
    {
        $outcome = OnlineAdvanceOutcome::of($run, $run->startedAtMs === null ? [] : $this->eventRepository->ofRun($run->id->toString()));
        $result = $run->sentAt === null ? null : $this->advanceRunResult->of($run);
        $prepared = $run->status === OnlineAdvanceRunStatus::Prepared;

        return [
            'id' => $run->id->toString(),
            'status' => $run->status->value,
            'code' => $prepared ? $run->code : null,
            'codeValidUntilMs' => $prepared ? RoundClock::milliseconds($run->codeMadeAt) + OnlineAdvanceRun::CODE_VALID_SECONDS * 1000 : null,
            'codeValid' => $prepared && $run->isCodeValid($this->clock->now()),
            // Asked again on the page when the server does not have it (StartAdvanceRunHandler)
            'consent' => $prepared === false || $this->eventRepository->hasConsent($run->id->toString()),
            'boxPicture' => $prepared ? $this->mediaRepository->boxPictureOf($run) !== null : true,
            'startedAtMs' => $run->startedAtMs,
            'endsAtMs' => $run->endsAtMs,
            'deviceId' => $run->deviceId,
            'finish' => $outcome->finish === null ? null : [
                'eventId' => $outcome->finish->eventId,
                'momentMs' => $outcome->finish->momentMs,
                'lastMomentMs' => $outcome->finish->lastMomentMs,
            ],
            'pieces' => $run->reportedPieces ?? $outcome->pieces,
            'measure' => ($run->reportedMeasure ?? $outcome->measure)?->value,
            'anotherTry' => $run->anotherTryAt !== null,
            // Their own, said to them only
            'reason' => $run->status === OnlineAdvanceRunStatus::Refused ? $run->reason : null,
            'official' => $run->releasedAt !== null,
            // The result that counts, once it is sent - until then the device knows its own taps best (advance_flow.js)
            'result' => $result === null ? null : ['seconds' => $result['seconds'], 'piecesPlaced' => $result['piecesPlaced'], 'piecesLeft' => $result['piecesLeft']],
            'firstTry' => $run->releasedAt === null ? $run->firstTry : $run->onlineEntry->resultFirstTry,
            // Once the result is there (or will not be): what it says now, in place of the question
            'onProfile' => self::asksFirstTry($participant) ? $this->advanceRunOnProfile->of($run, $participant) : null,
            'video' => $this->video($run),
        ];
    }

    /**
     * The person's own video, as soon as it is made (§11) - nobody else's page shows it before the result is official
     *
     * @return null|array{status: string, watchUrl: null|string, downloadUrl: null|string}
     */
    private function video(OnlineAdvanceRun $run): null|array
    {
        $video = $run->startedAtMs === null ? null : $this->videoRepository->ofRun($run->onlineEntry->id->toString(), $run->startedAtMs);
        $view = $video === null ? null : $this->getOnlineTimelapseVideos->get($video->id->toString());

        return $view === null ? null : [
            'status' => $view->status->value,
            'watchUrl' => $this->onlineTimelapseViewer->watchUrl($view),
            'downloadUrl' => $this->onlineTimelapseViewer->downloadUrl($view),
        ];
    }
}
