<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\ApprovePuzzleChangeRequest;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\EditPuzzle;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\UseEarlierPictureAsBoxPicture;
use SpeedPuzzling\Web\Query\GetPuzzleChangeRequests;
use SpeedPuzzling\Web\Query\GetPuzzleHistory;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\ProposesPuzzleNames;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BoxPictureChange;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestFilter;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use SpeedPuzzling\Web\Value\PuzzleReportOutdatedReason;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "This picture is wrong" under the box picture of "Suggest a change" (docs/features/puzzle-pictures.md "What players do").
 */
final class WrongBoxPictureTest extends WebTestCase
{
    use ProposesPuzzleNames;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_03;

    private const string OTHER_PUZZLE = PuzzleFixture::PUZZLE_1000_01;

    private const string URL = '/en/puzzle/' . self::PUZZLE . '/suggest-change';

    private const string BOX = 'box-of-today.jpg';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // The pictures live in the kernel's storage
        $this->browser->disableReboot();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['main-of-today.jpg', self::BOX] as $file) {
            self::getContainer()->get(Filesystem::class)->write($file, PuzzlePictureSeeding::photo()->getContent());
        }

        $this->puzzle(['image' => 'main-of-today.jpg', 'image_ratio' => 1.5, 'hide_until' => null, 'hide_image_until' => null]);
        PuzzlePictureSeeding::picture($this->database(), self::PUZZLE, self::BOX, addedBy: PlayerFixture::PLAYER_WITH_STRIPE);
    }

    public function testATickIsASuggestionOfItsOwnThatWaitsUnderThePictureAndIsTakenBack(): void
    {
        $this->submit(['piecesCount' => '1500'], wrong: true);
        self::assertResponseRedirects('/en/puzzle/' . self::PUZZLE);
        self::assertStringContainsString('Your 2 suggestions wait for review.', $this->browser->followRedirect()->filter('body')->text());

        [$rest, $wrong] = $this->requests();
        self::assertSame([PuzzleProposalField::PiecesCount], $rest->proposedChanges()->changedFields());
        self::assertSame([PuzzleProposalField::BoxImageWrong], $wrong->proposedChanges()->changedFields());
        self::assertSame(self::BOX, $wrong->wrongBoxPicture);
        self::assertNull($wrong->proposedImage);

        // It is not asked again (the waiting line hides the tick), and nobody sends it with something else by accident
        $crawler = $this->browser->request('GET', self::URL);
        self::assertCount(1, $crawler->filter('#waiting-boxImage .suggest-box-said'));
        self::assertNull($crawler->filter('[data-testid="box-picture-wrong"]')->attr('checked'));

        // Said again from another window it waits already: nothing is filed, and what is new next to it goes
        $crawler = $this->submit([], wrong: true);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('the picture of the box is wrong', $crawler->filter('[data-testid="suggestion-answer"]')->text());
        self::assertNull($crawler->filter('[data-testid="box-picture-wrong"]')->attr('checked'));
        self::assertCount(2, $this->requests());
        $this->submit(['piecesCount' => '1200'], wrong: true);
        self::assertStringContainsString('Your suggestion waits for review.', $this->browser->followRedirect()->filter('body')->text());
        self::assertSame([PuzzleProposalField::PiecesCount], $this->requests()[2]->proposedChanges()->changedFields());

        $crawler = $this->browser->request('GET', self::URL);
        self::assertSelectorTextContains('#waiting-boxImage', 'the picture of the box is wrong');
        $this->browser->submit($crawler->filter('#take-back-' . $wrong->id->toString())->form());
        self::assertSame(PuzzleReportOutdatedReason::Withdrawn, $this->request($wrong)->outdatedReason);
        self::assertSame([self::BOX], array_column(PuzzlePictureSeeding::rows($this->database(), self::PUZZLE), 'path'));
    }

    public function testANewPictureChosenTooIsTheOnlySuggestion(): void
    {
        $this->submit([], wrong: true, boxPhoto: true);

        [$request] = $this->requests();
        self::assertCount(1, $this->requests());
        self::assertSame([PuzzleProposalField::BoxImage], $request->proposedChanges()->changedFields());
        self::assertNull($request->wrongBoxPicture);
    }

    public function testOnlyThePictureTheyLookedAtIsCalledWrong(): void
    {
        $crawler = $this->browser->request('GET', self::URL);
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form(['propose_puzzle_changes_form[wrongBoxPicture]' => true]);
        // Somebody replaces it while the form is open
        $this->database()->executeStatement("UPDATE puzzle_picture SET path = 'a-better-one.jpg' WHERE puzzle_id = ?", [self::PUZZLE]);
        $this->entityManager()->clear();

        $crawler = $this->browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->requests());
        self::assertStringContainsString('has changed since you opened this', $crawler->filter('form[name="propose_puzzle_changes_form"]')->text());
        // The new one is not ticked by the old tick
        $tick = $crawler->filter('[data-testid="box-picture-wrong"]');
        self::assertSame(PuzzleImageFingerprint::of('a-better-one.jpg'), $tick->attr('value'));
        self::assertNull($tick->attr('checked'));
    }

    public function testWithRoomForOneOnlyTheTickSaysWhatToDo(): void
    {
        foreach (range(1, 4) as $number) {
            self::proposeOtherName(self::PUZZLE, PlayerFixture::PLAYER_REGULAR, 'Name ' . $number, null);
        }

        $crawler = $this->submit(['piecesCount' => '1500'], wrong: true);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(4, $this->requests());
        self::assertStringContainsString('Remove this tick and send it later', $crawler->filter('#suggest-box-wrong-error')->text());
        self::assertStringContainsString('suggest-box-wrong-error', (string) $crawler->filter('[data-testid="box-picture-wrong"]')->attr('aria-describedby'));
        self::assertNotNull($crawler->filter('[data-testid="box-picture-wrong"]')->attr('checked'));
        self::assertCount(0, $crawler->filter('.suggest-box-together'));
    }

    public function testThereIsNoTickWithoutAPictureOfTheirOwn(): void
    {
        $this->database()->delete('puzzle_picture', ['puzzle_id' => self::PUZZLE]);
        $this->browser->request('GET', self::URL);
        self::assertSelectorExists('[data-testid="box-photo-field"]');
        self::assertSelectorNotExists('[data-testid="box-picture-wrong"]');

        // The picture of a box with several puzzles belongs to the box
        $boxId = PuzzleBoxSeeding::box($this->messageBus(), [self::PUZZLE, self::OTHER_PUZZLE]);
        $this->database()->executeStatement("UPDATE puzzle_box SET image = 'shared-box.jpg' WHERE id = :id", ['id' => $boxId]);
        $this->browser->request('GET', self::URL);
        self::assertSelectorExists('[data-testid="box-photo-now"]');
        self::assertSelectorNotExists('[data-testid="box-picture-wrong"]');
    }

    public function testTheCardHasTwoAnswersAndTheHistoryBringsThePictureBack(): void
    {
        // Not the reviewer: nobody is told about their own decision
        $wrong = $this->say(playerId: PlayerFixture::PLAYER_PRIVATE);
        $second = $this->say(self::PUZZLE, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->messageBus()->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_REGULAR));
        $this->entityManager()->clear();

        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures?tag=all');
        $card = $crawler->filter('#picture-proposal-' . $wrong);
        self::assertSame(['4', '5'], $card->filter('button[data-picture-review-number]')->extract(['data-picture-review-number']));
        self::assertSame(['keep', 'box_away'], $card->filter('button[name="decision"]')->extract(['value']));
        self::assertStringContainsString('is wrong', $card->filter('[data-role="box-picture-wrong"]')->text());
        self::assertStringContainsString("Player's suggestion", $card->filter('button[value="box_away"]')->text());
        self::assertStringContainsString('box-of-today', (string) $card->filter('[data-role="box-picture"] img')->attr('src'));

        // An answer of the other kind of card is none
        $token = $card->filter('input[name="_token"]')->attr('value');
        $this->browser->request('POST', '/admin/puzzle-change-requests/' . $wrong . '/picture-decision', ['_token' => $token, 'decision' => 'proposed']);
        self::assertResponseStatusCodeSame(400);

        $this->browser->submit($card->filter('button[value="box_away"]')->form());
        self::assertResponseRedirects();
        self::assertStringContainsString('The box picture is gone from the puzzle', $this->browser->followRedirect()->filter('body')->text());

        self::assertSame([], PuzzlePictureSeeding::rows($this->database(), self::PUZZLE));
        self::assertTrue(self::getContainer()->get(Filesystem::class)->fileExists(self::BOX));
        self::assertSame('main-of-today.jpg', $this->database()->fetchOne('SELECT image FROM puzzle WHERE id = ?', [self::PUZZLE]));
        self::assertSame(PuzzleReportStatus::Approved, $this->requests()[0]->status);
        self::assertSame('PuzzleChangeRequestApproved', $this->database()->fetchOne('SELECT type FROM notification WHERE target_change_request_id = ?', [$wrong]));
        // Who said the same has nothing to wait for
        self::assertSame(PuzzleReportOutdatedReason::AlreadyApplied, self::getContainer()->get(PuzzleChangeRequestRepository::class)->get($second)->outdatedReason);

        // The request says what was asked and that it was done
        $this->browser->request('GET', '/admin/puzzle-change-requests/' . $wrong);
        self::assertSelectorTextContains('main', 'This picture is wrong');

        // Back with one tap, and it is still the photo of who sent it
        $line = array_find(self::getContainer()->get(GetPuzzleHistory::class)->forPuzzle(self::PUZZLE), static fn ($entry): bool => $entry->previousBoxImage === self::BOX);
        self::assertNotNull($line?->decisionId);
        $this->messageBus()->dispatch(new UseEarlierPictureAsBoxPicture(self::PUZZLE, $line->decisionId, PlayerFixture::PLAYER_ADMIN, wasBoxPicture: true));
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $this->database()->fetchOne('SELECT added_by_id FROM puzzle_picture WHERE puzzle_id = ?', [self::PUZZLE]));
    }

    public function testKeepingItLeavesEverythingAsItWas(): void
    {
        $wrong = $this->say();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures?tag=all');
        $this->browser->submit($crawler->filter('#picture-proposal-' . $wrong . ' button[value="keep"]')->form());

        self::assertSame(PuzzleReportStatus::Rejected, $this->requests()[0]->status);
        self::assertSame([self::BOX], array_column(PuzzlePictureSeeding::rows($this->database(), self::PUZZLE), 'path'));
    }

    public function testApprovedOnItsOwnPageThePictureGoesAndItsPathStandsNowhere(): void
    {
        $wrong = $this->say();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/' . $wrong);
        self::assertSelectorTextContains('[data-role="box-picture-wrong"]', 'takes the box picture away');
        self::assertSelectorNotExists('.picture-answers');

        $this->browser->submit($crawler->selectButton('Approve and save')->form());

        self::assertResponseRedirects();
        self::assertSame(PuzzleReportStatus::Approved, $this->requests()[0]->status);
        self::assertSame([], PuzzlePictureSeeding::rows($this->database(), self::PUZZLE));
    }

    public function testTheInternalApiCannotApproveItWithoutTakingThePictureAway(): void
    {
        $wrong = $this->say();
        $approve = function (string ...$fields) use ($wrong): void {
            $this->messageBus()->dispatch(new ApprovePuzzleChangeRequest(
                changeRequestId: $wrong,
                puzzleId: self::PUZZLE,
                reviewerId: PlayerFixture::PLAYER_ADMIN,
                selectedFields: array_values($fields),
                decisionSource: MergeDecisionSource::InternalApi,
            ));
        };

        foreach ([[], ['image'], ['name', 'boxImage']] as $fields) {
            try {
                $approve(...$fields);
                self::fail('Approved with nothing taken away: ' . implode(', ', $fields));
            } catch (InvalidPuzzleValues) {
                self::assertSame(PuzzleReportStatus::Pending, $this->requests()[0]->status);
            }
        }

        // Another picture by now, which no closing noticed: a good one is never taken away
        $this->database()->executeStatement("UPDATE puzzle_picture SET path = 'a-better-one.jpg' WHERE puzzle_id = ?", [self::PUZZLE]);
        $this->entityManager()->clear();

        try {
            $approve('boxImageWrong');
            self::fail('Another picture was taken away.');
        } catch (BoxPictureChangedMeanwhile) {
            self::assertCount(1, PuzzlePictureSeeding::rows($this->database(), self::PUZZLE));
        }

        $this->database()->executeStatement('UPDATE puzzle_picture SET path = ? WHERE puzzle_id = ?', [self::BOX, self::PUZZLE]);
        $this->entityManager()->clear();
        $approve('boxImageWrong');
        self::assertSame([], PuzzlePictureSeeding::rows($this->database(), self::PUZZLE));
    }

    public function testOnceAnotherPictureIsThereNoPageNamesTheOneThatWasCalledWrong(): void
    {
        $wrong = $this->say();
        $this->database()->executeStatement("UPDATE puzzle_picture SET path = 'a-better-one.jpg' WHERE puzzle_id = ?", [self::PUZZLE]);
        $this->entityManager()->clear();

        $pages = [self::URL, '/en/puzzle/' . self::PUZZLE];
        $forModerators = ['/admin/puzzle-change-requests/pictures?tag=all', '/admin/puzzle-change-requests', '/admin/puzzle-change-requests/' . $wrong, '/admin/puzzles/' . self::PUZZLE . '/history'];

        foreach ([...$pages, ...$forModerators] as $index => $url) {
            if ($index === count($pages)) {
                TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
            }

            $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertStringNotContainsString('box-of-today', (string) $this->browser->getResponse()->getContent(), $url);
        }
    }

    public function testWhileThePuzzleIsHiddenNobodyCanSayItAndWhatWaitsStaysOutOfTheQueue(): void
    {
        $wrong = $this->say();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $queue = fn (): array => [
            $this->browser->request('GET', '/admin/puzzle-change-requests/pictures?tag=all')->filter('#picture-proposal-' . $wrong)->count(),
            self::getContainer()->get(GetPuzzleChangeRequests::class)->countPendingPictureProposals(new PuzzleChangeRequestFilter(), includeSecret: true),
        ];
        [$cards, $count] = $queue();
        self::assertSame(1, $cards);

        foreach (['hide_image_until', 'hide_until'] as $column) {
            $this->puzzle([$column => '2099-01-01 00:00:00']);
            self::assertSame([0, $count - 1], $queue(), $column);
            $this->browser->request('GET', '/admin/puzzle-change-requests/' . $wrong);
            self::assertSelectorTextContains('[data-role="box-picture-wrong"]', 'Leave this until the puzzle is out');
            self::assertStringNotContainsString('box-of-today', (string) $this->browser->getResponse()->getContent());

            try {
                $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(self::PUZZLE);
                $this->messageBus()->dispatch(new SubmitPuzzleChangeRequest(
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
                    boxChangeRequestId: Uuid::uuid7()->toString(),
                    wrongBoxPictureFingerprint: PuzzleImageFingerprint::of(self::BOX),
                ));
                self::fail('Something was said about the box picture of a hidden puzzle.');
            } catch (PuzzleIsStillSecret) {
                self::assertCount(1, $this->requests());
            }

            // The time is over: back by itself
            $this->puzzle([$column => TestClock::now()->modify('-1 second')->format('Y-m-d H:i:s')]);
            self::assertSame([1, $count], $queue(), $column);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function changes(): iterable
    {
        yield 'taken away' => ['remove', true];
        yield 'another one uploaded' => ['upload', true];
        yield 'an earlier one put back' => ['earlier', true];
        yield 'merged away, the other puzzle keeps its own box picture' => ['merge into a puzzle with one', true];
        // Still the same picture of the same puzzle
        yield 'moved along by a merge' => ['merge into a puzzle without', false];
        yield 'another number of pieces' => ['pieces', false];
    }

    #[DataProvider('changes')]
    public function testItClosesByItselfOnceThePictureIsNotThePuzzlesAnyMore(string $change, bool $closes): void
    {
        $line = null;

        if ($change === 'earlier') {
            // The box picture of today in the history, another one on the puzzle
            $this->edit(BoxPictureChange::upload(PuzzlePictureSeeding::photo()));
            $line = self::getContainer()->get(GetPuzzleHistory::class)->forPuzzle(self::PUZZLE)[0]->decisionId;
        }

        $wrong = $this->say();

        match ($change) {
            'remove' => $this->edit(BoxPictureChange::remove()),
            'upload' => $this->edit(BoxPictureChange::upload(PuzzlePictureSeeding::photo())),
            'earlier' => $this->messageBus()->dispatch(new UseEarlierPictureAsBoxPicture(self::PUZZLE, (string) $line, PlayerFixture::PLAYER_ADMIN, wasBoxPicture: true)),
            'pieces' => $this->edit(null, pieces: 1200),
            'merge into a puzzle with one' => $this->mergeAway('survivor-box.jpg'),
            default => $this->mergeAway(null),
        };
        $this->entityManager()->clear();

        $request = self::getContainer()->get(PuzzleChangeRequestRepository::class)->get($wrong);
        self::assertSame($closes ? PuzzleReportStatus::Outdated : PuzzleReportStatus::Pending, $request->status);
        self::assertSame($closes ? 'PuzzleChangeRequestAlreadyApplied' : false, $this->database()->fetchOne('SELECT type FROM notification WHERE target_change_request_id = ?', [$wrong]));
    }

    private function edit(null|BoxPictureChange $boxPicture, null|int $pieces = null): void
    {
        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(self::PUZZLE);
        $values = $pieces === null ? PuzzleRecordValues::ofPuzzle($puzzle, boxPicture: $boxPicture) : new PuzzleRecordValues(
            name: $puzzle->name,
            nameLanguage: $puzzle->nameLanguage,
            alternativeNames: $puzzle->alternativeNames(),
            manufacturerId: $puzzle->manufacturer?->id->toString(),
            piecesCount: $pieces,
            eans: $puzzle->eans(),
            brandCodes: $puzzle->brandCodes(),
        );
        $this->messageBus()->dispatch(new EditPuzzle(self::PUZZLE, PlayerFixture::PLAYER_ADMIN, $values));
        $this->entityManager()->clear();
    }

    private function mergeAway(null|string $boxOfSurvivor): void
    {
        if ($boxOfSurvivor !== null) {
            PuzzlePictureSeeding::picture($this->database(), self::OTHER_PUZZLE, $boxOfSurvivor);
        }

        $request = Uuid::uuid7()->toString();
        $this->messageBus()->dispatch(new SubmitPuzzleMergeRequest($request, self::OTHER_PUZZLE, PlayerFixture::PLAYER_REGULAR, [self::PUZZLE]));
        $this->messageBus()->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $request,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: self::OTHER_PUZZLE,
            mergedName: 'Merged Name',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 1000,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: null,
        ));
    }

    /**
     * The form sent as a browser does.
     *
     * @param array<string, string> $values
     */
    private function submit(array $values, bool $wrong, bool $boxPhoto = false): Crawler
    {
        $crawler = $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();

        foreach ($values as $field => $value) {
            $form['propose_puzzle_changes_form[' . $field . ']'] = $value;
        }

        if ($wrong) {
            $tick = $form['propose_puzzle_changes_form[wrongBoxPicture]'];
            self::assertInstanceOf(ChoiceFormField::class, $tick);
            $tick->tick();
        }

        if ($boxPhoto) {
            $file = $form['propose_puzzle_changes_form[boxPhoto]'];
            self::assertInstanceOf(FileFormField::class, $file);
            $file->upload(PuzzlePictureSeeding::photo()->getPathname());
        }

        return $this->browser->submit($form);
    }

    /**
     * Somebody says that the box picture of now is wrong.
     */
    private function say(string $puzzleId = self::PUZZLE, string $playerId = PlayerFixture::PLAYER_REGULAR): string
    {
        $path = $this->database()->fetchOne("SELECT path FROM puzzle_picture WHERE puzzle_id = ? AND kind = 'box'", [$puzzleId]);
        self::assertIsString($path);
        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get($puzzleId);
        $id = Uuid::uuid7();
        $this->entityManager()->persist(new PuzzleChangeRequest(
            id: $id,
            puzzle: $puzzle,
            reporter: self::getContainer()->get(PlayerRepository::class)->get($playerId),
            submittedAt: TestClock::now(),
            originalName: $puzzle->name,
            originalManufacturerId: $puzzle->manufacturer?->id,
            originalPiecesCount: $puzzle->piecesCount,
            wrongBoxPicture: $path,
        ));
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        return $id->toString();
    }

    private function request(PuzzleChangeRequest $request): PuzzleChangeRequest
    {
        $this->entityManager()->clear();

        return self::getContainer()->get(PuzzleChangeRequestRepository::class)->get($request->id->toString());
    }

    /**
     * @return list<PuzzleChangeRequest> in the order they were filed
     */
    private function requests(): array
    {
        $this->entityManager()->clear();
        /** @var list<string> $ids */
        $ids = $this->database()->fetchFirstColumn('SELECT id FROM puzzle_change_request WHERE puzzle_id = ? ORDER BY id', [self::PUZZLE]);

        return array_map(self::getContainer()->get(PuzzleChangeRequestRepository::class)->get(...), $ids);
    }

    /**
     * @param array<string, null|string|float> $columns
     */
    private function puzzle(array $columns): void
    {
        $this->database()->update('puzzle', $columns, ['id' => self::PUZZLE]);
        $this->entityManager()->clear();
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function messageBus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }
}
