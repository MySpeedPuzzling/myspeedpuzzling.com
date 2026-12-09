<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\ReweighFeedEvents;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Once after FeedWeight's rules change (docs/features/home-feed/ranking.md) - not a cron
 */
#[AsCommand(
    name: 'myspeedpuzzling:feed:reweigh',
    description: 'Work out the stored weight of Home feed finish rows again from their facts',
)]
final class FeedReweighConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'UTC days back', '90');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $input->getOption('days');
        $envelope = $this->messageBus->dispatch(new ReweighFeedEvents(is_numeric($days) ? (int) $days : 90));

        /** @var HandledStamp $handled */
        $handled = $envelope->last(HandledStamp::class);
        /** @var array{rows: int, changed: int, before: array<int, int>, after: array<int, int>} $result */
        $result = $handled->getResult();

        $io = new SymfonyStyle($input, $output);
        $share = static fn (array $weights, int $from): string => $result['rows'] === 0
            ? '-'
            : number_format(100 * array_sum(array_filter($weights, static fn (int $weight): bool => $weight >= $from, ARRAY_FILTER_USE_KEY)) / $result['rows'], 1) . ' %';

        $io->table(
            ['', 'weight 0', 'weight 1', 'weight 2', 'weight 3', '≥ 2', '≥ 1'],
            [
                ['before', ...array_values($result['before']), $share($result['before'], 2), $share($result['before'], 1)],
                ['after', ...array_values($result['after']), $share($result['after'], 2), $share($result['after'], 1)],
            ],
        );
        $io->success("{$result['rows']} finish rows read, {$result['changed']} weights changed.");

        return Command::SUCCESS;
    }
}
