<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Doctrine\DBAL\Exception as DbalException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\ConversationRequestAlreadyPending;
use SpeedPuzzling\Web\Exceptions\DirectMessagesDisabled;
use SpeedPuzzling\Web\Exceptions\MessagingMuted;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Results\RefusedFirstMessage;
use SpeedPuzzling\Web\Value\ConversationStatus;
use SpeedPuzzling\Web\Value\FirstMessageRefusal;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

/**
 * What stands in the way of a first message, asked before anybody types and again when it is sent. The rules are
 * StartConversationHandler's, with one difference: a request of the writer's that was ignored counts as not answered yet.
 * The handler lets a new one through there - a form instead of "still waiting" would tell the writer that they are ignored.
 */
readonly final class FirstMessageRefusals
{
    public function __construct(
        private ConversationRepository $conversationRepository,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function before(Player $writer, Player $recipient, bool $aboutOffer): null|RefusedFirstMessage
    {
        if ($writer->isMessagingMuted($this->clock->now())) {
            return new RefusedFirstMessage(FirstMessageRefusal::Paused);
        }

        if ($aboutOffer === false && $recipient->allowDirectMessages === false) {
            return new RefusedFirstMessage(FirstMessageRefusal::DirectMessagesOff);
        }

        return $this->openRequest($writer, $recipient);
    }

    /**
     * The conversation the message would go to: a request is answered by accepting it, not by a message
     */
    public function in(Conversation $conversation, Player $writer): null|RefusedFirstMessage
    {
        return $conversation->status !== ConversationStatus::Accepted && $conversation->recipient?->id->equals($writer->id) === true
            ? new RefusedFirstMessage(FirstMessageRefusal::TheyWroteFirst, $conversation->id->toString())
            : null;
    }

    public function after(HandlerFailedException|DbalException $exception, Player $writer, Player $recipient): RefusedFirstMessage
    {
        if ($exception instanceof DbalException) {
            // An error for us, as the broken page was: only the person reads a notice instead
            $this->logger->error('The database refused a first message', ['exception' => $exception]);

            return new RefusedFirstMessage(FirstMessageRefusal::Failed);
        }

        $refused = match (true) {
            $exception->getWrappedExceptions(MessagingMuted::class, true) !== [] => new RefusedFirstMessage(FirstMessageRefusal::Paused),
            $exception->getWrappedExceptions(DirectMessagesDisabled::class, true) !== [] => new RefusedFirstMessage(FirstMessageRefusal::DirectMessagesOff),
            $exception->getWrappedExceptions(ConversationRequestAlreadyPending::class, true) !== [] => $this->openRequest($writer, $recipient),
            default => null,
        };

        if ($refused === null) {
            // The person reads "try again" and keeps their words, so nobody else would tell us
            $this->logger->warning('A first message could not be sent', ['exception' => $exception]);
        }

        return $refused ?? new RefusedFirstMessage(FirstMessageRefusal::Failed);
    }

    private function openRequest(Player $writer, Player $recipient): null|RefusedFirstMessage
    {
        if ($this->conversationRepository->findAcceptedBetween($writer, $recipient) !== null) {
            return null;
        }

        $theirs = $this->conversationRepository->findPendingBetween($recipient, $writer);

        if ($theirs !== null) {
            return new RefusedFirstMessage(FirstMessageRefusal::TheyWroteFirst, $theirs->id->toString());
        }

        $own = $this->conversationRepository->findUnansweredOf($writer, $recipient);

        return $own !== null
            ? new RefusedFirstMessage(FirstMessageRefusal::WaitingForAnswer, $own->id->toString())
            : null;
    }
}
