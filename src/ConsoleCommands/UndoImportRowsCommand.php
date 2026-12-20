<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\UndoImportRows;
use SpeedPuzzling\Web\Repository\DataImportRepository;
use SpeedPuzzling\Web\Value\DataImport\AddImportRowsOutcome;
use SpeedPuzzling\Web\Value\DataImportUndoScope;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[AsCommand(
    name: 'myspeedpuzzling:undo-import-rows',
    description: 'Take back what the named rows of a player\'s import added - only after they said yes to it',
)]
final class UndoImportRowsCommand extends Command
{
    public function __construct(
        private readonly DataImportRepository $imports,
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('importId', InputArgument::REQUIRED, 'The import\'s id');
        $this->addArgument('reason', InputArgument::REQUIRED, 'Why - kept with the Undo');
        $this->addArgument('rowIds', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'The ids of the rows');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $style = new SymfonyStyle($input, $output);
        /** @var string $importId */
        $importId = $input->getArgument('importId');
        /** @var string $reason */
        $reason = $input->getArgument('reason');
        /** @var list<string> $rowIds */
        $rowIds = $input->getArgument('rowIds');
        $import = Uuid::isValid($importId) ? $this->imports->find($importId) : null;

        if ($import === null) {
            $style->writeln('not_found');

            return Command::INVALID;
        }

        /** @var HandledStamp $handled */
        $handled = $this->messageBus->dispatch(new UndoImportRows(
            requestId: Uuid::uuid7()->toString(),
            importId: $importId,
            requestedByPlayerId: $import->player->id->toString(),
            scope: DataImportUndoScope::Rows,
            rowIds: $rowIds,
            asAdmin: true,
            reason: $reason,
        ))->last(HandledStamp::class);
        /** @var AddImportRowsOutcome $outcome */
        $outcome = $handled->getResult();
        $style->writeln(sprintf('%s: %d rows', $outcome->status, $outcome->rows));

        return Command::SUCCESS;
    }
}
