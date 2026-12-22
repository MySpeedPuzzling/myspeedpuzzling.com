<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\ResetAdminTwoFactor;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The way back in for an admin without their phone and without backup codes
 */
#[AsCommand(
    name: 'myspeedpuzzling:admin-two-factor:reset',
    description: 'Forget an admin\'s two-factor sign-in - the next visit of /admin sets it up again',
)]
final class ResetAdminTwoFactorConsoleCommand extends Command
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private UserAccountRepository $userAccountRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'E-mail address the admin signs in with');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        /** @var string $email */
        $email = $input->getArgument('email');
        $userAccount = $this->userAccountRepository->findByEmail($email);

        if ($userAccount === null) {
            $io->error('No account with this e-mail address.');

            return self::FAILURE;
        }

        $this->messageBus->dispatch(new ResetAdminTwoFactor($userAccount->userId));
        $io->success('Two-factor sign-in reset. The next visit of /admin sets it up again.');

        return self::SUCCESS;
    }
}
