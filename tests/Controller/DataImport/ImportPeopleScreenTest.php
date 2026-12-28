<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\DataImport;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\DataImportNotFound;
use SpeedPuzzling\Web\Message\DecideImportPerson;
use SpeedPuzzling\Web\Tests\MessageHandler\DataImport\ImportAddingScenario;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\DataImport\ImportPersonChoice;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "People in your file" (docs/features/data-import/people.md): the page of an import's people and the answer about
 * one of them - the owner's only, a POST with its token, a redirect when taken and a 422 when not.
 */
final class ImportPeopleScreenTest extends WebTestCase
{
    use ImportAddingScenario;
    use TurboStreamAnswers;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testThePageListsThePeopleTakesAnAnswerAndRefusesWhatItCanNotTake(): void
    {
        $importer = $this->seedPairingPlayer('peoplepage');
        $partner = $this->seedPairingPlayer('peoplepartner');
        $friend = $this->seedPairingPlayer('peoplefriend');
        $other = $this->seedPairingPlayer('peopleother');
        $this->database->update('player', ['name' => 'Zq Pagefriend'], ['id' => $friend->id->toString()]);
        $this->database->update('player', ['name' => 'Zq Pagepartner'], ['id' => $partner->id->toString()]);
        $this->database->update('player', ['favorite_players' => json_encode([$friend->id->toString()])], ['id' => $importer->id->toString()]);
        $brand = $this->seedBrand('Zqpage');
        $this->seedCataloguePuzzle('Zq Page Harbour', 1000, $brand);
        $this->seedCataloguePuzzle('Zq Page Meadow', 1000, $brand);

        [$import, $sheet] = $this->importOf($importer);
        $this->resultRow($import, $sheet, 'Zq Page Harbour', 1000, 'Zqpage', '2024-03-01', 5400, ['type' => 'duo', 'people' => ['#' . $partner->code]]);
        $this->resultRow($import, $sheet, 'Zq Page Harbour', 1000, 'Zqpage', '2024-03-05', 5450, ['type' => 'duo', 'people' => ['#' . $partner->code]]);
        $nameRow = $this->resultRow($import, $sheet, 'Zq Page Meadow', 1000, 'Zqpage', '2024-03-02', 5500, ['type' => 'duo', 'people' => ['zq pagefriend']]);
        $this->pair($import);
        $importId = $import->id->toString();
        $this->database->executeStatement('UPDATE data_import_sheet SET parsed_version = 1, mapping_version = 1 WHERE import_id = :id', ['id' => $importId]);
        $path = '/en/import/' . $importId . '/people';

        // Signed out: to the sign-in page. Somebody else: not found
        $this->browser->request('GET', $path);
        self::assertResponseRedirects();
        TestingLogin::asPlayer($this->browser, $other->id->toString());
        $this->browser->request('GET', $path);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($this->browser, $importer->id->toString());
        $crawler = $this->browser->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('noindex', (string) $this->browser->getResponse()->getContent());
        $people = $crawler->filter('[data-testid="import-person"]');
        // The most named first: the code that became the player by itself, then the name - a guest, with the
        // importing player's own favourite of that name offered
        self::assertSame(
            [[$partner->code, 'player', 'code', '2', $partner->id->toString()], ['zq pagefriend', 'guest', 'default', '1', '']],
            $people->each(static fn ($person): array => [$person->attr('data-name'), $person->attr('data-choice'), $person->attr('data-how'), $person->attr('data-rows'), $person->attr('data-player')]),
        );
        self::assertStringContainsString('Zq Pagepartner - found by the player code in your file', $people->eq(0)->filter('[data-testid="import-person-state"]')->text());
        self::assertCount(2, $people->eq(0)->filter('[data-testid="add-row"]'));
        self::assertSame([[$friend->id->toString(), 'true']], $people->eq(1)->filter('[data-testid="import-person-suggestion"]')->each(static fn ($suggestion): array => [$suggestion->attr('data-player'), $suggestion->attr('data-exact')]));
        self::assertCount(0, $crawler->filter('[data-testid="import-people-added-note"]'));
        $token = $crawler->filter('input[name="_token"]')->first()->attr('value');
        $personId = substr((string) $people->eq(1)->attr('id'), strlen('person-'));

        // Without its token: refused before anything is read
        $this->browser->request('POST', $path, ['person' => $personId, 'answer' => $friend->id->toString()]);
        self::assertResponseStatusCodeSame(403);

        // A code nobody has - and a player who was not offered: nothing written, the page again with a 422
        foreach ([['answer' => 'code', 'code' => '#zz9zz9'], ['answer' => $other->id->toString()], ['answer' => 'nonsense']] as $fields) {
            $crawler = $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, ...$fields]);
            self::assertResponseStatusCodeSame(422);
            self::assertCount(1, $crawler->filter('#person-' . $personId . ' [data-testid="import-person-refused"]'));
            self::assertSame('guest', $crawler->filter('#person-' . $personId)->attr('data-choice'));
        }

        // Somebody else can not answer for this import - the handler says "not found"
        try {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new DecideImportPerson($importId, $other->id->toString(), $personId, ImportPersonChoice::Guest));
            self::fail('Another player decided about a person of the import.');
        } catch (DataImportNotFound) {
            self::assertSame('guest', $this->database->fetchOne('SELECT choice FROM data_import_person WHERE id = :id', ['id' => $personId]));
        }

        // The friend offered: taken, a redirect back to the person
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, 'answer' => $friend->id->toString()]);
        self::assertResponseRedirects($path . '#person-' . $personId);
        $crawler = $this->browser->followRedirect();
        self::assertSame(['player', 'player', $friend->id->toString()], [$crawler->filter('#person-' . $personId)->attr('data-choice'), $crawler->filter('#person-' . $personId)->attr('data-how'), $crawler->filter('#person-' . $personId)->attr('data-player')]);

        // A typed code works too, with or without its sign - and "that is me"
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, 'answer' => 'code', 'code' => strtoupper($partner->code)]);
        self::assertResponseRedirects();
        self::assertSame($partner->id->toString(), $this->database->fetchOne('SELECT player_id FROM data_import_person WHERE id = :id', ['id' => $personId]));
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, 'answer' => 'me']);
        self::assertResponseRedirects();
        self::assertSame('me', $this->database->fetchOne('SELECT choice FROM data_import_person WHERE id = :id', ['id' => $personId]));

        // Back to a guest, added - then mapped: the added result is not rewritten, the page says so and offers the
        // consent flow of "Pairs & teams" for the guest that is on the result
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, 'answer' => 'guest']);
        $this->addAndWork($importId, $importer->id->toString());
        $resultId = $this->rowNow($nameRow)['solving_time_id'];
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, 'answer' => $friend->id->toString()]);
        $crawler = $this->browser->request('GET', $path);
        self::assertCount(1, $crawler->filter('[data-testid="import-people-added-note"]'));
        $ask = $crawler->filter('#person-' . $personId . ' [data-testid="import-person-ask"]');
        self::assertSame('/en/pairs-and-teams/guests/link', $ask->attr('action'));
        self::assertSame(['g:zq pagefriend', $friend->code], [$ask->filter('input[name="guest"]')->attr('value'), $ask->filter('input[name="code"]')->attr('value')]);
        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM puzzling_team_member member INNER JOIN puzzle_solving_time result ON result.puzzling_team_id = member.team_id WHERE result.id = :id AND member.player_id = :friend', ['id' => $resultId, 'friend' => $friend->id->toString()]));

        // The existing flow takes it from there: the friend is asked
        $this->browser->submit($ask->selectButton($ask->filter('button')->text())->form());
        self::assertResponseRedirects();
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM guest_link_request WHERE target_id = :id', ['id' => $friend->id->toString()]));

        // The partner reads their one notification - in every language the page exists in
        TestingLogin::asPlayer($this->browser, $partner->id->toString());
        $crawler = $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $told = $crawler->filter('[data-testid="import-partner-notification"]');
        self::assertCount(1, $told);
        self::assertSame('2', $told->attr('data-results'));
        self::assertStringContainsString('added 2 results with you from a spreadsheet.', $told->text());
        self::assertStringNotContainsString('results.xlsx', (string) $this->browser->getResponse()->getContent());

        // "These are not mine - take me off them": one action on that notification, with its token
        $leave = $told->filter('[data-testid="import-partner-leave"]');
        self::assertSame('/en/imported-results/' . $importer->id->toString() . '/leave', $leave->attr('action'));
        self::assertSame([null, null], [$leave->attr('data-turbo'), $leave->attr('onsubmit')], 'Turbo sends it and asks first');
        $this->browser->request('POST', '/en/imported-results/' . $importer->id->toString() . '/leave');
        self::assertResponseStatusCodeSame(403);
        $this->browser->submit($leave->selectButton('These are not mine - take me off them')->form());
        self::assertResponseRedirects('/en/notifications');
        self::assertStringContainsString('You were taken off 2 results.', $this->browser->followRedirect()->text());
        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM puzzling_team_member member INNER JOIN puzzle_solving_time result ON result.puzzling_team_id = member.team_id WHERE member.player_id = :partner AND result.player_id = :importer', ['partner' => $partner->id->toString(), 'importer' => $importer->id->toString()]));
        self::assertSame(3, $this->pairingCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :importer', ['importer' => $importer->id->toString()]));

        TestingLogin::asPlayer($this->browser, $importer->id->toString());

        // The next file: the name answered before is offered ("still right?"), a guest until one tap says yes - and
        // the partner who took themself off is a guest the page can not tell from an unknown code
        [$next, $nextSheet] = $this->importOf($importer);
        $this->resultRow($next, $nextSheet, 'Zq Page Meadow', 1000, 'Zqpage', '2024-06-01', 6000, ['type' => 'duo', 'people' => ['Zq Pagefriend']]);
        $this->resultRow($next, $nextSheet, 'Zq Page Meadow', 1000, 'Zqpage', '2024-06-02', 6100, ['type' => 'duo', 'people' => ['#' . $partner->code]]);
        $this->pair($next);
        $nextPath = '/en/import/' . $next->id->toString() . '/people';
        $this->database->executeStatement('UPDATE data_import_sheet SET parsed_version = 1, mapping_version = 1 WHERE import_id = :id', ['id' => $next->id->toString()]);
        $crawler = $this->browser->request('GET', $nextPath);
        self::assertSame(['guest', 'guest'], $crawler->filter('[data-testid="import-person"]')->each(static fn ($person): string => (string) $person->attr('data-choice')));
        $offer = $crawler->filter('[data-testid="import-person-remembered"]');
        self::assertSame(['player', $friend->id->toString()], [$offer->attr('data-remembered'), $offer->attr('data-player')]);
        self::assertStringContainsString('Last time “Zq Pagefriend” was Zq Pagefriend - still right?', $offer->text());
        // What an earlier file remembered is offered - the answer that is selected is the stored one: a guest
        self::assertSame(['guest'], $crawler->filter('[data-testid="import-person"][data-name="Zq Pagefriend"] input[type="radio"][checked]')->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));
        $this->browser->submit($offer->selectButton('Yes, still right')->form());
        self::assertResponseRedirects();
        $crawler = $this->browser->followRedirect();
        self::assertCount(0, $crawler->filter('[data-testid="import-person-remembered"]'));
        self::assertSame($friend->id->toString(), $crawler->filter('[data-testid="import-person"][data-name="Zq Pagefriend"]')->attr('data-player'));

        foreach (['cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $crawler = $this->browser->request('GET', '/' . $locale . '/import/' . $importId . '/people');
            self::assertResponseIsSuccessful($locale);
            self::assertCount(2, $crawler->filter('[data-testid="import-person"]'), $locale);
            self::assertStringNotContainsString('data_import.', (string) $crawler->filter('[data-testid="import-people-page"]')->text(), $locale);
        }
    }

    /**
     * Answers in place (docs/features/data-import/people.md "Answers in place"): to Turbo the answer is the person's
     * card as it stands after it - what is written is what the redirect's answer writes.
     */
    public function testAnAnswerAboutAPersonIsShownInPlaceAndWritesTheSame(): void
    {
        $importer = $this->seedPairingPlayer('peopleinplace');
        $friend = $this->seedPairingPlayer('peopleinplacefriend');
        $other = $this->seedPairingPlayer('peopleinplaceother');
        $this->database->update('player', ['name' => 'Zq Placefriend'], ['id' => $friend->id->toString()]);
        $this->database->update('player', ['favorite_players' => json_encode([$friend->id->toString()])], ['id' => $importer->id->toString()]);
        $brand = $this->seedBrand('Zqplace');
        $this->seedCataloguePuzzle('Zq Place Harbour', 1000, $brand);

        [$import, $sheet] = $this->importOf($importer);
        $this->resultRow($import, $sheet, 'Zq Place Harbour', 1000, 'Zqplace', '2024-03-01', 5400, ['type' => 'duo', 'people' => ['zq placefriend']]);
        $this->resultRow($import, $sheet, 'Zq Place Harbour', 1000, 'Zqplace', '2024-03-02', 5500, ['type' => 'duo', 'people' => ['zq somebody else']]);
        $this->pair($import);
        $importId = $import->id->toString();
        $this->database->executeStatement('UPDATE data_import_sheet SET parsed_version = 1, mapping_version = 1 WHERE import_id = :id', ['id' => $importId]);
        $path = '/en/import/' . $importId . '/people';

        TestingLogin::asPlayer($this->browser, $importer->id->toString());
        $crawler = $this->browser->request('GET', $path);
        self::assertResponseIsSuccessful();
        // The screen is under the script, every answer form is marked for it, and the line that stays in view is empty
        self::assertCount(1, $crawler->filter('[data-testid="import-people-page"][data-controller="data-import-answers"]'));
        self::assertCount(2, $crawler->filter('#import-people-list > [data-testid="import-person"]'));
        self::assertCount(0, $crawler->filter('form[action="' . $path . '"]:not([data-import-answer])'));
        self::assertSame('', trim($crawler->filter('#import-answer-said')->text()));
        $token = $crawler->filter('input[name="_token"]')->first()->attr('value');
        $friendCard = $crawler->filter('[data-testid="import-person"][data-name="zq placefriend"]');
        $personId = substr((string) $friendCard->attr('id'), strlen('person-'));
        $otherPersonId = substr((string) $crawler->filter('[data-testid="import-person"][data-name="zq somebody else"]')->attr('id'), strlen('person-'));

        // Not taken (a code nobody has, a player who was not offered): the card again with why - nothing written
        foreach ([['answer' => 'code', 'code' => '#zz9zz9'], ['answer' => $other->id->toString()]] as $fields) {
            $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, ...$fields], server: self::AS_TURBO);
            $streams = self::streams($this->browser);
            self::assertSame(['person-' . $personId, 'import-people-remembered', 'import-answer-said'], array_keys($streams));
            self::assertSame('replace', $streams['person-' . $personId]['action']);
            $card = $streams['person-' . $personId]['part']->filter('#person-' . $personId);
            self::assertCount(1, $card->filter('[data-testid="import-person-refused"][role="alert"]'));
            self::assertSame('guest', $card->attr('data-choice'));
            self::assertSame('', trim($streams['import-answer-said']['html']));
            self::assertSame('guest', $this->database->fetchOne('SELECT choice FROM data_import_person WHERE id = :id', ['id' => $personId]));
        }

        // A code that arrives with no answer at all is the code answer (typing a code selects its radio on the page
        // - the script) - refused here, with the typed code kept in its field and its answer selected
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, 'code' => '#zz9zz9'], server: self::AS_TURBO);
        $card = self::streams($this->browser)['person-' . $personId]['part']->filter('#person-' . $personId);
        self::assertCount(1, $card->filter('[data-testid="import-person-refused"]'));
        self::assertSame('#zz9zz9', $card->filter('[data-testid="import-person-code"]')->attr('value'));
        self::assertSame(['code'], $card->filter('input[type="radio"][checked]')->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));
        self::assertSame('code', $card->filter('[data-testid="import-person-code"]')->attr('data-import-answers-picks'));

        // ... and taken with a code somebody has: the card in place is the card a reload shows - the code in its
        // field, its answer selected
        // The radio that is chosen wins: "keep as a guest" with the refused code still in its field is a guest - it
        // is not refused again -, and the field comes back empty
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, 'answer' => 'guest', 'code' => '#zz9zz9'], server: self::AS_TURBO);
        $card = self::streams($this->browser)['person-' . $personId]['part']->filter('#person-' . $personId);
        self::assertCount(0, $card->filter('[data-testid="import-person-refused"]'));
        self::assertSame(['guest', ''], [$card->attr('data-choice'), (string) $card->filter('[data-testid="import-person-code"]')->attr('value')]);
        self::assertSame(['guest'], $card->filter('input[type="radio"][checked]')->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));

        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, 'answer' => 'code', 'code' => '#' . $other->code], server: self::AS_TURBO);
        $card = self::streams($this->browser)['person-' . $personId]['part']->filter('#person-' . $personId);
        $state = static fn (Crawler $card): array => [$card->attr('data-choice'), $card->attr('data-player'), $card->filter('[data-testid="import-person-code"]')->attr('value'), $card->filter('input[type="radio"][checked]')->each(static fn (Crawler $radio): string => (string) $radio->attr('value'))];
        self::assertSame(['player', $other->id->toString(), '#' . strtoupper($other->code), ['code']], $state($card));
        self::assertSame($state($card), $state($this->browser->request('GET', $path)->filter('#person-' . $personId)));
        self::assertSame($other->id->toString(), $this->database->fetchOne('SELECT player_id FROM data_import_person WHERE id = :id', ['id' => $personId]));

        // Taken: that person's card as it stands now - the other card is not sent - and "Saved." in view
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, 'answer' => $friend->id->toString()], server: self::AS_TURBO);
        $streams = self::streams($this->browser);
        self::assertArrayNotHasKey('person-' . $otherPersonId, $streams);
        self::assertArrayNotHasKey('import-people-list', $streams);
        $card = $streams['person-' . $personId]['part']->filter('#person-' . $personId);
        self::assertSame(['player', 'player', $friend->id->toString()], [$card->attr('data-choice'), $card->attr('data-how'), $card->attr('data-player')]);
        self::assertCount(0, $card->filter('[data-testid="import-person-refused"]'));
        self::assertCount(1, $card->filter('form[data-import-answer][data-testid="import-person-form"]'));
        self::assertCount(1, $card->filter('[data-testid="add-row"]'));
        self::assertSame('Saved.', trim($streams['import-answer-said']['part']->filter('[data-testid="import-answer-said-text"]')->text()));
        self::assertCount(0, $streams['import-answer-said']['part']->filter('form'));
        self::assertSame(['player', $friend->id->toString()], [$this->database->fetchOne('SELECT choice FROM data_import_person WHERE id = :id', ['id' => $personId]), $this->database->fetchOne('SELECT player_id FROM data_import_person WHERE id = :id', ['id' => $personId])]);

        // "That is me", in place - and the same answer without Turbo is the redirect to the person, as before
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $otherPersonId, 'answer' => 'me'], server: self::AS_TURBO);
        $card = self::streams($this->browser)['person-' . $otherPersonId]['part']->filter('#person-' . $otherPersonId);
        self::assertSame('me', $card->attr('data-choice'));
        self::assertSame(['me'], $card->filter('input[type="radio"][checked]')->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));
        self::assertSame('me', $this->database->fetchOne('SELECT choice FROM data_import_person WHERE id = :id', ['id' => $otherPersonId]));
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $otherPersonId, 'answer' => 'guest']);
        self::assertResponseRedirects($path . '#person-' . $otherPersonId);
        self::assertSame('guest', $this->database->fetchOne('SELECT choice FROM data_import_person WHERE id = :id', ['id' => $otherPersonId]));
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, 'answer' => 'code', 'code' => '#zz9zz9']);
        self::assertResponseStatusCodeSame(422);

        // The one answer that is about all of them: every card
        $this->browser->request('POST', $path, ['_token' => $token, 'answer' => 'remembered_all'], server: self::AS_TURBO);
        $streams = self::streams($this->browser);
        self::assertSame('update', $streams['import-people-list']['action']);
        self::assertCount(2, $streams['import-people-list']['part']->filter('[data-testid="import-person"]'));
        self::assertSame('remove', $streams['import-people-remembered']['action']);

        // Somebody else's import, and a form without its token: refused with Turbo too
        $this->browser->request('POST', $path, ['person' => $personId, 'answer' => 'guest'], server: self::AS_TURBO);
        self::assertResponseStatusCodeSame(403);
        TestingLogin::asPlayer($this->browser, $other->id->toString());
        $this->browser->request('POST', $path, ['_token' => $token, 'person' => $personId, 'answer' => 'guest'], server: self::AS_TURBO);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('player', $this->database->fetchOne('SELECT choice FROM data_import_person WHERE id = :id', ['id' => $personId]));
    }
}
