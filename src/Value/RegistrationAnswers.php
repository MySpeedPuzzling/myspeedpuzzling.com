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
        public string $phone = '',
        // To the organiser's own questions
        public RegistrationOwnAnswers $ownAnswers = new RegistrationOwnAnswers(),
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        return new self(
            privacyTicked: $request->request->getBoolean('privacy_read'),
            phone: $request->request->getString('phone'),
            ownAnswers: RegistrationOwnAnswers::fromRequest($request),
        );
    }

    public function withOwnAnswers(RegistrationOwnAnswers $ownAnswers): self
    {
        return new self($this->privacyTicked, $this->phone, $ownAnswers);
    }

    /** As it is kept; null also for what is no number (RegistrationQuestions::missingIn() refuses it) */
    public function phoneNumber(): null|string
    {
        $phone = RegistrationPhone::read($this->phone);

        return $phone === false ? null : $phone;
    }
}
