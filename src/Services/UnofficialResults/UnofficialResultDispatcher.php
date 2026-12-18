<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\UnofficialResults;

use SpeedPuzzling\Web\Exceptions\UnofficialResultRefused;
use SpeedPuzzling\Web\Value\UnofficialResultRefusal;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Dispatches an unofficial result message for a page and hands back the rules' refusal, if any (the bus wraps what the
 * handler threw) - anything else is thrown on
 */
readonly final class UnofficialResultDispatcher
{
    public function __construct(
        private MessageBusInterface $messageBus,
    ) {
    }

    public function dispatch(object $message): null|UnofficialResultRefusal
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (HandlerFailedException $failed) {
            // A refusal of RecordUnofficialResult comes wrapped twice (dispatched by SendUnofficialResultHandler)
            $previous = $failed->getPrevious();

            while ($previous instanceof HandlerFailedException) {
                $previous = $previous->getPrevious();
            }

            if ($previous instanceof UnofficialResultRefused) {
                return $previous->refusal;
            }

            throw $failed;
        }

        return null;
    }
}
