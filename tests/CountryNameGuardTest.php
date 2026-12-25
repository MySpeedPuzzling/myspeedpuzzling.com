<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A country is named in the page's language: CountryCode::localizedName(), never the case's own value, which is always
 * English. The value stays where people only search by it.
 */
final class CountryNameGuardTest extends TestCase
{
    private const array ONLY_FOR_THE_SEARCH = [
        'organizations.html.twig' => 2,
        'players/_country_select.html.twig' => 1,
    ];

    public function testNoPageNamesACountryInEnglishOnly(): void
    {
        $more = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.html.twig')->sortByName() as $file) {
            $template = $file->getRelativePathname();
            $count = self::englishNames($file->getContents());

            if ($count > (self::ONLY_FOR_THE_SEARCH[$template] ?? 0)) {
                $more[$template] = $count;
            }
        }

        self::assertSame([], $more, 'Print country.localizedName(app.request.locale), not country.value: that one is English in every language.');
    }

    public function testItSeesAnEnglishName(): void
    {
        self::assertSame(2, self::englishNames('{{ country.value }} {{ player.countryCode.value }}'));
        self::assertSame(0, self::englishNames('{{ player.playerCountry.value is defined ? player.playerCountry.localizedName(app.request.locale) }} {{ form.country.vars.value }}'));
    }

    private static function englishNames(string $template): int
    {
        return (int) preg_match_all('/country(?:Code)?\.value\b(?! is defined)/i', $template);
    }
}
