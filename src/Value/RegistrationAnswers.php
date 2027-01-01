<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Request;

/**
 * What somebody answered to RegistrationQuestions, as sent
 */
readonly final class RegistrationAnswers
{
    public const string TEAMS_FIELD = 'team';

    public function __construct(
        public bool $privacyTicked = false,
        public string $phone = '',
        // To the organiser's own questions
        public RegistrationOwnAnswers $ownAnswers = new RegistrationOwnAnswers(),
        // Whom they registered together with them and under what name, by the round's id: where one person registers the whole pair or team
        public RegistrationOwnAnswers $teams = new RegistrationOwnAnswers(),
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        return new self(
            privacyTicked: $request->request->getBoolean('privacy_read'),
            phone: $request->request->getString('phone'),
            ownAnswers: RegistrationOwnAnswers::fromRequest($request),
            teams: RegistrationOwnAnswers::fromRequest($request, self::TEAMS_FIELD),
        );
    }

    public function withOwnAnswers(RegistrationOwnAnswers $ownAnswers): self
    {
        return new self($this->privacyTicked, $this->phone, $ownAnswers, $this->teams);
    }

    /**
     * @param array<string, TeamToRegister> $teams by round id, as they were read (WholeTeams::readAll())
     */
    public function withTeams(array $teams): self
    {
        return new self($this->privacyTicked, $this->phone, $this->ownAnswers, new RegistrationOwnAnswers(array_map(
            static fn (TeamToRegister $team): RegistrationOwnAnswer => new RegistrationOwnAnswer($team->name ?? '', people: RegistrationNamedPerson::typed(...$team->names())),
            $teams,
        )));
    }

    /** As it is kept; null also for what is no number (RegistrationQuestions::missingIn() refuses it) */
    public function phoneNumber(): null|string
    {
        $phone = RegistrationPhone::read($this->phone);

        return $phone === false ? null : $phone;
    }
}
