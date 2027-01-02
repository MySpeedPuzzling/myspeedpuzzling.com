<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Unlisted;

use SpeedPuzzling\Web\Tests\MessageHandler\DataImport\UnlistedScenario;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolve;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;

/**
 * "Add a solve", "Edit" and "Delete" on the page of a puzzle only the player sees (docs/features/data-import/
 * unlisted-puzzles.md "A solve by hand"), as a browser drives them. Who may open them: also UnlistedPuzzlesPagesTest.
 */
final class UnlistedSolvePagesTest extends WebTestCase
{
    use UnlistedScenario;

    public function testAddEditAndDeleteFromThePuzzlesOwnPage(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $owner = $this->seedPairingPlayer('solve-pages');
        $kept = $this->keepByHand($owner, 'Zq Solve Numbat Meadow');
        $page = '/en/unlisted-puzzles/' . $kept;
        TestingLogin::asPlayer($browser, $owner->id->toString());

        $crawler = $browser->request('GET', $page);
        self::assertSame($page . '/solves/new', $crawler->filter('[data-testid="unlisted-add-solve"]')->attr('href'));
        $crawler = $browser->request('GET', $page . '/solves/new');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('noindex', (string) $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('Only you see this solve.', $crawler->filter('[data-testid="unlisted-solve-only-you"]')->text());
        self::assertStringContainsString('Zq Solve Numbat Meadow', $crawler->filter('[data-testid="unlisted-solve-page"]')->text());
        // Today is filled in, and nothing has to be
        self::assertNotSame('', (string) $crawler->filter('input[name="unlisted_solve[finishedAt]"]')->attr('value'));
        self::assertCount(0, $crawler->filter('[data-testid="unlisted-solve-form"] [required]'));
        // Back loses nothing: every field is kept, and says what it holds when nobody touched it
        $today = $crawler->filter('input[name="unlisted_solve[finishedAt]"]')->attr('value');
        self::assertSame([
            ['unlisted_solve[timeHours]', 'unlisted-solve-' . $kept . '-hours', '0', '0'],
            ['unlisted_solve[timeMinutes]', 'unlisted-solve-' . $kept . '-minutes', '0', '0'],
            ['unlisted_solve[timeSeconds]', 'unlisted-solve-' . $kept . '-seconds', '0', '0'],
            ['unlisted_solve[finishedAt]', 'unlisted-solve-' . $kept . '-day', $today, $today],
            ['unlisted_solve[people]', 'unlisted-solve-' . $kept . '-people', '', ''],
            ['unlisted_solve[firstAttempt]', 'unlisted-solve-' . $kept . '-first_try', '', '1'],
            ['unlisted_solve[comment]', 'unlisted-solve-' . $kept . '-comment', '', ''],
        ], $crawler->filter('[data-controller="kept-words"]')->extract(['name', 'data-kept-words-place-value', 'data-kept-words-fresh-value', 'value']));

        // --- Refused, with what was typed still there ---
        $crawler = $browser->submit($this->form($crawler, ['timeMinutes' => '75', 'finishedAt' => '01.01.2090', 'people' => 'Zq Anna']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Zq Anna', $crawler->filter('input[name="unlisted_solve[people]"]')->attr('value'));
        self::assertCount(1, $crawler->filter('input[name="unlisted_solve[finishedAt]"][data-kept-words-with-the-rest-value="true"]'));
        self::assertCount(7, $crawler->filter('[data-kept-words-refused-at-value]'), 'The words are kept again');
        self::assertNull($crawler->filter('input[name="unlisted_solve[finishedAt]"]')->attr('data-kept-words-fresh-value'), 'The day is the one typed');
        self::assertStringContainsString('This date is in the future.', $crawler->filter('[data-testid="unlisted-solve-form"]')->text());
        self::assertSame([], $this->unlistedResults($kept));

        // --- With a time, two people with them ---
        $browser->submit($this->form($crawler, ['timeHours' => '1', 'timeMinutes' => '2', 'timeSeconds' => '3', 'finishedAt' => '05.03.2024', 'people' => 'Zq Anna, Zq Ben', 'comment' => 'Zq words']));
        self::assertResponseRedirects($page, 303);
        $crawler = $browser->followRedirect();
        $solve = $crawler->filter('[data-testid="unlisted-result"]');
        self::assertStringContainsString('01:02:03', $solve->text());
        self::assertStringContainsString('Zq Anna, Zq Ben', $solve->text());
        self::assertStringContainsString('5 Mar 2024', $solve->text());
        self::assertStringContainsString('Saved. Only you see this solve.', $crawler->filter('body')->text());

        // --- Relaxed, without a time: everything empty but the day ---
        $browser->submit($this->form($browser->request('GET', $page . '/solves/new'), ['finishedAt' => '06.03.2024']));
        self::assertResponseRedirects($page, 303);
        // The same again is said, not saved
        $crawler = $browser->submit($this->form($browser->request('GET', $page . '/solves/new'), ['finishedAt' => '06.03.2024']));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This solve is here already', $crawler->filter('[data-testid="unlisted-solve-form"]')->text());
        self::assertSame([3723, null], array_column($this->unlistedResults($kept), 'seconds_to_solve'));

        // --- Edit: what was saved stands in the form, and the date can be taken away ---
        $crawler = $browser->request('GET', $page);
        self::assertCount(2, $crawler->filter('[data-testid="unlisted-solve-menu"]'));
        $crawler = $browser->request('GET', (string) $crawler->filter('[data-testid="unlisted-solve-edit"]')->last()->attr('href'));
        self::assertResponseIsSuccessful();
        $id = explode('/', (string) $crawler->getUri())[7];
        $before = $this->pairingDatabase()->fetchAssociative('SELECT seconds_to_solve FROM unlisted_result WHERE id = :id', ['id' => $id]);
        self::assertIsArray($before);
        self::assertSame($before['seconds_to_solve'] === null ? '0' : '1', $crawler->filter('input[name="unlisted_solve[timeHours]"]')->attr('value'));
        self::assertCount(0, $crawler->filter('[data-controller~="kept-words"]'));
        $browser->submit($this->form($crawler, ['timeHours' => '2', 'timeMinutes' => '0', 'timeSeconds' => '0', 'finishedAt' => '', 'people' => '', 'comment' => '']));
        self::assertResponseRedirects($page, 303);
        self::assertSame(
            ['seconds_to_solve' => 7200, 'solved_on' => null, 'puzzling_type' => 'solo', 'comment' => null],
            $this->pairingDatabase()->fetchAssociative('SELECT seconds_to_solve, solved_on, puzzling_type, comment FROM unlisted_result WHERE id = :id', ['id' => $id]),
        );

        // --- Delete asks in the page; without the token nothing goes ---
        $crawler = $browser->request('GET', $page);
        $delete = $crawler->filter('form[action="' . $page . '/solves/' . $id . '/delete"]');
        self::assertNotSame('', (string) $delete->attr('data-turbo-confirm'));
        $browser->request('POST', $page . '/solves/' . $id . '/delete');
        self::assertResponseStatusCodeSame(403);
        self::assertCount(2, $this->unlistedResults($kept));
        $browser->submit($delete->form());
        self::assertResponseRedirects($page, 303);
        self::assertCount(1, $this->unlistedResults($kept));
    }

    public function testWhoMayOpenThemAndWhenThePuzzleIsMatched(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $owner = $this->seedPairingPlayer('solve-rights');
        $other = $this->seedPairingPlayer('solve-rights-other');
        $kept = $this->keepByHand($owner, 'Zq Solve Bilby Coast');
        $page = '/en/unlisted-puzzles/' . $kept;
        $this->typeSolve($owner, $kept, new UnlistedSolve(3000));
        $this->typeSolve($owner, $kept, new UnlistedSolve(2900, '2024-03-01'));
        $ids = [];

        foreach ($this->unlistedResults($kept) as $result) {
            self::assertIsInt($result['seconds_to_solve']);
            self::assertIsString($result['id']);
            $ids[$result['seconds_to_solve']] = $result['id'];
        }

        $addresses = [
            ['GET', $page . '/solves/new'], ['POST', $page . '/solves/new'],
            ['GET', $page . '/solves/' . $ids[3000] . '/edit'], ['POST', $page . '/solves/' . $ids[3000] . '/edit'],
            ['POST', $page . '/solves/' . $ids[3000] . '/delete'],
        ];

        foreach ([null, $other->id->toString()] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($addresses as [$method, $address]) {
                $browser->request($method, $address);
                self::assertResponseStatusCodeSame(404, $method . ' ' . $address);
            }
        }

        // Matched: the real one has no list any more, the undated one can still get its date, a new one belongs elsewhere
        $catalogue = $this->seedCataloguePuzzle('Zq Solve Bilby Coast Shown', 1000, $this->seedBrand('Zqsolve'));
        $this->pairUnlisted($owner, $kept, $catalogue);
        TestingLogin::asPlayer($browser, $owner->id->toString());
        $crawler = $browser->request('GET', $page);
        self::assertCount(0, $crawler->filter('[data-testid="unlisted-add-solve"]'));
        self::assertSame([$page . '/solves/' . $ids[3000] . '/edit'], $crawler->filter('[data-testid="unlisted-solve-edit"]')->each(static fn (Crawler $link): string => (string) $link->attr('href')));
        self::assertStringContainsString('Add the date, then try to add it again.', $crawler->filter('[data-testid="unlisted-result-reason"]')->text());
        $browser->request('GET', $page . '/solves/new');
        self::assertResponseRedirects($page, 303);
        $browser->request('GET', $page . '/solves/' . $ids[2900] . '/edit');
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', $page . '/solves/' . $ids[3000] . '/edit');
        self::assertResponseIsSuccessful();
    }

    /**
     * @param array<string, string> $fields
     */
    private function form(Crawler $page, array $fields): Form
    {
        $form = $page->filter('form[data-testid="unlisted-solve-form"]')->form();

        foreach ($fields as $field => $value) {
            $form->setValues(['unlisted_solve[' . $field . ']' => $value]);
        }

        return $form;
    }
}
