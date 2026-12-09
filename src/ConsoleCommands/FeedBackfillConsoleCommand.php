<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\BackfillFeedEvents;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Queues one BackfillFeedEvents per UTC day, newest first, on the `imports` queue (D17). Idempotent - run it again
 * whenever; `--days=1` first on production, timed. `--sync` handles the days in this process (preview, tests).
 */
#[AsCommand(
    name: 'myspeedpuzzling:feed:backfill',
    description: 'Fill the Home feed log from the last N days of history',
)]
final class FeedBackfillConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'How many days back (today included)', '30');
        $this->addOption('sync', null, InputOption::VALUE_NONE, 'Handle the days here instead of queueing them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        /** @var string $daysOption */
        $daysOption = $input->getOption('days');
        $days = (int) $daysOption;

        if ($days < 1 || $days > 90) {
            $io->error('Days must be between 1 and 90 (the log keeps 90 days).');

            return Command::FAILURE;
        }

        $today = $this->clock->now()->setTime(0, 0);
        $stamps = $input->getOption('sync') === true ? [new TransportNamesStamp(['sync'])] : [];

        for ($day = 0; $day < $days; $day++) {
            $this->messageBus->dispatch(new BackfillFeedEvents($today->modify("-{$day} days")->format('Y-m-d')), $stamps);
        }

        $io->success($stamps === [] ? "Queued {$days} days." : "Backfilled {$days} days.");

        return Command::SUCCESS;
    }
}
