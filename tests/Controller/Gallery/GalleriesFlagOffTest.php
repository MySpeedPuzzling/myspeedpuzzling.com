<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Gallery;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Message\SharePhotoWall;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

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
        // An album (G2) made while galleries were on
        $albumId = Uuid::uuid7()->toString();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateGallery($albumId, PlayerFixture::PLAYER_REGULAR, 'Album', null, GalleryVisibility::OnlyMe));
        self::getContainer()->set(GalleriesFeature::class, new GalleriesFeature(false));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (
            [
            '/g/' . $token,
            '/en/gallery/' . $token,
            '/g/' . $token . '/card-0123456789abcdef.jpg',
            '/en/share-my-photos',
            '/en/my-galleries',
            '/en/my-galleries/' . $albumId,
            '/en/my-galleries/' . $albumId . '/add-photos',
            '/en/my-galleries/' . $albumId . '/edit',
            '/en/my-galleries/new',
            '/en/my-photos/select',
            '/en/add-to-gallery?results=' . $albumId,
            // G3
            '/en/my-galleries/' . $albumId . '/people',
            '/en/my-galleries/' . $albumId . '/show-photos',
            '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR . '/galleries',
            '/en/report/gallery/' . $albumId,
            ] as $url
        ) {
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }

        foreach (
            [
            '/en/share-my-photos/share',
            '/en/share-my-photos/stop',
            '/en/share-my-photos/reset-link',
            '/en/my-galleries/new',
            '/en/my-galleries/' . $albumId . '/edit',
            '/en/my-galleries/' . $albumId . '/visibility',
            '/en/my-galleries/' . $albumId . '/delete',
            '/en/my-galleries/' . $albumId . '/reset-link',
            '/en/my-galleries/' . $albumId . '/add',
            '/en/my-galleries/' . $albumId . '/remove/' . $albumId,
            '/en/my-galleries/' . $albumId . '/order',
            '/en/my-galleries/' . $albumId . '/cover/' . $albumId,
            // G3
            '/en/my-galleries/' . $albumId . '/people',
            '/en/my-galleries/' . $albumId . '/people/' . PlayerFixture::PLAYER_ADMIN . '/add',
            '/en/my-galleries/' . $albumId . '/people/' . PlayerFixture::PLAYER_ADMIN . '/remove',
            '/en/my-galleries/' . $albumId . '/people/' . PlayerFixture::PLAYER_ADMIN . '/allow-profile',
            '/en/my-galleries/' . $albumId . '/show-photos',
            '/en/block/gallery/' . $albumId,
            '/en/report/gallery/' . $albumId,
            ] as $url
        ) {
            $browser->request('POST', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }

        self::assertNotFalse(self::getContainer()->get(Connection::class)->fetchOne('SELECT 1 FROM gallery WHERE id = :id', ['id' => $albumId]), 'Nothing changed');
    }

    /**
     * The members' list names the galleries benefit only while galleries are on - never a benefit that is not live
     */
    public function testTheBenefitIsListedOnlyWhileGalleriesAreOn(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);
        self::getContainer()->get(RouterInterface::class)->getContext()->setParameter('_locale', 'en');
        self::getContainer()->get(LocaleSwitcher::class)->setLocale('en');

        foreach ([true, false] as $on) {
            $twig->addGlobal('galleries', $on);
            $html = $twig->render('membership/_benefits.html.twig', ['mode' => 'groups', 'player_id' => PlayerFixture::PLAYER_REGULAR, 'show_links' => true]);

            self::assertSame($on, str_contains($html, 'Unlimited galleries'), $on ? 'on' : 'off');
            self::assertSame($on, str_contains($html, 'href="/en/my-galleries"'), $on ? 'on' : 'off');
        }
    }
}
