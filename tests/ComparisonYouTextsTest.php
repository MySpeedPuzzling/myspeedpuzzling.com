<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Compare says "You" where another line-up has a name (ComparisonChartsFactory::names(), Comparison::label()). A
 * sentence built around a name does not take that word in every language ("Du hat ... gutgemacht", "la hora de tú"), so
 * such a text puts the name before a colon, in brackets or beside "vs." - or has a `.you` text of its own.
 */
final class ComparisonYouTextsTest extends KernelTestCase
{
    // The names in them are always somebody else's: the viewer has a text of its own beside them, or comes first
    private const string NEVER_YOU = '/^comparison_charts\.(scatter\.title|difficulty\.takeaway)\.|\.you$|^comparison\.h2h\.faster$/';

    /**
     * @param non-empty-string $broken
     */
    #[DataProvider('provideLanguages')]
    public function testTheTextsTakeYouAsAName(string $locale, string $broken, string $example): void
    {
        self::assertMatchesRegularExpression($broken, $example, 'The pattern finds what it is for.');

        self::bootKernel();
        $translator = self::getContainer()->get('translator');
        $catalogue = $translator->getCatalogue($locale);
        $you = $catalogue->get('comparison_charts.you');
        self::assertSame($you, $catalogue->get('comparison.you'));
        $checked = 0;

        foreach (array_keys($catalogue->all('messages')) as $key) {
            $key = (string) $key;

            if (preg_match('/^comparison(_charts|\.h2h|\.highlight|\.sort|\.cell)\./', $key) !== 1 || preg_match(self::NEVER_YOU, $key) === 1) {
                continue;
            }

            $text = $catalogue->get($key);
            preg_match_all('/%(name|names|other|a|b|row|column)%/', $text, $names);

            foreach (array_unique($names[0]) as $placeholder) {
                // The subject of an `.other` text is not the viewer, the second person in it can be
                if (str_ends_with($key, '.other') && $placeholder !== '%other%') {
                    continue;
                }

                $said = preg_replace('/%(name|names|other|a|b|row|column)%/', 'Anna', str_replace($placeholder, $you, $text));
                self::assertDoesNotMatchRegularExpression($broken, (string) $said, $key);
                $checked++;
            }
        }

        self::assertGreaterThan(25, $checked);
    }

    /**
     * @return iterable<string, array{string, non-empty-string, string}>
     */
    public static function provideLanguages(): iterable
    {
        yield 'English' => ['en', '/\byou (was|is|has|wins|leads)\b|\b(of|between) you\b/iu', 'the biggest lead of You'];
        yield 'German' => ['de', '/\bdu (ist|hat|war|liegt|gewinnt|gewann|und Anna (haben|sind))\b|\b(von|zwischen|gegen|mit|hat|ist|war|haben) du\b/iu', 'Du hat seit Mai 3 Punkte gutgemacht'];
        yield 'Spanish' => ['es', '/\btú (ha|es|está|fue|ganó|gana|va)\b|\b(de|entre|con|a|por) tú\b/iu', 'el tiempo de Tú'];
        yield 'French' => ['fr', '/\bvous (est|a|mène|était|gagne)\b|\b(de|entre|avec|à) vous\b/iu', 'le temps de Vous'];
        yield 'Czech' => ['cs', '/\bty (je|má|vede|vyhrává)\b|\b(je rychlejší|od|mezi|s) ty\b/iu', 'je rychlejší Ty'];
    }
}
