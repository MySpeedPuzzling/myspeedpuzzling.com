<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\DataImport;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ConfirmImportUploaded;
use SpeedPuzzling\Web\Message\StartImport;
use SpeedPuzzling\Web\Services\DataImport\ImportFileStorage;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\DataImportFileKind;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Solved, but when?" on the pages (docs/features/data-import/columns.md "Questions"): asked on both pages that ask,
 * answered by a year of the player's own, and asked again when the column of the date changes. Every row is made up.
 */
final class UndatedSolvesScreenTest extends WebTestCase
{
    use ImportedWorkbookScenario;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
    }

    public function testTheQuestionIsAnsweredWithAYearAndAskedAgainForAnotherDateColumn(): void
    {
        $content = "ID,Name,Folder,Brand,Piece count,End date,Time\n1,Zq Undated One,Completed,Trefl,500,,0:45:10\n2,Zq Dated Two,Completed,Trefl,500,03.03.2024,0:50:00\n";
        $importId = Uuid::uuid7()->toString();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new StartImport($importId, PlayerFixture::PLAYER_REGULAR, 'export.csv', strlen($content)));
        self::getContainer()->get(Filesystem::class)->write(ImportFileStorage::objectKey(PlayerFixture::PLAYER_REGULAR, $importId, DataImportFileKind::Csv), $content);
        $bus->dispatch(new ConfirmImportUploaded($importId, PlayerFixture::PLAYER_REGULAR));
        $this->workImportsQueue();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        // The guided page: the question, "only into my collection", and a year to type
        $page = $this->browser->request('GET', '/en/import/' . $importId . '/columns');
        self::assertResponseIsSuccessful();
        $question = $page->filter('[data-testid="import-check-question"]');
        self::assertSame('undated_solves', $question->attr('data-type'));
        self::assertSame(['collection_only'], $question->filter('[data-testid="import-check-answer"]')->extract(['data-value']));
        self::assertSame('year_other[undated_solves]', $question->filter('[data-testid="import-check-year"]')->attr('name'));
        // Enter in the year box presses the form's first button: the year's, never the first answer
        self::assertSame(['answers[undated_solves]', 'other'], $question->filter('button[type="submit"]')->first()->extract(['name', 'value'])[0]);

        // The sheet's own page, with a year that is none: refused, and what was typed is still there
        $sheetId = $this->one('SELECT id FROM data_import_sheet WHERE import_id = :id', $importId);
        $url = '/en/import/' . $importId . '/sheets/' . $sheetId;
        $token = $this->browser->request('GET', $url)->filter('form[data-testid="import-sheet-form"] input[name="_token"]')->attr('value');
        $answer = static fn (string $year, array $answers): array => ['_token' => $token, 'version' => '1', 'answers' => $answers, 'year_other' => ['undated_solves' => $year]];

        // - whether "Another year" was picked or the year only typed (no script)
        foreach ([['undated_solves' => 'other'], []] as $answers) {
            $page = $this->browser->request('POST', $url, $answer('19', $answers));
            self::assertResponseStatusCodeSame(422);
            self::assertSame('19', $page->filter('[data-testid="import-question-year"]')->attr('value'));
            self::assertSame(['other'], $page->filter('[data-testid="import-question"] input[type="radio"][checked]')->extract(['value']));
        }

        // A year that was only typed is the answer
        $this->browser->request('POST', $url, $answer('2023', []));
        self::assertResponseRedirects();
        $this->workImportsQueue();
        self::assertSame(['2023', '2024-03-03'], $this->dates($importId));

        // Without the date column the answer about one row does not date the other one too: asked again
        $this->browser->request('POST', $url, ['_token' => $token, 'version' => '2', 'columns' => ['6' => '']]);
        self::assertResponseRedirects();
        $this->workImportsQueue();
        self::assertSame([null, null], $this->dates($importId));
        self::assertSame('undated_solves', $this->one("SELECT mapping -> 'questions' -> 0 ->> 'type' FROM data_import_sheet WHERE import_id = :id", $importId));

        // Another answer that was picked wins over a year left in the box
        $this->browser->request('POST', $url, ['version' => '3'] + $answer('2021', ['undated_solves' => 'collection_only']));
        self::assertResponseRedirects();
        $this->workImportsQueue();
        self::assertSame([null, null], $this->dates($importId));
    }

    private function one(string $sql, string $importId): string
    {
        $value = self::getContainer()->get(Connection::class)->fetchOne($sql, ['id' => $importId]);
        self::assertIsString($value);

        return $value;
    }

    /**
     * @return list<mixed>
     */
    private function dates(string $importId): array
    {
        return self::getContainer()->get(Connection::class)->fetchFirstColumn("SELECT parsed ->> 'date' FROM data_import_row WHERE import_id = :id AND row_number > 1 ORDER BY row_number", ['id' => $importId]);
    }
}
