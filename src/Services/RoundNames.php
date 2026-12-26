<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Services\EventWizard\EventWizardDefaults;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\GeneratedRoundNameKind;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A round's name in the language of whoever reads it (docs/design-system/decisions/icons-colours-words.md, `rnme`): only
 * a name we made ourselves (GeneratedRoundName) is translated, a name somebody typed stays exactly as they typed it.
 *
 * Players' pages use it (Twig `round_name()`); organisers' own pages, online events, displays, standings, embeds, e-mails,
 * the calendar file, exports and the APIs show the stored name.
 */
readonly final class RoundNames
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param null|string $locale null = the language of the page
     */
    public function shown(string $name, null|GeneratedRoundName $generated, null|string $locale = null): string
    {
        $generated = $this->counted($name, $generated);

        return $generated !== null ? $this->text($generated, $locale) : $name;
    }

    /**
     * The mark while the name is still exactly the text we write for it, in any of the site's languages - null once
     * somebody renamed the round, also through a writer that left the mark behind
     */
    public function counted(string $name, null|GeneratedRoundName $generated): null|GeneratedRoundName
    {
        if ($generated === null) {
            return null;
        }

        foreach (EventWizardDefaults::LOCALES as $written) {
            if ($this->text($generated, $written) === $name) {
                return $generated;
            }
        }

        return null;
    }

    /**
     * @param null|string $locale null = the language of the page
     */
    public function text(GeneratedRoundName $generated, null|string $locale = null): string
    {
        $category = $generated->category !== null
            ? $this->translator->trans('event_wizard.round_name.' . $generated->category->value, locale: $locale)
            : '';
        $number = $generated->numbers[0] ?? null;

        return match ($generated->kind) {
            GeneratedRoundNameKind::Category => self::numbered($category, $number),
            GeneratedRoundNameKind::Challenges => $this->translator->trans(
                count($generated->numbers) === 1 ? 'event_wizard.structure.challenges.round_name_one' : 'event_wizard.structure.challenges.round_name_block',
                ['%category%' => $category, '%numbers%' => implode(' + ', $generated->numbers)],
                locale: $locale,
            ),
            GeneratedRoundNameKind::Group => self::numbered(
                $this->translator->trans('event_wizard.structure.default_group', locale: $locale),
                $number !== null ? self::letter($number) : null,
            ),
            GeneratedRoundNameKind::Semifinal => self::numbered($this->translator->trans('event_wizard.structure.default_semifinal', locale: $locale), $number),
            GeneratedRoundNameKind::Final => self::numbered($this->translator->trans('event_wizard.structure.default_final', locale: $locale), $number),
        };
    }

    /**
     * The first stage's rounds have letters ("Group A"), the 27th and later their number
     */
    public static function letter(int $number): string
    {
        return $number >= 1 && $number <= 26 ? chr(64 + $number) : (string) $number;
    }

    private static function numbered(string $name, null|int|string $number): string
    {
        return $number !== null ? $name . ' ' . $number : $name;
    }
}
