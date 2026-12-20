<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LiveVideoVoice;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\AllowLiveVideoVoice;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Repository\OnlineRaisedHandRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host lets somebody be heard (venue.md §2.2; the lounge's "Let speak", venue-parts.md §4): a voice row - with whose
 * it is and where their heartbeat is, so a page gone frees the place -, their raised hand lowered, the action logged.
 * Not somebody who still solves (LoungeRefused). Under the lounge's lock. Hosts may let somebody in beyond the 12 places: the rule binds the puzzlers' own asks.
 */
#[AsMessageHandler]
readonly final class AllowLiveVideoVoiceHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private PlayerRepository $playerRepository,
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private OnlineRaisedHandRepository $onlineRaisedHandRepository,
        private LoungeLog $loungeLog,
        private LoungeDays $loungeDays,
        private LoungeAccess $loungeAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LoungeRefused `still_solving`: let in now, they would be heard by themselves at their Done - their hand stays up
     */
    public function __invoke(AllowLiveVideoVoice $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $participant = $message->participantId === null ? null : $this->competitionParticipantRepository->getOfCompetition($message->competitionId, $message->participantId);

        $day = $participant === null ? null : $this->loungeDays->ofScope($message->competitionId, $message->scope);

        if ($participant !== null && $day !== null && $this->loungeAccess->stillSolvingAmong($day, [$participant->id->toString()]) !== []) {
            throw new LoungeRefused('still_solving');
        }

        if ($participant !== null) {
            $hand = $this->onlineRaisedHandRepository->of($message->scope, $participant->id->toString());

            if ($hand !== null) {
                $this->onlineRaisedHandRepository->delete($hand);
            }
        }

        $voice = $this->liveVideoVoiceRepository->of($message->scope, $message->customParticipantId);

        if ($voice !== null && ($day === null || $this->loungeAccess->countingAmong($day, [$voice]) !== [])) {
            return;
        }

        $allowedBy = $message->allowedByPlayerId === null ? null : $this->playerRepository->get($message->allowedByPlayerId);
        $presenceRoundId = $message->presenceRoundId === null ? null : strtolower($message->presenceRoundId);
        $presenceKey = $message->presenceKey === null ? null : strtolower($message->presenceKey);

        if ($voice !== null) {
            // Theirs of before their round: the host opens it again
            $voice->openedAgain($allowedBy, $this->clock->now(), $presenceRoundId, $presenceKey);
        } else {
            $this->liveVideoVoiceRepository->save(new LiveVideoVoice(
                id: Uuid::uuid7(),
                competition: $competition,
                scope: $message->scope,
                customParticipantId: $message->customParticipantId,
                allowedBy: $allowedBy,
                allowedAt: $this->clock->now(),
                participant: $participant,
                presenceRoundId: $presenceRoundId,
                presenceKey: $presenceKey,
            ));
        }

        if ($message->allowedByPlayerId !== null) {
            $this->loungeLog->record($competition, $message->scope, OnlineModerationActionType::LetSpeak, $message->allowedByPlayerId, $participant);
        }
    }
}
