<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\RankingData;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\WithRankingData;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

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
        self::assertCount(1, $crawler->filter('[data-ranking-imports] form'));

        // The same file again, corrected: instead of its own lines, the round's stays
        $crawler = $this->upload($ranking, "Name;Event;Date;Points\nKim Marsh;Winter;5.12.2025;35\n");
        self::assertCount(1, $crawler->filter('[data-ranking-replaces]'));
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
        $this->browser->submit($crawler->filter('[data-ranking-imports] form')->first()->form());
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
        self::assertCount(1, $crawler->filter('[data-ranking-connected]'));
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

        $json = json_decode($this->get('/api/leagues/' . $ranking)->text('') ?: (string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);
        $this->get('/embed/league/' . $ranking);

        // Signed in, their own place stands on top
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->get($head);
        self::assertStringContainsString('1 of 2', $crawler->filter('[data-ranking-own]')->text());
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
        $this->browser->submit($crawler->filter('[data-ranking-names-hidden] form')->form());
        self::assertResponseStatusCodeSame(303);
        $this->get($page);
        self::assertStringContainsString('Kim Marsh', $this->text());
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
