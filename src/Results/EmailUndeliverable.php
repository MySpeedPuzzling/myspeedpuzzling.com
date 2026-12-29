<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\EmailBounceReason;
use SpeedPuzzling\Web\Value\EmailSuppressionSource;

/**
 * Why e-mails to a player's address do not arrive (an SES permanent bounce, a domain that does not exist, or a block
 * by hand), for the banner
 */
readonly final class EmailUndeliverable
{
    public function __construct(
        /** SES bounceSubType: NoEmail, General, Suppressed, OnAccountSuppressionList, … */
        public null|string $bounceSubType,
        /** The receiving server's own words, e.g. "smtp; 550 5.1.1 user unknown" */
        public null|string $diagnosticCode,
        public EmailSuppressionSource $source = EmailSuppressionSource::HardBounce,
        /** Blocked by hand: why, written by the team for the player */
        public null|string $reason = null,
        /** The last bounce, or since when it is blocked */
        public null|DateTimeImmutable $since = null,
    ) {
    }

    /**
     * Nothing at all is sent to the address, sign-in links included
     */
    public function blocksAllMail(): bool
    {
        return $this->source === EmailSuppressionSource::Manual;
    }

    /**
     * Null for an address blocked by hand: the team's own words are in $reason
     */
    public function bounceReason(): null|EmailBounceReason
    {
        return EmailBounceReason::ofSuppression($this->source, $this->bounceSubType, $this->diagnosticCode);
    }
}
