<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Templates;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * base.html.twig's `twitter_card` and `og_image_size` blocks (docs/features/galleries.md §5.3): a page that does not
 * fill them renders exactly what it always did
 */
final class BaseLayoutShareMetaTest extends WebTestCase
{
    public function testAPageWithoutACardKeepsTheSmallSummary(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/');
        self::assertResponseIsSuccessful();

        $html = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<meta name="twitter:card" content="summary">', $html);
        self::assertStringNotContainsString('og:image:width', $html);
        // The empty block opens the og:url line: Twig drops the newline right after a block tag, so it cannot close a line
        self::assertMatchesRegularExpression('~<meta property="og:image" content="[^"]*">\n {8}<meta property="og:url"~', $html, 'The og:image line ends as it always did');
    }
}
