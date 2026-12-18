<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Controller\Compete\PairPageController;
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
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a code is shown on a device');
        $browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/pairing-code', content: '{"deviceId": "first-device"}');
        self::assertResponseIsSuccessful();
        /** @var array{code: string, expiresAtMs: int, pairUrl: string, qrSvg: string} $issued */
        $issued = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('http://localhost/pair', $issued['pairUrl']);
        self::assertStringStartsWith('<svg', ltrim($issued['qrSvg']));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        $browser->request('POST', '/en/pair', ['_token' => 'csrf-token', 'code' => 'WRONG2']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $refusal = (string) $browser->getResponse()->getContent();

        $browser->request('POST', '/en/pair', ['_token' => 'csrf-token', 'code' => strtolower($issued['code']), 'device' => 'second-device']);
        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '#paired', $browser->getResponse()->headers->get('Location'));

        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(
            ['device_id' => 'first-device', 'used_by_device_id' => 'second-device'],
            $connection->fetchAssociative('SELECT device_id, used_by_device_id FROM online_pairing_code'),
            'the server keeps which two devices the code paired',
        );

        // Once
        $browser->request('POST', '/en/pair', ['_token' => 'csrf-token', 'code' => $issued['code']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(self::errorOf($refusal), self::errorOf((string) $browser->getResponse()->getContent()), 'a used code reads like a wrong one');
    }

    public function testOnlyACodeThatOpensNothingCountsAgainstTheLimits(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $left = static function (): array {
            $perIp = self::getContainer()->get('limiter.online_pair_ip');
            $site = self::getContainer()->get('limiter.online_pair_site');

            return [$perIp->create('127.0.0.1')->consume(0)->getRemainingTokens(), $site->create('site')->consume(0)->getRemainingTokens()];
        };
        $browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/pairing-code', content: '{"deviceId": "first-device"}');
        /** @var array{code: string} $issued */
        $issued = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $before = $left();

        $browser->request('POST', '/en/pair', ['_token' => 'csrf-token', 'code' => $issued['code'], 'device' => 'second-device']);
        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertSame($before, $left(), 'a whole hall may pair over one Wi-Fi');

        $browser->request('POST', '/en/pair', ['_token' => 'csrf-token', 'code' => $issued['code'], 'device' => 'second-device']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([$before[0] - 1, $before[1] - 1], $left());
    }

    public function testAnIpv6AddressIsLimitedByItsNetwork(): void
    {
        self::assertSame('203.0.113.7', PairPageController::network('203.0.113.7'));
        self::assertSame('2001:db8:1:2::', PairPageController::network('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
        self::assertSame(PairPageController::network('2001:db8:1:2::1'), PairPageController::network('2001:db8:1:2:ffff::9'));
        self::assertNotSame(PairPageController::network('2001:db8:1:2::1'), PairPageController::network('2001:db8:1:3::1'));
        self::assertSame('unknown', PairPageController::network(null));
    }

    private static function errorOf(string $html): string
    {
        return preg_match('~data-pair-error[^>]*>(.*?)</~s', $html, $match) === 1 ? trim($match[1]) : '';
    }
}
