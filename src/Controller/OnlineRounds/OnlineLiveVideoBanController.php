<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\BanFromLiveVideo;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Results\LiveVideoRemoval;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineOrganiserApi;
use SpeedPuzzling\Web\Services\Stage\RemovedGuestsLeave;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Value\CanonicalUuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A host keeps a participant out of the event's live video (docs/features/online-competitions/venue.md §2.3):
 * `{participantId, minutes?}` (no minutes = for the whole event) → `{banned: true, removed: N, failed: N}`. JSON on the rules of the
 * round's control room (OnlineOrganiserApi: ONLINE_ROUNDS_MANAGE, the stateless CSRF header). The ban is stored first
 * (BanFromLiveVideo, every new key refused from then on - LiveVideoKeys), then the participant is taken out of every
 * room of the event at RealtimeKit (RemoveFromLiveVideo: `removed` participants deleted, `failed` = RealtimeKit did not
 * delete that many - they may still be in a room: the host is told, asking again tries them again), and only then do
 * their open stage and studio invitations end (RemovedGuestsLeave; a failure there is a warning, never the answer).
 * `participant_not_found` 404 for somebody of another event, `invalid_fields` 422.
 */
final class OnlineLiveVideoBanController extends AbstractController
{
    public const int MAX_MINUTES = 7 * 24 * 60;

    public function __construct(
        private readonly OnlineOrganiserApi $api,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
        private readonly LoungeDays $loungeDays,
        private readonly StageSignal $stageSignal,
        private readonly LoungeSignal $loungeSignal,
        private readonly RemovedGuestsLeave $removedGuestsLeave,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/video/vykazat',
            'en' => '/en/online-rounds/{roundId}/live-video/ban',
            'es' => '/es/online-rounds/{roundId}/live-video/ban',
            'ja' => '/ja/online-rounds/{roundId}/live-video/ban',
            'fr' => '/fr/online-rounds/{roundId}/live-video/ban',
            'de' => '/de/online-rounds/{roundId}/live-video/ban',
        ],
        name: 'online_live_video_ban',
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
        $minutes = $body['minutes'] ?? null;

        if (!CanonicalUuid::isValid($participantId) || ($minutes !== null && (!is_int($minutes) || $minutes < 1 || $minutes > self::MAX_MINUTES))) {
            return OfficialResultsApi::error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $participantId = strtolower($participantId);
        $competitionId = $access['round']->competition->id->toString();

        try {
            $this->messageBus->dispatch(new BanFromLiveVideo(
                banId: Uuid::uuid7()->toString(),
                competitionId: $competitionId,
                participantId: $participantId,
                bannedByPlayerId: $access['playerId'],
                until: $minutes === null ? null : $this->clock->now()->modify('+' . $minutes . ' minutes'),
            ));
        } catch (CompetitionParticipantNotFound) {
            return OfficialResultsApi::error('participant_not_found', JsonResponse::HTTP_NOT_FOUND);
        }

        // Committed - out of every room at RealtimeKit first: that is what the ban is for
        $removal = new LiveVideoRemoval();

        if ($this->liveVideoSettings->isAvailable()) {
            /** @var LiveVideoRemoval $removal */
            $removal = $this->messageBus->dispatch(new RemoveFromLiveVideo(
                competitionId: $competitionId,
                participantIds: [$participantId],
            ))->last(HandledStamp::class)?->getResult() ?? $removal;
        }

        // Then their open invitations end (stage and studio), each in its own transaction. A failure here leaves an
        // invitation joined until a page notices (LostStudioGuests, the stage's reads) - never a 500 for a ban that holds
        try {
            $this->removedGuestsLeave->leave($competitionId, $participantId, $access['playerId']);
        } catch (\Throwable $e) {
            $this->logger->warning('A banned participant\'s stage or studio invitations did not end', [
                'competition_id' => $competitionId,
                'participant_id' => $participantId,
                'exception' => $e,
            ]);
        }

        // A ban takes the stage too (StageAccess `taken_out`): the pages read it again now, not at their next poll
        $day = $this->loungeDays->ofRound($access['round']);

        if ($day !== null) {
            $this->stageSignal->changed($day);
            // ... and their table seats are gone (F3): the tables' pages read the venue again
            $this->loungeSignal->venueChanged($day);
        }

        return OfficialResultsApi::json(['banned' => true, 'removed' => $removal->removed, 'failed' => $removal->failed]);
    }
}
