<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\AllowLiveVideoVoice;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Message\StopLiveVideoVoice;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineOrganiserApi;
use SpeedPuzzling\Web\Services\Stage\RemovedGuestsLeave;
use SpeedPuzzling\Web\Services\Stage\StageMeetingRemoval;
use SpeedPuzzling\Web\Value\CanonicalUuid;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A host lets a participant be heard in the hall of the round's event day, or stops it (docs/features/
 * online-competitions/venue.md §2.2 "Who may be heard"): `{participantId, allowed: bool}` → `{voices: [...]}` - the
 * hall's list as it is now (LiveVideoVoices; hosts are always on it as `h:*`). JSON on the rules of the round's control
 * room (OnlineOrganiserApi); `participant_not_found` 404 for somebody of another event, `participant_not_in_room` and
 * `still_solving` 409 (LoungeRefused). The pages hear of it at once (LoungeSignal) and read the list.
 */
final class OnlineLiveVideoVoiceController extends AbstractController
{
    public function __construct(
        private readonly OnlineOrganiserApi $api,
        private readonly LiveVideoVoices $liveVideoVoices,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly MessageBusInterface $messageBus,
        private readonly CompetitionParticipantRepository $competitionParticipantRepository,
        private readonly LoungeDays $loungeDays,
        private readonly LoungeSignal $loungeSignal,
        private readonly StageMeetingRemoval $stageMeetingRemoval,
        private readonly RemovedGuestsLeave $removedGuestsLeave,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/video/hlasy',
            'en' => '/en/online-rounds/{roundId}/live-video/voices',
            'es' => '/es/online-rounds/{roundId}/live-video/voices',
            'ja' => '/ja/online-rounds/{roundId}/live-video/voices',
            'fr' => '/fr/online-rounds/{roundId}/live-video/voices',
            'de' => '/de/online-rounds/{roundId}/live-video/voices',
        ],
        name: 'online_live_video_voice',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId): JsonResponse
    {
        $access = $this->api->authorise($request, $roundId, review: false, write: true);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $body = OfficialResultsApi::body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $participantId = $body['participantId'] ?? null;
        $allowed = $body['allowed'] ?? null;

        if (!CanonicalUuid::isValid($participantId) || !is_bool($allowed)) {
            return OfficialResultsApi::error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $round = $access['round'];

        try {
            $participant = $this->competitionParticipantRepository->get(strtolower($participantId));
        } catch (CompetitionParticipantNotFound) {
            return OfficialResultsApi::error('participant_not_found', JsonResponse::HTTP_NOT_FOUND);
        }

        if ($participant->competition->id->equals($round->competition->id) === false) {
            return OfficialResultsApi::error('participant_not_found', JsonResponse::HTTP_NOT_FOUND);
        }

        $scope = LiveVideoScope::hall($round);
        $identity = $this->liveVideoKeys->identityOf($round, $participantId);

        if ($identity === null) {
            // No key of the day yet: nobody is there to be heard
            return OfficialResultsApi::error('participant_not_in_room', JsonResponse::HTTP_CONFLICT);
        }

        $competitionId = $round->competition->id->toString();
        $participantId = $participant->id->toString();

        // Whose voice it is goes along, as from the lounge's moderation page: nobody who solves is let in, the voice goes with
        // their page, and the action is logged with their name
        try {
            $this->messageBus->dispatch($allowed
                ? new AllowLiveVideoVoice(
                    competitionId: $competitionId,
                    scope: $scope->value,
                    customParticipantId: $identity,
                    allowedByPlayerId: $access['playerId'],
                    participantId: $participantId,
                    presenceRoundId: $round->id->toString(),
                    presenceKey: $participantId,
                )
                : new StopLiveVideoVoice($scope->value, $identity, $competitionId, $access['playerId'], $participantId));
        } catch (HandlerFailedException $failed) {
            $refused = $failed->getPrevious();

            if (!$refused instanceof LoungeRefused) {
                throw $failed;
            }

            return OfficialResultsApi::error($refused->reason, JsonResponse::HTTP_CONFLICT);
        }

        $day = $this->loungeDays->ofScope($competitionId, $scope->value);

        if ($day !== null) {
            // A host's Mute in the hall takes a guest off the stage too (their own Microphone off does not - StageGuests)
            if ($allowed === false) {
                $this->removedGuestsLeave->leave($competitionId, $participantId, $access['playerId'], stageOnly: true);
            }

            $this->loungeSignal->venueChanged($day);
        }

        if ($allowed === false) {
            // A guest muted from the control room is off the Stage - out of the public stage meeting too
            $this->stageMeetingRemoval->tidy($round);
        }

        return OfficialResultsApi::json(['voices' => $this->liveVideoVoices->of($scope)]);
    }
}
