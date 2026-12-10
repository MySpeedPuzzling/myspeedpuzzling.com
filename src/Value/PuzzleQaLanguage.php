<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The language a question or a tip is written in (docs/features/home-feed/phase-5-puzzle-qa.md D-language): picked in the
 * form from the six UI languages plus the writer's country language, preselected from the page's locale. An answer takes
 * its question's. Stored as ISO 639-1; ranks entries by the viewer's language, routes questions, sets `lang`.
 */
final class PuzzleQaLanguage
{
    public const array UI_LANGUAGES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    /**
     * The languages the form offers: the six UI languages, then the writer's country language when it is another
     *
     * @return list<string>
     */
    public static function choicesFor(null|string $countryCode): array
    {
        $choices = self::UI_LANGUAGES;
        $countryLanguage = CountryLanguage::of($countryCode);

        if ($countryLanguage !== null && in_array($countryLanguage, $choices, true) === false) {
            $choices[] = $countryLanguage;
        }

        return $choices;
    }

    /**
     * A typed value the form offers, else null
     */
    public static function tryFrom(string $typed, null|string $countryCode): null|string
    {
        $language = strtolower(trim($typed));

        return in_array($language, self::choicesFor($countryCode), true) ? $language : null;
    }

    /**
     * The page locale as a language ('en' for anything unknown)
     */
    public static function ofLocale(string $locale): string
    {
        $language = strtolower(substr($locale, 0, 2));

        return in_array($language, self::UI_LANGUAGES, true) ? $language : 'en';
    }
}
