<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * docs/features/home-feed/phase-1-community.md "Rename reach": the web's navigation, the footer and the page say
 * Community in every locale; the URLs stay; GlobalSearch's heading over a list of people (older app builds) keeps
 * "Players".
 */
final class CommunityRenameTest extends WebTestCase
{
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
    public function testTheNavigationTheFooterAndThePageSayCommunity(string $locale): void
    {
        $browser = self::createClient();
        $path = self::getContainer()->get(UrlGeneratorInterface::class)->generate('players', ['_locale' => $locale]);
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $community = $translator->trans('menu.community', locale: $locale);

        self::assertSame($translator->trans('native_app.titles.community', locale: $locale), $community, 'one word for the page in every place');
        self::assertNotSame($translator->trans('menu.players', locale: $locale), $community, 'GlobalSearch keeps its heading');

        $crawler = $browser->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSame($community, trim($crawler->filter('h1')->text()));
        self::assertSame($community, trim($crawler->filter('[data-testid="site-places"] a[href="' . $path . '"] span')->text()));
        self::assertSame($community, trim($crawler->filter('[data-testid="web-tab-bar"] a[href="' . $path . '"] .web-tab-label')->text()));
        self::assertSame($community, trim($crawler->filter('footer a[href="' . $path . '"]')->text()));
    }
}
