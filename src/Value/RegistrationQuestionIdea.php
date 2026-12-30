<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A question many events ask: one tap fills in the words in the organiser's language, everything can be changed before it is
 * saved. Only a start - nothing of it is kept besides the question itself. Never one about health, allergies, ID numbers or
 * birth dates.
 */
enum RegistrationQuestionIdea: string
{
    case TeamOrPartner = 'team_or_partner';
    case Comment = 'comment';
    case UsualTime = 'usual_time';
    case NameOnCertificate = 'name_on_certificate';
    case SitNear = 'sit_near';
    case HeardAbout = 'heard_about';

    /** The others are behind "More ideas" */
    public function isUsual(): bool
    {
        return in_array($this, [self::TeamOrPartner, self::Comment, self::UsualTime], true);
    }

    public function kind(): RegistrationQuestionKind
    {
        return RegistrationQuestionKind::ShortText;
    }

    /** The words of the question */
    public function labelKey(): string
    {
        return 'registration_question.idea.' . $this->value . '.label';
    }

    /** The explanation below it, for those that need one */
    public function helpKey(): null|string
    {
        return match ($this) {
            self::TeamOrPartner, self::UsualTime => 'registration_question.idea.' . $this->value . '.help',
            default => null,
        };
    }

    /** What the organiser gets from it, in the list of ideas */
    public function useKey(): string
    {
        return 'registration_question.idea.' . $this->value . '.use';
    }

    public function icon(): string
    {
        return match ($this) {
            self::TeamOrPartner => 'bi-people',
            self::Comment => 'bi-chat-left-text',
            self::UsualTime => 'bi-stopwatch',
            self::NameOnCertificate => 'bi-award',
            self::SitNear => 'bi-geo-alt',
            self::HeardAbout => 'bi-megaphone',
        };
    }
}
