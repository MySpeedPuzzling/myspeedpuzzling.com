<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Query\GetPendingPuzzleProposals;
use SpeedPuzzling\Web\Query\GetPuzzlesNeedingImprovement;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\PuzzleNeedingImprovement;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\ProposesPuzzleNames;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ImprovementFilter;
use SpeedPuzzling\Web\Value\ImprovementNeed;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Picture of the box" of "Suggest a change" (docs/features/puzzle-pictures.md "What players do").
 */
final class SuggestBoxPictureTest extends WebTestCase
{
    use ProposesPuzzleNames;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_03;

    private const string URL = '/en/puzzle/' . self::PUZZLE . '/suggest-change';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // The pictures live in the kernel's storage
        $this->browser->disableReboot();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(Filesystem::class)->write('main-of-today.jpg', PuzzlePictureSeeding::photo()->getContent());
        $this->puzzle(['image' => 'main-of-today.jpg', 'image_ratio' => 1.5, 'hide_until' => null, 'hide_image_until' => null]);
    }

    public function testBothPicturesAtOnceAreTwoSuggestionsEachAnsweredAndTakenBackAlone(): void
    {
        $form = $this->form();
        self::assertStringContainsString('No picture of the box yet.', $this->browser->getCrawler()->filter('[data-testid="box-photo-field"]')->text());
        // Said before sending, not only after
        self::assertStringContainsString('you send two suggestions', $this->browser->getCrawler()->filter('[data-testid="box-photo-field"]')->text());

        $form['propose_puzzle_changes_form[piecesCount]'] = '1500';
        $this->choose($form, 'photo');
        $this->choose($form, 'boxPhoto');
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/puzzle/' . self::PUZZLE);
        self::assertStringContainsString('Your 2 suggestions wait for review.', $this->browser->followRedirect()->filter('body')->text());

        [$rest, $box] = $this->requests();
        self::assertSame([PuzzleProposalField::PiecesCount, PuzzleProposalField::Image], $rest->proposedChanges()->changedFields());
        self::assertSame([PuzzleProposalField::BoxImage], $box->proposedChanges()->changedFields());
        self::assertSame('main-of-today.jpg', $box->originalImage);

        foreach ([$rest, $box] as $request) {
            self::assertTrue(self::getContainer()->get(Filesystem::class)->fileExists((string) $request->proposedImage));
        }

        // Each waits under its own field; only a main picture counts as help for "Puzzles needing improvement"
        $crawler = $this->browser->request('GET', self::URL);
        self::assertStringContainsString('Your suggestion waits for review: a picture of the box.', $crawler->filter('#waiting-boxImage')->text());
        self::assertStringContainsString('a new photo', $crawler->filter('#waiting-image')->text());
        $summaries = array_column(self::getContainer()->get(GetPendingPuzzleProposals::class)->forModerators(self::PUZZLE), 'summary');
        sort($summaries);
        self::assertSame(['Box picture', 'Pieces, Image'], $summaries);

        // The box picture goes alone - and with it its photo. The line under its own field says so, the form stays as it is
        $button = $crawler->filter('#own-waiting-boxImage-' . $box->id->toString() . ' button');
        self::assertSame(['place', 'boxImage'], [$button->attr('name'), $button->attr('value')]);
        $this->browser->submit($button->form(), [], ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();
        $stream = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('action="replace" target="own-waiting-boxImage-' . $box->id->toString() . '"', $stream);
        self::assertStringContainsString('data-testid="taken-back"', $stream);
        $crawler = $this->browser->request('GET', self::URL);
        self::assertSame('', trim($crawler->filter('#waiting-boxImage')->text()));
        self::assertStringContainsString('a new photo', $crawler->filter('#waiting-image')->text());
        self::assertFalse(self::getContainer()->get(Filesystem::class)->fileExists((string) $box->proposedImage));
    }

    public function testAPictureOfTheBoxAloneIsOneSuggestionAndRepairsNoMainPicture(): void
    {
        $form = $this->form();
        $this->choose($form, 'boxPhoto');
        $this->browser->submit($form);

        self::assertStringContainsString('Your suggestion waits for review.', $this->browser->followRedirect()->filter('body')->text());
        self::assertCount(1, $this->requests());

        // "Puzzles needing improvement" still asks for a better main picture
        $this->puzzle(['ean' => null, 'approved' => 'true']);
        $rows = array_filter(
            self::getContainer()->get(GetPuzzlesNeedingImprovement::class)->page(new ImprovementFilter(ImprovementNeed::Ean), 1000, 0),
            static fn (PuzzleNeedingImprovement $row): bool => $row->puzzleId === self::PUZZLE,
        );
        self::assertSame([false], array_values(array_map(static fn (PuzzleNeedingImprovement $row): bool => $row->imageProposed, $rows)));
    }

    public function testWhatWaitsAlreadyIsLeftOutAndThePictureOfTheBoxStillGoes(): void
    {
        $form = $this->form();
        $form['propose_puzzle_changes_form[piecesCount]'] = '1500';
        $this->browser->submit($form);

        $form = $this->form();
        $form['propose_puzzle_changes_form[piecesCount]'] = '1500';
        $this->choose($form, 'boxPhoto');
        $this->browser->submit($form);

        // One went out, and the thank-you names what was not sent again
        $message = $this->browser->followRedirect()->filter('body')->text();
        self::assertStringContainsString('Your suggestion waits for review.', $message);
        self::assertStringNotContainsString('2 suggestions', $message);
        [$pieces, $box] = $this->requests();
        self::assertSame([PuzzleProposalField::PiecesCount], $pieces->proposedChanges()->changedFields());
        self::assertSame([PuzzleProposalField::BoxImage], $box->proposedChanges()->changedFields());
    }

    public function testWithRoomForOneOnlyNothingIsHalfSentAndBothPhotosStay(): void
    {
        foreach (range(1, 4) as $number) {
            self::proposeOtherName(self::PUZZLE, PlayerFixture::PLAYER_REGULAR, 'Name ' . $number, null);
        }

        $form = $this->form();
        $form['propose_puzzle_changes_form[piecesCount]'] = '1500';
        $this->choose($form, 'photo');
        $this->choose($form, 'boxPhoto');
        $crawler = $this->browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(4, $this->requests());
        // At the field, with what to do - the notice of a full list is not this one
        self::assertStringContainsString('Remove this photo and send it later', $crawler->filter('[data-testid="box-photo-field"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="suggestion-answer"], .suggest-box-alone'));
        self::assertNotEmpty($crawler->filter('input[name="photo_stash[photo]"]')->attr('value'));
        self::assertNotEmpty($crawler->filter('input[name="photo_stash[boxPhoto]"]')->attr('value'));

        self::assertSame('1500', $crawler->filter('input[name="propose_puzzle_changes_form[piecesCount]"]')->attr('value'));
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();

        // The picture of the box left for later: the rest goes, with the photo that stayed
        $values = $form->getPhpValues();
        self::assertIsArray($values['photo_stash']);
        $values['photo_stash']['boxPhoto'] = '';
        $this->browser->request('POST', self::URL, $values);
        self::assertResponseRedirects('/en/puzzle/' . self::PUZZLE);
        $requests = $this->requests();
        self::assertCount(5, $requests);
        self::assertSame([PuzzleProposalField::PiecesCount, PuzzleProposalField::Image], $requests[4]->proposedChanges()->changedFields());
    }

    public function testTheFieldShowsTheBoxPictureOfToday(): void
    {
        $boxId = PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), [self::PUZZLE, PuzzleFixture::PUZZLE_1000_01]);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE puzzle_box SET image = 'shared-box.jpg' WHERE id = :id", ['id' => $boxId]);

        // The one of the box with several puzzles, and it says so
        $this->form();
        self::assertStringContainsString('shared-box', (string) $this->browser->getCrawler()->filter('[data-testid="box-photo-now"]')->attr('src'));
        self::assertSelectorTextContains('[data-testid="box-photo-field"]', 'the box with several puzzles');

        PuzzlePictureSeeding::picture($database, self::PUZZLE, 'box-of-today.jpg');
        $this->form();
        self::assertStringContainsString('box-of-today', (string) $this->browser->getCrawler()->filter('[data-testid="box-photo-now"]')->attr('src'));
        self::assertSelectorTextNotContains('[data-testid="box-photo-field"]', 'the box with several puzzles');
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function hidden(): iterable
    {
        yield 'its picture is hidden' => [['hide_image_until' => '2099-01-01 00:00:00']];
        yield 'kept secret by a competition' => [['hide_until' => '2099-01-01 00:00:00']];
    }

    /**
     * @param array<string, string> $columns
     */
    #[DataProvider('hidden')]
    public function testAHiddenPuzzleHasNoFieldAndTheServerTakesNone(array $columns): void
    {
        PuzzlePictureSeeding::picture(self::getContainer()->get(Connection::class), self::PUZZLE, 'box-of-today.jpg');
        $this->puzzle($columns);
        // Who may see it at all
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', self::URL);

        if ($this->browser->getResponse()->isSuccessful()) {
            self::assertSelectorNotExists('[data-testid="box-photo-field"]');
            self::assertStringNotContainsString('box-of-today', (string) $this->browser->getResponse()->getContent());
        }

        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(self::PUZZLE);

        try {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new SubmitPuzzleChangeRequest(
                changeRequestId: Uuid::uuid7()->toString(),
                puzzleId: self::PUZZLE,
                reporterId: PlayerFixture::PLAYER_ADMIN,
                proposedName: $puzzle->name,
                proposedBrand: $puzzle->manufacturer?->id->toString(),
                proposedPiecesCount: $puzzle->piecesCount,
                proposedEans: $puzzle->eans(),
                proposedBrandCodes: $puzzle->brandCodes(),
                proposedPhoto: null,
                originalAlternativeNames: $puzzle->alternativeNames(),
                originalNameLanguage: $puzzle->nameLanguage,
                proposedBoxPhoto: PuzzlePictureSeeding::photo(),
                boxChangeRequestId: Uuid::uuid7()->toString(),
            ));
            self::fail('A picture of the box was taken for a hidden puzzle.');
        } catch (PuzzleIsStillSecret) {
            self::assertSame([], $this->requests());
        }
    }

    private function form(): Form
    {
        $crawler = $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();

        return $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
    }

    private function choose(Form $form, string $field): void
    {
        $file = $form['propose_puzzle_changes_form[' . $field . ']'];
        self::assertInstanceOf(FileFormField::class, $file);
        $file->upload(PuzzlePictureSeeding::photo()->getPathname());
    }

    /**
     * @return list<PuzzleChangeRequest> in the order they were filed
     */
    private function requests(): array
    {
        /** @var list<string> $ids */
        $ids = self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT id FROM puzzle_change_request WHERE puzzle_id = ? ORDER BY id', [self::PUZZLE]);

        return array_map(self::getContainer()->get(PuzzleChangeRequestRepository::class)->get(...), $ids);
    }

    /**
     * @param array<string, null|string|float> $columns
     */
    private function puzzle(array $columns): void
    {
        self::getContainer()->get(Connection::class)->update('puzzle', $columns, ['id' => self::PUZZLE]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }
}
