<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\FeatureRequest;

use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CreateFeatureRequestControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirected(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/feature-requests/new');

        $this->assertResponseRedirects();
    }

    public function testNonMemberIsRedirectedWithFlash(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/feature-requests/new');

        $this->assertResponseRedirects();
    }

    public function testMemberCanAccessForm(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/feature-requests/new');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form');
    }

    public function testMemberCanSubmitForm(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/feature-requests/new');
        $this->assertResponseIsSuccessful();

        $browser->submitForm('Submit Suggestion', [
            'feature_request_form[title]' => 'Test from controller test',
            'feature_request_form[description]' => 'Testing the form submission flow end to end.',
        ]);

        $this->assertResponseRedirects();
        $browser->followRedirect();
        $this->assertResponseIsSuccessful();
    }

    /**
     * Only spaces pass the browser's own check
     */
    #[TestWith([''])]
    #[TestWith(['   '])]
    public function testAnEmptyIdeaIsSaidAtItsFields(string $typed): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        foreach (['/en/feature-requests/new', '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_NEW . '/edit'] as $page) {
            $crawler = $browser->request('GET', $page);
            $this->assertResponseIsSuccessful();

            $crawler = $browser->submit($crawler->filter('form[name="feature_request_form"]')->form(), [
                'feature_request_form[title]' => $typed,
                'feature_request_form[description]' => $typed,
            ]);

            $this->assertResponseStatusCodeSame(422, $page);
            self::assertSame('Give your idea a short title.', trim($crawler->filter('#feature_request_form_title_error1')->text()));
            self::assertSame('Describe your idea in a few words.', trim($crawler->filter('#feature_request_form_description_error1')->text()));
        }
    }
}
