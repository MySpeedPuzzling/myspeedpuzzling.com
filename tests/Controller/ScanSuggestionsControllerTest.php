<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Manufacturer;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestDouble\IcecatHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A missed scan's "Is it this one?" and Open Icecat fallback (docs/features/barcode-scanner/missed-scan-suggestions.md)
 * - the add form's three endpoints: the lookup's `suggestions`, the Icecat lookup and the link sent beside the save.
 */
final class ScanSuggestionsControllerTest extends WebTestCase
{
    // Trefl 10556 "Dogs in the garden" - the code carries the brand code
    private const string SCANNED = '5900511105568';
    private const string OTHER_EDITION_EAN = '5900511999990';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        IcecatHttpMock::reset();
    }

    public function testAMissedScanSuggestsThePuzzleWhoseBrandCodeTheCodeCarries(): void
    {
        $puzzle = $this->puzzle('Dogs in the garden', brandCode: '10556');

        $data = $this->lookup(self::SCANNED);

        self::assertSame([], $data['puzzles']);
        self::assertSame([ManufacturerFixture::MANUFACTURER_TREFL], array_column($data['brands'], 'id'));
        self::assertSame([$puzzle], array_column($data['suggestions'], 'id'));
        self::assertSame('brand_code', $data['suggestions'][0]['reason']);
        self::assertSame(ManufacturerFixture::MANUFACTURER_TREFL, $data['suggestions'][0]['brandId']);
        self::assertSame($puzzle, $data['suggestions'][0]['option']['value']);
        self::assertSame('10556', $data['suggestions'][0]['brandCode']);
    }

    public function testAPuzzleWithABarcodeOrAnotherCodeIsNotSuggested(): void
    {
        $this->puzzle('Dogs in the garden', brandCode: '10556', ean: self::OTHER_EDITION_EAN);
        $this->puzzle('Cats in the garden', brandCode: '10557');

        $data = $this->lookup(self::SCANNED);

        self::assertSame([], $data['suggestions']);
    }

    public function testAFoundCodeAnswersAsBefore(): void
    {
        $data = $this->json('GET', '/en/puzzle-by-ean-search/' . PuzzleFixture::EAN_PUZZLE_300);

        self::assertArrayNotHasKey('suggestions', $data);
        /** @var array{puzzles: list<array{id: string}>} $data */
        self::assertSame([PuzzleFixture::PUZZLE_300], array_column($data['puzzles'], 'id'));
    }

    public function testOpenIcecatIsForSignedInPlayersOnly(): void
    {
        $this->browser->request('GET', '/en/puzzle-by-ean-icecat/' . self::SCANNED);

        self::assertFalse($this->browser->getResponse()->isSuccessful());
        self::assertSame([], IcecatHttpMock::requests());
    }

    public function testOpenIcecatNamesTheProductAndTheCataloguePuzzlesThatAreIt(): void
    {
        // Another edition carries the brand code, another box of the same name and pieces has none
        $byCode = $this->puzzle('Psi na zahradě', brandCode: '10556', ean: self::OTHER_EDITION_EAN);
        $byName = $this->puzzle('Dogs in the Garden', pieces: 1000);
        $this->puzzle('Dogs in the Garden', pieces: 500);
        IcecatHttpMock::queue(IcecatHttpMock::product('Trefl', 'Dogs in the garden', 1000, '10556'));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $data = $this->json('GET', '/en/puzzle-by-ean-icecat/' . self::SCANNED);

        self::assertTrue($data['found'] ?? null);
        /** @var array{found: true, product: array<string, mixed>, brand: null|array{id: string, name: string}, candidates: list<array{id: string, reason: string}>} $data */
        self::assertSame(['brand' => 'Trefl', 'name' => 'Dogs in the garden', 'piecesCount' => 1000, 'brandCode' => '10556'], $data['product']);
        self::assertSame(ManufacturerFixture::MANUFACTURER_TREFL, $data['brand']['id'] ?? null);
        // The brand code first
        self::assertSame([$byCode, $byName], array_column($data['candidates'], 'id'));
        self::assertSame('icecat', $data['candidates'][0]['reason']);
        self::assertCount(1, IcecatHttpMock::requests());
        self::assertStringContainsString('GTIN=' . self::SCANNED, IcecatHttpMock::requests()[0]);
    }

    public function testNothingKnownIsFoundFalse(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $data = $this->json('GET', '/en/puzzle-by-ean-icecat/' . self::SCANNED);

        self::assertSame(['found' => false], $data);
    }

    public function testOpenIcecatDownIsFoundFalseNeverAnError(): void
    {
        IcecatHttpMock::queue(new \Symfony\Component\HttpClient\Response\MockResponse('', ['error' => 'Idle timeout reached']));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $data = $this->json('GET', '/en/puzzle-by-ean-icecat/' . self::SCANNED);

        self::assertSame(['found' => false], $data);
    }

    public function testSavingWithTheSuggestedPuzzleLinksTheScannedCode(): void
    {
        $puzzle = $this->puzzle('Dogs in the garden', brandCode: '10556');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $data = $this->link($puzzle, self::SCANNED);

        self::assertSame(['linked' => true], $data);
        self::assertSame(self::SCANNED, $this->storedEan($puzzle));
    }

    public function testAPuzzleTheScanDidNotSuggestIsNeverLinked(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $data = $this->link(PuzzleFixture::PUZZLE_500_04, self::SCANNED);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('not_suggested', $data['error'] ?? null);
        self::assertNull($this->storedEan(PuzzleFixture::PUZZLE_500_04));
    }

    /**
     * "Not this one?", then another existing puzzle (docs/features/barcode-scanner/shared-barcodes.md)
     */
    public function testACodeOfAnotherPuzzleIsOnlyProposedForThePickedOne(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $puzzle = $this->puzzle('Dunster, Somerset');
        $requests = self::getContainer()->get(EntityManagerInterface::class)->getRepository(PuzzleChangeRequest::class);

        self::assertFalse($this->link($puzzle, PuzzleFixture::EAN_SHARED_4000_5000)['linked'], 'not without the player saying so');

        $data = $this->link($puzzle, PuzzleFixture::EAN_SHARED_4000_5000, alsoOnOtherPuzzles: true);
        self::assertTrue($data['linked']);
        self::assertNull($this->storedEan($puzzle), 'a moderator decides');
        $proposals = $requests->findBy(['puzzle' => $puzzle]);
        self::assertCount(1, $proposals);
        self::assertSame(PuzzleFixture::EAN_SHARED_4000_5000, $proposals[0]->proposedEan);
        self::assertSame(PuzzleReportStatus::Pending, $proposals[0]->status);

        // A puzzle the player may not use (gone, or a competition keeps it secret) answers like an unknown code
        $data = $this->link(Uuid::uuid7()->toString(), PuzzleFixture::EAN_SHARED_4000_5000, alsoOnOtherPuzzles: true);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('not_suggested', $data['error'] ?? null);

        // A code nobody has would be written at once - never through here
        $data = $this->link($puzzle, self::SCANNED, alsoOnOtherPuzzles: true);
        self::assertSame('not_suggested', $data['error'] ?? null);
        self::assertNull($this->storedEan($puzzle));
    }

    /**
     * A code no puzzle has, the puzzle then picked by name (docs/features/barcode-scanner/typed-barcode.md)
     */
    public function testACodeNobodyHasIsOnlyProposedForThePuzzlePickedByName(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $puzzle = $this->puzzle('Dunster, Somerset');

        self::assertTrue($this->link($puzzle, self::SCANNED, proposeOnly: true)['linked']);
        self::assertNull($this->storedEan($puzzle), 'a moderator decides, although the puzzle has no code');
        $proposals = self::getContainer()->get(EntityManagerInterface::class)->getRepository(PuzzleChangeRequest::class)->findBy(['puzzle' => $puzzle]);
        self::assertCount(1, $proposals);
        self::assertSame([self::SCANNED, PuzzleReportStatus::Pending], [$proposals[0]->proposedEan, $proposals[0]->status]);

        $data = $this->link(Uuid::uuid7()->toString(), self::SCANNED, proposeOnly: true);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('not_suggested', $data['error'] ?? null);
    }

    public function testAUpcStartingWithAZeroIsProposedToo(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $puzzle = $this->puzzle('Dunster, Somerset');

        self::assertSame(['linked' => true], $this->link($puzzle, '036000291452', proposeOnly: true));
        $proposals = self::getContainer()->get(EntityManagerInterface::class)->getRepository(PuzzleChangeRequest::class)->findBy(['puzzle' => $puzzle]);
        self::assertSame(['36000291452'], array_map(static fn (PuzzleChangeRequest $proposal): null|string => $proposal->proposedEan, $proposals));
    }

    /**
     * 12 and 8 digits typed with "Find" (typed-barcode.md): the same code with and without its leading zeros is one code -
     * a false miss would propose what the puzzle already has, or add the puzzle twice
     */
    public function testAShortCodeIsFoundAndNeverProposedAgainWhicheverWayItIsStored(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $codes = [
            ['625012850605', ['625012850605', '0625012850605']],
            ['0036000291452', ['036000291452', '0036000291452']],
            ['96385074', ['96385074', '0000096385074']],
            ['0000012345670', ['12345670', '0000012345670']],
        ];

        foreach ($codes as [$stored, $typed]) {
            $puzzle = $this->puzzle('Short code ' . $stored, ean: $stored);

            foreach ($typed as $code) {
                self::assertSame([$puzzle], array_column($this->lookup($code)['puzzles'], 'id'), "{$code} typed, {$stored} stored");
                self::assertSame(['linked' => true], $this->link($puzzle, $code, proposeOnly: true), "{$code} linked, {$stored} stored");
            }

            self::assertCount(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(PuzzleChangeRequest::class)->findBy(['puzzle' => $puzzle]), $stored);
        }
    }

    /**
     * Another player with the same box picked the puzzle, no moderator has decided yet
     */
    public function testAnotherPlayersWaitingPickIsSuggestedAndAYesPutsTheCodeOnThePuzzle(): void
    {
        $puzzle = $this->puzzle('Dunster, Somerset');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($this->link($puzzle, self::SCANNED, proposeOnly: true)['linked']);

        // Their own pick is no second opinion: neither offered nor linked, however often they scan
        self::assertSame([], $this->lookup(self::SCANNED)['suggestions']);
        self::assertSame('not_suggested', $this->link($puzzle, self::SCANNED)['error'] ?? null);
        self::assertNull($this->storedEan($puzzle));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $suggestions = $this->lookup(self::SCANNED)['suggestions'];
        self::assertSame([[$puzzle, 'player']], array_map(static fn (array $row): array => [$row['id'], $row['reason']], $suggestions));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, (string) json_encode($suggestions), 'who picked it is nobody\'s business');

        self::assertSame(['linked' => true], $this->link($puzzle, self::SCANNED));
        self::assertSame(self::SCANNED, $this->storedEan($puzzle));
    }

    public function testTheLinkNeedsItsToken(): void
    {
        $puzzle = $this->puzzle('Dogs in the garden', brandCode: '10556');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', "/en/scan-suggestion/{$puzzle}/link", server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
        ], content: (string) json_encode(['ean' => self::SCANNED]));

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->storedEan($puzzle));
    }

    public function testAnOpenIcecatCandidateWithAnotherCodeGetsAProposal(): void
    {
        $puzzle = $this->puzzle('Psi na zahradě', brandCode: '10556', ean: self::OTHER_EDITION_EAN);
        IcecatHttpMock::queue(IcecatHttpMock::product('Trefl', 'Dogs in the garden', 1000, '10556'));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $data = $this->link($puzzle, self::SCANNED);

        self::assertSame(['linked' => true], $data);
        // A puzzle with a code gets a proposal for review (LinkEanToPuzzleHandler), its code stays
        self::assertSame(self::OTHER_EDITION_EAN, $this->storedEan($puzzle));
    }

    private function puzzle(string $name, int $pieces = 1000, null|string $brandCode = null, null|string $ean = null): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $trefl = $entityManager->find(Manufacturer::class, ManufacturerFixture::MANUFACTURER_TREFL);

        $puzzle = new Puzzle(
            id: Uuid::uuid7(),
            piecesCount: $pieces,
            name: $name,
            approved: true,
            manufacturer: $trefl,
            brandCodes: BrandCodeList::fromStored($brandCode),
            eans: EanList::fromStored($ean),
        );
        $entityManager->persist($puzzle);
        $entityManager->flush();

        return $puzzle->id->toString();
    }

    private function storedEan(string $puzzleId): null|string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->find(Puzzle::class, $puzzleId)?->ean;
    }

    /**
     * @return array{linked: bool, error?: string}
     */
    private function link(string $puzzleId, string $ean, bool $alsoOnOtherPuzzles = false, bool $proposeOnly = false): array
    {
        /** @var array{linked: bool, error?: string} $data */
        $data = $this->json('POST', "/en/scan-suggestion/{$puzzleId}/link", (string) json_encode(['ean' => $ean] + ($alsoOnOtherPuzzles ? ['alsoOnOtherPuzzles' => true] : []) + ($proposeOnly ? ['proposeOnly' => true] : [])), [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ]);

        return $data;
    }

    /**
     * @return array{puzzles: list<array{id: string}>, brands: list<array{id: string}>, suggestions: list<array{id: string, reason: string, brandId: string, brandCode: null|string, option: array{value: string}}>}
     */
    private function lookup(string $ean): array
    {
        /** @var array{puzzles: list<array{id: string}>, brands: list<array{id: string}>, suggestions: list<array{id: string, reason: string, brandId: string, brandCode: null|string, option: array{value: string}}>} $data */
        $data = $this->json('GET', '/en/puzzle-by-ean-search/' . $ean);

        return $data;
    }

    /**
     * @param array<string, string> $server
     *
     * @return array<mixed>
     */
    private function json(string $method, string $url, null|string $content = null, array $server = []): array
    {
        $this->browser->request($method, $url, server: $server, content: $content);

        $data = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($data);

        return $data;
    }
}
