<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersClosed;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Message\ChangeGuestRegistrationAnswers;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Services\GuestRegistrationAccess;
use SpeedPuzzling\Web\Services\RegistrationOwnQuestions;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChangeGuestRegistrationAnswersHandler
{
    public function __construct(
        private GuestRegistrationRepository $guestRegistrationRepository,
        private GuestRegistrationAccess $access,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private RegistrationOwnQuestions $ownQuestions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws GuestRegistrationNotFound
     * @throws GuestRegistrationRefused
     * @throws RegistrationAnswersClosed
     * @throws RegistrationAnswersMissing
     */
    public function __invoke(ChangeGuestRegistrationAnswers $message): void
    {
        if ($this->isCompetitionPubliclyVisible->check($message->competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $registration = $this->guestRegistrationRepository->get($message->registrationId);

        if ($registration->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new GuestRegistrationNotFound();
        }

        $this->ownQuestions->change($this->access->participantToChange($registration), $message->answers, $message->shownAnswers, $this->clock->now());
    }
}
