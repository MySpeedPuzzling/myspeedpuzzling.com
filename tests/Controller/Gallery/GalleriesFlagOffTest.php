<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Gallery;

use SpeedPuzzling\Web\Message\SharePhotoWall;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * With GALLERIES off (production until it is switched on, docs/features/feature_flags.md) every route of "Share my
 * photos" answers 404 - also a link that was shared while it was on. The entry points (menu, photo row, membership
 * list) read the same flag as the Twig global `galleries`; the walk diffs a flag-off page byte by byte.
 */
final class GalleriesFlagOffTest extends WebTestCase
{
    public function testEveryRouteIsNotFound(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SharePhotoWall(PlayerFixture::PLAYER_REGULAR));
        $token = self::getContainer()->get(Connection::class)->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($token);
        self::getContainer()->set(GalleriesFeature::class, new GalleriesFeature(false));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['/g/' . $token, '/en/gallery/' . $token, '/g/' . $token . '/card-0123456789abcdef.jpg', '/en/share-my-photos', '/en/my-galleries'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }

        foreach (['/en/share-my-photos/share', '/en/share-my-photos/stop', '/en/share-my-photos/reset-link'] as $url) {
            $browser->request('POST', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }
    }
}
