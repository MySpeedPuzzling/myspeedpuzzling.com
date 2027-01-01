<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\InvalidRegistrationSettings;
use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\CompetitionRegistrationMailer;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\SpotGivenNotifications;
use SpeedPuzzling\Web\Services\WholeTeamRounds;
use SpeedPuzzling\Web\Value\RegistrationEmail;
use SpeedPuzzling\Web\Value\RegistrationQuestions;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Switching management on: every row already "going" holds a spot (reserved) - the settings page says how many.
 * Switching it off: the event is an open "I'm going" list again, so the waitlist becomes going too (the page says how
 * many) and gets the "a spot opened up" e-mail the waitlist was promised. No waitlisted row stays behind on an event
 * that does not manage registration (CompetitionParticipantGoing) - not even the row of somebody who left the waitlist,
 * since joining again restores it. Statuses, payments and check-ins stay on the rows and count again when management
 * is switched back on.
 *
 * People starting or ceasing to choose their rounds (registration.md "Per round"): payments and check-ins go along, from
 * the event to each round and back, and nobody gets an e-mail about it (RoundRegistrations).
 */
#[AsMessageHandler]
readonly final class ChangeCompetitionRegistrationSettingsHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionRegistrationMailer $registrationMailer,
        private SpotGivenNotifications $spotGiven,
        private CompetitionRoundRepository $roundRepository,
        private RoundRegistrations $roundRegistrations,
        private ClockInterface $clock,
        private WholeTeamRounds $wholeTeamRounds,
    ) {
    }

    /**
     * @throws InvalidRegistrationSettings
     * @throws WholeTeamsRegistered
     */
    public function __invoke(ChangeCompetitionRegistrationSettings $message): void
    {
        $this->validate($message);

        $competition = $this->competitionRepository->get($message->competitionId);
        $switchedOff = $competition->registrationManaged && $message->registrationManaged === false;
        $wasByRound = $competition->takesRegistrationsByRound();
        $rounds = $this->roundsToChange($message);

        foreach ($message->roundChoice->places ?? [] as $places) {
            if ($places->wholeTeams !== null) {
                $this->wholeTeamRounds->assertMayChange($rounds[strtolower($places->roundId)], $places->wholeTeams);
            }
        }

        if ($wasByRound && ($message->registrationManaged === false || $message->roundChoice?->byRound === false)) {
            $this->wholeTeamRounds->assertNobodyIsRegisteredAt($competition);
        }

        $competition->changeRegistrationSettings(
            registrationManaged: $message->registrationManaged,
            capacity: $message->capacity,
            registrationOpensAt: $message->registrationOpensAt,
            registrationClosesAt: $message->registrationClosesAt,
            timezone: $message->timezone,
            entryFeeText: $message->entryFeeText,
            paymentInstructions: $message->paymentInstructions,
        );

        if ($message->roundChoice !== null) {
            $competition->changeRegistrationByRound($message->roundChoice->byRound, $message->roundChoice->divisionQuestion);

            foreach ($message->roundChoice->places as $places) {
                $round = $rounds[strtolower($places->roundId)];
                $round->changeRegistrationPlaces($places->capacity, $places->leftOut);

                if ($places->wholeTeams !== null) {
                    $round->changeWholeTeams($places->wholeTeams);
                }
            }
        }

        if ($message->withoutAccount !== null) {
            // Off: nobody new - whoever confirmed their registration keeps it, and its link
            $competition->changeRegistrationWithoutAccount($message->withoutAccount);
        }

        if ($message->questions !== null) {
            $competition->changeRegistrationQuestions($message->questions);
        }

        if ($wasByRound === false && $competition->takesRegistrationsByRound()) {
            $this->roundRegistrations->takeOverFromEvent($competition, $this->clock->now());
        }

        if ($wasByRound && $competition->takesRegistrationsByRound() === false) {
            $this->roundRegistrations->handBackToEvent($competition, $this->clock->now());
        }

        if ($switchedOff) {
            foreach ($this->participantRepository->waitlistOf($message->competitionId, includeDeleted: true) as $participant) {
                $participant->promoteFromWaitlist();

                // Sent through the transactional queue inside this transaction - a rollback sends nothing
                // People who chose rounds waited for those, and get none by this: no "a spot opened up" for them
                if ($participant->isDeleted() === false && $wasByRound === false) {
                    $this->registrationMailer->send($participant, RegistrationEmail::Promoted);
                    $this->spotGiven->tell($participant);
                }
            }
        }
    }

    /**
     * @return array<string, CompetitionRound> round id => round, of this event only
     *
     * @throws InvalidRegistrationSettings
     */
    private function roundsToChange(ChangeCompetitionRegistrationSettings $message): array
    {
        $rounds = [];

        foreach ($message->roundChoice->places ?? [] as $places) {
            $round = $this->roundRepository->get($places->roundId);

            if ($round->competition->id->toString() !== strtolower($message->competitionId)) {
                throw new InvalidRegistrationSettings('A round of another event');
            }

            if ($places->capacity !== null && ($places->capacity < 1 || $places->capacity > ChangeCompetitionRegistrationSettings::CAPACITY_MAX)) {
                throw new InvalidRegistrationSettings('Places of a round out of range');
            }

            $rounds[$round->id->toString()] = $round;
        }

        return $rounds;
    }

    private function validate(ChangeCompetitionRegistrationSettings $message): void
    {
        if ($message->capacity !== null && ($message->capacity < 1 || $message->capacity > ChangeCompetitionRegistrationSettings::CAPACITY_MAX)) {
            throw new InvalidRegistrationSettings('Capacity out of range');
        }

        if (
            $message->registrationOpensAt !== null
            && $message->registrationClosesAt !== null
            && $message->registrationClosesAt <= $message->registrationOpensAt
        ) {
            throw new InvalidRegistrationSettings('Registration closes before it opens');
        }

        if (TimezoneIdentifier::known($message->timezone) === null) {
            throw new InvalidRegistrationSettings('Unknown time zone');
        }

        if ($message->entryFeeText !== null && mb_strlen($message->entryFeeText) > ChangeCompetitionRegistrationSettings::ENTRY_FEE_MAX_LENGTH) {
            throw new InvalidRegistrationSettings('Entry fee too long');
        }

        if ($message->paymentInstructions !== null && mb_strlen($message->paymentInstructions) > ChangeCompetitionRegistrationSettings::PAYMENT_INSTRUCTIONS_MAX_LENGTH) {
            throw new InvalidRegistrationSettings('Payment instructions too long');
        }

        if (mb_strlen($message->questions->privacyText ?? '') > RegistrationQuestions::PRIVACY_TEXT_MAX_LENGTH) {
            throw new InvalidRegistrationSettings('Privacy text too long');
        }

        if ($message->questions?->privacyTick === true && $message->questions->privacyText === null) {
            throw new InvalidRegistrationSettings('A tick without a text to read');
        }
    }
}
