<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultPhotos;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\NotATeammatesResult;
use SpeedPuzzling\Web\Message\HideResultPhotosFromMyProfile;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Services\Gallery\PhotoWallSource;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * docs/features/result-photos.md "Hide from my profile": a member of a pair/team hides a result another player added
 * (and shared) from their own profile. Everybody outside the result stops seeing it there; the member and the others in
 * the result still see it, marked. The tracker's profile, the result and the switch stay as they are.
 *
 * TIME_12: John tracked it, Michael is his partner (the fixture's private partner swapped for Michael here), shared
 * with a cover and one more photo.
 */
final class ProfileHiddenResultPhotosTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private const string RESULT = PuzzleSolvingTimeFixture::TIME_12;
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string MICHAEL = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;

    public function testThePartnerHidesItFromTheirProfileAndOnlyThePeopleOfTheResultStillSeeItThere(): void
    {
        $browser = $this->browser();
        $this->seed();
        $michaelsProfile = '/en/player-profile/' . self::MICHAEL;

        // Michael's own row: John's photos with the eye, and what it does
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $crawler = $this->page($browser, $michaelsProfile);
        self::assertSame(['john-cover', 'john-second'], $this->tiles($crawler));
        self::assertCount(2, $crawler->filter('[data-testid="result-photos-hide-from-profile"]'));
        self::assertCount(1, $crawler->filter('[data-testid="result-photos-hide-note"]'));
        self::assertCount(0, $crawler->filter('[data-testid="result-photos-hidden"]'));

        // One tap: back to the same page
        $browser->submit($crawler->filter('[data-testid="result-photos-hide-from-profile"]')->first()->form());
        self::assertResponseRedirects($michaelsProfile, 303);

        // Michael still sees it, dimmed and marked, with the way back
        $crawler = $this->page($browser, $michaelsProfile);
        self::assertSame(['john-cover', 'john-second'], $this->tiles($crawler));
        self::assertCount(2, $crawler->filter('.rp-tile.is-hidden-from-profile [data-testid="result-photos-hidden"]'));
        self::assertCount(2, $crawler->filter('[data-testid="result-photos-show-on-profile"]'));
        self::assertStringContainsString('only by you and the others in that result', $crawler->filter('[data-testid="result-photos-hide-note"]')->text());
        $grid = $this->page($browser, $michaelsProfile . '/photos');
        self::assertSame(['john-cover', 'john-second'], $this->tiles($grid));
        self::assertCount(2, $grid->filter('[data-testid="result-photos-hidden"]'));

        // John, who is in the result, sees it marked on Michael's profile - and can't hide it there
        TestingLogin::asPlayer($browser, self::JOHN);
        $crawler = $this->page($browser, $michaelsProfile);
        self::assertSame(['john-cover', 'john-second'], $this->tiles($crawler));
        self::assertCount(2, $crawler->filter('[data-testid="result-photos-hidden"]'));
        self::assertCount(0, $crawler->filter('.rp-tile-hide'));
        // His own profile is untouched
        $crawler = $this->page($browser, '/en/player-profile/' . self::JOHN);
        self::assertSame(['john-cover', 'john-second'], $this->tiles($crawler));
        self::assertCount(0, $crawler->filter('[data-testid="result-photos-hidden"], .rp-tile-hide'));

        // Anybody else: not on Michael's profile, still on John's
        TestingLogin::asPlayer($browser, self::ADMIN);
        self::assertSame([], $this->tiles($this->page($browser, $michaelsProfile)));
        self::assertSame([], $this->tiles($this->page($browser, $michaelsProfile . '/photos')));
        self::assertSame(['john-cover', 'john-second'], $this->tiles($this->page($browser, '/en/player-profile/' . self::JOHN)));

        $browser->getCookieJar()->clear();
        $crawler = $this->page($browser, $michaelsProfile);
        self::assertSame([], $this->tiles($crawler));
        self::assertStringNotContainsString('john-cover', (string) $browser->getResponse()->getContent());

        // Shown again: everybody sees it on Michael's profile
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $crawler = $this->page($browser, $michaelsProfile);
        $browser->submit($crawler->filter('[data-testid="result-photos-show-on-profile"]')->first()->form());
        self::assertResponseRedirects($michaelsProfile, 303);
        $browser->getCookieJar()->clear();
        self::assertSame(['john-cover', 'john-second'], $this->tiles($this->page($browser, $michaelsProfile)));
    }

    public function testTheCountsAndThePhotoLinkLeaveItOutForEverybodyElse(): void
    {
        $this->browser();
        $this->seed();
        $query = self::getContainer()->get(GetSharedResultPhotos::class);
        self::assertSame(2, $query->summaryOfPlayer(self::MICHAEL)->count);

        $this->hide(self::MICHAEL);
        self::assertSame(0, $query->summaryOfPlayer(self::MICHAEL)->count);
        self::assertSame(2, $query->summaryOfPlayer(self::JOHN)->count);

        self::assertSame(0, $this->onThePhotoLink(self::MICHAEL), 'The photo link of Michael leaves it out');
    }

    /**
     * "Show my partners' photos on my profile" on Settings → Privacy: off = as if each were hidden with the eye. It wins
     * over the eye while it is off; what was hidden one by one is hidden again once it is on.
     */
    public function testTheSettingHidesAllOfThemAndKeepsWhatWasHiddenOneByOne(): void
    {
        $browser = $this->browser();
        $this->seed();
        $michaelsProfile = '/en/player-profile/' . self::MICHAEL;

        // On from the start; the note under Michael's photos leads to the switch
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $crawler = $this->page($browser, $michaelsProfile);
        self::assertSame('/en/settings/privacy#partners-photos', $crawler->filter('[data-testid="result-photos-partners-setting"]')->attr('href'));
        $this->switchPartnersPhotos($browser, from: true, to: false);

        // Michael and John - the people of the result - still see it there, marked; the eye would change nothing now
        $crawler = $this->page($browser, $michaelsProfile);
        self::assertSame(['john-cover', 'john-second'], $this->tiles($crawler));
        self::assertCount(2, $crawler->filter('[data-testid="result-photos-hidden"]'));
        self::assertCount(0, $crawler->filter('.rp-tile-hide'));
        self::assertStringContainsString('hidden from everybody else', $crawler->filter('[data-testid="result-photos-hide-note"]')->text());
        TestingLogin::asPlayer($browser, self::JOHN);
        self::assertCount(2, $this->page($browser, $michaelsProfile)->filter('[data-testid="result-photos-hidden"]'));

        // Anybody else: not on Michael's profile, still on John's
        TestingLogin::asPlayer($browser, self::ADMIN);
        self::assertSame([], $this->tiles($this->page($browser, $michaelsProfile)));
        self::assertSame([], $this->tiles($this->page($browser, $michaelsProfile . '/photos')));
        self::assertSame(['john-cover', 'john-second'], $this->tiles($this->page($browser, '/en/player-profile/' . self::JOHN)));
        self::assertSame(0, $this->onThePhotoLink(self::MICHAEL));
        self::assertSame(1, $this->onThePhotoLink(self::JOHN), 'What John added himself stays on his own link');

        // On again: the result hidden with the eye meanwhile stays hidden, the switch wrote no such row itself
        self::assertSame(0, $this->hiddenRows());
        $this->hide(self::MICHAEL);
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $this->switchPartnersPhotos($browser, from: false, to: true);
        self::assertCount(2, $this->page($browser, $michaelsProfile)->filter('[data-testid="result-photos-show-on-profile"]'));
        self::assertSame(0, $this->onThePhotoLink(self::MICHAEL));
        $this->connection()->executeStatement('DELETE FROM profile_hidden_result_photos');
        self::assertSame(1, $this->onThePhotoLink(self::MICHAEL));

        // A wrong token, then a guest
        $browser->request('POST', '/en/photos-on-my-profile/partners', ['_token' => 'nope', 'show_partners_photos' => '0']);
        self::assertResponseStatusCodeSame(403);
        $browser->getCookieJar()->clear();
        $browser->request('POST', '/en/photos-on-my-profile/partners', ['show_partners_photos' => '0']);
        self::assertResponseRedirects();
        self::assertSame(1, $this->onThePhotoLink(self::MICHAEL));
    }

    /**
     * The profile draws a pair/team result's photo a second time, on its row in "Solved puzzles"
     */
    public function testSolvedPuzzlesLeaveItOutToo(): void
    {
        $browser = $this->browser();
        $this->seed();
        $everybody = [null, self::ADMIN, self::MICHAEL, self::JOHN];
        $peopleOfTheResult = [self::MICHAEL, self::JOHN];

        foreach (['duo', 'team'] as $category) {
            if ($category === 'team') {
                $this->connection()->executeStatement(
                    "UPDATE puzzle_solving_time SET puzzling_type = 'team', team = jsonb_insert(team::jsonb, '{puzzlers,2}', '{\"player_id\": null, \"player_name\": \"Guest\"}')::json WHERE id = :id",
                    ['id' => self::RESULT],
                );
            }

            self::assertSame($everybody, $this->whoSeesItInSolvedPuzzles($browser, self::MICHAEL, $category, $everybody), $category . ': shown');

            $this->hide(self::MICHAEL);
            self::assertSame($peopleOfTheResult, $this->whoSeesItInSolvedPuzzles($browser, self::MICHAEL, $category, $everybody), $category . ': hidden with the eye');
            self::assertSame($everybody, $this->whoSeesItInSolvedPuzzles($browser, self::JOHN, $category, $everybody), $category . ': the profile of the one who added it');
            $this->connection()->executeStatement('DELETE FROM profile_hidden_result_photos');

            $this->connection()->executeStatement('UPDATE player SET show_partners_photos_on_profile = false WHERE id IN (:michael, :john)', ['michael' => self::MICHAEL, 'john' => self::JOHN]);
            self::assertSame($peopleOfTheResult, $this->whoSeesItInSolvedPuzzles($browser, self::MICHAEL, $category, $everybody), $category . ': the setting off');
            self::assertSame($everybody, $this->whoSeesItInSolvedPuzzles($browser, self::JOHN, $category, $everybody), $category . ': what John added himself is no partner\'s photo');
            $this->connection()->executeStatement('UPDATE player SET show_partners_photos_on_profile = true');
        }
    }

    public function testOnlyAPartnerWhoDidNotAddItMayHideIt(): void
    {
        $browser = $this->browser();
        $this->seed();
        $bus = self::getContainer()->get(MessageBusInterface::class);

        // The tracker decides with "Show to others", somebody outside the result has nothing to hide
        foreach ([self::JOHN, self::ADMIN] as $playerId) {
            try {
                $bus->dispatch(new HideResultPhotosFromMyProfile($playerId, self::RESULT));
                self::fail('Refused for ' . $playerId);
            } catch (NotATeammatesResult) {
            }
        }

        $url = '/en/photos-on-my-profile/' . self::RESULT . '/hide';

        // A guest, then a wrong token
        $browser->request('POST', $url, ['_token' => 'nope']);
        self::assertResponseStatusCodeSame(404);
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $browser->request('POST', $url, ['_token' => 'nope']);
        self::assertResponseStatusCodeSame(403);

        self::assertSame(0, $this->hiddenRows());
    }

    public function testHidingTwiceKeepsOneRowAndAnUnsafeReturnGoesToTheProfile(): void
    {
        $browser = $this->browser();
        $this->seed();
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $crawler = $this->page($browser, '/en/player-profile/' . self::MICHAEL);
        $token = (string) $crawler->filter('.rp-tile-hide-form input[name="_token"]')->first()->attr('value');

        for ($try = 1; $try <= 2; $try++) {
            $browser->request('POST', '/en/photos-on-my-profile/' . self::RESULT . '/hide', ['_token' => $token, 'return' => 'https://evil.example/']);
            self::assertResponseRedirects('/en/player-profile/' . self::MICHAEL, 303);
        }

        self::assertSame(1, $this->hiddenRows());
    }

    /**
     * @param list<null|string> $viewers null = a guest
     * @return list<null|string> those of them who get the photo on the result's row
     */
    private function whoSeesItInSolvedPuzzles(KernelBrowser $browser, string $profileId, string $category, array $viewers): array
    {
        return array_values(array_filter($viewers, function (null|string $viewer) use ($browser, $profileId, $category): bool {
            $browser->getCookieJar()->clear();

            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => $profileId, 'category' => $category === 'team' ? 'group' : $category], $browser);
            $component->setRouteLocale('en');
            $html = $component->render()->toString();
            self::assertStringContainsString('id="solved-' . $category . '-', $html);

            return str_contains($html, 'john-cover');
        }));
    }

    private function switchPartnersPhotos(KernelBrowser $browser, bool $from, bool $to): void
    {
        $crawler = $this->page($browser, '/en/settings/privacy');
        $switch = $crawler->filter('#partners-photos input[type="checkbox"]');
        self::assertStringContainsString('Everybody sees the pair and team photos', $crawler->filter('#partners-photos')->text());
        self::assertSame($from, $switch->attr('checked') !== null);
        $form = $crawler->filter('[data-testid="settings-partners-photos-form"]')->form();
        $values = $form->getPhpValues();
        $values['show_partners_photos'] = $to ? '1' : '0';

        // The way the switch saves itself (settings_autosave_controller.js)
        $browser->request('POST', $form->getUri(), $values, server: ['HTTP_X_SETTINGS_AUTOSAVE' => '1']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('true', (string) $browser->getResponse()->getContent());
    }

    /**
     * How many results the player's photo link starts from
     */
    private function onThePhotoLink(string $playerId): int
    {
        $count = $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM (' . new PhotoWallSource()->candidates() . ') wall_rows WHERE wall_rows.id = CAST(:result AS UUID)',
            [...GetSharedResultPhotos::playerParameters($playerId), 'result' => self::RESULT],
        );
        self::assertTrue(is_numeric($count));

        return (int) $count;
    }

    private function hiddenRows(): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM profile_hidden_result_photos');
        self::assertTrue(is_numeric($count));

        return (int) $count;
    }

    private function hide(string $playerId): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO profile_hidden_result_photos (id, player_id, puzzle_solving_time_id, hidden_at) VALUES (gen_random_uuid(), :player, :result, ' . TestClock::SQL_NOW . ')',
            ['player' => $playerId, 'result' => self::RESULT],
        );
    }

    private function seed(): void
    {
        $connection = $this->connection();
        // The fixture's partner is private (her photos are never shown to others) - Michael takes her place
        $connection->executeStatement(
            "UPDATE puzzle_solving_time SET team = jsonb_set(jsonb_set(team::jsonb, '{puzzlers,1,player_id}', to_jsonb(CAST(:michael AS text))), '{puzzlers,1,is_private}', 'false')::json WHERE id = :id",
            ['michael' => self::MICHAEL, 'id' => self::RESULT],
        );
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/john-cover.jpg', 'id' => self::RESULT]);
        $connection->executeStatement(
            'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (gen_random_uuid(), :id, :path, 2, NULL, ' . TestClock::SQL_NOW . ')',
            ['id' => self::RESULT, 'path' => 'players/p/john-second.jpg'],
        );
        $connection->executeStatement(
            'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true',
            ['id' => self::RESULT],
        );
    }

    private function page(KernelBrowser $browser, string $url): Crawler
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return $crawler;
    }

    /**
     * @return list<string>
     */
    private function tiles(Crawler $crawler): array
    {
        return $crawler->filter('.rp-tile img')->each(static function (Crawler $img): string {
            $matched = preg_match('~/players/p/([a-z0-9-]+)\.jpg$~', (string) $img->attr('src'), $match);
            self::assertSame(1, $matched);

            return $match[1];
        });
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
