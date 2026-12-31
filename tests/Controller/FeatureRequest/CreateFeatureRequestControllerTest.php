<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\FeatureRequest;

use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Message\CreateFeatureRequest;
use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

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
     * The list closes the way here after the third one. A page opened before keeps what was written
     */
    public function testOverTheMonthlyLimitTheIdeaStays(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $browser->request('GET', '/en/feature-requests/new');
        $bus = self::getContainer()->get(MessageBusInterface::class);

        try {
            for ($idea = 1; $idea <= 3; $idea++) {
                $bus->dispatch(new CreateFeatureRequest(PlayerFixture::PLAYER_WITH_STRIPE, 'Idea ' . $idea, 'Words'));
            }
        } catch (HandlerFailedException) {
            // Some of this month's are in the fixtures
        }

        $crawler = $browser->submit($page->filter('form[name="feature_request_form"]')->form(), [
            'feature_request_form[title]' => 'One more',
            'feature_request_form[description]' => 'Written for a long time.',
        ]);

        $this->assertResponseStatusCodeSame(422);
        $sentence = $crawler->filter('main [role=alert]')->text();
        self::assertStringContainsString('the limit of 3 feature suggestions this month', $sentence);
        self::assertStringContainsString('copy your text, it stays here for one day only', $sentence, 'As long as assets/kept_words.js keeps it');
        self::assertSame('One more', $crawler->filter('#feature_request_form_title')->attr('value'));
        self::assertSame('Written for a long time.', $crawler->filter('#feature_request_form_description')->text());
        self::assertSame('new-request-title', $crawler->filter('#feature_request_form_title')->attr('data-kept-words-refused-at-value'));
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
