<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use NumberFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A percent sign stands after its number the way the language writes it, like `format_percent_number`: "25%" in English
 * and Japanese, a no-break space before the sign in Czech, German, Spanish and French - a plain space would let the
 * sign fall on the next line alone.
 */
final class PercentSignGuardTest extends TestCase
{
    /**
     * A placeholder is read whole first: "%a% %b%" is two values, not a value and a percent sign.
     */
    private const string SIGN_AFTER_A_NUMBER = '/%[a-z_]\w*%(?:(?<filled>[ \x{A0}\x{202F}]*[%％])(?![a-z_]\w*%))?|\d(?<written>[ \x{A0}\x{202F}]*[%％])(?![a-z_]\w*%)/iu';

    /**
     * Read by the team only, English articles, and a league table's value, which the embedded table shares.
     */
    private const array TEMPLATES_WITH_THEIR_OWN_SIGN = ['admin/', 'guides/', 'league_manage/_value.html.twig'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testEveryTextWritesItTheWayOfItsLanguage(string $locale): void
    {
        $sign = substr((string) new NumberFormatter($locale, NumberFormatter::PERCENT)->format(0.05), 1);
        $signs = 0;
        $wrong = [];

        foreach (new Finder()->files()->name('*.' . $locale . '.yml')->in(dirname(__DIR__) . '/translations') as $file) {
            foreach (explode("\n", $file->getContents()) as $index => $line) {
                foreach (self::signsIn($line) as $found) {
                    $signs++;

                    if ($found !== $sign) {
                        $wrong[] = $file->getFilename() . ':' . ($index + 1) . ' ' . trim($line);
                    }
                }
            }
        }

        self::assertGreaterThan(100, $signs);
        self::assertSame([], array_values(array_unique($wrong)), sprintf('The percent sign after a number is written "%s" here', str_replace("\u{A0}", '<no-break space>', $sign)));
    }

    public function testNoPageWritesTheSignByHand(): void
    {
        $wrong = [];

        foreach (new Finder()->files()->name('*.twig')->in(dirname(__DIR__) . '/templates') as $template) {
            foreach (self::TEMPLATES_WITH_THEIR_OWN_SIGN as $left) {
                if (str_starts_with($template->getRelativePathname(), $left)) {
                    continue 2;
                }
            }

            foreach (explode("\n", $template->getContents()) as $index => $line) {
                // A width or a colour stop is CSS, and '%' ~ name ~ '%' is a placeholder's name
                $text = preg_replace(['/\b(?:style|width)="[^"]*"/', "/'%' ~ \\w+ ~ '%'/"], '', $line);

                if (preg_match('/\}\}(?:&nbsp;|\s)?%(?![}\w])|~\s*([\'"])(?:&nbsp;|\s)?%\1/u', (string) $text) === 1) {
                    $wrong[] = $template->getRelativePathname() . ':' . ($index + 1) . ' ' . trim($line);
                }
            }
        }

        self::assertSame([], $wrong, 'Print it with format_percent_number: (percent / 100)|format_percent_number');
    }

    public function testItTellsAPercentSignFromAPlaceholder(): void
    {
        self::assertSame(['%', ' %', '%'], self::signsIn('Top 10%, %percent% % and %share%% of %count%'));
        self::assertSame([], self::signsIn('%shown% %total% 5%name% %a%%b%'));
    }

    /**
     * @return list<string>
     */
    private static function signsIn(string $line): array
    {
        preg_match_all(self::SIGN_AFTER_A_NUMBER, $line, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        return array_values(array_filter(array_map(static fn (array $match): null|string => $match['filled'] ?? $match['written'], $found)));
    }
}
