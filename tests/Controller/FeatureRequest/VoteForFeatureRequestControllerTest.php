<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\FeatureRequest;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class VoteForFeatureRequestControllerTest extends WebTestCase
{
    private const string TURBO = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';
    private const string ALL_BUTTONS_GO = 'turbo-stream[action="remove"][targets="form.vote-action"]';
    private const string BOX = '[data-testid="request-votes"]';

    public function testAnonymousUserCannotVote(): void
    {
        $browser = self::createClient();

        $browser->request('POST', '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_NEW . '/vote');

        $this->assertResponseRedirects();
    }

    public function testNonMemberCannotVote(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_NEW . '/vote');

        $this->assertResponseRedirects();
    }

    /**
     * Three votes from the list: the number, the line above it and, with the last one, every "Vote" of the page - as the page shows
     * them when it is opened again. Nothing is left over for that page to say.
     */
    public function testAVoteIsCountedWhereItStands(): void
    {
        $browser = self::memberWithAllVotes();
        $list = $browser->request('GET', '/en/feature-requests');
        $number = (int) $list->filter('#request-votes-' . FeatureRequestFixture::FEATURE_REQUEST_NEW . ' > div')->first()->text();

        foreach ([1 => 'You have 2 votes remaining this month.', 2 => 'You have 1 vote remaining this month.'] as $votes => $left) {
            $streams = self::vote($browser);

            self::assertSame((string) ($number + $votes), self::shown($streams, 'request-votes-' . FeatureRequestFixture::FEATURE_REQUEST_NEW)->filter(self::BOX . ' > div')->first()->text());
            self::assertCount(1, self::shown($streams, 'request-votes-' . FeatureRequestFixture::FEATURE_REQUEST_NEW)->filter('form button'));
            self::assertSame($left, self::shown($streams, 'votes-left')->text());
            self::assertSame('', self::shown($streams, 'no-votes-left')->text(''));
            self::assertCount(0, $streams->filter(self::ALL_BUTTONS_GO));
            self::assertSame('Your vote has been recorded!', self::shown($streams, 'toast-container')->filter('.is-done p')->text());
        }

        $streams = self::vote($browser);
        $box = self::shown($streams, 'request-votes-' . FeatureRequestFixture::FEATURE_REQUEST_NEW);
        self::assertSame((string) ($number + 3), $box->filter(self::BOX . ' > div')->first()->text());
        self::assertCount(0, $box->filter('button'));
        self::assertStringStartsWith("You've used all your votes this month.", self::shown($streams, 'votes-left')->text());
        self::assertCount(1, self::shown($streams, 'no-votes-left')->filter('[data-testid="no-votes-left"]'));
        self::assertCount(1, $streams->filter(self::ALL_BUTTONS_GO));

        $list = $browser->request('GET', '/en/feature-requests');
        self::assertCount(0, $list->filter('form.vote-action, [data-flash]'));
        self::assertSame(self::words($box), self::words($list->filter('#request-votes-' . FeatureRequestFixture::FEATURE_REQUEST_NEW)));
        self::assertSame(self::shown($streams, 'votes-left')->text(), $list->filter('#votes-left')->text());

        $page = $browser->request('GET', '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_NEW);
        self::assertSame(self::shown($streams, 'no-votes-left')->text(), $page->filter('#no-votes-left')->text());
    }

    /**
     * A page that stood open while something changed: the answer says why, and the box shows what is true now
     */
    public function testARefusedVoteSaysWhyInPlace(): void
    {
        $browser = self::memberWithAllVotes();
        $database = self::getContainer()->get(Connection::class);

        $own = self::vote($browser, FeatureRequestFixture::FEATURE_REQUEST_POPULAR);
        self::assertRefused($own, 'You cannot vote for your own feature request.', FeatureRequestFixture::FEATURE_REQUEST_POPULAR);
        self::assertCount(0, $own->filter(self::ALL_BUTTONS_GO), 'The other requests can still be voted for');

        $database->executeStatement("UPDATE feature_request SET status = 'completed' WHERE id = :id", ['id' => FeatureRequestFixture::FEATURE_REQUEST_NEW]);
        self::assertRefused(self::vote($browser), 'Voting is only available for open feature requests.');
        $database->executeStatement("UPDATE feature_request SET status = 'open' WHERE id = :id", ['id' => FeatureRequestFixture::FEATURE_REQUEST_NEW]);

        for ($i = 0; $i < 3; $i++) {
            self::vote($browser);
        }

        $fourth = self::vote($browser);
        self::assertRefused($fourth, "You've used all 3 monthly votes. They reset on the 1st of next month.");
        self::assertCount(1, $fourth->filter(self::ALL_BUTTONS_GO));
        self::assertSame(3, $database->fetchOne('SELECT COUNT(*) FROM feature_request_vote WHERE voter_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $box = self::shown(self::vote($browser), 'request-votes-' . FeatureRequestFixture::FEATURE_REQUEST_NEW);
        self::assertCount(0, $box->filter('form'));
        self::assertCount(1, $box->filter('button[data-bs-target="#membersExclusiveModal"]'));
    }

    /**
     * Without scripts, and from a page that was opened before its boxes could take the answer
     */
    public function testWithoutAStreamThePageIsLoadedAgain(): void
    {
        $browser = self::memberWithAllVotes();
        $url = '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_NEW . '/vote';

        foreach ([[['in_place' => '1'], 'text/html'], [[], self::TURBO]] as [$fields, $accept]) {
            $browser->request('POST', $url, $fields, server: ['HTTP_ACCEPT' => $accept, 'HTTP_REFERER' => 'http://localhost/en/feature-requests?sort=newest']);
            self::assertResponseRedirects('http://localhost/en/feature-requests?sort=newest');
            self::assertSame('Your vote has been recorded!', $browser->followRedirect()->filter('[data-flash="success"] p')->text());
        }
    }

    private static function memberWithAllVotes(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM feature_request_vote WHERE voter_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]);

        return $browser;
    }

    private static function vote(KernelBrowser $browser, string $request = FeatureRequestFixture::FEATURE_REQUEST_NEW): Crawler
    {
        $browser->request('POST', '/en/feature-requests/' . $request . '/vote', ['in_place' => '1'], server: ['HTTP_ACCEPT' => self::TURBO]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');

        return new Crawler('<body>' . $browser->getResponse()->getContent() . '</body>');
    }

    private static function shown(Crawler $streams, string $target): Crawler
    {
        $shown = $streams->filter('turbo-stream[target="' . $target . '"] > template');
        self::assertCount(1, $shown);

        return $shown;
    }

    private static function assertRefused(Crawler $streams, string $why, string $request = FeatureRequestFixture::FEATURE_REQUEST_NEW): void
    {
        self::assertSame($why, self::shown($streams, 'toast-container')->filter('.is-trouble p')->text());
        self::assertCount(0, self::shown($streams, 'request-votes-' . $request)->filter('button'));
    }

    private static function words(Crawler $crawler): string
    {
        return $crawler->filter(self::BOX)->text();
    }
}
