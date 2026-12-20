<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetManufacturers;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\PuzzleImageNamer;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The moderators' "Add puzzle": a puzzle for the catalogue and nothing else. Who reaches the page: ModeratorAccessTest,
 * AdminAreaAccessTest.
 */
final class AddCataloguePuzzleControllerTest extends WebTestCase
{
    private const string URL = '/admin/puzzles/add';
    private const string EAN = '4006381333931';

    public function testOnlyTheNameBrandPiecesAndPhotoAreRequired(): void
    {
        $browser = $this->signedInAdmin();

        $fields = $this->openedForm($browser);
        $browser->request('POST', self::URL, ['add_catalogue_puzzle_form' => $fields]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $fields = $this->filled($fields, 'Lighthouse of Nowhere');
        $browser->request('POST', self::URL, ['add_catalogue_puzzle_form' => $fields]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form', 'A photo of the box is needed');
        self::assertNull($browser->getContainer()->get(PuzzleRepository::class)->findById(Uuid::fromString($fields['puzzleId'])));

        $this->send($browser, $fields);
        self::assertResponseRedirects('/en/puzzle/' . $fields['puzzleId']);

        $puzzle = $browser->getContainer()->get(PuzzleRepository::class)->get($fields['puzzleId']);
        self::assertTrue($puzzle->approved);
        self::assertNotNull($puzzle->image);
        self::assertNull($puzzle->hideUntil);
        self::assertNull($puzzle->hideImageUntil);

        // The puzzle and nothing else
        $database = $browser->getContainer()->get(Connection::class);
        self::assertSame(0, $this->rowsOfPuzzle($database, 'puzzle_solving_time', $fields['puzzleId']));
        self::assertSame(0, $this->rowsOfPuzzle($database, 'collection_item', $fields['puzzleId']));

        // The same form again (Back, a second tap) adds and changes nothing
        $browser->request('POST', self::URL, ['add_catalogue_puzzle_form' => ['piecesCount' => '1500'] + $fields]);
        self::assertResponseRedirects('/en/puzzle/' . $fields['puzzleId']);
        $browser->getContainer()->get('doctrine')->getManager()->clear();
        self::assertSame(1000, $browser->getContainer()->get(PuzzleRepository::class)->get($fields['puzzleId'])->piecesCount);
    }

    public function testEverythingAPuzzleCanHaveIsSavedAndItStaysHiddenUntilItsMoment(): void
    {
        $browser = $this->signedInAdmin();

        $fields = $this->filled($this->openedForm($browser), 'Království ticha');
        $fields['names']['nameLanguage'] = 'cs';
        $fields['names']['alternativeNames'] = [['name' => 'Kingdom of Silence', 'language' => '']];
        $fields['brand'] = 'Pusselbolaget';
        $fields['eans'] = [self::EAN];
        $fields['brandCodes'] = ['PB-77'];
        $fields['artists'] = ['new:Astrid Nowhere'];
        // Summer time in Prague: 10:00 there is 08:00 UTC
        $fields['hideUntil'] = '15.07.2090 10:00';
        $fields['hideTimezone'] = 'Europe/Prague';
        $fields['note'] = 'From the brand\'s catalogue';

        $this->send($browser, $fields);
        self::assertResponseRedirects('/en/puzzle/' . $fields['puzzleId']);

        $container = $browser->getContainer();
        $puzzle = $container->get(PuzzleRepository::class)->get($fields['puzzleId']);
        self::assertSame('cs', $puzzle->nameLanguage);
        self::assertSame([['name' => 'Kingdom of Silence', 'language' => null]], $puzzle->alternativeNames);
        self::assertSame([self::EAN], $puzzle->eans()->codes());
        self::assertSame(['PB-77'], $puzzle->brandCodes()->codes());
        self::assertSame('Astrid Nowhere', $puzzle->artists()[0]->name);
        self::assertTrue($puzzle->manufacturer?->approved, 'A new brand is approved with its puzzle - no queue would bring it up');
        self::assertSame('2090-07-15 08:00:00', $puzzle->hideUntil?->format('Y-m-d H:i:s'));
        self::assertSame('2090-07-15 08:00:00', $puzzle->hideImageUntil?->format('Y-m-d H:i:s'));
        self::assertNotNull($puzzle->image);
        self::assertTrue(PuzzleImageNamer::isSecretFilename($puzzle->image), 'The file name says nothing about a hidden puzzle');
        $container->get(Filesystem::class)->delete($puzzle->image);

        self::assertSame([], $container->get(SearchPuzzle::class)->allByEan(self::EAN), 'A scan does not find it before its moment');

        $browser->request('GET', '/admin/puzzles/' . $fields['puzzleId'] . '/history');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'From the brand\'s catalogue');
    }

    public function testOnlyThePictureAndCodesCanBeHidden(): void
    {
        $browser = $this->signedInAdmin();
        $fields = $this->filled($this->openedForm($browser), 'Quiet Harbour of Nobody');
        $fields['hideUntil'] = '15.01.2090 10:00';
        $fields['hideTimezone'] = 'UTC';
        $fields['hideMode'] = 'image_only';

        $this->send($browser, $fields);
        self::assertResponseRedirects();

        $puzzle = $browser->getContainer()->get(PuzzleRepository::class)->get($fields['puzzleId']);
        self::assertNull($puzzle->hideUntil);
        self::assertSame('2090-01-15 10:00:00', $puzzle->hideImageUntil?->format('Y-m-d H:i:s'));
    }

    public function testAMomentAlreadyPassedIsRefused(): void
    {
        $browser = $this->signedInAdmin();
        $fields = $this->filled($this->openedForm($browser), 'Yesterday');
        $fields['hideUntil'] = '15.01.2020 10:00';

        $this->send($browser, $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form', 'This moment has already passed');
    }

    public function testABrandThatIsGoneIsRefusedAndTheFormKept(): void
    {
        $browser = $this->signedInAdmin();
        $fields = $this->filled($this->openedForm($browser), 'Harbour Without a Brand');
        $fields['brand'] = '018d0002-0000-0000-0000-00000000ffff';

        $this->send($browser, $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form', 'This brand no longer exists');
        self::assertInputValueSame('add_catalogue_puzzle_form[names][name]', 'Harbour Without a Brand');
    }

    public function testALikelyDuplicateIsAddedOnlyOnceItWasSaidToBeADifferentPuzzle(): void
    {
        $browser = $this->signedInAdmin();
        $existing = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_1000_05);

        $fields = $this->filled($this->openedForm($browser), 'Nothing Like The Other One');
        $fields['eans'] = [$existing->eans()->codes()[0]];
        $crawler = $this->send($browser, $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('[data-testid="possible-duplicates"]', $existing->name);
        $shown = (string) $crawler->filter('input[name="different_from"]')->attr('value');
        self::assertStringContainsString(PuzzleFixture::PUZZLE_1000_05, $shown);

        // Sent again without the tick: still not added. The photo of the refused form counts, nobody picks it again
        $kept = ['photo_stash' => ['puzzlePhoto' => $crawler->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value')]];
        $browser->request('POST', self::URL, ['add_catalogue_puzzle_form' => $fields] + $kept);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $browser->request('POST', self::URL, ['add_catalogue_puzzle_form' => $fields, 'different_from' => $shown] + $kept);
        self::assertResponseRedirects('/en/puzzle/' . $fields['puzzleId']);
        self::assertNotNull($browser->getContainer()->get(PuzzleRepository::class)->get($fields['puzzleId'])->image);
    }

    public function testASecretPuzzlesBarcodeIsRefusedWithoutNamingThePuzzle(): void
    {
        $browser = $this->signedInAdmin();
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET approved = false, hide_until = '2099-01-01', hide_image_until = '2099-01-01' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_1000_05],
        );
        $secret = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_1000_05);

        $fields = $this->filled($this->openedForm($browser), 'Nothing Like The Other One');
        $fields['eans'] = [$secret->eans()->codes()[0]];
        $this->send($browser, $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form', 'it is not public yet');
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_1000_05, (string) $browser->getResponse()->getContent());
    }

    public function testAddAnotherKeepsTheBrandAndThePiecesAndAScannedCodeFillsTheForm(): void
    {
        $browser = $this->signedInAdmin();
        $fields = $this->filled($this->openedForm($browser), 'First of a Series of Two');
        $fields['addAnother'] = '1';

        $this->send($browser, $fields, self::URL . '?return=%2Fadmin%2Funknown-barcodes');
        self::assertResponseRedirects();
        $next = $this->formValues($browser, (string) $browser->getResponse()->headers->get('Location'));
        self::assertSame(ManufacturerFixture::MANUFACTURER_TREFL, $next['brand']);
        self::assertSame('1000', $next['piecesCount']);
        self::assertNotSame($fields['puzzleId'], $next['puzzleId']);

        self::assertSame([self::EAN], $this->formValues($browser, self::URL . '?ean=' . self::EAN)['eans']);
    }

    public function testANewBrandOfAHiddenPuzzleIsShownToItsModeratorOnly(): void
    {
        $browser = $this->signedInAdmin();
        $fields = $this->filled($this->openedForm($browser), 'The Launch of Nowhere');
        $fields['brand'] = 'Brand Nobody Announced';
        $fields['hideUntil'] = '15.01.2090 10:00';
        $fields['addAnother'] = '1';
        $this->send($browser, $fields);
        self::assertResponseRedirects();
        $next = (string) $browser->getResponse()->headers->get('Location');

        $manufacturers = $browser->getContainer()->get(GetManufacturers::class);
        $names = static fn (array $brands): array => array_column($brands, 'manufacturerName');
        self::assertNotContains('Brand Nobody Announced', $names($manufacturers->allIncludingUnapproved()));
        self::assertNotContains('Brand Nobody Announced', $names($manufacturers->onlyApprovedOrAddedByPlayer()));

        // "Add another one" keeps it: the picker knows its name, not only its id
        $browser->request('GET', $next);
        self::assertStringContainsString('Brand Nobody Announced', (string) $browser->getResponse()->getContent());
    }

    /**
     * The form with a photo of the box.
     *
     * @param array<string, mixed> $fields
     */
    private function send(KernelBrowser $browser, array $fields, string $url = self::URL): Crawler
    {
        return $browser->request('POST', $url, ['add_catalogue_puzzle_form' => $fields], ['add_catalogue_puzzle_form' => ['puzzlePhoto' => $this->photo()]]);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array{puzzleId: string, names: array<string, mixed>, ...<string, mixed>}
     */
    private function filled(array $fields, string $name): array
    {
        $fields['names'] = ['name' => $name, 'nameLanguage' => ''];
        $fields['brand'] = ManufacturerFixture::MANUFACTURER_TREFL;
        $fields['piecesCount'] = '1000';
        assert(is_string($fields['puzzleId']));

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private function openedForm(KernelBrowser $browser): array
    {
        return $this->formValues($browser, self::URL);
    }

    /**
     * @return array<string, mixed>
     */
    private function formValues(KernelBrowser $browser, string $url): array
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $values = $crawler->filter('form[data-testid="add-catalogue-puzzle"]')->form()->getPhpValues()['add_catalogue_puzzle_form'];
        self::assertIsArray($values);

        /** @var array<string, mixed> $values */
        return $values;
    }

    private function rowsOfPuzzle(Connection $database, string $table, string $puzzleId): int
    {
        $count = $database->fetchOne("SELECT COUNT(*) FROM {$table} WHERE puzzle_id = :id", ['id' => $puzzleId]);
        self::assertIsInt($count);

        return $count;
    }

    private function signedInAdmin(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        return $browser;
    }

    private function photo(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'add_puzzle_') . '.jpg';
        $image = imagecreatetruecolor(40, 20);
        assert($image !== false);
        imagejpeg($image, $path);

        return new UploadedFile($path, 'box.jpg', 'image/jpeg', null, true);
    }
}
