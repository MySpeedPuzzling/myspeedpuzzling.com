<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Message\AskToSpeak;
use SpeedPuzzling\Web\Message\StopSpeaking;
use SpeedPuzzling\Web\Results\LoungeVoiceAnswer;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\Lounge\LoungeParticipantApi;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use SpeedPuzzling\Web\Services\Stage\StageGuests;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Value\LoungeDay;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The person's microphone in the lounge (venue-parts.md §4 "Who may be heard") - `POST /api/compete/{token}/lounge/voice`
 * `{action: open|hand|stop}` → `{done: true, status: open|hand|off, position}` or `{done: false, refused}` (200):
 * `open` = "Microphone" (heard at once while a place is free and hands are not forced, else in line), `hand` = "Raise
 * hand", `stop` = microphone off / hand down. **The server decides** (AskToSpeakHandler under the lounge's lock); the
 * page publishes its microphone only while `venue` lists it. Every change signals `online.venue` after the commit - and
 * `online.stage` for a guest standing on the stage: their own microphone off keeps them there, muted (StageGuests), and
 * the stage's pages say so at once.
 */
final class ApiLoungeVoiceController extends AbstractController
{
    public function __construct(
        private readonly LoungeParticipantApi $lounge,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LoungeSignal $signal,
        private readonly StageGuests $stageGuests,
        private readonly StageSignal $stageSignal,
    ) {
    }

    #[Route(path: '/api/compete/{token}/lounge/voice', name: 'compete_api_lounge_voice', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $write = $this->lounge->write($request, $token);

        if ($write instanceof JsonResponse) {
            return $write;
        }

        [$access, $day, $body] = $write;
        $action = $body['action'] ?? null;

        if (!in_array($action, ['open', 'hand', 'stop'], true)) {
            return $this->lounge->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $competitionId = $access->competition->id->toString();
        $participantId = $access->participant->id->toString();

        if ($action === 'stop') {
            $changed = $this->lounge->dispatch(new StopSpeaking($competitionId, $day->scope, $participantId));

            if ($changed instanceof JsonResponse) {
                return $changed;
            }

            if ($changed === true) {
                $this->signal->venueChanged($day);
                // Their own microphone off keeps a guest on the Stage, muted (StageGuests - in the public stage meeting
                // too: nothing for StageMeetingRemoval to tidy)
                $this->stageChangedIfStanding($day, $participantId);
            }

            return $this->lounge->json(['done' => true, 'status' => 'off', 'position' => null]);
        }

        $round = $access->round;
        assert($round !== null); // a lounge day comes from the link's round

        $answer = $this->lounge->dispatch(new AskToSpeak(
            competitionId: $competitionId,
            scope: $day->scope,
            roundId: $round->id->toString(),
            participantId: $participantId,
            // No video for them (a simple-timer round, no entry, video off): nobody could hear them - `not_in_room`
            identity: $this->liveVideoKeys->hallIdentityOf($access),
            presenceKey: $access->team?->id->toString() ?? $participantId,
            handOnly: $action === 'hand',
        ));

        if ($answer instanceof JsonResponse) {
            return $answer;
        }

        assert($answer instanceof LoungeVoiceAnswer);
        $this->signal->venueChanged($day);
        // "Raise hand" gives up an open microphone (AskToSpeakHandler) - a guest on the Stage stays there, muted
        $this->stageChangedIfStanding($day, $participantId);

        return $this->lounge->json(['done' => true, ...$answer->toArray()]);
    }

    // Their stage tile says "Muted" or speaks again: the stage's pages read it now (one statement, only on a tap)
    private function stageChangedIfStanding(LoungeDay $day, string $participantId): void
    {
        if ($this->stageGuests->shownAmong($day, [$participantId]) !== []) {
            $this->stageSignal->changed($day);
        }
    }
}
