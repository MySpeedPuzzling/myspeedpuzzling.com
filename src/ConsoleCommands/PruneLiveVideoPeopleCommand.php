<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\PruneLiveVideoPeople;
use SpeedPuzzling\Web\Results\PrunedLiveVideoPeople;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Daily (docs/features/online-competitions/venue.md §2.8). The privacy policy says 7 days: change both together.
 */
#[AsCommand(
    name: 'myspeedpuzzling:prune-live-video-people',
    description: 'Delete the people of the live video rooms at RealtimeKit this many days after their event',
)]
final class PruneLiveVideoPeopleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('days', InputArgument::OPTIONAL, 'Days after the end of the event', '7');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        /** @var string $daysArgument */
        $daysArgument = $input->getArgument('days');
        $days = (int) $daysArgument;

        if ($days < 1) {
            $io->error('Days must be a positive integer.');

            return Command::FAILURE;
        }

        $pruned = $this->messageBus->dispatch(new PruneLiveVideoPeople($days))->last(HandledStamp::class)?->getResult();
        assert($pruned instanceof PrunedLiveVideoPeople);

        $io->success(sprintf(
            'Deleted %d participants of %d live video rooms at RealtimeKit (left for the next run: %d failed, %d in use, %d not reached).',
            $pruned->participants,
            $pruned->rooms,
            $pruned->failed,
            $pruned->inUse,
            $pruned->left,
        ));

        return Command::SUCCESS;
    }
}
