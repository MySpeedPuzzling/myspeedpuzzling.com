<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SensitiveParameter;
use SpeedPuzzling\Web\Entity\AccountEmailChange;
use SpeedPuzzling\Web\Exceptions\EmailChangeUndoTokenExpired;
use SpeedPuzzling\Web\Exceptions\InvalidEmailChangeUndoToken;
use SpeedPuzzling\Web\Repository\AccountEmailChangeRepository;
use SpeedPuzzling\Web\Value\EmailChangeUndoToken;

readonly final class ValidateEmailChangeUndoToken
{
    public function __construct(
        private AccountEmailChangeRepository $accountEmailChangeRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws InvalidEmailChangeUndoToken
     * @throws EmailChangeUndoTokenExpired
     */
    public function validate(#[SensitiveParameter] string $token): AccountEmailChange
    {
        $undoToken = EmailChangeUndoToken::fromString($token);
        $change = $this->accountEmailChangeRepository->findBySelector($undoToken->selector);

        if ($change === null || hash_equals($change->hashedVerifier, $undoToken->hashedVerifier()) === false) {
            throw new InvalidEmailChangeUndoToken();
        }

        if ($change->isOver($this->clock->now())) {
            throw new EmailChangeUndoTokenExpired();
        }

        return $change;
    }
}
