<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\RemindOfRunningStopwatches;
use SpeedPuzzling\Web\Message\SendEventReminders;
use SpeedPuzzling\Web\Message\TellEventChanges;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Every five minutes on lily (docs/features/event-reminders.md, event-changed.md, stopwatch.md "Still running"). Safe to run any
 * time and again. The changes come right after the reminders: what a reminder has just said is not told twice.
 */
#[AsCommand('myspeedpuzzling:send-reminders', 'Reminds players of their round that starts soon, their event tomorrow, what changed there and a stopwatch still running')]
final class SendRemindersConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf(
            '%d reminders of rounds and events, %d told of a change, %d reminders of stopwatches',
            $this->send(new SendEventReminders()),
            $this->send(new TellEventChanges()),
            $this->send(new RemindOfRunningStopwatches()),
        ));

        return Command::SUCCESS;
    }

    private function send(object $message): int
    {
        /** @var HandledStamp $handledStamp */
        $handledStamp = $this->messageBus->dispatch($message)->last(HandledStamp::class);
        /** @var int $reminded */
        $reminded = $handledStamp->getResult();

        return $reminded;
    }
}
