<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\RereadImport;
use SpeedPuzzling\Web\Value\DataImport\RereadImportOutcome;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[AsCommand(
    name: 'myspeedpuzzling:reread-import',
    description: 'Read a player\'s import again as the known export it is (nothing is added - the player taps "Add")',
)]
final class RereadImportCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('importId', InputArgument::REQUIRED, 'The import\'s id');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var string $importId */
        $importId = $input->getArgument('importId');
        /** @var HandledStamp $handled */
        $handled = $this->messageBus->dispatch(new RereadImport($importId))->last(HandledStamp::class);
        /** @var RereadImportOutcome $outcome */
        $outcome = $handled->getResult();
        (new SymfonyStyle($input, $output))->writeln($outcome->value);

        // "Not possible" is an answer, not a failure of the command
        return Command::SUCCESS;
    }
}
