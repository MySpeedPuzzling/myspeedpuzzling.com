<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineCameraModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineDetectionModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineExtraTimeLocked;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\OnlineVideoNotConfigured;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\AdminOnlineTiming;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundSettingsLiveUpdates;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A round's online timing - what its "Online timing" page does (OnlineRoundSettingsController), through the same
 * messages: turns it on when it is off (EnableOnlineRound, credited to INTERNAL_API_REVIEWER_PLAYER_ID - it also gives
 * every participant going without a personal link one), then saves the settings (UpdateOnlineRoundSettings).
 *
 * Body (all optional - a field left out keeps the round's value; a round just turned on has the page's defaults
 * `none` / `automatic` / `off` / `left` / `complete_required`, video off): `cameraMode` (required | none - join-link.md
 * §3.1), `confirmation` (review | automatic - §3.2), `detectionMode` (off | shadow | on), `unfinishedMeasure`
 * (left | placed), `missingPieceRule` (complete_required | penalty_5s), `videoEnabled`, `participantsSeeEachOther` (whether
 * the participants' pages show each other's puzzle cameras - what our pages show, never a promise that nobody else in the
 * video room can watch a camera: venue.md §2.2), `extraMinutes` (extra time after the limit, extra-time.md: null = off,
 * 1..60 - until the round's settings page has its row, the one way to set it).
 * The studio and recording are not on the page - kept as they are. Camera mode `none` (the simple timer) forces
 * detection off and every video switch off (OnlineRound::changeSettings()) - the answer shows what was stored. A body
 * asking for detection or video without naming `cameraMode` means the camera (`required`, with `review` unless
 * `confirmation` is named) while the round's clock waits.
 *
 * Refusals, all before anything is written: a round that cannot use online timing (an in-person event, not solo, a
 * pick round - OnlineTimingNotAvailable, 409), another finish detection from the round's start until a Reset
 * (OnlineDetectionModeLocked, 409 - the same mode is fine), another camera mode by the same rule (OnlineCameraModeLocked,
 * 409), another extra time by the same rule (OnlineExtraTimeLocked, 409), a change of the video switches while no media server is
 * configured (OnlineVideoNotConfigured, 422 - the page hides them then and keeps their values; sending the stored values
 * is fine). Drafts work like on the page.
 */
final class PutRoundOnlineTimingController extends AbstractController
{
    public const array FIELDS = ['detectionMode', 'unfinishedMeasure', 'missingPieceRule', 'videoEnabled', 'participantsSeeEachOther', 'cameraMode', 'confirmation', 'extraMinutes'];

    public function __construct(
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly OnlineRoundSettingsLiveUpdates $settingsLiveUpdates,
        private readonly ClockInterface $clock,
        #[Autowire(env: 'INTERNAL_API_REVIEWER_PLAYER_ID')]
        private readonly string $reviewerPlayerId,
    ) {
    }

    #[Route(
        path: '/internal-api/rounds/{roundId}/online-timing',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function __invoke(string $roundId, Request $request): JsonResponse
    {
        $round = $this->competitionRoundRepository->get($roundId);
        $roundId = $round->id->toString();
        $input = InternalApiInput::fromRequest($request, self::FIELDS);

        $detectionMode = self::enum($input, 'detectionMode', OnlineDetectionMode::class);
        $unfinishedMeasure = self::enum($input, 'unfinishedMeasure', OnlineUnfinishedMeasure::class);
        $missingPieceRule = self::enum($input, 'missingPieceRule', OnlineMissingPieceRule::class);
        $videoEnabled = $input->bool('videoEnabled');
        $participantsSeeEachOther = $input->bool('participantsSeeEachOther');
        $cameraMode = self::enum($input, 'cameraMode', OnlineCameraMode::class);
        $confirmation = self::enum($input, 'confirmation', OnlineConfirmation::class);
        // Left out = kept; null = off (0 for the message)
        $extraMinutes = $input->has('extraMinutes') ? ($input->int('extraMinutes', minimum: 1, maximum: OnlineRound::MAX_EXTRA_MINUTES) ?? 0) : null;
        $input->throwIfInvalid();

        $onlineRound = $this->onlineRoundRepository->ofRound($roundId);

        // What the round has now - or the page's defaults for a round about to be turned on (OnlineRound's own)
        $current = [
            'detectionMode' => $onlineRound->detectionMode ?? OnlineDetectionMode::Off,
            'unfinishedMeasure' => $onlineRound->unfinishedMeasure ?? OnlineUnfinishedMeasure::PiecesLeft,
            'missingPieceRule' => $onlineRound->missingPieceRule ?? OnlineMissingPieceRule::CompleteRequired,
            'videoEnabled' => $onlineRound->videoEnabled ?? false,
            'participantsSeeEachOther' => $onlineRound->participantsSeeEachOther ?? false,
        ];

        $detectionMode ??= $current['detectionMode'];
        $unfinishedMeasure ??= $current['unfinishedMeasure'];
        $missingPieceRule ??= $current['missingPieceRule'];
        $videoEnabled ??= $current['videoEnabled'];
        $participantsSeeEachOther ??= $current['participantsSeeEachOther'];

        // The page hides the video switches without a media server and keeps their values - a change asked for is refused
        if (
            $this->liveVideoSettings->isAvailable() === false
            && ($videoEnabled !== $current['videoEnabled'] || $participantsSeeEachOther !== $current['participantsSeeEachOther'])
        ) {
            throw new OnlineVideoNotConfigured();
        }

        // OnlineRound::detectionModeLockedAt()'s rule, asked before turning anything on (the handler refuses it too)
        $detectionLocked = RoundClock::fromRound($round, $this->clock->now())->isWaiting() === false;

        // A caller asking for a camera setting (detection, video) without naming the mode means the camera on the puzzle -
        // the simple timer would force them off (callers from before the join link name no mode). Never past the lock.
        $cameraAskedFor = $detectionMode !== OnlineDetectionMode::Off || $videoEnabled || $participantsSeeEachOther;

        if ($cameraMode === null && $cameraAskedFor && $detectionLocked === false && ($onlineRound?->usesCamera() ?? false) === false) {
            $cameraMode = OnlineCameraMode::Required;
            // ... with the organiser's review, as camera rounds had it (D4) - unless the caller named the confirmation
            $confirmation ??= OnlineConfirmation::Review;
        }

        if ($detectionLocked && $cameraMode !== null && $cameraMode !== ($onlineRound->cameraMode ?? OnlineCameraMode::None)) {
            throw new OnlineCameraModeLocked();
        }

        if ($detectionLocked && $detectionMode !== $current['detectionMode'] && ($onlineRound?->usesCamera() ?? false)) {
            throw new OnlineDetectionModeLocked();
        }

        // OnlineRound::extraTimeLockedAt() - the same rule
        if ($detectionLocked && $extraMinutes !== null && ($extraMinutes === 0 ? null : $extraMinutes) !== ($onlineRound->extraMinutes ?? null)) {
            throw new OnlineExtraTimeLocked();
        }

        $turnedOn = false;
        $linksGiven = 0;

        if ($onlineRound === null) {
            if ($this->reviewerPlayerId === '') {
                throw new BadRequestHttpException('INTERNAL_API_REVIEWER_PLAYER_ID is not configured - no player to turn online timing on as.');
            }

            // Refuses a round that cannot use online timing (OnlineTimingNotAvailable, 409)
            $envelope = $this->messageBus->dispatch(new EnableOnlineRound(
                competitionId: $round->competition->id->toString(),
                roundId: $roundId,
                actingPlayerId: $this->reviewerPlayerId,
            ));
            $given = $envelope->last(HandledStamp::class)?->getResult();
            $linksGiven = is_int($given) ? $given : 0;
            $turnedOn = true;

            $onlineRound = $this->onlineRoundRepository->ofRound($roundId);
            assert($onlineRound !== null);
        }

        $this->messageBus->dispatch(new UpdateOnlineRoundSettings(
            roundId: $roundId,
            detectionMode: $detectionMode,
            videoEnabled: $videoEnabled,
            participantsSeeEachOther: $participantsSeeEachOther,
            // Not on the page - kept as they are
            studioEnabled: $onlineRound->studioEnabled,
            recordingEnabled: $onlineRound->recordingEnabled,
            unfinishedMeasure: $unfinishedMeasure,
            missingPieceRule: $missingPieceRule,
            cameraMode: $cameraMode,
            confirmation: $confirmation,
            extraMinutes: $extraMinutes,
        ));

        // After the commit, like the page: the open participant pages fetch the settings (a Mercure failure is only logged)
        $this->settingsLiveUpdates->settingsChanged($roundId);

        return new JsonResponse([
            'roundId' => $roundId,
            'competitionId' => $round->competition->id->toString(),
            // Turned on by this request; how many participants got a personal link with it
            'turnedOn' => $turnedOn,
            'linksGiven' => $linksGiven,
            'detectionModeLocked' => $detectionLocked,
            'videoAvailable' => $this->liveVideoSettings->isAvailable(),
            'onlineTiming' => AdminOnlineTiming::fromOnlineRound($onlineRound)->toArray(),
        ]);
    }

    /**
     * @template T of \BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return null|T
     */
    private static function enum(InternalApiInput $input, string $field, string $enum): null|\BackedEnum
    {
        if ($input->has($field) === false) {
            return null;
        }

        $value = $input->string($field, required: true);

        if ($value === null) {
            return null;
        }

        $case = $enum::tryFrom($value);

        if ($case === null) {
            $input->addError($field, sprintf('must be one of: %s.', implode(', ', array_map(
                static fn (\BackedEnum $case): string => (string) $case->value,
                $enum::cases(),
            ))));
        }

        return $case;
    }
}
