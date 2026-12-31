<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\FeatureRequest;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class FeatureRequestDetailControllerTest extends WebTestCase
{
    private const string APP_THAT_SELLS_NOTHING = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.3.1; build/1300; Hotwire Native iOS; bridge-components: [button top-bar nav-badges]';

    public function testDetailPageLoadsForAnonymousUser(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_POPULAR);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Add dark mode support');
    }

    public function testDetailPageLoadsForAuthenticatedNonMember(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_POPULAR);

        $this->assertResponseIsSuccessful();
    }

    public function testDetailPageLoadsForMember(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_POPULAR);

        $this->assertResponseIsSuccessful();
    }

    /**
     * In place of the field for a comment: the members' lock. The window it opens lets a guest sign in, an app that sells nothing offers nothing
     */
    public function testWhoIsNoMemberFindsTheLockInPlaceOfTheField(): void
    {
        $browser = self::createClient();
        $url = '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_POPULAR;
        $lock = 'button[data-testid="feature-request-comment-lock"][data-bs-target="#membersExclusiveModal"]';

        $guest = $browser->request('GET', $url);
        self::assertCount(1, $guest->filter($lock));
        self::assertCount(1, $guest->filter('#membersExclusiveModal a[href^="/login"]'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(1, $browser->request('GET', $url)->filter($lock));

        $app = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => self::APP_THAT_SELLS_NOTHING]);
        self::assertCount(1, $app->filter($lock));
        self::assertCount(0, $app->filter('a[href="/en/membership"]'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $member = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => 'Mozilla/5.0']);
        self::assertCount(0, $member->filter('[data-testid="feature-request-comment-lock"]'));
        self::assertCount(1, $member->filter('textarea[name="feature_request_comment_form[content]"]'));
    }

    /**
     * The number is no button, "Vote" is there only for who can vote, and used up votes are said in words, not in a tooltip
     */
    public function testVoteIsOfferedWhileThereAreVotesLeft(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM feature_request_vote WHERE voter_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $url = '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_NEW;

        $page = $browser->request('GET', $url);
        self::assertSame('Vote', $page->filter('[data-testid="request-votes"] form button')->text());
        self::assertCount(0, $page->filter('[data-testid="no-votes-left"]'));

        for ($i = 0; $i < 3; $i++) {
            $browser->submit($page->filter('[data-testid="request-votes"] form')->form());
        }

        $page = $browser->request('GET', $url);
        self::assertCount(0, $page->filter('[data-testid="request-votes"] button'));
        self::assertStringEndsWith('votes', $page->filter('[data-testid="request-votes"]')->text());
        self::assertStringContainsString("You've used all your votes this month.", $page->filter('[data-testid="no-votes-left"]')->text());

        $list = $browser->request('GET', '/en/feature-requests');
        self::assertCount(0, $list->filter('[data-testid="request-votes"] button'));
        self::assertStringContainsString("You've used all your votes this month.", $list->filter('main')->text());
    }

    public function testDetailPage404ForInvalidId(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/feature-requests/invalid-id');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testDetailPage404ForNonexistentId(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/feature-requests/00000000-0000-0000-0000-000000000000');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testMemberCanSubmitComment(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_NEW);
        $this->assertResponseIsSuccessful();

        $browser->submitForm('Add Comment', [
            'feature_request_comment_form[content]' => 'This is a test comment from controller test.',
        ]);

        $this->assertResponseRedirects();
        $browser->followRedirect();
        $this->assertResponseIsSuccessful();
    }
}
