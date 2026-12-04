<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\PublishLeagueWizard;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Every nested message runs in this handler's transaction (each in its own savepoint): the home first, then the events,
 * then the league - whatever refuses leaves everything as it was.
 */
#[AsMessageHandler]
readonly final class PublishLeagueWizardHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(PublishLeagueWizard $message): void
    {
        if ($message->series !== null) {
            $this->messageBus->dispatch($message->series);
        }

        foreach ($message->events as $event) {
            $this->messageBus->dispatch($event);
        }

        $this->messageBus->dispatch($message->league);
    }
}
