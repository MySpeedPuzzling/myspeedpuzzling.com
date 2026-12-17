<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pairing a second device (docs/features/online-competitions/venue.md §4): `/pair` in the visitor's language, the code
 * typed there opens the personal link once as the Done-button device (`#paired`), anything else gets one answer - and
 * the first device's code comes from the participant API.
 */
final class PairPageControllerTest extends WebTestCase
{
    public function testACodeOpensThePersonalLinkOnceAndAnythingElseGetsOneAnswer(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/pair', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);
        self::assertSame('/de/pair', $browser->getResponse()->headers->get('Location'));

        $browser->request('GET', '/en/pair');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form [name="code"]');
        self::assertSame('same-origin', $browser->getResponse()->headers->get('Referrer-Policy'));
        self::assertSame([], $browser->getResponse()->headers->getCookies(), 'a guest gets no cookie');

        // The first device asks for a code
        $browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/pairing-code', content: '{}');
        self::assertResponseIsSuccessful();
        /** @var array{code: string, expiresAtMs: int, pairUrl: string, qrSvg: string} $issued */
        $issued = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('http://localhost/pair', $issued['pairUrl']);
        self::assertStringStartsWith('<svg', ltrim($issued['qrSvg']));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        $browser->request('POST', '/en/pair', ['_token' => 'csrf-token', 'code' => 'WRONG2']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $refusal = (string) $browser->getResponse()->getContent();

        $browser->request('POST', '/en/pair', ['_token' => 'csrf-token', 'code' => strtolower($issued['code'])]);
        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '#paired', $browser->getResponse()->headers->get('Location'));

        // Once
        $browser->request('POST', '/en/pair', ['_token' => 'csrf-token', 'code' => $issued['code']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(self::errorOf($refusal), self::errorOf((string) $browser->getResponse()->getContent()), 'a used code reads like a wrong one');
    }

    private static function errorOf(string $html): string
    {
        return preg_match('~data-pair-error[^>]*>(.*?)</~s', $html, $match) === 1 ? trim($match[1]) : '';
    }
}
