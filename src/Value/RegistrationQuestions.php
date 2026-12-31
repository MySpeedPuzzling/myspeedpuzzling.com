<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;

/**
 * What an event's registration asks and says beyond the name (docs/features/competitions-management/registration.md
 * "Who gets my data?", "Phone number") - the organiser's settings, the same for a registration with and without an account.
 */
readonly final class RegistrationQuestions
{
    public const int PRIVACY_TEXT_MAX_LENGTH = 5000;

    public function __construct(
        // The organiser's own words about the data, or the address of a page with them
        public null|string $privacyText = null,
        // Whoever registers ticks that they have read it
        public bool $privacyTick = false,
        public RegistrationPhoneQuestion $phoneQuestion = RegistrationPhoneQuestion::Off,
        // The number goes a set time after the event's last day: an event without one asks for none
        public bool $hasEventDate = true,
        // The last day people can change their answers to the organiser's own questions - null: until the event begins
        public null|DateTimeImmutable $answersUntil = null,
    ) {
    }

    /** Without a text there is nothing to tick */
    public function asksForPrivacyTick(): bool
    {
        return $this->privacyTick && $this->privacyText !== null;
    }

    public function asksForPhone(): bool
    {
        return $this->phoneQuestion !== RegistrationPhoneQuestion::Off && $this->hasEventDate;
    }

    public function needsPhone(): bool
    {
        return $this->phoneQuestion === RegistrationPhoneQuestion::Required && $this->hasEventDate;
    }

    /**
     * People can change their answers to the organiser's own questions to the end of the last day for it, else until the event's
     * first day - and never after the event. Null = an event without a date.
     */
    public function takesChangedAnswers(DateTimeImmutable $now, null|DateTimeImmutable $dateFrom, null|DateTimeImmutable $dateTo, string $timezone): bool
    {
        $closesAt = $this->answersCloseAt($dateFrom, $dateTo, $timezone);

        return $closesAt !== null && $now < $closesAt;
    }

    /** What people read as the last day - null: until the event begins */
    public function lastDayForChanges(null|DateTimeImmutable $dateFrom, null|DateTimeImmutable $dateTo): null|DateTimeImmutable
    {
        $endsAt = $dateTo ?? $dateFrom;

        return $this->answersUntil !== null && $endsAt !== null && $this->answersUntil->format('Y-m-d') > $endsAt->format('Y-m-d') ? $endsAt : $this->answersUntil;
    }

    private function answersCloseAt(null|DateTimeImmutable $dateFrom, null|DateTimeImmutable $dateTo, string $timezone): null|DateTimeImmutable
    {
        $endsAt = RegistrationAvailability::eventEndsAt($dateFrom, $dateTo, $timezone);
        $firstDay = $dateFrom ?? $dateTo;

        if ($endsAt === null || $firstDay === null) {
            return null;
        }

        $closesAt = $this->answersUntil !== null
            ? RegistrationAvailability::eventEndsAt($this->answersUntil, null, $timezone)
            : new DateTimeImmutable($firstDay->format('Y-m-d') . ' 00:00:00', new DateTimeZone($timezone));

        return min($closesAt, $endsAt);
    }

    /** Something somebody may forget or mistype: the page says it at its place, not the browser */
    public function asksSomething(): bool
    {
        return $this->asksForPrivacyTick() || $this->asksForPhone();
    }

    /** The registration with an account speaks about data only where the organiser asks or says something */
    public function saysSomething(): bool
    {
        return $this->privacyText !== null || $this->asksForPhone();
    }

    /** The address, when the text is nothing but one - with a full stop or bracket behind it `chat_links` reads it as a sentence */
    public function privacyUrl(): null|string
    {
        $text = $this->privacyText ?? '';

        if (preg_match('~^(?:https?://|www\.)[^\s<>"\'“”„«»。、，（）「」『』【】]+(?<![.,;:!?…)\]])$~iu', $text) !== 1) {
            return null;
        }

        $url = stripos($text, 'www.') === 0 ? 'https://' . $text : $text;

        return (parse_url($url, PHP_URL_HOST) ?: '') !== '' ? $url : null;
    }

    /** The address as a person reads it - this one, or the one the text is */
    public function privacyUrlWords(null|string $url = null): null|string
    {
        $url ??= $this->privacyUrl();

        return $url === null ? null : rtrim((string) preg_replace('~^https?://~i', '', $url), '/');
    }

    /** Only what was asked is ever kept, whatever was sent - the organiser's own questions: RegistrationOwnQuestions */
    public function asked(RegistrationAnswers $answers): RegistrationAnswers
    {
        return new RegistrationAnswers(
            privacyTicked: $answers->privacyTicked && $this->asksForPrivacyTick(),
            phone: $this->asksForPhone() ? $answers->phone : '',
        );
    }

    /**
     * Everything the answers still lack, at once
     *
     * @return list<RegistrationAnswerRefusal>
     */
    public function missingIn(RegistrationAnswers $answers): array
    {
        $phone = RegistrationPhone::read($answers->phone);

        return array_values(array_filter([
            match (true) {
                $this->asksForPhone() && $phone === false => RegistrationAnswerRefusal::PhoneInvalid,
                $this->needsPhone() && $phone === null => RegistrationAnswerRefusal::PhoneMissing,
                default => null,
            },
            $this->asksForPrivacyTick() && $answers->privacyTicked === false ? RegistrationAnswerRefusal::PrivacyNotTicked : null,
        ]));
    }

    /**
     * The number of somebody registered after they changed it on their page. Left as the page showed it, it stays what it is
     * now; once the organiser asks for none it can only be corrected or removed.
     *
     * @throws RegistrationAnswersMissing
     */
    public function changedPhone(string $typed, string $shown, null|string $current): null|string
    {
        if (RegistrationPhone::canonicalize($typed) === RegistrationPhone::canonicalize($shown)) {
            return $current;
        }

        $phone = RegistrationPhone::read($typed);

        if ($phone === false) {
            throw new RegistrationAnswersMissing([RegistrationAnswerRefusal::PhoneInvalid]);
        }

        if ($phone === null && $this->needsPhone()) {
            throw new RegistrationAnswersMissing([RegistrationAnswerRefusal::PhoneMissing]);
        }

        return $this->asksForPhone() || $current !== null ? $phone : null;
    }
}
