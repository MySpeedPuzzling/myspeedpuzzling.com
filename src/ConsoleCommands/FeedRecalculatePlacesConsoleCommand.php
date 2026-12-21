<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RecalculateFeedPlaces;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Once after the rule of who counts in a card's place changed (docs/features/home-feed/phase-2-feed.md "Facts") - not a
 * cron. Queues one RecalculateFeedPlaces per UTC day, newest first, on the `imports` queue; `--sync` handles the days
 * in this process and prints what changed. Idempotent; `--days=1 --sync` first on production, timed.
 */
#[AsCommand(
    name: 'myspeedpuzzling:feed:recalculate-places',
    description: 'Work out the places on the stored Home feed finish rows again',
)]
final class FeedRecalculatePlacesConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'How many UTC days back (today included)', '91');
        $this->addOption('sync', null, InputOption::VALUE_NONE, 'Handle the days here instead of queueing them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        /** @var string $daysOption */
        $daysOption = $input->getOption('days');
        $days = (int) $daysOption;

        // The log keeps 90 days back from now: with today's, 91 UTC dates
        if ($days < 1 || $days > 91) {
            $io->error('Days must be between 1 and 91 (the log keeps 90 days).');

            return Command::FAILURE;
        }

        $today = $this->clock->now()->setTime(0, 0);
        $sync = $input->getOption('sync') === true;

        for ($day = 0; $day < $days; $day++) {
            $date = $today->modify("-{$day} days")->format('Y-m-d');
            $envelope = $this->messageBus->dispatch(
                new RecalculateFeedPlaces($date),
                $sync ? [new TransportNamesStamp(['sync'])] : [],
            );

            if ($sync) {
                /** @var null|array{rows: int, changed: int} $result */
                $result = $envelope->last(HandledStamp::class)?->getResult();
                $io->writeln(sprintf('%s: %d rows with a time, %d changed', $date, $result['rows'] ?? 0, $result['changed'] ?? 0));
            }
        }

        $io->success($sync ? "Recalculated {$days} days." : "Queued {$days} days.");

        return Command::SUCCESS;
    }
}
