<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\ForgetPicturesOfMatchedPuzzles;
use SpeedPuzzling\Web\Message\PruneCopyPhotos;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Daily on lily.srv (docs/features/collections/home-collection/STATUS.md "Launch list")
 */
#[AsCommand(
    name: 'myspeedpuzzling:prune-copy-photos',
    description: 'Delete stored photos of players\' own copies that no collection item or listing references any more (older than a day)',
)]
final class PruneCopyPhotosCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // First what a row still names and nobody can bring back (docs/features/data-import/unlisted-puzzles.md "Added by hand")
        $this->messageBus->dispatch(new ForgetPicturesOfMatchedPuzzles());
        $envelope = $this->messageBus->dispatch(new PruneCopyPhotos());

        /** @var HandledStamp $handledStamp */
        $handledStamp = $envelope->last(HandledStamp::class);
        /** @var int $deleted */
        $deleted = $handledStamp->getResult();

        (new SymfonyStyle($input, $output))->success("Deleted {$deleted} photo objects nothing references.");

        return Command::SUCCESS;
    }
}
