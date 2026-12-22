<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Message\ResetAdminTwoFactor;
use SpeedPuzzling\Web\Repository\AdminTwoFactorRepository;
use SpeedPuzzling\Web\Services\AuthAuditRecorder;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The next visit of /admin asks to set it up again; every trusted device is forgotten
 */
#[AsMessageHandler]
final readonly class ResetAdminTwoFactorHandler
{
    public function __construct(
        private AdminTwoFactorRepository $adminTwoFactorRepository,
        private AuthAuditRecorder $authAuditRecorder,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ResetAdminTwoFactor $message): void
    {
        $twoFactor = $this->adminTwoFactorRepository->findByUserId($message->userId);

        if ($twoFactor === null) {
            return;
        }

        $this->adminTwoFactorRepository->delete($twoFactor);

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: AuthAuditEventType::AdminTwoFactorReset,
            userId: $message->userId,
        ));

        $this->logger->warning('Two-factor sign-in of an admin was reset.', ['user_id' => $message->userId]);
    }
}
