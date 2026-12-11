<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RecordMembershipDays;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Daily, shortly after midnight UTC: who was a member yesterday (docs/features/membership-days.md). Re-running is safe.
 */
#[AsCommand(
    name: 'myspeedpuzzling:record-membership-days',
    description: 'Record who was a member during a UTC day (default: yesterday).',
)]
final class RecordMembershipDaysCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('day', null, InputOption::VALUE_REQUIRED, 'The UTC day (Y-m-d); only yesterday is reliable');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $utc = new DateTimeZone('UTC');
        $today = new DateTimeImmutable($this->clock->now()->setTimezone($utc)->format('Y-m-d'), $utc);

        /** @var null|string $dayOption */
        $dayOption = $input->getOption('day');
        $day = $today->modify('-1 day');

        if ($dayOption !== null) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $dayOption, $utc);

            if ($parsed === false || $parsed >= $today) {
                $io->error('--day must be a past UTC day in the form Y-m-d.');

                return Command::FAILURE;
            }

            $day = $parsed;
        }

        $envelope = $this->messageBus->dispatch(new RecordMembershipDays($day));

        /** @var HandledStamp $handledStamp */
        $handledStamp = $envelope->last(HandledStamp::class);
        /** @var int $written */
        $written = $handledStamp->getResult();

        $io->success(sprintf('%s: %d members recorded.', $day->format('Y-m-d'), $written));

        return Command::SUCCESS;
    }
}
