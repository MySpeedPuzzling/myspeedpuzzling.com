<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The address of a shared stopwatch's QR code before the feature exists (docs/features/stopwatch.md "The join address")
 */
final class JoinStopwatchControllerTest extends WebTestCase
{
    private const string TOKEN = '0123456789abcdef0123456789abcdef';

    public function testACodeIsToldToBeNoLongerValidInEveryLanguage(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();

        foreach (
            [
                'en' => 'This code is no longer valid',
                'cs' => 'Tento kód už neplatí',
                'de' => 'Dieser Code ist nicht mehr gültig',
                'es' => 'Este código ya no es válido',
                'fr' => 'Ce code n\'est plus valable',
                'ja' => 'このコードは無効になりました',
            ] as $locale => $title
        ) {
            $browser->request('GET', '/s/' . self::TOKEN, server: ['HTTP_ACCEPT_LANGUAGE' => $locale]);

            self::assertResponseStatusCodeSame(200, $locale);
            self::assertSelectorTextSame('[data-testid="stopwatch-code-dead"] h1', $title);
        }

        $response = $browser->getResponse();
        self::assertSame('same-origin', $response->headers->get('Referrer-Policy'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));

        // Cut short, or with something behind it: the same page
        foreach (['0123', self::TOKEN . 'xyz', strtoupper(self::TOKEN)] as $token) {
            $browser->request('GET', '/s/' . $token);
            self::assertResponseStatusCodeSame(200, $token);
        }

        $browser->request('POST', '/s/' . self::TOKEN);
        self::assertResponseStatusCodeSame(405);
    }

    public function testASignedInPlayerSeesTheSamePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/s/' . self::TOKEN);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stopwatch-code-dead"]');
    }
}
