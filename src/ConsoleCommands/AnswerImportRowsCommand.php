<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\DataImportNotFound;
use SpeedPuzzling\Web\Exceptions\ImportRowAnswerRefused;
use SpeedPuzzling\Web\Exceptions\ImportRowsChangedMeanwhile;
use SpeedPuzzling\Web\Message\AnswerImportRows;
use SpeedPuzzling\Web\Repository\DataImportRepository;
use SpeedPuzzling\Web\Value\DataImport\ImportField;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[AsCommand(
    name: 'myspeedpuzzling:answer-import-rows',
    description: 'Say who solved the named rows of a player\'s import, or leave them out - only after they said so (nothing is added)',
)]
final class AnswerImportRowsCommand extends Command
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
        $this->addArgument('rowIds', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'The ids of the rows');
        $this->addOption('with', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A guest\'s name or a player\'s "#CODE" (repeat it for a team)');
        $this->addOption('status', null, InputOption::VALUE_REQUIRED, 'What the rows are: "result" (the puzzle is not theirs), "owned", "wish_list" or "both"');
        $this->addOption('type', null, InputOption::VALUE_REQUIRED, 'How they were solved, when the file does not say it clearly: "solo", "duo" or "team"');
        $this->addOption('leave-out', null, InputOption::VALUE_NONE, 'Leave the rows out instead');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var string $importId */
        $importId = $input->getArgument('importId');
        /** @var list<string> $rowIds */
        $rowIds = $input->getArgument('rowIds');
        /** @var list<string> $with */
        $with = $input->getOption('with');
        $status = $input->getOption('status');
        $type = $input->getOption('type');
        $leaveOut = $input->getOption('leave-out') === true;
        $answers = [];

        if ($with !== []) {
            $answers[ImportField::SolvedWith->value] = implode(', ', $with);
        }

        if (is_string($status)) {
            $answers[ImportField::Status->value] = $status;
        }

        if (is_string($type)) {
            $answers[ImportField::SolvingType->value] = $type;
        }

        if (($answers !== []) === $leaveOut) {
            $output->writeln('say either --with / --status / --type or --leave-out');

            return Command::INVALID;
        }

        $import = Uuid::isValid($importId) ? $this->imports->find($importId) : null;

        if ($import === null) {
            $output->writeln('not_found');

            return Command::INVALID;
        }

        foreach ($rowIds as $rowId) {
            if (Uuid::isValid($rowId) === false) {
                $output->writeln('not_an_id ' . $rowId);

                return Command::INVALID;
            }
        }

        try {
            $answered = $this->messageBus->dispatch(new AnswerImportRows(
                $importId,
                $import->player->id->toString(),
                $rowIds,
                $answers,
                leaveOut: $leaveOut ? true : null,
            ))->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException | DataImportNotFound $exception) {
            // All of the rows or none: nothing was written
            $cause = $exception instanceof HandlerFailedException ? $exception->getPrevious() : $exception;
            $reason = match (true) {
                $cause instanceof DataImportNotFound => 'not_found',
                $cause instanceof ImportRowsChangedMeanwhile => 'changed_meanwhile',
                $cause instanceof ImportRowAnswerRefused => 'refused',
                default => throw $exception,
            };
            $output->writeln($reason . ' - no row was answered');

            return Command::FAILURE;
        }

        assert(is_int($answered));
        $output->writeln(sprintf('answered: %d rows', $answered));

        return Command::SUCCESS;
    }
}
