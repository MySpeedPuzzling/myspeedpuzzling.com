<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Request;

/**
 * What somebody answered to RegistrationQuestions, as sent
 */
readonly final class RegistrationAnswers
{
    public function __construct(
        public bool $privacyTicked = false,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        return new self(privacyTicked: $request->request->getBoolean('privacy_read'));
    }
}
