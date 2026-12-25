<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Value\CountryCode;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The country choices of the event forms: the most common countries first, then every country by its name in the page's
 * language - label => lower-case code, each option with its flag (`choiceAttr()`).
 */
readonly final class CountryChoices
{
    /**
     * The picker finds a country by its English name too (`data-alias` of choiceAttr()): "Germany" on a Czech page.
     * The code is a field of its own: Tom Select's scoring puts "ca" = Canada first only when it is the whole field
     */
    public const array TOM_SELECT_OPTIONS = ['searchField' => ['text', 'alias', 'code']];

    private const array MOST_COMMON = ['cz', 'sk', 'pl', 'de', 'at', 'no', 'fi', 'us', 'ca', 'fr', 'nz', 'es', 'nl', 'pt', 'gb'];

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function choices(): array
    {
        $names = CountryCode::choices($this->translator->getLocale());
        $common = [];

        foreach (self::MOST_COMMON as $code) {
            $common[$names[$code]] = $code;
        }

        return [
            $this->translator->trans('forms.country_most_common') => $common,
            $this->translator->trans('forms.country_all') => array_flip($names),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function choiceAttr(string $countryCode): array
    {
        return [
            'data-icon' => 'fi fi-' . $countryCode,
            'data-alias' => CountryCode::fromCode($countryCode)->value ?? '',
            'data-code' => $countryCode,
        ];
    }
}
