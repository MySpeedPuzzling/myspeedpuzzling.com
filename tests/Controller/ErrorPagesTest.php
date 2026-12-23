<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The error pages (templates/bundles/TwigBundle/Exception) each show their own illustration - 403 "this piece does
 * not fit", 404 "the missing piece", 500 and anything else "a cracked piece with plasters" - and the picture exists in
 * public/, so a renamed or deleted file does not leave a broken image on the one page that is already a bad moment.
 * One client, every status through the framework's error preview (it renders the production template).
 */
final class ErrorPagesTest extends WebTestCase
{
    use OneThingPageAssertions;

    /** @var array<string, array{string, string, null|string}> user agent, address and data-action of the search */
    private const array CLIENTS = [
        'web' => ['Mozilla/5.0', '/en/search', 'click->site-search-overlay#open'],
        'app' => ['Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.3.1; Hotwire Native iOS; Turbo Native iOS; bridge-components: [search]', '/native/en/search', null],
        'older app' => ['Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: []', '#', 'click->global-search#toggleSearchBar'],
    ];

    public function testEveryErrorPageShowsItsIllustration(): void
    {
        $client = self::createClient();
        $publicDir = dirname(__DIR__, 2) . '/public';

        $expected = [
            403 => ['/img/errors/403-piece-does-not-fit.webp', 'This piece does not fit here', '/', null],
            404 => ['/img/errors/404-missing-piece.webp', 'Page not found', '/', '/en/search'],
            500 => ['/img/errors/500-broken-piece.webp', 'Something went wrong', null, null],
            429 => ['/img/errors/500-broken-piece.webp', 'Something went wrong', null, null],
        ];

        foreach ($expected as $status => [$image, $title, $buttonUrl, $quietUrl]) {
            $crawler = $client->request('GET', '/_error/' . $status);

            self::assertSame($status, $client->getResponse()->getStatusCode(), "status $status");
            self::assertSaysOneThing($crawler, 'error-page', $title, $buttonUrl, $quietUrl);

            $src = $crawler->filter('img[src*="/img/errors/"]')->attr('src');
            self::assertNotNull($src, "illustration of $status");
            self::assertSame($image, parse_url($src, PHP_URL_PATH), "illustration of $status");
            self::assertFileExists($publicDir . $image);
        }
    }

    /** The page that is not there offers the search each client has: the web's overlay, the apps' own screen, the old search bar */
    public function testThePageThatIsNotThereOffersTheSearchOfItsClient(): void
    {
        $client = self::createClient();

        foreach (self::CLIENTS as $name => [$userAgent, $url, $action]) {
            $search = $client->request('GET', '/_error/404', server: ['HTTP_USER_AGENT' => $userAgent])->filter('[data-testid="error-search"]');

            self::assertCount(1, $search, $name);
            self::assertSame($url, $search->attr('href'), $name);
            self::assertSame($action, $search->attr('data-action'), $name);
        }
    }
}
