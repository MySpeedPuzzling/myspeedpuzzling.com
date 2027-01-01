<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use Doctrine\Persistence\ManagerRegistry;
use SpeedPuzzling\Web\Message\RemindOfRunningStopwatches;
use SpeedPuzzling\Web\Message\SendEventReminders;
use SpeedPuzzling\Web\Message\TellEventChanges;
use SpeedPuzzling\Web\Message\TellMonthReady;
use SpeedPuzzling\Web\Message\TellWishlistOffers;
use SpeedPuzzling\Web\Message\TellYearAgo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

/**
 * Every five minutes on lily (docs/features/event-reminders.md, event-changed.md, stopwatch.md "Still running", quiet-notices.md).
 * Safe to run any time and again. One that fails keeps no other back: the rest is sent, then the run says what went wrong. The
 * changes of events come after the reminders - what a reminder has just said is not told twice (within four minutes,
 * TellEventChangesHandler::JUST_REMINDED) - and last: they look at everybody going anywhere.
 */
#[AsCommand('myspeedpuzzling:send-reminders', 'Reminds players of their round that starts soon, their event tomorrow and a stopwatch still running, and tells them of offers from their wishlist, their finished month, a puzzle of theirs a year ago and what changed at their event')]
final class SendRemindersConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly ManagerRegistry $doctrine,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $failure = null;

        foreach (
            [
                'reminders of rounds and events' => new SendEventReminders(),
                'reminders of stopwatches' => new RemindOfRunningStopwatches(),
                'told of offers from their wishlist' => new TellWishlistOffers(),
                'told that their month is ready' => new TellMonthReady(),
                'reminded of a puzzle a year ago' => new TellYearAgo(),
                'told of a change' => new TellEventChanges(),
            ] as $what => $message
        ) {
            try {
                $output->writeln("{$this->send($message)} {$what}");
            } catch (Throwable $exception) {
                $output->writeln("Failed: {$what}");
                $failure ??= $exception;
                // Closed by the failure, the next one needs an open one
                $this->doctrine->resetManager();
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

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
