<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What an event's registration asks and says beyond the name (docs/features/competitions-management/registration.md
 * "Who gets my data?") - the organiser's settings, the same for a registration with and without an account.
 */
readonly final class RegistrationQuestions
{
    public const int PRIVACY_TEXT_MAX_LENGTH = 5000;

    public function __construct(
        // The organiser's own words about the data, or the address of a page with them
        public null|string $privacyText = null,
        // Whoever registers ticks that they have read it
        public bool $privacyTick = false,
    ) {
    }

    /** Without a text there is nothing to tick */
    public function asksForPrivacyTick(): bool
    {
        return $this->privacyTick && $this->privacyText !== null;
    }

    /** The registration with an account speaks about data only where the organiser asks or says something */
    public function saysSomething(): bool
    {
        return $this->privacyText !== null;
    }

    /** The address, when the text is nothing but one */
    public function privacyUrl(): null|string
    {
        $text = $this->privacyText ?? '';

        if (preg_match('~^(?:https?://|www\.)[^\s<>"\']+$~iu', $text) !== 1) {
            return null;
        }

        $url = stripos($text, 'www.') === 0 ? 'https://' . $text : $text;

        return (parse_url($url, PHP_URL_HOST) ?: '') !== '' ? $url : null;
    }

    /** The address as a person reads it */
    public function privacyUrlWords(): null|string
    {
        $url = $this->privacyUrl();

        return $url === null ? null : rtrim((string) preg_replace('~^https?://~i', '', $url), '/');
    }

    /** Only what was asked is ever kept, whatever was sent */
    public function asked(RegistrationAnswers $answers): RegistrationAnswers
    {
        return new RegistrationAnswers(privacyTicked: $answers->privacyTicked && $this->asksForPrivacyTick());
    }

    /**
     * Everything the answers still lack, at once
     *
     * @return list<RegistrationAnswerRefusal>
     */
    public function missingIn(RegistrationAnswers $answers): array
    {
        return $this->asksForPrivacyTick() && $answers->privacyTicked === false ? [RegistrationAnswerRefusal::PrivacyNotTicked] : [];
    }
}
