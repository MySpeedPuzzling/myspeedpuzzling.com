<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Unlisted;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\AddUnlistedPuzzle;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\MessageHandler\DataImport\UnlistedScenario;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedCollectionPlace;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The box "Unlisted puzzles" of a collection's page (docs/features/data-import/unlisted-puzzles.md "In a collection"): its
 * owner sees it (nobody else: UnlistedInACollectionCanaryTest).
 */
final class UnlistedPuzzlesInACollectionPageTest extends WebTestCase
{
    use UnlistedScenario;

    private const string BOX = '[data-testid="collection-unlisted"]';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
    }

    public function testTheOwnerSeesTheBoxOnBothKindsOfCollections(): void
    {
        $owner = $this->seedPairingPlayer('box-owner');
        $entityManager = $this->pairingEntityManager();
        $public = new Collection(Uuid::uuid7(), $owner, 'Zq Public Shelf', null, CollectionVisibility::Public, TestClock::now());
        $shared = new Collection(Uuid::uuid7(), $owner, 'Zq Shared Shelf', null, CollectionVisibility::Shared, TestClock::now());
        $empty = new Collection(Uuid::uuid7(), $owner, 'Zq Other Shelf', null, CollectionVisibility::Public, TestClock::now());

        foreach ([$public, $shared, $empty] as $entity) {
            $entityManager->persist($entity);
        }

        $entityManager->flush();

        foreach (['Aspen', 'Birch', 'Cedar', 'Dogwood'] as $tree) {
            $this->put($owner, 'Zqbox ' . $tree, $public->id->toString(), $tree === 'Dogwood');
        }

        $this->put($owner, 'Zqbox Main', null);
        $this->put($owner, 'Zqbox Shared', $shared->id->toString());
        $entityManager->clear();

        $main = '/en/puzzle-collection/' . $owner->id->toString();
        $publicPage = '/en/collection/' . $public->id->toString();
        $sharedPage = '/en/collection/' . $shared->id->toString();
        $emptyPage = '/en/collection/' . $empty->id->toString();

        TestingLogin::asPlayer($this->browser, $owner->id->toString());
        $crawler = $this->browser->request('GET', $publicPage);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        $box = $crawler->filter(self::BOX);
        self::assertCount(1, $box);
        self::assertSame('Unlisted puzzles (4)', trim($box->filter('h2')->text()));
        self::assertStringContainsString('Only you see them.', $box->text());
        // The latest two, the rest opens here; the picture straight from the private storage
        self::assertSame(['Zqbox Dogwood', 'Zqbox Cedar'], $box->filter('[data-testid="collection-unlisted-first"] .fw-semibold')->each(static fn (Crawler $name): string => trim($name->text())));
        self::assertSame(['Zqbox Birch', 'Zqbox Aspen'], $box->filter('details:not([open]) [data-testid="collection-unlisted-rest"] .fw-semibold')->each(static fn (Crawler $name): string => trim($name->text())));
        self::assertStringContainsString('Show 2 more', $box->filter('summary')->text());
        // Nothing there would say which of them are in this collection
        self::assertCount(0, $box->filter('a[href="/en/unlisted-puzzles"]'));
        // "Nothing in this collection yet" right below the box would not be true
        self::assertStringNotContainsString('Nothing in this collection yet', $crawler->text());
        self::assertStringContainsString('Add the puzzles you have at home.', $crawler->filter('.nothing-here--small')->text());
        self::assertCount(1, $box->filter('img'));
        self::assertStringContainsString('X-Amz-Signature', (string) $box->filter('img')->attr('src'));
        // Beside the list, not in it
        self::assertStringStartsWith('0', trim($crawler->filter('#collection-count')->text()));

        foreach ([$main => 'Zqbox Main', $sharedPage => 'Zqbox Shared'] as $page => $name) {
            $box = $this->browser->request('GET', $page)->filter(self::BOX);
            self::assertSame('1', $box->attr('data-total'), $page);
            self::assertSame($name, trim($box->filter('.fw-semibold')->text()));
            self::assertCount(0, $box->filter('details'));
        }

        // The question before one of them is deleted says where these puzzles stay - only where there are some
        $library = $this->browser->request('GET', '/en/puzzle-library/' . $owner->id->toString());
        $questions = $library->filter('form[action*="/delete"]')->each(static fn (Crawler $form): string => (string) $form->attr('data-turbo-confirm'));
        $saysIt = array_values(array_filter($questions, static fn (string $question): bool => str_contains($question, 'the ones only you see stay under “Unlisted puzzles”')));
        self::assertCount(3, $questions);
        self::assertCount(2, $saysIt);
        self::assertStringNotContainsString('Zq Other Shelf', implode(' ', $saysIt));

        self::assertCount(0, $this->browser->request('GET', $emptyPage)->filter(self::BOX));
        self::assertStringNotContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));

        foreach ([['cs', '/puzzle-kolekce/'], ['de', '/de/puzzle-sammlung/'], ['es', '/es/coleccion-puzzle/'], ['fr', '/fr/collection-puzzle/'], ['ja', '/ja/パズルコレクション/']] as [$locale, $path]) {
            $box = $this->browser->request('GET', $path . $owner->id->toString())->filter(self::BOX);
            self::assertCount(1, $box, $locale);
            self::assertStringNotContainsString('unlisted_puzzles.', $box->text(), $locale);
            self::assertStringNotContainsString('Only you', $box->text(), $locale);
        }
    }

    /**
     * An imported "I own it" names no collection of the site: the pages of players who have only imported stay as they are
     */
    public function testAnImportedMarkIsOnNoCollectionsPage(): void
    {
        $owner = $this->seedPairingPlayer('box-imported');
        [$import, $sheet] = $this->importOf($owner);
        $this->ownedRow($import, $sheet, 'Zqbox Imported', 1000, 'Zqboxbrand');
        $this->pair($import);
        $this->keepUnlisted($import, $owner, 'Zqbox Imported');
        $this->addAndWork($import, $owner);

        TestingLogin::asPlayer($this->browser, $owner->id->toString());
        self::assertStringContainsString('Zqbox Imported', $this->browser->request('GET', '/en/unlisted-puzzles')->text());
        self::assertCount(0, $this->browser->request('GET', '/en/puzzle-collection/' . $owner->id->toString())->filter(self::BOX));
    }

    private function put(Player $player, string $name, null|string $collectionId, bool $photo = false): void
    {
        $picture = null;

        if ($photo) {
            $path = (string) tempnam(sys_get_temp_dir(), 'zqbox');
            file_put_contents($path, ExifPhotos::png(400, 300, ExifPhotos::iphoneExif()));
            $picture = new UploadedFile($path, 'box.png', 'image/png', UPLOAD_ERR_OK, test: true);
        }

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddUnlistedPuzzle(
            Uuid::uuid7(),
            $player->id->toString(),
            $name,
            500,
            picture: $picture,
            place: new UnlistedCollectionPlace($collectionId),
        ));
    }
}
