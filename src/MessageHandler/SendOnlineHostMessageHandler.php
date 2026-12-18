<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineMessage;
use SpeedPuzzling\Web\Exceptions\OnlineMessageRefused;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Message\SendOnlineHostMessage;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\OnlineMessageChannel;
use SpeedPuzzling\Web\Value\OnlineMessageKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host's message to everybody in an online round (docs/features/online-competitions/venue-parts.md §2 "A host's
 * message"): one `to_all` row - the text and its author, no participant. The pages learn of it by the data-free
 * `online.message` signal the controller sends after the commit (OnlineMessageSignal) and read it through
 * `/api/compete/{token}/messages`. A repeat of the same id changes nothing. The round's next `seq` is taken under the
 * round's lock (the message is SerializedByLock), so the pages' cursor follows the commits.
 */
#[AsMessageHandler]
readonly final class SendOnlineHostMessageHandler
{
    public function __construct(
        private OnlineMessageRepository $messageRepository,
        private CompetitionRoundRepository $roundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineMessageRefused
     */
    public function __invoke(SendOnlineHostMessage $message): void
    {
        if ($this->messageRepository->find($message->messageId) !== null) {
            return;
        }

        $text = SendOnlineMessageToHostsHandler::text(OnlineMessageKind::Text, $message->text);
        $round = $this->roundRepository->get($message->roundId);

        if ($this->onlineRoundRepository->ofRound($round->id->toString()) === null) {
            throw new OnlineRoundNotFound();
        }

        $this->messageRepository->save(new OnlineMessage(
            id: Uuid::fromString($message->messageId),
            competition: $round->competition,
            round: $round,
            channel: OnlineMessageChannel::ToAll,
            kind: OnlineMessageKind::Text,
            participant: null,
            entry: null,
            author: $this->playerRepository->get($message->hostPlayerId),
            text: $text,
            claimedMs: null,
            receivedAt: $this->clock->now(),
            seq: $this->messageRepository->nextSeqOfRound($round->id->toString()),
        ));
    }
}
