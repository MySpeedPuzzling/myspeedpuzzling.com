<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Tests\ProposesPuzzleNames;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

final class ProposeChangesControllerTest extends WebTestCase
{
    use ProposesPuzzleNames;

    private const string URL = '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03 . '/suggest-change';

    public function testInvalidNewCodeIsRefusedWithAMessageOnTheField(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // The fixture's code 4005556789012 has a wrong check digit - it stays allowed, the new one is refused
        $crawler = $this->submit($browser, ean: '4005556789012, 45555011897');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('looks like 4005555011897 with two zeros missing', $crawler->filter('form[name="propose_puzzle_changes_form"]')->text());
        self::assertSame(0, $this->changeRequestCount());
    }

    /**
     * "Leave without sending?" is about the suggestion alone: not the report beside it, and taking a suggestion back does not
     * answer for what is typed
     */
    public function testLeavingWithASuggestionNotSentAsks(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $own = self::proposeOtherName(PuzzleFixture::PUZZLE_1000_03, PlayerFixture::PLAYER_REGULAR, 'Moja nazwa', 'pl');
        $guard = '[data-controller~="leave-question"]';

        foreach (['the page' => [], 'the window' => ['HTTP_TURBO_FRAME' => 'modal-frame']] as $where => $server) {
            $crawler = $browser->request('GET', self::URL, server: $server);
            self::assertCount(1, $crawler->filter($guard . ':not([data-leave-question-refused-value]) form[name="propose_puzzle_changes_form"]'), $where);
            self::assertStringContainsString('Leave without sending?', $crawler->filter($guard . ' template')->html(), $where);
            self::assertCount(1, $crawler->filter('#take-back-' . $own), $where);
            self::assertCount(0, $crawler->filter($guard . ' #take-back-' . $own), $where);
            self::assertCount(1, $crawler->filter('form[action$="/report-duplicate"]'), $where);
            self::assertCount(0, $crawler->filter($guard . ' form[action$="/report-duplicate"]'), $where);
        }

        $refused = $this->submit($browser, ean: '45555011897');
        self::assertCount(1, $refused->filter($guard . '[data-leave-question-refused-value="true"] form[name="propose_puzzle_changes_form"]'), 'Not sent: leaving asks');
    }

    public function testTheFormOpensAtTheFieldAskedFor(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04 . '/suggest-change';
        $place = '[data-controller~="opens-here"]';

        self::assertCount(1, $browser->request('GET', $url . '?field=ean')->filter($place . ' input[name="propose_puzzle_changes_form[eans][0]"]'));
        self::assertCount(1, $browser->request('GET', $url . '?field=photo')->filter($place . ' input[name="propose_puzzle_changes_form[photo]"]'));
        self::assertCount(0, $browser->request('GET', $url . '?field=x')->filter($place));
        self::assertCount(0, $browser->request('GET', $url)->filter($place));
    }

    public function testWhatIsNeededHasAStarAndSaysSoAtItsField(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04 . '/suggest-change');
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]');
        $needed = $form->filter('.field-label.required')->each(static fn (Crawler $label): string => $label->filter('.field-label-text')->text());
        self::assertSame(['Main title*', 'Pieces Count*'], $needed);
        self::assertSelectorTextContains('.field-legend', 'Please fill in');

        $crawler = $browser->submit($form->form(), [
            'propose_puzzle_changes_form[names][name]' => ' ',
            'propose_puzzle_changes_form[piecesCount]' => '3',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('The puzzle needs a main title.', $crawler->filter('#propose_puzzle_changes_form_names_name_error1')->text());
        self::assertSame('propose_puzzle_changes_form_names_name_error1', $crawler->filter('#propose_puzzle_changes_form_names_name[aria-invalid="true"]')->attr('aria-describedby'));
        self::assertSame('Enter a number from 10 to 99999.', $crawler->filter('#propose_puzzle_changes_form_piecesCount_error1')->text());
        self::assertSame(0, $this->changeRequestCount());
    }

    public function testInvalidCodeThePuzzleAlreadyCarriesDoesNotBlockOtherChanges(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $this->submit($browser, ean: '4005556789012', name: 'Puzzle 8 - corrected name');

        self::assertResponseRedirects();
        self::assertSame(1, $this->changeRequestCount());
    }

    public function testTheNamesEditorProposesNamesAndTheMainTitlesLanguage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_02 . '/suggest-change';

        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="propose_puzzle_changes_form"] [data-controller="names-editor"]');

        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        self::assertSame('Puzzle 7', $form->getValues()['propose_puzzle_changes_form[names][name]']);
        self::assertSame('de', $form->getValues()['propose_puzzle_changes_form[names][alternativeNames][1][language]']);

        // What the editor sends after "+ Add another name" and the German name removed
        $values = $form->getPhpValues();
        self::assertIsArray($values['propose_puzzle_changes_form']);
        $values['propose_puzzle_changes_form']['names'] = [
            'name' => 'Puzzle 7',
            'nameLanguage' => '',
            'alternativeNames' => [
                ['name' => PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'language' => 'cs'],
                ['name' => 'Jardín mágico', 'language' => 'es'],
            ],
        ];
        $browser->request('POST', $url, $values);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_02);

        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT proposed_name, proposed_alternative_names, proposed_name_language FROM puzzle_change_request WHERE puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_02],
        );
        self::assertIsArray($row);
        self::assertSame('Puzzle 7', $row['proposed_name']);
        self::assertNull($row['proposed_name_language']);
        self::assertIsString($row['proposed_alternative_names']);
        self::assertSame([
            ['name' => PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'language' => 'cs'],
            ['name' => 'Jardín mágico', 'language' => 'es'],
        ], json_decode($row['proposed_alternative_names'], true));
    }

    public function testTheNamesAsTheyAreProposeNothing(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_02 . '/suggest-change';

        $crawler = $browser->request('GET', $url);
        $browser->submit($crawler->filter('form[name="propose_puzzle_changes_form"]')->form());

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_02);
        $count = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT count(*) FROM puzzle_change_request WHERE puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_02],
        );
        self::assertSame(0, $count);
    }

    public function testAProposalOverAPuzzleChangedSinceTheFormWasLoadedIsRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_02 . '/suggest-change';

        $crawler = $browser->request('GET', $url);
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();

        // A moderator removes the German name while the player edits the pieces only
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle SET alternative_names = :names WHERE id = :puzzleId',
            [
                'names' => json_encode([['name' => PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'language' => 'cs']], JSON_THROW_ON_ERROR),
                'puzzleId' => PuzzleFixture::PUZZLE_1000_02,
            ],
        );

        $form['propose_puzzle_changes_form[piecesCount]'] = '1500';
        $crawler = $browser->submit($form);

        // Filed, it would have proposed the German name back as "added"
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This puzzle was changed while you were editing it', $crawler->filter('form[name="propose_puzzle_changes_form"]')->text());
        self::assertSame(0, $this->changeRequestCount(PuzzleFixture::PUZZLE_1000_02));
    }

    public function testAFormWithoutARecordVersionIsTreatedAsStale(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_02 . '/suggest-change';

        $crawler = $browser->request('GET', $url);
        $values = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form()->getPhpValues();
        self::assertIsArray($values['propose_puzzle_changes_form']);

        // A form rendered by the release before has no version
        unset($values['propose_puzzle_changes_form']['recordVersion']);
        $values['propose_puzzle_changes_form']['piecesCount'] = '1500';
        $browser->request('POST', $url, $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->changeRequestCount(PuzzleFixture::PUZZLE_1000_02));
    }

    public function testABrandNameNoBrandMatchesIsProposedAsANewBrand(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', self::URL);
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[brand]'] = 'Ravensburger Junior';
        $browser->submit($form);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03);

        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT m.name, m.approved, pcr.created_manufacturer_name FROM puzzle_change_request pcr JOIN manufacturer m ON m.id = pcr.proposed_manufacturer_id WHERE pcr.puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_03],
        );
        self::assertSame(['name' => 'Ravensburger Junior', 'approved' => false, 'created_manufacturer_name' => 'Ravensburger Junior'], $row);
    }

    public function testAProposalIsFiledAgainstTheNamesThePlayerSaw(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_02 . '/suggest-change';

        $crawler = $browser->request('GET', $url);
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[piecesCount]'] = '1500';
        $browser->submit($form);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_02);

        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT proposed_pieces_count, proposed_alternative_names, original_alternative_names, original_name_language FROM puzzle_change_request WHERE puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_02],
        );
        self::assertIsArray($row);
        self::assertSame(1500, $row['proposed_pieces_count']);
        // The names are no part of the proposal; the snapshot is what the form was loaded with
        self::assertNull($row['proposed_alternative_names']);
        self::assertNull($row['original_name_language']);
        self::assertIsString($row['original_alternative_names']);
        self::assertSame([
            ['name' => PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'language' => 'cs'],
            ['name' => PuzzleFixture::NAME_DE_MAGIC_GARDEN, 'language' => 'de'],
        ], json_decode($row['original_alternative_names'], true));
    }

    public function testAWaitingNameSuggestionDoesNotHoldUpAProposal(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        self::proposeOtherName(PuzzleFixture::PUZZLE_1000_03, PlayerFixture::PLAYER_PRIVATE, 'Puzzle osm', 'cs');

        $this->submit($browser, ean: '4005556789012', name: 'Puzzle 8 - corrected name');

        self::assertResponseRedirects();
        self::assertSame(2, $this->changeRequestCount());
    }

    public function testAnotherValueForAWaitingFieldIsFiledTheSameOneIsLeftOut(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // Somebody else suggests the pieces and a brand code
        $this->propose(piecesCount: 1500, brandCodes: BrandCodeList::fromStored('RB-8'));

        // What waits stands under its field, which stays open - never who suggested it
        $crawler = $browser->request('GET', self::URL);
        self::assertSame('Waiting for review: 1500', trim($crawler->filter('#waiting-piecesCount .cut-text-words')->text()));
        self::assertSame('Waiting for review: RB-8', trim($crawler->filter('#waiting-identificationNumber .cut-text-words')->text()));
        self::assertCount(0, $crawler->filter('#waiting-ean > *'));
        self::assertCount(0, $crawler->filter('[data-testid="own-waiting-value"]'));
        self::assertSelectorNotExists('a[href*="' . PlayerFixture::PLAYER_PRIVATE . '"]');

        // The same brand code and another number of pieces: only the pieces are filed, and the player reads it
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[piecesCount]'] = '2000';
        $form['propose_puzzle_changes_form[brandCodes][0]'] = 'RB-8';
        $browser->submit($form);
        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03);
        self::assertStringContainsString('Already waiting, so not sent again: Brand code.', $browser->followRedirect()->filter('body')->text());

        self::assertSame(
            ['proposed_pieces_count' => 2000, 'proposed_identification_number' => null],
            self::getContainer()->get(Connection::class)->fetchAssociative(
                'SELECT proposed_pieces_count, proposed_identification_number FROM puzzle_change_request WHERE puzzle_id = :puzzleId AND reporter_id = :playerId',
                ['puzzleId' => PuzzleFixture::PUZZLE_1000_03, 'playerId' => PlayerFixture::PLAYER_REGULAR],
            ),
        );
        self::assertSame(2, $this->changeRequestCount());
    }

    public function testWhatWaitsAlreadyIsNotFiledAgainAndTheFormSaysSo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->proposePieces(1500);

        foreach ([[], ['HTTP_TURBO_FRAME' => 'modal-frame']] as $server) {
            $form = $browser->request('GET', self::URL)->filter('form[name="propose_puzzle_changes_form"]')->form();
            $form['propose_puzzle_changes_form[piecesCount]'] = '1500';
            $crawler = $browser->submit($form, serverParameters: $server);

            // Never 200: Turbo throws such an answer to a form away
            self::assertResponseStatusCodeSame(422);
            // Brought into view: the button that sent it is at the end of a long form
            self::assertStringContainsString('This is waiting for review already: 1500.', $crawler->filter('#propose-pane [role="status"][data-controller="opens-here"]')->text());
            self::assertSame('1500', $crawler->filter('input[name="propose_puzzle_changes_form[piecesCount]"]')->attr('value'), 'What was typed stays');
        }

        self::assertSame(1, $this->changeRequestCount());
    }

    public function testMoreThanFiveWaitingSuggestionsAreRefusedKindly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (range(1, 5) as $number) {
            self::proposeOtherName(PuzzleFixture::PUZZLE_1000_03, PlayerFixture::PLAYER_REGULAR, 'Name ' . $number, null);
        }

        $form = $browser->request('GET', self::URL)->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[piecesCount]'] = '1500';
        $crawler = $browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('5 of your suggestions for this puzzle are waiting for review.', $crawler->filter('#propose-pane')->text());
        self::assertSame(5, $this->changeRequestCount());
    }

    public function testThePlayerTakesTheirOwnSuggestionBack(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->proposePieces(1500);
        $own = self::proposeOtherName(PuzzleFixture::PUZZLE_1000_03, PlayerFixture::PLAYER_REGULAR, 'Moja <b>nazwa</b>', 'pl');

        // Their own reads as theirs, with the way back; the other one's has none
        $crawler = $browser->request('GET', self::URL);
        self::assertStringContainsString('Your suggestion waits for review: Moja <b>nazwa</b> (Polish).', $crawler->filter('#waiting-names [data-testid="own-waiting-value"]')->text());
        self::assertSame('take-back-' . $own, $crawler->filter('#waiting-names button')->attr('form'));
        self::assertCount(0, $crawler->filter('#waiting-piecesCount button[type="submit"]'));

        $form = $crawler->filter('#take-back-' . $own);
        self::assertCount(1, $form);
        // One thing: nothing else goes with it. "Cancel" would read as cancelling the suggestion
        self::assertSame('Take your suggestion back?', $form->attr('data-turbo-confirm'));
        self::assertSame('Keep it', $form->attr('data-question-no-words'));
        $url = (string) $form->attr('action');
        $token = ['_token' => $form->filter('input[name="_token"]')->attr('value')];
        self::assertSame(['place', 'names'], [$crawler->filter('#waiting-names button')->attr('name'), $crawler->filter('#waiting-names button')->attr('value')]);

        // In place: the line that was tapped says it, the rest of the form untouched
        $browser->request('POST', $url, [...$token, 'place' => 'names'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertResponseIsSuccessful();
        $answer = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('action="replace" target="own-waiting-names-' . $own . '"', $answer);
        self::assertStringContainsString('Your suggestion is taken back.', $answer);
        self::assertStringNotContainsString('toast', $answer, 'it would lie over the buttons');

        // A second tap, meanwhile decided: the same line says why not. A window from before the button named its part: the site's message
        $browser->request('POST', $url, [...$token, 'place' => 'names'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertStringContainsString('it can no longer be taken back', (string) $browser->getResponse()->getContent());
        $browser->request('POST', $url, [...$token, 'place' => 'elsewhere'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertStringContainsString('toast', (string) $browser->getResponse()->getContent());

        self::assertSame(['status' => 'outdated', 'outdated_reason' => 'withdrawn'], self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT status, outdated_reason FROM puzzle_change_request WHERE id = :id',
            ['id' => $own],
        ));

        // Twice (another tab), without JavaScript: said, not an error page
        $browser->request('POST', $url, $token);
        self::assertResponseRedirects(self::URL);
        self::assertStringContainsString('it can no longer be taken back', $browser->followRedirect()->filter('body')->text());
    }

    public function testTakingBackNeedsTheTokenAndTheirOwnSuggestion(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $own = self::proposeOtherName(PuzzleFixture::PUZZLE_1000_03, PlayerFixture::PLAYER_REGULAR, 'Moja nazwa', 'pl');
        $foreign = self::proposeOtherName(PuzzleFixture::PUZZLE_1000_03, PlayerFixture::PLAYER_PRIVATE, 'Il mio nome', 'it');
        $token = $browser->request('GET', self::URL)->filter('#take-back-' . $own . ' input[name="_token"]')->attr('value');

        $browser->request('POST', self::URL . '/' . $own . '/take-back');
        self::assertResponseStatusCodeSame(403);

        $browser->request('POST', self::URL . '/' . $foreign . '/take-back', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);

        self::assertSame(2, self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT COUNT(*) FROM puzzle_change_request WHERE puzzle_id = :id AND status = 'pending'",
            ['id' => PuzzleFixture::PUZZLE_1000_03],
        ));
    }

    public function testNamesAreFiledWhileTheirFieldsWait(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $this->proposePieces(1500);

        $crawler = $browser->request('GET', self::URL);
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[names][name]'] = 'Puzzle 8 - corrected name';
        $browser->submit($form);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03);
        self::assertSame(2, $this->changeRequestCount(), 'Names only are filed regardless');
    }

    public function testAPuzzleWithAWaitingDuplicateReportTakesSuggestionsAndSaysSo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // PuzzleReportFixture: PUZZLE_500_02 is reported as the same puzzle as PUZZLE_500_01, and a picture waits for it
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/suggest-change';

        foreach ([[], ['HTTP_TURBO_FRAME' => 'modal-frame']] as $server) {
            $crawler = $browser->request('GET', $url, server: $server);
            self::assertResponseIsSuccessful();
            $notice = $crawler->filter('#propose-pane [data-testid="reported-same"]');
            self::assertCount(1, $notice);
            self::assertStringContainsString('We are checking whether this is the same puzzle as Puzzle 1.', $notice->text());
            self::assertSame('/en/puzzle/' . PuzzleFixture::PUZZLE_500_01, $notice->filter('a')->attr('href'));
            self::assertSame('_top', $notice->filter('a')->attr('data-turbo-frame'));
            self::assertCount(2, $crawler->filter('[data-testid="own-waiting-value"]'), 'Their picture and their name wait');
            self::assertCount(0, $crawler->filter('[data-testid="waiting-value"]'));
            self::assertStringContainsString('Your suggestion waits for review: a new photo', $crawler->filter('#waiting-image')->text());
        }

        // The wish it was built for: another name while the report waits - and the pieces in the same go
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[names][name]'] = 'Puzzle 2 - the name on the box';
        $form['propose_puzzle_changes_form[piecesCount]'] = '520';
        $browser->submit($form);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_500_02);
        self::assertSame(1, self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT COUNT(*) FROM puzzle_change_request WHERE puzzle_id = :id AND status = 'pending' AND proposed_pieces_count = 520",
            ['id' => PuzzleFixture::PUZZLE_500_02],
        ));
    }

    public function testARefusedFormShowsItsReasonOnlyNotTheNoticeToo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/suggest-change');
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[names][name]'] = '';
        $browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorNotExists('#propose-pane [data-testid="reported-same"]');
    }

    public function testEveryFieldStaysOpenWhileAllOfThemWait(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_1000_03);
        $this->propose(
            brand: ManufacturerFixture::MANUFACTURER_TREFL === $puzzle->manufacturer?->id->toString() ? ManufacturerFixture::MANUFACTURER_RAVENSBURGER : ManufacturerFixture::MANUFACTURER_TREFL,
            piecesCount: 1500,
            eans: EanList::fromStored('4005555011897'),
            brandCodes: BrandCodeList::fromStored('RB-8'),
            photo: true,
            artists: ArtistChoices::fromSubmitted([ArtistFixture::ARTIST_CLARA]),
        );

        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertCount(6, $crawler->filter('[data-testid="waiting-value"]'));
        self::assertStringContainsString('Waiting for review: 4005555011897', $crawler->filter('#waiting-ean')->text());

        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[names][name]'] = 'Puzzle 8 - corrected name';
        $form['propose_puzzle_changes_form[piecesCount]'] = '2000';
        $form['propose_puzzle_changes_form[eans][0]'] = '4005556123452';
        $browser->submit($form);
        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03);
        self::assertSame(2, $this->changeRequestCount());
    }

    private function proposePieces(int $piecesCount): void
    {
        $this->propose(piecesCount: $piecesCount);
    }

    /**
     * A proposal of PUZZLE_1000_03 by another player, filed like the form does - every other field as the puzzle has it
     */
    private function propose(
        null|string $brand = null,
        null|int $piecesCount = null,
        null|EanList $eans = null,
        null|BrandCodeList $brandCodes = null,
        bool $photo = false,
        null|ArtistChoices $artists = null,
    ): void {
        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_1000_03);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: Uuid::uuid7()->toString(),
            puzzleId: PuzzleFixture::PUZZLE_1000_03,
            reporterId: PlayerFixture::PLAYER_PRIVATE,
            proposedName: $puzzle->name,
            proposedBrand: $brand ?? $puzzle->manufacturer?->id->toString(),
            proposedPiecesCount: $piecesCount ?? $puzzle->piecesCount,
            proposedEans: $eans ?? $puzzle->eans(),
            proposedBrandCodes: $brandCodes ?? $puzzle->brandCodes(),
            proposedPhoto: $photo ? new UploadedFile($this->boxPhoto(), 'box.jpg', 'image/jpeg', null, true) : null,
            originalAlternativeNames: $puzzle->alternativeNames(),
            originalNameLanguage: $puzzle->nameLanguage,
            proposedArtists: $artists,
        ));
    }

    public function testTheFormProposesArtistsAnExistingOneAndANewName(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_4000 . '/suggest-change';

        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        // The picker opens with the puzzle's artists, in order
        $selected = $crawler->filter('select[name="propose_puzzle_changes_form[artists][]"] option[selected]');
        self::assertSame([ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO], $selected->each(static fn (Crawler $option): string => (string) $option->attr('value')));

        $values = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form()->getPhpValues();
        self::assertIsArray($values['propose_puzzle_changes_form']);
        $values['propose_puzzle_changes_form']['artists'] = [ArtistFixture::ARTIST_MILO, 'new:Hana Vodovková'];
        $browser->request('POST', $url, $values);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_4000);
        $proposed = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT proposed_artists FROM puzzle_change_request WHERE puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_4000],
        );
        self::assertIsString($proposed);
        self::assertSame([
            ['id' => ArtistFixture::ARTIST_MILO, 'name' => ArtistFixture::ARTIST_MILO_NAME],
            ['id' => null, 'name' => 'Hana Vodovková'],
        ], json_decode($proposed, true));

        // Waiting for review now, and the picker stays
        $crawler = $browser->request('GET', $url);
        self::assertSelectorExists('select[name="propose_puzzle_changes_form[artists][]"]');
        self::assertStringContainsString('Your suggestion waits for review: Milo Inkwell, Hana Vodovková.', $crawler->filter('#waiting-artists')->text());
    }

    public function testAFormWithoutTheArtistsFieldProposesNoArtists(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_4000 . '/suggest-change';

        // A form rendered before the release that added the field: no artists, no marker - never "remove them all"
        $values = $browser->request('GET', $url)->filter('form[name="propose_puzzle_changes_form"]')->form()->getPhpValues();
        self::assertIsArray($values['propose_puzzle_changes_form']);
        self::assertIsArray($values['propose_puzzle_changes_form']['names']);
        unset($values['propose_puzzle_changes_form']['artists'], $values['propose_puzzle_changes_form']['artistsShown']);
        $values['propose_puzzle_changes_form']['names']['name'] = 'Puzzle 16 - corrected';
        $browser->request('POST', $url, $values);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_4000);
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT proposed_name, proposed_artists FROM puzzle_change_request WHERE puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_4000],
        );
        self::assertIsArray($row);
        self::assertSame('Puzzle 16 - corrected', $row['proposed_name']);
        self::assertNull($row['proposed_artists']);
    }

    public function testARefusedProposalKeepsItsPhotoForTheNextSubmit(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        // The kept photo lives in the kernel's storage - one kernel for both submits
        $browser->disableReboot();

        $crawler = $browser->request('GET', self::URL);
        // Both photos are read when they are picked, one that cannot be read is said above its area (assets/photo_drop_area.js)
        $readAtOnce = $crawler->filter('form[name="propose_puzzle_changes_form"] .file-drop-area[data-photo-read]');
        self::assertCount(2, $readAtOnce);
        self::assertStringContainsString('could not be read from your device', (string) $readAtOnce->attr('data-photo-unreadable-text'));
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[eans][0]'] = '6000-5533';
        $photoField = $form['propose_puzzle_changes_form[photo]'];
        self::assertInstanceOf(FileFormField::class, $photoField);
        $photoField->upload($this->boxPhoto());
        $crawler = $browser->submit($form);

        // Refused for the code - the photo is kept, not chosen again
        self::assertResponseStatusCodeSame(422);
        $token = $crawler->filter('input[name="photo_stash[photo]"]')->attr('value');
        self::assertNotEmpty($token);

        // The next submit sends only the token: the proposal is filed with the photo
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[eans][0]'] = '';
        $browser->submit($form);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03);
        self::assertNotNull(self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT proposed_image FROM puzzle_change_request WHERE puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_03],
        ));
    }

    public function testTheCurrentPictureTurnedIsAProposalOfItsOwn(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        // The picture lives in the kernel's storage
        $browser->disableReboot();
        self::getContainer()->get(Filesystem::class)->write('sideways.jpg', (string) file_get_contents($this->boxPhoto()));
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET image = 'sideways.jpg', image_ratio = 1.33 WHERE id = :puzzleId",
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_03],
        );

        $crawler = $browser->request('GET', self::URL);
        self::assertSelectorCount(2, '[data-controller="picture-turn"] button');

        // Nothing turned (or a full circle) changes nothing
        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[pictureTurn]'] = '360';
        $browser->submit($form);
        self::assertSame(0, $this->changeRequestCount());

        $form['propose_puzzle_changes_form[pictureTurn]'] = '90';
        $browser->submit($form);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03);
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT proposed_image, proposed_image_ratio, original_image FROM puzzle_change_request WHERE puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_03],
        );
        self::assertIsArray($row);
        self::assertIsString($row['proposed_image']);
        self::assertStringStartsWith('proposal-', $row['proposed_image']);
        self::assertEqualsWithDelta(0.75, $row['proposed_image_ratio'], 0.01);
        self::assertSame('sideways.jpg', $row['original_image']);

        // It waits for its review, as their own
        $browser->request('GET', self::URL);
        self::assertSelectorTextContains('#waiting-image', 'Your suggestion waits for review: a new photo.');
    }

    private function boxPhoto(): string
    {
        $path = sys_get_temp_dir() . '/' . uniqid('box-', true) . '.jpg';
        $image = imagecreatetruecolor(400, 300);
        assert($image !== false);
        imagejpeg($image, $path);

        return $path;
    }

    private function submit(KernelBrowser $browser, string $ean, null|string $name = null): Crawler
    {
        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="propose_puzzle_changes_form"]')->form();
        $form['propose_puzzle_changes_form[eans][0]'] = $ean;

        if ($name !== null) {
            $form['propose_puzzle_changes_form[names][name]'] = $name;
        }

        return $browser->submit($form);
    }

    private function changeRequestCount(string $puzzleId = PuzzleFixture::PUZZLE_1000_03): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT count(*) FROM puzzle_change_request WHERE puzzle_id = :puzzleId',
            ['puzzleId' => $puzzleId],
        );

        return is_numeric($count) ? (int) $count : -1;
    }
}
