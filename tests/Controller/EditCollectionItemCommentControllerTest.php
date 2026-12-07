<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The old "Edit comment" form is "Your copy" now (docs/features/collections/home-collection/README.md "Your copy"):
 * its addresses only send the player there.
 */
final class EditCollectionItemCommentControllerTest extends WebTestCase
{
    private const string SHEET = '/en/my-data/puzzle/' . CollectionItemFixture::ITEM_01;

    public function testALinkOrBookmarkIsSentToYourCopyForGoodKeepingAValidReturn(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/edit-collection-item-comment/' . CollectionItemFixture::ITEM_01 . '?return=' . urlencode('/en/puzzle-library/' . PlayerFixture::PLAYER_WITH_STRIPE));

        self::assertResponseStatusCodeSame(301);
        self::assertSame(
            self::SHEET . '?context=collection&return=/en/puzzle-library/' . PlayerFixture::PLAYER_WITH_STRIPE,
            $browser->getResponse()->headers->get('Location'),
        );
    }

    public function testAReturnToAnotherSiteIsDropped(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/edit-collection-item-comment/' . CollectionItemFixture::ITEM_01 . '?return=' . urlencode('https://evil.example/'));

        self::assertResponseStatusCodeSame(301);
        self::assertSame(self::SHEET . '?context=collection', $browser->getResponse()->headers->get('Location'));
    }

    public function testAFormPostedFromAnOldTabIsSentToLookAgainAndNothingIsSaved(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('POST', '/en/edit-collection-item-comment/' . CollectionItemFixture::ITEM_01, [
            'edit_collection_item_comment_form' => ['comment' => 'Typed in an old tab'],
        ]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::SHEET . '?context=collection', $browser->getResponse()->headers->get('Location'));

        $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Typed in an old tab', (string) $browser->getResponse()->getContent());
    }

    /**
     * What crawlers got for every collection item they found: a redirect to sign in
     * (robots.txt disallows these URLs).
     */
    public function testGuestIsSentToSignIn(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/edit-collection-item-comment/' . CollectionItemFixture::ITEM_01);

        $this->assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testSomebodyElsesItemEndsNotFoundOnTheSheet(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-collection-item-comment/' . CollectionItemFixture::ITEM_01);
        self::assertResponseStatusCodeSame(301);

        $browser->followRedirect();
        self::assertResponseStatusCodeSame(404);
    }
}
