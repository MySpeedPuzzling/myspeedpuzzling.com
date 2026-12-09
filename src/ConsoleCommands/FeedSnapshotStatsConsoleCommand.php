<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\SnapshotFeedStats;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Daily on lily (`57 2 * * *`, after the activity summary) - docs/features/home-feed/ranking.md
 */
#[AsCommand(
    name: 'myspeedpuzzling:feed:snapshot-stats',
    description: 'Copy the Home feed counters from Redis into feed_daily_stats',
)]
final class FeedSnapshotStatsConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'UTC days back, today included', '2');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $input->getOption('days');
        $envelope = $this->messageBus->dispatch(new SnapshotFeedStats(is_numeric($days) ? (int) $days : 2));

        /** @var HandledStamp $handled */
        $handled = $envelope->last(HandledStamp::class);
        /** @var int $stored */
        $stored = $handled->getResult();

        (new SymfonyStyle($input, $output))->success("Stored {$stored} feed counter rows.");

        return Command::SUCCESS;
    }
}
