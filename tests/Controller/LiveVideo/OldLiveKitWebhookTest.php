<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\LiveVideo;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The LiveKit servers still run for a while after the app forgot them (live-video-operations.md §5) and call their webhook:
 * a plain 404, which LiveKit only logs - never the way to the sign-in, nor a session for a machine.
 */
final class OldLiveKitWebhookTest extends WebTestCase
{
    public function testTheOldWebhookIsNotFound(): void
    {
        $browser = self::createClient();

        // As LiveKit sends it
        $browser->request('POST', '/-/livekit-webhook', server: [
            'CONTENT_TYPE' => 'application/webhook+json',
            'HTTP_AUTHORIZATION' => 'eyJhbGciOiJIUzI1NiJ9.e30.c2lnbmF0dXJl',
            'HTTP_USER_AGENT' => 'Go-http-client/1.1',
        ], content: '{"event":"participant_left"}');

        self::assertResponseStatusCodeSame(404);
        self::assertFalse($browser->getResponse()->headers->has('Location'));
        self::assertSame([], $browser->getResponse()->headers->getCookies());
    }
}
