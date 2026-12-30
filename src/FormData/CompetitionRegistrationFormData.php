<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use DateTimeImmutable;
use SpeedPuzzling\Web\Exceptions\InvalidLocalTime;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Value\RegistrationDivisionQuestion;
use SpeedPuzzling\Web\Value\RegistrationPhoneQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestions;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The registration settings page (docs/features/competitions-management/registration.md). The window is typed as a
 * local wall clock in $timezone - like a round's start - and saved as the instant it means.
 */
final class CompetitionRegistrationFormData
{
    public bool $registrationManaged = false;

    public bool $registrationByRound = false;

    public RegistrationDivisionQuestion $divisionQuestion = RegistrationDivisionQuestion::Off;

    public bool $withoutAccount = false;

    #[Assert\Range(notInRangeMessage: 'organizer_form.number_range', min: 1, max: ChangeCompetitionRegistrationSettings::CAPACITY_MAX)]
    public null|int $capacity = null;

    // Local wall clocks in $timezone (DateTimeType shows a value in the server's zone - it is handed the wall clock)
    public null|DateTimeImmutable $opensAt = null;

    public null|DateTimeImmutable $closesAt = null;

    #[Assert\NotBlank(message: 'organizer_form.timezone_required')]
    #[Assert\Timezone(message: 'organizer_form.timezone_required')]
    public null|string $timezone = null;

    #[Assert\Length(max: ChangeCompetitionRegistrationSettings::ENTRY_FEE_MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $entryFeeText = null;

    #[Assert\Length(max: ChangeCompetitionRegistrationSettings::PAYMENT_INSTRUCTIONS_MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $paymentInstructions = null;

    #[Assert\Length(max: RegistrationQuestions::PRIVACY_TEXT_MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $privacyText = null;

    public bool $privacyTick = false;

    public RegistrationPhoneQuestion $phoneQuestion = RegistrationPhoneQuestion::Off;

    /** The last day to change an answer to the organiser's own questions: asked for only where there are any, else kept as it is */
    public null|DateTimeImmutable $answersUntil = null;

    /**
     * @param string $defaultTimezone the zone of the event's rounds, else its country's - used until settings are saved
     */
    public static function fromCompetition(CompetitionEvent $competition, string $defaultTimezone, bool $byRound = false, bool $withoutAccount = false): self
    {
        $timezone = TimezoneIdentifier::known($competition->registrationTimezone) ?? $defaultTimezone;

        $data = new self();
        $data->registrationManaged = $competition->registrationManaged;
        // As saved, also while management is off - switching it back on brings the choice back
        $data->registrationByRound = $byRound;
        $data->withoutAccount = $withoutAccount;
        $data->divisionQuestion = $competition->registrationDivisionQuestion;
        $data->capacity = $competition->capacity;
        $data->timezone = $timezone;
        $data->opensAt = self::wallClock($competition->registrationOpensAt, $timezone);
        $data->closesAt = self::wallClock($competition->registrationClosesAt, $timezone);
        $data->entryFeeText = $competition->entryFeeText;
        $data->paymentInstructions = $competition->paymentInstructions;
        $data->privacyText = $competition->registrationQuestions->privacyText;
        $data->privacyTick = $competition->registrationQuestions->privacyTick;
        $data->phoneQuestion = $competition->registrationQuestions->phoneQuestion;
        $data->answersUntil = $competition->registrationQuestions->answersUntil;

        return $data;
    }

    #[Assert\Callback]
    public function validateWindow(ExecutionContextInterface $context): void
    {
        if ($this->opensAt !== null && $this->closesAt !== null && $this->closesAt <= $this->opensAt) {
            $context->buildViolation('competition_registration_closes_before_opens')
                ->atPath('closesAt')
                ->addViolation();
        }
    }

    #[Assert\Callback]
    public function validatePrivacyTick(ExecutionContextInterface $context): void
    {
        if ($this->privacyTick && self::trimmed($this->privacyText) === null) {
            $context->buildViolation('registration_privacy_tick_without_text')
                ->atPath('privacyText')
                ->addViolation();
        }
    }

    public function questions(): RegistrationQuestions
    {
        return new RegistrationQuestions(self::trimmed($this->privacyText), $this->privacyTick, $this->phoneQuestion, answersUntil: $this->answersUntil);
    }

    /**
     * @throws InvalidLocalTime
     */
    public function opensAtInstant(): null|DateTimeImmutable
    {
        return $this->instant($this->opensAt);
    }

    /**
     * @throws InvalidLocalTime
     */
    public function closesAtInstant(): null|DateTimeImmutable
    {
        return $this->instant($this->closesAt);
    }

    public function trimmedEntryFee(): null|string
    {
        return self::trimmed($this->entryFeeText);
    }

    public function trimmedPaymentInstructions(): null|string
    {
        return self::trimmed($this->paymentInstructions);
    }

    /**
     * @throws InvalidLocalTime
     */
    private function instant(null|DateTimeImmutable $wallClock): null|DateTimeImmutable
    {
        if ($wallClock === null) {
            return null;
        }

        assert($this->timezone !== null);

        return RoundTimezone::toInstant($wallClock->format('Y-m-d H:i'), $this->timezone);
    }

    private static function wallClock(null|DateTimeImmutable $instant, string $timezone): null|DateTimeImmutable
    {
        if ($instant === null) {
            return null;
        }

        return new DateTimeImmutable(RoundTimezone::toLocal($instant, $timezone)->format('Y-m-d H:i:s'));
    }

    private static function trimmed(null|string $value): null|string
    {
        $value = $value !== null ? trim($value) : null;

        return $value === '' ? null : $value;
    }
}
