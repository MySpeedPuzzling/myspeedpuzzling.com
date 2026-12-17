<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\SyncLiveVideoRoles;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitSettings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Run once per RealtimeKit app (production, the sandbox, a test app) and after every change of LiveVideoRoles -
 * docs/features/online-competitions/venue.md §2.3
 */
#[AsCommand(
    name: 'myspeedpuzzling:live-video:roles',
    description: 'Create or update the RealtimeKit presets puzzler, host and viewer from LiveVideoRoles',
)]
final class LiveVideoRolesConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RealtimeKitSettings $realtimeKitSettings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only say what would change');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($this->realtimeKitSettings->isAvailable() === false) {
            $io->error('REALTIMEKIT_ACCOUNT_ID, REALTIMEKIT_APP_ID and REALTIMEKIT_API_TOKEN must all be set.');

            return Command::FAILURE;
        }

        try {
            $envelope = $this->messageBus->dispatch(new SyncLiveVideoRoles(dryRun: $input->getOption('dry-run') === true));
        } catch (HandlerFailedException $e) {
            $failed = $e->getPrevious();

            if ($failed instanceof RealtimeKitRequestFailed) {
                $io->error($failed->getMessage());

                return Command::FAILURE;
            }

            throw $e;
        }

        /** @var array<string, string> $report */
        $report = $envelope->last(HandledStamp::class)?->getResult() ?? [];
        $io->table(['Role', 'Result'], array_map(static fn (string $role, string $result): array => [$role, $result], array_keys($report), $report));

        return Command::SUCCESS;
    }
}
