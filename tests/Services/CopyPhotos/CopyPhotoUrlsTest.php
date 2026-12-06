<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\CopyPhotos;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use ReflectionMethod;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoUrls;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * docs/features/collections/home-collection/README.md "Photos of your copy": the photos of a copy reach a browser only
 * as presigned GET URLs minted for their signed-in owner, for 15 minutes - and nobody can ask for somebody else's,
 * because the service takes no player id at all.
 */
final class CopyPhotoUrlsTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string ITEM = CollectionItemFixture::ITEM_01;

    private CopyPhotoUrls $urls;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->urls = self::getContainer()->get(CopyPhotoUrls::class);
    }

    protected function tearDown(): void
    {
        TestingViewer::signOut(self::getContainer());
        $this->urls->reset();

        parent::tearDown();
    }

    public function testTheOwnerGetsShortLivedSignedUrlsOfTheirOwnPhotosInTheirOrder(): void
    {
        $paths = $this->addPhotos(2);
        TestingViewer::signIn(self::getContainer(), self::OWNER);

        $section = $this->urls->ofCollectionItem(self::ITEM);

        self::assertNotNull($section);
        self::assertTrue($this->urls->hasMinted());
        self::assertSame(self::ITEM, $section->collectionItemId);
        self::assertCount(2, $section->photos);
        self::assertSame('Box', $section->photos[0]->caption);
        self::assertSame(4, $section->remaining());

        foreach ($section->photos as $index => $photo) {
            [$path, $thumbnail] = $paths[$index];
            self::assertStringContainsString($path . '?', $photo->url);
            self::assertStringContainsString($thumbnail . '?', $photo->thumbnailUrl);

            foreach ([$photo->url, $photo->thumbnailUrl] as $url) {
                self::assertStringContainsString('X-Amz-Signature=', $url);
                self::assertStringContainsString('X-Amz-Expires=900', $url);
            }
        }

        self::assertSame(CopyPhotoUrls::URL_SECONDS, $section->urlsExpireAt->getTimestamp() - $section->urlsMintedAt->getTimestamp());
    }

    public function testAnItemWithoutPhotosIsAnEmptySection(): void
    {
        TestingViewer::signIn(self::getContainer(), self::OWNER);

        $section = $this->urls->ofCollectionItem(CollectionItemFixture::ITEM_02);

        self::assertNotNull($section);
        self::assertSame([], $section->photos);
        self::assertTrue($section->canAdd());
        self::assertTrue($this->urls->hasMinted(), 'The owner\'s section is on the answer - never a shared cache');
    }

    public function testNobodyElseGetsAnything(): void
    {
        $this->addPhotos(1);

        // A guest
        self::assertNull($this->urls->ofCollectionItem(self::ITEM));

        // Another player - their item is "not found", the same as an item that does not exist
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        self::assertNull($this->urls->ofCollectionItem(self::ITEM));
        self::assertNull($this->urls->ofCollectionItem(Uuid::uuid7()->toString()));
        self::assertNull($this->urls->ofCollectionItem('not-an-id'));

        self::assertFalse($this->urls->hasMinted());
    }

    public function testNoPublicMethodTakesAPlayer(): void
    {
        $reflection = new ReflectionClass(CopyPhotoUrls::class);

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor()) {
                continue;
            }

            foreach ($method->getParameters() as $parameter) {
                self::assertDoesNotMatchRegularExpression(
                    '/player|viewer|user|owner|profile/i',
                    $parameter->getName(),
                    sprintf('%s::%s() must resolve the signed-in player itself, never take one', CopyPhotoUrls::class, $method->getName()),
                );
            }
        }
    }

    /**
     * @return list<array{string, string}> each photo's path and thumbnail path, in their order
     */
    private function addPhotos(int $count): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $item = $entityManager->find(CollectionItem::class, self::ITEM);
        self::assertNotNull($item);
        $paths = [];

        for ($i = 0; $i < $count; $i++) {
            $name = CopyPhotoLimits::directoryOf(self::OWNER) . bin2hex(random_bytes(16));
            $entityManager->persist(new CopyPhoto(Uuid::uuid7(), $item, $name . '.jpg', $name . '-thumb.jpg', $i, $i === 0 ? 'Box' : null, null, TestClock::now()));
            $paths[] = [$name . '.jpg', $name . '-thumb.jpg'];
        }

        $entityManager->flush();
        $entityManager->clear();

        return $paths;
    }
}
