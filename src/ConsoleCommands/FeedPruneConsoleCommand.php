<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\PruneFeedEvents;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Daily on lily (`47 3 * * *`, after the notifications prune) - docs/features/home-feed/phase-2-feed.md
 */
#[AsCommand(
    name: 'myspeedpuzzling:feed:prune',
    description: 'Delete Home feed rows older than 90 days',
)]
final class FeedPruneConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $envelope = $this->messageBus->dispatch(new PruneFeedEvents());

        /** @var null|HandledStamp $handled */
        $handled = $envelope->last(HandledStamp::class);
        /** @var int $deleted */
        $deleted = $handled?->getResult() ?? 0;

        (new SymfonyStyle($input, $output))->success("Deleted {$deleted} feed rows older than 90 days.");

        return Command::SUCCESS;
    }
}
