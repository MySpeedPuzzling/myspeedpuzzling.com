<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Message\PublishListingPhotos;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Photos on a listing (docs/features/collections/home-collection/README.md "On a listing", D3). The canary: the
 * seller keeps a private photo of the copy they list - until they tick it, nothing anybody else opens shows it; once
 * ticked, the listing shows its PUBLIC copy only (`players/<id>/listing-…`) - never the private key, a presigned URL or
 * the caption. **Add every new surface that shows a listing here.**
 */
final class ListingPhotosCanaryTest extends WebTestCase
{
    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LISTING = SellSwapListItemFixture::SELLSWAP_02;
    private const string CAPTION = 'axolotl-creased-lid';

    private const array PAGES = [
        '/en/sell-swap-list/' . self::SELLER,
        '/en/marketplace',
    ];

    public function testAnUntickedPhotoIsNowhere(): void
    {
        $browser = self::createClient();
        [$photoId, $secrets] = $this->sellerWithPhoto();

        foreach ([null, PlayerFixture::PLAYER_REGULAR, self::SELLER] as $viewer) {
            $content = $this->pagesAs($browser, $viewer) . $this->apiAs($browser);

            $this->assertCarriesNoPrivatePhoto($content, $secrets, (string) $viewer);
            self::assertStringNotContainsString('/listing-', $content);
            self::assertStringNotContainsString('data-testid="listing-photo-count"', $content);
        }

        self::assertNotSame('', $photoId);
    }

    public function testATickedPhotoShowsItsPublicCopyOnly(): void
    {
        $browser = self::createClient();
        [$photoId, $secrets] = $this->sellerWithPhoto();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PublishListingPhotos(self::SELLER, self::LISTING, [$photoId]));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $public = self::getContainer()->get(Connection::class)->fetchOne('SELECT path FROM sell_swap_list_item_photo WHERE listing_id = :id', ['id' => self::LISTING]);
        self::assertIsString($public);
        self::assertStringStartsWith('players/' . self::SELLER . '/listing-', $public);

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $pages = $this->pagesAs($browser, $viewer);
            $api = $this->apiAs($browser);

            $this->assertCarriesNoPrivatePhoto($pages . $api, $secrets, (string) $viewer);
            self::assertStringContainsString($public, $pages, 'The seller\'s list shows the public copy');
            self::assertStringContainsString('data-testid="listing-photo-count"', $pages, 'The marketplace card counts it');
            self::assertStringContainsString(str_replace('/', '\/', $public), $api, 'The API lists its public URL');
        }
    }

    public function testASecretPuzzlesPhotosStayHiddenWithItsPicture(): void
    {
        $browser = self::createClient();
        [$photoId, $secrets] = $this->sellerWithPhoto();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PublishListingPhotos(self::SELLER, self::LISTING, [$photoId]));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $connection = self::getContainer()->get(Connection::class);
        $public = $connection->fetchOne('SELECT path FROM sell_swap_list_item_photo WHERE listing_id = :id', ['id' => self::LISTING]);
        self::assertIsString($public);

        // The box is a secret until next month: a seller's photo of it would give the picture away
        $connection->executeStatement('UPDATE puzzle SET hide_image_until = :until WHERE id = :id', [
            'until' => TestClock::now()->modify('+1 month')->format('Y-m-d H:i:s'),
            'id' => PuzzleFixture::PUZZLE_500_02,
        ]);

        foreach ([null, PlayerFixture::PLAYER_REGULAR, self::SELLER] as $viewer) {
            $content = $this->pagesAs($browser, $viewer) . $this->apiAs($browser);

            $this->assertCarriesNoPrivatePhoto($content, $secrets, (string) $viewer);
            self::assertStringNotContainsString(basename($public), $content, 'No public copy while the picture is embargoed');
            self::assertStringNotContainsString('data-testid="listing-photo-count"', $content);
        }
    }

    /**
     * @return array{string, list<string>} the photo id, and what must never show up: its object name and caption
     */
    private function sellerWithPhoto(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $item = $entityManager->find(CollectionItem::class, CollectionItemFixture::ITEM_02);
        self::assertNotNull($item);

        $name = bin2hex(random_bytes(16));
        $path = CopyPhotoLimits::directoryOf(self::SELLER) . $name . '.jpg';
        self::getContainer()->get(Filesystem::class)->write($path, ExifPhotos::jpeg(40, 30, null));

        $id = Uuid::uuid7();
        $entityManager->persist(new CopyPhoto($id, $item, $path, substr($path, 0, -4) . '-thumb.jpg', 0, self::CAPTION, null, TestClock::now()));
        $entityManager->flush();
        $entityManager->clear();

        return [$id->toString(), [$name, self::CAPTION]];
    }

    private function pagesAs(KernelBrowser $browser, null|string $viewer): string
    {
        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }

        $content = '';

        foreach (self::PAGES as $page) {
            $browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            $content .= (string) $browser->getResponse()->getContent();
        }

        return $content;
    }

    private function apiAs(KernelBrowser $browser): string
    {
        OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken(
            $browser,
            OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID,
            OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID,
            ['collections:read'],
        ));
        $browser->request('GET', '/api/v1/players/' . self::SELLER . '/sell-swap');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        $browser->setServerParameters([]);

        return $content;
    }

    /**
     * @param list<string> $secrets
     */
    private function assertCarriesNoPrivatePhoto(string $content, array $secrets, string $who): void
    {
        foreach ([...$secrets, 'private/copies', 'private%2Fcopies', 'private\/copies', 'X-Amz-Signature', 'X-Amz-Credential'] as $secret) {
            self::assertStringNotContainsString($secret, $content, ($who === '' ? 'a guest' : $who) . ' sees ' . $secret);
        }
    }
}
