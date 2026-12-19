<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineMessage;
use SpeedPuzzling\Web\Exceptions\OnlineMessageNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineMessageRefused;
use SpeedPuzzling\Web\Message\SendOnlineReply;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Value\OnlineMessageChannel;
use SpeedPuzzling\Web\Value\OnlineMessageKind;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Reply" on a message to the hosts (venue-parts.md §4 "Moderation", block 1): a `to_one` row for the writer of that
 * message only - their phone reads it with the round's messages to everybody (GetOnlineMessages, recipient = them),
 * numbered in the round's `seq`. The message replied to is marked handled. A repeat of the id changes nothing.
 */
#[AsMessageHandler]
readonly final class SendOnlineReplyHandler
{
    public function __construct(
        private OnlineMessageRepository $messageRepository,
        private PlayerRepository $playerRepository,
        private LoungeLog $loungeLog,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineMessageNotFound
     * @throws OnlineMessageRefused
     */
    public function __invoke(SendOnlineReply $message): void
    {
        if ($this->messageRepository->find($message->messageId) !== null) {
            return;
        }

        $original = $this->messageRepository->getOfRound($message->roundId, $message->repliedToMessageId);

        if ($original->channel !== OnlineMessageChannel::ToHosts || $original->participant === null) {
            throw new OnlineMessageNotFound();
        }

        $text = SendOnlineMessageToHostsHandler::text(OnlineMessageKind::Text, $message->text);
        $host = $this->playerRepository->get($message->hostPlayerId);
        $now = $this->clock->now();

        $this->messageRepository->save(new OnlineMessage(
            id: Uuid::fromString($message->messageId),
            competition: $original->competition,
            round: $original->round,
            channel: OnlineMessageChannel::ToOne,
            kind: OnlineMessageKind::Text,
            participant: null,
            entry: null,
            author: $host,
            text: $text,
            claimedMs: null,
            receivedAt: $now,
            seq: $this->messageRepository->nextSeqOfRound($original->round->id->toString()),
            recipient: $original->participant,
        ));

        if ($original->handledAt === null) {
            $original->markHandled($host, $now);
        }

        $this->loungeLog->record($original->competition, 'round:' . strtolower($original->round->id->toString()), OnlineModerationActionType::Reply, $message->hostPlayerId, $original->participant);
    }
}
