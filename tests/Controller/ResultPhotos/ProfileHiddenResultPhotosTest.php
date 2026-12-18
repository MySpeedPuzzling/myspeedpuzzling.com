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

        $wall = $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM (' . new PhotoWallSource()->candidates() . ') wall_rows',
            GetSharedResultPhotos::playerParameters(self::MICHAEL),
        );
        self::assertSame(0, is_numeric($wall) ? (int) $wall : null, 'The photo link of Michael leaves it out');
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
