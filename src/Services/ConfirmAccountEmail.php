<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\PushNewsletterSubscriberToListmonk;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Repository\EmailSuppressionRepository;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What a proven address changes - the same for the link and for the code of the confirmation e-mail. Called from their
 * handlers only (its changes are saved by their transaction).
 */
readonly final class ConfirmAccountEmail
{
    public function __construct(
        private EmailSuppressionRepository $emailSuppressionRepository,
        private AuthAuditRecorder $authAuditRecorder,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(UserAccount $userAccount): void
    {
        $now = $this->clock->now();
        $alreadyVerified = $userAccount->emailVerifiedAt !== null;
        $userAccount->markEmailVerified($now);

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: AuthAuditEventType::EmailVerified,
            userId: $userAccount->userId,
        ));

        $suppression = $this->emailSuppressionRepository->findByEmail($userAccount->email);

        // Only by a first confirmation: an old link opened again proves nothing about a mailbox that died since
        if ($alreadyVerified === false && $suppression !== null && $suppression->isLiftedByConfirmation() && $suppression->lift($now)) {
            $this->emailSuppressionRepository->delete($suppression);
        }

        if ($alreadyVerified === false) {
            // Only verified addresses are newsletter recipients (GetNewsletterRecipients): a player who
            // ticked the newsletter at registration enters Listmonk now, not with the next sync
            $this->messageBus->dispatch(new PushNewsletterSubscriberToListmonk($userAccount->email));
        }
    }
}
