<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\Message\RemoveRankingImportedPoints;
use SpeedPuzzling\Web\Message\ShowRankingImportedNames;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\RankingData;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\WithRankingData;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEventCounts;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * A ranking over time as its organiser and its visitors meet it (docs/features/leagues/ranking.md): created in "Leagues",
 * set up, filled from a list and from results, put in order, published.
 */
final class RankingPagesTest extends WebTestCase
{
    use WithRankingData;

    private KernelBrowser $browser;
    private RankingData $data;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->data = $this->rankingData();
    }

    public function testARankingIsCreatedWhereLeaguesAreAndItsRulesAreSeenBeforeTheyAreSaved(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $autumn = $this->data->event('Autumn', '2026-09-05 10:00:00', ['Robin Vale' => 1700]);
        $this->organiser();

        $crawler = $this->get('/en/new-league?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertCount(2, $crawler->filter('[data-league-new-kind] input[type=radio]'));
        $form = $crawler->filter('[data-league-new-form]')->form();
        $prefix = $form->getName();
        $this->browser->submit($form, [$prefix . '[kind]' => 'rolling', $prefix . '[name]' => 'Riverbend Ranking']);
        self::assertResponseStatusCodeSame(303, $this->text());
        $crawler = $this->browser->followRedirect();

        // Straight to the rules. "See the table" answers with it and saves nothing
        $form = $crawler->filter('[data-ranking-settings]')->form();
        $name = $form->getName();
        $rules = [$name . '[scoring]' => 'points_field_size', $name . '[period]' => 'last_months', $name . '[periodParams][last_months][months]' => '24', $name . '[needed]' => '2'];
        $crawler = $this->browser->submit($crawler->filter('[data-ranking-see-table]')->form(), $rules);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Robin Vale', $crawler->filter('[data-ranking-preview-rows] li')->first()->text());
        self::assertStringContainsString('3', $crawler->filter('[data-ranking-preview-rows] li')->first()->text());

        // Saved, with the autumn round left out
        $form = $crawler->filter('[data-ranking-settings]')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values[$name]);
        self::assertIsArray($values[$name]['rounds']);
        self::assertCount(2, $values[$name]['rounds']);
        $values[$name]['rounds'] = array_values(array_filter($values[$name]['rounds'], static fn (mixed $round): bool => $round !== $autumn['round']));
        unset($values['preview']);
        $this->browser->request('POST', $form->getUri(), $values);
        self::assertResponseStatusCodeSame(303, $this->text());
        $this->browser->followRedirect();
        self::assertSelectorNotExists('[data-ranking-settings-preview]');

        $crawler = $this->get('/en/my-leagues');
        $manage = $crawler->filter('a[href*="/en/manage-ranking/"]')->first()->attr('href');
        self::assertNotNull($manage, 'a ranking stands among the leagues');
        $rankingId = basename($manage);
        self::assertSame(['2026-03-07 Kim Marsh -> P1: 1', '2026-03-07 Robin Vale -> P2: 2'], $this->data->lines($rankingId));
        self::assertSame(2, $this->data->league($rankingId)->rankingRules()->count->params['minWeeks'] ?? null);
    }

    public function testAListIsLookedAtThenAddedAndTheSameFileReplacesItsOwnLines(): void
    {
        $spring = $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => ['seconds' => 1800, 'country' => 'cz']]);
        $ranking = $this->data->ranking(RankingData::rules(needed: 2));
        $this->organiser();

        $crawler = $this->upload($ranking, "Name;Event;Date;Points;Place;Participants;Country;Note\n"
            . "Robin Vale;Winter;5.12.2025;40,5;2;60;cz;A long road\n"
            . "Kim Marsh;Winter;5.12.2025;30;;;;\n"
            . "Anna;Winter;5.12.2025;20;;;;\n"
            . "Zoe Field;Winter;31.2.2026;10;;;;\n"
            . "Robin Vale;Winter;5.12.2025;5;;;;\n");
        self::assertCount(1, $crawler->filter('[data-ranking-refused] li'));
        self::assertStringContainsString('31.2.2026', $crawler->filter('[data-ranking-refused]')->text());
        // The first name only starts a person of its own; the second Robin of one event is another one
        self::assertCount(4, $crawler->filter('[data-ranking-preview-lines] li'));
        self::assertSame(1, $this->linesOf($ranking), 'nothing is added before the organiser says so');

        $apply = $crawler->filter('[data-ranking-import-apply]')->form();
        $this->browser->submit($apply, ['names_may_be_shown' => '1']);
        self::assertResponseStatusCodeSame(303, $this->text());
        self::assertSame(5, $this->linesOf($ranking));

        // A second tap on the same button adds nothing twice
        $this->browser->submit($apply);
        self::assertSame(5, $this->linesOf($ranking));

        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/points');
        self::assertCount(1, $crawler->filter('[data-ranking-imports] li'));

        // Hardly anything of the old list is in it, so it is asked and not guessed; in its place, the round's line stays
        $crawler = $this->upload($ranking, "Name;Event;Date;Points\nKim Marsh;Winter;5.12.2025;35\n");
        self::assertCount(0, $crawler->filter('[data-ranking-replaces]'));
        $this->browser->submit($crawler->filter('[data-ranking-next-to] button')->form());
        $crawler = $this->browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-ranking-replaces]'));
        self::assertSame('3', $crawler->filter('[data-ranking-gone]')->attr('data-ranking-gone'));
        $this->browser->submit($crawler->filter('[data-ranking-import-apply]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertSame(2, $this->linesOf($ranking));

        // Another list beside it, taken out again
        $crawler = $this->upload($ranking, "Who;What;When;Pts\nSam Reed;Summer;2026-07-04;12\n", 'another.csv');
        self::assertCount(1, $crawler->filter('[data-ranking-missing-columns]'));
        $this->browser->submit($crawler->filter('[data-ranking-import-choices]')->form(), ['columns[name]' => '0', 'columns[event]' => '1', 'columns[day]' => '2', 'columns[points]' => '3']);
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();
        self::assertCount(0, $crawler->filter('[data-ranking-replaces]'));
        $this->browser->submit($crawler->filter('[data-ranking-import-apply]')->form());
        self::assertSame(3, $this->linesOf($ranking));
        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/points');
        $this->browser->submit($crawler->filter('[data-ranking-imports] form[data-mng-confirm]')->first()->form());
        self::assertResponseStatusCodeSame(303);
        self::assertSame(2, $this->linesOf($ranking));
        self::assertContains('2026-03-07 Robin Vale -> P' . 2 . ': 1', $this->data->lines($ranking), $spring['round']);
    }

    public function testThePreviewNamesExactlyTheLinesThatWaitAfterwards(): void
    {
        $ranking = $this->data->ranking();
        $this->organiser();

        // Two at the Spring are two people for sure, so the Winter and the Summer are asked - although the Winter came first
        $crawler = $this->upload($ranking, "Name;Event;Date;Points\n"
            . "Anna Kowal;Winter;5.12.2025;16\n"
            . "Mia;Winter;5.12.2025;9\n"
            . "Anna Kowal;Spring;7.3.2026;37\n"
            . "Anna Kowal;Spring;7.3.2026;29\n"
            . "Mia;Spring;7.3.2026;3\n"
            . "Anna Kowal;Summer;6.6.2026;23\n");
        $expected = ['Anna Kowal Summer', 'Anna Kowal Winter', 'Mia Spring'];
        $waiting = $crawler->filter('[data-ranking-preview-waiting] li')->each(static fn (Crawler $row): string => $row->filter('.mng-row-title')->text() . ' ' . explode(' · ', $row->filter('.mng-row-sub')->first()->text())[1]);
        self::assertSame($expected, self::sorted($waiting));
        $this->browser->submit($crawler->filter('[data-ranking-import-apply]')->form(), ['names_may_be_shown' => '1']);

        self::assertSame($expected, $this->data->database->fetchFirstColumn("SELECT name || ' ' || event_name FROM league_ranking_point WHERE league_id = :league AND person_id IS NULL ORDER BY 1", ['league' => $ranking]));
        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/who-is-who');
        self::assertCount(3, $crawler->filter('[data-ranking-question]'));
        // Both Annas are offered for each of hers
        self::assertCount(5, $crawler->filter('[data-ranking-question] input[type=radio]:not([value=""])')->reduce(static fn (Crawler $input): bool => strlen((string) $input->attr('value')) === 36));
    }

    public function testAnUnreadableFileIsSaidSo(): void
    {
        $ranking = $this->data->ranking();
        $this->organiser();
        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/points');
        $form = $crawler->filter('form[enctype]')->form();
        $this->browser->request('POST', $form->getUri(), $form->getPhpValues(), [$form->getName() => ['file' => $this->file('%PDF-1.4 nothing', 'points.pdf')]]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testWhoIsWhoIsAnsweredAndPeopleArePutInOrder(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Anna Kowal' => ['seconds' => 1800, 'country' => 'cz'], 'Robin Vale' => 1900]);
        $this->data->event('Summer', '2026-06-06 10:00:00', ['Anna Kowal' => ['seconds' => 1700, 'country' => 'pl'], 'Robyn Vale' => 1900]);
        $this->data->event('Autumn', '2026-09-05 10:00:00', ['Anna Kowal' => ['seconds' => 1700, 'country' => 'de'], 'Robin Vale' => 1900]);
        $ranking = $this->data->ranking();
        $this->organiser();

        $crawler = $this->get('/en/manage-ranking/' . $ranking);
        self::assertStringContainsString('2', $crawler->filter('[data-ranking-waiting]')->text());

        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/who-is-who');
        $questions = $crawler->filter('[data-ranking-question]');
        self::assertCount(2, $questions);
        $answers = [];

        // One is the same Anna, the other somebody else - both saved at once
        foreach ($questions->each(static fn (Crawler $question): Crawler => $question) as $index => $question) {
            $radios = $question->filter('input[type=radio]');
            self::assertCount(2, $radios);
            self::assertCount(0, $question->filter('input[checked]'), 'nothing is chosen beforehand');
            $answers['who'][(string) $question->attr('data-ranking-question')] = $radios->eq($index)->attr('value');
        }

        $form = $crawler->filter('[data-ranking-questions]')->form();
        $this->browser->request('POST', $form->getUri(), [...$form->getPhpValues(), ...$answers]);
        self::assertResponseStatusCodeSame(303, $this->text());
        $crawler = $this->browser->followRedirect();
        self::assertCount(0, $crawler->filter('[data-ranking-question]'));
        $annas = array_values(array_filter($this->data->lines($ranking), static fn (string $line): bool => str_contains($line, 'Anna')));
        self::assertCount(2, array_unique(array_map(static fn (string $line): string => explode(' -> ', explode(':', $line)[0])[1], $annas)));

        // Robin and Robyn are one person: found by the name, put together, taken apart again
        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/people?q=robin');
        self::assertCount(1, $crawler->filter('[data-ranking-people] li'));
        $crawler = $this->browser->click($crawler->filter('[data-ranking-people] a')->first()->link());
        self::assertCount(2, $crawler->filter('[data-ranking-line]'));
        self::assertCount(1, $crawler->filter('[data-ranking-match="name"]'));
        $crawler = $this->browser->click($crawler->filter('[data-ranking-merge]')->link());
        $first = $crawler->filter('[data-ranking-people] li')->first();
        self::assertStringContainsString('Robyn Vale', $first->text(), 'the most alike name first');
        $this->browser->submit($first->filter('form')->form());
        self::assertResponseStatusCodeSame(303, $this->text());
        $crawler = $this->browser->followRedirect();
        self::assertCount(3, $crawler->filter('[data-ranking-line]'));

        $form = $crawler->filter('[data-ranking-split]')->form();
        $this->browser->request('POST', $form->getUri(), [...$form->getPhpValues(), 'points' => [$crawler->filter('input[name="points[]"]')->eq(1)->attr('value')]]);
        self::assertResponseStatusCodeSame(303, $this->text());

        // A name to show, then the account
        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/people?q=robyn');
        $crawler = $this->browser->click($crawler->filter('[data-ranking-people] a')->first()->link());
        self::assertCount(1, $crawler->filter('[data-ranking-line]'));
        $this->browser->submit($crawler->filter('form[action$="/name"]')->form(), ['name' => 'Robyn Vale (North)']);
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('Robyn Vale (North)', $crawler->filter('[data-ranking-person-manage]')->text());
        $code = $this->data->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($code);
        $this->browser->submit($crawler->filter('form[action$="/connect"]')->form(), ['code' => '#' . strtolower($code)]);
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-ranking-connected] a[data-player-card]'));
    }

    public function testThePublicPageShowsEveryPointAndWhoIsNotRankedYet(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'John Doe' => ['seconds' => 1900, 'player' => PlayerFixture::PLAYER_REGULAR], 'Secret Sam' => ['seconds' => 2000, 'player' => PlayerFixture::PLAYER_PRIVATE]]);
        $this->data->event('Summer', '2026-06-06 10:00:00', ['Robin Vale' => 1800]);
        $this->data->event('Autumn', '2026-09-05 10:00:00', ['Robin Vale' => 1800]);
        $this->data->event('Long ago', '2023-09-05 10:00:00', ['Robin Vale' => 1800]);
        $ranking = $this->data->ranking(RankingData::rules(best: 2, needed: 2));
        $head = $this->data->published($ranking);

        $crawler = $this->get($head);
        self::assertCount(1, $crawler->filter('[data-ranking-rows] [data-ranking-person]'));
        self::assertCount(2, $crawler->filter('[data-ranking-not-ranked] [data-ranking-person]'));
        self::assertCount(0, $crawler->filter('table'));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $this->text());
        $frame = (string) $crawler->filter('[data-ranking-rows] turbo-frame')->attr('src');

        $lines = $this->get($frame);
        self::assertSame(['counted', 'counted', 'not_among_best', 'older_than_period'], self::sorted($lines->filter('[data-ranking-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-ranking-line'))));
        self::assertStringContainsString('Place 1 of 3', $lines->text());

        // Who has a profile opens their card, signed in or not; a private person has none here
        $cards = array_merge(...$crawler->filter('[data-ranking-not-ranked] turbo-frame')->each(fn (Crawler $opened): array => $this->get((string) $opened->attr('src'))->filter('.rk-profile a')->extract(['data-player-card'])));
        self::assertSame(['/en/puzzler-card/' . PlayerFixture::PLAYER_REGULAR], $cards);

        $json = json_decode($this->get('/api/leagues/' . $ranking)->text('') ?: (string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);
        $this->get('/embed/league/' . $ranking);

        // Signed in, their own place stands on top
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->get($head);
        self::assertStringContainsString('1 of 2', $crawler->filter('[data-ranking-own]')->text());
        self::assertSame('You', $crawler->filter('.rk-row--you .label-pill--you')->text());
    }

    public function testImportedNamesArePublicOnlyOnceTheOrganiserSaidSo(): void
    {
        $ranking = $this->data->ranking();
        $this->data->import($ranking, [RankingData::imported('Kim Marsh', 'Winter', '2025-12-05', 30)], namesMayBeShown: false);
        $page = $this->data->published($ranking);
        $this->get($page);
        self::assertStringNotContainsString('Kim Marsh', $this->text());

        $this->organiser();
        $crawler = $this->get('/en/manage-ranking/' . $ranking);
        $crawler = $this->browser->click($crawler->filter('[data-ranking-names-hidden] a')->link());
        self::assertSame('hidden', $crawler->filter('[data-ranking-imports] [data-ranking-names]')->attr('data-ranking-names'));
        $this->browser->submit($crawler->filter('[data-ranking-imports] form:not([data-mng-confirm])')->form());
        self::assertResponseStatusCodeSame(303);
        $this->get($page);
        self::assertStringContainsString('Kim Marsh', $this->text());

        // And back, from the settings - the state is written there too
        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/settings');
        self::assertSame('shown', $crawler->filter('[data-ranking-names]')->attr('data-ranking-names'));
        $this->browser->submit($crawler->filter('[data-ranking-imports] form')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertStringEndsWith('/en/manage-ranking/' . $ranking . '/settings', (string) $this->browser->getResponse()->headers->get('Location'), 'back where it was switched');
        $this->get($page);
        self::assertStringNotContainsString('Kim Marsh', $this->text());
        self::assertSelectorNotExists('[data-ranking-names-hidden]', 'the note is for the organisers of a preview');
    }

    public function testTheSpellingOfAHiddenListNeverNamesSomebodyOnThePublicPage(): void
    {
        $ranking = $this->data->ranking();
        $this->data->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 40), RankingData::imported('Kim Marsh', 'Spring Cup', '2026-03-07', 30)]);
        // A newer list with another spelling - the organisers' alone
        $this->data->import($ranking, [RankingData::imported('Róbin Válé', 'Autumn Cup', '2026-09-05', 30)], namesMayBeShown: false);
        self::assertEquals(2, $this->data->database->fetchOne('SELECT COUNT(*) FROM league_ranking_person WHERE league_id = :league', ['league' => $ranking]), 'one person of both spellings');
        $page = $this->data->published($ranking);
        $list = $this->data->database->fetchOne("SELECT i.id FROM league_ranking_import i JOIN league_ranking_point p ON p.import_id = i.id WHERE i.league_id = :league AND p.event_name = 'Autumn Cup'", ['league' => $ranking]);

        self::assertIsString($list);

        // The page and every person's opened lines, as a guest gets them
        $source = function () use ($page): string {
            $frames = $this->get($page)->filter('[data-ranking-rows] turbo-frame')->each(static fn (Crawler $frame): string => (string) $frame->attr('src'));
            $html = (string) $this->browser->getResponse()->getContent();

            foreach ($frames as $frame) {
                $this->get($frame);
                $html .= (string) $this->browser->getResponse()->getContent();
            }

            return $html;
        };
        self::assertStringContainsString('Robin Vale', $source());
        self::assertStringNotContainsString('Róbin Válé', $source());

        // Shown: the newest spelling everybody may see; hidden again: never left behind
        $this->data->bus->dispatch(new ShowRankingImportedNames($ranking, $list, true));
        self::assertStringContainsString('Róbin Válé', $source());
        $this->data->bus->dispatch(new ShowRankingImportedNames($ranking, $list, false));
        self::assertStringNotContainsString('Róbin Válé', $source());
        self::assertStringContainsString('Robin Vale', $source());
    }

    public function testAListThatIsHereAlreadyIsPutInPlaceOfTheOldOneWhateverItsFileIsCalled(): void
    {
        $ranking = $this->data->ranking();
        $this->organiser();
        $list = "Name;Event;Date;Points\nRobin Vale;Winter;5.12.2025;40\nKim Marsh;Winter;5.12.2025;30\nZoe Field;Winter;5.12.2025;20\n";
        $this->browser->submit($this->upload($ranking, $list)->filter('[data-ranking-import-apply]')->form());
        $robin = $this->data->database->fetchOne("SELECT id FROM league_ranking_person WHERE league_id = :league AND name = 'Robin Vale'", ['league' => $ranking]);

        $crawler = $this->upload($ranking, $list . "Sam Reed;Winter;5.12.2025;not yet\nSam Reed;Spring;7.3.2026;5\n", 'points final.csv');
        self::assertCount(1, $crawler->filter('[data-ranking-replaces]'));
        self::assertSame(['3', '1', '1'], [$crawler->filter('[data-ranking-unchanged]')->attr('data-ranking-unchanged'), $crawler->filter('[data-ranking-new-lines]')->attr('data-ranking-new-lines'), $crawler->filter('[data-ranking-new-people]')->attr('data-ranking-new-people')]);
        self::assertCount(1, $crawler->filter('[data-ranking-import-refused]'));
        self::assertStringContainsString('not yet', $crawler->filter('[data-ranking-refused]')->text());

        // "It is another list": next to the old one it would count its events twice, which is said - and back again
        $this->browser->submit($crawler->filter('[data-ranking-replaces] button')->form());
        self::assertResponseStatusCodeSame(303, $this->text());
        $crawler = $this->browser->followRedirect();
        self::assertCount(0, $crawler->filter('[data-ranking-replaces]'));
        self::assertStringContainsString('Winter', $crawler->filter('[data-ranking-counted-already]')->text());
        $this->browser->submit($crawler->filter('[data-ranking-next-to] button')->form());
        $crawler = $this->browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-ranking-replaces]'));
        $this->browser->submit($crawler->filter('[data-ranking-import-apply]')->form());
        self::assertResponseStatusCodeSame(303, $this->text());

        self::assertSame(4, $this->linesOf($ranking));
        self::assertSame($robin, $this->data->database->fetchOne("SELECT id FROM league_ranking_person WHERE league_id = :league AND name = 'Robin Vale'", ['league' => $ranking]));
        self::assertCount(1, $this->get('/en/manage-ranking/' . $ranking . '/points')->filter('[data-ranking-imports] li'));
    }

    public function testAnEventOfAListPublishedHereLaterIsAskedAboutOnTheRankingsPage(): void
    {
        $ranking = $this->data->ranking();
        $this->data->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 40), RankingData::imported('Kim Marsh', 'Spring Cup', '2026-03-07', 30)]);
        $cup = $this->data->event('Spring Cup', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $this->data->league($ranking);
        $this->data->bus->dispatch(new RecalculateRankingRound($ranking, $cup['round']), [new TransportNamesStamp(['sync'])]);
        $page = $this->data->published($ranking);
        $this->organiser();

        $crawler = $this->get('/en/manage-ranking/' . $ranking);
        $crawler = $this->browser->click($crawler->filter('[data-ranking-twice] a')->link());
        self::assertSame('open', $crawler->filter('[data-ranking-pair]')->attr('data-ranking-pair'));
        self::assertStringContainsString('points.csv', $crawler->filter('[data-ranking-pair]')->text(), 'the list is named by its file');
        $this->browser->submit($crawler->filter('[data-ranking-pair] button[value="brought"]')->form());
        self::assertResponseStatusCodeSame(303, $this->text());
        $crawler = $this->browser->followRedirect();
        self::assertSame('brought', $crawler->filter('[data-ranking-pair]')->attr('data-ranking-pair'), 'it can be changed');
        self::assertCount(1, $crawler->filter('[data-ranking-pair] [aria-pressed="true"]'));
        self::assertCount(0, $this->get('/en/manage-ranking/' . $ranking)->filter('[data-ranking-twice]'));

        $crawler = $this->get($page);
        self::assertStringContainsString('Points of some earlier events come from the organiser', $crawler->text());
        $lines = $this->get((string) $crawler->filter('[data-ranking-rows] turbo-frame')->attr('src'));
        self::assertSame(['brought_counts', 'counted'], self::sorted($lines->filter('[data-ranking-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-ranking-line'))));
    }

    public function testTheAnswerAboutAnEventShowsOnThePageOfSomebodyOfOneSourceOnly(): void
    {
        $ranking = $this->data->ranking();
        // Mason is only in the list, Zoe only in the published results
        $this->data->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 40), RankingData::imported('Kim Marsh', 'Spring Cup', '2026-03-07', 30), RankingData::imported('Mason Jackson', 'Spring Cup', '2026-03-07', 48)]);
        $cup = $this->data->event('Spring Cup', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900, 'Zoe Hart' => 2000]);
        $this->data->league($ranking);
        $this->data->bus->dispatch(new RecalculateRankingRound($ranking, $cup['round']), [new TransportNamesStamp(['sync'])]);
        $this->organiser();

        $lines = function (string $who) use ($ranking): Crawler {
            $crawler = $this->get('/en/manage-ranking/' . $ranking . '/people?q=' . $who);

            return $this->browser->click($crawler->filter('[data-ranking-people] a')->first()->link());
        };
        $answer = function (string $answer) use ($ranking): void {
            $crawler = $this->get('/en/manage-ranking/' . $ranking . '/points');
            $this->browser->submit($crawler->filter('[data-ranking-pair] button[value="' . $answer . '"]')->form());
            self::assertResponseStatusCodeSame(303, $this->text());
        };

        $answer('same');
        $mason = $lines('mason');
        self::assertSame(['results_count'], $mason->filter('[data-ranking-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-ranking-line')));
        self::assertStringContainsString('the published results of this event do', $mason->filter('[data-ranking-line]')->text());
        // His event is in the period - it is only that nothing of it counts
        $head = $mason->filter('[data-ranking-person-manage]')->text();
        self::assertStringContainsString('in the period, but none of it counts', $head);
        self::assertStringNotContainsString('no event in the period', $head);

        $answer('brought');
        $zoe = $lines('zoe');
        self::assertSame(['brought_counts'], $zoe->filter('[data-ranking-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-ranking-line')));
        self::assertStringContainsString('the organiser\'s points for this event do', $zoe->filter('[data-ranking-line]')->text());
    }

    public function testSomebodyLeftOutByAnEarlierRemovalIsNamedBeforeTheListIsAddedAndCanBeLetIn(): void
    {
        $ranking = $this->data->ranking();
        $this->data->import($ranking, [RankingData::imported('Anna Kowal', 'Cup 1', '2026-01-10', 40), RankingData::imported('Kim Marsh', 'Cup 1', '2026-01-10', 30)]);
        $anna = $this->data->database->fetchOne("SELECT id FROM league_ranking_person WHERE league_id = :league AND name = 'Anna Kowal'", ['league' => $ranking]);
        self::assertIsString($anna);
        $this->data->bus->dispatch(new RemoveRankingImportedPoints($ranking, $anna));
        $this->organiser();

        $crawler = $this->upload($ranking, "Name;Event;Date;Points\nAnna Kowal;Cup 2;10.2.2026;25\nKim Marsh;Cup 2;10.2.2026;20\n", 'cup2.csv');
        self::assertStringContainsString('Anna Kowal', $crawler->filter('[data-ranking-let-in]')->text());
        $preview = $this->browser->getRequest()->getUri();

        $this->browser->submit($crawler->filter('[data-ranking-let-in] form')->form());
        self::assertResponseStatusCodeSame(303, $this->text());
        self::assertSame(parse_url($preview, PHP_URL_PATH), parse_url((string) $this->browser->getResponse()->headers->get('Location'), PHP_URL_PATH), 'back to the same preview');
        $crawler = $this->browser->followRedirect();
        self::assertCount(0, $crawler->filter('[data-ranking-let-in]'));
        $this->browser->submit($crawler->filter('[data-ranking-import-apply]')->form());
        self::assertResponseStatusCodeSame(303, $this->text());
        self::assertCount(1, array_filter($this->data->lines($ranking), static fn (string $line): bool => str_starts_with($line, '2026-02-10 Anna Kowal -> P') && str_ends_with($line, ': 25')), implode(', ', $this->data->lines($ranking)));
    }

    public function testACommaWithThreeDigitsIsAskedAboutBeforeAnythingIsAdded(): void
    {
        $ranking = $this->data->ranking();
        $this->organiser();
        $crawler = $this->upload($ranking, "Name;Event;Date;Points;Country\nVale, Robin;Winter;5.12.2025;1,234;cz\nKim Marsh;Winter;5.12.2025;980;nowhere\n");
        self::assertCount(1, $crawler->filter('[data-ranking-separator-unsure]'));
        self::assertCount(0, $crawler->filter('[data-ranking-import-apply]'));
        self::assertStringContainsString('nowhere', $crawler->filter('[data-ranking-ignored]')->text());

        $this->browser->submit($crawler->filter('[data-ranking-separator-unsure] button[value="decimals"]')->form());
        $crawler = $this->browser->followRedirect();
        self::assertCount(0, $crawler->filter('[data-ranking-separator-unsure]'));
        self::assertCount(1, $crawler->filter('[data-ranking-import-ignored]'));
        $this->browser->submit($crawler->filter('[data-ranking-import-apply]')->form());
        self::assertSame(['2025-12-05 Kim Marsh -> P1: 980', '2025-12-05 Robin Vale -> P2: 1.23'], $this->data->lines($ranking));
    }

    public function testThePointsMayBeOnAnotherSheetOfTheWorkbook(): void
    {
        $ranking = $this->data->ranking();
        $this->organiser();
        $path = sys_get_temp_dir() . '/ranking-' . bin2hex(random_bytes(6)) . '.xlsx';
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Read me');
        $writer->addRow(Row::fromValues(['Points of our events, kept since 2019']));
        $writer->addNewSheetAndMakeItCurrent()->setName('Points');
        $writer->addRow(Row::fromValues(['Name', 'Event', 'When', 'Points', 'MSP ID', 'Remarks']));
        $writer->addRow(Row::fromValues(['Robin Vale', 'Winter', '2025-12-05', 40, '', 'A long road']));
        $writer->close();

        $crawler = $this->upload($ranking, (string) file_get_contents($path), 'points.xlsx');
        unlink($path);
        self::assertCount(0, $crawler->filter('[data-ranking-missing-columns]'));
        self::assertStringContainsString('Robin Vale', $crawler->filter('[data-ranking-preview-lines]')->text());
    }

    public function testSettingsSayTheAllowedRangeAndWhatCountsAsOneEvent(): void
    {
        $ranking = $this->data->ranking();
        $this->organiser();
        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/settings');
        $form = $crawler->filter('[data-ranking-settings]')->form();
        $name = $form->getName();
        self::assertSame('once', $form->getValues()[$name . '[eventCounts]'] ?? null);
        self::assertStringContainsString('How many events', $crawler->text());
        self::assertStringContainsString('Average per event', $crawler->text());

        $this->browser->submit($form, [$name . '[periodParams][last_months][months]' => '0']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Choose a number from 1 to 120.', $this->text());
        self::assertSelectorTextContains('[data-controller~="organizer-landing"] [data-organizer-refused]', 'This is not saved yet');

        $this->browser->submit($form, [$name . '[periodParams][last_months][months]' => '24', $name . '[eventCounts]' => 'every_round']);
        self::assertResponseStatusCodeSame(303, $this->text());
        self::assertSame(RankingEventCounts::EveryRound, $this->data->league($ranking)->rankingRules()->eventCounts);

        // Every round counts: the settings speak of results
        $text = $this->get('/en/manage-ranking/' . $ranking . '/settings')->filter('main')->text();
        self::assertStringContainsString('How many results', $text);
        self::assertStringContainsString('Average per result', $text);
        self::assertStringNotContainsString('per event', $text);
        self::assertStringNotContainsString('How many events', $text);
    }

    /**
     * Only the fields of the strategy chosen are seen: nothing in the others may hold the form back without a word - not
     * in the browser (no rule of its own on any strategy's field, so it needs no script) and not on the server.
     */
    public function testAHiddenStrategysFieldsNeverHoldTheSettingsBack(): void
    {
        $ranking = $this->data->ranking();
        $this->organiser();
        $settings = '/en/manage-ranking/' . $ranking . '/settings';
        $stored = $this->data->league($ranking)->rankingRules()->scoring->params;
        self::assertArrayNotHasKey('afterTable', $stored);

        $crawler = $this->get($settings);
        self::assertSame([], self::fieldsTheBrowserMayRefuse($crawler));
        $form = $crawler->filter('[data-ranking-settings]')->form();
        $name = $form->getName();
        // Never chosen = the default, shown as chosen - and saved as before: not written down
        self::assertSame('zero', $form->getValues()[$name . '[scoringParams][points_table][afterTable]'] ?? null);
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(303, $this->text());
        self::assertSame($stored, $this->data->league($ranking)->rankingRules()->scoring->params);

        // Another strategy with a half-typed table and months left in the hidden ones: the table it would give is shown,
        // what can be read is still there and the rest is back as it was
        $other = [
            $name . '[scoring]' => 'points_field_size',
            $name . '[scoringParams][points_table][table]' => '30, 20, x',
            $name . '[scoringParams][points_table][afterTable]' => 'last',
            $name . '[scoringParams][points_table][participationPoints]' => '7',
            $name . '[period]' => 'everything',
            $name . '[periodParams][last_months][months]' => '1.5',
        ];
        $crawler = $this->browser->submit($this->get($settings)->filter('[data-ranking-see-table]')->form(), $other);
        self::assertCount(1, $crawler->filter('[data-ranking-settings-preview]'), $this->text());
        self::assertSame([], self::fieldsTheBrowserMayRefuse($crawler));
        $values = $crawler->filter('[data-ranking-settings]')->form()->getValues();
        self::assertSame('25, 18, 15, 12, 10, 8, 6, 4, 2, 1', $values[$name . '[scoringParams][points_table][table]'] ?? null);
        self::assertSame('last', $values[$name . '[scoringParams][points_table][afterTable]'] ?? null);
        self::assertSame('7', $values[$name . '[scoringParams][points_table][participationPoints]'] ?? null);
        self::assertSame('24', $values[$name . '[periodParams][last_months][months]'] ?? null);

        $this->browser->submit($this->get($settings)->filter('[data-ranking-settings]')->form(), $other);
        self::assertResponseStatusCodeSame(303, $this->text());
        self::assertSame('points_field_size', $this->data->league($ranking)->rankingRules()->scoring->key);

        // In the chosen one the same is refused at its field
        $form = $this->get($settings)->filter('[data-ranking-settings]')->form();
        $this->browser->submit($form, [$name . '[period]' => 'last_months', $name . '[periodParams][last_months][months]' => '1.5']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-ranking-params] .is-invalid[name$="[last_months][months]"]');

        // The table's last number for later places is written down, and shown as chosen
        $this->browser->submit($this->get($settings)->filter('[data-ranking-settings]')->form(), [$name . '[scoring]' => 'points_table', $name . '[scoringParams][points_table][afterTable]' => 'last']);
        self::assertResponseStatusCodeSame(303, $this->text());
        self::assertSame('last', $this->data->league($ranking)->rankingRules()->scoring->params['afterTable'] ?? null);
        self::assertSame('last', $this->get($settings)->filter('[data-ranking-settings]')->form()->getValues()[$name . '[scoringParams][points_table][afterTable]'] ?? null);
    }

    /**
     * @return list<string> the strategies' fields with a rule the browser checks itself
     */
    private static function fieldsTheBrowserMayRefuse(Crawler $page): array
    {
        self::assertGreaterThan(3, $page->filter('[data-ranking-params] input')->count());

        return $page->filter('[data-ranking-params]')->filter('[required], [min], [max], [pattern], [type="number"]')->each(static fn (Crawler $field): string => (string) $field->attr('name'));
    }

    public function testTheOrganisersPreviewSpeaksOfARankingAndOfTheNamesItLeavesOut(): void
    {
        $ranking = $this->data->ranking();
        $this->data->import($ranking, [RankingData::imported('Kim Marsh', 'Winter', '2025-12-05', 30)], namesMayBeShown: false);
        $slug = $this->data->database->fetchOne('SELECT slug FROM league WHERE id = :id', ['id' => $ranking]);
        self::assertIsString($slug);
        $this->organiser();
        $crawler = $this->get('/en/leagues/' . $slug);
        self::assertCount(2, $crawler->filter('.page-crumbs-trail a'));
        self::assertSame($crawler->filter('.page-crumbs-trail a')->last()->extract(['href']), $crawler->filter('.web-back')->extract(['href']), 'one Back, the round one beside the trail');

        self::assertStringContainsString('this ranking is not published yet', $crawler->filter('[data-league-preview-banner]')->text());
        self::assertCount(1, $crawler->filter('[data-ranking-hidden-names]'));
        self::assertStringNotContainsString('Kim Marsh', $this->text());
    }

    public function testAnAccountOfSomebodyElseLeadsToPuttingThemTogether(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => ['seconds' => 1800, 'player' => PlayerFixture::PLAYER_REGULAR]]);
        $this->data->event('Summer', '2026-06-07 10:00:00', ['Bobby Vale' => 1900]);
        $ranking = $this->data->ranking();
        $this->organiser();
        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/people?q=bobby');
        $crawler = $this->browser->click($crawler->filter('[data-ranking-people] a')->first()->link());
        $code = $this->data->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($code);
        $this->browser->submit($crawler->filter('form[action$="/connect"]')->form(), ['code' => $code]);
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('Robin Vale', $crawler->filter('[data-ranking-account-taken]')->text());

        // Whoever of the two stays, the page after it is there
        $this->browser->submit($crawler->filter('[data-ranking-account-taken] form')->form());
        self::assertResponseStatusCodeSame(303, $this->text());
        $crawler = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-ranking-line]'));
        self::assertSame(1, $this->data->database->fetchOne('SELECT COUNT(*) FROM league_ranking_person WHERE league_id = :league', ['league' => $ranking]));
    }

    public function testTwoPeopleOfOneNameAreToldApartInTheQuestion(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Anna Kowal' => ['seconds' => 1800, 'country' => 'cz'], 'Anna Kowal#2' => ['seconds' => 1900, 'country' => 'pl']]);
        $this->data->event('Summer', '2026-06-07 10:00:00', ['Anna Kowal' => ['seconds' => 1800, 'country' => 'pl']]);
        $ranking = $this->data->ranking();
        $this->organiser();
        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/who-is-who');
        $candidates = $crawler->filter('[data-ranking-candidate]');

        self::assertCount(2, $candidates);
        self::assertCount(2, array_unique($candidates->each(static fn (Crawler $candidate): string => $candidate->text())), 'no two answers read the same');
        self::assertStringContainsString('Spring', $candidates->first()->text());
        self::assertStringContainsString('Place', $candidates->first()->text());
        self::assertCount(1, $candidates->filter('[data-ranking-likely]'));
        self::assertCount(1, $candidates->first()->filter('[data-ranking-likely]'), 'the Polish one, first in the list');
    }

    public function testOnlyItsOrganisersManageIt(): void
    {
        $ranking = $this->data->ranking();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['', '/settings', '/people', '/who-is-who', '/points'] as $page) {
            $this->browser->request('GET', '/en/manage-ranking/' . $ranking . $page);
            self::assertResponseStatusCodeSame(403, $page);
        }
    }

    private function organiser(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
    }

    private function get(string $url): Crawler
    {
        $crawler = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return $crawler;
    }

    private function text(): string
    {
        return (string) $this->browser->getResponse()->getContent();
    }

    private function linesOf(string $ranking): int
    {
        return count($this->data->lines($ranking));
    }

    private function upload(string $ranking, string $content, string $name = 'points.csv'): Crawler
    {
        $crawler = $this->get('/en/manage-ranking/' . $ranking . '/points');
        $form = $crawler->filter('form[enctype]')->form();
        $this->browser->request('POST', $form->getUri(), $form->getPhpValues(), [$form->getName() => ['file' => $this->file($content, $name)]]);
        self::assertResponseStatusCodeSame(303, $this->text());
        $crawler = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function file(string $content, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'ranking');
        self::assertIsString($path);
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, test: true);
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
