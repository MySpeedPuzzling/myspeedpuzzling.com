<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineLoungeCamera;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\ShowLoungeCamera;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Camera" in the lounge (docs/features/online-competitions/venue-parts.md §4 "As built: F2") - the voices' rule
 * (AskToSpeakHandler) for cameras, under the lounge's lock:
 *
 * 1. Who gets in (LoungeAccess, the board read fresh): `closed`, `taken_out` (a ban too), `still_solving` are refused -
 *    also an entrant of a round whose scheduled start is a minute or less away (the read rule's window).
 *    Whoever solves a round in advance that has not ended: `solved_ahead` (AdvanceCamera).
 * 2. Without a number in the day's rooms (no video for them - a simple timer, no entry) nobody could see it: `not_in_room`.
 * 3. A host stopped their camera: `camera_stopped` until a host allows it again.
 *    Another device of theirs holds the camera that is in the hall now (LoungeCameraDevices): `not_camera_device`.
 * 4. "Hands only" covers cameras: no camera opens by itself then (`hands_only`) - unless their voice is open (a host let
 *    them speak, or it was open before). Cameras already shown stay, as open microphones do.
 * 5. Else the camera is shown (or stays). No cap of its own: what a page receives is limited by the page (16 tiles on a
 *    computer, 4 on a phone, only the shown page subscribed - lounge_panel.js).
 */
#[AsMessageHandler]
readonly final class ShowLoungeCameraHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionRoundRepository $roundRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineLoungeCameraRepository $onlineLoungeCameraRepository,
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private LiveVideoVoices $liveVideoVoices,
        private LoungeDays $loungeDays,
        private LoungeAccess $loungeAccess,
        private LoungeVenue $loungeVenue,
        private AdvanceCamera $advanceCamera,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LoungeRefused
     */
    public function __invoke(ShowLoungeCamera $message): true
    {
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
        $round = $this->roundRepository->get($message->roundId);
        $day = $this->loungeDays->ofScope($message->competitionId, $message->scope) ?? throw new LoungeRefused('closed');
        $participantId = $participant->id->toString();
        $entered = $this->participantRoundRepository->findOfParticipantInRound($participantId, $round->id->toString()) !== null;
        $refusal = $this->loungeAccess->refusalOf($day, $participant, $round, $entered, fresh: true);

        // The read rule's window too (LoungeAccess::solvingRoundsOf(): a scheduled start SOLVING_BEFORE_START_MS near) -
        // else "Camera on" would answer done while no answer shows it
        if ($refusal === null && $this->loungeAccess->stillSolvingAmong($day, [$participantId]) !== []) {
            $refusal = 'still_solving';
        }

        if ($refusal !== null) {
            throw new LoungeRefused($refusal);
        }

        // Before "no video": the true reason for whoever solved their round in advance
        if ($this->advanceCamera->staysOffNowFor($participantId) !== null) {
            throw new LoungeRefused('solved_ahead');
        }

        // Their round is without the box picture and not over: nobody would see it (LoungeAccess::withoutCameraAmong())
        if ($this->loungeAccess->tablesKeptBackAmong($day, [$participantId]) !== []) {
            throw new LoungeRefused('camera_waits');
        }

        if ($message->identity === null) {
            throw new LoungeRefused('not_in_room');
        }

        $scope = strtolower($day->scope);
        $camera = $this->onlineLoungeCameraRepository->of($scope, $participantId);

        if ($camera !== null && $camera->isStopped()) {
            throw new LoungeRefused('camera_stopped');
        }

        // Another device of theirs is in the hall with the camera of another round of the day - both under one video id
        if ($this->loungeVenue->cameraIsElsewhere($day, $participantId, $round->id->toString(), $message->deviceId)) {
            throw new LoungeRefused('not_camera_device');
        }

        $now = $this->clock->now();
        $presenceRoundId = strtolower($round->id->toString());
        $presenceKey = $message->deviceId;

        // Shown from this very page: stays. From another one (a later round's link, another device), or from a device that
        // was gone meanwhile: shown anew from here - a row whose device is gone is never shown, and would keep the camera
        // off for good
        if ($camera !== null && $camera->isShown()) {
            if (!$camera->isFrom($message->identity, $presenceRoundId, $presenceKey) || $this->loungeVenue->cameraIsGone($camera)) {
                $camera->shownAgainFrom($message->identity, $presenceRoundId, $presenceKey, $now);
            }

            return true;
        }

        if ($day->handsForced()) {
            $voice = $this->liveVideoVoiceRepository->ofParticipant($day->scope, $participantId);

            if (
                $voice === null
                || $this->liveVideoVoices->isGone($voice, RoundClock::milliseconds($now))
                || $this->loungeAccess->countingAmong($day, [$voice]) === []
            ) {
                throw new LoungeRefused('hands_only');
            }
        }

        // Turned off by them before: on again, the same row
        if ($camera !== null) {
            $camera->shownAgainFrom($message->identity, $presenceRoundId, $presenceKey, $now);

            return true;
        }

        $this->onlineLoungeCameraRepository->save(new OnlineLoungeCamera(
            id: Uuid::uuid7(),
            competition: $participant->competition,
            scope: $scope,
            participant: $participant,
            customParticipantId: $message->identity,
            shownAt: $now,
            presenceRoundId: $presenceRoundId,
            presenceKey: $presenceKey,
        ));

        return true;
    }
}
