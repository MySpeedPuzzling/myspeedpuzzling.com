<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Sentry;

use Sentry\Breadcrumb;
use Sentry\Event;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Services\Sentry\AuthorizationHeaderSentryScrubber;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * No bearer credential reaches Sentry: `send_default_pii` copies every request header into events and transactions, so
 * the widget's token (`mspw1.…`), a personal access token or an OAuth2 token would be sent in clear text
 * (docs/features/mobile-apps/widget.md)
 */
final class AuthorizationHeaderSentryScrubberTest extends KernelTestCase
{
    private const string WIDGET_TOKEN = 'mspw1.MDE4ZDAwMDAtMDAwMC0wMDAwLTAwMDAtMDAwMDAwMDAwMDA0.1767225600.SecretSignatureSecretSignature';

    private const string PAT = 'msp_pat_SecretPersonalAccessToken0123456789';

    public function testEveryCaseOfTheHeaderIsWithheldAndTheRestStays(): void
    {
        foreach (['Authorization', 'authorization', 'AUTHORIZATION', 'Proxy-Authorization'] as $name) {
            $event = Event::createEvent();
            $event->setRequest([
                'url' => 'https://myspeedpuzzling.com/native/widget/me_v1.json',
                'method' => 'GET',
                'headers' => [$name => ['Bearer ' . self::WIDGET_TOKEN], 'User-Agent' => ['MySpeedPuzzling Android/1.0.0']],
            ]);

            $request = (new AuthorizationHeaderSentryScrubber())->scrub($event)->getRequest();
            self::assertStringNotContainsString(self::WIDGET_TOKEN, (string) json_encode($request), $name);
            self::assertIsArray($request['headers']);
            self::assertSame([AuthorizationHeaderSentryScrubber::WITHHELD], $request['headers'][$name], $name);
            self::assertSame(['MySpeedPuzzling Android/1.0.0'], $request['headers']['User-Agent']);
        }

        // A plain string value too
        $event = Event::createEvent();
        $event->setRequest(['headers' => ['authorization' => 'Bearer ' . self::PAT]]);
        self::assertSame(['authorization' => AuthorizationHeaderSentryScrubber::WITHHELD], (new AuthorizationHeaderSentryScrubber())->scrub($event)->getRequest()['headers']);
    }

    /**
     * Back's request names the private filters of the player's own list (assets/kept_rows.js)
     */
    public function testTheFiltersBackAsksForAgainAreWithheld(): void
    {
        $event = Event::createTransaction();
        $event->setRequest(['headers' => [RequestedKeptRows::HEADER => ['018d0000-collection']]]);

        self::assertSame([RequestedKeptRows::HEADER => [AuthorizationHeaderSentryScrubber::WITHHELD]], (new AuthorizationHeaderSentryScrubber())->scrub($event)->getRequest()['headers']);
    }

    /**
     * "Remember my filters" for a page the browser loads itself: nothing of it is stored here
     */
    public function testTheFiltersKeptInTheBrowserAreWithheld(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'cookies' => ['msp_look' => 'dark', 'msp_kept_marketplace' => 'condition-new', 'msp_kept_players' => ['condition-new']],
            'headers' => ['Cookie' => ['msp_look=dark; msp_kept_marketplace=condition-new; other=1'], 'cookie' => 'msp_kept_players=condition-new'],
        ]);
        $request = (new AuthorizationHeaderSentryScrubber())->scrub($event)->getRequest();

        self::assertStringNotContainsString('condition-new', (string) json_encode($request));
        self::assertSame(['msp_look' => 'dark', 'msp_kept_marketplace' => AuthorizationHeaderSentryScrubber::WITHHELD, 'msp_kept_players' => AuthorizationHeaderSentryScrubber::WITHHELD], $request['cookies']);
        self::assertSame([
            'Cookie' => ['msp_look=dark; msp_kept_marketplace=' . AuthorizationHeaderSentryScrubber::WITHHELD . '; other=1'],
            'cookie' => 'msp_kept_players=' . AuthorizationHeaderSentryScrubber::WITHHELD,
        ], $request['headers']);
    }

    public function testTheConfiguredHooksStripItFromEventsTransactionsAndBreadcrumbs(): void
    {
        $container = self::getContainer();
        /** @var \Closure(Event, null): Event $beforeSend */
        $beforeSend = $container->get('sentry.before_send');
        /** @var \Closure(Breadcrumb): Breadcrumb $beforeBreadcrumb */
        $beforeBreadcrumb = $container->get('sentry.before_breadcrumb');

        // before_send and before_send_transaction are the same service (config/packages/sentry.php)
        foreach ([Event::createEvent(), Event::createTransaction()] as $event) {
            $event->setRequest(['url' => 'https://myspeedpuzzling.com/api/v1/me', 'headers' => ['authorization' => ['Bearer ' . self::PAT]]]);
            self::assertStringNotContainsString(self::PAT, (string) json_encode($beforeSend($event, null)->getRequest()));
        }

        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', null, [
            'url' => 'https://myspeedpuzzling.com/native/widget/me_v1.json',
            'headers' => ['Authorization' => 'Bearer ' . self::WIDGET_TOKEN],
            'request' => ['headers' => ['authorization' => ['Bearer ' . self::WIDGET_TOKEN]]],
        ]);
        $metadata = $beforeBreadcrumb($breadcrumb)->getMetadata();
        self::assertStringNotContainsString(self::WIDGET_TOKEN, (string) json_encode($metadata));
        self::assertSame('https://myspeedpuzzling.com/native/widget/me_v1.json', $metadata['url']);
    }
}
