<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Exceptions\UnofficialResultNotFound;
use SpeedPuzzling\Web\Exceptions\UnofficialResultRefused;
use SpeedPuzzling\Web\Message\AnswerUnofficialResult;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\RoundUnofficialResultRepository;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultRules;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\UnofficialResultAnswer;
use SpeedPuzzling\Web\Value\UnofficialResultRefusal;
use SpeedPuzzling\Web\Value\UnofficialResultSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host answers an unofficial result (docs/features/online-competitions/venue-parts.md §5): Accept, Refuse, or Correct
 * (names and result as given - the rules of UnofficialResultRules, one per person included - then accepted). A signed-in
 * sender is told when the answer changes something for them - another status, or a correction (UnofficialResultAccepted
 * / Refused); a host's own row and an answer that changes nothing tell nobody. Accepting never makes an official result: that is a separate,
 * deliberate entry on the desk (§5 "Rules").
 */
#[AsMessageHandler]
readonly final class AnswerUnofficialResultHandler
{
    public function __construct(
        private RoundUnofficialResultRepository $repository,
        private PlayerRepository $playerRepository,
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws UnofficialResultNotFound
     * @throws UnofficialResultRefused
     */
    public function __invoke(AnswerUnofficialResult $message): void
    {
        $result = $this->repository->getOfRound($message->roundId, $message->resultId);

        if ($result->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new UnofficialResultNotFound();
        }

        $host = $this->playerRepository->get($message->hostPlayerId);
        $now = $this->clock->now();
        $before = $result->status;

        if ($message->answer === UnofficialResultAnswer::Correct) {
            $names = UnofficialResultRules::names($message->names ?? $result->names, $result->round);
            UnofficialResultRules::checkResult($message->seconds, $message->piecesPlaced, $result->round);
            $others = array_values(array_filter(
                $this->repository->ofRound($message->roundId),
                static fn ($row): bool => $row->id->equals($result->id) === false,
            ));

            if (UnofficialResultRules::nameIsTaken($names, $others)) {
                throw new UnofficialResultRefused(UnofficialResultRefusal::AlreadySent);
            }

            $missing = $message->seconds !== null && $message->missingPieces !== null && $message->missingPieces > 0 ? $message->missingPieces : null;
            $result->correct($names, $message->seconds, $message->piecesPlaced, $missing, $host, $now);
        } elseif ($message->answer === UnofficialResultAnswer::Accept) {
            $result->accept($host, $now);
        } else {
            $result->refuse($host, $now);
        }

        // Told when the answer changed something for them: another status, or their time corrected
        $changed = $before !== $result->status || $message->answer === UnofficialResultAnswer::Correct;

        if ($result->source === UnofficialResultSource::Sent && $result->player !== null && $changed) {
            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $result->player,
                type: $result->isAccepted() ? NotificationType::UnofficialResultAccepted : NotificationType::UnofficialResultRefused,
                notifiedAt: $now,
                targetCompetitionRound: $result->round,
            ));
        }
    }
}
