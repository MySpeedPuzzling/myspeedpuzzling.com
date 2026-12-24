<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\FoldAssertions;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class MethodologyControllerTest extends WebTestCase
{
    use FoldAssertions;

    public function testPageIsAccessible(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/methodology');

        $this->assertResponseIsSuccessful();
        $formulas = $crawler->filter('details.fold-more');
        self::assertFolds(['difficultyFormula', 'skillFormula', 'eloFormula'], $formulas);
        self::assertSame('Show exact formula', $formulas->first()->filter('.fold-when-closed')->text());
        self::assertSame('Hide exact formula', $formulas->first()->filter('.fold-when-open')->text());
    }

    /**
     * How pair and team estimates work (docs/features/pair-team-predictions/README.md "As built (step 6)"): the four
     * parts in plain words, rough estimates, the freeze - and no hit rate or "half land inside" claim for them until
     * live rows confirm the windows (STATUS.md "Gate verdict"). In every locale.
     */
    public function testExplainsPairAndTeamEstimatesWithoutAHitRate(): void
    {
        $browser = self::createClient();

        foreach (['/en/methodology', '/metodologie', '/de/methodik', '/es/metodologia', '/fr/methodologie', '/ja/方法論'] as $url) {
            $crawler = $browser->request('GET', $url);
            $this->assertResponseIsSuccessful($url);

            // The names in the formulas (total_solvers) stay, the words around them are the reader's
            $words = $crawler->filter('body')->text();
            self::assertStringNotContainsString('%%', $words, $url);
            self::assertStringNotContainsString('suspicious', $words, $url);
            if ($url !== '/en/methodology') {
                self::assertDoesNotMatchRegularExpression('/\b(?:solvers?|easier|harder|days|attempts?|within|Minimum: 5 indices)\b/', $words, $url);
            }

            // A decimal comma where the language writes one; the formulas keep the notation of code
            $crawler->filter('pre, code')->each(static function (Crawler $formula): void {
                $node = $formula->getNode(0);
                self::assertNotNull($node);
                $node->parentNode?->removeChild($node);
            });
            $sentences = $crawler->filter('main')->text();
            $point = str_starts_with($url, '/en/') || str_starts_with($url, '/ja/');
            self::assertStringContainsString($point ? '= 1.15' : '= 1,15', $sentences, $url);
            self::assertDoesNotMatchRegularExpression($point ? '/\d,\d(?!\d\d)/' : '/\d\.\d/', $sentences, $url);

            self::assertCount(3, $crawler->filter('[data-testid="methodology-zones"] strong'), $url . ': the three named zones of the cards');

            $section = $crawler->filter('#pair-team-estimates[data-testid="methodology-pair-team"]');
            self::assertCount(1, $section, $url);
            self::assertCount(4, $section->filter('ol li'), $url . ': paces combined, coordination per size, history together, own earlier time');
            self::assertCount(1, $section->filter('a[href$="/insights"]'), $url . ': the Insights link');
            self::assertDoesNotMatchRegularExpression('/\d\s?[%％]/u', $section->text(), $url . ': no hit rate in any locale');
        }

        $text = $browser->request('GET', '/en/methodology')->filter('#pair-team-estimates')->text();
        self::assertStringContainsString('6 months ago counts half as much', $text);
        self::assertStringContainsString('marked as rough and shows only the wider range', $text);
        self::assertStringContainsString('never changes later', $text);
        self::assertStringNotContainsString('half of', $text, 'no "1 in 2" claim for pairs and teams');
        self::assertStringNotContainsString('8 in 10', $text);
        self::assertDoesNotMatchRegularExpression('/\d+ ?%/', $text, 'no hit rate');
    }
}
