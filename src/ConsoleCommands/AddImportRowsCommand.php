<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddImportRows;
use SpeedPuzzling\Web\Message\ConfirmImportMapping;
use SpeedPuzzling\Web\Repository\DataImportRepository;
use SpeedPuzzling\Web\Repository\DataImportSheetRepository;
use SpeedPuzzling\Web\Value\DataImport\AddImportRowsOutcome;
use SpeedPuzzling\Web\Value\DataImport\ImportMapping;
use SpeedPuzzling\Web\Value\DataImport\ImportQuestionType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[AsCommand(
    name: 'myspeedpuzzling:add-import-rows',
    description: '"Add" of a player\'s import in their place - only after they said yes to it',
)]
final class AddImportRowsCommand extends Command
{
    public function __construct(
        private readonly DataImportRepository $imports,
        private readonly DataImportSheetRepository $sheets,
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('importId', InputArgument::REQUIRED, 'The import\'s id');
        $this->addOption('undated', null, InputOption::VALUE_REQUIRED, 'The player\'s answer about solves without a date: "collection_only" or a year');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $style = new SymfonyStyle($input, $output);
        /** @var string $importId */
        $importId = $input->getArgument('importId');
        $import = Uuid::isValid($importId) ? $this->imports->find($importId) : null;

        if ($import === null) {
            $style->writeln('not_found');

            return Command::INVALID;
        }

        $playerId = $import->player->id->toString();
        $undated = $input->getOption('undated');
        $answered = false;

        foreach (is_string($undated) ? $this->sheets->ofImport($import) : [] as $sheet) {
            $asked = array_any(
                $sheet->mapping === null ? [] : ImportMapping::fromArray($sheet->mapping)->questions,
                static fn ($question): bool => $question->type === ImportQuestionType::UndatedSolves,
            );

            if ($asked) {
                $this->messageBus->dispatch(new ConfirmImportMapping($importId, $playerId, $sheet->id->toString(), $sheet->mappingVersion, answers: [ImportQuestionType::UndatedSolves->value => $undated]));
                $answered = true;
            }
        }

        if ($answered) {
            // Its rows are read again by the worker first
            $style->writeln('answered - run it again without --undated once the rows are read');

            return Command::SUCCESS;
        }

        if (is_string($undated)) {
            $style->writeln('no sheet asks about solves without a date - nothing was answered or added');

            return Command::FAILURE;
        }

        /** @var HandledStamp $handled */
        $handled = $this->messageBus->dispatch(new AddImportRows(Uuid::uuid7()->toString(), $importId, $playerId))->last(HandledStamp::class);
        /** @var AddImportRowsOutcome $outcome */
        $outcome = $handled->getResult();
        $style->writeln(sprintf('%s: %d rows', $outcome->status, $outcome->rows));

        foreach ($outcome->skipped as $reason => $rows) {
            $style->writeln(sprintf('not taken, %s: %d rows', $reason, $rows));
        }

        return Command::SUCCESS;
    }
}
