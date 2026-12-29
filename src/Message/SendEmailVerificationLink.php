<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

readonly final class SendEmailVerificationLink
{
    /** What the audit log calls it (email_audit_log.email_type): its template's name */
    public const string EMAIL_TYPE = 'verify_email';

    public function __construct(
        public string $userId,
        public null|string $fallbackLocale = null,
    ) {
    }
}
