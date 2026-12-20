<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\PruneOnlineSlides;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Daily on lily.srv (docs/TODO.md "Online venue - stage")
 */
#[AsCommand(
    name: 'myspeedpuzzling:prune-online-slides',
    description: 'Delete the stage\'s slides and stages 30 days after their event, and slide files no row references',
)]
final class PruneOnlineSlidesCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $envelope = $this->messageBus->dispatch(new PruneOnlineSlides());

        /** @var HandledStamp $handledStamp */
        $handledStamp = $envelope->last(HandledStamp::class);
        /** @var array{slides: int, files: int} $pruned */
        $pruned = $handledStamp->getResult();

        (new SymfonyStyle($input, $output))->success("Deleted {$pruned['slides']} slides and {$pruned['files']} slide files nothing references.");

        return Command::SUCCESS;
    }
}
