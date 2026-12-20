<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The error pages (templates/bundles/TwigBundle/Exception) each show their own illustration - 403 "this piece does
 * not fit", 404 "the missing piece", 500 and anything else "a cracked piece with plasters" - and the picture exists in
 * public/, so a renamed or deleted file does not leave a broken image on the one page that is already a bad moment.
 * One client, every status through the framework's error preview (it renders the production template).
 */
final class ErrorPagesTest extends WebTestCase
{
    public function testEveryErrorPageShowsItsIllustration(): void
    {
        $client = self::createClient();
        $publicDir = dirname(__DIR__, 2) . '/public';

        $expected = [
            403 => ['/img/errors/403-piece-does-not-fit.webp', 'This piece does not fit here'],
            404 => ['/img/errors/404-missing-piece.webp', 'we could not find the page'],
            500 => ['/img/errors/500-broken-piece.webp', 'we\'ve been notified'],
            429 => ['/img/errors/500-broken-piece.webp', 'Something went wrong'],
        ];

        foreach ($expected as $status => [$image, $text]) {
            $crawler = $client->request('GET', '/_error/' . $status);

            self::assertSame($status, $client->getResponse()->getStatusCode(), "status $status");
            self::assertStringContainsString($text, $crawler->filter('main, body')->first()->text(), "text of $status");

            $src = $crawler->filter('img[src*="/img/errors/"]')->attr('src');
            self::assertNotNull($src, "illustration of $status");
            self::assertSame($image, parse_url($src, PHP_URL_PATH), "illustration of $status");
            self::assertFileExists($publicDir . $image);
        }
    }
}
