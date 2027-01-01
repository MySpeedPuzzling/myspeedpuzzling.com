<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\FeatureRequest;

use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EditFeatureRequestControllerTest extends WebTestCase
{
    /**
     * Over a saved text leaving asks "Leave without saving?" (docs/design-system/windows.md "Leaving with something not saved")
     */
    public function testLeavingWithAChangeAsks(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $form = '[data-controller~="leave-question"] form[name="feature_request_form"]';

        $page = $browser->request('GET', '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_NEW . '/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter($form));
        self::assertCount(0, $page->filter('[data-leave-question-refused-value]'));

        $refused = $browser->submit($page->filter($form)->form(), ['feature_request_form[title]' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $refused->filter('[data-leave-question-refused-value="true"] form[name="feature_request_form"]'), 'Not saved: leaving asks');
    }
}
