<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlyAPuzzle;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoUrls;
use SpeedPuzzling\Web\Services\Unlisted\OnlyAPuzzlePage;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\MessageHandler\DataImport\UnlistedScenario;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * "Only a puzzle" (docs/features/data-import/unlisted-puzzles.md "Added by hand"): from the ⋯ beside "Add..." through the
 * search to a puzzle only its player sees, or to one for everybody. Every puzzle here is made up.
 */
final class OnlyAPuzzlePagesTest extends WebTestCase
{
    use UnlistedScenario;

    private const string SEARCH = '/en/only-a-puzzle';
    private const string NEW = '/en/only-a-puzzle/new';
    private const string ONLY_ME = self::NEW . '?who=' . OnlyAPuzzlePage::ONLY_ME;

    private const string OFFER = self::SEARCH . '?for=' . OnlyAPuzzlePage::OFFER;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheListBesideAddLeadsToEveryOtherWayOfAdding(): void
    {
        TestingLogin::asPlayer($this->browser, $this->seedPairingPlayer('alone-list')->id->toString());
        $lines = $this->browser->request('GET', '/en/puzzle-add')->filter('.page-head .action-list .dropdown-item');

        self::assertSame(
            ['Only a puzzle', 'Stopwatch', 'Offer a puzzle', 'Scan several puzzles', 'Many results at once', 'An event'],
            $lines->each(static fn (Crawler $line): string => trim((string) $line->filter('.action-list-words')->getNode(0)?->firstChild?->textContent)),
        );
        self::assertSame(self::SEARCH, $lines->first()->attr('href'));

        foreach ($lines->each(static fn (Crawler $line): string => (string) $line->attr('href')) as $address) {
            $this->browser->request('GET', $address);
            self::assertResponseIsSuccessful($address);
        }
    }

    public function testTheSearchShowsWhatIsThereAndTheNameNeverStandsInAnAddress(): void
    {
        $brand = $this->seedBrand('Zqalone');
        $puzzleId = $this->seedCataloguePuzzle('Zq Alone Lighthouse', 500, $brand);
        TestingLogin::asPlayer($this->browser, $this->seedPairingPlayer('alone-search')->id->toString());

        $crawler = $this->browser->request('GET', self::SEARCH);
        self::assertResponseIsSuccessful();
        self::assertPrivate($this->browser);
        self::assertCount(0, $crawler->filter('[data-testid="only-a-puzzle-new"]'), 'The search comes first');
        $token = (string) $crawler->filter('main input[name="_token"], [data-testid="only-a-puzzle-page"] input[name="_token"]')->first()->attr('value');

        // Found: a tap opens the page of the puzzle, and a new one is still possible
        $crawler = $this->browser->request('POST', self::SEARCH, ['_token' => $token, 'search' => 'Alone Lighthouse']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($puzzleId, (string) $crawler->filter('[data-testid="only-a-puzzle-found"] a')->first()->attr('href'));
        $new = $crawler->filter('[data-testid="only-a-puzzle-new"]');
        self::assertStringContainsString('None of these, add it as new', $new->text());
        self::assertStringContainsString('Alone Lighthouse', $new->text());
        self::assertSame(self::NEW, $new->attr('href'), 'What was typed may be the name of a private puzzle');

        // The name came along all the same
        $crawler = $this->browser->request('GET', self::NEW);
        self::assertSame('Alone Lighthouse', $crawler->filter('input[name="own_puzzle[name]"]')->attr('value'));

        // Nothing found, too short, a forged form
        $crawler = $this->browser->request('POST', self::SEARCH, ['_token' => $token, 'search' => 'Zq Nowhere At All Xylo']);
        self::assertCount(1, $crawler->filter('[data-testid="only-a-puzzle-nothing"]'));
        self::assertStringContainsString('Add it as new', $crawler->filter('[data-testid="only-a-puzzle-new"]')->text());
        self::assertCount(0, $this->browser->request('POST', self::SEARCH, ['_token' => $token, 'search' => ' '])->filter('[data-testid="only-a-puzzle-new"]'));
        $this->browser->request('POST', self::SEARCH, ['_token' => 'wrong', 'search' => 'Lighthouse']);
        self::assertResponseStatusCodeSame(403);

        // From "Unlisted puzzles" the search leads to the form with "Only me"
        $button = $this->browser->request('GET', '/en/unlisted-puzzles')->filter('[data-testid="unlisted-empty"] a');
        self::assertSame(self::SEARCH . '?who=me', $button->attr('href'));
        $form = $this->browser->request('GET', self::SEARCH . '?who=me')->filter('[data-testid="only-a-puzzle-page"] form');
        self::assertSame(self::SEARCH . '?who=me', $form->attr('action'));
        $crawler = $this->browser->request('POST', self::SEARCH . '?who=me', ['_token' => $token, 'search' => 'Zq Nowhere At All Xylo']);
        self::assertSame(self::ONLY_ME, $crawler->filter('[data-testid="only-a-puzzle-new"]')->attr('href'));

        // A new start does not remember the last one
        $this->browser->request('GET', self::SEARCH);
        self::assertSame('', (string) $this->browser->request('GET', self::NEW)->filter('input[name="own_puzzle[name]"]')->attr('value'));
    }

    public function testOnlyMeNeedsANameAloneAndNobodyElseEverSeesIt(): void
    {
        $owner = $this->seedPairingPlayer('alone-owner')->id->toString();
        $other = $this->seedPairingPlayer('alone-other')->id->toString();
        TestingLogin::asPlayer($this->browser, $owner);

        $crawler = $this->browser->request('GET', self::ONLY_ME);
        self::assertResponseIsSuccessful();
        self::assertPrivate($this->browser);
        self::assertSame('me', $crawler->filter('input[name="who"][checked]')->attr('value'));
        self::assertNull($crawler->filter('[data-who="me"]')->attr('hidden'));
        self::assertNotNull($crawler->filter('[data-who="everybody"]')->attr('hidden'));
        $fields = $this->fieldsOf($crawler, 'only-a-puzzle-own-form');

        // A photo too large for the server arrives without any field: it is still this form that comes back
        $crawler = $this->browser->request('POST', self::ONLY_ME, server: ['CONTENT_LENGTH' => '200000000']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('me', $crawler->filter('input[name="who"][checked]')->attr('value'));
        self::assertNotNull($crawler->filter('[data-who="everybody"]')->attr('hidden'));

        // No name: refused, and nothing is lost
        $crawler = $this->browser->request('POST', self::ONLY_ME, [...$fields, 'own_puzzle' => ['name' => ' ', 'brand' => 'Zq Made By Me']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Zq Made By Me', $crawler->filter('input[name="own_puzzle[brand]"]')->attr('value'));
        self::assertCount(1, $crawler->filter('input[name="own_puzzle[name]"].is-invalid'));

        $this->browser->request('POST', self::ONLY_ME, [...$fields, 'own_puzzle' => ['name' => 'Zq Alone Wedding']], ['own_puzzle' => ['photo' => self::photo()]]);
        self::assertResponseRedirects('/en/unlisted-puzzles');
        $id = $fields['new_puzzle_id'];

        // The list: it stands there, once with "Saved just now", with its picture and the way to the database
        $crawler = $this->browser->request('GET', '/en/unlisted-puzzles');
        $row = $crawler->filter('#unlisted-puzzle-' . $id);
        self::assertCount(1, $row->filter('[data-testid="unlisted-just-saved"]'));
        $picture = (string) $row->filter('[data-testid="unlisted-puzzle-picture"]')->attr('src');
        self::assertStringContainsString(CopyPhotoLimits::directoryOf($owner), $picture);
        self::assertStringContainsString('X-Amz-Signature=', $picture);
        self::assertStringContainsString('Add to the puzzle database', $row->text());
        self::assertCount(0, $crawler->filter('a[href="/en/import"]')->reduce(static fn (Crawler $link): bool => str_contains((string) $link->ancestors()->first()->attr('class'), 'crumb')), 'No "Your imports" above it without an import');
        self::assertCount(0, $this->browser->request('GET', '/en/unlisted-puzzles')->filter('[data-testid="unlisted-just-saved"]'), 'Said once');

        // Its page: added by hand, can be matched and added to the database, holds no result
        $crawler = $this->browser->request('GET', '/en/unlisted-puzzles/' . $id);
        self::assertStringContainsString('Added by you on', $crawler->filter('[data-testid="unlisted-source"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="unlisted-pair"]'));
        self::assertCount(1, $crawler->filter('[data-testid="unlisted-add-to-catalogue"]'));
        self::assertCount(1, $crawler->filter('[data-testid="unlisted-puzzle-picture"]'));

        // The same puzzle once more: the one that is there
        $fields = $this->fieldsOf($this->browser->request('GET', self::ONLY_ME), 'only-a-puzzle-own-form');
        $this->browser->request('POST', self::ONLY_ME, [...$fields, 'own_puzzle' => ['name' => 'zq alone wedding']]);
        self::assertResponseRedirects('/en/unlisted-puzzles/' . $id);

        // Its address: only its player gets one, whoever asks - and only in their own directory. Good for 15 minutes, as a copy's photos
        $path = $this->database->fetchOne('SELECT picture_path FROM unlisted_puzzle WHERE id = :id', ['id' => $id]);
        self::assertIsString($path);
        self::assertStringContainsString('X-Amz-Expires=' . CopyPhotoUrls::URL_SECONDS, $picture);

        // A code on it, as a spreadsheet may bring one: a scan of it by anybody else finds and suggests nothing of it
        $this->database->executeStatement('UPDATE unlisted_puzzle SET eans = :eans WHERE id = :id', ['eans' => '["4005556999972"]', 'id' => $id]);

        // Another player and a guest: "not found", and nothing anywhere names it
        foreach ([$other, null] as $viewer) {
            $this->browser->getCookieJar()->clear();

            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            foreach (['', '/remove', '/add-to-catalogue'] as $page) {
                $this->browser->request('GET', '/en/unlisted-puzzles/' . $id . $page);
                self::assertResponseStatusCodeSame(404);
            }

            foreach (['/en/player-profile/' . $owner, '/en/puzzle-library/' . $owner, '/en/puzzle?search=Alone', '/en/recent-activity', '/en/puzzle-by-ean-search/4005556999972'] as $page) {
                $this->browser->request('GET', $page);
                $content = (string) $this->browser->getResponse()->getContent();
                self::assertStringNotContainsString('Zq Alone Wedding', $content, $page);
                self::assertStringNotContainsString(basename($path, '.jpg'), $content, $page);
                self::assertStringNotContainsString(CopyPhotoLimits::STORAGE_PREFIX, $content, $page);
            }
        }

        // A guest signs in first
        $this->browser->request('GET', self::NEW);
        self::assertResponseRedirects();
    }

    /**
     * Back from a found puzzle: the browser asks for the page anew and hands over what the page said about itself (kept_rows.js)
     */
    public function testBackFromAFoundPuzzleShowsTheSameSearchAgain(): void
    {
        $known = $this->seedCataloguePuzzle('Zq Again & "Harbour" é', 500);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $this->browser->request('GET', self::OFFER)->filter('[data-testid="only-a-puzzle-page"]');
        self::assertNull($page->attr('data-kept-rows'), 'Nothing was searched for yet');
        $token = (string) $page->filter('input[name="_token"]')->attr('value');
        $said = $this->browser->request('POST', self::OFFER, ['_token' => $token, 'search' => ' Zq Again & "Harbour" é '])->filter('[data-testid="only-a-puzzle-page"]')->attr('data-kept-rows');
        self::assertNotNull($said);

        // Meanwhile a search was started anew somewhere else
        $this->browser->request('GET', self::SEARCH);

        $crawler = $this->browser->request('GET', self::OFFER, server: ['HTTP_X_KEPT_ROWS' => rawurlencode('[' . $said . ']')]);
        self::assertResponseIsSuccessful();
        self::assertPrivate($this->browser);
        $search = $crawler->filter('[data-testid="only-a-puzzle-search"]');
        self::assertSame('Zq Again & "Harbour" é', $search->attr('value'));
        self::assertNull($search->attr('autofocus'), 'No keyboard over the list');
        self::assertSame('/en/sell-swap/' . $known . '/add', $crawler->filter('[data-testid="only-a-puzzle-found"] a.puzzle-row-name')->attr('href'));
        self::assertSame($said, $crawler->filter('[data-testid="only-a-puzzle-page"]')->attr('data-kept-rows'), 'And once more');

        // "None of these, add it as new" knows the name again
        self::assertSame('Zq Again & "Harbour" é', $this->browser->request('GET', self::NEW . '?for=offer')->filter('input[name="catalogue[name]"]')->attr('value'));

        // What another list keeps is not a search
        foreach (['[{"of":"only-a-puzzle","search":["Zq"]}]', '[{"of":"players","search":"Zq Again"}]', '{'] as $other) {
            $crawler = $this->browser->request('GET', self::OFFER, server: ['HTTP_X_KEPT_ROWS' => rawurlencode($other)]);
            self::assertResponseIsSuccessful();
            self::assertSame('', (string) $crawler->filter('[data-testid="only-a-puzzle-search"]')->attr('value'), $other);
        }
    }

    public function testAfterTenFoundPuzzlesTheWayToANewOneIsNear(): void
    {
        TestingLogin::asPlayer($this->browser, $this->seedPairingPlayer('alone-many')->id->toString());
        $token = (string) $this->browser->request('GET', self::SEARCH)->filter('[data-testid="only-a-puzzle-page"] input[name="_token"]')->attr('value');

        foreach (range(1, 12) as $number) {
            $this->seedCataloguePuzzle('Zq Many Lantern ' . $number, 500);
        }

        // Two or fewer more are no reason to fold anything
        $crawler = $this->browser->request('POST', self::SEARCH, ['_token' => $token, 'search' => 'Zq Many Lantern']);
        self::assertCount(12, $crawler->filter('[data-testid="only-a-puzzle-found"] > li'));
        self::assertCount(0, $crawler->filter('[data-testid="only-a-puzzle-found-rest"]'));

        $this->seedCataloguePuzzle('Zq Many Lantern 13', 500);
        $crawler = $this->browser->request('POST', self::SEARCH, ['_token' => $token, 'search' => 'Zq Many Lantern']);
        self::assertCount(10, $crawler->filter('[data-testid="only-a-puzzle-found"] > li'));
        self::assertCount(3, $crawler->filter('details:not([open]) [data-testid="only-a-puzzle-found-rest"] > li'));
        self::assertCount(1, $crawler->filter('[data-testid="only-a-puzzle-page"] > [data-testid="only-a-puzzle-new"]'));
        self::assertStringContainsString('Show 3 more', $crawler->filter('details summary')->text());
    }

    /**
     * "Offer a puzzle": the same search leads to the offer of the puzzle, and one that is not there is added for everybody first
     */
    public function testAnOfferStartsWithTheSearchAndNeverWithAPrivatePuzzle(): void
    {
        $known = $this->seedCataloguePuzzle('Zq Offered Lagoon', 500, $this->seedBrand('Zqoffered'));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', self::OFFER);
        self::assertSame('Offer a puzzle', $crawler->filter('h1')->text());
        $form = $crawler->filter('[data-testid="only-a-puzzle-page"] form');
        self::assertSame(self::OFFER, $form->attr('action'));
        $token = (string) $form->filter('input[name="_token"]')->attr('value');

        $crawler = $this->browser->request('POST', self::OFFER, ['_token' => $token, 'search' => 'Zq Offered Lagoon']);
        self::assertSame('/en/sell-swap/' . $known . '/add', $crawler->filter('[data-testid="only-a-puzzle-found"] a.puzzle-row-name')->first()->attr('href'));
        self::assertSame(self::NEW . '?for=offer', $crawler->filter('[data-testid="only-a-puzzle-new"]')->attr('href'));

        // A new one: nobody is asked who can see it, also not by an address that says so
        foreach ([self::NEW . '?for=offer', self::NEW . '?who=me&for=offer'] as $address) {
            $crawler = $this->browser->request('GET', $address);
            self::assertSame('Offer a puzzle', $crawler->filter('h1')->text());
            self::assertCount(0, $crawler->filter('input[name="who"], [data-testid="only-a-puzzle-own-form"]'));
            self::assertNull($crawler->filter('[data-who="everybody"]')->attr('hidden'));
        }

        // The one that is there after all is offered too, not only shown
        $fields = [...$this->fieldsOf($crawler, 'only-a-puzzle-everybodys-form'), 'catalogue' => ['name' => 'Zq Offered Lagoon', 'brand' => 'Zqoffered', 'piecesCount' => '500', 'ean' => '']];
        $action = (string) $crawler->filter('[data-testid="only-a-puzzle-everybodys-form"]')->attr('action');
        $crawler = $this->browser->request('POST', $action, $fields, ['catalogue' => ['photo' => self::photo()]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('/en/sell-swap/' . $known . '/add', $crawler->filter('[data-testid="only-a-puzzle-already-there"] a.puzzle-row-name')->attr('href'));

        // Saved: straight on to the offer of the new puzzle
        $this->browser->request('POST', $action, [...$fields, 'catalogue' => [...$fields['catalogue'], 'name' => 'Zq Offered Meadow']], ['catalogue' => ['photo' => self::photo()]]);
        self::assertResponseRedirects('/en/sell-swap/' . $fields['new_puzzle_id'] . '/add');
        $crawler = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Zq Offered Meadow', $crawler->filter('main, body')->first()->text());
        self::assertCount(1, $crawler->filter('form[action="/en/sell-swap/' . $fields['new_puzzle_id'] . '/add"]'));
        self::assertStringContainsString('Zq Offered Meadow is in the puzzle database. Now your offer.', $crawler->filter('[data-flash="stays"]')->text());
        self::assertSame('/en/puzzle/' . $fields['new_puzzle_id'], $crawler->filter('form[action="/en/sell-swap/' . $fields['new_puzzle_id'] . '/add"]')->selectLink('Cancel')->attr('href'), 'No offer after all: the puzzle is there');

        foreach (['cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            foreach (['/only-a-puzzle?for=offer', '/only-a-puzzle/new?for=offer'] as $path) {
                $this->browser->request('GET', '/' . $locale . $path);
                self::assertResponseIsSuccessful($locale . $path);
                self::assertStringNotContainsString('only_a_puzzle.', (string) $this->browser->getResponse()->getContent(), $locale . $path);
                self::assertStringNotContainsString('Offer a puzzle', (string) $this->browser->getResponse()->getContent(), $locale . $path);
            }
        }

        // Without a membership: what members get, before anything is typed
        TestingLogin::asPlayer($this->browser, $this->seedPairingPlayer('alone-no-member')->id->toString());
        $crawler = $this->browser->request('GET', self::OFFER);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="offer-locked"]'));
        self::assertCount(0, $crawler->filter('[data-testid="only-a-puzzle-search"]'));
        $this->browser->request('POST', $action, $fields, ['catalogue' => ['photo' => self::photo()]]);
        self::assertResponseRedirects(self::OFFER);
    }

    /**
     * The usual way to "Only me", because "Everybody" is chosen first: the photo was picked, even sent and refused, for everybody.
     * The answer at the last save decides, and no copy of it stays where others could get it
     */
    public function testAPhotoPickedForEverybodyIsPrivateOnceItIsSavedForMe(): void
    {
        $player = $this->seedPairingPlayer('alone-changed')->id->toString();
        TestingLogin::asPlayer($this->browser, $player);
        $before = $this->storedFiles();

        $fields = [...$this->fieldsOf($this->browser->request('GET', self::NEW), 'only-a-puzzle-everybodys-form'), 'catalogue' => ['name' => '', 'brand' => 'Zqchanged', 'piecesCount' => '500', 'ean' => '']];
        $crawler = $this->browser->request('POST', self::NEW, $fields, ['catalogue' => ['photo' => self::photo()]]);
        self::assertResponseStatusCodeSame(422);
        $token = (string) $crawler->filter('[data-testid="only-a-puzzle-everybodys-form"] input[name="photo_stash[photo]"]')->attr('value');
        self::assertNotSame('', $token);
        self::assertNotSame([], array_diff($this->storedFiles(), $before), 'The photo of the refused form is kept where this test looks');

        // "Only me" now: the page's script takes the kept photo along as its token
        $mine = $this->fieldsOf($crawler, 'only-a-puzzle-own-form');
        $this->browser->request('POST', self::ONLY_ME, [...$mine, 'photo_stash' => ['photo' => $token], 'own_puzzle' => ['name' => 'Zq Changed Mind', 'brand' => 'Zqchanged', 'piecesCount' => '500']]);
        self::assertResponseRedirects('/en/unlisted-puzzles');

        $picture = $this->database->fetchOne('SELECT picture_path FROM unlisted_puzzle WHERE id = :id', ['id' => $mine['new_puzzle_id']]);
        self::assertIsString($picture);
        $private = CopyPhotoLimits::directoryOf($player);
        self::assertNotSame('', $private);
        self::assertStringStartsWith($private, $picture);
        $left = array_diff($this->storedFiles(), $before);
        self::assertContains($picture, $left);
        self::assertSame([], array_values(array_filter($left, static fn (string $file): bool => str_starts_with($file, $private) === false)), 'Nothing outside the private directory: no public photo, no smaller size of one, nothing kept of the refused form');
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM puzzle WHERE added_by_user_id = :player', ['player' => $player]));
    }

    /**
     * The private picture is offered as the photo of the box - it becomes public only by its player's own tick
     */
    public function testThePrivatePictureIsOfferedForTheDatabaseAndNeverPublicByItself(): void
    {
        $this->seedBrand('Zqoffer');
        TestingLogin::asPlayer($this->browser, $this->seedPairingPlayer('alone-offer')->id->toString());
        $ids = [];

        foreach (['Zq Offer Orchid' => self::photo(), 'Zq Offer Plain' => null] as $name => $photo) {
            $fields = $this->fieldsOf($this->browser->request('GET', self::ONLY_ME), 'only-a-puzzle-own-form');
            $this->browser->request('POST', self::ONLY_ME, [...$fields, 'own_puzzle' => ['name' => $name, 'piecesCount' => '500', 'brand' => 'Zqoffer']], $photo === null ? [] : ['own_puzzle' => ['photo' => $photo]]);
            $ids[$name] = $fields['new_puzzle_id'];
        }

        // Without a picture nothing is offered
        self::assertCount(0, $this->browser->request('GET', '/en/unlisted-puzzles/' . $ids['Zq Offer Plain'] . '/add-to-catalogue')->filter('[data-testid="catalogue-own-picture"]'));

        $address = '/en/unlisted-puzzles/' . $ids['Zq Offer Orchid'] . '/add-to-catalogue';
        $crawler = $this->browser->request('GET', $address);
        self::assertStringContainsString('X-Amz-Signature=', (string) $crawler->filter('[data-testid="catalogue-own-picture"] img')->attr('src'));
        self::assertCount(1, $crawler->filter('input[name="catalogue[useOwnPicture]"]'));
        self::assertCount(0, $crawler->filter('input[name="catalogue[useOwnPicture]"][checked]'), 'Never ticked for them');
        // Needed, but the browser must not stop a form that has the tick alone. No result of it that could move
        self::assertCount(1, $crawler->filter('input[name="catalogue[photo]"][aria-required="true"]:not([required])'));
        self::assertCount(0, $crawler->filter('[data-testid="catalogue-what-happens"]'));
        $fields = [...$this->fieldsOf($crawler, 'catalogue-form'), 'catalogue' => ['name' => 'Zq Offer Orchid', 'brand' => 'Zqoffer', 'piecesCount' => '500', 'ean' => '', 'brandCode' => '']];

        // Not ticked, no photo: refused, no puzzle, nothing public
        $crawler = $this->browser->request('POST', $address, $fields);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Add a photo of the box or use your picture.', $crawler->filter('[data-testid="catalogue-form"]')->text());

        // Both (a browser without scripts): it asks which one, and keeps the photo
        $crawler = $this->browser->request('POST', $address, [...$fields, 'catalogue' => [...$fields['catalogue'], 'useOwnPicture' => '1']], ['catalogue' => ['photo' => self::photo()]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Only one of them can be the photo of the box.', $crawler->filter('[data-testid="catalogue-own-picture"]')->text());
        self::assertNotSame('', (string) $crawler->filter('input[name="photo_stash[photo]"]')->attr('value'));
        self::assertFalse($this->puzzle($fields['new_puzzle_id']));

        // Ticked: the picture is the photo of the new puzzle, a file of its own
        $this->browser->request('POST', $address, [...$fields, 'catalogue' => [...$fields['catalogue'], 'useOwnPicture' => '1']]);
        self::assertResponseRedirects();
        $image = $this->database->fetchOne('SELECT image FROM puzzle WHERE id = :id', ['id' => $fields['new_puzzle_id']]);
        self::assertIsString($image);
        self::assertStringStartsNotWith(CopyPhotoLimits::STORAGE_PREFIX, $image);
        $storage = self::getContainer()->get(Filesystem::class);
        self::assertTrue($storage->fileExists($image));
        // Matched now: the private one waits with the Undo, then it is deleted (AddUnlistedPuzzleHandlerTest)
        self::assertSame($fields['new_puzzle_id'], $this->database->fetchOne('SELECT paired_puzzle_id FROM unlisted_puzzle WHERE id = :id', ['id' => $ids['Zq Offer Orchid']]));
    }

    public function testEverybodyIsANewPuzzleOfTheDatabaseAndASimilarOneIsShownFirst(): void
    {
        $brand = $this->seedBrand('Zqcrowd');
        $known = $this->seedCataloguePuzzle('Zq Crowd Orchard', 1000, $brand);
        $player = $this->seedPairingPlayer('alone-everybody')->id->toString();
        TestingLogin::asPlayer($this->browser, $player);

        // Everybody stands first and is chosen, also for an answer nobody knows: Only me is the rare one
        foreach ([self::NEW, self::NEW . '?who=somebody'] as $address) {
            $crawler = $this->browser->request('GET', $address);
            self::assertSame(['everybody', 'me'], $crawler->filter('input[name="who"]')->each(static fn (Crawler $choice): string => (string) $choice->attr('value')));
            self::assertSame('everybody', $crawler->filter('input[name="who"][checked]')->attr('value'), $address);
            self::assertNull($crawler->filter('[data-who="everybody"]')->attr('hidden'));
            self::assertNotNull($crawler->filter('[data-who="me"]')->attr('hidden'));
        }

        self::assertSame(self::ONLY_ME, $crawler->filter('[data-testid="only-a-puzzle-own-form"]')->attr('action'));
        self::assertSame('Everybody will see this photo.', $crawler->filter('[data-who="everybody"] .file-drop-hint')->text());
        self::assertSame('Only you will see it.', $crawler->filter('[data-who="me"] .file-drop-hint')->text());
        self::assertCount(0, $crawler->filter('input[name="catalogue[brandCode]"]'));
        $fields = [...$this->fieldsOf($crawler, 'only-a-puzzle-everybodys-form'), 'catalogue' => ['name' => 'Zq Crowd Orchard', 'brand' => 'Zqcrowd', 'piecesCount' => '1000', 'ean' => '']];
        $id = $fields['new_puzzle_id'];

        // Never without a photo of the box
        $this->browser->request('POST', self::NEW, $fields);
        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->puzzle($id));

        // It is there already: shown once. The photo is kept, so the second try needs no new one
        $crawler = $this->browser->request('POST', self::NEW, $fields, ['catalogue' => ['photo' => self::photo()]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($known, $crawler->filter('[data-testid="only-a-puzzle-already-there"]')->html());
        self::assertStringContainsString('None of them? Press “Add to the puzzle database” again.', $crawler->filter('[data-testid="only-a-puzzle-already-there"]')->text());
        // The kept photo is sent as a token: the browser would stop the form over the empty input
        self::assertCount(0, $crawler->filter('input[name="catalogue[photo]"][required]'));
        self::assertFalse($this->puzzle($id));

        $token = (string) $crawler->filter('[data-testid="only-a-puzzle-everybodys-form"] input[name="photo_stash[photo]"]')->attr('value');
        self::assertNotSame('', $token);
        self::assertSame($known, $crawler->filter('[data-testid="only-a-puzzle-everybodys-form"] input[name="looked_at"]')->attr('value'));
        $again = [...$fields, 'looked_at' => $known, 'photo_stash' => ['photo' => $token]];
        $this->browser->request('POST', self::NEW, $again);
        self::assertResponseRedirects('/en/puzzle/' . $id);
        self::assertSame(['name' => 'Zq Crowd Orchard', 'pieces_count' => 1000, 'approved' => false, 'player_id' => $player], $this->puzzle($id));
        self::assertStringContainsString('Everybody sees your new puzzle now. A moderator will check it.', $this->browser->followRedirect()->filter('[data-flash="info"]')->text());

        // Sent twice: one puzzle. No result, no collection, nothing unlisted
        $this->browser->request('POST', self::NEW, $again, ['catalogue' => ['photo' => self::photo()]]);
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM puzzle WHERE added_by_user_id = :player', ['player' => $player]));
        self::assertSame(0, $this->database->fetchOne('SELECT (SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :player) + (SELECT COUNT(*) FROM collection_item WHERE player_id = :player) + (SELECT COUNT(*) FROM unlisted_puzzle WHERE player_id = :player)', ['player' => $player]));

        // Somebody else's puzzle id is user input: refused, and the form gets a fresh one
        $crawler = $this->browser->request('POST', self::NEW, [...$fields, 'new_puzzle_id' => $known, 'catalogue' => ['name' => 'Zq Crowd Meadow', 'brand' => 'Zqcrowd', 'piecesCount' => '500', 'ean' => '']], ['catalogue' => ['photo' => self::photo()]]);
        self::assertResponseStatusCodeSame(422);
        self::assertNotSame($known, $this->fieldsOf($crawler, 'only-a-puzzle-everybodys-form')['new_puzzle_id']);
    }

    public function testThePagesRenderInEveryLanguage(): void
    {
        $owner = $this->seedPairingPlayer('alone-locales')->id->toString();
        TestingLogin::asPlayer($this->browser, $owner);
        $fields = $this->fieldsOf($this->browser->request('GET', self::ONLY_ME), 'only-a-puzzle-own-form');
        $this->browser->request('POST', self::ONLY_ME, [...$fields, 'own_puzzle' => ['name' => 'Zq Alone Locale']]);
        self::assertResponseRedirects('/en/unlisted-puzzles');

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            foreach (['/only-a-puzzle', '/only-a-puzzle/new', '/only-a-puzzle/new?who=me', '/unlisted-puzzles', '/unlisted-puzzles/' . $fields['new_puzzle_id']] as $path) {
                $this->browser->request('GET', '/' . $locale . $path);
                self::assertResponseIsSuccessful($locale . $path);
                $page = (string) $this->browser->getResponse()->getContent();

                foreach (['only_a_puzzle.', 'unlisted_puzzles.', 'puzzle_add.more'] as $key) {
                    self::assertStringNotContainsString($key, $page, $locale . $path);
                }
            }
        }
    }

    /**
     * @return array{_token: string, new_puzzle_id: string, ...<string, string>}
     */
    private function fieldsOf(Crawler $crawler, string $form): array
    {
        $fields = [];

        foreach ($crawler->filter('[data-testid="' . $form . '"] input[type="hidden"]')->each(static fn (Crawler $input): array => [(string) $input->attr('name'), (string) $input->attr('value')]) as [$name, $value]) {
            $fields[$name] = $value;
        }

        self::assertArrayHasKey('_token', $fields);
        self::assertArrayHasKey('new_puzzle_id', $fields);
        self::assertTrue(Uuid::isValid($fields['new_puzzle_id']));

        return $fields;
    }

    /**
     * @return false|array<string, mixed>
     */
    private function puzzle(string $id): false|array
    {
        return $this->database->fetchAssociative('SELECT name, pieces_count, approved, added_by_user_id AS player_id FROM puzzle WHERE id = :id', ['id' => $id]);
    }

    /**
     * @return list<string>
     */
    private function storedFiles(): array
    {
        $files = [];

        foreach (self::getContainer()->get(Filesystem::class)->listContents('', true) as $item) {
            if ($item->isFile()) {
                $files[] = $item->path();
            }
        }

        return $files;
    }

    private static function photo(): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'only-a-puzzle');
        file_put_contents($path, ExifPhotos::png(900, 600, ExifPhotos::iphoneExif()));

        return new UploadedFile($path, 'picture.png', test: true);
    }

    private static function assertPrivate(KernelBrowser $browser): void
    {
        self::assertStringContainsString('noindex', (string) $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }
}
