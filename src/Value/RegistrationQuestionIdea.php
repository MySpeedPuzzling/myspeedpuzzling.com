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
    case ShirtSize = 'shirt_size';
    case FirstCompetition = 'first_competition';
    case Lunch = 'lunch';
    case UsualTime = 'usual_time';
    case NameOnCertificate = 'name_on_certificate';
    case AgeGroup = 'age_group';
    case SitNear = 'sit_near';
    case Spectators = 'spectators';
    case SwapOrSell = 'swap_or_sell';
    case HelpOut = 'help_out';
    case Parking = 'parking';
    case Photos = 'photos';
    case HeardAbout = 'heard_about';

    /** The others are behind "More ideas" */
    public function isUsual(): bool
    {
        return in_array($this, [self::TeamOrPartner, self::Comment, self::ShirtSize, self::FirstCompetition, self::Lunch, self::UsualTime], true);
    }

    public function kind(): RegistrationQuestionKind
    {
        return match ($this) {
            self::ShirtSize, self::Lunch, self::AgeGroup => RegistrationQuestionKind::OneOfList,
            self::FirstCompetition, self::SwapOrSell, self::HelpOut, self::Parking, self::Photos => RegistrationQuestionKind::YesNo,
            self::Spectators => RegistrationQuestionKind::Number,
            self::TeamOrPartner, self::Comment, self::UsualTime, self::NameOnCertificate, self::SitNear, self::HeardAbout => RegistrationQuestionKind::ShortText,
        };
    }

    /** The one that asks everybody in their own language: there are no words to change */
    public function preset(): null|RegistrationQuestionPreset
    {
        return $this === self::ShirtSize ? RegistrationQuestionPreset::ShirtSize : null;
    }

    /**
     * What its list starts with. Food only as a menu: what somebody cannot eat is about their health
     *
     * @return list<string>
     */
    public function optionKeys(): array
    {
        return array_map(fn (string $option): string => 'registration_question.idea.' . $this->value . '.options.' . $option, match ($this) {
            self::Lunch => ['no_lunch', 'with_meat', 'vegetarian', 'vegan'],
            self::AgeGroup => ['junior', 'adult', 'senior'],
            default => [],
        });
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
            self::Comment => 'comment',
            self::ShirtSize => 'shirt',
            self::FirstCompetition => 'bi-stars',
            self::Lunch => 'bi-egg-fried',
            self::UsualTime => 'time',
            self::NameOnCertificate => 'nametag',
            self::AgeGroup => 'bi-people',
            self::SitNear => 'bi-geo-alt',
            self::Spectators => 'bi-eye',
            self::SwapOrSell => 'swap',
            self::HelpOut => 'bi-tools',
            self::Parking => 'bi-p-square',
            self::Photos => 'photo',
            self::HeardAbout => 'bi-megaphone',
        };
    }
}
