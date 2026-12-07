<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SellSwap;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Message\RemovePuzzleFromSellSwapList;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Show on the listing" on the seller's add / edit listing form (docs/features/collections/home-collection/README.md
 * "On a listing"): the photos of their own copy, none ticked; ticked ones are published on save, the edit form shows
 * them ticked, a form without the picker leaves the photos alone.
 *
 * Fixtures: PLAYER_WITH_STRIPE lists PUZZLE_500_02 (SELLSWAP_02, owned as ITEM_02) and PUZZLE_500_01 (SELLSWAP_01,
 * ITEM_01).
 */
final class ListingPhotoPickerTest extends WebTestCase
{
    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string EDIT_URL = '/en/edit-sell-swap-item/' . SellSwapListItemFixture::SELLSWAP_02;
    private const string FORM = 'form[name="add_to_sell_swap_list_form"]';

    public function testTheEditFormOffersTheCopysPhotosNoneTicked(): void
    {
        $browser = $this->signedIn();
        $photos = $this->addPhotos(CollectionItemFixture::ITEM_02, 2);

        $crawler = $browser->request('GET', self::EDIT_URL);

        $this->assertResponseIsSuccessful();
        self::assertSame($photos, $crawler->filter('[data-testid="listing-photo-choice"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')));
        self::assertCount(0, $crawler->filter('[data-testid="listing-photo-choice"]:checked'));
        self::assertStringContainsString('X-Amz-Signature', $crawler->filter('[data-testid="listing-photo-picker"] img')->attr('src') ?? '', 'The seller\'s own photo, presigned');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // The modal has it too
        $modal = $browser->request('GET', self::EDIT_URL, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertCount(2, $modal->filter('[data-testid="listing-photo-choice"]'));
    }

    public function testAListingOfACopyWithoutPhotosHasNoPicker(): void
    {
        $crawler = $this->signedIn()->request('GET', self::EDIT_URL);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="listing-photo-picker"]'));
    }

    public function testSavingWithATickedPhotoPublishesItAndTheFormShowsItTicked(): void
    {
        $browser = $this->signedIn();
        [$first, $second] = $this->addPhotos(CollectionItemFixture::ITEM_02, 2);

        $crawler = $browser->request('GET', self::EDIT_URL);
        $this->submit($browser, $crawler, [$second]);

        $this->assertResponseRedirects('/en/sell-swap-list/' . self::SELLER);
        self::assertSame([$second], $this->shown(SellSwapListItemFixture::SELLSWAP_02));

        $crawler = $browser->request('GET', self::EDIT_URL);
        self::assertSame([$second], $crawler->filter('[data-testid="listing-photo-choice"]:checked')->each(static fn (Crawler $input): string => (string) $input->attr('value')));

        // Unticked again: taken off
        $this->submit($browser, $crawler, []);
        self::assertSame([], $this->shown(SellSwapListItemFixture::SELLSWAP_02));
        self::assertNotSame('', $first);
    }

    public function testAPhotoPublishedFromAnotherRowOfTheSameObjectShowsTickedAndStaysOnSave(): void
    {
        $browser = $this->signedIn();
        $photo = $this->addPhotos(CollectionItemFixture::ITEM_02, 1)[0];
        $crawler = $browser->request('GET', self::EDIT_URL);
        $this->submit($browser, $crawler, [$photo]);
        // The item copied to the main collection: its own row on the same object, offered first by the picker
        $twin = $this->addTwin(CollectionItemFixture::ITEM_23, $photo);

        $crawler = $browser->request('GET', self::EDIT_URL);
        self::assertSame([$twin], $crawler->filter('[data-testid="listing-photo-choice"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')));
        self::assertCount(1, $crawler->filter('[data-testid="listing-photo-choice"]:checked'), 'The object is on the listing');

        // Saved as it is: still shown, the same public copy
        $before = $this->publicPaths(SellSwapListItemFixture::SELLSWAP_02);
        $form = $crawler->filter(self::FORM)->form();
        $browser->request('POST', $form->getUri(), $form->getPhpValues(), server: ['HTTP_ORIGIN' => 'http://localhost']);

        $this->assertResponseRedirects();
        self::assertSame($before, $this->publicPaths(SellSwapListItemFixture::SELLSWAP_02));
        self::assertCount(1, $before);
    }

    public function testAFormWithoutThePickerLeavesThePhotosAlone(): void
    {
        $browser = $this->signedIn();
        $photo = $this->addPhotos(CollectionItemFixture::ITEM_02, 1)[0];
        $crawler = $browser->request('GET', self::EDIT_URL);
        $this->submit($browser, $crawler, [$photo]);

        $crawler = $browser->request('GET', self::EDIT_URL);
        $values = $crawler->filter(self::FORM)->form()->getPhpValues();
        unset($values['listing_photos'], $values['listing_photos_shown']);
        $browser->request('POST', self::EDIT_URL, $values, server: ['HTTP_ORIGIN' => 'http://localhost']);

        $this->assertResponseRedirects();
        self::assertSame([$photo], $this->shown(SellSwapListItemFixture::SELLSWAP_02));
    }

    public function testSomebodyElsesPhotoIsRefusedAndTheListingIsSavedWithoutPhotos(): void
    {
        $browser = $this->signedIn();
        $this->addPhotos(CollectionItemFixture::ITEM_02, 1);
        $notTheirs = $this->addPhotos(CollectionItemFixture::ITEM_08, 1)[0];

        $crawler = $browser->request('GET', self::EDIT_URL);
        $this->submit($browser, $crawler, [$notTheirs]);

        $this->assertResponseRedirects();
        self::assertSame([], $this->shown(SellSwapListItemFixture::SELLSWAP_02));
        $browser->followRedirect();
        self::assertStringContainsString('Saved, but the photos could not be saved', (string) $browser->getResponse()->getContent());
    }

    public function testTheAddFormPublishesTheTickedPhotos(): void
    {
        $browser = $this->signedIn();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RemovePuzzleFromSellSwapList(self::SELLER, PuzzleFixture::PUZZLE_500_01));
        $photo = $this->addPhotos(CollectionItemFixture::ITEM_01, 1)[0];

        $crawler = $browser->request('GET', '/en/sell-swap/' . PuzzleFixture::PUZZLE_500_01 . '/add');
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="listing-photo-choice"]'));

        $this->submit($browser, $crawler, [$photo], ['listingType' => 'sell', 'condition' => '2']);

        $this->assertResponseRedirects();
        $listingId = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT id FROM sell_swap_list_item WHERE player_id = :seller AND puzzle_id = :puzzle',
            ['seller' => self::SELLER, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
        );
        self::assertIsString($listingId);
        self::assertSame([$photo], $this->shown($listingId));
    }

    private function signedIn(): KernelBrowser
    {
        $browser = self::createClient();
        // The test storage lives in the kernel's memory: one kernel for the whole test keeps the photos' objects
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, self::SELLER);

        return $browser;
    }

    /**
     * @param list<string> $ticked
     * @param array<string, string> $fields
     */
    private function submit(KernelBrowser $browser, Crawler $crawler, array $ticked, array $fields = []): void
    {
        $form = $crawler->filter(self::FORM)->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['add_to_sell_swap_list_form']);
        $values['add_to_sell_swap_list_form'] = [...$values['add_to_sell_swap_list_form'], ...$fields];
        $values['listing_photos'] = $ticked;
        $values['listing_photos_shown'] = '1';

        $browser->request('POST', $form->getUri(), $values, server: ['HTTP_ORIGIN' => 'http://localhost']);
    }

    /**
     * @return list<string> the copy photo ids the listing shows, in order
     */
    private function shown(string $listingId): array
    {
        /** @var list<string> $ids */
        $ids = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT copy_photo_id FROM sell_swap_list_item_photo WHERE listing_id = :id ORDER BY position',
            ['id' => $listingId],
        );

        return $ids;
    }

    private function addTwin(string $itemId, string $copyPhotoId): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $item = $entityManager->find(CollectionItem::class, $itemId);
        $photo = $entityManager->find(CopyPhoto::class, $copyPhotoId);
        self::assertNotNull($item);
        self::assertNotNull($photo);
        $id = Uuid::uuid7();
        $entityManager->persist(new CopyPhoto($id, $item, $photo->path, $photo->thumbnailPath, 0, null, null, TestClock::now()));
        $entityManager->flush();
        $entityManager->clear();

        return $id->toString();
    }

    /**
     * @return list<string>
     */
    private function publicPaths(string $listingId): array
    {
        /** @var list<string> $paths */
        $paths = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT path FROM sell_swap_list_item_photo WHERE listing_id = :id ORDER BY position',
            ['id' => $listingId],
        );

        return $paths;
    }

    /**
     * @return list<string>
     */
    private function addPhotos(string $itemId, int $count): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $filesystem = self::getContainer()->get(Filesystem::class);
        $item = $entityManager->find(CollectionItem::class, $itemId);
        self::assertNotNull($item);
        $directory = CopyPhotoLimits::directoryOf($item->player->id->toString());
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $id = Uuid::uuid7();
            $name = $directory . bin2hex(random_bytes(16));
            $filesystem->write($name . '.jpg', ExifPhotos::jpeg(40, 30, null));
            $entityManager->persist(new CopyPhoto($id, $item, $name . '.jpg', $name . '-thumb.jpg', $i, null, null, TestClock::now()));
            $ids[] = $id->toString();
        }

        $entityManager->flush();
        $entityManager->clear();

        return $ids;
    }
}
