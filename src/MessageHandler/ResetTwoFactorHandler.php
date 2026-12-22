<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Message\ResetTwoFactor;
use SpeedPuzzling\Web\Message\TwoFactorChanged;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\TwoFactorRepository;
use SpeedPuzzling\Web\Services\AuthAuditRecorder;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Off, every trusted device is forgotten. An admin's next visit of /admin asks to set it up again
 */
#[AsMessageHandler]
final readonly class ResetTwoFactorHandler
{
    public function __construct(
        private TwoFactorRepository $twoFactorRepository,
        private AuthAuditRecorder $authAuditRecorder,
        private LoggerInterface $logger,
        private PlayerRepository $playerRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(ResetTwoFactor $message): void
    {
        $twoFactor = $this->twoFactorRepository->findByUserId($message->userId);

        if ($twoFactor === null) {
            return;
        }

        $this->twoFactorRepository->delete($twoFactor);

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: AuthAuditEventType::TwoFactorReset,
            userId: $message->userId,
        ));

        $this->messageBus->dispatch(new TwoFactorChanged($message->userId, enabled: false));

        if ($this->playerRepository->findByUserId($message->userId)?->isAdmin === true) {
            $this->logger->warning('Two-factor sign-in of an admin was reset.', ['user_id' => $message->userId]);
        }
    }
}
