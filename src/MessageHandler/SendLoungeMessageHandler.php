<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineMessage;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\SendLoungeMessage;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineMessageChannel;
use SpeedPuzzling\Web\Value\OnlineMessageKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A line in the lounge's chat (docs/features/online-competitions/venue-parts.md §4 "Chat"), under the lounge's lock:
 *
 * - a repeat of the same id by the same writer changes nothing (answers false); somebody else's id is `taken`;
 * - text only: trimmed, not empty, at most OnlineMessage::LOUNGE_MAX_TEXT_LENGTH characters (never cut) - no pictures,
 *   a link stays plain text (the pages set it as textContent);
 * - a puzzler: who gets in (LoungeAccess, fresh) - `closed`, `taken_out`, `still_solving`; the chat closed = hosts only
 *   (`chat_closed`); the pace - one message per 2 s, slow 30 s (`too_soon`);
 * - a host writes always (also while the chat is closed), shown as "From the host" without a name.
 * The lounge's next `scopeSeq` is taken here, so the pages' cursor follows the commits.
 * A table's chat (F3, `tableId`): the same rules in the table's own scope `table:{id}` (its cursor, its pace), written only
 * by who sits there now (LoungeTables::sitsAt(), a knock does not) or a host visiting it (`not_at_table`).
 */
#[AsMessageHandler]
readonly final class SendLoungeMessageHandler
{
    public function __construct(
        private OnlineMessageRepository $messageRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionRoundRepository $roundRepository,
        private PlayerRepository $playerRepository,
        private LoungeDays $loungeDays,
        private LoungeAccess $loungeAccess,
        private LoungeTables $loungeTables,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return bool true for a new message, false for a repeat
     * @throws LoungeRefused
     */
    public function __invoke(SendLoungeMessage $message): bool
    {
        if (Uuid::isValid($message->messageId) === false || ($message->participantId === null) === ($message->hostPlayerId === null)) {
            throw new LoungeRefused('invalid');
        }

        $existing = $this->messageRepository->find($message->messageId);

        if ($existing !== null) {
            $same = $message->participantId !== null
                ? $existing->participant?->id->toString() === strtolower($message->participantId)
                : $existing->author?->id->toString() === strtolower((string) $message->hostPlayerId);

            if ($existing->channel !== OnlineMessageChannel::Lounge || $same === false) {
                throw new LoungeRefused('taken');
            }

            return false;
        }

        $text = self::text($message->text);
        $day = $this->loungeDays->ofScope($message->competitionId, $message->scope) ?? throw new LoungeRefused('closed');
        // A table's chat (F3) has its own scope (and cursor, and pace); only who sits there writes, or a host visiting
        $scope = $day->scope;

        if ($message->tableId !== null) {
            if (Uuid::isValid($message->tableId) === false) {
                throw new LoungeRefused('table_gone');
            }

            $there = $message->participantId !== null
                ? $this->loungeTables->sitsAt($day, $message->tableId, $message->participantId)
                : $this->loungeTables->isVisitedBy($day, $message->tableId, (string) $message->hostPlayerId);

            if ($there === false) {
                throw new LoungeRefused('not_at_table');
            }

            $scope = LiveVideoScope::table($message->tableId)->value;
        }
        $round = $this->roundRepository->get($message->roundId);
        $now = $this->clock->now();
        $participant = null;

        if ($message->participantId !== null) {
            $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
            $participantId = $participant->id->toString();
            $entered = $this->participantRoundRepository->findOfParticipantInRound($participantId, $round->id->toString()) !== null;
            $refusal = $this->loungeAccess->refusalOf($day, $participant, $round, $entered, fresh: true);

            if ($refusal !== null) {
                throw new LoungeRefused($refusal);
            }

            $between = $day->chat()->secondsBetween() ?? throw new LoungeRefused('chat_closed');
            $last = $this->messageRepository->lastLoungeMessageAt($scope, $participantId);

            if ($last !== null && $now->getTimestamp() - $last->getTimestamp() < $between) {
                throw new LoungeRefused('too_soon');
            }
        }

        $this->messageRepository->save(new OnlineMessage(
            id: Uuid::fromString($message->messageId),
            competition: $day->firstRound()->competition,
            round: $round,
            channel: OnlineMessageChannel::Lounge,
            kind: OnlineMessageKind::Text,
            participant: $participant,
            entry: null,
            author: $message->hostPlayerId === null ? null : $this->playerRepository->get($message->hostPlayerId),
            text: $text,
            claimedMs: null,
            receivedAt: $now,
            scope: $scope,
            scopeSeq: $this->messageRepository->nextSeqOfScope($scope),
        ));

        return true;
    }

    /**
     * @throws LoungeRefused
     */
    public static function text(string $text): string
    {
        $text = trim($text);

        if ($text === '') {
            throw new LoungeRefused('empty');
        }

        if (mb_strlen($text) > OnlineMessage::LOUNGE_MAX_TEXT_LENGTH) {
            throw new LoungeRefused('too_long');
        }

        return $text;
    }
}
