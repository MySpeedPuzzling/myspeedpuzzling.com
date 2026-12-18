<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\AllowLiveVideoVoice;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Message\StopLiveVideoVoice;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineOrganiserApi;
use SpeedPuzzling\Web\Value\CanonicalUuid;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A host lets a participant be heard in the hall of the round's event day, or stops it (docs/features/
 * online-competitions/venue.md §2.2 "Who may be heard"): `{participantId, allowed: bool}` → `{voices: [...]}` - the
 * hall's list as it is now (LiveVideoVoices; hosts are always on it as `h:*`). JSON on the rules of the round's control
 * room (OnlineOrganiserApi); `participant_not_found` 404 for somebody of another event. The pages read the list with their key (`voices`) - pushing a change to pages that are
 * connected comes with the lounge (venue-lounge).
 */
final class OnlineLiveVideoVoiceController extends AbstractController
{
    public function __construct(
        private readonly OnlineOrganiserApi $api,
        private readonly LiveVideoVoices $liveVideoVoices,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly MessageBusInterface $messageBus,
        private readonly CompetitionParticipantRepository $competitionParticipantRepository,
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

        $this->messageBus->dispatch($allowed
            ? new AllowLiveVideoVoice($round->competition->id->toString(), $scope->value, $identity, $access['playerId'])
            : new StopLiveVideoVoice($scope->value, $identity));

        return OfficialResultsApi::json(['voices' => $this->liveVideoVoices->of($scope)]);
    }
}
