<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Request;

/**
 * What the form of a registration without an account asks (docs/features/competitions-management/registration.md "Without
 * an account"), as typed
 */
readonly final class GuestRegistrationForm
{
    public function __construct(
        public string $name = '',
        public string $email = '',
        public string $country = '',
        /** @var list<string> */
        public array $roundIds = [],
        public string $divisionId = '',
        public bool $privacyTicked = false,
        public string $phone = '',
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        return new self(
            name: $request->request->getString('name'),
            email: trim($request->request->getString('email')),
            country: $request->request->getString('country'),
            roundIds: array_values(array_map(strtolower(...), array_filter($request->request->all('rounds'), is_string(...)))),
            divisionId: $request->request->getString('division'),
            privacyTicked: RegistrationAnswers::fromRequest($request)->privacyTicked,
            phone: RegistrationAnswers::fromRequest($request)->phone,
        );
    }

    public function withoutEmail(): self
    {
        return new self($this->name, '', $this->country, $this->roundIds, $this->divisionId, $this->privacyTicked, $this->phone);
    }

    public function answers(): RegistrationAnswers
    {
        return new RegistrationAnswers($this->privacyTicked, $this->phone);
    }
}
