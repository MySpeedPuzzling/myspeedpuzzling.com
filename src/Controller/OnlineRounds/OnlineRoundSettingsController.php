<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Controller\Leagues\ManageLeagueWeeksController;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\OnlineCallsWhilePuzzlingLocked;
use SpeedPuzzling\Web\Exceptions\OnlineCameraModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineDetectionModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineExtraTimeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineReferenceImageUnreadable;
use SpeedPuzzling\Web\Exceptions\OnlineTimingNotAvailable;
use SpeedPuzzling\Web\FormData\OnlineRoundReferenceImageFormData;
use SpeedPuzzling\Web\FormData\OnlineRoundSettingsFormData;
use SpeedPuzzling\Web\FormType\OnlineRoundReferenceImageFormType;
use SpeedPuzzling\Web\FormType\OnlineRoundSettingsFormType;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\SetOnlineRoundReferenceImage;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Query\CountOnlineJoiners;
use SpeedPuzzling\Web\Query\GetOnlineRoundSetup;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\LiveVideo\CallsWhilePuzzlingSettings;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\NameTagQrCode;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceWindow;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineCvSettings;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineReferenceImages;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundSettingsLiveUpdates;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundSetUp;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoor;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineJoinWindow;
use SpeedPuzzling\Web\Value\OnlineTimingAvailability;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Online timing" of a round (docs/features/online-competitions/, contract §5 `online_round_settings`): whether the
 * round uses it, the button turning it on (EnableOnlineRound - also gives the participants their personal links), the
 * settings (UpdateOnlineRoundSettings) and how many of the event's participants are entered in the round. Organisers
 * for whom the feature is on (ONLINE_ROUNDS_MANAGE). The live video switches (contract phase-1b.md §2) are in the form
 * only while a media server is configured (LiveVideoSettings); hidden, they keep their values.
 *
 * Every POST either redirects (done - back to this page) or answers 422 (an invalid form, a refusal, an expired page):
 * Turbo Drive drops a 200 answer to a form. Never cached - the page leads to the personal links.
 *
 * Open participant pages pick a saved change up within a second (OnlineRoundSettingsLiveUpdates, after the commit;
 * without Mercure at their next heartbeat). Finish detection is fixed from the round's start until a Reset
 * (OnlineRound::detectionModeLockedAt()): the field is disabled with the reason then, and a page opened before the
 * start that still sends another mode is refused (OnlineDetectionModeLocked, the form says so) - never dropped
 * silently while the other settings save. The camera mode (join-link.md §3.1: the simple timer or the camera on the
 * puzzle - beta) follows the same lock (OnlineCameraModeLocked); the simple timer hides the camera's settings (detection,
 * live video) - the entity forces them off. Whether taps are recorded automatically (§3.2) is never locked.
 *
 * While the completeness check is on (ONLINE_CV_URL, docs/features/online-competitions/README.md §5.8) the page also
 * holds the round's reference image: its own upload form (SetOnlineRoundReferenceImage - a damaged picture is said,
 * 422), a short presigned preview (OnlineReferenceImages, the images proxy never serves `online/`), "Remove"
 * (RemoveOnlineRoundReferenceImageController) and, once the round has finish photos, "Check them again"
 * (RecheckOnlineRoundFinishPhotosController). Off: nothing of it.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineRoundSettingsController extends AbstractController
{
    public const string ENABLE_FIELD = 'enable_online_timing';

    // The forms' own stateless token id (config/packages/csrf.php): the "Turn on" button is a plain form
    public const string CSRF_TOKEN_ID = 'submit';

    public function __construct(
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly GetOnlineRoundSetup $getOnlineRoundSetup,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly OnlineRoundSettingsLiveUpdates $settingsLiveUpdates,
        private readonly ClockInterface $clock,
        private readonly OnlineCvSettings $onlineCvSettings,
        private readonly OnlineReferenceImages $referenceImages,
        private readonly OnlineEntryMediaRepository $onlineEntryMediaRepository,
        private readonly CountOnlineJoiners $countOnlineJoiners,
        private readonly NameTagQrCode $qrCode,
        private readonly AdvanceSolving $advanceSolving,
        private readonly OnlineRoundSetUp $onlineRoundSetUp,
        private readonly VenueDoor $venueDoor,
        private readonly CallsWhilePuzzlingSettings $callsWhilePuzzlingSettings,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/nastaveni',
            'en' => '/en/online-rounds/{roundId}/settings',
            'es' => '/es/online-rounds/{roundId}/settings',
            'ja' => '/ja/online-rounds/{roundId}/settings',
            'fr' => '/fr/online-rounds/{roundId}/settings',
            'de' => '/de/online-rounds/{roundId}/settings',
        ],
        name: 'online_round_settings',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $roundId): Response
    {
        $round = $this->competitionRoundRepository->get($roundId);
        $competition = $round->competition;
        $competitionId = $competition->id->toString();
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $roundId = $round->id->toString();
        $availability = OnlineTimingAvailability::ofRound($round);
        $onlineRound = $this->onlineRoundRepository->ofRound($roundId);
        // The organiser's way back survives the round trips of this page
        $back = array_filter([
            'return' => $request->query->getString('return'),
            'return_title' => $request->query->getString('return_title'),
        ], static fn (string $value): bool => $value !== '');
        $pageUrl = $this->generateUrl('online_round_settings', ['roundId' => $roundId] + $back);
        $enableError = null;

        if ($request->isMethod('POST') && $request->request->has(self::ENABLE_FIELD)) {
            if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                $enableError = 'online_rounds.settings.flash.expired';
            } elseif ($onlineRound !== null) {
                // Already on - another tab, a second click: nothing to do
                return $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
            } else {
                $profile = $this->retrieveLoggedUserProfile->getProfile();
                assert($profile !== null);

                try {
                    $envelope = $this->messageBus->dispatch(new EnableOnlineRound(
                        competitionId: $competitionId,
                        roundId: $roundId,
                        actingPlayerId: $profile->playerId,
                    ));
                    $linksGiven = $envelope->last(HandledStamp::class)?->getResult();

                    $this->addFlash('success', $this->translator->trans('online_rounds.settings.flash.enabled', [
                        '%round%' => $round->name,
                        '%count%' => is_int($linksGiven) ? $linksGiven : 0,
                    ]));

                    return $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
                } catch (OnlineTimingNotAvailable $refused) {
                    $enableError = 'online_rounds.settings.unavailable.' . $refused->availability->value;
                }
            }
        }

        $form = null;
        // The live video switches only while a media server is configured - without one they keep their values
        $videoAvailable = $this->liveVideoSettings->isAvailable();
        $detectionLocked = $onlineRound?->detectionModeLockedAt($this->clock->now()) === true;
        // A refused save came back with something typed that is not stored
        $unsaved = false;

        if ($onlineRound !== null) {
            $options = [
                'action' => $pageUrl,
                'video_available' => $videoAvailable,
                'detection_locked' => $detectionLocked,
                'has_venue' => $this->onlineRoundSetUp->hasVenue($competition->organization ?? $competition->series?->organization),
                // "Extra time after the limit" (extra-time.md) - a round's own page only, the season page has none
                'extra_time' => true,
                'calls_while_puzzling' => $this->callsWhilePuzzlingSettings->isOffered() ? $onlineRound->callsWhilePuzzling->asShown() : null,
            ];
            $form = $this->createForm(OnlineRoundSettingsFormType::class, OnlineRoundSettingsFormData::fromOnlineRound($onlineRound), $options);
            $form->handleRequest($request);
            $unsaved = $form->isSubmitted();

            if ($form->isSubmitted() && $form->isValid()) {
                $data = $form->getData();
                assert($data->detectionMode !== null && $data->unfinishedMeasure !== null && $data->missingPieceRule !== null);
                assert($data->cameraMode !== null && $data->confirmation !== null);
                $changed = $this->firstChangedRow(OnlineRoundSettingsFormData::fromOnlineRound($onlineRound), $data);

                try {
                    $this->messageBus->dispatch(new UpdateOnlineRoundSettings(
                        roundId: $roundId,
                        detectionMode: $detectionLocked ? $this->submittedDetectionMode($request, $form->getName()) ?? $data->detectionMode : $data->detectionMode,
                        videoEnabled: $videoAvailable ? $data->videoEnabled : $onlineRound->videoEnabled,
                        participantsSeeEachOther: $videoAvailable ? $data->participantsSeeEachOther : $onlineRound->participantsSeeEachOther,
                        // Not in the form - kept as they are
                        studioEnabled: $onlineRound->studioEnabled,
                        recordingEnabled: $onlineRound->recordingEnabled,
                        unfinishedMeasure: $data->unfinishedMeasure,
                        missingPieceRule: $data->missingPieceRule,
                        // Locked like the detection: what the page sent goes on, so another mode is refused - never dropped
                        cameraMode: $detectionLocked ? $this->submittedCameraMode($request, $form->getName()) ?? $data->cameraMode : $data->cameraMode,
                        confirmation: $data->confirmation,
                        publishesItself: $data->publishesItself,
                        unofficialDays: $data->lateTimeDays(),
                        asksReady: $data->asksReady,
                        // Locked like the camera mode: what a page opened before the start sent goes on (refused when
                        // another value), a page drawn locked sends nothing of it - kept
                        extraMinutes: $detectionLocked ? $this->submittedExtraMinutes($request, $form->getName()) : $data->extraTimeMinutes(),
                        callsWhilePuzzling: $form->has('callsWhilePuzzling') ? $data->callsWhilePuzzling : null,
                    ));

                    // After the commit: the open participant pages fetch the settings (a Mercure failure is only logged)
                    $this->settingsLiveUpdates->settingsChanged($roundId);

                    $this->addFlash('success', $this->translator->trans('online_rounds.settings.flash.saved', ['%round%' => $round->name]));
                    $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, $changed);

                    return $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
                } catch (OnlineDetectionModeLocked | OnlineCameraModeLocked | OnlineExtraTimeLocked | OnlineCallsWhilePuzzlingLocked $refused) {
                    // Nothing saved - the form says why (422). It comes back without what the refused change brought along,
                    // else the next save would store that; whatever else was typed stays typed
                    $detectionLocked = true;
                    $form = $this->createForm(OnlineRoundSettingsFormType::class, OnlineRoundSettingsFormData::fromOnlineRound($onlineRound), ['detection_locked' => true] + $options);
                    $form->submit($this->withoutSuggestedConfirmation($request->request->all($form->getName()), $onlineRound));
                    $unsaved = $form->getData() != OnlineRoundSettingsFormData::fromOnlineRound($onlineRound);
                    [$field, $reason] = match (true) {
                        $refused instanceof OnlineCameraModeLocked => ['cameraMode', OnlineCameraModeLocked::TRANSLATION_KEY],
                        $refused instanceof OnlineExtraTimeLocked => ['givesExtraTime', OnlineExtraTimeLocked::TRANSLATION_KEY],
                        $refused instanceof OnlineCallsWhilePuzzlingLocked => ['callsWhilePuzzling', OnlineCallsWhilePuzzlingLocked::TRANSLATION_KEY],
                        default => ['detectionMode', OnlineDetectionModeLocked::TRANSLATION_KEY],
                    };
                    $form->get($field)->addError(new FormError($this->translator->trans($reason, domain: $refused instanceof OnlineCallsWhilePuzzlingLocked ? 'validators' : null)));
                }
            }
        }

        // The completeness check's reference image (only while the check is on)
        $referenceForm = null;
        $referencePreviewUrl = null;
        $finishPhotos = 0;
        $completenessCheck = $onlineRound !== null && $this->onlineCvSettings->isOn();

        if ($onlineRound !== null && $completenessCheck) {
            $referenceForm = $this->createForm(OnlineRoundReferenceImageFormType::class, new OnlineRoundReferenceImageFormData(), [
                'action' => $pageUrl,
            ]);
            $referenceForm->handleRequest($request);

            if ($referenceForm->isSubmitted()) {
                $image = $referenceForm->getData()->image;

                if ($image === null) {
                    $referenceForm->get('image')->addError(new FormError($this->translator->trans('online_rounds.settings.reference.choose')));
                } elseif ($referenceForm->isValid()) {
                    try {
                        $this->messageBus->dispatch(new SetOnlineRoundReferenceImage($roundId, $image));

                        $this->addFlash('success', $this->translator->trans('online_rounds.settings.reference.flash.saved'));
                        $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, 'online-reference-image');

                        return $this->redirect($pageUrl . '#online-reference-image', Response::HTTP_SEE_OTHER);
                    } catch (OnlineReferenceImageUnreadable) {
                        $referenceForm->get('image')->addError(new FormError($this->translator->trans(OnlineReferenceImageUnreadable::TRANSLATION_KEY)));
                    }
                }
            }

            $referencePreviewUrl = $onlineRound->referenceImage === null ? null : $this->referenceImages->previewUrl($onlineRound->referenceImage);
            $finishPhotos = count($this->onlineEntryMediaRepository->finishPhotoIdsOfRound($roundId, withoutVerdictOnly: false));
        }

        $advanceAddressToken = $onlineRound === null ? null : $this->advanceSolving->addressTokenOf($onlineRound);

        $response = $this->render('online_rounds/settings.html.twig', [
            'competition' => $competition,
            'round' => $round,
            'online_round' => $onlineRound,
            'availability' => $availability,
            'setup' => $this->getOnlineRoundSetup->ofRound($competitionId, $roundId),
            'form' => $form,
            'enable_error' => $enableError,
            'page_url' => $pageUrl,
            'csrf_token_id' => self::CSRF_TOKEN_ID,
            'enable_field' => self::ENABLE_FIELD,
            'detection_locked' => $detectionLocked,
            'unsaved' => $unsaved,
            'round_over' => $round->resultsPublishedAt !== null || RoundClock::fromRound($round, $this->clock->now())->hasEnded(),
            'completeness_check' => $completenessCheck,
            'reference_form' => $referenceForm,
            'reference_preview_url' => $referencePreviewUrl,
            'finish_photos' => $finishPhotos,
            'back' => $back,
            // "Can be solved in advance" (venue-parts.md §7)
            'advance_recording_possible' => $onlineRound !== null && $this->advanceSolving->isRecordingPossible($onlineRound),
            'advance_last_day' => $onlineRound !== null ? AdvanceWindow::of($onlineRound, $this->clock->now())->lastDay : null,
            // Not while nothing can be recorded: the address answers 404 then
            'advance_address' => $advanceAddressToken !== null
                ? $this->generateUrl('online_advance_ask', ['token' => $advanceAddressToken], UrlGeneratorInterface::ABSOLUTE_URL)
                : null,
            'join_link' => $onlineRound !== null ? $this->joinLinkCard($competition, $onlineRound) : null,
        ]);

        // A POST that changed nothing (an expired page, a refusal, a form for a round without online timing) - 422 like
        // an invalid form (render() sets that one itself)
        if ($request->isMethod('POST') && $response->getStatusCode() === Response::HTTP_OK) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * The line of the page a save has changed, the first of them (the page lands on it, organizer_landing_controller.js)
     */
    private function firstChangedRow(OnlineRoundSettingsFormData $before, OnlineRoundSettingsFormData $after): string
    {
        return match (true) {
            $before->cameraMode !== $after->cameraMode => 'setting-camera-mode',
            $before->confirmation !== $after->confirmation => 'setting-confirmation',
            $before->detectionMode !== $after->detectionMode => 'setting-detection',
            $before->unfinishedMeasure !== $after->unfinishedMeasure => 'setting-unfinished',
            $before->missingPieceRule !== $after->missingPieceRule => 'setting-missing-pieces',
            $before->videoEnabled !== $after->videoEnabled,
            $before->participantsSeeEachOther !== $after->participantsSeeEachOther,
            $before->callsWhilePuzzling !== $after->callsWhilePuzzling => 'setting-video',
            $before->asksReady !== $after->asksReady => 'setting-ready-step',
            $before->publishesItself !== $after->publishesItself => 'setting-publishing',
            $before->lateTimeDays() !== $after->lateTimeDays() => 'setting-unofficial-days',
            $before->extraTimeMinutes() !== $after->extraTimeMinutes() => 'setting-extra-time',
            default => 'setting-camera-mode',
        };
    }

    /**
     * The finish detection a page sent while the field is locked (disabled fields are not read by the form): only a
     * page opened before the round's start sends one - passed on, so the handler refuses a change instead of the save
     * dropping it while the other settings go through.
     */
    private function submittedDetectionMode(Request $request, string $formName): null|OnlineDetectionMode
    {
        $submitted = $request->request->all($formName)['detectionMode'] ?? null;

        return is_string($submitted) ? OnlineDetectionMode::tryFrom($submitted) : null;
    }

    /**
     * The camera mode a page sent while the field is locked - as submittedDetectionMode()
     */
    private function submittedCameraMode(Request $request, string $formName): null|OnlineCameraMode
    {
        $submitted = $request->request->all($formName)['cameraMode'] ?? null;

        return is_string($submitted) ? OnlineCameraMode::tryFrom($submitted) : null;
    }

    /**
     * The extra time a page sent while the row is locked (its fields disabled - the form reads none of them): only a page
     * drawn before the round's start sends its marker (OnlineRoundSettingsFormType::EXTRA_TIME_SHOWN) - its minutes, 0 =
     * off, passed on so another value is refused. Null: nothing sent (a page drawn locked, or one from before the row) -
     * the round keeps its extra time.
     */
    private function submittedExtraMinutes(Request $request, string $formName): null|int
    {
        $submitted = $request->request->all($formName);

        if (!array_key_exists(OnlineRoundSettingsFormType::EXTRA_TIME_SHOWN, $submitted)) {
            return null;
        }

        if (!array_key_exists('givesExtraTime', $submitted)) {
            return 0;
        }

        $minutes = $submitted['extraMinutes'] ?? null;

        return is_string($minutes) && ctype_digit($minutes) && (int) $minutes >= 1 && (int) $minutes <= OnlineRound::MAX_EXTRA_MINUTES ? (int) $minutes : null;
    }

    /**
     * The page suggests how results are recorded with another way of taking part (online_round_settings_controller.js):
     * the camera goes with "Confirmed by you", the simple timer with "Recorded automatically". The way refused, its
     * suggestion goes back to what is stored.
     *
     * @param array<array-key, mixed> $submitted
     *
     * @return array<array-key, mixed>
     */
    private function withoutSuggestedConfirmation(array $submitted, OnlineRound $onlineRound): array
    {
        $cameraMode = is_string($submitted['cameraMode'] ?? null) ? OnlineCameraMode::tryFrom($submitted['cameraMode']) : null;

        if ($cameraMode !== null && $cameraMode !== $onlineRound->cameraMode) {
            $suggested = $cameraMode === OnlineCameraMode::None ? OnlineConfirmation::Automatic : OnlineConfirmation::Review;

            if (($submitted['confirmation'] ?? null) === $suggested->value) {
                $submitted['confirmation'] = $onlineRound->confirmation->value;
            }
        }

        return $submitted;
    }

    /**
     * The "Join link" card (docs/features/online-competitions/join-link.md §3.4): the event's link (null = off), its QR,
     * how many joined through it, and this round's offering
     *
     * @return array{url: null|string, qr: null|string, joined: int, round_open: bool, round_closes: string, round_closed: bool, offline_until: null|\DateTimeImmutable, door_note: null|string}
     */
    private function joinLinkCard(Competition $competition, OnlineRound $onlineRound): array
    {
        $url = $competition->onlineJoinToken !== null
            ? $this->generateUrl('online_join_link', ['token' => $competition->onlineJoinToken], UrlGeneratorInterface::ABSOLUTE_URL)
            : null;

        return [
            'url' => $url,
            'qr' => $url !== null ? $this->qrCode->svg($url) : null,
            'joined' => $url !== null ? $this->countOnlineJoiners->of($competition->id->toString()) : 0,
            'round_open' => $onlineRound->joinOpen,
            'round_closes' => $onlineRound->joinCloses->value,
            'round_closed' => OnlineJoinWindow::clockAllows($onlineRound, $this->clock->now()) === false,
            // The round is over, the link still takes whoever solves it offline (OnlineJoinController)
            'offline_until' => $this->advanceSolving->takesJoinersAfterTheRound($onlineRound)
                && ($competition->registrationManaged === false || $competition->registrationAvailability($this->clock->now(), true) === RegistrationAvailability::Open)
                    ? $this->advanceSolving->windowForJoiners($onlineRound)?->lastDay
                    : null,
            // The venue's door rules the link too: only its list = nobody joins by it, accounts only = guests sign in
            'door_note' => $this->venueDoor->joinLinkNote($competition),
        ];
    }
}
