<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\SendEventReminders;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Every five minutes on lily (docs/features/event-reminders.md). Safe to run any time and again.
 */
#[AsCommand('myspeedpuzzling:send-event-reminders', 'Reminds players of their round that starts soon and of their event tomorrow')]
final class SendEventRemindersConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var HandledStamp $handledStamp */
        $handledStamp = $this->messageBus->dispatch(new SendEventReminders())->last(HandledStamp::class);
        /** @var int $reminded */
        $reminded = $handledStamp->getResult();

        $output->writeln(sprintf('%d reminders', $reminded));

        return Command::SUCCESS;
    }
}
