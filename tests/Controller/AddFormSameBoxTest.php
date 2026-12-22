<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "It comes in one box with …" of a new puzzle and "Add the next puzzle" (docs/features/multi-box/README.md). The result
 * is saved whatever happens to the box.
 */
final class AddFormSameBoxTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string EAN = '4005556174904';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testANewPuzzleOfABoxIsSuggestedAndTheNextOneFollows(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->known(PuzzleFixture::PUZZLE_500_01);

        $first = $this->add($browser, '/en/puzzle-add', 'Harbour at Dusk', ['same_box' => '1']);
        self::assertSame([[PuzzleFixture::PUZZLE_500_01, $first]], $this->suggested());

        $next = $browser->followRedirect()->filter('[data-testid="box-add-next"] a');
        self::assertCount(1, $next);
        self::assertSame('/en/puzzle-add?box_with=' . $first, $next->attr('href'));

        $form = $browser->request('GET', (string) $next->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertSame(ManufacturerFixture::MANUFACTURER_RAVENSBURGER, $form->filter('[name="puzzle_add_form[brand]"]')->attr('value'));
        self::assertSame('500', $form->filter('[name="puzzle_add_form[puzzlePiecesCount]"]')->attr('value'));
        self::assertSame(self::EAN, $form->filter('[name="puzzle_add_form[puzzleEans][0]"]')->attr('value'));
        self::assertNotNull($form->filter('#same_box')->attr('checked'));
        self::assertNull($form->filter('#same_box')->attr('disabled'));
        self::assertSame('It comes in one box with Harbour at Dusk', trim($form->filter('label[for="same_box"]')->text()));

        // The next one joins the card of the first
        $second = $this->add($browser, '/en/puzzle-add?box_with=' . $first, 'Harbour at Dawn', ['same_box' => '1', 'box_with' => $first]);
        $together = [PuzzleFixture::PUZZLE_500_01, $first, $second];
        sort($together);
        self::assertSame([$together], $this->suggested());
    }

    public function testANewPuzzleOfAKnownBoxIsSuggestedForIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->known(PuzzleFixture::PUZZLE_500_01);
        $this->known(PuzzleFixture::PUZZLE_500_02);
        PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02], eans: [self::EAN]);

        $new = $this->add($browser, '/en/puzzle-add', 'Harbour at Dusk', ['same_box' => '1']);

        self::assertCount(1, $this->suggested());
        self::assertContains($new, $this->suggested()[0]);
    }

    public function testABarcodeOfSeparateBoxesSuggestsNobodyAgain(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->known(PuzzleFixture::PUZZLE_500_01);
        $this->known(PuzzleFixture::PUZZLE_500_02);
        $database = self::getContainer()->get(Connection::class);
        $id = Uuid::uuid7()->toString();
        $database->executeStatement('INSERT INTO puzzle_box_separation (id, decided_at, decided_by_id) VALUES (:id, ' . TestClock::SQL_NOW . ', :id)', ['id' => $id]);

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02] as $puzzleId) {
            $database->executeStatement('INSERT INTO puzzle_box_separation_item (id, separation_id, puzzle_id) VALUES (:id, :separation, :puzzle)', ['id' => Uuid::uuid7()->toString(), 'separation' => $id, 'puzzle' => $puzzleId]);
        }

        // "2 of 4" in the name shows the line; which of the separate boxes it is, the code does not say
        $new = $this->add($browser, '/en/puzzle-add', 'Cats 2 of 4', ['same_box' => '1']);
        self::assertSame([], $this->suggested());
        self::assertCount(1, $browser->followRedirect()->filter('[data-testid="box-add-next"]'), 'the next one of the box can still follow');

        // A puzzle with several codes: one may be its own, so none is filled in for the next
        $database->executeStatement("UPDATE puzzle SET ean = :eans WHERE id = :id", ['eans' => self::EAN . ', 5900511505054', 'id' => $new]);
        $form = $browser->request('GET', '/en/puzzle-add?box_with=' . $new);
        self::assertSame('', (string) $form->filter('[name="puzzle_add_form[puzzleEans][0]"]')->attr('value'));
    }

    public function testNothingIsSuggestedUnasked(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->known(PuzzleFixture::PUZZLE_500_01);

        $this->add($browser, '/en/puzzle-add', 'Harbour at Dusk', []);
        self::assertSame([], $this->suggested());
        self::assertCount(0, $browser->followRedirect()->filter('[data-testid="box-add-next"]'));
    }

    public function testAnythingSentInItsPlaceNeverRefusesTheResult(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE puzzle SET approved = false, added_by_user_id = :admin, hide_until = '2199-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_1000_01, 'admin' => PlayerFixture::PLAYER_ADMIN]);

        foreach ([['x'], 'nonsense', '018d0003-0000-0000-0000-00000000dead', PuzzleFixture::PUZZLE_1000_01] as $with) {
            $this->add($browser, '/en/puzzle-add', 'Harbour at Dusk', ['same_box' => '1', 'box_with' => $with], ean: '');
        }

        self::assertSame([], $this->suggested());
        $secret = $browser->request('GET', '/en/puzzle-add?box_with=' . PuzzleFixture::PUZZLE_1000_01);
        self::assertResponseIsSuccessful();
        self::assertSame('', (string) $secret->filter('[name="puzzle_add_form[brand]"]')->attr('value'));
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_1000_01, $secret->filter('form[name="puzzle_add_form"]')->html());
    }

    public function testARefusedSaveKeepsTheAnswer(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->post($browser, '/en/puzzle-add', 'Harbour at Dusk', ['same_box' => '1'], self::EAN, pieces: '')[1];

        self::assertResponseStatusCodeSame(422);
        self::assertNotNull($crawler->filter('#same_box')->attr('checked'));
        self::assertNull($crawler->filter('#same_box')->attr('disabled'));
        self::assertSame('It comes in one box with other puzzles', trim($crawler->filter('label[for="same_box"]')->text()));
    }

    public function testSwitchedOffTheFormHasNoTraceOfIt(): void
    {
        $this->overrideFeatureFlagEnv('BOXES_IN_ADD_FORM', false);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->known(PuzzleFixture::PUZZLE_500_01);

        self::assertCount(0, $browser->request('GET', '/en/puzzle-add?box_with=' . PuzzleFixture::PUZZLE_500_01)->filter('#same_box'));
        $this->add($browser, '/en/puzzle-add', 'Harbour at Dusk', ['same_box' => '1']);
        self::assertSame([], $this->suggested());
    }

    private function known(string $puzzleId): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true, ean = :ean, search_codes = :codes WHERE id = :id',
            ['ean' => self::EAN, 'codes' => "\ne:" . self::EAN . "\n", 'id' => $puzzleId],
        );
    }

    /**
     * @param array<string, mixed> $extra
     * @return string The new puzzle's id
     */
    private function add(KernelBrowser $browser, string $url, string $name, array $extra, string $ean = self::EAN): string
    {
        [$ids] = $this->post($browser, $url, $name, $extra, $ean);
        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);

        return $ids['new_puzzle_id'];
    }

    /**
     * @param array<string, mixed> $extra
     * @return array{array{time_id: string, new_puzzle_id: string}, \Symfony\Component\DomCrawler\Crawler}
     */
    private function post(KernelBrowser $browser, string $url, string $name, array $extra, string $ean, string $pieces = '500'): array
    {
        $page = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $ids = [
            'time_id' => (string) $page->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => (string) $page->filter('input[name="new_puzzle_id"]')->attr('value'),
        ];
        $photo = tempnam(sys_get_temp_dir(), 'box-photo-');
        self::assertIsString($photo);
        copy(__DIR__ . '/../../public/apple-touch-icon.png', $photo);

        return [$ids, $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => [
                '_token' => (string) $page->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => $name,
                'puzzlePiecesCount' => $pieces,
                'puzzleEans' => [$ean],
                'timeHours' => '1', 'timeMinutes' => '7', 'timeSeconds' => '0',
                'finishedAt' => '12.07.2026',
                'competition' => '',
                'collection' => '__system_collection__',
            ],
            ...$ids,
            ...$extra,
        ], ['puzzle_add_form' => ['puzzlePhoto' => new UploadedFile($photo, 'box.png', 'image/png', null, true)]])];
    }

    /**
     * @return list<list<string>> The puzzles of every pending card, ordered
     */
    private function suggested(): array
    {
        /** @var list<string> $cards */
        $cards = self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT puzzle_ids::text FROM puzzle_box_suggestion ORDER BY id');

        return array_map(static function (string $ids): array {
            /** @var list<string> $list */
            $list = json_decode($ids, true, flags: JSON_THROW_ON_ERROR);
            sort($list);

            return $list;
        }, $cards);
    }
}
