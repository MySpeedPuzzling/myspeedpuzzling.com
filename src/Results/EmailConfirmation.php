<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\EmailVerificationTokenSigner;
use SpeedPuzzling\Web\Value\EmailBounceReason;
use SpeedPuzzling\Web\Value\EmailConfirmationStep;
use SpeedPuzzling\Web\Value\MailProviderName;

/**
 * The signed-in player's own address that is still to be confirmed (docs/features/email-confirmation.md). Everything is
 * read from what happened to our e-mails, nothing from the session - so every device and every tab says the same.
 */
readonly final class EmailConfirmation
{
    /**
     * How long an answer to "try again" is waited for. A wrong address is refused within a second or two; a server
     * still silent after this proves nothing any more, and nobody stays locked behind it
     */
    public const int ANSWER_WITHIN_SECONDS = 60;

    private const int ANOTHER_AFTER_SECONDS = 45;

    public function __construct(
        public string $email,
        public EmailConfirmationStep $step,
        /** Registered since the rule and never confirmed any address: UserAccount::$emailConfirmationDue */
        public bool $due,
        /** Why it did not arrive - with NotAccepted and WrongAddress */
        public null|EmailBounceReason $reason = null,
        /** The newest confirmation e-mail was asked for */
        public null|DateTimeImmutable $sentAt = null,
    ) {
    }

    /**
     * @param null|DateTimeImmutable $sentAt the newest confirmation e-mail was asked for
     * @param null|EmailUndeliverable $undeliverable the address is on the suppression list
     * @param null|EmailBounceReason $bounce what happened to the newest confirmation e-mail
     */
    public static function of(
        string $email,
        bool $due,
        null|DateTimeImmutable $sentAt,
        null|EmailUndeliverable $undeliverable,
        null|EmailBounceReason $bounce,
        DateTimeImmutable $now,
    ): self {
        if ($undeliverable !== null) {
            $reason = $undeliverable->bounceReason();
            $answered = $sentAt === null || $undeliverable->since === null || $undeliverable->since >= $sentAt;

            if ($answered) {
                $wrong = $reason?->provesTheAddressWrong() === true;

                return new self($email, $wrong ? EmailConfirmationStep::WrongAddress : EmailConfirmationStep::NotAccepted, $due, $reason, $sentAt);
            }

            if ($now < $sentAt->modify(sprintf('+%d seconds', self::ANSWER_WITHIN_SECONDS))) {
                return new self($email, EmailConfirmationStep::TryingAgain, $due, $reason, $sentAt);
            }
        }

        if ($bounce !== null) {
            return new self($email, EmailConfirmationStep::NotAccepted, $due, $bounce, $sentAt);
        }

        $stillWorks = $sentAt !== null && $sentAt->modify(EmailVerificationTokenSigner::LIFETIME) > $now;

        return new self($email, $stillWorks ? EmailConfirmationStep::EnterCode : EmailConfirmationStep::AskForCode, $due, sentAt: $sentAt);
    }

    /**
     * A new account whose first e-mail came back: another address before anything else (EmailConfirmationGateSubscriber).
     * Never an account from before the rule, never one that had a confirmed address once.
     */
    public function mustCorrectTheAddress(): bool
    {
        return $this->due && in_array($this->step, [EmailConfirmationStep::WrongAddress, EmailConfirmationStep::TryingAgain], true);
    }

    public function notAccepted(): bool
    {
        return $this->step === EmailConfirmationStep::NotAccepted;
    }

    /**
     * Until when the button that sends another one is held back: the first may still be on its way
     */
    public function secondsBeforeAnother(DateTimeImmutable $now): int
    {
        return $this->sentAt === null ? 0 : max(0, $this->sentAt->getTimestamp() + self::ANOTHER_AFTER_SECONDS - $now->getTimestamp());
    }

    public function provider(): string
    {
        return MailProviderName::of($this->email);
    }
}
