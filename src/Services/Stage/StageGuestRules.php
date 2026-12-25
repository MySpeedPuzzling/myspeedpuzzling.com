<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetOnlineCameraDevices;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Who may be asked to the stage and step onto it (venue-parts.md §3 "People on the stage") - asked by AskToStage and by
 * the guest's "Join" (AnswerStageInvite) alike, under the lounge's lock, with the board read fresh. **The lounge's own
 * rule, nothing of its own** (a camera's: ShowLoungeCameraHandler):
 *
 * - `draft_team_only`: the event is a draft and the person's link is not its team's (StageDraftTeam - the Stage of a
 *   draft is the team's rehearsal, nobody else sees it, Jan 2026-12-25);
 * - `closed` outside the stage's window only (StageGuests::isWithinWindow(): before the day's first start, after its
 *   end - a host's "Close the lounge" is no reason, 2026-12-24),
 *   `taken_out`, `still_solving` (LoungeAccess::refusalOf(), and the read rule's window: a scheduled start a
 *   minute or less away - stillSolvingAmong()) - "Somebody still solving cannot be asked; the server refuses";
 *   in a round with extra time (extra-time.md) an entrant of the round without a standing finish on its board is still
 *   solving while the extra time runs (stillSolvingInExtraTime()) - "ended" is the limit there, people puzzle on;
 * - `solved_ahead`: their camera stays off until a round they solved in advance has ended (AdvanceCamera);
 * - `not_in_room`: no id in the day's hall (LiveVideoKeys::hallIdentityOf() - a simple timer, no entry, no key yet):
 *   nobody could see or hear them;
 * - `camera_not_ready`: no device of theirs that can go on air is here (cameraDeviceIsHere() - never "I'm ready" on a
 *   device, a pair's partner whose camera is the captain's phone, the phone gone); in a simple-timer round: no talking
 *   camera of theirs goes out now (talkingCameraIsOut(), A4 - their Lounge camera, turned on by their own tap).
 *
 * What holds on read is StageGuests (the same rule, asked where the stage is drawn).
 */
final readonly class StageGuestRules
{
    public const string CAMERA_NOT_READY = 'camera_not_ready';
    public const string DRAFT_TEAM_ONLY = 'draft_team_only';

    public function __construct(
        private LoungeDays $loungeDays,
        private LoungeAccess $loungeAccess,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private AdvanceCamera $advanceCamera,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineBoard $onlineBoard,
        private GetOnlineCameraDevices $getOnlineCameraDevices,
        private OnlinePresence $onlinePresence,
        private ClockInterface $clock,
        private OnlineLoungeCameraRepository $onlineLoungeCameraRepository,
        private StageDraftTeam $stageDraftTeam,
    ) {
    }

    /**
     * The day of the scope - null when the round is not one of its rounds
     */
    public function dayOf(string $competitionId, string $scope, CompetitionRound $round): null|LoungeDay
    {
        $day = $this->loungeDays->ofScope($competitionId, $scope);

        return $day !== null && in_array(strtolower($round->id->toString()), $day->roundIds(), true) ? $day : null;
    }

    /**
     * @throws StudioInviteRefused
     */
    public function assertMayStand(LoungeDay $day, CompetitionParticipant $participant, CompetitionRound $round, null|string $identity): void
    {
        // A draft's stage is its team's alone: nobody else is asked onto it, nor stands there
        if ($this->stageDraftTeam->mayHaveStage($round->competition, $participant) === false) {
            throw StudioInviteRefused::because(self::DRAFT_TEAM_ONLY);
        }

        $participantId = $participant->id->toString();
        $entered = $this->participantRoundRepository->findOfParticipantInRound($participantId, $round->id->toString()) !== null;
        $refusal = $this->loungeAccess->refusalOf($day, $participant, $round, $entered, fresh: true);

        // The stage's window, not the lounge's switch (StageGuests::isWithinWindow()): a lounge a host closed still has a
        // stage - who is taken out or still solving is asked again here, as refusalOf() stopped at `closed`
        if ($refusal === 'closed' && StageGuests::isWithinWindow($day, $this->clock->now())) {
            $refusal = $this->loungeAccess->isTakenOut($participant)
                ? 'taken_out'
                : ($this->loungeAccess->isFilmingInAdvance($participant) || $this->loungeAccess->isStillSolving($participant, $round, $entered, fresh: true) ? 'still_solving' : null);
        }

        if ($refusal === null && ($this->loungeAccess->stillSolvingAmong($day, [$participantId]) !== [] || ($entered && $this->stillSolvingInExtraTime($participantId, $round)))) {
            $refusal = 'still_solving';
        }

        if ($refusal !== null) {
            throw StudioInviteRefused::because($refusal);
        }

        if ($this->advanceCamera->staysOffNowFor($participantId) !== null) {
            throw StudioInviteRefused::because(StudioInviteRefused::SOLVED_AHEAD);
        }

        if ($identity === null) {
            throw StudioInviteRefused::because('not_in_room');
        }

        // A simple-timer round has no puzzle camera: only a talking camera that goes out now is one (A4)
        $cameraHere = $this->onlineRoundRepository->ofRound($round->id->toString())?->usesCamera() === false
            ? $this->talkingCameraIsOut($day, $participantId)
            : $this->cameraDeviceIsHere($day, $participantId);

        if ($cameraHere === false) {
            throw StudioInviteRefused::because(self::CAMERA_NOT_READY);
        }
    }

    /**
     * A simple-timer round (venue-parts.md §3 "As built: A4"): "I'm ready" opens no camera there, so a device holding the
     * entry proves nothing. Their camera is real only while their Lounge camera is shown (OnlineLoungeCamera, turned on by
     * their own tap after the browser's permission) and the device it was turned on from beats now **with a connection
     * in the hall reported within GONE_AFTER_MS** - its page reports one only while it publishes a camera there
     * (compete_video_runtime.js ownConnection(); presence keeps the last one, `connectionAtMs` says when it came). The
     * page asks its own question on top: Join only while the camera is open there (compete_video_page.js canStand()).
     * Presence that does not answer is no reason to refuse, as above.
     */
    private function talkingCameraIsOut(LoungeDay $day, string $participantId): bool
    {
        $camera = $this->onlineLoungeCameraRepository->of($day->scope, $participantId);

        if ($camera === null || !$camera->isShown() || $camera->presenceKey === null) {
            return false;
        }

        try {
            $seen = $this->onlinePresence->devicesOfPeople($day->competitionId, [strtolower($participantId)])[strtolower($participantId)][$camera->presenceKey] ?? null;
        } catch (\Throwable) {
            return true;
        }

        $nowMs = RoundClock::milliseconds($this->clock->now());

        return $seen !== null
            && $seen['connection'] !== null
            && $seen['connectionAtMs'] !== null
            && $nowMs - $seen['lastMs'] <= OnlinePresence::GONE_AFTER_MS
            && $nowMs - $seen['connectionAtMs'] <= OnlinePresence::GONE_AFTER_MS;
    }

    /**
     * Whether a device of theirs can go on air for the stage now: the device holding an entry of theirs on the day (its
     * "I'm ready", OnlineEntry::$activeDeviceId - the one the hall gives the camera role, compete_video.js hallPlan()) is
     * here (OnlinePresence, as LoungeCameraDevices). Nobody's device holds one (never ready, a pair's partner whose
     * entry is the captain's phone), or it is gone: nobody would see or hear them - "everybody sees you" would be a lie.
     * Presence that does not answer is no reason to refuse (telemetry: unknown is not gone, LiveVideoVoices).
     */
    private function cameraDeviceIsHere(LoungeDay $day, string $participantId): bool
    {
        $participantId = strtolower($participantId);
        $devices = array_values($this->getOnlineCameraDevices->ofPeople([$participantId], $day->roundIds())[$participantId] ?? []);

        if ($devices === []) {
            return false;
        }

        try {
            $seen = $this->onlinePresence->devicesOfPeople($day->competitionId, [$participantId])[$participantId] ?? [];
        } catch (\Throwable) {
            return true;
        }

        $nowMs = RoundClock::milliseconds($this->clock->now());

        foreach ($devices as $device) {
            $lastMs = $seen[$device]['lastMs'] ?? null;

            if ($lastMs !== null && $nowMs - $lastMs <= OnlinePresence::GONE_AFTER_MS) {
                return true;
            }
        }

        return false;
    }

    /**
     * The round's limit has passed, its extra time still runs, and the board (fresh) holds no row of theirs - no finish
     * that stands, no official result, no pieces: they keep going (doing nothing is keeping going, OnlineExtraTime)
     */
    private function stillSolvingInExtraTime(string $participantId, CompetitionRound $round): bool
    {
        $roundId = $round->id->toString();
        $onlineRound = $this->onlineRoundRepository->ofRound($roundId);

        if ($onlineRound === null || RoundClock::ofOnlineRound($onlineRound, $this->clock->now())->isInExtraTime() === false) {
            return false;
        }

        $participantId = strtolower($participantId);

        foreach ($this->onlineBoard->fresh($roundId)['rows'] ?? [] as $row) {
            if (in_array($participantId, $row['ids'], true)) {
                return false;
            }
        }

        return true;
    }
}
