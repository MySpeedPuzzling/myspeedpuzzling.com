<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Exceptions\StudioInviteNotFound;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use SpeedPuzzling\Web\Message\AnswerStageInvite;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\Stage\StageInviteSignal;
use SpeedPuzzling\Web\Services\Stage\StageMeetingRemoval;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Value\CanonicalUuid;
use SpeedPuzzling\Web\Value\StageGuestAnswer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The guest's answer to an invitation to the stage (docs/features/online-competitions/venue-parts.md §3 "People on the
 * stage", assets/online/stage_panel.js): `POST /api/compete/{token}/stage/answer` `{inviteId, answer: join|decline|leave}`
 * → AnswerStageInvite → `{stage: {inviteId, status}}`. Refusals (409): `invite_not_open`, `invite_expired`, `stage_full`,
 * `still_solving`, `closed`, `taken_out`, `solved_ahead`, `not_in_room`; `invite_not_found` 404; `invalid_fields` 422.
 * Their voice is the one of the lounge's own Microphone (LiveVideoKeys::hallIdentityOf(), the voice's heartbeat = the
 * link's round). Once committed: the invitation's signal goes, the stage and the lounge are told (`online.stage`,
 * `online.venue` - every page reads again, the guest's own page publishes its microphone by the lounge's answer); a
 * Leave also takes them out of the public stage meeting (StageMeetingRemoval - never left to their page).
 */
final class ApiStageAnswerController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly LoungeAccess $loungeAccess,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly MessageBusInterface $messageBus,
        private readonly StageInviteSignal $stageInviteSignal,
        private readonly StageSignal $stageSignal,
        private readonly LoungeSignal $loungeSignal,
        private readonly ClockInterface $clock,
        private readonly StudioInviteRepository $studioInviteRepository,
        private readonly StageMeetingRemoval $stageMeetingRemoval,
    ) {
    }

    #[Route(path: '/api/compete/{token}/stage/answer', name: 'compete_api_stage_answer', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $body = $this->api->body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $answer = is_string($body['answer'] ?? null) ? StageGuestAnswer::tryFrom($body['answer']) : null;
        $inviteId = $body['inviteId'] ?? null;

        if ($answer === null || !is_string($inviteId)) {
            return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $day = $this->loungeAccess->dayOf($access);

        // "Leave the stage" from a page that knows no invitation (a reload on the stage): theirs standing there now
        if ($day !== null && $inviteId === '' && $answer === StageGuestAnswer::Leave) {
            $participantId = $access->participant->id->toString();

            foreach ($this->studioInviteRepository->openOnStage($day->roundIds()) as $open) {
                if ($open->participant->id->toString() === $participantId) {
                    $inviteId = $open->id->toString();
                }
            }
        }

        if ($day === null || CanonicalUuid::isValid($inviteId) === false) {
            return $this->api->error('invite_not_found', JsonResponse::HTTP_NOT_FOUND);
        }

        $participantId = $access->participant->id->toString();

        try {
            $envelope = $this->messageBus->dispatch(new AnswerStageInvite(
                competitionId: $access->competition->id->toString(),
                scope: $day->scope,
                inviteId: strtolower($inviteId),
                participantId: $participantId,
                answer: $answer,
                identity: $answer === StageGuestAnswer::Join ? $this->liveVideoKeys->hallIdentityOf($access) : null,
                presenceRoundId: $access->round?->id->toString(),
                presenceKey: $access->team?->id->toString() ?? $participantId,
            ));
        } catch (StudioInviteNotFound) {
            return $this->api->error('invite_not_found', JsonResponse::HTTP_NOT_FOUND);
        } catch (StudioInviteRefused $refused) {
            return $this->api->error($refused->reason, JsonResponse::HTTP_CONFLICT);
        }

        $invite = $envelope->last(HandledStamp::class)?->getResult();
        assert($invite instanceof StudioInvite);

        $this->stageInviteSignal->clear($invite, $day->scope);
        $this->stageSignal->changed($day);
        $this->loungeSignal->venueChanged($day);

        if ($answer === StageGuestAnswer::Leave) {
            $this->stageMeetingRemoval->tidy($invite->round);
        }

        return $this->api->json([
            'stage' => [
                'inviteId' => $invite->id->toString(),
                'status' => $invite->statusAt($this->clock->now())->value,
                // Their lounge camera was on before the Join: it is theirs, the page never turns it off for the stage
                'cameraWasOn' => $invite->loungeCameraBefore === true,
            ],
        ]);
    }
}
